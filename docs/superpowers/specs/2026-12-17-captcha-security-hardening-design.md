# CAPTCHA Security Hardening Design

## Intent

Keep the existing Blade/Web Component API while removing the plaintext CAPTCHA answer from client responses and closing challenge/token race conditions.

## Approaches

1. Keep the answer only in the SVG/JS flow, unchanged. Rejected because the challenge response exposes the answer.
2. Add a cryptographic answer digest and locks only. Rejected because it would not remove the existing plaintext response.
3. Server-only answer storage plus Laravel Cache locks and bounded input/configuration. Selected.

## Goals

- The challenge JSON never contains `code`.
- The generated answer exists only in server-side challenge Cache payloads.
- Challenge verification and attempt mutations run under a per-challenge lock.
- Verification-token consumption runs under a per-token lock.
- Package routes use `web` middleware and throttling.
- Configuration and request inputs are bounded.
- Focused tests cover answer secrecy, expiry, attempt limits, token replay, malformed input, and SVG safety.

## Non-goals

- Replacing Laravel Cache or proving deployment-specific cache atomicity.
- Binding verification tokens to users or forms.
- Adding third-party CAPTCHA providers.
