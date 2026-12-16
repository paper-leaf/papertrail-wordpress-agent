# PaperTrail WordPress Agent

A WordPress plugin that connects a site to [PaperTrail](https://paper-leaf.com),
Paper Leaf's site-management interface. It exposes site and plugin data over an
authenticated REST API so PaperTrail can track versions and available updates
across managed sites, and lets PaperTrail apply plugin **security updates** to
one plugin at a time through a token- and IP-protected endpoint.

- **Requires:** WordPress 5.6+, PHP 7.4+
- **Version:** 1.5.0

## How it works

The plugin registers REST routes under the `papertrail/v1` namespace and adds a
rewrite so PaperTrail can call them at a stable, friendly path:

| PaperTrail path | REST route | Returns |
|---|---|---|
| `GET /api/v1/papertrail/agent/status` | `papertrail/v1/status` | Liveness check |
| `GET /api/v1/papertrail/agent/overview` | `papertrail/v1/overview` | Site, PHP, WP, theme info |
| `GET /api/v1/papertrail/agent/dependencies` | `papertrail/v1/dependencies` | Installed plugins + available updates |
| `POST /api/v1/papertrail/agent/update-plugin` | `papertrail/v1/update-plugin` | Updates one installed plugin (see below) |

Every route requires a valid token (see below). The three `GET` routes are
read-only. The `POST` route updates a plugin and also requires the caller's IP to
be allowed (see [Caller IP restriction](#caller-ip-restriction)).

### Authentication

Each request must present the connection token, either as:

- a `PaperTrail-Token: <token>` header (preferred), or
- an `Authorization: Bearer <token>` header (fallback).

The token is stored as a SHA-256 hash in the `papertrail_wordpress_agent_token`
option, and the presented token is compared against that hash with
`hash_equals()`. The plaintext token is never stored.

### The `dependencies` endpoint and update freshness

`dependencies` reports update availability from WordPress's cached
`update_plugins` transient. It does **not** trigger a synchronous update check,
because that would make the request wait on an outbound call to wordpress.org
and can time out on hosts that block outbound traffic. If the cache is empty the
response includes `"stale": true`; WordPress refreshes the cache on its own
schedule.

## Updating a plugin

`POST /api/v1/papertrail/agent/update-plugin` updates **one installed plugin,
identified by slug**, to the version WordPress itself offers as its update. It
needs the token and a request from an allowed IP.

Request body (JSON):

| Field | Required | Notes |
|---|---|---|
| `slug` | yes | Must match `^[a-z0-9][a-z0-9._-]{0,199}$` |
| `min_version` | no | The version that fixes the CVE, compared with `version_compare`. Must match `^[0-9A-Za-z.+-]{1,50}$` |

Success response (`200`):

```json
{
  "status": "updated | already_current | no_update_available",
  "slug": "wordfence",
  "plugin_file": "wordfence/wordfence.php",
  "active": true,
  "previous_version": "7.10.0",
  "current_version": "7.11.2",
  "available_version": "7.11.2",
  "min_version": "7.11.1",
  "min_version_satisfied": true,
  "health": { "checked": true, "ok": true, "http_status": 200, "error": null }
}
```

`min_version_satisfied` is `null` when no `min_version` was sent. `health.checked`
is `false` when nothing was updated.

Errors use the standard WordPress REST shape (`code`, `message`, `data.status`):

| Code | Status | Meaning |
|---|---|---|
| `papertrail_invalid_slug` | 400 | `slug` is missing or doesn't match the pattern |
| `papertrail_invalid_min_version` | 400 | `min_version` doesn't match the pattern |
| `papertrail_self_update_refused` | 400 | The slug is this agent; it updates itself (see [Updates](#updates)) |
| `papertrail_plugin_not_found` | 404 | No installed plugin has that slug |
| `papertrail_plugin_ambiguous` | 409 | More than one installed plugin matches the slug |
| `papertrail_file_mods_disallowed` | 409 | `DISALLOW_FILE_MODS` is set, or file changes are otherwise blocked |
| `papertrail_update_in_progress` | 409 | Another update through this endpoint is running (lock held, cleared after 10 minutes), or WordPress's own background updates are running (core's `auto_updater` lock). A hard-killed update can leave the `auto_updater` lock in place for up to an hour |
| `papertrail_filesystem_unavailable` | 500 | WordPress can't write files directly (it would need FTP credentials) |
| `papertrail_update_failed` | 502 | The upgrader failed; the message carries its reasons |
| `papertrail_update_rolled_back` | 502 | The new version caused a PHP fatal error on the home page, so the previous version was restored. `data`: `attempted_version`, `restored_version`, `fatal_error` |
| `papertrail_rollback_failed` | 500 | The new version caused a fatal error **and the previous version could not be restored**. The site may be down; needs urgent attention. `data`: `attempted_version`, `fatal_error`, `rollback_error` |
| `papertrail_ip_not_allowed` | 403 | Valid token, but the caller IP isn't allowed; `data.client_ip` is the IP the site saw |

A missing or bad token gets the same `401` as every other route.

Decision rules:

- An offered version counts as an update only if it is newer than the installed one.
- `min_version` given and the installed version is already at or above it:
  `already_current`. Nothing is updated, even if a newer version is offered,
  because this endpoint only applies security fixes.
- No newer version offered: `no_update_available` if a `min_version` was given
  (and isn't met), otherwise `already_current`. This is a `200`, not an error; it
  is the common case when a CVE has no fix released yet.
- Otherwise the plugin is updated and checked (see below).

After the update, how the site is checked depends on the plugin:

- **Active plugin in its own folder, on WordPress 6.6 or newer** (the same cases
  core's background auto-updater covers): maintenance mode stays on while a
  loopback request (30 s timeout) loads the home page using core's fatal-error
  "scrape" protocol, which lets that one request past the maintenance page and
  reports any PHP fatal error. If there is a fatal error, the previous version
  is restored from the backup the upgrader made, and the call returns
  `papertrail_update_rolled_back` (or `papertrail_rollback_failed` if the
  restore fails). If there is none, `health.ok` is `true`. If the loopback fails
  or its response has no fatal-error result (a page cache or a host blocking
  loopback requests, for example), **the update is kept** and `health.ok` is
  `false` with the reason in `health.error`. This differs from core, which
  rolls back in that case; on hosts that block loopbacks, core's behaviour
  would mean a security fix never sticks.
  A response with no fatal error but a 5xx status (or no status) is also
  `health.ok: false` with the update kept; only a fatal error rolls back. As
  in core, the check waits 2 s first so it doesn't run the old cached plugin
  code, and forwards the request's HTTP Basic auth credentials (if any) so it
  works on password-protected sites. Cookies aren't forwarded.
- **Inactive plugins, single-file plugins in the plugins root (core keeps no
  backup of these), and WordPress older than 6.6**: no rollback. A plain
  loopback request to the home page (15 s timeout) checks the site still
  responds; a 5xx or a connection error is reported as a health failure.

Both checks add a `papertrail_health` timestamp query argument and a
`Cache-Control: no-cache` header so page caches don't answer for the site. They
only cover the front-end home page, so a fatal error that only shows in
wp-admin isn't caught.

The update refreshes WordPress's update data first, then runs
`Plugin_Upgrader::bulk_upgrade`, so a plugin that was active stays active. While
an active plugin's files are swapped, visitors briefly see WordPress's
maintenance mode page; for an active plugin that window also covers the
fatal-error check (normally a few seconds, at most about 32 s). The update runs
inside the request and finishes even if PaperTrail disconnects; if the request
times out, check the result with `GET /dependencies`. Every attempt that passes
authentication is recorded in the `papertrail_wordpress_agent_update_log`
option (last 50) and shown on the admin page. After a successful update the
agent rebuilds WordPress's update data, so `/dependencies` isn't left reporting
stale data.

A call can take a wordpress.org update check, the download, the unzip and up to
about 32 s of fatal-error check (15 s for the plain health check). Callers
should allow at least 120 s; a host's PHP-FPM `request_terminate_timeout` can
still cut a run short.

### Caller IP restriction

The update route only accepts callers from PaperTrail's fixed outbound IP,
`68.183.199.241`. By default the caller is `$_SERVER['REMOTE_ADDR']`, which a
client can't fake. Exact matches only (no CIDR ranges); IPv6 spellings of one
address match each other. The IP check runs after the token check, so callers
without a valid token can't tell the restriction exists.

Two constants, defined in `wp-config.php`, change this:

```php
// Replace the allowed list (array, or a comma-separated string).
define('PAPERTRAIL_WP_AGENT_ALLOWED_IPS', ['68.183.199.241', '203.0.113.7']);
define('PAPERTRAIL_WP_AGENT_ALLOWED_IPS', '68.183.199.241, 203.0.113.7');

// Sites behind a proxy: read the caller IP from this $_SERVER key instead.
define('PAPERTRAIL_WP_AGENT_CLIENT_IP_HEADER', 'HTTP_CF_CONNECTING_IP');
```

An empty allowed list allows nothing. If the header holds a comma-separated
list, the **last** entry is used (the one the nearest proxy added; earlier ones
are client-supplied). If the configured header is missing or empty the request
is rejected; it never falls back to `REMOTE_ADDR`.

**Set `PAPERTRAIL_WP_AGENT_CLIENT_IP_HEADER` only when the origin server can't be
reached except through that proxy. Otherwise anyone can send the header and fake
the IP.**

On dual-stack servers `REMOTE_ADDR` may arrive as an IPv4-mapped IPv6 address
(`::ffff:68.183.199.241`); IPv4-mapped addresses are matched to their IPv4 form
automatically, in either direction. The `client_ip` in the 403 response shows
exactly what the site saw.

## Admin page

Under **PaperTrail Agent** in the WordPress admin a site owner can:

- paste and save the connection token PaperTrail generated for the environment,
- release (delete) the stored token so a new one can be applied,
- run a "Test connection" check that confirms the agent endpoint is reachable
  and guarded,
- review the **Security updates from PaperTrail** table: the last 50 update
  attempts (time, plugin, outcome, versions, health, message).

## Updates

The plugin updates itself from this GitHub repository using
[plugin-update-checker](https://github.com/YahnisElsts/plugin-update-checker).
The repository is public, so no credentials are needed to pull updates. Keep it
public: making it private would stop updates on every site.

**Sites update from the highest version tag, not from the tip of `main`.** The
checker is configured with `setBranch('main')`, and for `main`/`master` it looks
for a GitHub release first, then the tag with the highest version number, and
falls back to the branch only when neither exists. This repository has tags (and
no releases), so a change merged to `main` reaches no site until it is tagged.

### Releasing

1. Bump the `Version` header in `papertrail-wordpress-agent.php` **and** the
   `PAPERTRAIL_WP_AGENT_VERSION` constant to the same version.
2. Merge to `main`.
3. Tag that commit with the same version, prefixed with `v`, and push the tag:

   ```bash
   git tag -a v1.4.1 -m "v1.4.1" origin/main
   git push origin v1.4.1
   ```

Sites see the new version on their next WordPress update check (about every 12
hours, or straight away from **Dashboard → Updates → Check again**).

The tag must match the version in the plugin header. Don't create a GitHub
*release* unless you mean to switch to releases for good: once one exists, the
checker uses the latest release and ignores tags.

### Sites on old versions

These versions can't update themselves and need 1.4.0 or later installed by
hand once:

- **1.2.x** points at the retired Bitbucket repository.
- **1.3.0–1.3.4** with a GitHub token saved on the admin page sends that token
  with every update check. The old tokens are revoked, so GitHub rejects the
  check. (With no token saved, these versions update normally.)

## Installing on a new site

Download `papertrail-wordpress-agent.zip` from the latest
[GitHub Release](https://github.com/paper-leaf/papertrail-wordpress-agent/releases)
and upload it under **Plugins → Add New → Upload Plugin**. Don't use GitHub's
"Download ZIP" button: that unpacks to `papertrail-wordpress-agent-main/` and
includes the dev files.

To publish a release zip, tag the release commit on `main` with its version and
push the tag:

```bash
git tag v1.4.0 && git push origin v1.4.0
```

The `Release` workflow (`.github/workflows/release.yml`) checks that the tag
matches both the `Version` header and `PAPERTRAIL_WP_AGENT_VERSION`, builds the
zip with `git archive` (leaving out the paths marked `export-ignore` in
`.gitattributes`), and attaches it to a new GitHub Release. Installed sites
still update from `main`, not from releases.

## Security notes

- **This repository is public.** Never commit credentials, tokens, or anything
  sensitive. Earlier versions did; those credentials have been revoked. Keep
  GitHub secret-scanning **push protection** enabled on the repo as a backstop.
- **Only a slug is accepted** by the update route. The request can't supply a
  package URL, a version to install, or a file path; the package comes from
  WordPress's own update data on the server.
- **There is no local opt-in.** Every site running the agent accepts update
  calls from an allowed IP with a valid token. PaperTrail's global per-plugin
  allowlist is the control.
- **Rollback is limited to PHP fatal errors on the home page**, for active
  plugins in their own folder on WordPress 6.6+. A fatal error elsewhere (only
  in wp-admin, only on some pages), a broken but non-fatal page, or a failed
  check is reported, not reverted.
- **A git deploy may revert an update.** Plugins managed by git or Composer
  aren't detected; if a later deploy overwrites the update, `/dependencies`
  shows the regression.
- **Premium plugins** (for example Gravity Forms) only update when the site has
  a valid licence. Gravity Forms caches its list of available versions for up
  to 24 hours, so a brand-new release can take up to a day to be offered.
  An update is only offered if the plugin's own updater runs on this request.
  Some premium updaters (for example the common Easy Digital Downloads Software
  Licensing pattern) only register for logged-in admins or during cron, so over
  this endpoint they can report `no_update_available` even when a fix exists.
  Treat `no_update_available` for a premium plugin as "unknown".
- **Multisite:** an update changes the plugin's code for the whole network, and
  the maintenance page shows on every site while it runs. The audit entry is
  recorded on the site that was called.
- **Slug collisions:** an in-house plugin whose folder name matches an
  unrelated wordpress.org plugin, and that has no `Update URI` header, can be
  "updated" to that wordpress.org plugin, exactly as core's own updater would.
  Don't allowlist in-house plugins that lack an `Update URI` header.
- The agent never updates itself through this route, and only plugins are
  updated (not themes or core).
- On upgrade and on uninstall the plugin deletes legacy credential options that
  older versions stored (`..._bitbucket_username`, `..._bitbucket_password`,
  `..._github_token`).

## Development

Install dev dependencies and run the test suite:

```bash
composer install
composer test
```

The tests exercise the plugin's pure logic (token parsing, the auth guard, and
the package builder) against lightweight WordPress stubs — no WordPress install
is required. CI runs them on every push and pull request (see
`.github/workflows/tests.yml`).
