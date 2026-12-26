<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="service">
		<div class="service__header">
			<NcButton variant="tertiary" @click="expanded = !expanded">
				<template #icon>
					<UnfoldLessHorizontalIcon v-if="expanded" :size="20" />
					<UnfoldMoreHorizontalIcon v-else :size="20" />
				</template>
			</NcButton>
			<h3 class="service__title">
				{{ service.display_name }}
			</h3>
			<span class="service__summary">
				{{ summary }}
			</span>
		</div>

		<div v-show="expanded" class="service__body">
			<!-- Connection -->
			<div class="line">
				<NcTextField
					:id="'venice-service-name-' + service.id"
					:model-value="service.name"
					class="input"
					:label="t('venice_api_nc_app', 'Service name (optional)')"
					:placeholder="t('venice_api_nc_app', 'Example: My Venice account')"
					:show-trailing-button="!!service.name"
					@update:model-value="onInput({ name: $event })"
					@trailing-button-click="onInput({ name: '' })" />
				<NcButton variant="tertiary"
					:title="t('venice_api_nc_app', 'This name is part of the provider names in the AI admin settings')">
					<template #icon>
						<HelpCircleOutlineIcon />
					</template>
				</NcButton>
			</div>
			<div class="line">
				<NcInputField
					:id="'openai-api-timeout-' + service.id"
					:model-value="String(service.request_timeout)"
					class="input"
					type="number"
					:label="t('venice_api_nc_app', 'Request timeout (seconds)')"
					@update:model-value="onInput({ request_timeout: parseInt($event) || 1 })" />
			</div>

			<!-- Authentication -->
			<h4>{{ t('venice_api_nc_app', 'Authentication') }}</h4>
			<div class="line">
				<NcTextField
					:id="'venice-api-key-' + service.id"
					:model-value="service.api_key"
					class="input"
					type="password"
					:readonly="readonly"
					:label="t('venice_api_nc_app', 'Venice API key (required)')"
					:show-trailing-button="!!service.api_key"
					@update:model-value="onSensitiveInput({ api_key: $event })"
					@trailing-button-click="onSensitiveInput({ api_key: '' })"
					@focus="readonly = false">
					<template #icon>
						<KeyOutlineIcon :size="20" />
					</template>
				</NcTextField>
				<NcButton variant="tertiary"
					:title="t('venice_api_nc_app', 'Create an API key in your Venice account settings')">
					<template #icon>
						<HelpCircleOutlineIcon />
					</template>
				</NcButton>
			</div>

			<!-- Models per modality -->
			<h4>{{ t('venice_api_nc_app', 'Exposed models') }}</h4>
			<NcNoteCard type="info">
				{{ t('venice_api_nc_app', 'Every model you select here is registered as a provider for each task type of its modality. The provider is named after the model, so users and the AI admin settings can tell them apart.') }}
			</NcNoteCard>
			<div class="line">
				<NcButton :disabled="loadingModels" @click="loadModels">
					<template #icon>
						<NcLoadingIcon v-if="loadingModels" :size="20" />
						<RefreshIcon v-else :size="20" />
					</template>
					{{ t('venice_api_nc_app', 'Refresh model list') }}
				</NcButton>
				<NcButton :disabled="detecting" @click="autoDetectModalities">
					<template #icon>
						<NcLoadingIcon v-if="detecting" :size="20" />
						<AutoFixIcon v-else :size="20" />
					</template>
					{{ t('venice_api_nc_app', 'Detect supported modalities') }}
				</NcButton>
			</div>

			<div v-for="modality in modalities" :key="modality.key" class="modality">
				<NcCheckboxRadioSwitch
					:model-value="service[modality.key + '_enabled']"
					type="switch"
					@update:model-value="onInput({ [modality.key + '_enabled']: $event })">
					{{ modality.label }}
				</NcCheckboxRadioSwitch>
				<div v-show="service[modality.key + '_enabled']" class="modality__body">
					<ModelSelector
						:model-value="service[modality.key + '_models']"
						:options="modelOptions"
						:model-metadata="modelMetadata"
						:loading="loadingModels"
						:label="modality.selectorLabel"
						@update:model-value="onInput({ [modality.key + '_models']: $event })" />

					<!-- Text options -->
					<template v-if="modality.key === 'text'">
						<h5>{{ t('venice_api_nc_app', 'Venice options') }}</h5>
						<NcNoteCard type="info">
							{{ t('venice_api_nc_app', 'These options are sent to Venice as venice_parameters. They apply to every chat request of this service.') }}
						</NcNoteCard>
						<div class="line">
							<NcSelect
								:model-value="webSearchOption"
								:options="webSearchOptions"
								:input-label="t('venice_api_nc_app', 'Web search')"
								@update:model-value="onWebSearchChange" />
							<NcButton variant="tertiary"
								:title="t('venice_api_nc_app', 'Let the models search the web for fresh information. Auto lets the model decide; On always searches when the model supports it.')">
								<template #icon>
									<HelpCircleOutlineIcon />
								</template>
							</NcButton>
						</div>
						<NcCheckboxRadioSwitch
							:model-value="service.venice_x_search"
							type="switch"
							@update:model-value="onInput({ venice_x_search: $event })">
							{{ t('venice_api_nc_app', 'X (Twitter) search') }}
						</NcCheckboxRadioSwitch>
						<NcCheckboxRadioSwitch
							:model-value="service.venice_web_scraping"
							type="switch"
							@update:model-value="onInput({ venice_web_scraping: $event })">
							{{ t('venice_api_nc_app', 'Web scraping') }}
						</NcCheckboxRadioSwitch>
						<NcCheckboxRadioSwitch
							:model-value="service.venice_include_system_prompt"
							type="switch"
							@update:model-value="onInput({ venice_include_system_prompt: $event })">
							{{ t('venice_api_nc_app', 'Include the Venice system prompt') }}
						</NcCheckboxRadioSwitch>
						<div class="line">
							<NcSelect
								:model-value="reasoningEffortOption"
								:options="reasoningEffortOptions"
								:input-label="t('venice_api_nc_app', 'Reasoning effort')"
								@update:model-value="onReasoningEffortChange" />
							<NcButton variant="tertiary"
								:title="t('venice_api_nc_app', 'Only sent to models that support a reasoning effort level. Leave at the model default unless you need to override it.')">
								<template #icon>
									<HelpCircleOutlineIcon />
								</template>
							</NcButton>
						</div>
						<div class="line">
							<NcTextField
								:id="'openai-llm-extra-params-' + service.id"
								v-model="llmExtraParams"
								class="input"
								:error="!llmExtraParamsValid"
								:helper-text="llmExtraParamsValid ? '' : t('venice_api_nc_app', 'Not a JSON object yet, so it is not saved')"
								:label="t('venice_api_nc_app', 'Extra completion model parameters')"
								:placeholder="'{&quot;temperature&quot;:0.7}'"
								@update:model-value="onLlmExtraParamsInput" />
							<NcButton variant="tertiary" :title="llmExtraParamHint">
								<template #icon>
									<HelpCircleOutlineIcon />
								</template>
							</NcButton>
						</div>
						<div class="line">
							<NcInputField
								:id="'openai-chunk-size-' + service.id"
								:model-value="String(service.chunk_size)"
								class="input"
								type="number"
								:label="t('venice_api_nc_app', 'Max input tokens per request')"
								@update:model-value="onInput({ chunk_size: parseInt($event) || 0 })" />
							<NcButton variant="tertiary"
								:title="t('venice_api_nc_app', 'Split the prompt into chunks with each chunk being no more than the specified number of tokens (0 disables chunking)')">
								<template #icon>
									<HelpCircleOutlineIcon />
								</template>
							</NcButton>
						</div>
						<div class="line">
							<NcInputField
								:id="'openai-max-tokens-' + service.id"
								:model-value="String(service.max_tokens)"
								class="input"
								type="number"
								:label="t('venice_api_nc_app', 'Max output tokens per request')"
								@update:model-value="onInput({ max_tokens: parseInt($event) || 1 })" />
						</div>
						<NcCheckboxRadioSwitch
							:model-value="service.use_max_completion_tokens_param ?? service.is_using_openai"
							type="switch"
							@update:model-value="onInput({ use_max_completion_tokens_param: $event })">
							{{ t('venice_api_nc_app', 'Use "{newParam}" parameter instead of the deprecated "{deprecatedParam}"', { newParam: 'max_completion_tokens', deprecatedParam: 'max_tokens' }) }}
						</NcCheckboxRadioSwitch>
						<NcCheckboxRadioSwitch
							:model-value="service.translation_enabled"
							type="switch"
							@update:model-value="onInput({ translation_enabled: $event })">
							{{ t('venice_api_nc_app', 'Offer translation') }}
						</NcCheckboxRadioSwitch>
						<h5>{{ t('venice_api_nc_app', 'System prompts') }}</h5>
						<div class="line">
							<NcTextArea
								:id="'openai-summary-system-prompt-' + service.id"
								:model-value="service.system_prompt_summary"
								class="input input--full"
								:label="t('venice_api_nc_app', 'Summary system prompt')"
								:placeholder="t('venice_api_nc_app', 'Leave empty to use the default summary prompt')"
								@update:model-value="onInput({ system_prompt_summary: $event })" />
							<NcButton variant="tertiary"
								:title="t('venice_api_nc_app', 'When set, it replaces default summary prompt. The Format and Complexity options are still appended to it.')">
								<template #icon>
									<HelpCircleOutlineIcon />
								</template>
							</NcButton>
						</div>
						<div class="line">
							<NcTextArea
								:id="'openai-translate-system-prompt-' + service.id"
								:model-value="service.system_prompt_translate"
								class="input input--full"
								:label="t('venice_api_nc_app', 'Translation system prompt')"
								:placeholder="t('venice_api_nc_app', 'Leave empty to use the default translation prompt')"
								@update:model-value="onInput({ system_prompt_translate: $event })" />
							<NcButton variant="tertiary"
								:title="t('venice_api_nc_app', 'Additional instructions for translations.')">
								<template #icon>
									<HelpCircleOutlineIcon />
								</template>
							</NcButton>
						</div>
						<h5>{{ t('venice_api_nc_app', 'Multimodal LLM Support') }}</h5>
						<NcNoteCard type="info">
							{{ t('venice_api_nc_app', 'Which kinds of attachments the models of this service accept.') }}
						</NcNoteCard>
						<NcCheckboxRadioSwitch
							:model-value="service.multimodal_image_enabled"
							type="switch"
							@update:model-value="onInput({ multimodal_image_enabled: $event })">
							{{ t('venice_api_nc_app', 'Image attachments') }}
						</NcCheckboxRadioSwitch>
						<NcCheckboxRadioSwitch
							:model-value="service.multimodal_audio_enabled"
							type="switch"
							@update:model-value="onInput({ multimodal_audio_enabled: $event })">
							{{ t('venice_api_nc_app', 'Audio attachments') }}
						</NcCheckboxRadioSwitch>
						<NcCheckboxRadioSwitch
							:model-value="service.multimodal_video_enabled"
							type="switch"
							@update:model-value="onInput({ multimodal_video_enabled: $event })">
							{{ t('venice_api_nc_app', 'Video attachments') }}
						</NcCheckboxRadioSwitch>
						<NcCheckboxRadioSwitch
							:model-value="service.multimodal_document_enabled"
							type="switch"
							@update:model-value="onInput({ multimodal_document_enabled: $event })">
							{{ t('venice_api_nc_app', 'Document attachments') }}
						</NcCheckboxRadioSwitch>
					</template>

					<!-- Image options -->
					<template v-if="modality.key === 'image'">
						<div class="line">
							<NcTextField
								:id="'openai-image-size-' + service.id"
								v-model="defaultImageSize"
								class="input"
								:error="!defaultImageSizeValid"
								:helper-text="defaultImageSizeValid ? '' : defaultImageSizeError"
								:label="t('venice_api_nc_app', 'Default image size')"
								@update:model-value="onDefaultImageSizeInput" />
							<NcButton variant="tertiary" :title="defaultImageSizeParamHint">
								<template #icon>
									<HelpCircleOutlineIcon />
								</template>
							</NcButton>
						</div>
					</template>

					<!-- Speech options -->
					<template v-if="modality.key === 'tts'">
						<div class="line">
							<NcSelect
								:model-value="service.tts_voices"
								:options="service.tts_voices"
								:multiple="true"
								:taggable="true"
								:close-on-select="false"
								:input-label="t('venice_api_nc_app', 'TTS Voices')"
								:create-option="option => option.trim()"
								@update:model-value="onInput({ tts_voices: $event })" />
							<NcButton variant="tertiary"
								:title="t('venice_api_nc_app', 'A list of voices supported by the endpoint you are using. Defaults to openai\'s list.')">
								<template #icon>
									<HelpCircleOutlineIcon />
								</template>
							</NcButton>
						</div>
						<div class="line">
							<NcSelect
								:model-value="service.default_tts_voice"
								:options="service.tts_voices"
								:input-label="t('venice_api_nc_app', 'Default voice to use')"
								@update:model-value="onInput({ default_tts_voice: $event ?? '' })" />
						</div>
					</template>
				</div>
			</div>

			<!-- Quotas -->
			<h4>{{ t('venice_api_nc_app', 'Usage quotas of this service') }}</h4>
			<NcNoteCard type="info">
				{{ t('venice_api_nc_app', 'A per-user quota for each quota type can be set. If the user has not provided their own credentials for this service, and a quota rule is not specified for this user or any of their groups, this quota will be enforced.') }}
				{{ t('venice_api_nc_app', '"0" means unlimited usage for a particular quota type.') }}
			</NcNoteCard>
			<table class="quota-table">
				<thead>
					<tr>
						<th width="120px">
							{{ t('venice_api_nc_app', 'Quota type') }}
						</th>
						<th>{{ t('venice_api_nc_app', 'Per-user quota / period') }}</th>
						<th v-if="usage !== null">
							{{ t('venice_api_nc_app', 'Current system-wide usage / period') }}
						</th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="(quota, index) in quotaRows" :key="index">
						<td class="text-cell">
							{{ quota.type }}
						</td>
						<td>
							<input :id="'openai-api-quota-' + service.id + '-' + index"
								:value="service.quotas[index]"
								:title="t('venice_api_nc_app', 'A per-user limit for usage of this API type (0 for unlimited)')"
								type="number"
								@input="onQuotaInput(index, $event.target.value)">
							<span class="text-cell">{{ quota.unit }}</span>
						</td>
						<td v-if="usage !== null" class="text-cell">
							{{ quota.used }}
						</td>
					</tr>
				</tbody>
			</table>
		</div>
	</div>
</template>

<script>
import AutoFixIcon from 'vue-material-design-icons/AutoFix.vue'
import HelpCircleOutlineIcon from 'vue-material-design-icons/HelpCircleOutline.vue'
import KeyOutlineIcon from 'vue-material-design-icons/KeyOutline.vue'
import RefreshIcon from 'vue-material-design-icons/Refresh.vue'
import UnfoldLessHorizontalIcon from 'vue-material-design-icons/UnfoldLessHorizontal.vue'
import UnfoldMoreHorizontalIcon from 'vue-material-design-icons/UnfoldMoreHorizontal.vue'

import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcInputField from '@nextcloud/vue/components/NcInputField'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'

import axios from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { generateUrl } from '@nextcloud/router'
import ModelSelector from './ModelSelector.vue'

export default {
	name: 'ServiceForm',

	components: {
		ModelSelector,
		AutoFixIcon,
		HelpCircleOutlineIcon,
		KeyOutlineIcon,
		RefreshIcon,
		UnfoldLessHorizontalIcon,
		UnfoldMoreHorizontalIcon,
		NcButton,
		NcCheckboxRadioSwitch,
		NcInputField,
		NcLoadingIcon,
		NcNoteCard,
		NcSelect,
		NcTextArea,
		NcTextField,
	},

	props: {
		/** The service as the backend returned it, with redacted secrets */
		service: {
			type: Object,
			required: true,
		},
		/** Instance-wide usage of this service, per quota type */
		usage: {
			type: Object,
			default: null,
		},
		/** Whether this service starts out expanded */
		initiallyExpanded: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['save', 'save-sensitive', 'delete', 'detected'],

	data() {
		return {
			expanded: this.initiallyExpanded,
			// both are edited locally so that a half-typed value is not sent to
			// the backend, which rejects it and would then also refuse every
			// other property of the same request
			llmExtraParams: this.service.llm_extra_params ?? '',
			defaultImageSize: this.service.default_image_size ?? '',
			// to prevent some browsers from filling fields with remembered passwords
			readonly: true,
			models: null,
			// Capabilities/pricing of the listed models, keyed by model id
			modelMetadata: {},
			loadingModels: false,
			// so that expanding a service again does not re-query the service
			modelsLoaded: false,
			detecting: false,
			llmExtraParamHint: t('venice_api_nc_app', 'JSON object. Check the API documentation to get the list of all available parameters. For example: {example}', { example: '{"stop":".","temperature":0.7}' }, null, { escape: false, sanitize: false }),
			defaultImageSizeParamHint: t('venice_api_nc_app', 'Must be in 256x256 format (default is {default})', { default: '1024x1024' }),
		}
	},

	computed: {
		webSearchOptions() {
			return [
				{ value: 'off', label: t('venice_api_nc_app', 'Off') },
				{ value: 'auto', label: t('venice_api_nc_app', 'Auto (model decides)') },
				{ value: 'on', label: t('venice_api_nc_app', 'On') },
			]
		},
		webSearchOption() {
			const value = this.service.venice_web_search ?? 'off'
			return this.webSearchOptions.find(option => option.value === value) ?? this.webSearchOptions[0]
		},
		reasoningEffortOptions() {
			return [
				{ value: '', label: t('venice_api_nc_app', 'Model default') },
				{ value: 'none', label: t('venice_api_nc_app', 'None') },
				{ value: 'minimal', label: t('venice_api_nc_app', 'Minimal') },
				{ value: 'low', label: t('venice_api_nc_app', 'Low') },
				{ value: 'medium', label: t('venice_api_nc_app', 'Medium') },
				{ value: 'high', label: t('venice_api_nc_app', 'High') },
				{ value: 'xhigh', label: t('venice_api_nc_app', 'Extra high') },
				{ value: 'max', label: t('venice_api_nc_app', 'Max') },
			]
		},
		reasoningEffortOption() {
			const value = this.service.reasoning_effort ?? ''
			return this.reasoningEffortOptions.find(option => option.value === value) ?? this.reasoningEffortOptions[0]
		},
		llmExtraParamsValid() {
			if (this.llmExtraParams.trim() === '') {
				return true
			}
			try {
				const parsed = JSON.parse(this.llmExtraParams)
				return parsed !== null && typeof parsed === 'object'
			} catch {
				return false
			}
		},
		defaultImageSizeValid() {
			const size = this.defaultImageSize.trim()
			return size === '' || /^\d+x\d+$/.test(size)
		},
		defaultImageSizeError() {
			// TRANSLATORS Error below the "Default image size" field while the value is not valid yet. {format} is the literal text <width>x<height>, e.g. 1024x1024
			return t('venice_api_nc_app', 'Not a {format} size yet, so it is not saved', { format: '<width>x<height>' })
		},
		modalities() {
			return [
				{
					key: 'text',
					label: t('venice_api_nc_app', 'Text generation'),
					selectorLabel: t('venice_api_nc_app', 'Text models to expose'),
				},
				{
					key: 'image',
					label: t('venice_api_nc_app', 'Image generation'),
					selectorLabel: t('venice_api_nc_app', 'Image models to expose'),
				},
				{
					key: 'inpaint',
					label: t('venice_api_nc_app', 'Image editing'),
					selectorLabel: t('venice_api_nc_app', 'Image editing models to expose'),
				},
				{
					key: 'stt',
					label: t('venice_api_nc_app', 'Audio transcription'),
					selectorLabel: t('venice_api_nc_app', 'Transcription models to expose'),
				},
				{
					key: 'tts',
					label: t('venice_api_nc_app', 'Text to speech'),
					selectorLabel: t('venice_api_nc_app', 'Speech models to expose'),
				},
			]
		},
		modelOptions() {
			if (this.models === null) {
				// the models the admin already picked are always offered
				return [...new Set([
					...this.service.text_models,
					...this.service.image_models,
					...this.service.stt_models,
					...this.service.tts_models,
				])]
			}
			return this.models
		},
		quotaRows() {
			return this.quotaTypeLabels.map((label, index) => ({
				type: this.usage?.[index]?.type ?? label,
				unit: this.usage?.[index]?.unit ?? '',
				used: this.usage?.[index]?.used ?? null,
			}))
		},
		quotaTypeLabels() {
			return [
				t('venice_api_nc_app', 'Text generation'),
				t('venice_api_nc_app', 'Image generation'),
				t('venice_api_nc_app', 'Audio transcription'),
				t('venice_api_nc_app', 'Text to speech'),
			]
		},
		/** The modalities this service exposes models for, for the collapsed header */
		summary() {
			const active = this.modalities
				.filter(modality => this.service[modality.key + '_enabled'] && this.service[modality.key + '_models'].length > 0)
				.map(modality => modality.label)
			if (active.length === 0) {
				return t('venice_api_nc_app', 'No models exposed')
			}
			return active.join(', ')
		},
	},

	watch: {
		expanded(value) {
			if (value && !this.modelsLoaded) {
				this.loadModels()
			}
		},
		// the backend normalizes what it stored, so follow it unless the admin
		// is in the middle of typing something else
		'service.llm_extra_params'(value) {
			if (this.llmExtraParamsValid) {
				this.llmExtraParams = value ?? ''
			}
		},
		'service.default_image_size'(value) {
			if (this.defaultImageSizeValid) {
				this.defaultImageSize = value ?? ''
			}
		},
	},

	mounted() {
		// the models of an already expanded service are fetched right away, so
		// that the admin does not have to ask for them before picking any
		if (this.expanded) {
			this.loadModels()
		}
	},

	methods: {
		onInput(values) {
			this.$emit('save', values)
		},
		onWebSearchChange(option) {
			this.onInput({ venice_web_search: option?.value ?? 'off' })
		},
		onReasoningEffortChange(option) {
			this.onInput({ reasoning_effort: option?.value ?? '' })
		},
		onSensitiveInput(values) {
			this.$emit('save-sensitive', values)
		},
		onLlmExtraParamsInput() {
			if (this.llmExtraParamsValid) {
				this.onInput({ llm_extra_params: this.llmExtraParams.trim() })
			}
		},
		onDefaultImageSizeInput() {
			if (this.defaultImageSizeValid) {
				this.onInput({ default_image_size: this.defaultImageSize.trim() })
			}
		},
		onQuotaInput(index, value) {
			const quotas = { ...this.service.quotas }
			const parsed = parseInt(value)
			quotas[index] = isNaN(parsed) || parsed < 0 ? 0 : parsed
			this.onInput({ quotas })
		},
		/**
		 * Condense the Venice catalog entries into what the picker shows.
		 *
		 * @param {Array} models the models as the backend returned them
		 * @return {object} metadata keyed by model id
		 */
		buildModelMetadata(models) {
			const metadata = {}
			for (const model of models) {
				if (!model || typeof model.id !== 'string') {
					continue
				}
				const spec = model.model_spec ?? {}
				const capabilities = spec.capabilities ?? {}
				const pricing = spec.pricing ?? {}
				const inputPrice = pricing.input?.usd ?? pricing.generation?.usd ?? null
				const outputPrice = pricing.output?.usd ?? null
				metadata[model.id] = {
					name: spec.name ?? model.id,
					contextLength: model.context_length ?? spec.availableContextTokens ?? null,
					maxCompletionTokens: spec.maxCompletionTokens ?? null,
					inputPrice,
					outputPrice,
					supportsTools: !!capabilities.supportsFunctionCalling,
					supportsVision: !!capabilities.supportsVision,
					supportsReasoning: !!capabilities.supportsReasoning,
					supportsAudioInput: !!capabilities.supportsAudioInput,
					supportsWebSearch: !!capabilities.supportsWebSearch,
					supportsReasoningEffort: !!capabilities.supportsReasoningEffort,
					reasoningEffortOptions: capabilities.reasoningEffortOptions ?? null,
					defaultReasoningEffort: capabilities.defaultReasoningEffort ?? null,
				}
			}
			return metadata
		},
		async loadModels() {
			this.loadingModels = true
			try {
				const url = generateUrl('/apps/venice_api_nc_app/services/{id}/models', { id: this.service.id })
				const response = await axios.get(url)
				this.modelMetadata = this.buildModelMetadata(response.data?.data ?? [])
				this.models = (response.data?.data ?? []).map(model => model.id)
				this.modelsLoaded = true
			} catch (error) {
				showError(
					t('venice_api_nc_app', 'Failed to load the models of {service}', { service: this.service.display_name })
					+ ': ' + (error.response?.data?.error ?? ''),
					{ timeout: 10000 },
				)
				console.error(error)
			} finally {
				this.loadingModels = false
			}
		},
		async autoDetectModalities() {
			this.detecting = true
			try {
				const url = generateUrl('/apps/venice_api_nc_app/services/{id}/auto-detect-modalities', { id: this.service.id })
				const response = await axios.post(url)
				this.$emit('detected', response.data ?? {})
			} catch (error) {
				showError(
					t('venice_api_nc_app', 'Failed to detect the supported modalities')
					+ ': ' + (error.response?.data?.error ?? ''),
					{ timeout: 10000 },
				)
				console.error(error)
			} finally {
				this.detecting = false
			}
		},
	},
}
</script>

<style scoped lang="scss">
.service {
	border: 2px solid var(--color-border);
	border-radius: var(--border-radius-large);
	padding: 8px 12px;
	margin-bottom: 12px;

	&__header {
		display: flex;
		align-items: center;
		gap: 8px;
	}

	&__title {
		margin: 0;
	}

	&__summary {
		flex-grow: 1;
		color: var(--color-text-maxcontrast);
	}

	&__body {
		padding: 0 8px 8px 8px;
	}
}

.modality {
	margin-top: 16px;

	&__body {
		margin: 8px 0 8px 24px;
	}
}

.line {
	display: flex;
	justify-content: start;
	align-items: center;
	margin-top: 12px;
	gap: 8px;

	&.column {
		flex-direction: column;
		align-items: start;
	}

	.input {
		width: 300px;
	}

	.input--full {
		width: 100%;
	}
}

.radios {
	display: flex;
}

.quota-table {
	padding: 4px 8px;
	border: 2px solid var(--color-border);
	border-radius: var(--border-radius);

	th, td {
		width: 200px;
		text-align: left;
	}
}
</style>
