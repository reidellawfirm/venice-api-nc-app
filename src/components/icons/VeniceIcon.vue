<!--
  - SPDX-FileCopyrightText: 2026 Reidel Law Firm, PC
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<span :aria-hidden="!title"
		:aria-label="title"
		class="material-design-icon venice-icon"
		role="img"
		v-bind="$attrs"
		@click="$emit('click', $event)">
		<svg
			:fill="fillColor"
			:width="size"
			:height="size"
			viewBox="0 0 24 24"
			xmlns="http://www.w3.org/2000/svg">
			<!-- Venice AI mark: open book above two crossed keys -->
			<path d="M12 2.55 15 4.5v3.15L12 6.15 9 7.65V4.5z" />
			<g
				fill="none"
				stroke="currentColor"
				stroke-width="1.6"
				stroke-linecap="round">
				<path d="M4.8 6.45 17.55 18.9" />
				<path d="M19.2 6.45 6.45 18.9" />
				<circle cx="6.45" cy="18.9" r="3.15" />
				<circle cx="17.55" cy="18.9" r="3.15" />
				<path d="M6.45 17.5v2.8M5.05 18.9h2.8" />
				<path d="M17.55 17.5v2.8M16.15 18.9h2.8" />
			</g>
		</svg>
	</span>
</template>

<script>
export default {
	name: 'VeniceIcon',
	props: {
		title: {
			type: String,
			default: '',
		},
		fillColor: {
			type: String,
			default: 'currentColor',
		},
		size: {
			type: Number,
			default: 24,
		},
	},
}
</script>
