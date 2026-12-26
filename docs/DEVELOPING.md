# Developing the Venice AI integration

Fork of `nextcloud/integration_openai` 6.1.0, specialised for the Venice AI API.

## Architecture

| Piece | Role |
|---|---|
| `lib/AppInfo/Application.php` | Bootstrap: registers TaskProcessing listener, notifier, config lexicon |
| `lib/Service/ServiceConfig.php` | Immutable service configuration (one Venice service) |
| `lib/Service/ServicesService.php` | CRUD for the stored service(s), credentials, defaults |
| `lib/Service/VeniceAPIService.php` | All HTTP calls to Venice, response normalisation, quota accounting |
| `lib/Service/StreamingService.php` | SSE parser for streamed chat completions |
| `lib/TaskProcessing/ProviderFactory.php` | Builds one provider per (service, selected model, task type) |
| `lib/TaskProcessing/*Provider.php` | 28 TaskProcessing providers (text, image, STT, TTS) |
| `lib/Controller/*` | Admin/personal settings API, service CRUD, quota rules |
| `src/components/*.vue` | Admin + personal settings UI (built to `js/` with vite) |

Nextcloud's Assistant app never calls this app's code: it submits TaskProcessing
tasks and this app's registered providers are discovered by the core.

## Venice-specific behaviours to keep intact

1. Streamed requests must send `Accept-Encoding: identity` (see `request()`); Nextcloud
   core advertises `br, gzip` and Venice answers brotli, which Guzzle's StreamHandler
   cannot inflate → empty SSE → `Text generation error: []`.
2. `n` is pinned to 1 for chat and image requests.
3. `/models` needs an explicit `?type=text|image|tts|asr`; the default returns text only.
4. `e2ee-*` models are filtered out of the picker.
5. No `/completions`, `/images/edits`, `/audio/translations` on Venice: those paths were
   remapped (chat/completions, /image/edit, always /audio/transcriptions).
6. Transcription `response_format` must be `json` or `text`; subtitles are synthesised.
7. Locked sampling params: a 400 containing "Cannot override enforced sampling params"
   triggers one retry with the named params removed.

## Build

```bash
npm ci
npm run build        # writes js/venice_api_nc_app-*.mjs + chunk
```

The templates load `js/venice_api_nc_app-adminSettings.mjs` and
`js/venice_api_nc_app-personalSettings.mjs`. Commit the built `js/` files (the store
ships them), but not `js/*.map`.

## Tests

The app's unit tests live under `tests/unit` (PHPUnit 11, installed through
`vendor-bin/phpunit`). From the app root:

```bash
composer install --no-scripts            # brings in nextcloud/ocp for the OCP stubs
composer bin phpunit install             # PHPUnit into vendor-bin/phpunit/vendor
vendor/bin/phpunit --configuration tests/phpunit.xml --no-coverage
```

`tests/bootstrap.php` has two modes:

- **Inside a Nextcloud server checkout** (`../../../lib/base.php` exists): it uses the real
  server bootstrap and loads the app, so the `#[Group('DB')]` tests run against a database.
- **Standalone** (no server tree): it autoloads `OCA\VeniceApi\` from `lib/` and the OCP
  interfaces from `vendor/nextcloud/ocp`, stubs the Nextcloud `Test\TestCase` /
  `Test\Util\User\Dummy` helpers and **skips** the `#[Group('DB')]` classes (which need the
  server container and a database). The pure unit tests still run.

There are also dependency-free harness scripts that need nothing beyond the PHP CLI:

```bash
php tests/verify-venice-helpers.php    # locked-param parsing, error envelope, subtitles
php tests/verify-stream-parser.php     # real Venice SSE fixtures (identity + brotli outage)
php tests/verify-reasoning-effort.php  # per-model reasoning effort validation
php tests/verify-image-extras.php      # inpaint modality + new image endpoints
```

Current standalone result: 189 tests, 493 assertions, 0 failures, 59 skipped (the DB group).

## Validation before release

- `php -l` on every PHP file
- App Store `info.xml` schema check: lxml + `info.xsd` + `pre-info.xslt`
  (`SCHEMA VALID` required)
- `<id>` in `appinfo/info.xml` must equal the directory name (`venice_api_nc_app`)
- every `Util::addScript()` target must exist under `js/`
- bump `<version>` in `appinfo/info.xml` on every release

## Packaging

Use `/a0/usr/workdir/nc_apps/package-apps.sh` (add `venice_api_nc_app` to its apps
list) or build a tarball whose root folder is `venice_api_nc_app/`.

## Release

Follow `/a0/usr/projects/nextcloud_apps/NEXTCLOUD-APPSTORE-SUBMISSION.md`. The App Store
needs an RSA cert with CN = app id, a GitHub release asset whose URL ends in `.tar.gz`,
and screenshots uploaded to the listing.
