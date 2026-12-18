class CustomCaptchaElement extends HTMLElement {
  static observedAttributes = [
    'theme',
    'voice-gender',
    'preferred-voice',
    'lang',
    'rate',
    'pitch',
    'volume',
    'separator',
    'voice-enabled',
    'show-audio',
    'show-refresh',
    'show-verify',
    'label',
    'placeholder',
    'challenge-url',
    'verify-url',
    'audio-url',
  ];

  constructor() {
    super();
    this.attachShadow({ mode: 'open' });
    this.challengeId = null;
    this.currentImage = '';
    this.verificationToken = '';
  }

  connectedCallback() {
    this.render();
    this.loadChallenge();
  }

  attributeChangedCallback(name, oldValue, newValue) {
    if (this.isConnected && oldValue !== newValue) {
      this.render();
    }
  }

  boolAttr(name, fallback = true) {
    if (!this.hasAttribute(name)) return fallback;
    const val = (this.getAttribute(name) || '').toLowerCase();
    return !['false', '0', 'off', 'no'].includes(val);
  }

  get token() {
    return this.verificationToken;
  }

  render() {
    const isDark = (this.getAttribute('theme') || 'light') === 'dark';
    const showAudio = this.boolAttr('show-audio', true) && this.boolAttr('voice-enabled', true);
    const showRefresh = this.boolAttr('show-refresh', true);
    const showVerify = this.boolAttr('show-verify', true);
    const labelText = this.getAttribute('label') || 'Type the code shown or spoken';
    const placeholderText = this.getAttribute('placeholder') || 'Enter code';
    const prevValue = this.inputEl ? this.inputEl.value : '';

    const bg = isDark ? '#111827' : '#f9fafb';
    const cardBg = isDark ? '#1f2937' : '#ffffff';
    const text = isDark ? '#f9fafb' : '#111827';
    const muted = isDark ? '#9ca3af' : '#4b5563';
    const border = isDark ? '#374151' : '#d1d5db';

    this.shadowRoot.innerHTML = `
      <style>
        :host { display: block; font-family: system-ui, -apple-system, sans-serif; color: ${text}; }
        .box { background: ${bg}; border: 1px solid ${border}; border-radius: 10px; padding: 14px; }
        .row { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; margin-bottom: 10px; }
        .svg-box { background: ${cardBg}; border: 1px solid ${border}; border-radius: 8px; padding: 4px 8px; line-height: 0; }
        button {
          background: ${cardBg}; color: ${text}; border: 1px solid ${border};
          border-radius: 7px; padding: 7px 11px; font-size: 0.875rem; cursor: pointer;
        }
        .icon-button {
          display: inline-flex; align-items: center; justify-content: center;
          min-width: 44px; min-height: 44px; padding: 8px;
        }
        .icon-button svg { width: 20px; height: 20px; }
        button:hover { opacity: 0.9; }
        label { display: block; font-size: 0.875rem; color: ${muted}; margin-bottom: 4px; }
        .input-group { display: flex; gap: 8px; }
        input {
          flex: 1; min-width: 0; padding: 8px 10px; font-size: 0.95rem;
          border-radius: 7px; border: 1px solid ${border}; background: ${cardBg}; color: ${text};
        }
        .status { margin-top: 8px; min-height: 18px; font-size: 0.85rem; color: ${muted}; }
        .status.ok { color: #059669; font-weight: 600; }
        .status.err { color: #dc2626; }
      </style>
      <div class="box">
        <div class="row">
          <div class="svg-box" part="svg"><img alt="Verification code image" hidden></div>
          ${showAudio ? `<button type="button" class="icon-button" data-action="audio" aria-label="Listen to verification code" title="Listen to verification code">
            <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false"><path d="M8 5v14l11-7z"></path></svg>
          </button>` : ''}
          ${showRefresh ? `<button type="button" class="icon-button" data-action="refresh" aria-label="Get a new verification code" title="Get a new verification code">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
              <path d="M20 7v5h-5M4 17v-5h5M5 10a7 7 0 0 1 12-3l3 5M19 14a7 7 0 0 1-12 3l-3-5"></path>
            </svg>
          </button>` : ''}
        </div>
        <label for="captcha-answer">${labelText}</label>
        <div class="input-group">
          <input id="captcha-answer" type="text" autocomplete="off" autocapitalize="characters" placeholder="${placeholderText}" />
          ${showVerify ? '<button type="button" data-action="verify">Check</button>' : ''}
        </div>
        <div class="status" role="status" aria-live="polite"></div>
      </div>
    `;

    this.imageEl = this.shadowRoot.querySelector('.svg-box img');
    if (this.currentImage) {
      this.imageEl.src = this.currentImage;
      this.imageEl.hidden = false;
    }
    this.inputEl = this.shadowRoot.querySelector('#captcha-answer');
    this.statusEl = this.shadowRoot.querySelector('.status');
    this.inputEl.value = prevValue;

    this.shadowRoot.querySelector('[data-action="audio"]')?.addEventListener('click', () => this.speakCode());
    this.shadowRoot.querySelector('[data-action="refresh"]')?.addEventListener('click', () => this.loadChallenge());
    this.shadowRoot.querySelector('[data-action="verify"]')?.addEventListener('click', () => this.verify());
    this.inputEl.addEventListener('keydown', (e) => {
      if (e.key === 'Enter') {
        e.preventDefault();
        this.verify();
      }
    });
  }

  setStatus(message, state = '') {
    this.statusEl.textContent = message;
    this.statusEl.className = `status ${state}`.trim();
  }

  async speakCode() {
    if (!this.challengeId) {
      this.setStatus('Please load a verification challenge first.', 'err');
      return;
    }

    try {
      const url = new URL(this.getAttribute('audio-url') || '/custom-captcha/audio', window.location.href);
      url.searchParams.set('challengeId', this.challengeId);
      const response = await fetch(url, { headers: { Accept: 'application/json' } });
      if (!response.ok) {
        const data = await response.json();
        throw new Error(data.error || 'Audio verification is unavailable.');
      }

      const objectUrl = URL.createObjectURL(await response.blob());
      const audio = new Audio(objectUrl);
      audio.addEventListener('ended', () => URL.revokeObjectURL(objectUrl), { once: true });
      try {
        await audio.play();
      } catch (error) {
        URL.revokeObjectURL(objectUrl);
        throw error;
      }
      this.setStatus('Playing audio code...');
    } catch (error) {
      this.setStatus(error instanceof Error ? error.message : 'Audio verification is unavailable.', 'err');
    }
  }

  async loadChallenge() {
    this.verificationToken = '';
    this.setStatus('Loading challenge...');
    const url = this.getAttribute('challenge-url') || '/custom-captcha/challenge';

    try {
      const res = await fetch(url, { headers: { Accept: 'application/json' } });
      const data = await res.json();
      if (!res.ok || typeof data.image !== 'string' || !data.image.startsWith('data:image/png;base64,')) {
        throw new Error('Invalid challenge response.');
      }
      this.challengeId = data.challengeId;
      this.currentImage = data.image;
      this.imageEl.src = data.image;
      this.imageEl.hidden = false;
      this.inputEl.value = '';
      this.setStatus('');
    } catch {
      this.setStatus('Could not load verification challenge.', 'err');
    }
  }

  async verify() {
    const answer = this.inputEl.value.trim();
    if (!answer) {
      this.setStatus('Please enter the code first.', 'err');
      return null;
    }

    this.setStatus('Verifying...');
    const verifyUrl = this.getAttribute('verify-url') || '/custom-captcha/verify';
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

    const res = await fetch(verifyUrl, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
      },
      body: JSON.stringify({
        challengeId: this.challengeId,
        answer,
      }),
    });

    const data = await res.json();

    if (res.ok && data.ok) {
      this.verificationToken = data.verificationToken;
      this.setStatus('Verified.', 'ok');
      this.dispatchEvent(
        new CustomEvent('captcha-verified', {
          detail: { token: data.verificationToken },
          bubbles: true,
          composed: true,
        })
      );
      return data.verificationToken;
    }

    this.verificationToken = '';
    this.setStatus(data.error || 'Verification failed.', 'err');
    this.dispatchEvent(
      new CustomEvent('captcha-error', {
        detail: { error: data.error || 'Verification failed.' },
        bubbles: true,
        composed: true,
      })
    );

    if (data.attemptsRemaining === 0) {
      await this.loadChallenge();
    }
    return null;
  }
}

if (!customElements.get('custom-captcha')) {
  customElements.define('custom-captcha', CustomCaptchaElement);
}
