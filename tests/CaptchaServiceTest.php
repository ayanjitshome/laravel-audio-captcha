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
        $this->assertArrayHasKey('image', $challenge);
        $this->assertArrayHasKey('expiresInSeconds', $challenge);

        // Assert code is NOT exposed
        $this->assertArrayNotHasKey('code', $challenge);

        // Assert exactly these 3 keys and no others
        $this->assertCount(3, $challenge);
        $this->assertEquals(['challengeId', 'image', 'expiresInSeconds'], array_keys($challenge));
    }

    public function testChallengeReturnsPngDataUrlWithoutReadableAnswer()
    {
        $service = $this->app->make(\ayanjitshome\AudioCaptcha\Services\CaptchaService::class);
        $challenge = $service->createChallenge();
        $record = Cache::get('custom_captcha:challenge:'.$challenge['challengeId']);

        $uri = $challenge['image'];
        $this->assertStringStartsWith('data:image/png;base64,', $uri);
        $png = base64_decode(substr($uri, strlen('data:image/png;base64,')), true);
        $this->assertNotFalse($png);
        $this->assertStringNotContainsString($record['code'], $png);
        $this->assertSame(IMAGETYPE_PNG, getimagesizefromstring($png)[2]);
        $this->assertTrue($service->verifyChallenge($challenge['challengeId'], $record['code'])['ok']);
    }

    public function testAllCharactersFitAtMinimumImageSizeAndMaximumCodeLength()
    {
        $this->app['config']->set('custom-captcha.charset', 'A');
        $this->app['config']->set('custom-captcha.code_length', 12);
        $this->app['config']->set('custom-captcha.widget.svg_width', 120);
        $this->app['config']->set('custom-captcha.widget.svg_height', 40);
        $this->app['config']->set('custom-captcha.widget.noise_lines', 0);

        $challenge = $this->app->make(\ayanjitshome\AudioCaptcha\Services\CaptchaService::class)->createChallenge();
        $png = base64_decode(substr($challenge['image'], strlen('data:image/png;base64,')), true);
        $bitmap = imagecreatefromstring($png);
        $this->assertNotFalse($bitmap);

        $verticalCenters = [];
        for ($cell = 0; $cell < 12; $cell++) {
            $minX = 120;
            $maxX = -1;
            $minY = 40;
            $maxY = -1;
            for ($x = $cell * 10; $x < ($cell + 1) * 10; $x++) {
                for ($y = 0; $y < 40; $y++) {
                    $pixel = imagecolorat($bitmap, $x, $y);
                    if (min(($pixel >> 16) & 255, ($pixel >> 8) & 255, $pixel & 255) < 128) {
                        $minX = min($minX, $x);
                        $maxX = max($maxX, $x);
                        $minY = min($minY, $y);
                        $maxY = max($maxY, $y);
                    }
                }
            }
            $width = $maxX - $minX + 1;
            $height = $maxY - $minY + 1;
            $this->assertGreaterThanOrEqual(3, $width, "Character $cell is too narrow.");
            $this->assertGreaterThanOrEqual(8, $height, "Character $cell is too short.");
            $this->assertLessThanOrEqual($width * 3, $height, "Character $cell is too stretched.");
            $verticalCenters[] = intdiv($minY + $maxY, 2);
        }
        $this->assertLessThanOrEqual(10, max($verticalCenters) - min($verticalCenters));
    }

    public function testRepeatedCharactersHaveVariedGlyphShapes()
    {
        $this->app['config']->set('custom-captcha.charset', 'A');
        $this->app['config']->set('custom-captcha.code_length', 4);
        $this->app['config']->set('custom-captcha.widget.svg_width', 220);
        $this->app['config']->set('custom-captcha.widget.svg_height', 64);
        $this->app['config']->set('custom-captcha.widget.noise_lines', 0);
        $service = $this->app->make(\ayanjitshome\AudioCaptcha\Services\CaptchaService::class);
        $shapes = [];

        for ($sample = 0; $sample < 8; $sample++) {
            $challenge = $service->createChallenge();
            $png = base64_decode(substr($challenge['image'], strlen('data:image/png;base64,')), true);
            $bitmap = imagecreatefromstring($png);
            for ($cell = 0; $cell < 4; $cell++) {
                $rows = [];
                $left = 55;
                $right = 0;
                for ($y = 0; $y < imagesy($bitmap); $y++) {
                    $row = '';
                    for ($x = $cell * 55; $x < ($cell + 1) * 55; $x++) {
                        $pixel = imagecolorat($bitmap, $x, $y);
                        $row .= min(($pixel >> 16) & 255, ($pixel >> 8) & 255, $pixel & 255) < 128 ? '1' : '0';
                    }
                    if (str_contains($row, '1')) {
                        $rows[] = $row;
                        $left = min($left, strpos($row, '1'));
                        $right = max($right, strrpos($row, '1'));
                    }
                }
                $shapes[implode('', array_map(
                    fn ($row) => substr($row, $left, $right - $left + 1),
                    $rows
                ))] = true;
            }
        }

        $this->assertGreaterThan(1, count($shapes), 'Repeated glyphs should not all have the same shape.');
    }

    public function testChallengeTextUsesVariedHighContrastColors()
    {
        $this->app['config']->set('custom-captcha.charset', 'A');
        $this->app['config']->set('custom-captcha.code_length', 4);
        $this->app['config']->set('custom-captcha.widget.svg_width', 220);
        $this->app['config']->set('custom-captcha.widget.svg_height', 64);
        $this->app['config']->set('custom-captcha.widget.noise_lines', 0);
        $service = $this->app->make(\ayanjitshome\AudioCaptcha\Services\CaptchaService::class);
        $luminance = static function (array $rgb): float {
            $linear = array_map(static function (int $value): float {
                $channel = $value / 255;

                return $channel <= 0.04045 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
            }, $rgb);

            return 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
        };
        $background = $luminance([180, 185, 195]);
        $colors = [];
        $hasSaturatedColor = false;

        for ($sample = 0; $sample < 8; $sample++) {
            $challenge = $service->createChallenge();
            $png = base64_decode(substr($challenge['image'], strlen('data:image/png;base64,')), true);
            $bitmap = imagecreatefromstring($png);
            for ($cell = 0; $cell < 4; $cell++) {
                $darkest = 1.0;
                $ink = [255, 255, 255];
                for ($x = $cell * 55; $x < ($cell + 1) * 55; $x++) {
                    for ($y = 0; $y < 64; $y++) {
                        $pixel = imagecolorat($bitmap, $x, $y);
                        $rgb = [($pixel >> 16) & 255, ($pixel >> 8) & 255, $pixel & 255];
                        $brightness = $luminance($rgb);
                        if ($brightness < $darkest) {
                            $darkest = $brightness;
                            $ink = $rgb;
                        }
                    }
                }
                $this->assertGreaterThanOrEqual(4.5, ($background + 0.05) / ($darkest + 0.05));
                $colors[implode(',', $ink)] = true;
                $hasSaturatedColor = $hasSaturatedColor || max($ink) - min($ink) >= 70;
            }
        }

        $this->assertGreaterThan(1, count($colors));
        $this->assertTrue($hasSaturatedColor, 'Text should include visibly colored ink.');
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

    public function testVerificationTokenCannotBeReplayed()
    {
        $captchaService = $this->app->make('ayanjitshome\\AudioCaptcha\\Services\\CaptchaService');
        $token = $captchaService->issueVerificationToken(120);

        $this->assertTrue($captchaService->consumeVerificationToken($token));
        $this->assertFalse($captchaService->consumeVerificationToken($token));
    }

    public function testTamperedVerificationTokenIsRejected()
    {
        $captchaService = $this->app->make('ayanjitshome\\AudioCaptcha\\Services\\CaptchaService');
        $token = $captchaService->issueVerificationToken(120);

        [$body, $sig] = explode('.', $token, 2);
        $tampered = $body . 'x.' . $sig;

        $this->assertFalse($captchaService->consumeVerificationToken($tampered));
        // Original token must remain usable since it was never consumed.
        $this->assertTrue($captchaService->consumeVerificationToken($token));
    }

    public function testMalformedVerificationTokenIsRejected()
    {
        $captchaService = $this->app->make('ayanjitshome\\AudioCaptcha\\Services\\CaptchaService');

        $this->assertFalse($captchaService->consumeVerificationToken(null));
        $this->assertFalse($captchaService->consumeVerificationToken(''));
        $this->assertFalse($captchaService->consumeVerificationToken('not-a-token'));
        $this->assertFalse($captchaService->consumeVerificationToken('abc.def'));
    }

    public function testExpiredVerificationTokenIsRejected()
    {
        $captchaService = $this->app->make('ayanjitshome\\AudioCaptcha\\Services\\CaptchaService');
        $token = $captchaService->issueVerificationToken(-5);

        $this->assertFalse($captchaService->consumeVerificationToken($token));
    }

    public function testVerificationTokenLockTimeoutReturnsFalse()
    {
        $captchaService = $this->app->make('ayanjitshome\\AudioCaptcha\\Services\\CaptchaService');
        $token = $captchaService->issueVerificationToken(120);

        $json = base64_decode(strtr(explode('.', $token, 2)[0], '-_', '+/'), true);
        $nonce = json_decode($json, true)['nonce'];

        $lock = Cache::lock("custom_captcha:consume_lock:{$nonce}", 10);
        $this->assertTrue($lock->get());

        try {
            $this->assertFalse($captchaService->consumeVerificationToken($token));
        } finally {
            $lock->release();
        }
    }

    public function testCodeLengthIsClampedToConfiguredBounds()
    {
        $this->app['config']->set('custom-captcha.code_length', 999);
        $captchaService = $this->app->make('ayanjitshome\\AudioCaptcha\\Services\\CaptchaService');
        $challenge = $captchaService->createChallenge();
        $record = Cache::get('custom_captcha:challenge:'.$challenge['challengeId']);
        $this->assertEquals(12, mb_strlen($record['code']));

        $this->app['config']->set('custom-captcha.code_length', 0);
        $challenge = $captchaService->createChallenge();
        $record = Cache::get('custom_captcha:challenge:'.$challenge['challengeId']);
        $this->assertEquals(4, mb_strlen($record['code']));
    }

    public function testChallengeTtlIsClampedToConfiguredBounds()
    {
        $this->app['config']->set('custom-captcha.ttl_seconds', 100000);
        $captchaService = $this->app->make('ayanjitshome\\AudioCaptcha\\Services\\CaptchaService');
        $challenge = $captchaService->createChallenge();
        $this->assertEquals(3600, $challenge['expiresInSeconds']);

        $this->app['config']->set('custom-captcha.ttl_seconds', 1);
        $challenge = $captchaService->createChallenge();
        $this->assertEquals(30, $challenge['expiresInSeconds']);
    }

    public function testMaxAttemptsIsClampedToConfiguredBounds()
    {
        $this->app['config']->set('custom-captcha.max_attempts', 999);
        $captchaService = $this->app->make('ayanjitshome\\AudioCaptcha\\Services\\CaptchaService');
        $challenge = $captchaService->createChallenge();
        $reflection = new \ReflectionClass($captchaService);
        $challengeKey = $reflection->getMethod('challengeKey');
        $challengeKey->setAccessible(true);
        $record = Cache::get($challengeKey->invoke($captchaService, $challenge['challengeId']));
        $this->assertEquals(10, $record['max_attempts']);

        $this->app['config']->set('custom-captcha.max_attempts', 0);
        $challenge = $captchaService->createChallenge();
        $record = Cache::get($challengeKey->invoke($captchaService, $challenge['challengeId']));
        $this->assertEquals(1, $record['max_attempts']);
    }

    public function testTokenTtlDefaultIsClampedToConfiguredBounds()
    {
        $this->app['config']->set('custom-captcha.token_ttl_seconds', 100000);
        $captchaService = $this->app->make('ayanjitshome\\AudioCaptcha\\Services\\CaptchaService');
        $token = $captchaService->issueVerificationToken();

        $json = base64_decode(strtr(explode('.', $token, 2)[0], '-_', '+/'), true);
        $exp = json_decode($json, true)['exp'];
        $this->assertEqualsWithDelta(now()->addSeconds(3600)->timestamp, $exp, 2);
    }

    public function testImageDimensionsAreClampedToConfiguredBounds()
    {
        $this->app['config']->set('custom-captcha.widget.svg_width', 9999);
        $this->app['config']->set('custom-captcha.widget.svg_height', 9999);
        $captchaService = $this->app->make('ayanjitshome\\AudioCaptcha\\Services\\CaptchaService');
        $challenge = $captchaService->createChallenge();
        $png = base64_decode(substr($challenge['image'], strlen('data:image/png;base64,')), true);
        $this->assertSame([600, 180], array_slice(getimagesizefromstring($png), 0, 2));

        $this->app['config']->set('custom-captcha.widget.svg_width', 1);
        $this->app['config']->set('custom-captcha.widget.svg_height', 1);
        $challenge = $captchaService->createChallenge();
        $png = base64_decode(substr($challenge['image'], strlen('data:image/png;base64,')), true);
        $this->assertSame([120, 40], array_slice(getimagesizefromstring($png), 0, 2));
    }

    public function testRoutesUseWebAndThrottleMiddleware()
    {
        $routes = \Illuminate\Support\Facades\Route::getRoutes();
        $route = $routes->getByName('custom-captcha.challenge');

        $this->assertNotNull($route);
        $this->assertContains('web', $route->gatherMiddleware());
        $this->assertContains('throttle:30,1', $route->gatherMiddleware());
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
