<?php

declare(strict_types=1);

/**
 * اختبارات PHP لـ Baraa Mock Pay — مشغّل بسيط بلا PHPUnit وبلا شبكة.
 * التشغيل: php tests/run.php
 * يخرج بعدد الناجح/الفاشل، ويعيد كود خروج غير صفري عند أي فشل.
 */

require __DIR__ . '/../src/WebhookSigner.php';
require __DIR__ . '/../src/MockPayGateway.php';
require __DIR__ . '/../src/BaraaMockPayClient.php';

use Baraa\MockPay\BaraaMockPayClient;
use Baraa\MockPay\MockPayGateway;
use Baraa\MockPay\WebhookSigner;

$passed = 0;
$failed = 0;
$failures = [];

function check(string $name, bool $ok, string $detail = ''): void
{
    global $passed, $failed, $failures;
    if ($ok) {
        $passed++;
        echo "  ✓ {$name}\n";
    } else {
        $failed++;
        $failures[] = $name . ($detail !== '' ? " — {$detail}" : '');
        echo "  ✗ {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

function expectException(string $name, callable $fn, string $needle = ''): void
{
    try {
        $fn();
        check($name, false, 'لم يُرمَ أي استثناء');
    } catch (\Throwable $e) {
        check($name, $needle === '' || str_contains($e->getMessage(), $needle));
    }
}

echo "Baraa Mock Pay — PHP tests\n";

// ---------- المحاكي: النجاح ----------
echo "المحاكي (MockPayGateway):\n";
$g = new MockPayGateway('php-test-secret');
$p = $g->createPayment(['gateway' => 'mada', 'amount' => 99, 'currency' => 'SAR', 'card_number' => '4242424242424242']);
check('دفع ناجح يرجع authorized ومعرّف BMP-XXXXXX', $p['status'] === 'authorized' && preg_match('/^BMP-\d{6}$/', $p['id']) === 1, $p['id'] . ' / ' . $p['status']);
check('بطاقة ناجحة: failure_reason فارغ و card_last4 = 4242', $p['failure_reason'] === null && $p['card_last4'] === '4242');

$p2 = $g->createPayment(['gateway' => 'tap', 'amount' => 50, 'currency' => 'EGP', 'card_number' => '4242424242424242', 'capture_immediately' => true]);
check('تحصيل فوري يرجع captured وعملة EGP', $p2['status'] === 'captured' && $p2['currency'] === 'EGP');

// ---------- المحاكي: قواعد البطاقات ----------
$d = $g->createPayment(['gateway' => 'moyasar', 'amount' => 10, 'card_number' => '4000000000000002']);
check('بطاقة 0002 ترفض card_declined', $d['status'] === 'failed' && $d['failure_reason'] === 'card_declined');
$i = $g->createPayment(['gateway' => 'mada', 'amount' => 10, 'card_number' => '4000000000009995']);
check('بطاقة 9995 ترفض insufficient_funds', $i['failure_reason'] === 'insufficient_funds');
$e = $g->createPayment(['gateway' => 'mada', 'amount' => 10, 'card_number' => '4000000000000069']);
check('بطاقة 0069 ترفض expired', $e['failure_reason'] === 'expired');
$inv = $g->createPayment(['gateway' => 'mada', 'amount' => 10, 'card_number' => '4000000000000000']);
check('بطاقة 0000 ترفض invalid_card', $inv['failure_reason'] === 'invalid_card');
$t = $g->createPayment(['gateway' => 'mada', 'amount' => 10, 'card_number' => '4000000000009999']);
check('بطاقة 9999 مهلة timeout', $t['status'] === 'failed' && $t['failure_reason'] === 'timeout');
$tok = $g->createPayment(['gateway' => 'hyperpay', 'amount' => 10, 'test_token' => 'tok_declined']);
check('رمز tok_declined يرفض', $tok['failure_reason'] === 'card_declined');
$sc = $g->createPayment(['gateway' => 'mada', 'amount' => 10, 'scenario' => 'failure', 'failure_reason' => 'insufficient_funds']);
check('سيناريو failure/insufficient_funds', $sc['failure_reason'] === 'insufficient_funds');

// ---------- المحاكي: التحقق من المدخلات ----------
expectException('بوابة غير صالحة ترفض', fn () => $g->createPayment(['gateway' => 'nope', 'amount' => 10]), 'gateway');
expectException('مبلغ صفر يرفض', fn () => $g->createPayment(['gateway' => 'mada', 'amount' => 0]), 'amount');
expectException('عملة USD ترفض', fn () => $g->createPayment(['gateway' => 'mada', 'amount' => 10, 'currency' => 'USD']), 'currency');

// ---------- المحاكي: 3DS والتحصيل والاسترجاع ----------
$three = $g->createPayment(['gateway' => 'apple_pay', 'amount' => 75, 'card_number' => '4000000000003220']);
check('بطاقة 3220 تعلّق pending مع requires_3ds', $three['status'] === 'pending' && $three['requires_3ds'] === true);
expectException('تحصيل قبل 3DS يرفض', fn () => $g->capture($three['id']), '3DS');
$confirmed = $g->confirm3ds($three['id']);
check('confirm3ds يحوّل إلى authorized', $confirmed['status'] === 'authorized' && $confirmed['requires_3ds'] === false);
$captured = $g->capture($three['id']);
check('capture يحوّل إلى captured', $captured['status'] === 'captured' && $captured['captured_at'] !== null);
expectException('تحصيل مكرر يرفض', fn () => $g->capture($three['id']), 'captured');
$refunded = $g->refund($three['id']);
check('refund كامل يحوّل إلى refunded', $refunded['status'] === 'refunded' && $refunded['refunded_amount'] == 75);
expectException('استرجاع مكرر يرفض', fn () => $g->refund($three['id']), 'refunded');

$partial = $g->createPayment(['gateway' => 'mada', 'amount' => 100, 'card_number' => '4242424242424242', 'capture_immediately' => true]);
$pr = $g->refund($partial['id'], 40.0);
check('استرجاع جزئي يبقي captured مع refunded_amount=40', $pr['status'] === 'captured' && $pr['refunded_amount'] == 40.0);
expectException('استرجاع دفعة فاشلة يرفض', fn () => $g->refund($d['id']), 'failed');
check('getPayment يرجع الدفعة، وغير الموجودة null', $g->getPayment($p['id'])['id'] === $p['id'] && $g->getPayment('BMP-999999') === null);

// ---------- المحاكي: المحاولات والـ Webhooks ----------
$atts = $g->attempts('mada', 'failed');
check('attempts() يصفّي حسب البوابة والحالة', count($atts) >= 1 && array_reduce($atts, fn ($c, $a) => $c && $a['gateway'] === 'mada' && $a['status'] === 'failed', true));
$wh = $g->webhooks();
check('webhooks() يسجّل أحداثًا لكل دفعة', count($wh) >= 1);
$first = $wh[count($wh) - 1]; // الأقدم
check('توقيع Webhook في المحاكي صحيح', WebhookSigner::verify($first['payload'], $first['signature'], 'php-test-secret'));

// ---------- WebhookSigner ----------
echo "توقيع Webhook (WebhookSigner):\n";
$payload = ['event' => 'payment.authorized', 'payment_id' => 'BMP-000001', 'amount' => 99];
$sig = WebhookSigner::sign($payload, 's3cret');
check('sign يُنتج HMAC-SHA256 سداسيًا (64 حرفًا)', preg_match('/^[0-9a-f]{64}$/', $sig) === 1);
check('verify يقبل التوقيع الصحيح', WebhookSigner::verify($payload, $sig, 's3cret'));
check('verify يرفض التوقيع المزوّر', !WebhookSigner::verify($payload, str_repeat('0', 64), 's3cret'));
check('verify يرفض عند تغيير الحمولة', !WebhookSigner::verify(['event' => 'payment.authorized', 'payment_id' => 'BMP-000001', 'amount' => 1], $sig, 's3cret'));
check('verify يرفض عند تغيير السر', !WebhookSigner::verify($payload, $sig, 'wrong-secret'));

// ---------- العميل: منطق بلا شبكة (معالج HTTP مزيف) ----------
echo "العميل (BaraaMockPayClient — معالج مزيف، بلا شبكة):\n";
$calls = [];
$fake = function (string $method, string $url, ?array $data) use (&$calls): array {
    $calls[] = [$method, $url, $data];
    if ($method === 'POST' && str_ends_with($url, '/pay')) {
        return ['status' => 201, 'body' => ['payment' => [
            'id' => 'BMP-000001', 'gateway' => $data['gateway'], 'amount' => $data['amount'],
            'currency' => 'SAR', 'status' => 'authorized', 'card_last4' => '4242',
        ]]];
    }
    if ($method === 'GET' && str_contains($url, '/payments/BMP-000001')) {
        return ['status' => 200, 'body' => ['payment' => ['id' => 'BMP-000001', 'status' => 'captured']]];
    }
    if ($method === 'POST' && str_contains($url, '/refund')) {
        return ['status' => 200, 'body' => ['payment' => ['id' => 'BMP-000001', 'status' => 'refunded', 'refunded_amount' => 99]]];
    }
    if ($method === 'GET' && str_contains($url, '/attempts')) {
        return ['status' => 200, 'body' => ['attempts' => [['payment_id' => 'BMP-000001', 'status' => 'authorized']], 'total' => 1]];
    }
    return ['status' => 404, 'body' => ['error' => 'not_found']];
};
$client = new BaraaMockPayClient('http://localhost:3000', 'php-test-secret', 5, $fake);
$cp = $client->pay(['gateway' => 'mada', 'amount' => 99, 'currency' => 'SAR', 'card_number' => '4242424242424242']);
check('pay() يرسل POST /pay ويعيد الدفعة', $cp['id'] === 'BMP-000001' && $cp['status'] === 'authorized');
check('pay() أرسل المسار والجسم الصحيحين', $calls[0][0] === 'POST' && str_ends_with($calls[0][1], '/pay') && $calls[0][2]['gateway'] === 'mada');
$cg = $client->getPayment('BMP-000001');
check('getPayment() يرجع الدفعة', $cg['status'] === 'captured');
$cr = $client->refund('BMP-000001');
check('refund() يرجع refunded', $cr['status'] === 'refunded');
$ca = $client->attempts('mada', 'authorized');
check('attempts() يرجع قائمة المحاولات', count($ca) === 1 && $ca[0]['payment_id'] === 'BMP-000001');
check('verifyWebhookSignature في العميل يعمل', $client->verifyWebhookSignature($payload, $sig) === false // السر مختلف عن s3cret
    && (new BaraaMockPayClient('http://localhost:3000', 's3cret', 5, $fake))->verifyWebhookSignature($payload, $sig));

// عميل يتلقى خطأ من الخادم: يجب أن يرمي استثناءً واضحًا
$errClient = new BaraaMockPayClient('http://localhost:3000', 'x', 5, fn () => ['status' => 402, 'body' => ['error' => 'card_declined', 'message' => 'البطاقة مرفوضة']]);
expectException('pay() مع خطأ من الخادم يرمي استثناءً', fn () => $errClient->pay(['gateway' => 'mada', 'amount' => 10]), 'card_declined');

// ---------- النتيجة ----------
echo "\nالنتيجة: {$passed} ناجح، {$failed} فاشل\n";
if ($failed > 0) {
    echo "الفشل:\n";
    foreach ($failures as $f) {
        echo "  - {$f}\n";
    }
    exit(1);
}
echo "كل اختبارات PHP ناجحة ✓\n";
exit(0);
