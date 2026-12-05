<?php

// config/mock-pay.php — إعدادات Baraa Mock Pay في Laravel.
// انسخ هذا الملف إلى config/mock-pay.php في تطبيقك.
// ⚠️ للاختبار فقط — لا تستخدمه في الإنتاج، ولا أموال حقيقية هنا.

return [
    // عنوان خادم Node المحلي (node server.js)
    'base_url' => env('MOCKPAY_BASE_URL', 'http://localhost:3000'),

    // السر المشترك لتوقيع/التحقق من Webhook (HMAC-SHA256)
    // يجب أن يطابق MOCKPAY_WEBHOOK_SECRET عند تشغيل الخادم.
    'webhook_secret' => env('MOCKPAY_WEBHOOK_SECRET', 'baraa-mock-pay-test-secret'),

    // مهلة طلبات HTTP بالثواني
    'timeout_seconds' => (int) env('MOCKPAY_TIMEOUT_SECONDS', 10),

    // البوابة الافتراضية
    'default_gateway' => env('MOCKPAY_DEFAULT_GATEWAY', 'mada'),

    // العملة الافتراضية: SAR أو EGP
    'default_currency' => env('MOCKPAY_DEFAULT_CURRENCY', 'SAR'),
];
