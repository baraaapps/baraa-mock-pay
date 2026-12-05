# 💳 Baraa Mock Pay — براعة Mock Pay

**محاكي مدفوعات عربية للاختبار — بلا أموال حقيقية، بلا اعتماديات، بلا إنترنت.**

> ⚠️ **للاختبار والتطوير فقط.** هذا المشروع لا يعالج أموالًا حقيقية ولا يتصل بأي بوابة دفع فعلية. لا تستخدم بطاقات حقيقية أبدًا — استخدم بطاقات الاختبار أدناه فقط.

---

## 🇸🇦 العربية

### ما المشكلة؟

عند بناء متجر أو تطبيق عربي، تحتاج اختبار الدفع عبر **مدى و Apple Pay و Moyasar و HyperPay و Tap**: نجاح، رفض، رصيد غير كافٍ، بطاقة منتهية، مهلة (Timeout)، تحقق 3DS، تحصيل، استرجاع، و Webhook. البوابات الحقيقية تتطلب حسابات ومفاتيح وبيئة Sandbox معقدة — وكل بوابة تتصرف بشكل مختلف.

**الحل:** خادم محاكاة واحد يشغّل كل هذه السيناريوهات محليًا في أقل من دقيقة، بنفس الواجهة لكل البوابات، مع لوحة محاولات عربية و Webhook موقّع — وحزمة PHP/Laravel بنفس القواعد تمامًا.

### البدء في دقيقة واحدة

```bash
# 1) شغّل الخادم (Node 18+، بلا npm install — لا اعتماديات أصلًا)
node server.js
# → Baraa Mock Pay يعمل على http://localhost:3000

# 2) جرّب دفعة ناجحة (في طرفية أخرى)
curl -X POST http://localhost:3000/pay \
  -H 'Content-Type: application/json' \
  -d '{"gateway":"mada","amount":99,"currency":"SAR","card_number":"4242424242424242"}'

# 3) افتح لوحة المحاولات في المتصفح
#    http://localhost:3000/
```

### البوابات المدعومة

| البوابة | القيمة في `gateway` | ملاحظات |
|---|---|---|
| مدى | `mada` | البطاقات السعودية |
| Apple Pay | `apple_pay` | |
| Moyasar (ميسّر) | `moyasar` | |
| HyperPay | `hyperpay` | |
| Tap | `tap` | |

### بطاقات ورموز الاختبار

| البطاقة / الرمز | النتيجة |
|---|---|
| `4242424242424242` | ✅ نجاح |
| `4000000000000002` | ❌ `card_declined` — البطاقة مرفوضة |
| `4000000000009995` | ❌ `insufficient_funds` — رصيد غير كافٍ |
| `4000000000000069` | ❌ `expired` — بطاقة منتهية |
| `4000000000000000` | ❌ `invalid_card` — بطاقة غير صالحة |
| `4000000000009999` | ⏱️ `timeout` — مهلة |
| `4000000000003220` | 🔐 تتطلب 3DS — الحالة `pending` ثم `confirm-3ds` |
| `tok_success` / `tok_declined` / `tok_insufficient` / `tok_expired` / `tok_invalid` / `tok_timeout` / `tok_3ds` | نفس النتائج عبر حقل `test_token` بدل رقم البطاقة |

ويمكن أيضًا التحكم صراحةً:

```json
{ "gateway": "mada", "amount": 10, "scenario": "failure", "failure_reason": "insufficient_funds" }
{ "gateway": "mada", "amount": 10, "scenario": "timeout", "delay_ms": 300 }
{ "gateway": "mada", "amount": 10, "require_3ds": true }
{ "gateway": "mada", "amount": 10, "capture_immediately": true }
```

### تدفق حالات الدفعة

```
pending (3DS) → authorized → captured → refunded
                     ↓
                  failed (أي سبب فشل)
```

كل دفعة لها معرّف حتمي بالشكل `BMP-000001`، `BMP-000002`، …

### مرجع API

| الطريقة والمسار | الوصف |
|---|---|
| `GET /health` | حالة الخادم والبوابات وعدد الدفعات |
| `GET /` | لوحة المحاولات (HTML عربي RTL) |
| `POST /pay` | إنشاء دفعة: `{gateway, amount, currency: SAR\|EGP, card_number?, card_last4?, scenario?, failure_reason?, test_token?, delay_ms?, require_3ds?, capture_immediately?, webhook_url?, webhook_delay_ms?, metadata?}` — نجاح `201`، فشل `402`، مهلة `504`، مدخلات خاطئة `400` |
| `GET /payments/:id` | قراءة دفعة (غير موجودة: `404`) |
| `POST /payments/:id/capture` | تحصيل `authorized → captured` (قبل 3DS: `422`) |
| `POST /payments/:id/confirm-3ds` | إتمام 3DS `pending → authorized` |
| `POST /payments/:id/refund` | استرجاع كامل أو جزئي `{amount?}` — `captured/authorized → refunded` |
| `GET /attempts?gateway=&status=&limit=` | سجل كل المحاولات مع فلترة |
| `GET /webhooks?event=&payment_id=` | صندوق Webhook الصادر |

### Webhook والتوقيع

عند إنشاء دفعة مع `webhook_url` (أو دائمًا)، يسجّل الخادم حدثًا موقّعًا في صندوق الصادر — **محاكاة فقط، بلا طلب شبكة خارجي** — وتقرأه من `GET /webhooks`. ويمكن تأخيره:

```json
{ "gateway": "tap", "amount": 25, "webhook_url": "https://example.test/hook", "webhook_delay_ms": 2000 }
```

الحمولة:

```json
{ "event": "payment.captured", "payment_id": "BMP-000001", "status": "captured",
  "amount": 99, "currency": "SAR", "gateway": "mada", "timestamp": "2026-12-05T00:00:00.000Z" }
```

التوقيع `HMAC-SHA256` على نص JSON كما سيُرسل، بالسر المشترك (`MOCKPAY_WEBHOOK_SECRET` أو الافتراضي `baraa-mock-pay-test-secret`):

```js
// Node — الدالتان مصدّرتان من server.js
const { signWebhook, verifyWebhook } = require('./server.js');
verifyWebhook(payload, signature, secret); // true / false
```

```php
// PHP
use Baraa\MockPay\WebhookSigner;
WebhookSigner::verify($payload, $signature, $secret);
```

الأحداث: `payment.authorized`، `payment.captured`، `payment.failed`، `payment.refunded`، `payment.partially_refunded`، `payment.requires_3ds`.

### استخدام Laravel / PHP

الحزمة `baraa/mock-pay` — PHP خالص بلا اعتماد على Laravel في المنطق الأساسي، فتعمل مع `php` مباشرة:

```bash
composer require baraa/mock-pay
```

```php
use Baraa\MockPay\BaraaMockPayClient;
use Baraa\MockPay\MockPayGateway;

// أ) عميل يتحدث مع خادم Node
$client = new BaraaMockPayClient('http://localhost:3000', 'your-secret');
$payment = $client->pay(['gateway' => 'mada', 'amount' => 99, 'currency' => 'SAR',
    'card_number' => '4242424242424242']);
$client->capture($payment['id']);
$client->refund($payment['id']);
$client->attempts('mada', 'failed');

// ب) محاكي محلي بلا خادم — نفس القواعد تمامًا
$gateway = new MockPayGateway('your-secret');
$payment = $gateway->createPayment(['gateway' => 'mada', 'amount' => 99,
    'card_number' => '4000000000000002']); // failed / card_declined
```

التفاصيل الكاملة (ServiceProvider + config + استقبال Webhook) في [`examples/laravel/README.md`](examples/laravel/README.md).

### الأمثلة

- [`examples/node-client.js`](examples/node-client.js) — عميل Node كامل: `node examples/node-client.js`
- [`examples/curl.md`](examples/curl.md) — كل نقطة نهاية عبر curl
- [`examples/laravel/`](examples/laravel/) — ServiceProvider + config + دليل الاستخدام

### الاختبارات

```bash
npm test          # Node: node --test
php tests/run.php # PHP: مشغّل بسيط بلا PHPUnit
```

كل الاختبارات بلا شبكة خارجية وبلا اعتماديات.

---

## 🇬🇧 English

**Baraa Mock Pay** is an Arabic mock payment gateway for testing — no real money, no dependencies, no internet required.

A single local server simulates **mada, Apple Pay, Moyasar, HyperPay and Tap** with the same interface: success, declines (`card_declined`, `insufficient_funds`, `invalid_card`, `expired`), timeouts (simulated slow responses via `delay_ms`), 3DS (`pending` → `confirm-3ds` → `authorized`), capture, refund (full/partial), an attempts log (`GET /attempts`), and a signed delayed-webhook outbox (`GET /webhooks`, HMAC-SHA256 via a shared secret).

### Quick start

```bash
node server.js   # Node 18+, zero dependencies — no npm install needed
curl -X POST http://localhost:3000/pay \
  -H 'Content-Type: application/json' \
  -d '{"gateway":"mada","amount":99,"currency":"SAR","card_number":"4242424242424242"}'
# Open http://localhost:3000/ for the Arabic RTL attempts dashboard.
```

### Test cards

| Card | Outcome |
|---|---|
| `4242424242424242` | success |
| `4000000000000002` | `card_declined` |
| `4000000000009995` | `insufficient_funds` |
| `4000000000000069` | `expired` |
| `4000000000000000` | `invalid_card` |
| `4000000000009999` | `timeout` |
| `4000000000003220` | requires 3DS |

Or use `test_token` (`tok_success`, `tok_declined`, `tok_insufficient`, `tok_expired`, `tok_invalid`, `tok_timeout`, `tok_3ds`) or an explicit `scenario` (`success` / `failure` + `failure_reason` / `timeout`).

### API

`GET /health` · `POST /pay` · `GET /payments/:id` · `POST /payments/:id/capture` · `POST /payments/:id/confirm-3ds` · `POST /payments/:id/refund` · `GET /attempts` · `GET /webhooks` — see the Arabic reference above for full details. Payment IDs are deterministic: `BMP-000001`, `BMP-000002`, … Status flow: `pending → authorized → captured → refunded`, failures go to `failed`. Currencies: `SAR`, `EGP`.

### PHP / Laravel

```bash
composer require baraa/mock-pay
```

```php
$client = new Baraa\MockPay\BaraaMockPayClient('http://localhost:3000', 'your-secret');
$client->pay(['gateway' => 'mada', 'amount' => 99, 'currency' => 'SAR',
    'card_number' => '4242424242424242']);

// Or the pure-PHP simulator with identical rules — no server needed:
$gateway = new Baraa\MockPay\MockPayGateway('your-secret');
$gateway->createPayment(['gateway' => 'mada', 'amount' => 99,
    'card_number' => '4000000000000002']);
```

Full Laravel guide (ServiceProvider, config, webhook receiver): [`examples/laravel/README.md`](examples/laravel/README.md).

### Tests

```bash
npm test           # node --test
php tests/run.php  # plain PHP runner, no PHPUnit
```

### License

MIT — Copyright 2026 Baraa (براعة). See [LICENSE](LICENSE).
