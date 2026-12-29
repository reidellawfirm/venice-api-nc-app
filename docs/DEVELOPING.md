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

Use `/a0/usr/workdir/nc_apps/package-apps.sh` or build a tarball whose root folder is
`venice_api_nc_app/`.

**The archive MUST contain the php-scoped `vendor/` directory.** `AppInfo\\Application::boot()`
hard-requires `vendor/james-heinrich/getid3/getid3/getid3.php`, and the publish/PDF/RTF
libraries are autoloaded from `vendor/` under the `OCA\\VeniceApi\\Vendor\\` prefix. Exclude
only `node_modules`, `tests`, `.git`, `screenshots`, `vendor-bin` and `*.map` — never `vendor`.

Rebuilding the scoped vendor from scratch (what the `composer.json` post-install script does):

```bash
composer install --no-dev --no-scripts
# php-scoper is a dev tool, installed under vendor-bin/php-scoper, so run it from there:
vendor-bin/php-scoper/vendor/humbug/php-scoper/bin/php-scoper add-prefix \\
  --prefix='OCA\\VeniceApi\\Vendor' --output-dir='.' --working-dir='./vendor/' -f \\
  --config="$PWD/scoper.inc.php"
composer dump-autoload --no-dev --no-scripts
```

Note the `--config` path must be passed explicitly when the working dir is `./vendor/`.
After building, always verify the archive boots:

```bash
tar -tzf dist/venice_api_nc_app-<version>.tar.gz | grep -c 'venice_api_nc_app/vendor/'
tar -xzOf dist/venice_api_nc_app-<version>.tar.gz \\
  venice_api_nc_app/vendor/james-heinrich/getid3/getid3/getid3.php | head -1   # namespace OCA\\VeniceApi\\Vendor;
```

The 1.0.0 and 1.0.1 archives shipped without `vendor/` and failed to boot on every
request (`Failed opening required .../vendor/james-heinrich/getid3/getid3/getid3.php`);
1.0.2 fixed it by shipping the scoped vendor.

## Release

Follow `/a0/usr/projects/nextcloud_apps/NEXTCLOUD-APPSTORE-SUBMISSION.md`. The App Store
needs an RSA cert with CN = app id, a GitHub release asset whose URL ends in `.tar.gz`,
and screenshots uploaded to the listing.
