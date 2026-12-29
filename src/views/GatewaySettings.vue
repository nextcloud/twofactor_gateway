<!--
  - SPDX-FileCopyrightText: 2024 LibreCode coop and LibreCode contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div>
		<NcLoadingIcon v-if="loading" :size="20" />
		<div v-else>
			<p v-if="state === 0">
				<!-- eslint-disable-next-line vue/no-v-html -->
				<span v-html="instructionsHTML" />
				{{ t('twofactor_gateway', 'You are not using {displayName} for two-factor authentication at the moment.', {displayName: displayName}) }}
				<NcButton @click="enable">
					{{ t('twofactor_gateway', 'Enable') }}
				</NcButton>
			</p>
			<p v-if="state === 1">
				<!-- eslint-disable-next-line vue/no-v-html -->
				<span v-html="instructionsHTML" />
				<strong v-if="verificationError.length">
					{{ t('twofactor_gateway', 'Could not verify your code. Please try again.') }}
				</strong>
				{{ identifierPrompt }}
				<NcTextField v-model="identifier"
					class="input"
					:spellcheck="false"
					:error="verificationError.length > 0"
					:helperText="verificationError || phoneNumberHint" />
				<NcButton :disabled="submitting" @click="verify">
					<template #icon>
						<NcLoadingIcon v-if="submitting" :size="20" />
					</template>
					{{ t('twofactor_gateway', 'Verify') }}
				</NcButton>
			</p>
			<p v-if="state === 2">
				{{ t('twofactor_gateway', 'A confirmation code has been sent to {phone}. Please insert the code here:', {phone: phoneNumber}) }}
				<NcTextField v-model="confirmationCode"
					class="input"
					:spellcheck="false" />
				<NcButton :disabled="submitting" @click="confirm">
					<template #icon>
						<NcLoadingIcon v-if="submitting" :size="20" />
					</template>
					{{ t('twofactor_gateway', 'Confirm') }}
				</NcButton>
			</p>
			<p v-if="state === 3">
				{{ t('twofactor_gateway', 'Your account was successfully configured to receive messages via {displayName}.', {displayName: displayName}) }}
				<NcButton :disabled="submitting" @click="showDisableDialog = true">
					<template #icon>
						<NcLoadingIcon v-if="submitting" :size="20" />
					</template>
					{{ t('twofactor_gateway', 'Disable') }}
				</NcButton>
			</p>
		</div>
		<NcDialog v-model:open="showDisableDialog"
			:name="t('twofactor_gateway', 'Disable {displayName}', {displayName: displayName})"
			:message="t('twofactor_gateway', 'You will no longer receive codes via {displayName} when you log in. Do you want to disable it?', {displayName: displayName})">
			<template #actions>
				<NcButton @click="showDisableDialog = false">
					{{ t('twofactor_gateway', 'Cancel') }}
				</NcButton>
				<NcButton variant="error" @click="disable">
					{{ t('twofactor_gateway', 'Disable') }}
				</NcButton>
			</template>
		</NcDialog>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { t } from '@nextcloud/l10n'
import domPurify from 'dompurify'

export default {
	name: 'GatewaySettings',
	components: {
		NcButton,
		NcDialog,
		NcLoadingIcon,
		NcTextField,
	},
	props: {
		gatewayName: {
			type: String,
			required: true,
		},
		displayName: {
			type: String,
			required: true,
		},
		instructions: {
			type: String,
			required: true,
		},
		/** Phone number of the user's profile, or null when the channel does not use phone numbers. */
		profilePhoneNumber: {
			type: String,
			default: null,
		},
	},

	setup() {
		return {
			t,
		}
	},
	data() {
		return {
			loading: false,
			submitting: false,
			showDisableDialog: false,
			state: 0,
			isAvailable: false,
			phoneNumber: '',
			confirmationCode: '',
			identifier: this.profilePhoneNumber ?? '',
			verificationError: '',
		}
	},
	computed: {
		instructionsHTML() {
			return domPurify.sanitize(this.instructions, { ADD_ATTR: ['target'] })
		},
		identifierPrompt() {
			return this.profilePhoneNumber === null
				? t('twofactor_gateway', 'Enter your identification (e.g. phone number to start the verification):')
				: t('twofactor_gateway', 'Enter your phone number to start the verification:')
		},
		phoneNumberHint() {
			return this.profilePhoneNumber === null
				? ''
				: t('twofactor_gateway', 'Include the country code, for example +49 for Germany.')
		},
	},
	mounted() {
		axios.get(generateOcsUrl('/apps/twofactor_gateway/settings/{gateway}/verification', { gateway: this.gatewayName }))
			.then(({ data }) => {
				console.debug('loaded state for gateway ' + this.gatewayName, data)
				this.state = data.state
				this.phoneNumber = data.phoneNumber
			})
			.catch(err => console.info(this.gatewayName + ' gateway is not available', err))
			.finally(() => { this.loading = false })
	},
	methods: {
		enable() {
			this.state = 1
			this.verificationError = ''
			this.loading = false
		},
		verify() {
			this.submitting = true
			this.verificationError = ''
			axios.post(generateOcsUrl('/apps/twofactor_gateway/settings/{gateway}/verification/start', { gateway: this.gatewayName }), {
				identifier: this.identifier,
			})
				.then(({ data }) => {
					this.state = 2
					this.phoneNumber = data.phoneNumber
				})
				.catch(({ response }) => {
					console.debug(response?.data)
					this.state = 1
					this.verificationError = response?.data?.message ?? ''
				})
				.finally(() => { this.submitting = false })
		},
		confirm() {
			this.submitting = true

			axios.post(generateOcsUrl('/apps/twofactor_gateway/settings/{gateway}/verification/finish', { gateway: this.gatewayName }), {
				verificationCode: this.confirmationCode,
			})
				.then(() => {
					this.state = 3
				})
				.catch(({ response }) => {
					this.state = 1
					this.verificationError = response?.data?.message ?? ''
				})
				.finally(() => { this.submitting = false })
		},
		disable() {
			this.showDisableDialog = false
			this.submitting = true
			axios.delete(generateOcsUrl('/apps/twofactor_gateway/settings/{gateway}/verification', { gateway: this.gatewayName }))
				.then(({ data }) => {
					this.state = data.state
					this.phoneNumber = data.phoneNumber
				})
				.catch(console.error.bind(this))
				.finally(() => { this.submitting = false })
		},
	},
}
</script>

<style lang="scss">
li:has([id^="twofactor-gateway-"][id$="-is-complete"][value="0"]) {
	display: none;
}
</style>
<style lang="scss" scoped>
	.icon-loading-small {
		padding-inline-start: 15px;
	}

	.input {
		display: flex;
		flex-direction: column;
		gap: 1rem;
		max-width: 400px;
	}
</style>
