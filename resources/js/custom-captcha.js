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
  ];

  constructor() {
    super();
    this.attachShadow({ mode: 'open' });
    this.challengeId = null;
    this.code = '';
    this.currentSvg = '';
    this.verificationToken = '';
  }

  connectedCallback() {
    if ('speechSynthesis' in window) {
      window.speechSynthesis.getVoices();
      window.speechSynthesis.addEventListener?.('voiceschanged', () => {
        window.speechSynthesis.getVoices();
      });
    }
    this.render();
    this.loadChallenge();
  }

  attributeChangedCallback(name, oldValue, newValue) {
    if (this.isConnected && oldValue !== newValue) {
      this.render();
      if (this.svgBox && this.currentSvg) {
        this.svgBox.innerHTML = this.currentSvg;
      }
    }
  }

  boolAttr(name, fallback = true) {
    if (!this.hasAttribute(name)) return fallback;
    const val = (this.getAttribute(name) || '').toLowerCase();
    return !['false', '0', 'off', 'no'].includes(val);
  }

  numAttr(name, fallback) {
    const raw = parseFloat(this.getAttribute(name));
    return Number.isFinite(raw) ? raw : fallback;
  }

  get token() {
    return this.verificationToken;
  }

  pickVoice() {
    if (!('speechSynthesis' in window)) return null;
    const voices = window.speechSynthesis.getVoices() || [];
    if (!voices.length) return null;

    const gender = (this.getAttribute('voice-gender') || 'female').toLowerCase();
    const preferredName = (this.getAttribute('preferred-voice') || '').trim().toLowerCase();
    const lang = (this.getAttribute('lang') || navigator.language || 'en-GB').toLowerCase();
    const langPrefix = lang.split('-')[0];

    const femaleHints = [
      'female', 'woman', 'girl',
      'samantha', 'victoria', 'karen', 'moira', 'fiona', 'tessa', 'serena',
      'kate', 'susan', 'zoe', 'ava', 'allison', 'nina', 'hazel', 'aria',
      'jenny', 'michelle', 'sonia', 'libby', 'google uk english female',
    ];
    const maleHints = [
      'male', 'man', 'boy',
      'daniel', 'alex', 'fred', 'oliver', 'arthur', 'thomas', 'george',
      'ryan', 'guy', 'christopher', 'google uk english male',
    ];

    let pool = voices;
    if (gender === 'female') {
      const nonMale = voices.filter((v) => !/\bmale\b/i.test(v.name));
      if (nonMale.length) pool = nonMale;
    } else if (gender === 'male') {
      const nonFemale = voices.filter((v) => !/\bfemale\b/i.test(v.name));
      if (nonFemale.length) pool = nonFemale;
    }

    const score = (v) => {
      const n = (v.name || '').toLowerCase();
      const uri = (v.voiceURI || '').toLowerCase();
      const vLang = (v.lang || '').toLowerCase();
      let s = 0;

      if (preferredName && (n.includes(preferredName) || uri.includes(preferredName))) {
        s += 100;
      }
      if (vLang === lang) s += 20;
      else if (vLang.startsWith(langPrefix)) s += 10;

      if (gender === 'female' && femaleHints.some((h) => n.includes(h) || uri.includes(h))) {
        s += 30;
      } else if (gender === 'male' && maleHints.some((h) => n.includes(h) || uri.includes(h))) {
        s += 30;
      }

      if (v.localService) s += 3;
      if (v.default) s += 1;
      return s;
    };

    return [...pool].sort((a, b) => score(b) - score(a))[0] || null;
  }

  render() {
    const isDark = (this.getAttribute('theme') || 'light') === 'dark';
    const voiceEnabled = this.boolAttr('voice-enabled', true);
    const showAudio = voiceEnabled && this.boolAttr('show-audio', true);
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
          <div class="svg-box" part="svg"></div>
          ${showAudio ? '<button type="button" data-action="audio" aria-label="Listen to verification code">Listen</button>' : ''}
          ${showRefresh ? '<button type="button" data-action="refresh" aria-label="Get a new verification code">Refresh</button>' : ''}
        </div>
        <label for="captcha-answer">${labelText}</label>
        <div class="input-group">
          <input id="captcha-answer" type="text" autocomplete="off" autocapitalize="characters" placeholder="${placeholderText}" />
          ${showVerify ? '<button type="button" data-action="verify">Check</button>' : ''}
        </div>
        <div class="status" role="status" aria-live="polite"></div>
      </div>
    `;

    this.svgBox = this.shadowRoot.querySelector('.svg-box');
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

  speakCode() {
    if (!this.boolAttr('voice-enabled', true)) {
      this.setStatus('Audio playback is disabled.', 'err');
      return;
    }
    if (!this.code) {
      this.setStatus('Audio is not available on this challenge flow.', 'err');
      return;
    }
    if (!('speechSynthesis' in window)) {
      this.setStatus('Speech synthesis is not supported in this browser.', 'err');
      return;
    }

    window.speechSynthesis.getVoices();
    window.speechSynthesis.cancel();

    const separator = this.getAttribute('separator') ?? ', ';
    const utterance = new SpeechSynthesisUtterance(this.code.split('').join(separator));
    const voice = this.pickVoice();

    if (voice) {
      utterance.voice = voice;
      utterance.lang = voice.lang;
    } else {
      utterance.lang = this.getAttribute('lang') || navigator.language || 'en-GB';
    }

    utterance.rate = this.numAttr('rate', 0.85);
    utterance.pitch = this.numAttr('pitch', 1.15);
    utterance.volume = this.numAttr('volume', 1.0);

    window.speechSynthesis.speak(utterance);
    this.setStatus(voice ? `Playing audio (${voice.name})...` : 'Playing audio code...');
  }

  async loadChallenge() {
    this.verificationToken = '';
    this.setStatus('Loading challenge...');
    const url = this.getAttribute('challenge-url') || '/custom-captcha/challenge';

    try {
      const res = await fetch(url, { headers: { Accept: 'application/json' } });
      const data = await res.json();
      this.challengeId = data.challengeId;
      this.code = '';
      this.currentSvg = data.svg;
      this.svgBox.innerHTML = data.svg;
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
