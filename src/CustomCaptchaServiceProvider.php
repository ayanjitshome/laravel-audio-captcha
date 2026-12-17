<?php

namespace ayanjitshome\AudioCaptcha;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;
use ayanjitshome\AudioCaptcha\Services\CaptchaService;
use ayanjitshome\AudioCaptcha\View\Components\CustomCaptcha;

class CustomCaptchaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__ . '/../config/custom-captcha.php',
            'custom-captcha'
        );

        $this->app->singleton(CaptchaService::class, function () {
            return new CaptchaService();
        });
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__ . '/../routes/web.php');
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'custom-captcha');

        Blade::component('custom-captcha', CustomCaptcha::class);

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/custom-captcha.php' => config_path('custom-captcha.php'),
            ], 'custom-captcha-config');

            $this->publishes([
                __DIR__ . '/../resources/views' => resource_path('views/vendor/custom-captcha'),
            ], 'custom-captcha-views');

            $this->publishes([
                __DIR__ . '/../resources/js/custom-captcha.js' => public_path('vendor/custom-captcha/custom-captcha.js'),
            ], 'custom-captcha-assets');
        }
    }
}
