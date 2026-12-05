'use strict';
/**
 * مثال عميل Node لـ Baraa Mock Pay — بلا اعتماديات (fetch المدمج في Node 18+).
 * التشغيل:
 *   1) node server.js            (في طرفية أخرى)
 *   2) node examples/node-client.js
 */
const BASE = process.env.MOCKPAY_BASE_URL || 'http://localhost:3000';

async function call(path, options = {}) {
  const res = await fetch(BASE + path, {
    ...options,
    headers: { 'Content-Type': 'application/json', ...(options.headers || {}) },
    body: options.body ? JSON.stringify(options.body) : undefined,
  });
  const body = await res.json().catch(() => ({}));
  return { status: res.status, body };
}

async function main() {
  console.log('== 1) الصحة ==');
  console.log(await call('/health'));

  console.log('\n== 2) دفع ناجح — مدى ==');
  const ok = await call('/pay', {
    method: 'POST',
    body: { gateway: 'mada', amount: 99, currency: 'SAR', card_number: '4242424242424242' },
  });
  console.log(ok.status, ok.body.payment);
  const id = ok.body.payment.id;

  console.log('\n== 3) تحصيل الدفعة ==');
  console.log(await call(`/payments/${id}/capture`, { method: 'POST', body: {} }));

  console.log('\n== 4) استرجاع الدفعة ==');
  console.log(await call(`/payments/${id}/refund`, { method: 'POST', body: {} }));

  console.log('\n== 5) دفع مرفوض — بطاقة 0002 ==');
  console.log(await call('/pay', {
    method: 'POST',
    body: { gateway: 'moyasar', amount: 10, currency: 'SAR', card_number: '4000000000000002' },
  }));

  console.log('\n== 6) دفع يتطلب 3DS — بطاقة 3220 ==');
  const tds = await call('/pay', {
    method: 'POST',
    body: { gateway: 'apple_pay', amount: 75, currency: 'SAR', card_number: '4000000000003220' },
  });
  console.log(tds.status, tds.body.payment);
  console.log(await call(`/payments/${tds.body.payment.id}/confirm-3ds`, { method: 'POST', body: {} }));

  console.log('\n== 7) Webhook متأخر (بعد ثانيتين) ==');
  const delayed = await call('/pay', {
    method: 'POST',
    body: {
      gateway: 'tap', amount: 25, currency: 'SAR', card_number: '4242424242424242',
      webhook_url: 'https://example.test/hook', webhook_delay_ms: 2000,
    },
  });
  console.log('الدفعة:', delayed.body.payment.id, '— انتظر ثانيتين ثم افتح /webhooks');
  await new Promise((r) => setTimeout(r, 2100));
  console.log(await call(`/webhooks?payment_id=${delayed.body.payment.id}`));

  console.log('\n== 8) سجل المحاولات ==');
  const attempts = await call('/attempts?limit=5');
  console.log('الإجمالي:', attempts.body.total);
}

main().catch((e) => { console.error(e); process.exit(1); });
