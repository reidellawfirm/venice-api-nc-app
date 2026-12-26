<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="model-selector">
		<NcSelect
			:model-value="modelValue"
			:options="options"
			:input-label="label"
			:placeholder="placeholder"
			:multiple="true"
			:taggable="true"
			:close-on-select="false"
			:loading="loading"
			:create-option="option => option.trim()"
			@update:model-value="$emit('update:modelValue', $event)" />
		<ul v-if="selectedModels.length > 0" class="model-selector__selected">
			<li v-for="model in selectedModels" :key="model.id" class="model-selector__model">
				<span class="model-selector__name">{{ model.id }}</span>
				<span v-if="model.meta?.contextLength" class="model-selector__badge" :title="contextLengthTitle(model.meta)">
					{{ formatContext(model.meta.contextLength) }}
				</span>
				<span v-if="model.meta?.supportsTools" class="model-selector__badge" :title="t('venice_api_nc_app', 'Supports tool calling')">
					{{ t('venice_api_nc_app', 'Tools') }}
				</span>
				<span v-if="model.meta?.supportsVision" class="model-selector__badge" :title="t('venice_api_nc_app', 'Supports image input')">
					{{ t('venice_api_nc_app', 'Vision') }}
				</span>
				<span v-if="model.meta?.supportsReasoning" class="model-selector__badge" :title="reasoningTitle(model.meta)">
					{{ reasoningBadge(model.meta) }}
				</span>
				<span v-if="model.meta?.supportsAudioInput" class="model-selector__badge" :title="t('venice_api_nc_app', 'Supports audio input')">
					{{ t('venice_api_nc_app', 'Audio') }}
				</span>
				<span v-if="model.meta?.inputPrice !== null && model.meta?.inputPrice !== undefined" class="model-selector__badge model-selector__badge--price" :title="priceTitle(model.meta)">
					{{ priceText(model.meta) }}
				</span>
			</li>
		</ul>
		<p class="model-selector__hint">
			{{ hint }}
		</p>
	</div>
</template>

<script>
import NcSelect from '@nextcloud/vue/components/NcSelect'

export default {
	name: 'ModelSelector',

	components: {
		NcSelect,
	},

	props: {
		/** The selected model names */
		modelValue: {
			type: Array,
			required: true,
		},
		/** The model names the service reports, as plain strings */
		options: {
			type: Array,
			default: () => [],
		},
		/** Capabilities and pricing per model id, from the Venice catalog */
		modelMetadata: {
			type: Object,
			default: () => ({}),
		},
		label: {
			type: String,
			required: true,
		},
		loading: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['update:modelValue'],

	computed: {
		placeholder() {
			return this.options.length === 0
				? t('venice_api_nc_app', 'Type a model name')
				: t('venice_api_nc_app', 'Select or type a model name')
		},
		hint() {
			return t('venice_api_nc_app', 'Each selected model is exposed as a provider. Models that the service does not list can be typed in.')
		},
		selectedModels() {
			return this.modelValue.map(id => ({ id, meta: this.modelMetadata[id] ?? null }))
		},
	},

	methods: {
		formatContext(tokens) {
			if (tokens >= 1000000) {
				return Math.round(tokens / 100000) / 10 + 'M ctx'
			}
			if (tokens >= 1000) {
				return Math.round(tokens / 1000) + 'K ctx'
			}
			return tokens + ' ctx'
		},
		contextLengthTitle(meta) {
			return t('venice_api_nc_app', 'Context window: {tokens} tokens', { tokens: meta.contextLength })
		},
		reasoningBadge(meta) {
			if (meta.defaultReasoningEffort) {
				return t('venice_api_nc_app', 'Reasoning: {default}', { default: meta.defaultReasoningEffort })
			}
			return t('venice_api_nc_app', 'Reasoning')
		},
		reasoningTitle(meta) {
			if (Array.isArray(meta.reasoningEffortOptions) && meta.reasoningEffortOptions.length > 0) {
				return t('venice_api_nc_app', 'Supports reasoning effort. Default: {default}. Accepted values: {values}', {
					default: meta.defaultReasoningEffort ?? t('venice_api_nc_app', 'none specified'),
					values: meta.reasoningEffortOptions.join(', '),
				})
			}
			return t('venice_api_nc_app', 'Supports reasoning but does not accept a reasoning effort level')
		},
		priceText(meta) {
			const input = meta.inputPrice
			if (meta.outputPrice !== null && meta.outputPrice !== undefined) {
				return '$' + input + ' / $' + meta.outputPrice
			}
			return '$' + input
		},
		priceTitle(meta) {
			return t('venice_api_nc_app', 'Venice price per million tokens (input / output)')
		},
	},
}
</script>

<style scoped lang="scss">
.model-selector {
	max-width: 600px;

	&__selected {
		list-style: none;
		margin: 6px 0 0;
		padding: 0;
		display: flex;
		flex-direction: column;
		gap: 4px;
	}

	&__model {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: 4px;
		font-size: 0.9em;
	}

	&__name {
		font-family: var(--font-face-monospace, monospace);
		margin-right: 4px;
	}

	&__badge {
		border: 1px solid var(--color-border);
		border-radius: var(--border-radius-small, 4px);
		padding: 0 5px;
		color: var(--color-text-maxcontrast);
		white-space: nowrap;

		&--price {
			margin-left: auto;
		}
	}

	&__hint {
		margin-top: 4px;
		color: var(--color-text-maxcontrast);
	}
}
</style>
