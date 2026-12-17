<?php

namespace ayanjitshome\AudioCaptcha\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;
use ayanjitshome\AudioCaptcha\Services\CaptchaService;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use RuntimeException;

class CaptchaController extends Controller
{
    public function __construct(private readonly CaptchaService $captcha) {}

    public function show(): JsonResponse
    {
        return response()->json($this->captcha->createChallenge());
    }

    public function audio(Request $request): Response
    {
        $validated = $request->validate([
            'challengeId' => ['required', 'string', 'uuid'],
        ]);

        try {
            $audio = $this->captcha->challengeAudio($validated['challengeId']);
        } catch (ProcessException|RuntimeException $exception) {
            report($exception);

            return response()->json([
                'error' => 'Audio verification is unavailable. Please contact the site administrator.',
            ], 503)->header('Cache-Control', 'no-store');
        }

        if ($audio === null) {
            return response()->json(['error' => 'Challenge expired or invalid.'], 404)
                ->header('Cache-Control', 'no-store');
        }

        return response($audio, 200, [
            'Content-Type' => 'audio/wav',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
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
