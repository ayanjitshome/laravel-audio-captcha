# Laravel Audio & Text CAPTCHA

A zero-third-party-CAPTCHA-library text and audio verification widget for Laravel (`<x-custom-captcha />` backed by a `<custom-captcha>` Web Component, SVG rendering, Web Speech API audio with female/male/auto voice selection, and HMAC/Cache-backed one-time verification tokens).

## Installation

```bash
composer require your-vendor/laravel-audio-captcha
```

Publish configuration and public script assets:

```bash
php artisan vendor:publish --tag=custom-captcha-config
php artisan vendor:publish --tag=custom-captcha-assets
```

## Configuration

All voice, audio, visual, and challenge options can be configured via `.env` or `config/custom-captcha.php`:

- `CUSTOM_CAPTCHA_VOICE_ENABLED=true`
- `CUSTOM_CAPTCHA_VOICE_GENDER=female` (`female` | `male` | `auto`)
- `CUSTOM_CAPTCHA_PREFERRED_VOICE=`
- `CUSTOM_CAPTCHA_VOICE_LANG=en-GB`
- `CUSTOM_CAPTCHA_VOICE_RATE=0.85`
- `CUSTOM_CAPTCHA_VOICE_PITCH=1.15`
- `CUSTOM_CAPTCHA_VOICE_VOLUME=1.0`
- `CUSTOM_CAPTCHA_WIDGET_THEME=light` (`light` | `dark`)

## Blade & Controller Usage

```blade
<form method="POST" action="/contact">
    @csrf
    <input type="hidden" name="captcha_token" id="captcha_token">
    <x-custom-captcha id="contact-captcha" />
    <button type="submit">Submit</button>
</form>

<script>
    const widget = document.getElementById('contact-captcha');
    const tokenInput = document.getElementById('captcha_token');
    widget.addEventListener('captcha-verified', (e) => {
        tokenInput.value = e.detail.token;
    });
</script>
```

Validate on the server using `ayanjitshome\AudioCaptcha\Rules\ValidCaptchaToken`:

```php
use Illuminate\Http\Request;
use ayanjitshome\AudioCaptcha\Rules\ValidCaptchaToken;
use ayanjitshome\AudioCaptcha\Services\CaptchaService;

Route::post('/contact', function (Request $request, CaptchaService $captcha) {
    $request->validate([
        'captcha_token' => ['required', new ValidCaptchaToken($captcha)],
    ]);

    return response()->json(['ok' => true]);
});
```

## Publishing to Packagist

```bash
git init
git add .
git commit -m "Initial release of Laravel Audio Captcha"
git branch -M main
git remote add origin https://github.com/your-vendor/laravel-audio-captcha.git
git push -u origin main
git tag v1.0.0
git push origin v1.0.0
```
