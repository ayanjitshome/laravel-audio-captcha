<?php

namespace ayanjitshome\AudioCaptcha\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;
use ayanjitshome\AudioCaptcha\Services\CaptchaService;

class CaptchaController extends Controller
{
    public function __construct(private readonly CaptchaService $captcha) {}

    public function show(): JsonResponse
    {
        return response()->json($this->captcha->createChallenge());
    }

    public function verify(Request $request): JsonResponse
    {
        // Accept a generously sized raw answer so formatted input (spaces,
        // hyphens) isn't rejected before normalization, then bound the
        // normalized value against the actual configured code length.
        $validated = $request->validate([
            'challengeId' => ['required', 'string', 'max:100'],
            'answer' => ['required', 'string', 'max:32'],
        ]);

        $normalizedAnswer = strtoupper(preg_replace('/[\s\-]+/', '', trim($validated['answer'])));

        Validator::make(
            ['answer' => $normalizedAnswer],
            ['answer' => ['max:'.$this->maxAnswerLength()]]
        )->validate();

        $result = $this->captcha->verifyChallenge(
            $validated['challengeId'],
            $normalizedAnswer
        );

        $status = $result['code'];
        unset($result['code']);

        return response()->json($result, $status);
    }

    /**
     * Maximum accepted answer length: the bounded (4-12) configured code
     * length plus one, so a single extra character cannot slip through
     * validation while still rejecting grossly oversized payloads.
     */
    private function maxAnswerLength(): int
    {
        $codeLength = (int) config('custom-captcha.code_length', 6);
        $boundedLength = max(4, min(12, $codeLength));

        return $boundedLength + 1;
    }
}
