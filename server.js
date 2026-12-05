'use strict';
/**
 * Baraa Mock Pay — baraa-mock-pay
 * محاكي مدفوعات عربية للاختبار: مدى، Apple Pay، Moyasar، HyperPay، Tap.
 * Node.js بلا أي اعتماديات خارجية (built-in modules فقط) — يعمل دون إنترنت.
 *
 * الاستخدام:
 *   node server.js            # يشغّل على PORT (الافتراضي 3000)
 *   MOCKPAY_WEBHOOK_SECRET=... PORT=3000 node server.js
 */

const http = require('node:http');
const crypto = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');

const VERSION = '1.0.0';

const GATEWAYS = ['mada', 'apple_pay', 'moyasar', 'hyperpay', 'tap'];

const GATEWAY_LABELS = {
  mada: 'مدى',
  apple_pay: 'Apple Pay',
  moyasar: 'ميسّر (Moyasar)',
  hyperpay: 'HyperPay',
  tap: 'Tap',
};

/** بطاقات الاختبار — نفس الجدول في README.md وفي src/MockPayGateway.php */
const TEST_CARDS = [
  { card: '4242424242424242', last4: '4242', outcome: 'success', note: 'نجاح' },
  { card: '4000000000000002', last4: '0002', outcome: 'card_declined', note: 'البطاقة مرفوضة' },
  { card: '4000000000009995', last4: '9995', outcome: 'insufficient_funds', note: 'رصيد غير كافٍ' },
  { card: '4000000000000069', last4: '0069', outcome: 'expired', note: 'بطاقة منتهية' },
  { card: '4000000000000000', last4: '0000', outcome: 'invalid_card', note: 'بطاقة غير صالحة' },
  { card: '4000000000009999', last4: '9999', outcome: 'timeout', note: 'مهلة (Timeout)' },
  { card: '4000000000003220', last4: '3220', outcome: 'requires_3ds', note: 'تتطلب 3DS' },
];

const FAILURE_REASONS = ['insufficient_funds', 'card_declined', 'invalid_card', 'expired', 'timeout'];

/** قواعد المحاكي من رقم البطاقة: آخر 4 أرقام تحدد النتيجة. */
const CARD_RULES = {
  '0002': 'card_declined',
  '9995': 'insufficient_funds',
  '0069': 'expired',
  '0000': 'invalid_card',
  '9999': 'timeout',
  '3220': 'requires_3ds',
};

/** رموز اختبار (Test Tokens) — بديل عن رقم البطاقة. */
const TEST_TOKENS = {
  tok_success: 'success',
  tok_declined: 'card_declined',
  tok_insufficient: 'insufficient_funds',
  tok_expired: 'expired',
  tok_invalid: 'invalid_card',
  tok_timeout: 'timeout',
  tok_3ds: 'requires_3ds',
};

function defaultSecret() {
  return process.env.MOCKPAY_WEBHOOK_SECRET || 'baraa-mock-pay-test-secret';
}

/** توقيع الـ Webhook: HMAC-SHA256 على نص JSON كما سيُرسل. */
function signWebhook(payload, secret) {
  const s = secret || defaultSecret();
  const body = typeof payload === 'string' ? payload : JSON.stringify(payload);
  return crypto.createHmac('sha256', s).update(body, 'utf8').digest('hex');
}

/** التحقق من توقيع الـ Webhook (مقارنة آمنة زمنيًا). */
function verifyWebhook(payload, signature, secret) {
  if (!signature || typeof signature !== 'string') return false;
  const expected = signWebhook(payload, secret);
  const a = Buffer.from(expected, 'utf8');
  const b = Buffer.from(signature, 'utf8');
  if (a.length !== b.length) return false;
  return crypto.timingSafeEqual(a, b);
}

function normalizeGateway(value) {
  if (!value || typeof value !== 'string') return null;
  const g = value.trim().toLowerCase().replace(/[-\s]/g, '_');
  if (g === 'applepay') return 'apple_pay';
  return GATEWAYS.includes(g) ? g : null;
}

/**
 * تحديد نتيجة الدفع من المدخلات.
 * الأولوية: scenario الصريح > قاعدة رقم البطاقة > test_token > النجاح الافتراضي.
 * تُرجع { outcome: 'success'|'card_declined'|...|'requires_3ds'|'timeout', failure_reason }
 */
function decideOutcome(body) {
  const b = body || {};
  let outcome = null;

  if (typeof b.scenario === 'string' && b.scenario) {
    const s = b.scenario.trim().toLowerCase();
    if (s === 'success') outcome = 'success';
    else if (s === 'failure') outcome = b.failure_reason && FAILURE_REASONS.includes(b.failure_reason) ? b.failure_reason : 'card_declined';
    else if (s === 'timeout') outcome = 'timeout';
    else if (s === 'requires_3ds' || s === '3ds') outcome = 'requires_3ds';
    else if (FAILURE_REASONS.includes(s)) outcome = s;
  }
  if (!outcome && typeof b.test_token === 'string' && TEST_TOKENS[b.test_token]) {
    outcome = TEST_TOKENS[b.test_token];
  }
  if (!outcome && typeof b.card_number === 'string' && b.card_number.replace(/\D/g, '').length >= 4) {
    const last4 = b.card_number.replace(/\D/g, '').slice(-4);
    if (CARD_RULES[last4]) outcome = CARD_RULES[last4];
  }
  if (!outcome && typeof b.card_last4 === 'string' && CARD_RULES[b.card_last4]) {
    outcome = CARD_RULES[b.card_last4];
  }
  if (!outcome) outcome = 'success';

  const failure_reason = outcome === 'success' || outcome === 'requires_3ds' ? null : outcome;
  return { outcome, failure_reason };
}

function nowIso() {
  return new Date().toISOString();
}

function createMockPayServer(options = {}) {
  const secret = options.webhookSecret || defaultSecret();
  const webhookLogFile = options.webhookLogFile || path.join(__dirname, 'data', 'webhooks.jsonl');
  const defaultWebhookDelayMs = Number.isFinite(options.webhookDelayMs) ? options.webhookDelayMs : 0;

  let counter = 0;
  const payments = new Map(); // id -> payment
  const attempts = []; // newest last
  const webhooks = []; // outbox, newest last

  function nextId() {
    counter += 1;
    return `BMP-${String(counter).padStart(6, '0')}`;
  }

  function appendWebhookLog(entry) {
    try {
      fs.mkdirSync(path.dirname(webhookLogFile), { recursive: true });
      fs.appendFileSync(webhookLogFile, JSON.stringify(entry) + '\n', 'utf8');
    } catch (_e) {
      // ملف السجل اختياري — القائمة في الذاكرة هي المصدر الأساسي.
    }
  }

  /** تسجيل Webhook في الـ Outbox (محاكاة الإرسال المتأخر — بلا شبكة خارجية). */
  function queueWebhook(event, payment, delayMs) {
    const payload = {
      event,
      payment_id: payment.id,
      status: payment.status,
      amount: payment.amount,
      currency: payment.currency,
      gateway: payment.gateway,
      timestamp: nowIso(),
    };
    const signature = signWebhook(payload, secret);
    const delay = Number.isFinite(delayMs) ? delayMs : defaultWebhookDelayMs;
    const entry = {
      id: `WHK-${String(webhooks.length + 1).padStart(6, '0')}`,
      event,
      payment_id: payment.id,
      webhook_url: payment.webhook_url || null,
      payload,
      signature,
      status: 'queued',
      created_at: nowIso(),
      delivered_at: null,
      note: 'محاكاة فقط — لم يُرسل طلب شبكة فعلي. تحقق من التوقيع بـ verifyWebhook().',
    };
    const deliver = () => {
      entry.status = 'delivered (simulated)';
      entry.delivered_at = nowIso();
      webhooks.push(entry);
      appendWebhookLog(entry);
    };
    if (delay > 0) setTimeout(deliver, delay);
    else deliver();
    return entry;
  }

  function publicPayment(p) {
    return { ...p };
  }

  function sendJson(res, status, obj) {
    const body = JSON.stringify(obj);
    res.writeHead(status, {
      'Content-Type': 'application/json; charset=utf-8',
      'Content-Length': Buffer.byteLength(body),
    });
    res.end(body);
  }

  function readBody(req) {
    return new Promise((resolve, reject) => {
      const chunks = [];
      let size = 0;
      req.on('data', (c) => {
        size += c.length;
        if (size > 1024 * 1024) { reject(new Error('body_too_large')); req.destroy(); return; }
        chunks.push(c);
      });
      req.on('end', () => {
        const raw = Buffer.concat(chunks).toString('utf8');
        if (!raw) return resolve({});
        try { resolve(JSON.parse(raw)); } catch (_e) { reject(new Error('invalid_json')); }
      });
      req.on('error', reject);
    });
  }

  function sleep(ms) {
    return new Promise((r) => setTimeout(r, ms));
  }

  const server = http.createServer(async (req, res) => {
    try {
      const url = new URL(req.url || '/', `http://${req.headers.host || 'localhost'}`);
      const pathname = url.pathname;
      const method = req.method || 'GET';

      // --- الصفحة الرئيسية: لوحة المحاولات ---
      if (method === 'GET' && (pathname === '/' || pathname === '/index.html')) {
        const file = path.join(__dirname, 'public', 'index.html');
        const html = fs.readFileSync(file, 'utf8');
        res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
        res.end(html);
        return;
      }
      if (method === 'GET' && pathname.startsWith('/public/')) {
        const file = path.join(__dirname, pathname.replace(/^\/public\//, 'public/'));
        if (fs.existsSync(file) && fs.statSync(file).isFile()) {
          const ext = path.extname(file);
          const types = { '.html': 'text/html; charset=utf-8', '.css': 'text/css; charset=utf-8', '.js': 'text/javascript; charset=utf-8' };
          res.writeHead(200, { 'Content-Type': types[ext] || 'application/octet-stream' });
          res.end(fs.readFileSync(file));
          return;
        }
      }

      // --- الصحة ---
      if (method === 'GET' && pathname === '/health') {
        sendJson(res, 200, {
          status: 'ok',
          service: 'baraa-mock-pay',
          version: VERSION,
          uptime_seconds: Math.floor(process.uptime()),
          payments_count: payments.size,
          attempts_count: attempts.length,
          webhooks_count: webhooks.length,
          gateways: GATEWAYS,
        });
        return;
      }

      // --- سجل المحاولات ---
      if (method === 'GET' && pathname === '/attempts') {
        const gateway = url.searchParams.get('gateway');
        const status = url.searchParams.get('status');
        const limit = Math.min(Math.max(parseInt(url.searchParams.get('limit') || '100', 10) || 100, 1), 500);
        let list = [...attempts].reverse();
        if (gateway) list = list.filter((a) => a.gateway === gateway);
        if (status) list = list.filter((a) => a.status === status);
        sendJson(res, 200, { attempts: list.slice(0, limit), total: list.length });
        return;
      }

      // --- صندوق Webhook الصادر ---
      if (method === 'GET' && pathname === '/webhooks') {
        const event = url.searchParams.get('event');
        const paymentId = url.searchParams.get('payment_id');
        let list = [...webhooks].reverse();
        if (event) list = list.filter((w) => w.event === event);
        if (paymentId) list = list.filter((w) => w.payment_id === paymentId);
        sendJson(res, 200, { webhooks: list, total: list.length });
        return;
      }

      // --- إنشاء دفعة ---
      if (method === 'POST' && pathname === '/pay') {
        const started = Date.now();
        let body;
        try {
          body = await readBody(req);
        } catch (e) {
          sendJson(res, 400, { error: e.message === 'invalid_json' ? 'invalid_json' : 'body_too_large' });
          return;
        }

        const gateway = normalizeGateway(body.gateway);
        const amount = Number(body.amount);
        const currency = typeof body.currency === 'string' ? body.currency.trim().toUpperCase() : 'SAR';
        const delayMs = Number.isFinite(Number(body.delay_ms)) ? Math.max(0, Math.min(Number(body.delay_ms), 30000)) : 0;

        if (!gateway) {
          sendJson(res, 400, { error: 'invalid_gateway', message: 'gateway مطلوب: mada أو apple_pay أو moyasar أو hyperpay أو tap', gateways: GATEWAYS });
          return;
        }
        if (!Number.isFinite(amount) || amount <= 0) {
          sendJson(res, 400, { error: 'invalid_amount', message: 'amount يجب أن يكون رقمًا أكبر من صفر' });
          return;
        }
        if (!['SAR', 'EGP'].includes(currency)) {
          sendJson(res, 400, { error: 'invalid_currency', message: 'currency المسموح: SAR أو EGP' });
          return;
        }
        const digits = typeof body.card_number === 'string' ? body.card_number.replace(/\D/g, '') : '';
        if (body.card_number && (digits.length < 12 || digits.length > 19)) {
          sendJson(res, 400, { error: 'invalid_card', message: 'card_number يجب أن يكون بين 12 و 19 رقمًا' });
          return;
        }
        const cardLast4 = typeof body.card_last4 === 'string'
          ? body.card_last4.replace(/\D/g, '').slice(-4)
          : (digits ? digits.slice(-4) : null);

        const { outcome, failure_reason } = decideOutcome(body);
        const id = nextId();
        const require3ds = body.require_3ds === true || body.require3ds === true || outcome === 'requires_3ds';
        const autoCapture = body.capture_immediately === true || body.auto_capture === true;

        // محاكاة البطء / المهلة
        const isTimeout = outcome === 'timeout';
        const waitMs = isTimeout ? (delayMs || 2000) : delayMs;
        if (waitMs > 0) await sleep(waitMs);

        const createdAt = nowIso();
        let status;
        if (isTimeout) status = 'failed';
        else if (failure_reason) status = 'failed';
        else if (require3ds) status = 'pending';
        else if (autoCapture) status = 'captured';
        else status = 'authorized';

        const payment = {
          id,
          gateway,
          amount,
          currency,
          card_last4: cardLast4,
          status,
          failure_reason: isTimeout ? 'timeout' : failure_reason,
          requires_3ds: require3ds && status === 'pending',
          authorization_code: status === 'failed' ? null : `AUTH-${id.slice(4)}`,
          captured_at: status === 'captured' ? createdAt : null,
          refunded_at: null,
          refunded_amount: 0,
          metadata: (body.metadata && typeof body.metadata === 'object') ? body.metadata : {},
          webhook_url: typeof body.webhook_url === 'string' ? body.webhook_url : null,
          created_at: createdAt,
          updated_at: createdAt,
        };
        payments.set(id, payment);

        const attempt = {
          id: `ATT-${String(attempts.length + 1).padStart(6, '0')}`,
          payment_id: id,
          gateway,
          amount,
          currency,
          card_last4: cardLast4,
          status,
          failure_reason: payment.failure_reason,
          duration_ms: Date.now() - started,
          created_at: createdAt,
        };
        attempts.push(attempt);

        // Webhook (متأخر حسب webhook_delay_ms إن وُجد)
        const webhookDelay = Number.isFinite(Number(body.webhook_delay_ms)) ? Math.max(0, Number(body.webhook_delay_ms)) : undefined;
        const event = status === 'failed' ? 'payment.failed'
          : status === 'pending' ? 'payment.requires_3ds'
          : status === 'captured' ? 'payment.captured' : 'payment.authorized';
        queueWebhook(event, payment, webhookDelay);

        if (isTimeout) {
          sendJson(res, 504, { error: 'timeout', message: 'انتهت المهلة أثناء معالجة الدفع (محاكاة)', payment: publicPayment(payment) });
          return;
        }
        sendJson(res, status === 'failed' ? 402 : 201, { payment: publicPayment(payment) });
        return;
      }

      // --- مسارات دفعة واحدة: /payments/:id ---
      const m = pathname.match(/^\/payments\/([^/]+)(\/(refund|capture|confirm-3ds))?$/);
      if (m) {
        const paymentId = decodeURIComponent(m[1]);
        const action = m[3] || null;
        const payment = payments.get(paymentId);
        if (!payment) {
          sendJson(res, 404, { error: 'payment_not_found', message: `لا توجد دفعة بالمعرّف ${paymentId}` });
          return;
        }

        if (method === 'GET' && !action) {
          sendJson(res, 200, { payment: publicPayment(payment) });
          return;
        }

        if (method === 'POST' && action === 'capture') {
          if (payment.status === 'pending' && payment.requires_3ds) {
            sendJson(res, 422, { error: 'requires_3ds', message: 'الدفعة تتطلب إتمام 3DS أولًا عبر POST /payments/:id/confirm-3ds' });
            return;
          }
          if (payment.status !== 'authorized') {
            sendJson(res, 422, { error: 'cannot_capture', message: `لا يمكن تحصيل دفعة بحالة ${payment.status}`, payment: publicPayment(payment) });
            return;
          }
          payment.status = 'captured';
          payment.captured_at = nowIso();
          payment.updated_at = nowIso();
          queueWebhook('payment.captured', payment);
          sendJson(res, 200, { payment: publicPayment(payment) });
          return;
        }

        if (method === 'POST' && action === 'confirm-3ds') {
          if (payment.status !== 'pending' || !payment.requires_3ds) {
            sendJson(res, 422, { error: 'no_3ds_required', message: 'هذه الدفعة لا تتطلب 3DS', payment: publicPayment(payment) });
            return;
          }
          payment.status = 'authorized';
          payment.requires_3ds = false;
          payment.updated_at = nowIso();
          queueWebhook('payment.authorized', payment);
          sendJson(res, 200, { payment: publicPayment(payment) });
          return;
        }

        if (method === 'POST' && action === 'refund') {
          let body = {};
          try { body = await readBody(req); } catch (_e) { body = {}; }
          if (payment.status !== 'captured' && payment.status !== 'authorized') {
            sendJson(res, 422, { error: 'cannot_refund', message: `لا يمكن استرجاع دفعة بحالة ${payment.status}`, payment: publicPayment(payment) });
            return;
          }
          const refundAmount = body.amount === undefined ? payment.amount : Number(body.amount);
          if (!Number.isFinite(refundAmount) || refundAmount <= 0 || refundAmount > (payment.amount - payment.refunded_amount)) {
            sendJson(res, 400, { error: 'invalid_refund_amount', message: 'مبلغ الاسترجاع غير صالح' });
            return;
          }
          payment.refunded_amount += refundAmount;
          payment.refunded_at = nowIso();
          payment.updated_at = nowIso();
          if (payment.refunded_amount >= payment.amount) {
            payment.status = 'refunded';
            queueWebhook('payment.refunded', payment);
          } else {
            queueWebhook('payment.partially_refunded', payment);
          }
          sendJson(res, 200, { payment: publicPayment(payment) });
          return;
        }
      }

      sendJson(res, 404, { error: 'not_found', message: 'المسار غير موجود', routes: ['GET /health', 'POST /pay', 'GET /payments/:id', 'POST /payments/:id/refund', 'POST /payments/:id/capture', 'GET /attempts', 'GET /webhooks'] });
    } catch (e) {
      // لا نكشف تفاصيل داخلية — خطأ عام فقط.
      try { sendJson(res, 500, { error: 'internal_error', message: 'خطأ داخلي' }); } catch (_e2) { /* تجاهل */ }
    }
  });

  return server;
}

if (require.main === module) {
  const port = parseInt(process.env.PORT || '3000', 10) || 3000;
  const server = createMockPayServer();
  server.listen(port, () => {
    console.log(`Baraa Mock Pay يعمل على http://localhost:${port}`);
    console.log('لوحة المحاولات: http://localhost:' + port + '/');
    console.log('الصحة: http://localhost:' + port + '/health');
  });
}

module.exports = {
  createServer: createMockPayServer,
  createMockPayServer,
  signWebhook,
  verifyWebhook,
  decideOutcome,
  GATEWAYS,
  GATEWAY_LABELS,
  TEST_CARDS,
  FAILURE_REASONS,
  VERSION,
};
