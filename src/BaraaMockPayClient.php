<?php

declare(strict_types=1);

namespace Baraa\MockPay;

/**
 * Baraa Mock Pay — عميل PHP يتحدث مع خادم Node.
 *
 *   $client = new BaraaMockPayClient('http://localhost:3000', 'your-secret');
 *   $payment = $client->pay(['gateway' => 'mada', 'amount' => 99, 'currency' => 'SAR',
 *       'card_number' => '4242424242424242']);
 *
 * بلا اعتماديات: يستخدم file_get_contents فقط.
 * للاختبار يمكن حقن معالج HTTP مخصص ($httpHandler) بدل طلب شبكة حقيقي —
 * وهذا ما تفعله tests/run.php.
 */
final class BaraaMockPayClient
{
    /** @var callable|null دالة (method, url, data|null): array{status:int, body:array} */
    private $httpHandler;

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $secret = 'baraa-mock-pay-test-secret',
        private readonly int $timeoutSeconds = 10,
        ?callable $httpHandler = null,
    ) {
        $this->httpHandler = $httpHandler;
    }

    /** إنشاء دفعة — تُرجع مصفوفة الدفعة كما يرجعها الخادم. */
    public function pay(array $data): array
    {
        $res = $this->request('POST', '/pay', $data);
        return $this->paymentFrom($res, 'pay');
    }

    public function getPayment(string $id): array
    {
        $res = $this->request('GET', '/payments/' . rawurlencode($id));
        return $this->paymentFrom($res, 'getPayment');
    }

    public function capture(string $id): array
    {
        $res = $this->request('POST', '/payments/' . rawurlencode($id) . '/capture', []);
        return $this->paymentFrom($res, 'capture');
    }

    public function confirm3ds(string $id): array
    {
        $res = $this->request('POST', '/payments/' . rawurlencode($id) . '/confirm-3ds', []);
        return $this->paymentFrom($res, 'confirm3ds');
    }

    public function refund(string $id, ?float $amount = null): array
    {
        $data = $amount === null ? [] : ['amount' => $amount];
        $res = $this->request('POST', '/payments/' . rawurlencode($id) . '/refund', $data);
        return $this->paymentFrom($res, 'refund');
    }

    /** @return array<int,array> */
    public function attempts(?string $gateway = null, ?string $status = null): array
    {
        $query = [];
        if ($gateway !== null) {
            $query['gateway'] = $gateway;
        }
        if ($status !== null) {
            $query['status'] = $status;
        }
        $path = '/attempts' . ($query === [] ? '' : '?' . http_build_query($query));
        $res = $this->request('GET', $path);
        if (isset($res['body']['error'])) {
            throw new \RuntimeException('MockPay: ' . ($res['body']['message'] ?? $res['body']['error']));
        }
        return $res['body']['attempts'] ?? [];
    }

    /** @return array<int,array> */
    public function webhooks(): array
    {
        $res = $this->request('GET', '/webhooks');
        return $res['body']['webhooks'] ?? [];
    }

    public function health(): array
    {
        $res = $this->request('GET', '/health');
        return $res['body'];
    }

    /** التحقق من توقيع Webhook وارد. */
    public function verifyWebhookSignature(array|string $payload, string $signature): bool
    {
        return WebhookSigner::verify($payload, $signature, $this->secret);
    }

    public function baseUrl(): string
    {
        return rtrim($this->baseUrl, '/');
    }

    /** @return array{status:int, body:array} */
    private function request(string $method, string $path, ?array $data = null): array
    {
        $url = $this->baseUrl() . $path;

        if ($this->httpHandler !== null) {
            $res = ($this->httpHandler)($method, $url, $data);
            if (!is_array($res) || !isset($res['status'], $res['body'])) {
                throw new \RuntimeException('MockPay: معالج HTTP المخصص يجب أن يُرجع [status, body]');
            }
            return $res;
        }

        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        $content = $data === null ? null : json_encode($data, JSON_UNESCAPED_UNICODE);
        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers),
                'content' => $content,
                'timeout' => $this->timeoutSeconds,
                'ignore_errors' => true,
            ],
        ]);

        $raw = @file_get_contents($url, false, $context);
        if ($raw === false) {
            throw new \RuntimeException("MockPay: تعذّر الاتصال بالخادم {$url} — هل يعمل؟ جرّب: node server.js");
        }
        $status = 0;
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $status = (int) $m[1];
        }
        $body = json_decode($raw, true);
        if (!is_array($body)) {
            throw new \RuntimeException('MockPay: رد غير صالح من الخادم');
        }
        return ['status' => $status, 'body' => $body];
    }

    private function paymentFrom(array $res, string $action): array
    {
        if (isset($res['body']['payment']) && is_array($res['body']['payment'])) {
            return $res['body']['payment'];
        }
        $error = $res['body']['error'] ?? 'unknown_error';
        $message = $res['body']['message'] ?? $error;
        throw new \RuntimeException("MockPay ({$action}): {$message} [{$error}]");
    }
}
