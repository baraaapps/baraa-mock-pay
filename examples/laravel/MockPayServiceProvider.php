<?php

declare(strict_types=1);

namespace Baraa\MockPay\Laravel;

use Baraa\MockPay\BaraaMockPayClient;
use Illuminate\Support\ServiceProvider;

/**
 * مثال ServiceProvider لربط Baraa Mock Pay بتطبيق Laravel.
 *
 * التثبيت:
 *   1) انسخ هذا الملف إلى app/Providers/MockPayServiceProvider.php
 *      (أو سجّله في config/app.php ضمن providers)
 *   2) انسخ config/mock-pay.php إلى config/mock-pay.php
 *   3) أضف في .env:
 *        MOCKPAY_BASE_URL=http://localhost:3000
 *        MOCKPAY_WEBHOOK_SECRET=baraa-mock-pay-test-secret
 *
 * ملاحظة: هذا الملف مثال فقط — حزمة baraa/mock-pay نفسها بلا اعتماد على
 * Laravel، حتى يعمل المحاكي والعميل مع php الخالص. الـ Provider هنا هو
 * طبقة الربط الاختيارية لتطبيقك.
 */
class MockPayServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/config/mock-pay.php', 'mock-pay');

        $this->app->singleton(BaraaMockPayClient::class, function ($app) {
            return new BaraaMockPayClient(
                (string) $app['config']->get('mock-pay.base_url', 'http://localhost:3000'),
                (string) $app['config']->get('mock-pay.webhook_secret', 'baraa-mock-pay-test-secret'),
                (int) $app['config']->get('mock-pay.timeout_seconds', 10),
            );
        });

        $this->app->alias(BaraaMockPayClient::class, 'mock-pay');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/config/mock-pay.php' => config_path('mock-pay.php'),
            ], 'mock-pay-config');
        }
    }
}
