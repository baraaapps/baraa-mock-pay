# استخدام Baraa Mock Pay في Laravel

> للاختبار فقط — لا أموال حقيقية.

## التثبيت

```bash
composer require baraa/mock-pay
node server.js   # في طرفية منفصلة — خادم المحاكاة على http://localhost:3000
```

## 1) الإعداد

انسخ الملفين من هذا المجلد إلى تطبيقك:

```bash
cp examples/laravel/config/mock-pay.php config/mock-pay.php
cp examples/laravel/MockPayServiceProvider.php app/Providers/MockPayServiceProvider.php
```

وسجّل الـ Provider في `bootstrap/providers.php` (Laravel 11+) أو في `config/app.php`:

```php
Baraa\MockPay\Laravel\MockPayServiceProvider::class,
```

وأضف في `.env`:

```env
MOCKPAY_BASE_URL=http://localhost:3000
MOCKPAY_WEBHOOK_SECRET=baraa-mock-pay-test-secret
```

## 2) دفع من Controller

```php
<?php

use Baraa\MockPay\BaraaMockPayClient;
use Illuminate\Http\Request;

class CheckoutController extends Controller
{
    public function pay(Request $request, BaraaMockPayClient $mockPay)
    {
        $payment = $mockPay->pay([
            'gateway' => 'mada',
            'amount' => 99,
            'currency' => 'SAR',
            'card_number' => '4242424242424242', // بطاقة اختبار ناجحة
        ]);

        // $payment['id'] مثل BMP-000001، و $payment['status'] = authorized
        return response()->json($payment);
    }
}
```

## 3) تحصيل واسترجاع

```php
$mockPay->capture($paymentId);          // authorized -> captured
$mockPay->refund($paymentId);           // كامل
$mockPay->refund($paymentId, 40.0);     // جزئي
$mockPay->confirm3ds($paymentId);       // بعد pending + requires_3ds
$mockPay->getPayment($paymentId);
$mockPay->attempts('mada', 'failed');   // سجل المحاولات مع فلترة
```

## 4) استقبال Webhook والتحقق من توقيعه

```php
<?php

use Baraa\MockPay\BaraaMockPayClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::post('/webhooks/mock-pay', function (Request $request, BaraaMockPayClient $mockPay) {
    $signature = (string) $request->header('X-MockPay-Signature', '');

    if (! $mockPay->verifyWebhookSignature($request->getContent(), $signature)) {
        abort(401, 'توقيع Webhook غير صالح');
    }

    $payload = $request->json()->all();
    // $payload['event'] مثل payment.captured
    // $payload['payment_id']، $payload['status']، $payload['amount']...

    return response()->json(['ok' => true]);
});
```

> ملاحظة: الخادم المحلي لا يرسل طلب HTTP حقيقي إلى `webhook_url` — بل يسجّل
> الـ Webhook الموقّع في صندوق الصادر، وتقرأه من `GET /webhooks`. استخدم
> الـ `signature` هناك للتحقق بنفس الدالة أعلاه.

## 5) المحاكي المحلي بلا خادم (PHP خالص)

إن لم ترد تشغيل خادم Node أصلًا، استخدم المحاكي مباشرة — نفس القواعد:

```php
use Baraa\MockPay\MockPayGateway;

$gateway = new MockPayGateway(config('mock-pay.webhook_secret'));
$payment = $gateway->createPayment([
    'gateway' => 'mada',
    'amount' => 99,
    'currency' => 'SAR',
    'card_number' => '4000000000000002', // مرفوضة
]);
// $payment['status'] = failed، $payment['failure_reason'] = card_declined

$gateway->capture($payment['id']);
$gateway->refund($payment['id']);
$gateway->attempts('mada', 'failed');
$gateway->webhooks();
```
