<?php

namespace App\Http\Controllers\API\Frontend;

use App\Http\Controllers\Controller;
use App\Models\MeezanPaymentAttempt;
use App\Models\RestaurantOrder;
use App\Models\User;
use App\Services\MeezanEpgService;
use App\Services\RiderCashService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class MeezanPaymentController extends Controller
{
    public function start(Request $request, MeezanEpgService $gateway)
    {
        $data = $request->validate([
            'purpose' => ['required', Rule::in(['food_order', 'wallet_topup'])],
            'reference_id' => ['required', 'integer', 'min:1'],
            'amount' => ['required_if:purpose,wallet_topup', 'numeric', 'gt:0', 'max:1000000'],
        ]);

        if (!config('meezan.enabled')) {
            return response()->json(['message' => 'Meezan payments are not enabled.'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $user = $request->user();
        $purpose = $data['purpose'];
        $referenceId = (int) $data['reference_id'];
        $payableType = null;
        $amount = 0.0;

        if ($purpose === 'food_order') {
            $payable = RestaurantOrder::whereKey($referenceId)->where('customer_id', $user->id)->first();
            if (!$payable || $payable->payment_method !== 'card' || $payable->payment_status === 'paid' || $payable->status !== 'pending') {
                return response()->json(['message' => 'This food order cannot be paid online.'], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $payableType = RestaurantOrder::class;
            $amount = (float) $payable->total_price;
        } else {
            if (!$user->hasAnyRole(['driver', 'rider'])) {
                return response()->json(['message' => 'Only drivers and delivery riders can top up this balance.'], Response::HTTP_FORBIDDEN);
            }
            $payableType = 'driver_balance';
            $amount = round((float) $data['amount'], 2);
            if ($amount > RiderCashService::currentBalance((int) $user->id)) {
                return response()->json(['message' => 'Top-up cannot exceed your current outstanding balance.'], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        $amountMinor = (int) round($amount * 100);
        if ($amountMinor < 1) {
            return response()->json(['message' => 'Payment amount must be at least PKR 0.01.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Serialize checkout creation per account so quick repeated taps do
        // not create multiple live bank orders for the same payable object.
        [$attempt, $existing] = DB::transaction(function () use ($user, $purpose, $payableType, $referenceId, $amountMinor) {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $existing = MeezanPaymentAttempt::where('user_id', $user->id)
                ->where('purpose', $purpose)
                ->where('payable_type', $payableType)
                ->where('payable_id', $purpose === 'wallet_topup' ? $user->id : $referenceId)
                ->where('amount_minor', $amountMinor)
                ->whereIn('status', ['registering', 'pending'])
                ->where('created_at', '>=', now()->subMinutes(20))
                ->latest('id')->first();

            if ($existing) {
                return [null, $existing];
            }

            $attempt = MeezanPaymentAttempt::create([
                'user_id' => $user->id,
                'purpose' => $purpose,
                'payable_type' => $payableType,
                'payable_id' => $purpose === 'wallet_topup' ? $user->id : $referenceId,
                'merchant_order_number' => 'UX' . strtoupper(Str::random(24)),
                'amount_minor' => $amountMinor,
                'currency' => (string) config('meezan.currency'),
                'status' => 'registering',
            ]);

            return [$attempt, null];
        });
        if ($existing) {
            $payload = $this->paymentPayload($existing);
            $payload['form_url'] = $existing->form_url;
            return response()->json([
                'payment' => $payload,
                'message' => $existing->form_url ? null : 'Checkout is being initialized. Retry shortly.',
            ], $existing->form_url ? Response::HTTP_OK : Response::HTTP_ACCEPTED);
        }

        try {
            $response = $gateway->register($attempt);
            $attempt->update([
                'gateway_order_id' => (string) $response['orderId'],
                'form_url' => (string) $response['formUrl'],
                'status' => 'pending',
                'gateway_response' => $this->safeGatewayResponse($response),
            ]);
        } catch (Throwable $e) {
            $attempt->update(['status' => 'failed', 'gateway_error_message' => Str::limit($e->getMessage(), 1000)]);
            Log::warning('Meezan payment registration failed', [
                'attempt_id' => $attempt->id,
                'purpose' => $attempt->purpose,
                'error' => $e->getMessage(),
            ]);
            return response()->json(['message' => 'Could not start the bank payment. Please try again.'], Response::HTTP_BAD_GATEWAY);
        }

        return response()->json([
            'payment' => [
                'id' => $attempt->id,
                'purpose' => $attempt->purpose,
                'status' => $attempt->status,
                'amount' => number_format($attempt->amount_minor / 100, 2, '.', ''),
                'currency' => $attempt->currency,
                'merchant_order_number' => $attempt->merchant_order_number,
                'gateway_order_id' => $attempt->gateway_order_id,
                'form_url' => $attempt->form_url,
            ],
        ], Response::HTTP_CREATED);
    }

    public function verify(Request $request, int $attemptId, MeezanEpgService $gateway)
    {
        $attempt = MeezanPaymentAttempt::whereKey($attemptId)->where('user_id', $request->user()->id)->firstOrFail();

        if (in_array($attempt->status, ['succeeded', 'refunded'], true)) {
            return response()->json(['payment' => $this->paymentPayload($attempt)]);
        }
        if ($attempt->status === 'reconciliation_required') {
            return response()->json([
                'payment' => $this->paymentPayload($attempt),
                'message' => 'This confirmed bank payment needs support reconciliation. Do not retry payment.',
            ], Response::HTTP_CONFLICT);
        }
        if (!$attempt->gateway_order_id) {
            return response()->json(['message' => 'The bank checkout has not been registered.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $status = $gateway->status($attempt);
        } catch (Throwable $e) {
            Log::warning('Meezan status lookup failed', ['attempt_id' => $attempt->id, 'error' => $e->getMessage()]);
            return response()->json([
                'payment' => $this->paymentPayload($attempt),
                'message' => 'The bank could not be reached. Retry verification shortly.',
            ], Response::HTTP_BAD_GATEWAY);
        }

        if ((string) ($status['orderStatus'] ?? $status['OrderStatus'] ?? '') !== '2') {
            return response()->json([
                'payment' => $this->paymentPayload($attempt),
                'message' => 'Payment has not been confirmed by the bank yet.',
            ], Response::HTTP_ACCEPTED);
        }

        try {
            $gateway->assertSuccessfulPayment($attempt, $status);
        } catch (Throwable $e) {
            Log::error('Meezan reported success but payment verification did not match', [
                'attempt_id' => $attempt->id,
                'merchant_order_number' => $attempt->merchant_order_number,
                'error' => $e->getMessage(),
            ]);
            return response()->json([
                'payment' => $this->paymentPayload($attempt),
                'message' => 'The bank reports a payment, but its details need support review. Do not retry payment yet.',
            ], Response::HTTP_CONFLICT);
        }

        try {
            DB::transaction(function () use ($attempt, $status) {
                $locked = MeezanPaymentAttempt::whereKey($attempt->id)->lockForUpdate()->firstOrFail();
                if ($locked->status === 'succeeded') {
                    return;
                }
                $this->applyVerifiedPayment($locked);
                $locked->update([
                    'status' => 'succeeded',
                    'verified_at' => now(),
                    'gateway_response' => $this->safeGatewayResponse($status),
                    'gateway_error_code' => null,
                    'gateway_error_message' => null,
                ]);
            });
        } catch (Throwable $e) {
            $freshAttempt = $attempt->fresh();
            if ($freshAttempt?->status === 'succeeded') {
                // A post-commit broadcast hook may fail after the financial
                // records have committed. Do not refund a payment already
                // applied successfully.
                Log::warning('Meezan payment applied; post-commit work failed', [
                    'attempt_id' => $attempt->id,
                    'error' => $e->getMessage(),
                ]);
                return response()->json(['payment' => $this->paymentPayload($freshAttempt)]);
            }

            Log::error('Verified Meezan payment could not be applied', ['attempt_id' => $attempt->id, 'error' => $e->getMessage()]);
            try {
                $refund = $gateway->refund($attempt);
                $attempt->update([
                    'status' => 'refunded',
                    'verified_at' => now(),
                    'gateway_response' => array_merge($this->safeGatewayResponse($status), [
                        'refundErrorCode' => $refund['errorCode'] ?? $refund['ErrorCode'] ?? null,
                    ]),
                    'gateway_error_message' => 'Payment was refunded because it could not be applied to the requested service.',
                ]);
                return response()->json([
                    'payment' => $this->paymentPayload($attempt->fresh()),
                    'message' => 'The bank payment was refunded because it could not be applied. You may retry after checking the order or balance.',
                ], Response::HTTP_CONFLICT);
            } catch (Throwable $refundError) {
                $attempt->update([
                    'status' => 'reconciliation_required',
                    'verified_at' => now(),
                    'gateway_response' => $this->safeGatewayResponse($status),
                    'gateway_error_message' => 'Bank reported success but application/refund requires reconciliation: ' . Str::limit($refundError->getMessage(), 700),
                ]);
                Log::critical('Meezan payment requires manual reconciliation', [
                    'attempt_id' => $attempt->id,
                    'merchant_order_number' => $attempt->merchant_order_number,
                    'apply_error' => $e->getMessage(),
                    'refund_error' => $refundError->getMessage(),
                ]);
                return response()->json([
                    'payment' => $this->paymentPayload($attempt->fresh()),
                    'message' => 'The bank confirmed payment but automatic application and refund both failed. Contact support with reference ' . $attempt->merchant_order_number . '; do not retry payment.',
                ], Response::HTTP_CONFLICT);
            }
        }

        return response()->json(['payment' => $this->paymentPayload($attempt->fresh())]);
    }

    private function applyVerifiedPayment(MeezanPaymentAttempt $attempt): void
    {
        if ($attempt->purpose === 'food_order') {
            $order = RestaurantOrder::whereKey($attempt->payable_id)->lockForUpdate()->firstOrFail();
            if ((int) $order->customer_id !== (int) $attempt->user_id || (int) round((float) $order->total_price * 100) !== (int) $attempt->amount_minor) {
                throw new \RuntimeException('Food order no longer matches the verified payment.');
            }
            if ($order->status !== 'pending') {
                throw new \RuntimeException('Food order is no longer available to release.');
            }
            if ($order->payment_status === 'paid') {
                throw new \RuntimeException('Food order has already been paid by another transaction.');
            }
            $order->payment_method = 'card';
            $order->payment_status = 'paid';
            $order->save();
            DB::afterCommit(fn () => \App\Services\FoodOrderFlowService::announceNewOrder($order));
            return;
        }

        if ($attempt->purpose === 'wallet_topup') {
            $balance = RiderCashService::currentBalance((int) $attempt->user_id, true);
            $amount = $attempt->amount_minor / 100;
            if ($balance < $amount) {
                throw new \RuntimeException('Outstanding balance changed before the top-up was applied.');
            }
            RiderCashService::recordSettlement(
                (int) $attempt->user_id,
                $amount,
                'meezan',
                'Meezan verified payment ' . $attempt->merchant_order_number,
                (int) $attempt->user_id
            );
        }
    }

    private function paymentPayload(MeezanPaymentAttempt $attempt): array
    {
        return [
            'id' => $attempt->id,
            'purpose' => $attempt->purpose,
            'status' => $attempt->status,
            'amount' => number_format($attempt->amount_minor / 100, 2, '.', ''),
            'currency' => $attempt->currency,
            'merchant_order_number' => $attempt->merchant_order_number,
            'gateway_order_id' => $attempt->gateway_order_id,
            'verified_at' => $attempt->verified_at?->toISOString(),
        ];
    }

    private function safeGatewayResponse(array $response): array
    {
        $allowed = [
            'orderId', 'mdOrder', 'orderNumber', 'OrderNumber', 'orderStatus', 'OrderStatus',
            'amount', 'Amount', 'depositAmount', 'DepositedAmount', 'currency', 'Currency',
            'errorCode', 'ErrorCode', 'errorMessage', 'ErrorMessage', 'actionCode',
            'actionCodeDescription', 'date',
        ];
        return array_intersect_key($response, array_flip($allowed));
    }
}
