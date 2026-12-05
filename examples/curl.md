# أمثلة curl — Baraa Mock Pay

شغّل الخادم أولًا:

```bash
node server.js
# يعمل على http://localhost:3000
```

## 1) الصحة

```bash
curl http://localhost:3000/health
```

## 2) دفع ناجح — مدى

```bash
curl -X POST http://localhost:3000/pay \
  -H 'Content-Type: application/json' \
  -d '{"gateway":"mada","amount":99,"currency":"SAR","card_number":"4242424242424242"}'
# → 201 { "payment": { "id": "BMP-000001", "status": "authorized", ... } }
```

## 3) قراءة دفعة

```bash
curl http://localhost:3000/payments/BMP-000001
```

## 4) تحصيل ثم استرجاع

```bash
curl -X POST http://localhost:3000/payments/BMP-000001/capture \
  -H 'Content-Type: application/json' -d '{}'

curl -X POST http://localhost:3000/payments/BMP-000001/refund \
  -H 'Content-Type: application/json' -d '{}'

# استرجاع جزئي:
curl -X POST http://localhost:3000/payments/BMP-000001/refund \
  -H 'Content-Type: application/json' -d '{"amount":40}'
```

## 5) دفع مرفوض — بطاقة تنتهي بـ 0002

```bash
curl -X POST http://localhost:3000/pay \
  -H 'Content-Type: application/json' \
  -d '{"gateway":"moyasar","amount":10,"currency":"SAR","card_number":"4000000000000002"}'
# → 402 { "payment": { "status": "failed", "failure_reason": "card_declined" } }
```

## 6) رصيد غير كافٍ عبر السيناريو

```bash
curl -X POST http://localhost:3000/pay \
  -H 'Content-Type: application/json' \
  -d '{"gateway":"hyperpay","amount":10,"currency":"SAR","scenario":"failure","failure_reason":"insufficient_funds"}'
```

## 7) مهلة (Timeout) — يتأخر 300ms ثم 504

```bash
curl -X POST http://localhost:3000/pay \
  -H 'Content-Type: application/json' \
  -d '{"gateway":"mada","amount":10,"scenario":"timeout","delay_ms":300}'
```

## 8) 3DS

```bash
curl -X POST http://localhost:3000/pay \
  -H 'Content-Type: application/json' \
  -d '{"gateway":"apple_pay","amount":75,"currency":"SAR","card_number":"4000000000003220"}'
# → status: pending, requires_3ds: true

curl -X POST http://localhost:3000/payments/BMP-000002/confirm-3ds \
  -H 'Content-Type: application/json' -d '{}'
```

## 9) سجل المحاولات (مع فلاتر)

```bash
curl 'http://localhost:3000/attempts?gateway=mada&status=failed&limit=20'
```

## 10) صندوق Webhook الصادر

```bash
curl 'http://localhost:3000/webhooks?payment_id=BMP-000001'
```

## 11) Webhook متأخر

```bash
curl -X POST http://localhost:3000/pay \
  -H 'Content-Type: application/json' \
  -d '{"gateway":"tap","amount":25,"currency":"SAR","card_number":"4242424242424242","webhook_url":"https://example.test/hook","webhook_delay_ms":2000}'
# انتظر ثانيتين ثم:
curl 'http://localhost:3000/webhooks'
```
