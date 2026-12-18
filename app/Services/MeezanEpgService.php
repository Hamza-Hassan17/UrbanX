<?php

namespace App\Services;

use App\Models\MeezanPaymentAttempt;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class MeezanEpgService
{
    public function register(MeezanPaymentAttempt $attempt): array
    {
        $this->assertConfigured();

        $response = $this->httpClient()
            ->post($this->apiBaseUrl() . '/register.do', [
                'userName' => config('meezan.username'),
                'password' => config('meezan.password'),
                'orderNumber' => $attempt->merchant_order_number,
                'amount' => (string) $attempt->amount_minor,
                'currency' => $attempt->currency,
                'returnUrl' => $this->returnUrl($attempt),
                'sessionTimeoutSecs' => (string) config('meezan.session_timeout'),
                'language' => 'en',
            ]);

        if (!$response->successful()) {
            throw new RuntimeException('Meezan order registration returned HTTP ' . $response->status());
        }

        $body = $response->json();
        if (!is_array($body) || empty($body['orderId']) || empty($body['formUrl'])) {
            throw new RuntimeException('Meezan order registration response is missing orderId or formUrl.');
        }

        $formUrl = parse_url((string) $body['formUrl']);
        $configuredGateway = parse_url((string) config('meezan.base_url'));
        $gatewayHost = $configuredGateway['host'] ?? null;
        if (!is_array($formUrl)
            || ($formUrl['scheme'] ?? null) !== 'https'
            || empty($formUrl['host'])
            || !hash_equals((string) $gatewayHost, (string) $formUrl['host'])
            || ($formUrl['port'] ?? 443) !== ($configuredGateway['port'] ?? 443)) {
            throw new RuntimeException('Meezan returned a checkout URL outside the configured secure gateway host.');
        }

        return $body;
    }

    public function status(MeezanPaymentAttempt $attempt): array
    {
        $this->assertConfigured();
        if (!$attempt->gateway_order_id) {
            throw new RuntimeException('Meezan order has not been registered.');
        }

        $response = $this->httpClient()
            ->post($this->apiBaseUrl() . '/getOrderStatusExtended.do', [
                'userName' => config('meezan.username'),
                'password' => config('meezan.password'),
                'orderId' => $attempt->gateway_order_id,
                'language' => 'en',
            ]);

        if (!$response->successful()) {
            throw new RuntimeException('Meezan status check returned HTTP ' . $response->status());
        }

        $body = $response->json();
        if (!is_array($body)) {
            throw new RuntimeException('Meezan status response was not valid JSON.');
        }

        return $body;
    }

    public function refund(MeezanPaymentAttempt $attempt): array
    {
        $this->assertConfigured();
        if (!$attempt->gateway_order_id) {
            throw new RuntimeException('Meezan order has not been registered.');
        }

        $response = $this->httpClient()
            ->post($this->apiBaseUrl() . '/refund.do', [
                'userName' => config('meezan.username'),
                'password' => config('meezan.password'),
                'orderId' => $attempt->gateway_order_id,
                'amount' => (string) $attempt->amount_minor,
            ]);

        if (!$response->successful()) {
            throw new RuntimeException('Meezan refund returned HTTP ' . $response->status());
        }
        $body = $response->json();
        if (!is_array($body) || (string) ($body['errorCode'] ?? $body['ErrorCode'] ?? '') !== '0') {
            throw new RuntimeException('Meezan did not confirm the refund.');
        }

        return $body;
    }

    public function assertSuccessfulPayment(MeezanPaymentAttempt $attempt, array $status): void
    {
        $orderId = $status['mdOrder'] ?? $status['orderId'] ?? null;
        $orderNumber = $status['orderNumber'] ?? $status['OrderNumber'] ?? null;
        $orderStatus = (string) ($status['orderStatus'] ?? $status['OrderStatus'] ?? '');
        $amount = $status['amount'] ?? $status['Amount'] ?? $status['depositAmount'] ?? $status['DepositedAmount'] ?? null;
        $currency = (string) ($status['currency'] ?? $status['Currency'] ?? '');

        if (!$orderId || !hash_equals((string) $attempt->gateway_order_id, (string) $orderId)) {
            throw new RuntimeException('Meezan status response order ID did not match.');
        }
        if (!$orderNumber || !hash_equals((string) $attempt->merchant_order_number, (string) $orderNumber)) {
            throw new RuntimeException('Meezan status response merchant order number did not match.');
        }
        if ($orderStatus !== '2') {
            throw new RuntimeException('Meezan has not confirmed a successful deposit.');
        }
        if ($amount === null || $currency === '') {
            throw new RuntimeException('Meezan status response is missing amount or currency.');
        }
        if ((int) $amount !== (int) $attempt->amount_minor) {
            throw new RuntimeException('Meezan payment amount did not match the expected amount.');
        }
        if ($currency !== (string) $attempt->currency) {
            throw new RuntimeException('Meezan payment currency did not match the expected currency.');
        }
    }

    private function apiBaseUrl(): string
    {
        return (string) (config('meezan.proxy_url') ?: config('meezan.base_url'));
    }

    private function httpClient()
    {
        $client = Http::asForm()
            ->acceptJson()
            ->connectTimeout(config('meezan.connect_timeout'))
            ->timeout(config('meezan.timeout'));

        $proxySecret = config('meezan.proxy_secret');
        if (config('meezan.proxy_url') && $proxySecret) {
            $client = $client->withHeaders(['X-Proxy-Secret' => (string) $proxySecret]);
        }

        return $client;
    }

    private function assertConfigured(): void
    {
        if (!config('meezan.enabled') || !config('meezan.username') || !config('meezan.password') || !config('meezan.return_url')) {
            throw new RuntimeException('Meezan EPG is disabled or missing server configuration.');
        }
    }

    private function returnUrl(MeezanPaymentAttempt $attempt): string
    {
        $base = (string) config('meezan.return_url');
        $separator = str_contains($base, '?') ? '&' : '?';
        return $base . $separator . http_build_query([
            'merchantOrderNumber' => $attempt->merchant_order_number,
        ]);
    }
}
