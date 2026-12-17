<?php

namespace ayanjitshome\AudioCaptcha\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use RuntimeException;

class CaptchaService
{
    public function challengeAudio(string $challengeId): ?string
    {
        $record = Cache::get($this->challengeKey($challengeId));
        if (! $record || now()->timestamp >= ($record['expires_at'] ?? 0) || ! isset($record['code'])) {
            return null;
        }

        $process = new Process([
            (string) config('custom-captcha.voice.binary', 'espeak-ng'),
            '--stdout',
            '-v',
            (string) config('custom-captcha.voice.lang', 'en-GB'),
            '--stdin',
        ], timeout: 10);
        $process->setInput(implode(', ', str_split($record['code'])));
        $process->run();

        if (! $process->isSuccessful() || ! str_starts_with($process->getOutput(), 'RIFF')) {
            throw new RuntimeException('eSpeak NG could not generate CAPTCHA audio.');
        }

        return $process->getOutput();
    }

    public function createChallenge(?int $length = null, ?int $ttlSeconds = null): array
    {
        $length ??= $this->boundedCodeLength((int) config('custom-captcha.code_length', 6));
        $ttlSeconds ??= $this->boundedTtl((int) config('custom-captcha.ttl_seconds', 300));

        $challengeId = (string) Str::uuid();
        $code = $this->randomCode($length);
        $expiresAt = now()->addSeconds($ttlSeconds);

        $payload = [
            'code' => $code,
            'digest' => $this->hashAnswer($challengeId, $code),
            'attempts' => 0,
            'max_attempts' => $this->boundedMaxAttempts((int) config('custom-captcha.max_attempts', 4)),
            'expires_at' => $expiresAt->timestamp,
        ];

        Cache::put($this->challengeKey($challengeId), $payload, $expiresAt);

        return [
            'challengeId' => $challengeId,
            'svg' => $this->renderSvg($code),
            'expiresInSeconds' => $ttlSeconds,
        ];
    }

    public function verifyChallenge(string $challengeId, string $answer): array
    {
        $lock = Cache::lock($this->verifyLockKey($challengeId), 10);

        try {
            return $lock->block(5, function () use ($challengeId, $answer) {
                return $this->verifyChallengeLocked($challengeId, $answer);
            });
        } catch (LockTimeoutException $e) {
            return [
                'ok' => false,
                'code' => 429,
                'error' => 'Please try again.',
                'attemptsRemaining' => 0,
            ];
        }
    }

    private function verifyChallengeLocked(string $challengeId, string $answer): array
    {
        $cacheKey = $this->challengeKey($challengeId);
        $record = Cache::get($cacheKey);

        if (! $record || now()->timestamp > ($record['expires_at'] ?? 0)) {
            Cache::forget($cacheKey);
            return ['ok' => false, 'code' => 400, 'error' => 'Challenge expired or invalid.'];
        }

        $record['attempts']++;

        if ($record['attempts'] > $record['max_attempts']) {
            Cache::forget($cacheKey);
            return [
                'ok' => false,
                'code' => 429,
                'error' => 'Too many attempts. Please refresh.',
                'attemptsRemaining' => 0,
            ];
        }

        $normalized = strtoupper(preg_replace('/[\s\-]+/', '', trim($answer)));
        $expected = $record['digest'];
        $actual = $this->hashAnswer($challengeId, $normalized);

        if (! hash_equals($expected, $actual)) {
            $remaining = max(0, $record['max_attempts'] - $record['attempts']);
            Cache::put(
                $cacheKey,
                $record,
                now()->addSeconds(max(1, $record['expires_at'] - now()->timestamp))
            );

            return [
                'ok' => false,
                'code' => 400,
                'error' => 'Incorrect code. Try again.',
                'attemptsRemaining' => $remaining,
            ];
        }

        Cache::forget($cacheKey);

        $tokenTtl = $this->boundedTtl((int) config('custom-captcha.token_ttl_seconds', 120));
        $verificationToken = $this->issueVerificationToken($tokenTtl);

        return [
            'ok' => true,
            'code' => 200,
            'verificationToken' => $verificationToken,
        ];
    }

    public function issueVerificationToken(?int $ttlSeconds = null): string
    {
        $ttlSeconds ??= $this->boundedTtl((int) config('custom-captcha.token_ttl_seconds', 120));
        $nonce = Str::random(32);
        $exp = now()->addSeconds($ttlSeconds)->timestamp;

        Cache::put($this->tokenKey($nonce), true, now()->addSeconds($ttlSeconds));

        $body = rtrim(strtr(base64_encode(json_encode([
            'nonce' => $nonce,
            'exp' => $exp,
        ])), '+/', '-_'), '=');

        $sig = rtrim(strtr(base64_encode(
            hash_hmac('sha256', $body, $this->signingKey(), true)
        ), '+/', '-_'), '=');

        return "{$body}.{$sig}";
    }

    public function consumeVerificationToken(?string $token): bool
    {
        if (! is_string($token) || ! str_contains($token, '.')) {
            return false;
        }

        [$body, $sig] = explode('.', $token, 2);
        $expectedSig = rtrim(strtr(base64_encode(
            hash_hmac('sha256', $body, $this->signingKey(), true)
        ), '+/', '-_'), '=');

        if (! hash_equals($expectedSig, $sig)) {
            return false;
        }

        $json = base64_decode(strtr($body, '-_', '+/'), true);
        $data = is_string($json) ? json_decode($json, true) : null;

        if (! is_array($data) || empty($data['nonce']) || empty($data['exp'])) {
            return false;
        }

        if (now()->timestamp > (int) $data['exp']) {
            return false;
        }

        $nonce = (string) $data['nonce'];
        $lock = Cache::lock($this->consumeLockKey($nonce), 10);

        try {
            return $lock->block(5, function () use ($nonce) {
                return Cache::pull($this->tokenKey($nonce)) === true;
            });
        } catch (LockTimeoutException $e) {
            return false;
        }
    }

    private function randomCode(int $length): string
    {
        $charset = (string) config('custom-captcha.charset', 'ABCDEFGHJKMNPQRSTUVWXYZ23456789');
        $max = max(1, strlen($charset)) - 1;
        $code = '';
        for ($i = 0; $i < $length; $i++) {
            $code .= $charset[random_int(0, $max)];
        }
        return $code;
    }

    private function hashAnswer(string $challengeId, string $normalizedAnswer): string
    {
        return hash_hmac('sha256', "{$challengeId}:{$normalizedAnswer}", $this->signingKey());
    }

    private function renderSvg(string $code): string
    {
        $width = $this->boundedSvgWidth((int) config('custom-captcha.widget.svg_width', 220));
        $height = $this->boundedSvgHeight((int) config('custom-captcha.widget.svg_height', 64));
        $noiseLines = $this->boundedNoiseLines((int) config('custom-captcha.widget.noise_lines', 2));
        $image = imagecreatetruecolor($width, $height);
        $white = imagecolorallocate($image, 255, 255, 255);
        imagefill($image, 0, 0, $white);
        $lineColor = imagecolorallocate($image, 180, 185, 195);
        for ($i = 0; $i < $noiseLines; $i++) {
            imageline($image, 0, random_int(0, $height - 1), $width - 1, random_int(0, $height - 1), $lineColor);
        }

        $chars = str_split($code);
        $count = count($chars);
        $fontWidth = imagefontwidth(5);
        $fontHeight = imagefontheight(5);
        foreach ($chars as $index => $char) {
            $cellStart = intdiv($index * $width, $count);
            $cellEnd = intdiv(($index + 1) * $width, $count);
            $charWidth = max(1, min($fontWidth * 2, $cellEnd - $cellStart - 2));
            $charHeight = min($fontHeight * 2, $height - 8);
            $glyph = imagecreatetruecolor($fontWidth, $fontHeight);
            $background = imagecolorallocate($glyph, 255, 255, 255);
            imagefill($glyph, 0, 0, $background);
            imagecolortransparent($glyph, $background);
            $ink = imagecolorallocate($glyph, random_int(10, 55), random_int(10, 55), random_int(10, 55));
            imagechar($glyph, 5, 0, 0, $char, $ink);
            $x = $cellStart + intdiv($cellEnd - $cellStart - $charWidth, 2);
            $y = random_int(3, $height - $charHeight - 3);
            imagecopyresampled($image, $glyph, $x, $y, 0, 0, $charWidth, $charHeight, $fontWidth, $fontHeight);
        }

        ob_start();
        try {
            if (! imagepng($image)) {
                throw new RuntimeException('Unable to render CAPTCHA image.');
            }
            $png = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        if ($png === false) {
            throw new RuntimeException('Unable to read CAPTCHA image.');
        }

        return sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="0 0 %d %d" role="img" aria-label="Verification code image"><image width="%d" height="%d" href="data:image/png;base64,%s"/></svg>',
            $width,
            $height,
            $width,
            $height,
            $width,
            $height,
            base64_encode($png)
        );
    }

    private function signingKey(): string
    {
        $key = config('app.key');
        if (str_starts_with((string) $key, 'base64:')) {
            $decoded = base64_decode(substr((string) $key, 7), true);
            if ($decoded !== false) {
                return $decoded;
            }
        }
        return (string) $key;
    }

    private function challengeKey(string $challengeId): string
    {
        return "custom_captcha:challenge:{$challengeId}";
    }

    private function tokenKey(string $nonce): string
    {
        return "custom_captcha:token:{$nonce}";
    }

    private function verifyLockKey(string $challengeId): string
    {
        return "custom_captcha:verify_lock:{$challengeId}";
    }

    private function consumeLockKey(string $nonce): string
    {
        return "custom_captcha:consume_lock:{$nonce}";
    }

    private function clampInt(int $value, int $min, int $max): int
    {
        return max($min, min($max, $value));
    }

    private function boundedCodeLength(int $value): int
    {
        return $this->clampInt($value, 4, 12);
    }

    private function boundedTtl(int $value): int
    {
        return $this->clampInt($value, 30, 3600);
    }

    private function boundedMaxAttempts(int $value): int
    {
        return $this->clampInt($value, 1, 10);
    }

    private function boundedSvgWidth(int $value): int
    {
        return $this->clampInt($value, 120, 600);
    }

    private function boundedSvgHeight(int $value): int
    {
        return $this->clampInt($value, 40, 180);
    }

    private function boundedNoiseLines(int $value): int
    {
        return $this->clampInt($value, 0, 8);
    }
}
