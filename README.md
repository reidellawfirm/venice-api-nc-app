<!--
  - SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
  - SPDX-FileCopyrightText: 2026 Reidel Law Firm, PC
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Venice AI integration for Nextcloud

This app connects the [Venice AI](https://venice.ai) API to Nextcloud so the
[Assistant app](https://apps.nextcloud.com/apps/assistant) and all other AI features
(TaskProcessing) can use Venice models.

It is a fork of the official OpenAI and LocalAI integration app, specialised for Venice:

- Streaming requests ask for `Accept-Encoding: identity` so Venice's brotli negotiation
  cannot corrupt the SSE stream (upstream bug: integration_openai#483)
- Venice's flat error envelope `{"error": "...", "venice_request_id": "..."}` is parsed
- Sampling parameters that Venice locks per model are detected and dropped on a retry
- `n` is pinned to 1 for chat and image requests (Venice rejects larger values)
- Model catalog discovery queries `/models?type=text|image|tts|asr` (Venice's default
  `/models` returns text models only) and hides `e2ee-*` models
- Single-prompt completions go through `/chat/completions` (Venice has no `/completions`)
- Image editing uses Venice `/image/edit` (data-URI JSON request, raw image bytes answer)
- Transcription always uses `/audio/transcriptions` and maps `verbose_json`/`srt`/`vtt` to
  the `json`/`text` formats Venice supports; subtitles are synthesised from the text

## Supported providers per modality

| Modality | Providers |
|---|---|
| Text | chat, chat with tools, summarise, headline, topics, context write, reformulate, improve, emoji, change tone, proofread, reformat paragraphs, translate, OCR, image analysis, audio chat, audio translation |
| Image | image generation, LLM-improved prompt generation, image upscale (2x-4x), background removal |
| Image editing | image edit, multi-image edit (up to the model's input cap) |
| Transcription | transcription, subtitles, enhanced transcription |
| Speech | text to speech |

Every selected model is registered as its own set of providers, named after the model, so
several models can be offered side by side and chosen in the AI admin settings.

## Requirements

- Nextcloud 35 or 36
- The Assistant app (for the AI UI)
- A Venice AI API key

## Improve AI task pickup speed

To avoid task processing execution delay, setup 4 background job workers on the server.
See https://docs.nextcloud.com/server/latest/admin_manual/ai/overview.html#improve-ai-task-pickup-speed

## Provenance and licence

Forked from [nextcloud/integration_openai](https://github.com/nextcloud/integration_openai)
(version 6.1.0) by Nextcloud GmbH and Nextcloud contributors, AGPL-3.0-or-later. Venice
adaptations by Reidel Law Firm, PC. See [FORK.md](FORK.md) and [CHANGELOG.md](CHANGELOG.md).

## Developer documentation

- [docs/DEVELOPING.md](docs/DEVELOPING.md) — architecture, providers, build and release checklist
- [docs/SETTINGS.md](docs/SETTINGS.md) — configuration keys and defaults
