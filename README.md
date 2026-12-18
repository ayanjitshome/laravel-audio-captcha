# Laravel Audio Captcha

A Laravel package that adds a visual and audio CAPTCHA widget to Blade forms.

The package provides:

- A `<x-custom-captcha />` Blade component.
- A `<custom-captcha>` Web Component with light and dark themes.
- Server-generated PNG challenges returned as data URLs.
- Server-generated audio challenges using eSpeak NG or Piper.
- Cache-backed challenge attempts and expiry.
- HMAC-signed, one-time verification tokens.
- Configurable code length, character set, image size, attempt limit, and TTLs.
- A Laravel validation rule for protecting form submissions.
- Package routes protected by Laravel's `web` middleware and a 30-request-per-minute throttle.

The play and refresh icon buttons let users listen to the code or request a new one. The Listen control plays server-generated speech without sending the answer as a separate text field. The image and audio can still be solved by automated recognition; do not rely on this CAPTCHA as a security boundary.

## Requirements

- PHP 8.2 or newer.
- PHP GD extension with PNG support.
- Laravel 11, 12, or 13.
- A Laravel Cache store.
- A configured `APP_KEY`.
- eSpeak NG, or Piper and a voice model, available to the PHP process.

The package uses Laravel Cache for challenge state and verification tokens. For distributed or multi-server deployments, use a shared cache store such as Redis or database cache rather than the `array` or local file cache.

## Installation

Install the package with Composer:

```bash
composer require ayanjitshome/laravel-audio-captcha
```

Laravel package auto-discovery registers `ayanjitshome\AudioCaptcha\CustomCaptchaServiceProvider`.

Publish the configuration:

```bash
php artisan vendor:publish --tag=custom-captcha-config
```

Publish the JavaScript asset:

```bash
php artisan vendor:publish --tag=custom-captcha-assets
```

Views can also be published for customization:

```bash
php artisan vendor:publish --tag=custom-captcha-views
```

Publish all package assets, if needed:

```bash
php artisan vendor:publish --provider="ayanjitshome\AudioCaptcha\CustomCaptchaServiceProvider"
```

### Installing eSpeak NG on Debian

By default, the PHP process must be able to execute eSpeak NG. If it is unavailable,
the audio endpoint returns an error and the widget displays a message.

On Debian or Ubuntu, install and verify it on the application server:

```bash
sudo apt-get update
sudo apt-get install -y espeak-ng
espeak-ng --version
```

For a Docker-based application using a Debian-based PHP image, add this to
the application Dockerfile:

```dockerfile
RUN apt-get update \
    && apt-get install -y --no-install-recommends espeak-ng \
    && rm -rf /var/lib/apt/lists/*
```

Rebuild and restart the application image, then run `espeak-ng --version`
inside the PHP container. The Dockerfile instructions above do not apply to
Alpine-based images, which use a different package manager.
If the executable is not on the PHP process's `PATH`, set
`CUSTOM_CAPTCHA_ESPEAK_BINARY` to its absolute path. Republish the JavaScript
asset after upgrading the package.

### Using Piper

Piper is an optional neural speech engine. It generates synthetic speech, not
recordings of a person. Install the maintained `piper-tts` 1.9.2 or newer
(before 2.0) and a voice model in the same environment as PHP. For example:

```bash
python3 -m venv /path/to/piper-venv
/path/to/piper-venv/bin/pip install 'piper-tts>=1.9.2,<2'
mkdir -p /path/to/voices
/path/to/piper-venv/bin/python -m piper_tts.download_voices \
    --download-dir /path/to/voices en_GB-alba-medium
```

Replace the example paths with absolute paths accessible to the PHP process.
The model's `.onnx` and `.onnx.json` files must remain together. Select Piper
in `.env`:

```dotenv
CUSTOM_CAPTCHA_AUDIO_ENGINE=piper
CUSTOM_CAPTCHA_PIPER_BINARY=/path/to/piper-venv/bin/piper
CUSTOM_CAPTCHA_PIPER_MODEL=/path/to/voices/en_GB-alba-medium.onnx
```

Refresh Laravel's configuration cache after changing `.env`. If you previously
published the package configuration, add the new `voice.engine`,
`voice.piper_binary`, and `voice.piper_model` entries from the package config
to your published config; Laravel does not merge missing nested settings.

The model selects the language and voice; the eSpeak language, gender and
preferred-voice settings do not select a Piper voice. Piper is installed
separately under GPL-3.0-or-later. Voice model rights vary; check the model's
`MODEL_CARD` and its training lineage before use or redistribution. The
example Alba model has attribution requirements; see
[Piper's licensing guidance](https://github.com/OHF-Voice/piper1-gpl/blob/main/docs/LICENSING.md)
and [commercial-use guidance](https://github.com/OHF-Voice/piper1-gpl/blob/main/docs/COMMERCIAL_USE.md).
Piper embeds eSpeak NG for phonemization.

Missing executables or models and generation failures return the existing
audio-unavailable error; the package does not fall back to another engine.
Piper loads the model for each request, which may increase latency and resource
use.

### Selecting an eSpeak NG voice

Set the language and gender on the server:

```dotenv
CUSTOM_CAPTCHA_VOICE_LANG=en-GB
CUSTOM_CAPTCHA_VOICE_GENDER=female
CUSTOM_CAPTCHA_PREFERRED_VOICE=
```

Gender accepts `female`, `male`, or `auto`. The first two select eSpeak NG's
`f3` and `m3` variants respectively; `auto` uses the language's default voice.
When applying a variant, the first matching native eSpeak NG voice is used;
eSpeak's language matching may fall back to a different regional accent.
To choose a specific variant, list those installed in the PHP environment:

```bash
espeak-ng --voices=variant
```

Set `CUSTOM_CAPTCHA_PREFERRED_VOICE` to a listed voice name such as `female3`
or its file ID such as `f3` (without `!v/`). A preferred variant overrides
gender. Available voices depend on the eSpeak NG installation. Names from
browser or operating-system voices, such as `Samantha`, are not eSpeak NG
variants; replace any previously configured values with an installed variant.
Invalid or unavailable voice settings cause the audio endpoint to return an
error. After changing `.env`, refresh Laravel's configuration cache if used.

```bash
php artisan config:clear
```

## Basic Usage

Add the component and a hidden token field to a Blade form:

```blade
<form method="POST" action="{{ route('contact.submit') }}">
    @csrf

    <input type="hidden" name="captcha_token" id="captcha_token">

    <x-custom-captcha
        id="contact-captcha"
        theme="light"
        :show-refresh="true"
        :show-verify="true"
    />

    <button type="submit">Submit</button>
</form>

<script>
    const widget = document.getElementById('contact-captcha');
    const tokenInput = document.getElementById('captcha_token');

    widget.addEventListener('captcha-verified', (event) => {
        tokenInput.value = event.detail.token;
    });

    widget.addEventListener('captcha-error', () => {
        tokenInput.value = '';
    });
</script>
```

The widget exposes these custom events:

| Event | Payload | When it occurs |
| --- | --- | --- |
| `captcha-verified` | `{ detail: { token } }` | The challenge is solved successfully. |
| `captcha-error` | `{ detail: { error } }` | Loading or verification fails. |

The `token` value is a short-lived, signed, one-time verification token. Store it in the form and submit it to Laravel.

## Server-Side Validation

Inject `CaptchaService` or `ValidCaptchaToken` in the route or controller:

```php
use Illuminate\Http\Request;
use ayanjitshome\AudioCaptcha\Rules\ValidCaptchaToken;
use ayanjitshome\AudioCaptcha\Services\CaptchaService;

Route::post('/contact', function (
    Request $request,
    CaptchaService $captcha,
) {
    $validated = $request->validate([
        'captcha_token' => [
            'required',
            'string',
            new ValidCaptchaToken($captcha),
        ],
        'email' => ['required', 'email'],
    ]);

    // Process the submitted form.

    return response()->json(['ok' => true]);
})->name('contact.submit');
```

`ValidCaptchaToken::validate()` consumes the token with `Cache::pull()`. A token can only be used successfully once. It fails when:

- The signature is invalid.
- The encoded payload is malformed.
- The token has expired.
- Its nonce is missing from Cache.
- It was already consumed.

## Challenge Flow

The package exposes these routes:

| Method | Route | Name |
| --- | --- | --- |
| `GET` | `/custom-captcha/challenge` | `custom-captcha.challenge` |
| `GET` | `/custom-captcha/audio?challengeId=...` | `custom-captcha.audio` |
| `POST` | `/custom-captcha/verify` | `custom-captcha.verify` |

All routes use Laravel's `web` middleware and a `30 requests per minute` throttle.

The challenge response contains:

- `challengeId`
- `image` — a `data:image/png;base64,...` URL
- `expiresInSeconds`

For a custom client, assign `image` to an image element's `src`:

```html
<img id="captcha-image" alt="Verification code image">
```

```js
const response = await fetch('/custom-captcha/challenge');
if (!response.ok) throw new Error('Could not load CAPTCHA challenge.');
const { challengeId, image, expiresInSeconds } = await response.json();
document.querySelector('#captcha-image').src = image;
```

The generated code is stored in Laravel Cache, not returned as text. If your
Content Security Policy restricts images, allow `data:` in `img-src`.

**Upgrading:** The `image` field replaces `svg`; custom clients must use the data
URL as shown above. Republish the package JavaScript so the widget uses the new
contract. The `--force` option overwrites the previously published asset,
including any local customizations:

```bash
php artisan vendor:publish --tag=custom-captcha-assets --force
```

Verification accepts:

```json
{
  "challengeId": "uuid",
  "answer": "CODE"
}
```

Spaces and hyphens are removed before the answer is compared, and comparison is case-insensitive.

## Blade Component Options

```blade
<x-custom-captcha
    theme="dark"
    lang="en-US"
    :rate="0.85"
    :pitch="1.15"
    :volume="1.0"
    separator=", "
    :voice-enabled="true"
    :show-audio="false"
    :show-refresh="true"
    :show-verify="true"
    label="Enter the code shown"
    placeholder="Verification code"
    challenge-url="/custom-captcha/challenge"
    verify-url="/custom-captcha/verify"
/>
```

Component values fall back to `config/custom-captcha.php`. Audio is enabled when both `show-audio` and `voice-enabled` are true. Speech uses the server-configured engine and voice. Per-widget voice attributes are retained for compatibility and do not override the server voice.

| Prop | Type | Default | Description |
| --- | --- | --- | --- |
| `theme` | `light` or `dark` | `light` | Widget theme. |
| `show-refresh` | boolean | `true` | Whether to show the refresh button. |
| `show-verify` | boolean | `true` | Whether to show the verify button. |
| `show-audio` | boolean | `true` | Whether to show the audio button. |
| `voice-enabled` | boolean | `true` | Whether to enable the audio button. |
| `lang` | string | `en-GB` | Compatibility option; server speech uses the configured language. |
| `voice-gender` | `female`, `male`, or `auto` | `female` | Compatibility option; server configuration selects the voice. |
| `preferred-voice` | string | empty | Compatibility option; server configuration selects the voice. |
| `rate` | float | `0.85` | Compatibility voice rate. |
| `pitch` | float | `1.15` | Compatibility voice pitch. |
| `volume` | float | `1.0` | Compatibility voice volume. |
| `separator` | string | `, ` | Compatibility separator used between spoken characters. |
| `label` | string | `Type the code shown or spoken` | Input label. |
| `placeholder` | string | `Enter code` | Input placeholder. |
| `challenge-url` | string | named challenge route | URL used to load challenges. |
| `verify-url` | string | named verify route | URL used to verify answers. |
| `audio-url` | string | named audio route | URL used to load audio. |

## Configuration

Publish `config/custom-captcha.php`, then configure values directly or with environment variables.

| Environment variable | Default | Purpose |
| --- | --- | --- |
| `CUSTOM_CAPTCHA_CODE_LENGTH` | `6` | Challenge code length. Bounds: 4-12. |
| `CUSTOM_CAPTCHA_TTL_SECONDS` | `300` | Challenge lifetime in seconds. Bounds: 30-3600. |
| `CUSTOM_CAPTCHA_TOKEN_TTL_SECONDS` | `120` | Verification-token lifetime in seconds. Bounds: 30-3600. |
| `CUSTOM_CAPTCHA_MAX_ATTEMPTS` | `4` | Maximum attempts per challenge. Bounds: 1-10. |
| `CUSTOM_CAPTCHA_CHARSET` | `ABCDEFGHJKMNPQRSTUVWXYZ23456789` | Characters used for challenge codes. |
| `CUSTOM_CAPTCHA_WIDGET_THEME` | `light` | `light` or `dark`. |
| `CUSTOM_CAPTCHA_SHOW_REFRESH` | `true` | Show the refresh button. |
| `CUSTOM_CAPTCHA_SHOW_VERIFY` | `true` | Show the verify button. |
| `CUSTOM_CAPTCHA_SHOW_AUDIO` | `true` | Show the audio button. |
| `CUSTOM_CAPTCHA_PLACEHOLDER` | `Enter code` | Input placeholder. |
| `CUSTOM_CAPTCHA_LABEL` | `Type the code shown or spoken` | Input label. |
| `CUSTOM_CAPTCHA_SVG_WIDTH` | `220` | Image width. Bounds: 120-600. |
| `CUSTOM_CAPTCHA_SVG_HEIGHT` | `64` | Image height. Bounds: 40-180. |
| `CUSTOM_CAPTCHA_NOISE_LINES` | `2` | Image noise line count and associated background dots. Bounds: 0-8; `0` disables both. |
| `CUSTOM_CAPTCHA_VOICE_ENABLED` | `true` | Enable the audio button. |
| `CUSTOM_CAPTCHA_AUDIO_ENGINE` | `espeak` | Server-side audio engine: `espeak` or `piper`. |
| `CUSTOM_CAPTCHA_ESPEAK_BINARY` | `espeak-ng` | eSpeak NG executable path or command. |
| `CUSTOM_CAPTCHA_PIPER_BINARY` | `piper` | Piper executable path or command. |
| `CUSTOM_CAPTCHA_PIPER_MODEL` | empty | Path to an installed Piper `.onnx` model. |
| `CUSTOM_CAPTCHA_VOICE_GENDER` | `female` | Server-side eSpeak NG gender variant: `female`, `male`, or `auto`. |
| `CUSTOM_CAPTCHA_PREFERRED_VOICE` | empty | Installed eSpeak NG variant name or file ID; overrides gender. |
| `CUSTOM_CAPTCHA_VOICE_LANG` | `en-GB` | Server-side eSpeak NG voice language. |
| `CUSTOM_CAPTCHA_VOICE_RATE` | `0.85` | Compatibility voice rate. |
| `CUSTOM_CAPTCHA_VOICE_PITCH` | `1.15` | Compatibility voice pitch. |
| `CUSTOM_CAPTCHA_VOICE_VOLUME` | `1.0` | Compatibility voice volume. |
| `CUSTOM_CAPTCHA_VOICE_SEPARATOR` | `, ` | Compatibility character separator. |

Example `.env`:

```dotenv
CUSTOM_CAPTCHA_CODE_LENGTH=6
CUSTOM_CAPTCHA_TTL_SECONDS=300
CUSTOM_CAPTCHA_TOKEN_TTL_SECONDS=120
CUSTOM_CAPTCHA_MAX_ATTEMPTS=4
CUSTOM_CAPTCHA_CHARSET=ABCDEFGHJKMNPQRSTUVWXYZ23456789
CUSTOM_CAPTCHA_WIDGET_THEME=light
CUSTOM_CAPTCHA_SHOW_REFRESH=true
CUSTOM_CAPTCHA_SHOW_VERIFY=true
CUSTOM_CAPTCHA_SVG_WIDTH=220
CUSTOM_CAPTCHA_SVG_HEIGHT=64
CUSTOM_CAPTCHA_NOISE_LINES=2
```

## Custom URLs

To mount the widget against reverse-proxy routes or alternate endpoints, pass custom URLs:

```blade
<x-custom-captcha
    challenge-url="/forms/captcha/challenge"
    verify-url="/forms/captcha/verify"
    audio-url="/forms/captcha/audio"
/>
```

Custom endpoints must implement the same challenge, audio and verification contract and return `verificationToken` after success.

## Cache and Key Requirements

Challenges are stored under keys beginning with `custom_captcha:challenge:`. Verification tokens are stored under keys beginning with `custom_captcha:token:`.

The verification token signature uses `APP_KEY`. Ensure `APP_KEY` is set and stable across:

- Application instances.
- Deployments.
- Workers.
- Load-balanced servers.

Per-challenge and per-token Cache locks are used to serialize verification and consumption operations. Laravel's Cache store must support Cache locks for this protection. Array cache is suitable for tests and single-process use only.

## Security Notes

- The challenge JSON does not include the answer as text; `image` is a PNG data URL.
- The image varies bitmap fonts, dark high-contrast text colors, positioning, rotation, and light background noise. The audio uses clear, unmodified synthetic speech. OCR and speech recognition may solve either channel; their resistance has not been measured.
- Challenge and token operations are serialized with Cache locks.
- Verification tokens are HMAC-signed and consumed once.
- Challenge attempts expire and are limited.
- The routes use Laravel CSRF-compatible `web` middleware and request throttling.
- The CAPTCHA should be used as an abuse-control mechanism in addition to normal application validation, rate limits, authentication, and authorization.

## Testing

Run the package test suite:

```bash
composer test
```

To include the real Piper integration test, set
`CUSTOM_CAPTCHA_TEST_PIPER_BINARY` and `CUSTOM_CAPTCHA_TEST_PIPER_MODEL` to
the executable and model paths. Otherwise, that test is skipped.
