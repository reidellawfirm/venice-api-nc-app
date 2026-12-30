<!--
  - SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
  - SPDX-FileCopyrightText: 2026 Reidel Law Firm, PC
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Change Log

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](http://keepachangelog.com/)
and this project adheres to [Semantic Versioning](http://semver.org/).

## [1.0.4] - 2026-12-30

### Fixed

- TaskProcessing text tasks no longer fail with "No result in Venice AI response." on
  reasoning models. With `kimi-k3-1-pro` (default reasoning effort `max`) the whole small
  output budget (1024 tokens) could be spent on reasoning, returning `finish_reason: length`
  with an empty `content`. The app now detects a reasoning-only response and retries once
  with `venice_parameters.disable_thinking` set (and any explicit `reasoning_effort`
  dropped); the same fallback applies to streamed chat responses.

## [1.0.3] - 2026-12-29

### Fixed

- The settings header uses the Venice mark instead of the OpenAI logo
- Admin quota information loads again: the `/quota-info` and `/admin-quota-info` routes now
  point at `VeniceAPIController` (they still named the removed `OpenAiAPIController`, so
  both endpoints failed and the admin settings showed "Failed to load quota info")
- The app icon is a transparent, single-colour Venice mark instead of a black square: the
  old `img/app.svg` relied on a `<linearGradient>` in `<defs>`, which Nextcloud's SVG
  sanitizer strips, leaving a solid full-bleed rectangle

## [1.0.2] - 2026-12-29

### Fixed

- Ship the php-scoped `vendor/` directory (getID3, PEL, RTF-to-HTML, PDF parser) inside
  the release archive. `Application::boot()` loads getID3 and the document extractors are
  autoloaded from `vendor/`; without it the app failed to boot with
  "Failed opening required .../vendor/james-heinrich/getid3/getid3/getid3.php".

## [1.0.1] - 2026-12-29

### Added

- App Store screenshots for the admin settings (Venice AI service form and the model
  picker with capabilities, pricing and the Venice request options)

## [1.0.0] - 2026-12-26

First release of the Venice AI-only fork of
[nextcloud/integration_openai](https://github.com/nextcloud/integration_openai) 6.1.0.

### Added

- Venice model catalog discovery: `/models?type=text|image|tts|asr` merged per modality,
  hiding `e2ee-*` models that cannot be used over the plain API
- Venice image editing against `POST /image/edit` (data-URI JSON body, raw image bytes)
- Subtitle synthesis (SRT/VTT) and duration estimates from Venice's text-only transcripts
- Retry without sampling parameters that Venice locks per model

### Changed

- The app is a Venice AI service only: base URL is fixed to `https://api.venice.ai/api/v1`
- Single-prompt completions now go through `POST /chat/completions` (Venice has no
  legacy `/completions` endpoint)
- Transcription always uses `POST /audio/transcriptions` (Venice has no `/audio/translations`)
  and maps `verbose_json`, `srt`, `vtt` to the `json`/`text` formats Venice accepts
- `n` is pinned to 1 for chat and image requests
- Error reporting parses Venice's flat error envelope and surfaces `venice_request_id`
- Admin and personal settings text and links are rewritten for Venice AI

### Fixed

- Streaming chat completions failed with `Text generation error: []` /
  `Unknown text generation error` because Nextcloud advertises `Accept-Encoding: br, gzip`
  and Venice answered with `Content-Encoding: br`, which Guzzle's StreamHandler cannot
  inflate. Streamed requests now ask for `identity` encoding
  (upstream issue nextcloud/integration_openai#483)

### Removed

- Multi-service management, basic auth, and the OpenAI/LocalAI/OpenRouter/Mistral/IONOS/EdenAI
  service-type branches
- Upstream translation files, CI workflows and changelog history
