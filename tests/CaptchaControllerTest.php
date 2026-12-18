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

    public function testFormattedAnswerWithSeparatorsNormalizesAndPassesValidation()
    {
        // 13 raw characters including a hyphen separator; normalizing
        // (trim + strip whitespace/hyphens + uppercase) yields 12
        // characters, which clears the bounded max of 13 and reaches the
        // service (unknown challengeId -> 400), not a validation error.
        $response = $this->postJson(route('custom-captcha.verify'), [
            'challengeId' => 'some-challenge-id',
            'answer' => 'ABC-DEFGHIJKL',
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

    public function testChallengeResponseOmitsCode()
    {
        $response = $this->getJson(route('custom-captcha.challenge'));

        $response->assertStatus(200);
        $response->assertJsonStructure(['challengeId', 'image', 'expiresInSeconds']);
        $response->assertJsonMissing(['code' => true]);

        $json = $response->json();
        $this->assertArrayNotHasKey('code', $json);
        $this->assertArrayNotHasKey('svg', $json);
        $this->assertStringStartsWith('data:image/png;base64,', $json['image']);
    }

    public function testAudioChallengeIsWavAndExpiresAfterVerification()
    {
        $service = $this->app->make(\ayanjitshome\AudioCaptcha\Services\CaptchaService::class);
        $challenge = $service->createChallenge();
        $record = \Illuminate\Support\Facades\Cache::get('custom_captcha:challenge:'.$challenge['challengeId']);

        $response = $this->get('/custom-captcha/audio?challengeId='.$challenge['challengeId']);
        $response->assertOk();
        $response->assertHeader('Content-Type', 'audio/wav');
        $this->assertStringStartsWith('RIFF', $response->getContent());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        $this->assertTrue($service->verifyChallenge($challenge['challengeId'], $record['code'])['ok']);
        $this->getJson('/custom-captcha/audio?challengeId='.$challenge['challengeId'])->assertNotFound();
    }

    public function testAudioReportsMissingSpeechEngine()
    {
        $this->app['config']->set('custom-captcha.voice.binary', '/nonexistent/espeak-ng');
        $service = $this->app->make(\ayanjitshome\AudioCaptcha\Services\CaptchaService::class);
        $challenge = $service->createChallenge();

        $response = $this->getJson('/custom-captcha/audio?challengeId='.$challenge['challengeId']);
        $response->assertStatus(503);
        $response->assertJsonPath('error', 'Audio verification is unavailable. Please contact the site administrator.');
    }

    public function testPiperAudioUsesConfiguredModelAndChallenge()
    {
        $service = $this->app->make(\ayanjitshome\AudioCaptcha\Services\CaptchaService::class);
        $challenge = $service->createChallenge();
        $record = \Illuminate\Support\Facades\Cache::get('custom_captcha:challenge:'.$challenge['challengeId']);
        $binary = tempnam(sys_get_temp_dir(), 'piper-test-');
        $model = tempnam(sys_get_temp_dir(), 'piper-model-');

        try {
            file_put_contents($model, implode(', ', str_split($record['code'])));
            file_put_contents($binary, '#!'.PHP_BINARY."\n". <<<'PHP'
<?php
if (($argv[1] ?? '') !== '--model' || ($argv[3] ?? '') !== '--output-file' || ($argv[4] ?? '') !== '-'
    || ! is_file($argv[2]) || trim(stream_get_contents(STDIN)) !== file_get_contents($argv[2])) {
    exit(1);
}
echo "RIFF\0\0\0\0WAVE";
PHP);
            chmod($binary, 0700);
            $this->app['config']->set('custom-captcha.voice.engine', 'piper');
            $this->app['config']->set('custom-captcha.voice.piper_binary', $binary);
            $this->app['config']->set('custom-captcha.voice.piper_model', $model);

            $response = $this->get('/custom-captcha/audio?challengeId='.$challenge['challengeId']);

            $response->assertOk();
            $response->assertHeader('Content-Type', 'audio/wav');
            $this->assertSame("RIFF\0\0\0\0WAVE", $response->getContent());

            $this->app['config']->set('custom-captcha.voice.piper_model', '/nonexistent/model.onnx');
            $this->getJson('/custom-captcha/audio?challengeId='.$challenge['challengeId'])->assertStatus(503);
        } finally {
            unlink($binary);
            unlink($model);
        }
    }

    public function testRealPiperAudioProducesWav()
    {
        $binary = getenv('CUSTOM_CAPTCHA_TEST_PIPER_BINARY');
        $model = getenv('CUSTOM_CAPTCHA_TEST_PIPER_MODEL');
        if (! $binary || ! $model) {
            $this->markTestSkipped('Set CUSTOM_CAPTCHA_TEST_PIPER_BINARY and CUSTOM_CAPTCHA_TEST_PIPER_MODEL to test Piper.');
        }

        $this->app['config']->set('custom-captcha.voice.engine', 'piper');
        $this->app['config']->set('custom-captcha.voice.piper_binary', $binary);
        $this->app['config']->set('custom-captcha.voice.piper_model', $model);
        $service = $this->app->make(\ayanjitshome\AudioCaptcha\Services\CaptchaService::class);
        $challenge = $service->createChallenge();

        $response = $this->get('/custom-captcha/audio?challengeId='.$challenge['challengeId']);

        $response->assertOk();
        $response->assertHeader('Content-Type', 'audio/wav');
        $this->assertStringStartsWith('RIFF', $response->getContent());
        $this->assertSame('WAVE', substr($response->getContent(), 8, 4));
        $this->assertGreaterThan(44, strlen($response->getContent()));
    }

    public function testPiperAudioReportsMissingBinaryOrModel()
    {
        $service = $this->app->make(\ayanjitshome\AudioCaptcha\Services\CaptchaService::class);
        $challenge = $service->createChallenge();
        $url = '/custom-captcha/audio?challengeId='.$challenge['challengeId'];
        $this->app['config']->set('custom-captcha.voice.engine', 'piper');
        $this->app['config']->set('custom-captcha.voice.piper_binary', '/nonexistent/piper');
        $this->app['config']->set('custom-captcha.voice.piper_model', '/nonexistent/model.onnx');
        $this->getJson($url)->assertStatus(503);

        $this->app['config']->set('custom-captcha.voice.piper_model', '');
        $this->getJson($url)->assertStatus(503);

        $this->app['config']->set('custom-captcha.voice.piper_binary', '');
        $this->app['config']->set('custom-captcha.voice.piper_model', '/nonexistent/model.onnx');
        $this->getJson($url)->assertStatus(503);
    }

    public function testInvalidAudioEngineReturnsError()
    {
        $service = $this->app->make(\ayanjitshome\AudioCaptcha\Services\CaptchaService::class);
        $challenge = $service->createChallenge();
        $this->app['config']->set('custom-captcha.voice.engine', 'invalid');

        $this->getJson('/custom-captcha/audio?challengeId='.$challenge['challengeId'])->assertStatus(503);
    }

    public function testAudioUsesConfiguredGenderForRegionalLanguages()
    {
        $service = $this->app->make(\ayanjitshome\AudioCaptcha\Services\CaptchaService::class);
        $challenge = $service->createChallenge();
        $url = '/custom-captcha/audio?challengeId='.$challenge['challengeId'];
        $this->app['config']->set('custom-captcha.voice.preferred_voice', '');

        foreach (['en-GB', 'en-US', 'fr-FR'] as $language) {
            $this->app['config']->set('custom-captcha.voice.lang', $language);
            $this->app['config']->set('custom-captcha.voice.voice_gender', 'female');
            $female = $this->get($url);
            $female->assertOk();
            $this->app['config']->set('custom-captcha.voice.voice_gender', 'male');
            $male = $this->get($url);
            $male->assertOk();
            $this->assertNotSame($female->getContent(), $male->getContent(), "Gender did not change $language audio.");
        }
    }

    public function testPreferredVoiceOverridesGender()
    {
        $service = $this->app->make(\ayanjitshome\AudioCaptcha\Services\CaptchaService::class);
        $challenge = $service->createChallenge();
        $url = '/custom-captcha/audio?challengeId='.$challenge['challengeId'];
        $this->app['config']->set('custom-captcha.voice.lang', 'en-GB');
        $this->app['config']->set('custom-captcha.voice.voice_gender', 'male');
        $this->app['config']->set('custom-captcha.voice.preferred_voice', '');
        $male = $this->get($url);
        $male->assertOk();

        $this->app['config']->set('custom-captcha.voice.preferred_voice', 'female3');
        $preferred = $this->get($url);
        $preferred->assertOk();
        $this->assertNotSame($male->getContent(), $preferred->getContent());
    }

    public function testAudioSupportsAutomaticVoiceSelection()
    {
        $service = $this->app->make(\ayanjitshome\AudioCaptcha\Services\CaptchaService::class);
        $challenge = $service->createChallenge();
        $this->app['config']->set('custom-captcha.voice.voice_gender', 'auto');
        $this->app['config']->set('custom-captcha.voice.preferred_voice', '');

        $response = $this->get('/custom-captcha/audio?challengeId='.$challenge['challengeId']);
        $response->assertOk();
        $this->assertStringStartsWith('RIFF', $response->getContent());
    }

    public function testInvalidVoiceSettingsReturnAudioError()
    {
        $service = $this->app->make(\ayanjitshome\AudioCaptcha\Services\CaptchaService::class);
        $challenge = $service->createChallenge();
        $url = '/custom-captcha/audio?challengeId='.$challenge['challengeId'];

        $this->app['config']->set('custom-captcha.voice.voice_gender', 'invalid');
        $this->getJson($url)->assertStatus(503);

        $this->app['config']->set('custom-captcha.voice.voice_gender', 'female');
        $this->app['config']->set('custom-captcha.voice.preferred_voice', 'nonexistent-voice');
        $this->getJson($url)->assertStatus(503);

        $this->app['config']->set('custom-captcha.voice.preferred_voice', '');
        $this->app['config']->set('custom-captcha.voice.lang', 'nonexistent-language');
        $this->getJson($url)->assertStatus(503);
    }
}
