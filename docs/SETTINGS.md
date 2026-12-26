# Configuration reference

All keys live in the `venice_api_nc_app` app config namespace (app config and per-user config
through Nextcloud's config lexicon). There are no occ commands specific to this app.

## App config keys

| Key | Type | Default | Meaning |
|---|---|---|---|
| `services` | JSON array | `[]` | Stored service records (id, name, url, encrypted api key, per-modality model lists, modality switches, quotas, extra params, timeouts) |
| `quota_period` | JSON object | `{"length":30,"unit":"day","day":1}` | Quota accounting period (`length` + `unit` of `day`/`month`/`year`, `day` = reset day) |
| `usage_storage_time` | int (days) | `30` | How long quota usage rows are kept before cleanup |
| `text_generation_time_<serviceId>` | int (seconds) | `10` | Measured expected text runtime, used for task pick-up estimates |
| `image_generation_time_<serviceId>` | int (seconds) | `20` | Measured expected image runtime |

## Per-user config keys

| Key | Type | Default | Meaning |
|---|---|---|---|
| `stt_language` | string | `detect_language` | Language passed to speech-to-text (or `detect_language`) |
| `service_<serviceId>_api_key` | string | `''` | User's own Venice API key, overrides the admin key for that user |
| `service_<serviceId>_basic_user` / `_basic_password` | string | `''` | Legacy basic-auth credentials (not used by Venice; kept for schema stability) |

## Service record fields (inside `services`)

Editable from the admin settings, validated by `ServiceConfig::PROPERTY_TYPES`:

| Field | Meaning |
|---|---|
| `id`, `name`, `url` | Service identity. `url` defaults to `https://api.venice.ai/api/v1` |
| `api_key` | Encrypted Venice API key (admin scope) |
| `request_timeout` | HTTP timeout in seconds (default 240) |
| `max_tokens` | Max tokens sent to the model (clamped by the model's `maxCompletionTokens`) |
| `llm_extra_params` | JSON object merged into every chat request (validated on save) |
| `use_max_completion_tokens_param` | Send `max_completion_tokens` instead of `max_tokens` (default true) |
| `text_enabled` / `image_enabled` / `stt_enabled` / `tts_enabled` / `inpaint_enabled` | Modality switches |
| `text_models` / `image_models` / `stt_models` / `tts_models` / `inpaint_models` | Selected model ids per modality; each becomes a set of TaskProcessing providers |
| `multimodal_image_enabled` / `multimodal_audio_enabled` / `multimodal_video_enabled` / `multimodal_document_enabled` | Attachment support switches |
| `translation_enabled` | Registers the translation providers |
| `tts_voices`, `default_tts_voice` | Voices offered by the TTS provider (Venice defaults: `af_bella`, `af_heart`, `af_nicole`, `am_adam`, `am_michael`, `bf_emma`) |
| `default_image_size` | `<width>x<height>` sent to image generation (default `1024x1024`) |
| `quotas` | Per quota type: text, image, transcription, speech (0 = unlimited) |
| `venice_web_search` | `off` (default) / `auto` / `on` — sent as `venice_parameters.enable_web_search` |
| `venice_x_search` | boolean — sent as `venice_parameters.enable_x_search` |
| `venice_web_scraping` | boolean — sent as `venice_parameters.enable_web_scraping` |
| `venice_include_system_prompt` | boolean (default true) — when false sends `venice_parameters.include_venice_system_prompt: false` |
| `reasoning_effort` | `''` (model default) or `none`/`minimal`/`low`/`medium`/`high`/`xhigh`/`max` — sent as `reasoning_effort` only when the model advertises `supportsReasoningEffort` and lists the value in `reasoningEffortOptions` (see below) |

## Reasoning effort validation

Venice models differ in whether they accept a reasoning effort at all and which values they
accept. The admin configures one value for the whole service; each request then resolves it
per model against the cached catalog (`/models?type=text`):

| Model catalog state | What is sent |
|---|---|
| `supportsReasoningEffort` is false or missing | nothing — the model keeps its own default |
| `supportsReasoningEffort` true and `reasoningEffortOptions` lists the configured value | the configured value |
| `supportsReasoningEffort` true and the list does not contain the value | nothing, with a debug log naming the supported values |
| `supportsReasoningEffort` true but no options list | the configured value |
| Catalog unknown (network failure, custom model) | the configured value |

For reference, as of 2026-12-26: 103 of 149 text models advertise
`supportsReasoningEffort`, some of them with a `defaultReasoningEffort`; for example `kimi-k3`
allows `none`, `low`, `high`, `max`.

Providers that call the chat stream also return the model's reasoning as the optional
`reasoning` output shape when the model emits `reasoning_content`.

## Quota rules

Admins can add per-user / per-group overrides (amount, period, rule pool) through the admin
settings; stored by `lib/Db/QuotaRuleMapper.php`. Usage is recorded in
`venice_api_nc_app_quota_usage` (tokens for text, requests for images, seconds for
transcription, characters for speech) and cleaned by the `CleanupQuotaDb` background job.

## Defaults for Venice

| Constant | Value |
|---|---|
| API base URL | `https://api.venice.ai/api/v1` |
| Default text model | `kimi-k3` |
| Default image model | `venice-sd35` |
| Default transcription model | `nvidia/parakeet-tdt-0.6b-v3` |
| Default speech model | `tts-kokoro` |
| Default speech voice | `af_bella` |

## Endpoint notes (Venice)

- `n` is always sent as 1 for chat and image requests (Venice rejects larger values)
- `/models` is queried with `?type=text|image|tts|asr|inpaint`; `e2ee-*` models are hidden
- Legacy `/completions`, `/images/edits` and `/audio/translations` are not used
- Image editing uses `POST /image/edit` (single image) or `POST /image/multi-edit` (several images,
  `modelId` field). Edit models must be picked from the Image editing modality; Venice rejects
  generation models there with "Invalid model id"
- Up-scaling uses `POST /image/upscale` (raw base64 in JSON, scale 2-4, creativity 0-0.02) and
  background removal uses `POST /image/background-remove`; both use fixed Venice models and are
  registered once per service when any image model is selected
- Streamed requests send `Accept-Encoding: identity` to avoid brotli corruption
