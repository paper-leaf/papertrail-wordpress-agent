# PaperTrail WordPress Agent

A WordPress plugin that connects a site to [PaperTrail](https://paper-leaf.com),
Paper Leaf's site-management interface. It exposes **read-only** site and plugin
data over an authenticated REST API so PaperTrail can track versions and
available updates across managed sites.

- **Requires:** WordPress 5.6+, PHP 7.4+
- **Version:** 1.4.0

## How it works

The plugin registers REST routes under the `papertrail/v1` namespace and adds a
rewrite so PaperTrail can call them at a stable, friendly path:

| PaperTrail path | REST route | Returns |
|---|---|---|
| `GET /api/v1/papertrail/agent/status` | `papertrail/v1/status` | Liveness check |
| `GET /api/v1/papertrail/agent/overview` | `papertrail/v1/overview` | Site, PHP, WP, theme info |
| `GET /api/v1/papertrail/agent/dependencies` | `papertrail/v1/dependencies` | Installed plugins + available updates |

Every route requires a valid token (see below). No route writes anything.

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

## Admin page

Under **PaperTrail Agent** in the WordPress admin a site owner can:

- paste and save the connection token PaperTrail generated for the environment,
- release (delete) the stored token so a new one can be applied,
- run a "Test connection" check that confirms the agent endpoint is reachable
  and guarded.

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
