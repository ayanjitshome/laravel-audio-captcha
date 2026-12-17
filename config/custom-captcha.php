<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Challenge & Verification Security Settings
    |--------------------------------------------------------------------------
    */
    'code_length' => (int) env('CUSTOM_CAPTCHA_CODE_LENGTH', 6),
    'ttl_seconds' => (int) env('CUSTOM_CAPTCHA_TTL_SECONDS', 300),
    'token_ttl_seconds' => (int) env('CUSTOM_CAPTCHA_TOKEN_TTL_SECONDS', 120),
    'max_attempts' => (int) env('CUSTOM_CAPTCHA_MAX_ATTEMPTS', 4),

    // Excludes visually confusing characters (0, O, 1, I, L) by default
    'charset' => env('CUSTOM_CAPTCHA_CHARSET', 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'),

    /*
    |--------------------------------------------------------------------------
    | Audio & Voice Settings
    |--------------------------------------------------------------------------
    | voice_gender: 'female' | 'male' | 'auto'
    | preferred_voice: Optional exact or partial voice name (e.g., 'Samantha', 'Aria')
    | lang: BCP-47 language/locale tag (e.g., 'en-GB', 'en-US')
    | rate: Speaking speed (~0.5 to 1.5)
    | pitch: Pitch multiplier (~0.6 to 1.6)
    | volume: Volume from 0.0 to 1.0
    | char_separator: Separator between characters when spoken (e.g., ', ')
    */
    'voice' => [
        'binary' => env('CUSTOM_CAPTCHA_ESPEAK_BINARY', 'espeak-ng'),
        'enabled' => filter_var(env('CUSTOM_CAPTCHA_VOICE_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'voice_gender' => env('CUSTOM_CAPTCHA_VOICE_GENDER', 'female'),
        'preferred_voice' => env('CUSTOM_CAPTCHA_PREFERRED_VOICE', ''),
        'lang' => env('CUSTOM_CAPTCHA_VOICE_LANG', 'en-GB'),
        'rate' => (float) env('CUSTOM_CAPTCHA_VOICE_RATE', 0.85),
        'pitch' => (float) env('CUSTOM_CAPTCHA_VOICE_PITCH', 1.15),
        'volume' => (float) env('CUSTOM_CAPTCHA_VOICE_VOLUME', 1.0),
        'char_separator' => env('CUSTOM_CAPTCHA_VOICE_SEPARATOR', ', '),
    ],

    /*
    |--------------------------------------------------------------------------
    | Visual & Widget UI Settings
    |--------------------------------------------------------------------------
    */
    'widget' => [
        'theme' => env('CUSTOM_CAPTCHA_WIDGET_THEME', 'light'),
        'show_audio_button' => filter_var(env('CUSTOM_CAPTCHA_SHOW_AUDIO', true), FILTER_VALIDATE_BOOLEAN),
        'show_refresh_button' => filter_var(env('CUSTOM_CAPTCHA_SHOW_REFRESH', true), FILTER_VALIDATE_BOOLEAN),
        'show_verify_button' => filter_var(env('CUSTOM_CAPTCHA_SHOW_VERIFY', true), FILTER_VALIDATE_BOOLEAN),
        'placeholder' => env('CUSTOM_CAPTCHA_PLACEHOLDER', 'Enter code'),
        'label' => env('CUSTOM_CAPTCHA_LABEL', 'Type the code shown or spoken'),
        'svg_width' => (int) env('CUSTOM_CAPTCHA_SVG_WIDTH', 220),
        'svg_height' => (int) env('CUSTOM_CAPTCHA_SVG_HEIGHT', 64),
        'noise_lines' => (int) env('CUSTOM_CAPTCHA_NOISE_LINES', 2),
    ],
];
