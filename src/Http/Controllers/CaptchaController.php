<?php

namespace ayanjitshome\AudioCaptcha\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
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
        $validated = $request->validate([
            'challengeId' => ['required', 'string', 'max:100'],
            'answer' => ['required', 'string', 'max:32'],
        ]);

        $result = $this->captcha->verifyChallenge(
            $validated['challengeId'],
            $validated['answer']
        );

        $status = $result['code'];
        unset($result['code']);

        return response()->json($result, $status);
    }
}
