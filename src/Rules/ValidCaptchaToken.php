<?php

namespace ayanjitshome\AudioCaptcha\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use ayanjitshome\AudioCaptcha\Services\CaptchaService;

class ValidCaptchaToken implements ValidationRule
{
    public function __construct(private readonly CaptchaService $captcha) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! $this->captcha->consumeVerificationToken($value)) {
            $fail('Please complete the verification challenge before submitting.');
        }
    }
}
