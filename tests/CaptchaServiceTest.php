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

    public function testDoubleConsumptionIsRejected()
    {
        $captchaService = $this->app->make('ayanjitshome\\AudioCaptcha\\Services\\CaptchaService');
        $challengeId = $this->createKnownChallenge($captchaService, 'ABCD12');

        $first = $captchaService->verifyChallenge($challengeId, 'ABCD12');
        $this->assertTrue($first['ok']);
        $this->assertEquals(200, $first['code']);
        $this->assertArrayHasKey('verificationToken', $first);

        $second = $captchaService->verifyChallenge($challengeId, 'ABCD12');
        $this->assertFalse($second['ok']);
        $this->assertEquals(400, $second['code']);
        $this->assertEquals('Challenge expired or invalid.', $second['error']);
    }

    public function testAttemptsStopAtMaxAttemptsWithWrongAnswers()
    {
        $captchaService = $this->app->make('ayanjitshome\\AudioCaptcha\\Services\\CaptchaService');
        $challengeId = $this->createKnownChallenge($captchaService, 'WXYZ99', maxAttempts: 2);

        $first = $captchaService->verifyChallenge($challengeId, 'WRONG1');
        $this->assertFalse($first['ok']);
        $this->assertEquals(400, $first['code']);
        $this->assertEquals(1, $first['attemptsRemaining']);

        $second = $captchaService->verifyChallenge($challengeId, 'WRONG2');
        $this->assertFalse($second['ok']);
        $this->assertEquals(400, $second['code']);
        $this->assertEquals(0, $second['attemptsRemaining']);

        $third = $captchaService->verifyChallenge($challengeId, 'WRONG3');
        $this->assertFalse($third['ok']);
        $this->assertEquals(429, $third['code']);
        $this->assertEquals('Too many attempts. Please refresh.', $third['error']);
        $this->assertEquals(0, $third['attemptsRemaining']);

        // Challenge record must be gone after hitting max attempts.
        $fourth = $captchaService->verifyChallenge($challengeId, 'WXYZ99');
        $this->assertFalse($fourth['ok']);
        $this->assertEquals(400, $fourth['code']);
    }

    public function testExpiredChallengeReturns400()
    {
        $captchaService = $this->app->make('ayanjitshome\\AudioCaptcha\\Services\\CaptchaService');
        $challengeId = $this->createKnownChallenge($captchaService, 'EXPIR1', expiresAt: now()->subSecond());

        $result = $captchaService->verifyChallenge($challengeId, 'EXPIR1');

        $this->assertFalse($result['ok']);
        $this->assertEquals(400, $result['code']);
        $this->assertEquals('Challenge expired or invalid.', $result['error']);
    }

    public function testVerifyLockTimeoutReturns429()
    {
        $captchaService = $this->app->make('ayanjitshome\\AudioCaptcha\\Services\\CaptchaService');
        $challengeId = $this->createKnownChallenge($captchaService, 'LOCK01');

        $lock = Cache::lock("custom_captcha:verify_lock:{$challengeId}", 10);
        $this->assertTrue($lock->get());

        try {
            $result = $captchaService->verifyChallenge($challengeId, 'LOCK01');

            $this->assertFalse($result['ok']);
            $this->assertEquals(429, $result['code']);
            $this->assertEquals('Please try again.', $result['error']);
            $this->assertEquals(0, $result['attemptsRemaining']);
        } finally {
            $lock->release();
        }
    }

    private function createKnownChallenge(
        $captchaService,
        string $code,
        int $maxAttempts = 4,
        $expiresAt = null
    ): string {
        $reflection = new \ReflectionClass($captchaService);

        $challengeId = (string) \Illuminate\Support\Str::uuid();
        $hashAnswer = $reflection->getMethod('hashAnswer');
        $hashAnswer->setAccessible(true);
        $challengeKey = $reflection->getMethod('challengeKey');
        $challengeKey->setAccessible(true);

        $expiresAt ??= now()->addSeconds(60);

        $payload = [
            'code' => $code,
            'digest' => $hashAnswer->invoke($captchaService, $challengeId, $code),
            'attempts' => 0,
            'max_attempts' => $maxAttempts,
            'expires_at' => $expiresAt->timestamp,
        ];

        Cache::put($challengeKey->invoke($captchaService, $challengeId), $payload, now()->addMinutes(5));

        return $challengeId;
    }
}
