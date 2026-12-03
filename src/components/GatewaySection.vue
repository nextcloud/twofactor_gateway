<!--
  - SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="gateway-section">
		<!-- Header -->
		<div class="gateway-section__header" @click="expanded = !expanded">
			<div class="header-left">
				<NcButton
					variant="tertiary"
					class="expand-btn"
					:aria-label="expanded ? t('twofactor_gateway', 'Collapse') : t('twofactor_gateway', 'Expand')">
					<template #icon>
						<ChevronDownIcon :size="20" :class="{ 'icon-rotated': !expanded }" />
					</template>
				</NcButton>
				<span class="gateway-name">{{ gateway.name }}</span>
				<span class="instance-count">
					{{ t('twofactor_gateway', '{n} instance', '{n} instances', gateway.instances.length, { n: gateway.instances.length }) }}
				</span>
			</div>

			<NcButton
				variant="secondary"
				@click.stop="openCreate">
				<template #icon>
					<PlusIcon :size="20" />
				</template>
				{{ t('twofactor_gateway', 'Add instance') }}
			</NcButton>
		</div>

		<!-- Instance list -->
		<div v-if="expanded" class="gateway-section__body">
			<div v-if="instances.length === 0" class="empty-state">
				<p>{{ t('twofactor_gateway', 'No instances configured yet. Add one to get started.') }}</p>
			</div>

			<div v-else class="instance-list">
				<GatewayInstanceCard
					v-for="instance in instances"
					:key="instance.id"
					:instance="instance"
					:fields="gateway.fields"
					@edit="openEdit(instance.id)"
					@delete="confirmDelete(instance.id)"
					@setDefault="onSetDefault(instance.id)"
					@test="openTest(instance.id)" />
			</div>
		</div>

		<!-- Create / Edit modal -->
		<GatewayInstanceModal
			:show="showModal"
			:gateways="[gateway]"
			:gatewayId="gateway.id"
			:instanceId="editingInstanceId"
			:initialLabel="editingLabel"
			:initialConfig="editingConfig"
			@close="closeModal"
			@saved="onSaved" />

		<!-- Test modal -->
		<GatewayTestModal
			v-if="testingInstanceId"
			:show="showTestModal"
			:gatewayId="gateway.id"
			:instanceId="testingInstanceId"
			:label="testingLabel"
			@close="closeTestModal" />

		<!-- Delete confirmation -->
		<NcDialog
			:name="t('twofactor_gateway', 'Delete instance')"
			:open="showDeleteDialog"
			:message="deleteConfirmMessage"
			@update:open="showDeleteDialog = deleting || $event">
			<template #actions>
				<NcButton :disabled="deleting" @click="showDeleteDialog = false">
					{{ t('twofactor_gateway', 'Cancel') }}
				</NcButton>
				<NcButton
					v-if="!deleteError"
					variant="error"
					:disabled="deleting"
					@click="doDelete">
					<template #icon>
						<NcLoadingIcon v-if="deleting" :size="20" />
					</template>
					{{ deleteActionLabel() }}
				</NcButton>
			</template>
		</NcDialog>
	</div>
</template>

<docs>

App-level container for one gateway definition and its configured instances.

This component owns the create, update, delete and set-default workflows through the stable Two-Factor Gateway admin API helpers, so it is best used when the consumer wants a per-gateway management block rather than a backend-agnostic primitive.

The main non-primitive prop type used here is `GatewayInfo`; see [`Shared frontend types`](#/Shared%20frontend%20types) for the canonical explanation.

### Preview

```vue
<template>
	<div class="demo-shell">
		<p class="demo-note">
			Use the header button to open the create/edit flow. Mutations stay local to this styleguide preview.
		</p>
		<GatewaySection :gateway="gateway" @updated="updatedCount += 1" />
		<p class="demo-log">
			Updated events emitted: <strong>{{ updatedCount }}</strong>
		</p>
	</div>
</template>

<script>
import { GatewaySection } from '@lib/twofactor-gateway/components/gatewaySection'
import { createStyleguideGatewayDemo } from '../styleguide/demoHelpers'

export default {
	components: {
		GatewaySection,
	},
	data() {
		return {
			gateway: createStyleguideGatewayDemo('acme_sms'),
			updatedCount: 0,
		}
	},
}
</script>

<style scoped>
.demo-shell {
	display: grid;
	gap: 1rem;
}

.demo-note,
.demo-log {
	margin: 0;
	color: var(--color-text-maxcontrast);
}
</style>
```

</docs>

<script lang="ts">
import { defineComponent, type PropType } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import ChevronDownIcon from 'vue-material-design-icons/ChevronDown.vue'
import PlusIcon from 'vue-material-design-icons/Plus.vue'
import { t } from '@nextcloud/l10n'
import {
	ocsErrorData,
	useGatewayAdminApi,
	type GatewayInfo,
	type GatewayInstance,
} from '@lib/twofactor-gateway'
import { GatewayInstanceCard } from '@lib/twofactor-gateway/components/gatewayInstanceCard'
import { GatewayInstanceModal } from '@lib/twofactor-gateway/components/gatewayInstanceModal'
import { GatewayTestModal } from '@lib/twofactor-gateway/components/gatewayTestModal'

/**
 * Per-gateway management container for the public reusable frontend surface.
 */
export default defineComponent({
	name: 'GatewaySection',
	components: {
		NcButton,
		NcDialog,
		NcLoadingIcon,
		ChevronDownIcon,
		GatewayInstanceCard,
		GatewayInstanceModal,
		GatewayTestModal,
		PlusIcon,
	},

	props: {
		/**
		 * Gateway definition together with its current instances and editable field metadata.
		 * See [Shared frontend types](#/Shared%20frontend%20types) → `GatewayInfo`.
		 */
		gateway: { type: Object as PropType<GatewayInfo>, required: true },
	},

	emits: ['updated'],

	setup() {
		return {
			t,
			gatewayAdminApi: useGatewayAdminApi(),
		}
	},

	data() {
		return {
			expanded: this.gateway.instances.length > 0,
			instances: [...this.gateway.instances] as GatewayInstance[],

			// Create / edit modal
			showModal: false,
			editingInstanceId: '',
			editingLabel: '',
			editingConfig: {} as Record<string, string>,

			// Test modal
			showTestModal: false,
			testingInstanceId: '',
			testingLabel: '',

			// Delete dialog
			showDeleteDialog: false,
			deletingInstanceId: '',
			deleteError: '',
			purgeConfirmed: false,
			deleting: false,
		}
	},

	computed: {
		deleteConfirmMessage(): string {
			if (this.deleteError) {
				return this.deleteError
			}
			const inst = this.instances.find((i) => i.id === this.deletingInstanceId)
			const message = t(
				'twofactor_gateway',
				'Are you sure you want to delete the instance "{label}"? This action cannot be undone.',
				{ label: inst?.label ?? '' },
			)
			if (!this.purgeConfirmed) {
				return message
			}
			return message + ' ' + t(
				'twofactor_gateway',
				'It is the last instance of this gateway: all users who set up this gateway lose it as a second factor.',
			)
		},
	},

	watch: {
		'gateway.instances': function(val: GatewayInstance[]) {
			this.instances = [...val]
		},
	},

	methods: {
		// ── modals ────────────────────────────────────────────────────────────

		openCreate() {
			this.expanded = true
			this.editingInstanceId = ''
			this.editingLabel = ''
			this.editingConfig = {}
			this.showModal = true
		},

		openEdit(instanceId: string) {
			const inst = this.instances.find((i) => i.id === instanceId)
			if (!inst) {
				return
			}
			this.editingInstanceId = instanceId
			this.editingLabel = inst.label
			this.editingConfig = { ...inst.config }
			this.showModal = true
		},

		closeModal() {
			this.showModal = false
		},

		openTest(instanceId: string) {
			const inst = this.instances.find((i) => i.id === instanceId)
			if (!inst) {
				return
			}
			this.testingInstanceId = instanceId
			this.testingLabel = inst.label
			this.showTestModal = true
		},

		closeTestModal() {
			this.showTestModal = false
			this.testingInstanceId = ''
		},

		deleteActionLabel(): string {
			if (this.deleting) {
				// TRANSLATORS: Keep U+00A0 before the ellipsis so it never wraps to a new line, per Nextcloud translation style guide.
				return t('twofactor_gateway', 'Deleting\u00A0…')
			}

			return t('twofactor_gateway', 'Delete')
		},

		// ── save (create or update) ───────────────────────────────────────────

		async onSaved(payload: { gatewayId: string; instanceId: string; label: string; config: Record<string, string> }) {
			try {
				let updated: GatewayInstance
				if (payload.instanceId) {
					updated = await this.gatewayAdminApi.updateInstance(payload.gatewayId, payload.instanceId, payload.label, payload.config)
					const idx = this.instances.findIndex((i) => i.id === payload.instanceId)
					if (idx >= 0) {
						this.instances[idx] = updated
					}
				} else {
					updated = await this.gatewayAdminApi.createInstance(payload.gatewayId, payload.label, payload.config)
					this.instances = [...this.instances.map((i) => (i.isLastInstance === undefined ? i : { ...i, isLastInstance: false })), updated]
				}
				this.showModal = false
				/**
				 * Signals that the underlying gateway instances changed and the parent may need to refresh derived state.
				 *
				 * @event updated
				 */
				this.$emit('updated')
			} catch (err) {
				console.error('Failed to save gateway instance', err)
			}
		},

		// ── delete ────────────────────────────────────────────────────────────

		confirmDelete(instanceId: string) {
			if (this.deleting) {
				return
			}
			this.deletingInstanceId = instanceId
			this.deleteError = ''
			// The warning in the dialog is the confirmation for the last instance.
			this.purgeConfirmed = this.instances.find((i) => i.id === instanceId)?.isLastInstance === true
			this.showDeleteDialog = true
		},

		async doDelete() {
			if (this.deleting || !this.deletingInstanceId) {
				return
			}
			this.deleting = true
			this.deleteError = ''
			try {
				await this.gatewayAdminApi.deleteInstance(this.gateway.id, this.deletingInstanceId, this.purgeConfirmed)
				const remaining = this.instances.filter((i) => i.id !== this.deletingInstanceId)
				// Only full admins get isLastInstance; delegated admins do not see all instances.
				this.instances = remaining.map((i) => (i.isLastInstance === undefined ? i : { ...i, isLastInstance: remaining.length === 1 }))
				this.showDeleteDialog = false
				this.$emit('updated')
			} catch (err) {
				console.error('Failed to delete gateway instance', err)
				const data = ocsErrorData(err)
				if (data.needsPurge) {
					// It became the last instance meanwhile: show the warning and let the admin confirm.
					this.purgeConfirmed = true
				} else {
					this.deleteError = data.message || t('twofactor_gateway', 'The instance could not be deleted.')
				}
				this.$emit('updated')
			} finally {
				this.deleting = false
			}
		},

		// ── set default ───────────────────────────────────────────────────────

		async onSetDefault(instanceId: string) {
			try {
				await this.gatewayAdminApi.setDefaultInstance(this.gateway.id, instanceId)
				this.instances = this.instances.map((inst) => ({
					...inst,
					default: inst.id === instanceId,
				}))
				this.$emit('updated')
			} catch (err) {
				console.error('Failed to set default gateway instance', err)
			}
		},
	},
})
</script>

<style lang="scss" scoped>
.gateway-section {
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	overflow: hidden;

	&__header {
		display: flex;
		justify-content: space-between;
		align-items: center;
		padding: 0.75rem 1rem;
		background: var(--color-background-hover);
		cursor: pointer;
		user-select: none;
		gap: 0.5rem;

		&:hover {
			background: var(--color-background-dark);
		}

		.header-left {
			display: flex;
			align-items: center;
			gap: 0.5rem;
		}

		.expand-btn {
			flex-shrink: 0;
		}

		.gateway-name {
			font-weight: 600;
			font-size: 1rem;
		}

		.instance-count {
			font-size: 0.85rem;
			color: var(--color-text-lighter);
		}
	}

	&__body {
		padding: 1rem;
	}

	.empty-state {
		text-align: center;
		padding: 2rem 1rem;
		color: var(--color-text-lighter);
	}

	.instance-list {
		display: flex;
		flex-direction: column;
		gap: 0.75rem;
	}
}

.icon-rotated {
	transform: rotate(-90deg);
	transition: transform 0.2s;
}
</style>
