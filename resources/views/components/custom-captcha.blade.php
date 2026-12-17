@once
<script type="module" src="{{ asset('vendor/custom-captcha/custom-captcha.js') }}"></script>
@endonce

<custom-captcha
  {{ $attributes->merge([
      'theme' => $theme,
      'voice-gender' => $voiceGender,
      'preferred-voice' => $preferredVoice,
      'lang' => $lang,
      'rate' => $rate,
      'pitch' => $pitch,
      'volume' => $volume,
      'separator' => $separator,
      'voice-enabled' => $voiceEnabled ? 'true' : 'false',
      'show-audio' => $showAudio ? 'true' : 'false',
      'show-refresh' => $showRefresh ? 'true' : 'false',
      'show-verify' => $showVerify ? 'true' : 'false',
      'label' => $label,
      'placeholder' => $placeholder,
      'challenge-url' => $challengeUrl,
      'verify-url' => $verifyUrl,
      'audio-url' => $audioUrl,
  ]) }}
></custom-captcha>
