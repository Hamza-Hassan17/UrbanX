<?php

namespace Tests\Unit;

use App\Models\MeezanPaymentAttempt;
use App\Services\MeezanEpgService;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class MeezanEpgServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'meezan.enabled' => true,
            'meezan.base_url' => 'https://test-securepayment.meezanbank.com:9716/payment/rest',
            'meezan.username' => 'sandbox-user',
            'meezan.password' => 'sandbox-password',
            'meezan.currency' => '586',
            'meezan.return_url' => 'https://example.test/payment-return',
            'meezan.connect_timeout' => 5,
            'meezan.timeout' => 10,
        ]);
    }

    public function test_register_sends_the_server_amount_in_minor_units_and_accepts_bank_checkout_url(): void
    {
        Http::fake([
            'test-securepayment.meezanbank.com:9716/payment/rest/register.do' => Http::response([
                'orderId' => 'bank-order-123',
                'formUrl' => 'https://test-securepayment.meezanbank.com:9716/payment/checkout/123',
            ]),
        ]);

        $attempt = $this->attempt(['amount_minor' => 153286]);
        $result = app(MeezanEpgService::class)->register($attempt);

        $this->assertSame('bank-order-123', $result['orderId']);
        Http::assertSent(fn ($request) => $request->url() === config('meezan.base_url') . '/register.do'
            && $request['amount'] === '153286'
            && $request['currency'] === '586'
            && $request['orderNumber'] === 'UXTESTORDER123');
    }

    public function test_register_rejects_checkout_url_on_an_unexpected_port(): void
    {
        Http::fake([
            'test-securepayment.meezanbank.com:9716/payment/rest/register.do' => Http::response([
                'orderId' => 'bank-order-123',
                'formUrl' => 'https://test-securepayment.meezanbank.com:8443/payment/checkout/123',
            ]),
        ]);

        $this->expectException(RuntimeException::class);
        app(MeezanEpgService::class)->register($this->attempt());
    }

    public function test_successful_status_must_match_bank_order_amount_and_currency(): void
    {
        $attempt = $this->attempt();
        app(MeezanEpgService::class)->assertSuccessfulPayment($attempt, [
            'mdOrder' => 'bank-order-123',
            'orderNumber' => 'UXTESTORDER123',
            'orderStatus' => 2,
            'amount' => 153286,
            'currency' => '586',
        ]);

        $this->expectException(RuntimeException::class);
        app(MeezanEpgService::class)->assertSuccessfulPayment($attempt, [
            'mdOrder' => 'bank-order-123',
            'orderNumber' => 'UXTESTORDER123',
            'orderStatus' => 2,
            'amount' => 153285,
            'currency' => '586',
        ]);
    }

    public function test_unpaid_or_incomplete_bank_status_is_not_accepted(): void
    {
        $this->expectException(RuntimeException::class);
        app(MeezanEpgService::class)->assertSuccessfulPayment($this->attempt(), [
            'mdOrder' => 'bank-order-123',
            'orderNumber' => 'UXTESTORDER123',
            'orderStatus' => 1,
            'amount' => 153286,
            'currency' => '586',
        ]);
    }

    public function test_success_is_rejected_when_bank_order_references_are_missing(): void
    {
        $this->expectException(RuntimeException::class);
        app(MeezanEpgService::class)->assertSuccessfulPayment($this->attempt(), [
            'orderStatus' => 2,
            'amount' => 153286,
            'currency' => '586',
        ]);
    }

    public function test_refund_sends_the_original_order_and_full_minor_unit_amount(): void
    {
        Http::fake([
            'test-securepayment.meezanbank.com:9716/payment/rest/refund.do' => Http::response(['errorCode' => 0]),
        ]);

        $result = app(MeezanEpgService::class)->refund($this->attempt());

        $this->assertSame(0, $result['errorCode']);
        Http::assertSent(fn ($request) => $request->url() === config('meezan.base_url') . '/refund.do'
            && $request['orderId'] === 'bank-order-123'
            && $request['amount'] === '153286');
    }

    private function attempt(array $overrides = []): MeezanPaymentAttempt
    {
        return new MeezanPaymentAttempt(array_merge([
            'user_id' => 1,
            'purpose' => 'food_order',
            'payable_type' => 'restaurant_order',
            'payable_id' => 9,
            'merchant_order_number' => 'UXTESTORDER123',
            'gateway_order_id' => 'bank-order-123',
            'amount_minor' => 153286,
            'currency' => '586',
            'status' => 'pending',
        ], $overrides));
    }
}
