# Provenance

This app is a fork of [nextcloud/integration_openai](https://github.com/nextcloud/integration_openai)
(head `main`, version 6.1.0, shallow-cloned 2026-12-26), relicensed-in-kind under
AGPL-3.0-or-later and rewritten as a Venice AI-only integration.

Original copyright: Nextcloud GmbH and Nextcloud contributors, and the upstream authors
(see AUTHORS.md / COPYING). Modifications: Reidel Law Firm, PC, 2026.

Changed from upstream:
- app id `integration_openai` -> `venice_api_nc_app`
- PHP namespace `OCA\OpenAi` -> `OCA\VeniceApi`
- single hardcoded Venice service at https://api.venice.ai/api/v1
- transport hardening, capability-driven model catalog, Venice-only UI

See the plan at /a0/usr/projects/nextcloud_apps/VENICE-API-NC-APP-PLAN.md and the
assessment at /a0/usr/workdir/venice_nc/VENICE-FORK-ASSESSMENT.md.
