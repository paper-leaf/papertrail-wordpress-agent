# Plugin update endpoint — design

Date: 2026-12-16
Status: approved

## Intent

Paper Leaf manages plugin updates by hand and does not turn on WordPress auto-updates. The one exception is security fixes. When a plugin on PaperTrail's global "safe to update" allowlist has a CVE, such as Gravity Forms, a person should be able to update it from PaperTrail with one click, on all sites or on chosen ones, without logging in to each site. The agent has to make that safe on the WordPress side.

## Goals

- A token-authenticated `POST` endpoint that updates **one installed plugin, identified by slug**, to the version WordPress offers as its update.
- Report the result in the same response: previous and new version, whether an optional `min_version` (the CVE's fixed-in version) is now met, and a post-update health check.
- If the request times out, PaperTrail can still confirm the result through the existing `GET /dependencies`.

## Non-goals

- Deciding *which* plugins may be updated, or on which sites. PaperTrail keeps the global per-plugin allowlist, and a person picks the sites at click time (see the handoff).
- A local opt-in on the site. Every site running the agent accepts update calls. This was decided on purpose: the allowlist is the control.
- Detecting git or Composer-managed plugins. If a later deploy overwrites the update, that's accepted; PaperTrail's regular `/dependencies` polling will show the regression.
- Updating themes, WordPress core, or the agent itself.
- Installing plugins, or updating to anything other than the version WordPress itself offers.

## Anti-goals (a failure even if it works)

- The request can influence **what code is installed**. It must never accept a package URL, a version to install, or a file path. Only a slug is accepted, and the package comes from WordPress's own update data on the server.
- Unauthenticated or weakly authenticated access to any write. Updates need both the token **and** a request from PaperTrail's fixed IP.
- A caller-IP check that trusts a client-supplied header by default, which would let anyone fake their IP.
- Partial or concurrent updates that leave a plugin half-installed.

## Approaches considered

- **A. Synchronous update that survives a disconnect (chosen).** The update runs inside the request, with `ignore_user_abort(true)` so it finishes even if PaperTrail's connection drops. The reply carries the result; on timeout PaperTrail checks `/dependencies`. This has the fewest moving parts and reports failures immediately with a reason.
- B. Asynchronous: reply `202` with a job id and run the update from WP-Cron. Rejected: WP-Cron only fires on site traffic, so quiet sites could sit unpatched, and failure reasons would need storing for later retrieval.
- C. Plain synchronous update. Rejected: a dropped connection can leave the result unknown or the update half-finished. A fixes this for one extra line.
- Shelling out to WP-CLI. Rejected: `exec` is often disabled and the `wp` binary is often absent. WP-CLI calls `Plugin_Upgrader` internally anyway.

## Design

### Route

`POST papertrail/v1/update-plugin`, which is also reachable at `POST /api/v1/papertrail/agent/update-plugin` through the existing rewrite. Its `permission_callback` is a new `papertrail_wordpress_agent_check_update_permission`. That runs the existing token check first, so a bad or missing token still gets the same `401` as every other route, and then the caller IP check below. The read routes are unchanged and have no IP check.

Request body (JSON):

| Field | Required | Notes |
|---|---|---|
| `slug` | yes | Must match `^[a-z0-9][a-z0-9._-]{0,199}$` (no slashes; the slug is only compared against installed plugins, never used in a path) |
| `min_version` | no | The version that fixes the CVE; compared with `version_compare`. Must match `^[0-9A-Za-z.+-]{1,50}$`, else `400 papertrail_invalid_min_version` |

### Caller IP check (update route only)

- **Allowed IPs:** the default is `['68.183.199.241']`, PaperTrail's fixed outbound IP, held in a plugin constant. A site can replace the list by defining `PAPERTRAIL_WP_AGENT_ALLOWED_IPS` in `wp-config.php`, as an array or a comma-separated string. This lets the IP change without a release. Anyone who can edit `wp-config.php` already controls the site, so this adds no risk. An empty list allows nothing.
- **Caller IP:** by default this is `$_SERVER['REMOTE_ADDR']`, which a client can't fake.
- **Proxied sites** (Cloudflare, load balancers, managed-host proxies): there, `REMOTE_ADDR` is the proxy. A developer can define `PAPERTRAIL_WP_AGENT_CLIENT_IP_HEADER` in `wp-config.php` as the `$_SERVER` key holding the real client IP, for example `'HTTP_CF_CONNECTING_IP'` or `'HTTP_X_FORWARDED_FOR'`. Then:
  - If the header holds a comma-separated list, use the **last** entry, which is the one the nearest proxy added. Earlier entries are supplied by the client.
  - If the configured header is missing or empty, reject the request. Never fall back to `REMOTE_ADDR`.
  - Set this only on sites where the origin server can't be reached except through that proxy. Otherwise the header can be faked. The README must say this.
- **Comparison:** the caller IP must pass `FILTER_VALIDATE_IP`. Compare IPs in binary form (`inet_pton`), so different spellings of one IPv6 address match. Exact matches only, with no CIDR ranges.
- **On failure:** `403 papertrail_ip_not_allowed`, with the IP the site saw in `data.client_ip` to help debug proxy setups. Only callers with a valid token ever see this response. The rejection is written to the audit log.

### Steps

1. Validate `slug` against the pattern. If it fails: `400 papertrail_invalid_slug`.
2. Refuse if `DISALLOW_FILE_MODS` is true, or if `wp_is_file_mod_allowed('papertrail_plugin_update')` is false: `409 papertrail_file_mods_disallowed`.
3. Resolve the slug to a plugin file with `get_plugins()`, using the existing `papertrail_wordpress_agent_plugin_slug()`. If there are 0 matches: `404 papertrail_plugin_not_found`. If there is more than one: `409 papertrail_plugin_ambiguous`. If the slug is the agent's own: `400 papertrail_self_update_refused`.
4. Take core's atomic upgrader lock, `WP_Upgrader::create_lock('papertrail_wordpress_agent_update', 600)`. It uses `INSERT IGNORE` into the option `papertrail_wordpress_agent_update.lock`, and core clears a stale lock after 600 s. `add_option` isn't atomic: it reads first and then does an `INSERT … ON DUPLICATE KEY UPDATE`. If the lock is already held: `409 papertrail_update_in_progress`. Release it on every path.
5. Call `ignore_user_abort(true)` and raise the time limit with `set_time_limit(300)` where the host allows it.
6. Refresh update data with `wp_update_plugins()`, because CVE fixes are usually newer than the cached transient.
7. Decide (an offered version counts as an update only if it is newer than the installed one):
   - `min_version` given and installed ≥ `min_version` → `already_current`. Nothing is updated, even if a newer version is offered, because the endpoint only applies security fixes.
   - No newer version offered → `no_update_available` if a `min_version` was given (and not met), otherwise `already_current`.
   - Otherwise → update.
8. Check the filesystem: `WP_Filesystem()` must succeed without credentials (direct access). There is no way to supply FTP credentials over REST. If it fails: `500 papertrail_filesystem_unavailable`.
9. Run `Plugin_Upgrader::bulk_upgrade([$file])` with a quiet skin, and collect the skin's errors. If it fails: `502 papertrail_update_failed`, with the upgrader's messages. Don't use `upgrade()`: outside cron it silently deactivates an active plugin, and nothing over REST would reactivate it (`deactivate_plugin_before_upgrade`, WP 6.8). `bulk_upgrade` is what core's AJAX updater uses. It turns on maintenance mode while an active plugin's files are swapped. If the upgrader throws, turn maintenance mode off and rethrow, so a third-party filter error can't leave the site showing the maintenance page.
10. Re-read the installed version with `get_plugins()` (clear the `plugins` cache first). With `bulk_upgrade` the plugin stays active if it was active before.
11. Run a health check: a loopback `wp_remote_get(add_query_arg('papertrail_health', time(), home_url('/')))` with `Cache-Control: no-cache` (to get past page caches), timeout 15 s. Record the HTTP status, and record a failure on a 5xx status or a connection error. Then call `wp_update_plugins()` once to rebuild the update data that `bulk_upgrade` cleared. wp-admin does this on its own, but REST doesn't, and without it `/dependencies` would report `stale: true` until cron runs. Steps 10 and 11 only happen after a successful update.
12. Release the lock, append an audit record, and respond.

### Success response (200)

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

`min_version_satisfied` is `null` when no `min_version` was sent. `health.checked` is `false` when nothing was updated.

Errors use the standard WordPress REST shape (`code`, `message`, `data.status`) with the codes above.

### Audit log

Each attempt that passes authentication is recorded in a non-autoloaded option (keeping the last 50): time, slug, versions, status or error code, and health. The admin page shows these entries as a table. Uninstall deletes the option.

### Other changes

- README: replace "No route writes anything" and the "read-only" wording, and document the endpoint, its error codes and the security model.
- The plugin header `Description`: drop "read-only".
- Bump the version to 1.5.0, in both the header and the constant.

### Testing

As with the existing tests, the pure logic gets unit tests against stubs: slug validation, slug-to-file resolution (none, one, ambiguous, self), the result builder (status selection, `min_version` comparison), and the audit-log trimming. The upgrader, the filesystem and the loopback can't run under the stubs, so they get a manual test on a local WordPress site:

- an outdated plugin is updated
- a plugin that's already up to date returns `already_current`
- `DISALLOW_FILE_MODS` is refused
- a second update sent at the same time gets `409`
- a request with a bad token gets `401`
- **a premium plugin (Gravity Forms) on a site with a valid licence** updates. The same plugin on a site with no licence returns `no_update_available` or a `502` with a readable message, not a fatal error or a hang.
- a valid token from a non-allowed IP gets `403 papertrail_ip_not_allowed`. Test with `PAPERTRAIL_WP_AGENT_ALLOWED_IPS` set to the local machine's IP, then to another IP.

The IP logic is also unit-tested: header vs `REMOTE_ADDR`, last entry of a list, missing header rejected, IPv6 spellings, invalid IPs, and the constant override (array or string).

## Calls made by Claude (check these)

- **No automatic rollback** if the health check fails. The failure is reported, and PaperTrail alerts. Core's rollback-on-fatal only runs inside its own auto-updater, and copying it here is real extra complexity. Revisit this if you want it.
- The agent refuses to update itself, because it already updates itself through plugin-update-checker and replacing its own files mid-request is risky.
- The write route uses the same token as the read routes, with no separate write token. The IP check is the second factor.
- The IP check runs after the token check, so unauthenticated scanners can't tell this route has an IP restriction.
- Exact IP matches only, with no CIDR support, until a need appears.
- An outdated or missing `min_version` is not an error. The response returns `200` with `min_version_satisfied: false`, so PaperTrail decides what to do.
- `no_update_available` is a `200`, not an error. It is the common case when a CVE has no fix released yet.
