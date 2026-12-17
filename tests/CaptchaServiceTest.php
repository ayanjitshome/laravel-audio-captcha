<?php

namespace ayanjitshome\AudioCaptcha\Tests;

use Orchestra\Testbench\TestCase;
use Illuminate\Support\Facades\Cache;

class CaptchaServiceTest extends TestCase
{
    protected function getPackageProviders($app)
    {
        return [
            'ayanjitshome\\AudioCaptcha\\CustomCaptchaServiceProvider',
        ];
    }

    protected function defineEnvironment($app)
    {
        $app['config']->set('cache.default', 'array');
    }

    public function test_testbench_boots_successfully()
    {
        $this->assertTrue(true);
    }

    public function test_cache_configured()
    {
        Cache::put('test_key', 'test_value', 60);
        $this->assertEquals('test_value', Cache::get('test_key'));
    }
}
