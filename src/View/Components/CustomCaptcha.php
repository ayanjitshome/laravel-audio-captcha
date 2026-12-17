<?php

namespace ayanjitshome\AudioCaptcha\View\Components;

use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

class CustomCaptcha extends Component
{
    public function __construct(
        public ?string $theme = null,
        public ?string $voiceGender = null,
        public ?string $preferredVoice = null,
        public ?string $lang = null,
        public ?float $rate = null,
        public ?float $pitch = null,
        public ?float $volume = null,
        public ?string $separator = null,
        public ?bool $voiceEnabled = null,
        public ?bool $showAudio = null,
        public ?bool $showRefresh = null,
        public ?bool $showVerify = null,
        public ?string $label = null,
        public ?string $placeholder = null,
        public ?string $challengeUrl = null,
        public ?string $verifyUrl = null,
        public ?string $audioUrl = null,
    ) {
        $voice = config('custom-captcha.voice', []);
        $widget = config('custom-captcha.widget', []);

        $this->theme ??= $widget['theme'] ?? 'light';
        $this->voiceGender ??= $voice['voice_gender'] ?? 'female';
        $this->preferredVoice ??= $voice['preferred_voice'] ?? '';
        $this->lang ??= $voice['lang'] ?? 'en-GB';
        $this->rate ??= (float) ($voice['rate'] ?? 0.85);
        $this->pitch ??= (float) ($voice['pitch'] ?? 1.15);
        $this->volume ??= (float) ($voice['volume'] ?? 1.0);
        $this->separator ??= $voice['char_separator'] ?? ', ';
        $this->voiceEnabled ??= (bool) ($voice['enabled'] ?? true);

        $this->showAudio ??= (bool) ($widget['show_audio_button'] ?? true);
        $this->showRefresh ??= (bool) ($widget['show_refresh_button'] ?? true);
        $this->showVerify ??= (bool) ($widget['show_verify_button'] ?? true);
        $this->label ??= $widget['label'] ?? 'Type the code shown or spoken';
        $this->placeholder ??= $widget['placeholder'] ?? 'Enter code';

        $this->challengeUrl ??= route('custom-captcha.challenge');
        $this->verifyUrl ??= route('custom-captcha.verify');
        $this->audioUrl ??= route('custom-captcha.audio');
    }

    public function render(): View
    {
        return view('custom-captcha::components.custom-captcha');
    }
}
