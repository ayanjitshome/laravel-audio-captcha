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

    public function testChallengeDoesNotExposeAnswer()
    {
        $captchaService = $this->app->make('ayanjitshome\\AudioCaptcha\\Services\\CaptchaService');
        $challenge = $captchaService->createChallenge();

        // Assert only allowed keys are present
        $this->assertArrayHasKey('challengeId', $challenge);
        $this->assertArrayHasKey('svg', $challenge);
        $this->assertArrayHasKey('expiresInSeconds', $challenge);

        // Assert code is NOT exposed
        $this->assertArrayNotHasKey('code', $challenge);

        // Assert exactly these 3 keys and no others
        $this->assertCount(3, $challenge);
        $this->assertEquals(['challengeId', 'svg', 'expiresInSeconds'], array_keys($challenge));
    }
}
