<?php

declare(strict_types=1);

namespace Baraa\MockPay;

/**
 * Baraa Mock Pay — توقيع Webhook والتحقق منه (HMAC-SHA256).
 * نفس القاعدة في Node: التوقيع = HMAC-SHA256 على نص JSON كما سيُرسل.
 */
final class WebhookSigner
{
    public static function sign(array|string $payload, string $secret): string
    {
        $body = is_string($payload) ? $payload : json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return hash_hmac('sha256', (string) $body, $secret);
    }

    public static function verify(array|string $payload, string $signature, string $secret): bool
    {
        if ($signature === '') {
            return false;
        }
        return hash_equals(self::sign($payload, $secret), $signature);
    }
}
