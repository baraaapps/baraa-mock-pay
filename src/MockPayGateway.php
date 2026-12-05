<?php

declare(strict_types=1);

namespace Baraa\MockPay;

/**
 * Baraa Mock Pay — محاكي مدفوعات عربية محلي بلغة PHP الخالصة.
 * بلا أي اعتماديات (ولا حتى Laravel) حتى يمكن اختباره بـ php مباشرة.
 *
 * نفس قواعد خادم Node في server.js:
 *  - بطاقة تنتهي بـ 0002 ← card_declined
 *  - بطاقة تنتهي بـ 9995 ← insufficient_funds
 *  - بطاقة تنتهي بـ 0069 ← expired
 *  - بطاقة تنتهي بـ 0000 ← invalid_card
 *  - بطاقة تنتهي بـ 9999 ← timeout (مهلة، بلا انتظار فعلي هنا)
 *  - بطاقة تنتهي بـ 3220 ← تتطلب 3DS
 *  - رموز الاختبار: tok_success / tok_declined / tok_insufficient /
 *    tok_expired / tok_invalid / tok_timeout / tok_3ds
 *
 * تدفق الحالات: pending -> authorized -> captured -> refunded
 *                وأي فشل -> failed
 */
final class MockPayGateway
{
    public const GATEWAYS = ['mada', 'apple_pay', 'moyasar', 'hyperpay', 'tap'];

    public const FAILURE_REASONS = ['insufficient_funds', 'card_declined', 'invalid_card', 'expired', 'timeout'];

    /** @var array<string,string> */
    private const CARD_RULES = [
        '0002' => 'card_declined',
        '9995' => 'insufficient_funds',
        '0069' => 'expired',
        '0000' => 'invalid_card',
        '9999' => 'timeout',
        '3220' => 'requires_3ds',
    ];

    /** @var array<string,string> */
    private const TEST_TOKENS = [
        'tok_success' => 'success',
        'tok_declined' => 'card_declined',
        'tok_insufficient' => 'insufficient_funds',
        'tok_expired' => 'expired',
        'tok_invalid' => 'invalid_card',
        'tok_timeout' => 'timeout',
        'tok_3ds' => 'requires_3ds',
    ];

    private int $counter = 0;

    /** @var array<string,array> */
    private array $payments = [];

    /** @var array<int,array> */
    private array $attempts = [];

    /** @var array<int,array> */
    private array $webhooks = [];

    public function __construct(private readonly string $secret = 'baraa-mock-pay-test-secret')
    {
    }

    /**
     * تحديد نتيجة الدفع. الأولوية: scenario الصريح > قاعدة رقم البطاقة >
     * test_token > النجاح الافتراضي.
     *
     * @return array{outcome: string, failure_reason: string|null}
     */
    public static function decideOutcome(array $input): array
    {
        $outcome = null;

        if (!empty($input['scenario']) && is_string($input['scenario'])) {
            $s = strtolower(trim($input['scenario']));
            if ($s === 'success') {
                $outcome = 'success';
            } elseif ($s === 'failure') {
                $reason = $input['failure_reason'] ?? null;
                $outcome = is_string($reason) && in_array($reason, self::FAILURE_REASONS, true)
                    ? $reason : 'card_declined';
            } elseif ($s === 'timeout') {
                $outcome = 'timeout';
            } elseif ($s === 'requires_3ds' || $s === '3ds') {
                $outcome = 'requires_3ds';
            } elseif (in_array($s, self::FAILURE_REASONS, true)) {
                $outcome = $s;
            }
        }

        if ($outcome === null && !empty($input['test_token']) && isset(self::TEST_TOKENS[$input['test_token']])) {
            $outcome = self::TEST_TOKENS[$input['test_token']];
        }

        if ($outcome === null && !empty($input['card_number']) && is_string($input['card_number'])) {
            $digits = preg_replace('/\D/', '', $input['card_number']);
            if (strlen($digits) >= 4) {
                $last4 = substr($digits, -4);
                if (isset(self::CARD_RULES[$last4])) {
                    $outcome = self::CARD_RULES[$last4];
                }
            }
        }

        if ($outcome === null && !empty($input['card_last4']) && isset(self::CARD_RULES[$input['card_last4']])) {
            $outcome = self::CARD_RULES[$input['card_last4']];
        }

        $outcome ??= 'success';
        $failureReason = ($outcome === 'success' || $outcome === 'requires_3ds') ? null : $outcome;

        return ['outcome' => $outcome, 'failure_reason' => $failureReason];
    }

    /**
     * إنشاء دفعة. يُرجع مصفوفة الدفعة كاملة.
     * @throws \InvalidArgumentException عند مدخلات غير صالحة
     */
    public function createPayment(array $input): array
    {
        $gateway = $this->normalizeGateway($input['gateway'] ?? null);
        if ($gateway === null) {
            throw new \InvalidArgumentException('gateway مطلوب: mada أو apple_pay أو moyasar أو hyperpay أو tap');
        }

        $amount = $input['amount'] ?? null;
        if (!is_numeric($amount) || (float) $amount <= 0) {
            throw new \InvalidArgumentException('amount يجب أن يكون رقمًا أكبر من صفر');
        }
        $amount = (float) $amount;

        $currency = strtoupper(trim((string) ($input['currency'] ?? 'SAR')));
        if (!in_array($currency, ['SAR', 'EGP'], true)) {
            throw new \InvalidArgumentException('currency المسموح: SAR أو EGP');
        }

        $cardNumber = isset($input['card_number']) ? (string) $input['card_number'] : '';
        $digits = preg_replace('/\D/', '', $cardNumber);
        if ($cardNumber !== '' && (strlen($digits) < 12 || strlen($digits) > 19)) {
            throw new \InvalidArgumentException('card_number يجب أن يكون بين 12 و 19 رقمًا');
        }
        $cardLast4 = !empty($input['card_last4'])
            ? substr(preg_replace('/\D/', '', (string) $input['card_last4']), -4)
            : ($digits !== '' ? substr($digits, -4) : null);

        $decided = self::decideOutcome($input);
        $outcome = $decided['outcome'];
        $failureReason = $decided['failure_reason'];

        $require3ds = ($input['require_3ds'] ?? false) === true || $outcome === 'requires_3ds';
        $autoCapture = ($input['capture_immediately'] ?? false) === true || ($input['auto_capture'] ?? false) === true;

        $this->counter++;
        $id = sprintf('BMP-%06d', $this->counter);
        $now = gmdate('c');

        if ($outcome === 'timeout' || $failureReason !== null) {
            $status = 'failed';
        } elseif ($require3ds) {
            $status = 'pending';
        } elseif ($autoCapture) {
            $status = 'captured';
        } else {
            $status = 'authorized';
        }

        $payment = [
            'id' => $id,
            'gateway' => $gateway,
            'amount' => $amount,
            'currency' => $currency,
            'card_last4' => $cardLast4,
            'status' => $status,
            'failure_reason' => $outcome === 'timeout' ? 'timeout' : $failureReason,
            'requires_3ds' => $require3ds && $status === 'pending',
            'authorization_code' => $status === 'failed' ? null : 'AUTH-' . substr($id, 4),
            'captured_at' => $status === 'captured' ? $now : null,
            'refunded_at' => null,
            'refunded_amount' => 0,
            'metadata' => is_array($input['metadata'] ?? null) ? $input['metadata'] : [],
            'webhook_url' => isset($input['webhook_url']) ? (string) $input['webhook_url'] : null,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $this->payments[$id] = $payment;

        $this->attempts[] = [
            'id' => sprintf('ATT-%06d', count($this->attempts) + 1),
            'payment_id' => $id,
            'gateway' => $gateway,
            'amount' => $amount,
            'currency' => $currency,
            'card_last4' => $cardLast4,
            'status' => $status,
            'failure_reason' => $payment['failure_reason'],
            'duration_ms' => 0,
            'created_at' => $now,
        ];

        $event = $status === 'failed' ? 'payment.failed'
            : ($status === 'pending' ? 'payment.requires_3ds'
            : ($status === 'captured' ? 'payment.captured' : 'payment.authorized'));
        $this->queueWebhook($event, $payment);

        return $payment;
    }

    public function getPayment(string $id): ?array
    {
        return $this->payments[$id] ?? null;
    }

    /** تحصيل دفعة مصرّح بها (authorized -> captured). */
    public function capture(string $id): array
    {
        $payment = $this->requirePayment($id);
        if ($payment['status'] === 'pending' && $payment['requires_3ds']) {
            throw new \RuntimeException('الدفعة تتطلب إتمام 3DS أولًا');
        }
        if ($payment['status'] !== 'authorized') {
            throw new \RuntimeException("لا يمكن تحصيل دفعة بحالة {$payment['status']}");
        }
        $payment['status'] = 'captured';
        $payment['captured_at'] = gmdate('c');
        $payment['updated_at'] = gmdate('c');
        $this->payments[$id] = $payment;
        $this->queueWebhook('payment.captured', $payment);
        return $payment;
    }

    /** إتمام 3DS (pending -> authorized). */
    public function confirm3ds(string $id): array
    {
        $payment = $this->requirePayment($id);
        if ($payment['status'] !== 'pending' || !$payment['requires_3ds']) {
            throw new \RuntimeException('هذه الدفعة لا تتطلب 3DS');
        }
        $payment['status'] = 'authorized';
        $payment['requires_3ds'] = false;
        $payment['updated_at'] = gmdate('c');
        $this->payments[$id] = $payment;
        $this->queueWebhook('payment.authorized', $payment);
        return $payment;
    }

    /** استرجاع دفعة محصّلة (أو مصرّح بها) — كامل أو جزئي. */
    public function refund(string $id, ?float $amount = null): array
    {
        $payment = $this->requirePayment($id);
        if (!in_array($payment['status'], ['captured', 'authorized'], true)) {
            throw new \RuntimeException("لا يمكن استرجاع دفعة بحالة {$payment['status']}");
        }
        $refundAmount = $amount ?? $payment['amount'];
        $remaining = $payment['amount'] - $payment['refunded_amount'];
        if ($refundAmount <= 0 || $refundAmount > $remaining) {
            throw new \InvalidArgumentException('مبلغ الاسترجاع غير صالح');
        }
        $payment['refunded_amount'] += $refundAmount;
        $payment['refunded_at'] = gmdate('c');
        $payment['updated_at'] = gmdate('c');
        if ($payment['refunded_amount'] >= $payment['amount']) {
            $payment['status'] = 'refunded';
            $this->payments[$id] = $payment;
            $this->queueWebhook('payment.refunded', $payment);
        } else {
            $this->payments[$id] = $payment;
            $this->queueWebhook('payment.partially_refunded', $payment);
        }
        return $payment;
    }

    /** @return array<int,array> */
    public function attempts(?string $gateway = null, ?string $status = null): array
    {
        $list = array_reverse($this->attempts);
        if ($gateway !== null) {
            $list = array_values(array_filter($list, fn ($a) => $a['gateway'] === $gateway));
        }
        if ($status !== null) {
            $list = array_values(array_filter($list, fn ($a) => $a['status'] === $status));
        }
        return $list;
    }

    /** @return array<int,array> صندوق Webhook الصادر (محاكاة). */
    public function webhooks(): array
    {
        return array_reverse($this->webhooks);
    }

    private function requirePayment(string $id): array
    {
        $payment = $this->payments[$id] ?? null;
        if ($payment === null) {
            throw new \RuntimeException("لا توجد دفعة بالمعرّف {$id}");
        }
        return $payment;
    }

    private function normalizeGateway(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $g = strtolower(trim(str_replace(['-', ' '], '_', $value)));
        if ($g === 'applepay') {
            $g = 'apple_pay';
        }
        return in_array($g, self::GATEWAYS, true) ? $g : null;
    }

    private function queueWebhook(string $event, array $payment): array
    {
        $payload = [
            'event' => $event,
            'payment_id' => $payment['id'],
            'status' => $payment['status'],
            'amount' => $payment['amount'],
            'currency' => $payment['currency'],
            'gateway' => $payment['gateway'],
            'timestamp' => gmdate('c'),
        ];
        $entry = [
            'id' => sprintf('WHK-%06d', count($this->webhooks) + 1),
            'event' => $event,
            'payment_id' => $payment['id'],
            'webhook_url' => $payment['webhook_url'],
            'payload' => $payload,
            'signature' => WebhookSigner::sign($payload, $this->secret),
            'status' => 'delivered (simulated)',
            'created_at' => gmdate('c'),
            'delivered_at' => gmdate('c'),
            'note' => 'محاكاة فقط — لم يُرسل طلب شبكة فعلي.',
        ];
        $this->webhooks[] = $entry;
        return $entry;
    }
}
