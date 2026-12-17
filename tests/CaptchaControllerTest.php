<?php

namespace ayanjitshome\AudioCaptcha\Tests;

use Orchestra\Testbench\TestCase;

class CaptchaControllerTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // Force-load the session handler classes before the app (and its
        // error handler) boots. On newer PHP versions these classes emit an
        // interface-compliance warning (missing create_sid()) exactly once
        // per process on first class-load; triggering it here, outside of
        // Laravel's error handler, prevents it from being escalated into a
        // fatal ErrorException during the first HTTP test below.
        class_exists(\Illuminate\Session\ArraySessionHandler::class);
    }

    protected function getPackageProviders($app)
    {
        return [
            'ayanjitshome\\AudioCaptcha\\CustomCaptchaServiceProvider',
        ];
    }

    protected function defineEnvironment($app)
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('session.driver', 'array');
        // Code length clamps to a max of 12, so the max allowed answer is
        // 13 characters (12 + 1); use the upper bound to exercise it.
        $app['config']->set('custom-captcha.code_length', 12);
    }

    public function testAnswerOverMaxLengthIsRejectedWithValidationError()
    {
        // Bounded max answer length is 12 + 1 = 13; 14 characters must fail validation.
        $response = $this->postJson(route('custom-captcha.verify'), [
            'challengeId' => 'some-challenge-id',
            'answer' => str_repeat('A', 14),
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['answer']);
    }

    public function testAnswerAtBoundedMaxLengthPassesValidation()
    {
        // 13 characters is exactly at the bounded max and must clear
        // validation (no 422), even though the challenge itself will fail
        // verification (unknown challengeId).
        $response = $this->postJson(route('custom-captcha.verify'), [
            'challengeId' => 'some-challenge-id',
            'answer' => str_repeat('A', 13),
        ]);

        $response->assertStatus(400);
        $response->assertJsonMissingValidationErrors(['answer']);
    }

    public function testMissingAnswerReturns422()
    {
        $response = $this->postJson(route('custom-captcha.verify'), [
            'challengeId' => 'some-challenge-id',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['answer']);
    }

    public function testMissingChallengeIdReturns422()
    {
        $response = $this->postJson(route('custom-captcha.verify'), [
            'answer' => 'ABCD12',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['challengeId']);
    }

    public function testOversizedChallengeIdReturns422()
    {
        // challengeId is bounded to max:100 characters; 101 must be rejected
        // before it ever reaches the captcha service.
        $response = $this->postJson(route('custom-captcha.verify'), [
            'challengeId' => str_repeat('a', 101),
            'answer' => 'ABCD12',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['challengeId']);
    }

    public function testMalformedChallengeIdWithinBoundsReturns400NotFound()
    {
        // Malformed but length-valid challenge IDs clear validation and are
        // rejected by the service as unknown/expired challenges, not as a
        // validation error.
        $response = $this->postJson(route('custom-captcha.verify'), [
            'challengeId' => '<script>alert(1)</script>',
            'answer' => 'ABCD12',
        ]);

        $response->assertStatus(400);
        $response->assertJsonMissingValidationErrors(['challengeId']);
    }

    public function testChallengeResponseOmitsCodeAndEscapesSvgCharset()
    {
        // Configure a charset containing HTML-sensitive characters to prove
        // the SVG renderer escapes them rather than emitting raw markup.
        $this->app['config']->set('custom-captcha.charset', '<>&"\'');

        $response = $this->getJson(route('custom-captcha.challenge'));

        $response->assertStatus(200);
        $response->assertJsonStructure(['challengeId', 'svg', 'expiresInSeconds']);
        $response->assertJsonMissing(['code' => true]);

        $json = $response->json();
        $this->assertArrayNotHasKey('code', $json);

        $svg = $json['svg'];

        // No unescaped script tag, open angle bracket, or raw ampersand from
        // the charset may appear verbatim inside the SVG text content.
        $this->assertStringNotContainsString('<script', $svg);
        $this->assertStringNotContainsString('&lt;script', $svg);

        // The HTML-sensitive characters must only appear in escaped form.
        $this->assertStringContainsString('&lt;', $svg);
        $this->assertStringContainsString('&gt;', $svg);
        $this->assertStringContainsString('&amp;', $svg);
    }
}
