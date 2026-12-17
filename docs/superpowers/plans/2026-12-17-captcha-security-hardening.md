# CAPTCHA Security Hardening Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Remove client-visible answers and make challenge and token state changes race-safe.

**Architecture:** Store the challenge answer and digest in Cache, use Laravel Cache locks for per-challenge and per-token critical sections, and keep public JSON responses limited to SVG metadata and a verification token.

**Tech Stack:** PHP 8.2+, Laravel 11-13 Illuminate components, PHPUnit, Orchestra Testbench.

**Spec:** `docs/superpowers/specs/2026-12-17-captcha-security-hardening-design.md`

## Global Constraints

- PHP remains `^8.2`.
- Laravel supported ranges remain `^11.0 || ^12.0 || ^13.0`.
- No plaintext answer may appear in `CaptchaController::show()` output or JavaScript response handling.
- Cache-lock critical sections must cover read, mutation, and delete/pull operations.
- Route verification must use `web` middleware plus the existing throttle.

## Review Focus

- Concurrent challenge verification must consume only one correct result.
- Concurrent token consumption must allow only one success.
- Expired and malformed challenges must return stable 400 responses.
- Attempt limits must remain bounded after repeated failures.
- SVG/config values must remain bounded and safe.
- Challenge JSON must never expose `code`, with the test pinned to `CaptchaServiceTest`.
- Token replay must fail after first consumption, pinned to `CaptchaServiceTest`.

---

### Task 1: Add test harness

**Files:**
- Modify: `composer.json`
- Create: `phpunit.xml`
- Create: `tests/CaptchaServiceTest.php`

- [ ] **Step 1: Add PHPUnit and Orchestra Testbench dev requirements.**

Update `composer.json` `require-dev` with `phpunit/phpunit` at a PHP 8.2-compatible range and `orchestra/testbench` at a range compatible with Laravel 11-13.

- [ ] **Step 2: Configure PHPUnit.**

Create `phpunit.xml` that loads `vendor/autoload.php`, uses `tests` suffix, and sets `APP_KEY=base64:...`.

- [ ] **Step 3: Create a Testbench test class.**

Create `tests/CaptchaServiceTest.php` with a temporary Laravel application and array Cache configured for each test.

- [ ] **Step 4: Run the test suite to establish baseline.**

Run: `composer test`
Expected: PHP environment and test harness execute without service implementation assertions.

### Task 2: Remove plaintext answer

**Files:**
- Modify: `src/Services/CaptchaService.php`
- Test: `tests/CaptchaServiceTest.php`
- Modify: `resources/js/custom-captcha.js`

- [ ] **Step 1: Write a failing test asserting challenge JSON has no `code`.**

Assert `createChallenge()` keys are `challengeId`, `svg`, and `expiresInSeconds`; assert `code` is absent.

- [ ] **Step 2: Run the test and confirm it fails.**

Run: `vendor/bin/phpunit tests/CaptchaServiceTest.php --filter=testChallengeDoesNotExposeAnswer`
Expected: FAIL because `code` is still returned.

- [ ] **Step 3: Add `code` to the Cache payload only.**

Add a server-only `code` field to the challenge Cache record and remove `code` from the public array returned by `createChallenge()`.

- [ ] **Step 4: Remove plaintext response handling in JavaScript.**

Remove `this.code = data.code` and replace browser audio source with server-rendered audio or disable audio for this package, because the answer must not be returned. The existing audio button must remain unavailable unless a server-side audio endpoint is implemented.

- [ ] **Step 5: Run the test and confirm it passes.**

Run: `vendor/bin/phpunit tests/CaptchaServiceTest.php --filter=testChallengeDoesNotExposeAnswer`
Expected: PASS.

### Task 3: Serialize challenge verification

**Files:**
- Modify: `src/Services/CaptchaService.php`
- Test: `tests/CaptchaServiceTest.php`

- [ ] **Step 1: Write failing tests for expiry and bounded attempts.**

Assert expired challenges return 400 and attempts stop at `max_attempts`.

- [ ] **Step 2: Run tests and confirm failures only if existing behavior differs.**

Run: `vendor/bin/phpunit tests/CaptchaServiceTest.php --filter='testExpired|testAttempt'`
Expected: relevant failures reveal race or payload assumptions.

- [ ] **Step 3: Add a per-challenge lock around verify.**

Use `Cache::lock("custom_captcha:verify_lock:{$challengeId}", 10)->block(5, function () use (...) { ... });`.

Inside the lock, read the record, validate expiry, increment attempts, persist failures, delete successful/expired records, and issue the token.

Add the server-only code to the payload and compare a normalized answer against `hashAnswer($challengeId, $normalized)` rather than storing or trusting a returned answer.

- [ ] **Step 4: Run focused tests.**

Run: `vendor/bin/phpunit tests/CaptchaServiceTest.php --filter='testExpired|testAttempt|testChallengeDoesNotExposeAnswer'`
Expected: PASS.

### Task 4: Serialize verification-token consumption

**Files:**
- Modify: `src/Services/CaptchaService.php`
- Test: `tests/CaptchaServiceTest.php`

- [ ] **Step 1: Write a failing replay test.**

Issue a token, consume it once, assert the second consumption is false.

- [ ] **Step 2: Run the replay test.**

Run: `vendor/bin/phpunit tests/CaptchaServiceTest.php --filter=testVerificationTokenCannotBeReplayed`
Expected: PASS on sequential replay, because no regression in current behavior.

- [ ] **Step 3: Add per-token lock around pull.**

Use `Cache::lock("custom_captcha:consume_lock:{$nonce}", 10)->block(5, function () use (...) { return Cache::pull(...) === true; });`.

- [ ] **Step 4: Run replay test.**

Run: `vendor/bin/phpunit tests/CaptchaServiceTest.php --filter=testVerificationTokenCannotBeReplayed`
Expected: PASS.

### Task 5: Bound configuration and route middleware

**Files:**
- Modify: `src/Services/CaptchaService.php`
- Modify: `src/Http/Controllers/CaptchaController.php`
- Modify: `routes/web.php`
- Modify: `config/custom-captcha.php`
- Test: `tests/CaptchaServiceTest.php`

- [ ] **Step 1: Add failing bounds tests.**

Assert code length is clamped to 4-12, TTL is clamped to 30-3600, attempt count is clamped to 1-10, SVG dimensions are clamped to 120-600 and 40-180.

- [ ] **Step 2: Implement private bounded config helpers.**

Use private methods for integer bounds and apply them in challenge creation and SVG generation.

- [ ] **Step 3: Add web middleware to package routes.**

Change route middleware to `['web', 'throttle:30,1']`.

- [ ] **Step 4: Add controller validation limits.**

Keep `challengeId` max 100 and reduce answer max to the configured maximum code length plus 1.

- [ ] **Step 5: Run focused tests.**

Run: `vendor/bin/phpunit tests/CaptchaServiceTest.php`
Expected: PASS.

### Task 6: Add security and robustness coverage

**Files:**
- Create: `tests/CaptchaControllerTest.php`
- Modify: `phpunit.xml`

- [ ] **Step 1: Add controller tests for method validation and JSON shape.**

Assert missing answer returns 422, challenge JSON omits `code`, and malformed challenge IDs return 400.

- [ ] **Step 2: Add SVG escaping test.**

Assert malformed charset values cannot emit HTML outside escaped SVG text nodes.

- [ ] **Step 3: Run complete suite.**

Run: `composer test`
Expected: all tests pass.

- [ ] **Step 4: Run static or syntax validation.**

Run: `find src routes config tests -name '*.php' -print0 | xargs -0 -n1 php -l`
Expected: no syntax errors.
