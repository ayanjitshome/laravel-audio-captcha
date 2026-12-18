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

        $engine = (string) config('custom-captcha.voice.engine', 'espeak');
        if ($engine === 'piper') {
            $model = trim((string) config('custom-captcha.voice.piper_model', ''));
            $binary = (string) config('custom-captcha.voice.piper_binary', 'piper');
            if ($model === '') {
                throw new RuntimeException('A Piper voice model is required.');
            }
            if (trim($binary) === '') {
                throw new RuntimeException('A Piper executable is required.');
            }

            $process = new Process([
                $binary,
                '--model',
                $model,
                '--output-file',
                '-',
            ], timeout: 30);
        } elseif ($engine === 'espeak') {
            $binary = (string) config('custom-captcha.voice.binary', 'espeak-ng');
            $process = new Process([
                $binary,
                '--stdout',
                '-v',
                $this->speechVoice($binary),
                '--stdin',
            ], timeout: 10);
        } else {
            throw new RuntimeException("Invalid CAPTCHA audio engine '{$engine}'.");
        }

        $process->setInput(implode(', ', str_split($record['code'])));
        $process->run();

        if (! $process->isSuccessful() || ! str_starts_with($process->getOutput(), 'RIFF')) {
            throw new RuntimeException("CAPTCHA audio engine '{$engine}' could not generate audio.");
        }

        return $process->getOutput();
    }

    private function speechVoice(string $binary): string
    {
        $language = trim((string) config('custom-captcha.voice.lang', 'en-GB'));
        if ($language === '') {
            throw new RuntimeException('An eSpeak NG voice language is required.');
        }

        $gender = strtolower(trim((string) config('custom-captcha.voice.voice_gender', 'female')));
        $variant = match ($gender) {
            'female' => 'f3',
            'male' => 'm3',
            'auto' => '',
            default => throw new RuntimeException('Invalid CAPTCHA voice gender; use female, male, or auto.'),
        };
        $preferred = trim((string) config('custom-captcha.voice.preferred_voice', ''));
        if ($preferred !== '') {
            $variant = $preferred;
        }
        if ($variant === '') {
            return $language;
        }

        $variants = new Process([$binary, '--voices=variant'], timeout: 10);
        $variants->run();
        if (! $variants->isSuccessful()) {
            throw new RuntimeException('Unable to list eSpeak NG voice variants.');
        }
        $selectedVariant = null;
        foreach (explode("\n", $variants->getOutput()) as $line) {
            if (preg_match('/^\s*\d+\s+\S+\s+\S+\s+(\S+)\s+!v\/(.+?)(?:\s{2,}|\s*$)/', $line, $matches)
                && (strcasecmp($variant, $matches[1]) === 0 || strcasecmp($variant, $matches[2]) === 0)) {
                $selectedVariant = $matches[2];
                break;
            }
        }
        if ($selectedVariant === null) {
            throw new RuntimeException("eSpeak NG voice variant '{$variant}' is not installed.");
        }

        $voices = new Process([$binary, '--voices='.$language], timeout: 10);
        $voices->run();
        if (! $voices->isSuccessful()) {
            throw new RuntimeException('Unable to list eSpeak NG voices.');
        }
        foreach (explode("\n", $voices->getOutput()) as $line) {
            if (preg_match('/^\s*\d+\s+\S+\s+\S+\s+\S+\s+(\S+)/', $line, $matches)
                && ! str_starts_with($matches[1], 'mb/')
                && ! str_starts_with($matches[1], '!v/')) {
                return $matches[1].'+'.$selectedVariant;
            }
        }

        throw new RuntimeException("No native eSpeak NG voice is available for '{$language}'.");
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
            'image' => $this->renderImage($code),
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

    private function renderImage(string $code): string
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
        $dotColor = imagecolorallocate($image, 215, 220, 225);
        for ($i = 0; $i < $noiseLines * 20; $i++) {
            imagesetpixel($image, random_int(0, $width - 1), random_int(0, $height - 1), $dotColor);
        }

        $chars = str_split($code);
        $count = count($chars);
        $colors = [
            [15, 35, 110],
            [75, 15, 90],
            [0, 65, 35],
            [110, 20, 20],
            [90, 45, 0],
            [0, 55, 80],
            [90, 15, 60],
            [50, 40, 105],
        ];
        foreach ($chars as $index => $char) {
            $font = random_int(4, 5);
            $fontWidth = imagefontwidth($font);
            $fontHeight = imagefontheight($font);
            $cellStart = intdiv($index * $width, $count);
            $cellEnd = intdiv(($index + 1) * $width, $count);
            $charWidth = max(1, min($fontWidth * 2, $cellEnd - $cellStart - 2));
            $charHeight = min($fontHeight * 2, $height - 8, (int) round($charWidth * $fontHeight * 1.25 / $fontWidth));
            $glyph = imagecreatetruecolor($fontWidth + ($font === 4 ? 1 : 0), $fontHeight);
            $background = imagecolorallocate($glyph, 255, 255, 255);
            imagefill($glyph, 0, 0, $background);
            imagecolortransparent($glyph, $background);
            $ink = imagecolorallocate($glyph, ...$colors[random_int(0, count($colors) - 1)]);
            imagechar($glyph, $font, 0, 0, $char, $ink);
            if ($font === 4) {
                imagechar($glyph, $font, 1, 0, $char, $ink);
            }
            $rotated = imagerotate($glyph, random_int(-10, 10), $background);
            if ($rotated === false) {
                throw new RuntimeException('Unable to rotate CAPTCHA character.');
            }
            imagecolortransparent($rotated, $background);
            $x = $cellStart + random_int(1, $cellEnd - $cellStart - $charWidth - 1);
            $centerY = intdiv($height - $charHeight, 2);
            $jitterY = min(5, intdiv($height - $charHeight - 6, 4));
            $y = $centerY + random_int(-$jitterY, $jitterY);
            imagecopyresampled($image, $rotated, $x, $y, 0, 0, $charWidth, $charHeight, imagesx($rotated), imagesy($rotated));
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

        return 'data:image/png;base64,'.base64_encode($png);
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
