'use strict';
/**
 * اختبارات خادم Baraa Mock Pay — node:test فقط، بلا اعتماديات وبلا شبكة خارجية.
 * التشغيل: npm test  (أو: node --test)
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const { createMockPayServer, signWebhook, verifyWebhook } = require('../server.js');

let base;
let server;

test.before(async () => {
  server = createMockPayServer({ webhookSecret: 'test-secret-123' });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  base = `http://127.0.0.1:${server.address().port}`;
});

test.after(async () => {
  await new Promise((resolve) => server.close(resolve));
});

async function req(path, options = {}) {
  const res = await fetch(base + path, {
    ...options,
    headers: { 'Content-Type': 'application/json', ...(options.headers || {}) },
    body: options.body ? JSON.stringify(options.body) : undefined,
  });
  const body = await res.json().catch(() => ({}));
  return { status: res.status, body };
}

async function pay(body) {
  return req('/pay', { method: 'POST', body });
}

test('الصحة: GET /health يرجع ok وقائمة البوابات', async () => {
  const { status, body } = await req('/health');
  assert.equal(status, 200);
  assert.equal(body.status, 'ok');
  assert.equal(body.service, 'baraa-mock-pay');
  assert.deepEqual(body.gateways, ['mada', 'apple_pay', 'moyasar', 'hyperpay', 'tap']);
});

test('نجاح: دفع مدى ببطاقة صالحة يرجع authorized ومعرّف BMP-XXXXXX', async () => {
  const { status, body } = await pay({ gateway: 'mada', amount: 99, currency: 'SAR', card_number: '4242424242424242' });
  assert.equal(status, 201);
  assert.match(body.payment.id, /^BMP-\d{6}$/);
  assert.equal(body.payment.status, 'authorized');
  assert.equal(body.payment.gateway, 'mada');
  assert.equal(body.payment.amount, 99);
  assert.equal(body.payment.currency, 'SAR');
  assert.equal(body.payment.card_last4, '4242');
  assert.equal(body.payment.failure_reason, null);
});

test('نجاح: تحصيل فوري capture_immediately يرجع captured', async () => {
  const { status, body } = await pay({ gateway: 'tap', amount: 50, currency: 'EGP', card_number: '4242424242424242', capture_immediately: true });
  assert.equal(status, 201);
  assert.equal(body.payment.status, 'captured');
  assert.equal(body.payment.currency, 'EGP');
  assert.ok(body.payment.captured_at);
});

test('رفض: بطاقة تنتهي بـ 0002 ترفض card_declined مع 402', async () => {
  const { status, body } = await pay({ gateway: 'moyasar', amount: 10, currency: 'SAR', card_number: '4000000000000002' });
  assert.equal(status, 402);
  assert.equal(body.payment.status, 'failed');
  assert.equal(body.payment.failure_reason, 'card_declined');
});

test('فشل: scenario=failure مع insufficient_funds', async () => {
  const { status, body } = await pay({ gateway: 'hyperpay', amount: 10, currency: 'SAR', scenario: 'failure', failure_reason: 'insufficient_funds' });
  assert.equal(status, 402);
  assert.equal(body.payment.failure_reason, 'insufficient_funds');
});

test('فشل: بطاقة منتهية (0069) وبطاقة غير صالحة (0000)', async () => {
  const expired = await pay({ gateway: 'mada', amount: 10, card_number: '4000000000000069' });
  assert.equal(expired.body.payment.failure_reason, 'expired');
  const invalid = await pay({ gateway: 'mada', amount: 10, card_number: '4000000000000000' });
  assert.equal(invalid.body.payment.failure_reason, 'invalid_card');
});

test('تحقق المدخلات: بوابة غير صالحة ومبلغ غير صالح وعملة غير صالحة ترجع 400', async () => {
  assert.equal((await pay({ gateway: 'nope', amount: 10 })).status, 400);
  assert.equal((await pay({ gateway: 'mada', amount: 0 })).status, 400);
  assert.equal((await pay({ gateway: 'mada', amount: -5 })).status, 400);
  assert.equal((await pay({ gateway: 'mada', amount: 10, currency: 'USD' })).status, 400);
  assert.equal((await pay({ amount: 10 })).status, 400);
});

test('مهلة: scenario=timeout يتأخر delay_ms ثم يرجع 504 ودفعة failed/timeout', async () => {
  const started = Date.now();
  const { status, body } = await pay({ gateway: 'mada', amount: 10, scenario: 'timeout', delay_ms: 300 });
  const elapsed = Date.now() - started;
  assert.ok(elapsed >= 300, `تأخر ${elapsed}ms فقط، المتوقع >= 300`);
  assert.equal(status, 504);
  assert.equal(body.error, 'timeout');
  assert.equal(body.payment.status, 'failed');
  assert.equal(body.payment.failure_reason, 'timeout');
});

test('3DS: بطاقة 3220 تعلّق pending ثم confirm-3ds ثم capture', async () => {
  const created = await pay({ gateway: 'apple_pay', amount: 75, card_number: '4000000000003220' });
  assert.equal(created.body.payment.status, 'pending');
  assert.equal(created.body.payment.requires_3ds, true);
  const id = created.body.payment.id;

  const captureTooEarly = await req(`/payments/${id}/capture`, { method: 'POST', body: {} });
  assert.equal(captureTooEarly.status, 422);
  assert.equal(captureTooEarly.body.error, 'requires_3ds');

  const confirmed = await req(`/payments/${id}/confirm-3ds`, { method: 'POST', body: {} });
  assert.equal(confirmed.status, 200);
  assert.equal(confirmed.body.payment.status, 'authorized');

  const captured = await req(`/payments/${id}/capture`, { method: 'POST', body: {} });
  assert.equal(captured.status, 200);
  assert.equal(captured.body.payment.status, 'captured');
});

test('استرجاع: دفع محصّل ثم refund يرجع refunded، والاسترجاع الثاني 422', async () => {
  const created = await pay({ gateway: 'mada', amount: 120, card_number: '4242424242424242', capture_immediately: true });
  const id = created.body.payment.id;
  const refunded = await req(`/payments/${id}/refund`, { method: 'POST', body: {} });
  assert.equal(refunded.status, 200);
  assert.equal(refunded.body.payment.status, 'refunded');
  assert.equal(refunded.body.payment.refunded_amount, 120);
  const again = await req(`/payments/${id}/refund`, { method: 'POST', body: {} });
  assert.equal(again.status, 422);
});

test('استرجاع جزئي: يبقي الحالة captured مع refunded_amount', async () => {
  const created = await pay({ gateway: 'mada', amount: 100, card_number: '4242424242424242', capture_immediately: true });
  const id = created.body.payment.id;
  const refunded = await req(`/payments/${id}/refund`, { method: 'POST', body: { amount: 40 } });
  assert.equal(refunded.body.payment.status, 'captured');
  assert.equal(refunded.body.payment.refunded_amount, 40);
});

test('قراءة دفعة: GET /payments/:id موجودة، وغير الموجودة 404', async () => {
  const created = await pay({ gateway: 'tap', amount: 5, card_number: '4242424242424242' });
  const id = created.body.payment.id;
  const found = await req(`/payments/${id}`);
  assert.equal(found.status, 200);
  assert.equal(found.body.payment.id, id);
  const missing = await req('/payments/BMP-999999');
  assert.equal(missing.status, 404);
});

test('المحاولات: GET /attempts يصفّي حسب البوابة والحالة', async () => {
  await pay({ gateway: 'mada', amount: 1, card_number: '4242424242424242' });
  await pay({ gateway: 'mada', amount: 1, card_number: '4000000000000002' });
  const all = await req('/attempts?limit=200');
  assert.ok(all.body.total >= 2);
  const madaFailed = await req('/attempts?gateway=mada&status=failed&limit=200');
  assert.ok(madaFailed.body.attempts.length >= 1);
  assert.ok(madaFailed.body.attempts.every((a) => a.gateway === 'mada' && a.status === 'failed'));
});

test('Webhook: التوقيع HMAC-SHA256 صحيح في الـ Outbox، والمزوّر مرفوض', async () => {
  const created = await pay({ gateway: 'mada', amount: 33, card_number: '4242424242424242', webhook_url: 'https://example.test/hook' });
  const id = created.body.payment.id;
  // الـ Outbox فوري (webhook_delay_ms الافتراضي 0) — مع إعادة محاولة قصيرة للأمان.
  let entry;
  for (let i = 0; i < 10 && !entry; i++) {
    const res = await req(`/webhooks?payment_id=${id}`);
    entry = res.body.webhooks.find((w) => w.event === 'payment.authorized');
    if (!entry) await new Promise((r) => setTimeout(r, 100));
  }
  assert.ok(entry, 'لم يظهر Webhook في /webhooks');
  assert.equal(entry.payload.payment_id, id);
  assert.equal(entry.signature, signWebhook(entry.payload, 'test-secret-123'));
  assert.equal(verifyWebhook(entry.payload, entry.signature, 'test-secret-123'), true);
  assert.equal(verifyWebhook(entry.payload, '0'.repeat(64), 'test-secret-123'), false);
  assert.equal(verifyWebhook({ ...entry.payload, amount: 9999 }, entry.signature, 'test-secret-123'), false);
});
