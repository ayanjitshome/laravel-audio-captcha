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
        $chars = mb_str_split($code);
        $count = max(1, count($chars));
        $stepX = max(24, intdiv(max(60, $width - 24), $count));

        $textElements = '';
        foreach ($chars as $idx => $ch) {
            $safeCh = htmlspecialchars($ch, ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $x = 18 + ($idx * $stepX);
            $y = (int) round($height * 0.64) + (($idx % 2 === 0) ? -4 : 4);
            $rotate = (($idx * 17) % 19) - 9;

            $textElements .= sprintf(
                '<text x="%d" y="%d" font-family="ui-monospace, SFMono-Regular, Menlo, monospace" font-size="28" font-weight="700" fill="#111827" transform="rotate(%d %d %d)">%s</text>',
                $x,
                $y,
                $rotate,
                $x,
                $y,
                $safeCh
            );
        }

        $lines = '';
        for ($i = 0; $i < $noiseLines; $i++) {
            $y1 = 10 + (($i * 23) % max(12, $height - 16));
            $y2 = max(10, $height - 10) - (($i * 19) % max(12, $height - 16));
            $lines .= sprintf(
                '<line x1="10" y1="%d" x2="%d" y2="%d" stroke="#9ca3af" stroke-width="1.2" opacity="0.5" />',
                $y1,
                max(20, $width - 10),
                $y2
            );
        }

        return sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="0 0 %d %d" role="img" aria-label="Verification code image">%s%s</svg>',
            $width,
            $height,
            $width,
            $height,
            $lines,
            $textElements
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
