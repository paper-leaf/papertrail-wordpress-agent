# Plugin Update Endpoint Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add a token-authenticated `POST papertrail/v1/update-plugin` route that updates one installed plugin, by slug, to the version WordPress offers, and reports the result.

**Architecture:** A new `includes/plugin-update.php` holds pure helpers (validation, slug resolution, the update decision, result/health/audit builders, the lock, the caller IP check) plus the impure route callback, which wires them to `Plugin_Upgrader`. `includes/rest.php` only gains the route registration. Pure helpers are unit-tested against the existing WordPress stubs; the upgrader path is verified by hand on a local WordPress site.

**Tech Stack:** PHP 7.4+ (no syntax newer than 7.4 — CI lints on 7.4), WordPress 5.6+ core APIs, PHPUnit 11 with the stubs in `tests/bootstrap.php`.

**Spec:** `docs/superpowers/specs/2026-12-16-plugin-update-endpoint-design.md`

## Global Constraints

- Plugin source must parse on PHP 7.4: no union types, `mixed`, `match`, nullsafe operator, named arguments, or constructor promotion.
- All functions are prefixed `papertrail_wordpress_agent_`; options are prefixed `papertrail_wordpress_agent_`.
- The request never supplies a package URL, version-to-install, or file path. Only `slug` and optional `min_version` are read.
- Slug pattern: `^[a-z0-9][a-z0-9._-]{0,199}$`. `min_version` pattern: `^[0-9A-Za-z.+-]{1,50}$`.
- Error codes/statuses exactly as the spec: `papertrail_invalid_slug` 400, `papertrail_invalid_min_version` 400, `papertrail_self_update_refused` 400, `papertrail_plugin_not_found` 404, `papertrail_plugin_ambiguous` 409, `papertrail_file_mods_disallowed` 409, `papertrail_update_in_progress` 409, `papertrail_filesystem_unavailable` 500, `papertrail_update_failed` 502, `papertrail_ip_not_allowed` 403 (with `data.client_ip`).
- Lock TTL 600 s; `set_time_limit(300)`; health-check timeout 15 s; audit log keeps 50 entries.
- The route's `permission_callback` is `papertrail_wordpress_agent_check_update_permission` (Task 3), which checks the token first and then the caller IP. The read routes keep `papertrail_wordpress_agent_check_token` and get no IP check.
- Default allowed IP: `68.183.199.241`. Override constants, defined in `wp-config.php`: `PAPERTRAIL_WP_AGENT_ALLOWED_IPS` (array or comma-separated string) and `PAPERTRAIL_WP_AGENT_CLIENT_IP_HEADER` (a `$_SERVER` key). Validate params inside the callback, not via route `args` (WordPress validates `args` before the permission callback, which would answer unauthenticated callers with validation errors).
- Release version: 1.5.0.

## Review Focus

1. **Non-string params** (`slug` sent as an array or number, `min_version` as an array) → a clean 400, never a PHP warning or type error. Test in Task 1.
2. **Offered version not newer than installed** (vendor pulled a release; stale transient) → no update performed. Test in Task 2.
3. **`min_version` already met but a newer version is offered** → `already_current`, nothing updated, because the endpoint must not widen beyond security fixes. Test in Task 2.
4. **A previous request died mid-update** (PHP or FPM killed it) and left the lock → the next request after the TTL proceeds and isn't stuck at 409 forever. Test in Task 4.
5. **Upgrader fails** (premium plugin with an expired licence, download error) → 502 with the upgrader's messages, lock released, audit entry written. The lock release is tested in Task 4 (`with_update_lock` releases when the callback returns a `WP_Error`); the 502 itself is verified by hand in Task 4.
6. **A spoofed forwarding header** (`X-Forwarded-For: 68.183.199.241, <real ip>`, or the header sent to a site that hasn't opted in to trusting it) → rejected. Only the last entry of the configured header counts, and with no configured header only `REMOTE_ADDR` counts. Test in Task 3.

---

### Task 1: Input validation and slug resolution

**Files:**
- Create: `includes/plugin-update.php`
- Modify: `papertrail-wordpress-agent.php` (add `require ... 'includes/plugin-update.php'` after the `rest.php` require)
- Modify: `tests/bootstrap.php` (require `includes/plugin-update.php` after `rest.php`)
- Test: `tests/PluginUpdateTest.php`

**Interfaces:**
- Consumes: `papertrail_wordpress_agent_plugin_slug(string $file): string` (existing, `includes/rest.php`)
- Produces:
  - `papertrail_wordpress_agent_is_valid_slug($slug): bool` (accepts any type; non-string → false)
  - `papertrail_wordpress_agent_is_valid_min_version($version): bool` (any type; non-string → false. Callers treat absent/`null`/`''` as "not given" *before* calling this)
  - `papertrail_wordpress_agent_resolve_plugin_file(string $slug, array $installed, string $own_file)`: returns the plugin file `string`, or a `WP_Error` (`papertrail_plugin_not_found` 404, `papertrail_plugin_ambiguous` 409, `papertrail_self_update_refused` 400). `$installed` has the shape of `get_plugins()`; `$own_file` is the agent's plugin basename (e.g. `papertrail-wordpress-agent/papertrail-wordpress-agent.php`). Error data is `['status' => N]`.

- [ ] **Step 1: Write the failing tests** in `tests/PluginUpdateTest.php` (`final class PluginUpdateTest extends TestCase`)

```php
public function test_valid_slugs(): void {
    foreach (['wordfence', 'wp-seo', 'a', 'acf.pro', 'plugin_9'] as $s) {
        $this->assertTrue(papertrail_wordpress_agent_is_valid_slug($s), $s);
    }
}
public function test_invalid_slugs(): void {
    foreach (['', 'Wordfence', '-lead', '../etc', 'a/b', 'a b', str_repeat('a', 201), ['wordfence'], 123, null] as $s) {
        $this->assertFalse(papertrail_wordpress_agent_is_valid_slug($s));
    }
}
public function test_min_version_validation(): void {
    foreach (['7.11.1', '1.0.0-beta.2', '2.0+build'] as $v) { $this->assertTrue(papertrail_wordpress_agent_is_valid_min_version($v), $v); }
    foreach (['', '1.0 ', '<script>', str_repeat('1', 51), ['1.0'], 1.0] as $v) { $this->assertFalse(papertrail_wordpress_agent_is_valid_min_version($v)); }
}
public function test_resolve_finds_single_match(): void {
    $installed = ['wordfence/wordfence.php' => [], 'hello.php' => []];
    $this->assertSame('wordfence/wordfence.php', papertrail_wordpress_agent_resolve_plugin_file('wordfence', $installed, 'papertrail-wordpress-agent/papertrail-wordpress-agent.php'));
    $this->assertSame('hello.php', papertrail_wordpress_agent_resolve_plugin_file('hello', $installed, 'papertrail-wordpress-agent/papertrail-wordpress-agent.php'));
}
public function test_resolve_not_found(): void   // slug 'missing' → WP_Error code papertrail_plugin_not_found, data ['status' => 404]
public function test_resolve_ambiguous(): void   // ['hello.php'=>[], 'hello/hello.php'=>[]], slug 'hello' → papertrail_plugin_ambiguous, 409
public function test_resolve_refuses_self(): void // slug 'papertrail-wordpress-agent' with own file installed → papertrail_self_update_refused, 400
```

- [ ] **Step 2: Run the tests and confirm they fail**

Run: `composer test -- --filter PluginUpdateTest`
Expected: FAIL. The functions aren't defined yet (fatal "Call to undefined function", or the file isn't found until it's created).

- [ ] **Step 3: Implement the three functions in `includes/plugin-update.php`**

Start the file with the same `defined('ABSPATH') || exit;` guard as `rest.php`. Use `preg_match` with the Global Constraints patterns. Check `is_string` first so a non-string never reaches `preg_match`. Use the `D` modifier (or `\z`) so a trailing newline can't pass. Resolution: collect the files where `papertrail_wordpress_agent_plugin_slug($file) === $slug`. Check for self before counting matches.

- [ ] **Step 4: Run the tests and confirm they pass**

Run: `composer test`
Expected: all tests PASS (the existing tests are untouched).

- [ ] **Step 5: Commit**

```bash
git add includes/plugin-update.php papertrail-wordpress-agent.php tests/bootstrap.php tests/PluginUpdateTest.php
git commit -m "feat: validate update-plugin inputs and resolve slug to plugin file"
```

---

### Task 2: Update decision, health and result builders

**Files:**
- Modify: `includes/plugin-update.php`
- Test: `tests/PluginUpdateTest.php`

**Interfaces:**
- Produces:
  - `papertrail_wordpress_agent_update_decision(string $installed, string $available, string $min): string`, which returns `'update'`, `'already_current'` or `'no_update_available'`. `''` means "none" for `$available` and `$min`.
  - `papertrail_wordpress_agent_health_result(bool $checked, ?int $http_status, ?string $error): array`, which returns `['checked' => bool, 'ok' => ?bool, 'http_status' => ?int, 'error' => ?string]`
  - `papertrail_wordpress_agent_build_update_result(array $facts): array`. `$facts` has the keys `status, slug, plugin_file, active, previous_version, current_version, available_version, min_version` (string, `''` = not given) and `health` (from `health_result`). It returns the spec's success body: the same keys, with `min_version` turned into `null` when `''`, plus `min_version_satisfied` (`null` if no min_version, otherwise `version_compare(current_version, min_version, '>=')`).

- [ ] **Step 1: Write the failing tests**

```php
/** @dataProvider decisions */
public function test_update_decision(string $installed, string $available, string $min, string $expected): void {
    $this->assertSame($expected, papertrail_wordpress_agent_update_decision($installed, $available, $min));
}
public static function decisions(): array {
    return [
        'newer offered, no min'          => ['1.0', '1.1', '',    'update'],
        'newer offered, min unmet'       => ['1.0', '1.2', '1.1', 'update'],
        'min met, newer offered'         => ['1.1', '1.2', '1.1', 'already_current'],   // Review Focus 3
        'min unmet, nothing offered'     => ['1.0', '',    '1.1', 'no_update_available'],
        'nothing offered, no min'        => ['1.0', '',    '',    'already_current'],
        'offered equals installed'       => ['1.1', '1.1', '',    'already_current'],   // Review Focus 2
        'offered older than installed'   => ['1.2', '1.1', '1.3', 'no_update_available'], // Review Focus 2
        'offered newer but below min'    => ['1.0', '1.1', '1.2', 'update'],
    ];
}
public function test_health_ok_on_200(): void          // (true, 200, null) → ok true
public function test_health_ok_on_404(): void          // (true, 404, null) → ok true (site renders; only 5xx/errors fail)
public function test_health_fails_on_500(): void       // (true, 500, null) → ok false
public function test_health_fails_on_error(): void     // (true, null, 'cURL error 28') → ok false, error kept
public function test_health_not_checked(): void        // (false, null, null) → ['checked'=>false,'ok'=>null,'http_status'=>null,'error'=>null]
public function test_result_min_version_satisfied(): void   // current 7.11.2, min '7.11.1' → min_version '7.11.1', min_version_satisfied true
public function test_result_min_version_unsatisfied(): void // current 1.0, min '1.1' → false
public function test_result_without_min_version(): void     // min '' → min_version null, min_version_satisfied null
```

The case `'offered newer but below min' → 'update'` is deliberate. It still moves the plugin forward, and the result then reports `min_version_satisfied: false`.

- [ ] **Step 2: Run the tests and confirm they fail**

Run: `composer test -- --filter PluginUpdateTest`
Expected: the new tests FAIL with undefined function errors.

- [ ] **Step 3: Implement the three functions**

Decision algorithm, in this order:

```
has_update = available !== '' && version_compare(available, installed, '>')
if min !== '' && version_compare(installed, min, '>=')  → 'already_current'
if !has_update → min !== '' ? 'no_update_available' : 'already_current'
→ 'update'
```

Health: `ok` is `null` when not checked. Otherwise it is `error === null && http_status !== null && http_status < 500`.

- [ ] **Step 4: Run the tests and confirm they pass**

Run: `composer test`
Expected: all PASS.

- [ ] **Step 5: Commit**

```bash
git add includes/plugin-update.php tests/PluginUpdateTest.php
git commit -m "feat: add update decision and result builders"
```

---

### Task 3: Caller IP check

**Files:**
- Modify: `includes/plugin-update.php`
- Test: `tests/PluginUpdateTest.php`

**Interfaces:**
- Consumes: `papertrail_wordpress_agent_check_token(WP_REST_Request $request)` (existing, returns `true` or a `WP_Error`).
- Produces:
  - constant `PAPERTRAIL_WP_AGENT_DEFAULT_ALLOWED_IPS = ['68.183.199.241']`, defined with an `if (! defined(...))` guard
  - `papertrail_wordpress_agent_client_ip(array $server, string $header_key): string`, which returns a valid IP or `''`. When `$header_key === ''` it uses `$server['REMOTE_ADDR']`. Otherwise it uses `$server[$header_key]`, taking the last comma-separated entry, trimmed. A missing header gives `''`, with no fallback. Anything that fails `filter_var(..., FILTER_VALIDATE_IP)` gives `''`.
  - `papertrail_wordpress_agent_allowed_ips($override): array`. When the override is `null`, it returns the default. Otherwise it accepts an array or a comma-separated string, trims the entries, and drops empty ones. An empty result stays empty, so nothing is allowed.
  - `papertrail_wordpress_agent_ip_allowed(string $ip, array $allowed): bool`, which compares `inet_pton` forms. `''` or an invalid IP → false.
  - `papertrail_wordpress_agent_check_update_permission(WP_REST_Request $request)`, which returns `true` or a `WP_Error`. It returns the token check's `WP_Error` unchanged when that fails. It then calls `client_ip($_SERVER, defined('PAPERTRAIL_WP_AGENT_CLIENT_IP_HEADER') ? (string) PAPERTRAIL_WP_AGENT_CLIENT_IP_HEADER : '')` and `allowed_ips(defined('PAPERTRAIL_WP_AGENT_ALLOWED_IPS') ? PAPERTRAIL_WP_AGENT_ALLOWED_IPS : null)`. If the IP isn't allowed, it returns `WP_Error('papertrail_ip_not_allowed', 'Forbidden', ['status' => 403, 'client_ip' => $ip])`. (Task 4 adds the audit write for this rejection.)

- [ ] **Step 1: Write the failing tests**

```php
public function test_client_ip_uses_remote_addr_by_default(): void {
    $server = ['REMOTE_ADDR' => '68.183.199.241', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4'];
    $this->assertSame('68.183.199.241', papertrail_wordpress_agent_client_ip($server, ''));
}
public function test_client_ip_ignores_forwarded_header_unless_configured(): void {   // Review Focus 6
    $this->assertSame('10.0.0.5', papertrail_wordpress_agent_client_ip(['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '68.183.199.241'], ''));
}
public function test_client_ip_uses_last_entry_of_configured_header(): void {        // Review Focus 6
    $server = ['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '68.183.199.241, 203.0.113.7'];
    $this->assertSame('203.0.113.7', papertrail_wordpress_agent_client_ip($server, 'HTTP_X_FORWARDED_FOR'));
}
public function test_client_ip_missing_configured_header_is_empty(): void           // ['REMOTE_ADDR' => '68.183.199.241'], 'HTTP_CF_CONNECTING_IP' → ''
public function test_client_ip_invalid_value_is_empty(): void                       // REMOTE_ADDR 'not-an-ip' → ''
public function test_allowed_ips_default_and_overrides(): void {
    $this->assertSame(['68.183.199.241'], papertrail_wordpress_agent_allowed_ips(null));
    $this->assertSame(['1.1.1.1', '2.2.2.2'], papertrail_wordpress_agent_allowed_ips(' 1.1.1.1, ,2.2.2.2 '));
    $this->assertSame(['1.1.1.1'], papertrail_wordpress_agent_allowed_ips(['1.1.1.1']));
    $this->assertSame([], papertrail_wordpress_agent_allowed_ips(''));
}
public function test_ip_allowed(): void {
    $this->assertTrue(papertrail_wordpress_agent_ip_allowed('68.183.199.241', ['68.183.199.241']));
    $this->assertFalse(papertrail_wordpress_agent_ip_allowed('68.183.199.24', ['68.183.199.241']));
    $this->assertTrue(papertrail_wordpress_agent_ip_allowed('2001:db8::1', ['2001:0db8:0:0:0:0:0:1']));
    $this->assertFalse(papertrail_wordpress_agent_ip_allowed('', ['68.183.199.241']));
    $this->assertFalse(papertrail_wordpress_agent_ip_allowed('68.183.199.241', []));
    $this->assertFalse(papertrail_wordpress_agent_ip_allowed('68.183.199.241', ['garbage']));
}
public function test_update_permission_token_failure_wins(): void      // no stored token, REMOTE_ADDR allowed → code papertrail_no_token (401), not the IP error
public function test_update_permission_rejects_wrong_ip(): void        // valid token, $_SERVER['REMOTE_ADDR']='203.0.113.7' → papertrail_ip_not_allowed, data ['status'=>403,'client_ip'=>'203.0.113.7']
public function test_update_permission_allows_papertrail_ip(): void    // valid token, $_SERVER['REMOTE_ADDR']='68.183.199.241' → true
```

The permission tests set `$_SERVER['REMOTE_ADDR']` and restore it in `tearDown()`. They store the token the same way `TokenAuthTest::storeToken` does. The `wp-config` constants can't be undefined once defined, so the override paths are covered only through the pure functions above. Don't define those constants in tests.

- [ ] **Step 2: Run the tests and confirm they fail**

Run: `composer test -- --filter PluginUpdateTest`
Expected: the new tests FAIL with undefined function errors.

- [ ] **Step 3: Implement the five items in Produces**

- [ ] **Step 4: Run the tests and confirm they pass**

Run: `composer test`
Expected: all PASS.

- [ ] **Step 5: Commit**

```bash
git add includes/plugin-update.php tests/PluginUpdateTest.php
git commit -m "feat: restrict plugin updates to PaperTrail's fixed IP"
```

---

### Task 4: Lock, audit log, route and upgrader wiring

**Files:**
- Modify: `includes/plugin-update.php`
- Modify: `includes/rest.php` (register the route in `papertrail_wordpress_agent_register_routes`)
- Modify: `tests/bootstrap.php` (stubs: `add_option`, `update_option`, `delete_option`, `is_wp_error`, all backed by `$GLOBALS['papertrail_test_options']`. `add_option` returns false if the key exists)
- Test: `tests/PluginUpdateTest.php`

**Interfaces:**
- Consumes: everything from Tasks 1–3.
- Produces:
  - constants `PAPERTRAIL_WP_AGENT_UPDATE_LOCK_OPTION = 'papertrail_wordpress_agent_update_lock'` and `PAPERTRAIL_WP_AGENT_UPDATE_LOG_OPTION = 'papertrail_wordpress_agent_update_log'`. Define them in `includes/plugin-update.php` with `if (! defined(...)) define(...)` so the test bootstrap can load the file.
  - `papertrail_wordpress_agent_acquire_update_lock(string $slug, int $now): bool`. It stores `['slug' => $slug, 'expires' => $now + 600]` with `add_option(..., '', 'no')`. If the add fails and the stored lock's `expires <= $now`, it deletes the lock and tries `add_option` once more.
  - `papertrail_wordpress_agent_release_update_lock(): void`
  - `papertrail_wordpress_agent_with_update_lock(string $slug, callable $fn)`, which returns `$fn()`'s result, or `WP_Error('papertrail_update_in_progress', ..., ['status' => 409])` if the lock isn't acquired. It releases the lock in `finally`.
  - `papertrail_wordpress_agent_append_audit_entry(array $log, array $entry, int $max = 50): array`, which puts the newest entry first and trims to `$max`.
  - `papertrail_wordpress_agent_rest_update_plugin(WP_REST_Request $request)`, the route callback. It returns `array|WP_Error`.
  - The audit entry shape: `['time' => gmdate('c'), 'slug' => string, 'outcome' => status-or-error-code, 'previous_version' => ?string, 'current_version' => ?string, 'health_ok' => ?bool, 'message' => ?string]`

- [ ] **Step 1: Write the failing tests**

```php
public function test_lock_acquire_and_held(): void {
    $this->assertTrue(papertrail_wordpress_agent_acquire_update_lock('a', 1000));
    $this->assertFalse(papertrail_wordpress_agent_acquire_update_lock('b', 1001));
}
public function test_lock_expired_is_retaken(): void {   // Review Focus 4
    papertrail_wordpress_agent_acquire_update_lock('a', 1000);
    $this->assertTrue(papertrail_wordpress_agent_acquire_update_lock('b', 1600));
    $this->assertSame('b', $GLOBALS['papertrail_test_options']['papertrail_wordpress_agent_update_lock']['slug']);
}
public function test_with_lock_releases_after_wp_error(): void {  // Review Focus 5
    $r = papertrail_wordpress_agent_with_update_lock('a', function () { return new WP_Error('papertrail_update_failed', 'x', ['status' => 502]); });
    $this->assertSame('papertrail_update_failed', $r->get_error_code());
    $this->assertArrayNotHasKey('papertrail_wordpress_agent_update_lock', $GLOBALS['papertrail_test_options']);
}
public function test_with_lock_releases_after_exception(): void  // callback throws RuntimeException → expectException, then lock key absent
public function test_with_lock_returns_409_when_held(): void      // pre-acquire with time(); with_update_lock → code papertrail_update_in_progress, data status 409; callback never runs
public function test_audit_newest_first_and_trimmed(): void       // append 3 entries with max 2 → count 2, [0] is the last appended
```

Reset `$GLOBALS['papertrail_test_options'] = []` in `setUp()`.

- [ ] **Step 2: Run the tests and confirm they fail**

Run: `composer test -- --filter PluginUpdateTest`
Expected: the new tests FAIL. The functions are undefined, or the stubs are missing.

- [ ] **Step 3: Add the stubs, then implement the lock and audit helpers**

`with_update_lock` acquires the lock with `time()`.

- [ ] **Step 4: Run the tests and confirm they pass**

Run: `composer test`
Expected: all PASS.

- [ ] **Step 5: Implement `papertrail_wordpress_agent_rest_update_plugin`** and register the route

Register the route in `rest.php`: `'methods' => 'POST'`, `'callback' => 'papertrail_wordpress_agent_rest_update_plugin'`, `'permission_callback' => 'papertrail_wordpress_agent_check_update_permission'`, with no `args`.

The callback follows the spec's Steps 1–12 in order. Details the spec leaves open:
- Read the params with `$request->get_param('slug')` and `get_param('min_version')`. A `min_version` that is `null` or `''` counts as not given. Any other value must pass `is_valid_min_version`.
- File-mod check: `! wp_is_file_mod_allowed('papertrail_plugin_update')`.
- Before calling core APIs, `require_once` these from `ABSPATH . 'wp-admin/includes/'`: `plugin.php`, `file.php`, `misc.php`, `class-wp-upgrader.php`.
- Own file: `plugin_basename(PAPERTRAIL_WP_AGENT_FILE)`.
- Wrap spec Steps 5–11 in `papertrail_wordpress_agent_with_update_lock($slug, function () use (...) { ... })`.
- Refresh: call `wp_update_plugins()`, then read `get_site_transient('update_plugins')->response[$file]->new_version`. The entry may be an object or an array; reuse the same normalisation as `build_packages`.
- Filesystem: `get_filesystem_method() !== 'direct'` → `papertrail_filesystem_unavailable`.
- Upgrade: `$skin = new WP_Ajax_Upgrader_Skin(); $result = (new Plugin_Upgrader($skin))->upgrade($file);`. The update failed if `$result` is a `WP_Error` or is not `true`, or if `$skin->get_errors()->has_errors()`. The message is `implode('; ', $skin->get_error_messages())` (or the `WP_Error`'s message).
- Re-read: call `wp_clean_plugins_cache(false)`, then `get_plugins()[$file]['Version']`.
- Active: `is_plugin_active($file) || (is_multisite() && is_plugin_active_for_network($file))`.
- Health: `wp_remote_get(home_url('/'), ['timeout' => 15, 'sslverify' => apply_filters('https_local_ssl_verify', false)])`. Only run it when the status is `update`.
- Audit: write one entry per authenticated attempt, including validation errors, 409s, and the 403 IP rejections from `check_update_permission` (add the audit write there for the IP failure only, never for token failures). Save with `update_option(LOG, $log, false)`. The simplest way is one private helper called at every return point of the callback.

- [ ] **Step 6: Lint and run the full suite**

Run: `find . -path ./vendor -prune -o -name '*.php' -print | xargs -n1 php -l | grep -v 'No syntax errors'; composer test`
Expected: lint prints nothing, and all tests PASS.

- [ ] **Step 7: Verify by hand on a local WordPress site**

Install the branch's plugin on a local WordPress site, save a token, re-save Permalinks, and install an outdated plugin (for example an older Hello Dolly or Akismet zip from wordpress.org). With `TOKEN` and `SITE` set, run:

`curl -s -X POST -H "PaperTrail-Token: $TOKEN" -H 'Content-Type: application/json' -d '{"slug":"akismet","min_version":"0.1"}' $SITE/api/v1/papertrail/agent/update-plugin`

Expected results:
1. Outdated plugin, no `min_version` → `status: updated`, versions differ, `health.ok: true`.
2. The same call again → `already_current`.
3. `{"slug":"akismet","min_version":"0.1"}` → `already_current`, `min_version_satisfied: true`.
4. Bad token → 401 `papertrail_invalid_token`. A valid token with `define('PAPERTRAIL_WP_AGENT_ALLOWED_IPS', '203.0.113.9');` → 403 `papertrail_ip_not_allowed` with `client_ip` = your local IP. (Steps 1–3 and 5–9 need `PAPERTRAIL_WP_AGENT_ALLOWED_IPS` set to the IP your curl arrives from, usually `127.0.0.1` or the Docker gateway. Read it from the 403's `client_ip`.)
5. `{"slug":"../x"}` → 400 `papertrail_invalid_slug`. `{"slug":["a"]}` → 400.
6. `{"slug":"nope"}` → 404.
7. Add `define('DISALLOW_FILE_MODS', true);` to `wp-config.php` → 409 `papertrail_file_mods_disallowed`. Then remove it.
8. Manually `update_option('papertrail_wordpress_agent_update.lock', time(), false)` (via `wp eval`) → 409 `papertrail_update_in_progress`. Then delete it.
9. Edit the cached transient's package URL for a plugin so it points to a 404 (`wp eval`), then update → 502 `papertrail_update_failed`, the lock option is gone, and the audit log has the entry.
10. **Premium plugin:** on a site with Gravity Forms and a valid licence, plus an older Gravity Forms version installed, `{"slug":"gravityforms"}` → `updated`. With the licence key removed → `no_update_available` or `502 papertrail_update_failed` with a readable message. Record which one in the PR description, because the Laravel side tells users what to expect.

- [ ] **Step 8: Commit**

```bash
git add includes/plugin-update.php includes/rest.php tests/bootstrap.php tests/PluginUpdateTest.php
git commit -m "feat: add update-plugin REST endpoint"
```

---

### Task 5: Admin audit table, uninstall, docs and version

**Files:**
- Modify: `views/admin-page.php`
- Modify: `uninstall.php`
- Modify: `papertrail-wordpress-agent.php` (header `Description`, `Version`, `PAPERTRAIL_WP_AGENT_VERSION`)
- Modify: `README.md`

**Interfaces:**
- Consumes: `PAPERTRAIL_WP_AGENT_UPDATE_LOG_OPTION`, and the audit entry shape from Task 4.

- [ ] **Step 1: Add the "Security updates from PaperTrail" table to the admin page**

Put it below the token forms, shown whether or not a token is applied. If the log option is empty, show "No updates have been run." Otherwise use a `widefat striped` table with the columns Time, Plugin, Outcome, From, To, Health. Escape every cell with `esc_html`. Show Health as "OK", "Failed", or "—" when `null`.

- [ ] **Step 2: Clean up on uninstall**

Add `'papertrail_wordpress_agent_update.lock'` (core lock option; see the Task 4 ruling) and `'papertrail_wordpress_agent_update_log'` to `$papertrail_options` in `uninstall.php`.

- [ ] **Step 3: Update the plugin header and version**

New Description: `Securely connects this WordPress site to PaperTrail: reports site and plugin data, and applies PaperTrail-triggered plugin security updates, over an authenticated REST API.` Set `Version: 1.5.0` and `PAPERTRAIL_WP_AGENT_VERSION = '1.5.0'`.

- [ ] **Step 4: Update the README**

- Fix the intro and the "No route writes anything" line, which are no longer true.
- Add the `POST /api/v1/papertrail/agent/update-plugin` row to the routes table.
- Add an "Updating a plugin" section with the request and response (copy the spec's JSON example), the error-code table, and the decision rules.
- Add a "Caller IP restriction" subsection. Cover the default IP; the `PAPERTRAIL_WP_AGENT_ALLOWED_IPS` and `PAPERTRAIL_WP_AGENT_CLIENT_IP_HEADER` constants with examples (`'HTTP_CF_CONNECTING_IP'`); and a warning in bold to set the header constant only when the origin can't be reached except through that proxy.
- Add security notes: only the slug is accepted; there is no local opt-in, so PaperTrail's allowlist is the control; there is no rollback; and a git deploy may revert an update.
- Bump the version line to 1.5.0.

- [ ] **Step 5: Lint, test, and check the admin page**

Run: `find . -path ./vendor -prune -o -name '*.php' -print | xargs -n1 php -l | grep -v 'No syntax errors'; composer test`
Expected: lint prints nothing, and all tests PASS. On the local site, the PaperTrail Agent page shows the entries from Task 4 Step 7.

- [ ] **Step 6: Commit**

```bash
git add views/admin-page.php uninstall.php papertrail-wordpress-agent.php README.md
git commit -m "feat: show update audit log, document update endpoint, bump to 1.5.0"
```

---

### Task 6: Crash rollback and shared `auto_updater` lock

Added after the final review, from comparing our flow with core's updaters. Spec section: "Crash rollback and the shared lock".

**Files:**
- Modify: `includes/plugin-update.php`
- Modify: `tests/PluginUpdateTest.php`, `tests/bootstrap.php` (stubs as needed)
- Modify: `README.md` (the endpoint section: new error codes, when rollback applies, the loopback-failure choice, the longer maintenance window for active plugins; remove or replace any "no rollback" wording)

**Interfaces:**
- Consumes: `papertrail_wordpress_agent_with_update_lock`, `papertrail_wordpress_agent_update_locked`, `papertrail_wordpress_agent_run_health_check`, `papertrail_wordpress_agent_health_result`, the existing `WP_Upgrader` test stub.
- Produces:
  - `papertrail_wordpress_agent_parse_scrape_result(string $body, string $key): array`, which returns `['found' => bool, 'fatal' => bool, 'message' => ?string]`. `found` is false when the start/end markers for `$key` are missing. `fatal` is true only when the JSON between the markers is an array with a `type` key. `message` is `"PHP Fatal error: <first line of message> in <file> on line <line>"` when fatal, else null.
  - `papertrail_wordpress_agent_can_roll_back(bool $was_active, string $wp_version, string $file): bool`, which is true only when `$was_active`, `version_compare($wp_version, '6.6', '>=')`, and `dirname($file) !== '.'`.
  - `papertrail_wordpress_agent_with_update_lock` also takes `WP_Upgrader::create_lock('auto_updater')` (no timeout argument, so core's default applies) after our lock. If that fails, it releases ours and returns `409 papertrail_update_in_progress` with the message "WordPress's own background updates are running. Try again later." It releases `auto_updater` and then ours in `finally`.
  - New error codes: `papertrail_update_rolled_back` (502, data `status, attempted_version, restored_version, fatal_error`) and `papertrail_rollback_failed` (500, data `status, attempted_version, fatal_error, rollback_error`).

- [ ] **Step 1: Write the failing tests**
  - `parse_scrape_result`:
    - markers absent → `found` false, `fatal` false
    - markers with body `true` → found, not fatal
    - markers with `{"type":1,"message":"Uncaught Error: x\nStack trace...","file":"/p/a.php","line":7}` → fatal, message `PHP Fatal error: Uncaught Error: x in /p/a.php on line 7`
    - markers for a different key → not found
    - malformed JSON between the markers → found, not fatal
  - `can_roll_back`:
    - `(true,'6.6','a/a.php')` true
    - `(true,'7.2','a/a.php')` true
    - `(false,'7.2','a/a.php')` false
    - `(true,'6.5.5','a/a.php')` false
    - `(true,'7.2','hello.php')` false
  - Lock:
    - `auto_updater` lock held (pre-set `auto_updater.lock` to `time()` in the options store) → `with_update_lock` returns 409, the callback never runs, our lock is released, and the `auto_updater` lock is untouched
    - after a normal run, both lock options are gone
    - after an exception, both are gone

- [ ] **Step 2: Run the tests and confirm they fail.** Run `composer test -- --filter PluginUpdateTest`. Expect the new tests to fail.

- [ ] **Step 3: Implement.** Write the two pure helpers and the lock change. Then add the rollback block in `update_locked`, after the successful `bulk_upgrade`, following the spec section exactly:
  - record whether the plugin was active *before* the upgrade
  - turn maintenance on again, read `$upgrading`, set the scrape transient, make the loopback request, parse the result
  - restore or keep the update, always turn maintenance off, and use `try/catch (Throwable)`
  - fall back to the existing health check when `can_roll_back` is false

  `restore_temp_backup` and `delete_temp_backup` take the array form, a list of `['dir','slug','src']`. Audit entries for the two new codes carry the fatal error message.

- [ ] **Step 4: Run the tests, the lint and the full suite, and confirm they pass.**

- [ ] **Step 5: Update the README** (see Files).

- [ ] **Step 6: Commit.**

The manual crash test is the controller's: a local zip of a plugin version that fatals on load, offered through a test mu-plugin.

---

### Task 7: Replace the custom fatal check with core's `has_fatal_error()`

Spec: the "Amendment: use core's fatal check, and roll back like core" section.

**Files:** modify `includes/plugin-update.php`, `tests/PluginUpdateTest.php`, `tests/bootstrap.php`, `README.md`.

**Interfaces:**
- Produces `papertrail_wordpress_agent_core_fatal_check(): array`, which returns `['fatal' => bool, 'message' => ?string]`. It binds a closure to `new WP_Automatic_Updater()` with scope `WP_Automatic_Updater::class`, calls `has_fatal_error()`, and reads `fatal_error_message` only when `property_exists`. When `fatal` is true and there is no message, `message` is `'A fatal error was detected, or the check for one could not run.'`.
- Keeps unchanged:
  - `can_roll_back`
  - the lock helpers and the 409
  - the codes `papertrail_update_rolled_back` (502) and `papertrail_rollback_failed` (500), with their data keys
  - restore verification
  - the opcache invalidation helper

- [ ] **Step 1: Tests.**
  - Add a `WP_Automatic_Updater` stub in `bootstrap.php` with a protected `has_fatal_error()` and a private `?string $fatal_error_message`, both driven by globals.
  - Test `core_fatal_check`:
    - fatal with a message
    - fatal without a message, which gets the generic message
    - no fatal
  - Delete the tests for removed helpers.
- [ ] **Step 2: Implement.**
  - Replace the custom scrape path with the amendment's sequence.
  - Delete the helpers the amendment lists as removed.
  - After the fatal check passes, run the existing `run_health_check()`.
- [ ] **Step 3: README.** Say that rollback uses WordPress core's own check and that it rolls back when the check cannot run, as core does. Remove the Basic-auth sentence and the "deliberate difference" wording.
- [ ] **Step 4:** Lint and `composer test`.
- [ ] **Step 5:** Commit.
