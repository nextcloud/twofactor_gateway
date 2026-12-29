// SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { defineComponent } from 'vue'
import { createGatewayAdminApi, gatewayAdminApiKey, type GatewayAdminApi, type GatewayInfo } from '@lib/twofactor-gateway'
import { GatewayAdminSettings as AdminSettings } from '@lib/twofactor-gateway/components/adminSettings'
import { GatewaySection } from '@lib/twofactor-gateway/components/gatewaySection'

const GatewayInstanceCardStub = vi.hoisted(() => ({
	name: 'GatewayInstanceCard',
	emits: ['delete'],
	props: ['instance', 'providerName', 'groupNames', 'showRoutingAction', 'showEditAction', 'showDeleteAction', 'showTestAction', 'showSetDefaultAction'],
	template: '<div class="gateway-instance-card" :data-provider="providerName" :data-routing="showRoutingAction" :data-edit="showEditAction" :data-delete="showDeleteAction" :data-test="showTestAction" :data-default="showSetDefaultAction">{{ instance.label }}<button v-if="showDeleteAction" class="delete-instance" @click="$emit(\'delete\', instance.id)" /></div>',
}))

const GatewayInstanceModalStub = vi.hoisted(() => ({
	name: 'GatewayInstanceModal',
	props: ['show', 'gatewayId', 'instanceId', 'initialLabel', 'initialConfig', 'groups'],
	template: '<div class="gateway-instance-modal" :data-show="show" :data-gateway="gatewayId" :data-instance="instanceId" />',
}))

const GatewayRoutingModalStub = vi.hoisted(() => ({
	name: 'GatewayRoutingModal',
	props: ['show'],
	template: '<div class="gateway-routing-modal" :data-show="show" />',
}))

const GatewayTestModalStub = vi.hoisted(() => ({
	name: 'GatewayTestModal',
	props: ['show'],
	template: '<div class="gateway-test-modal" :data-show="show" />',
}))

Object.defineProperty(window, 'matchMedia', {
	writable: true,
	value: vi.fn().mockImplementation(() => ({
		matches: false,
		addEventListener: vi.fn(),
		removeEventListener: vi.fn(),
	})),
})

vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string, parameters?: Record<string, string | number>) => {
		if (parameters === undefined) {
			return `tr:${text}`
		}
		return Object.entries(parameters).reduce(
			(translated, [key, value]) => translated.replace(`{${key}}`, String(value)),
			`tr:${text}`,
		)
	},
}))

const makeInstance = (overrides: Record<string, unknown> = {}) => ({
	id: 'instance-1',
	providerId: 'signal',
	label: 'Default',
	default: true,
	createdAt: '',
	config: {},
	isComplete: true,
	groupIds: [],
	priority: 0,
	...overrides,
})

function createGatewayAdminApiMock(overrides: Partial<GatewayAdminApi> = {}): GatewayAdminApi {
	return createGatewayAdminApi({
		listGateways: vi.fn().mockResolvedValue([]),
		listGroups: vi.fn().mockResolvedValue([]),
		createInstance: vi.fn().mockResolvedValue(makeInstance()),
		updateInstance: vi.fn().mockResolvedValue(makeInstance()),
		deleteInstance: vi.fn().mockResolvedValue(undefined),
		setDefaultInstance: vi.fn().mockResolvedValue(undefined),
		getInstance: vi.fn().mockResolvedValue(makeInstance()),
		testInstance: vi.fn().mockResolvedValue({ success: true, message: '' }),
		startInteractiveSetup: vi.fn(),
		interactiveSetupStep: vi.fn(),
		cancelInteractiveSetup: vi.fn(),
		...overrides,
	})
}

function mountAdminSettings(api: GatewayAdminApi, props: Record<string, unknown> = {}) {
	return mount(AdminSettings, {
		props,
		global: {
			provide: {
				[gatewayAdminApiKey as symbol]: api,
			},
		},
	})
}

vi.mock('@nextcloud/vue/components/NcButton', () => ({
	default: defineComponent({
		emits: ['click'],
		template: '<button type="button" @click="$emit(\'click\', $event)"><slot /></button>',
	}),
}))

vi.mock('@nextcloud/vue/components/NcEmptyContent', () => ({
	default: defineComponent({
		props: ['name', 'description'],
		template: '<div class="nc-empty-content"><span class="name">{{ name }}</span><span class="description">{{ description }}</span><slot name="action" /></div>',
	}),
}))

vi.mock('@nextcloud/vue/components/NcLoadingIcon', () => ({
	default: defineComponent({ template: '<div class="nc-loading-icon" />' }),
}))

vi.mock('@nextcloud/vue/components/NcDialog', () => ({
	default: defineComponent({
		props: ['open', 'name', 'message'],
		template: '<div v-if="open" class="nc-dialog"><span class="message">{{ message }}</span><slot name="actions" /></div>',
	}),
}))

vi.mock('@nextcloud/vue/components/NcSettingsSection', () => ({
	default: defineComponent({
		props: ['name', 'description', 'docUrl'],
		template: '<div class="settings-section"><slot /></div>',
	}),
}))

vi.mock('vue-material-design-icons/AlertCircle.vue', () => ({
	default: defineComponent({ template: '<span class="alert-circle-icon" />' }),
}))

vi.mock('vue-material-design-icons/DragVertical.vue', () => ({
	default: defineComponent({ template: '<span class="drag-vertical-icon" />' }),
}))

vi.mock('vuedraggable', () => ({
	default: defineComponent({
		name: 'draggable',
		props: {
			modelValue: { type: Array, default: () => [] },
		},
		emits: ['update:modelValue', 'end'],
		template: `
			<div class="draggable-stub">
				<template v-for="(item, index) in modelValue" :key="index">
					<slot name="item" :element="item" :index="index" />
				</template>
			</div>
		`,
	}),
}))

vi.mock('@lib/twofactor-gateway/components/gatewayInstanceCard', () => ({
	GatewayInstanceCard: GatewayInstanceCardStub,
}))

vi.mock('@lib/twofactor-gateway/components/gatewayInstanceModal', () => ({
	GatewayInstanceModal: GatewayInstanceModalStub,
}))

vi.mock('@lib/twofactor-gateway/components/gatewayRoutingModal', () => ({
	GatewayRoutingModal: GatewayRoutingModalStub,
}))

vi.mock('@lib/twofactor-gateway/components/gatewayTestModal', () => ({
	GatewayTestModal: GatewayTestModalStub,
}))

describe('AdminSettings', () => {
	it('shows a loading indicator while fetching gateways', async () => {
		const api = createGatewayAdminApiMock()
		let resolveGateways: (value: GatewayInfo[]) => void = () => {}
		vi.mocked(api.listGateways).mockReturnValueOnce(
			new Promise<GatewayInfo[]>((resolve) => { resolveGateways = resolve }),
		)

		const wrapper = mountAdminSettings(api)

		// Loading icon should be visible before data arrives
		expect(wrapper.find('.nc-loading-icon').exists()).toBe(true)
		resolveGateways([])
		await flushPromises()
		expect(wrapper.find('.nc-loading-icon').exists()).toBe(false)
	})

	it('renders a unified instance list without provider rows', async () => {
		const api = createGatewayAdminApiMock()
		vi.mocked(api.listGateways).mockResolvedValueOnce([
			{
				id: 'signal',
				name: 'Signal',
				instructions: '',
				allowMarkdown: false,
				fields: [],
				instances: [makeInstance({ id: 's1', providerId: 'signal', label: 'Signal Prod' })],
			},
			{
				id: 'telegram',
				name: 'Telegram',
				instructions: '',
				allowMarkdown: false,
				fields: [],
				instances: [makeInstance({ id: 't1', providerId: 'telegram', label: 'Telegram Ops', default: false })],
			},
		])

		const wrapper = mountAdminSettings(api)
		await flushPromises()

		const cards = wrapper.findAll('.gateway-instance-card')
		expect(cards).toHaveLength(2)
		expect(cards[0].attributes('data-provider')).toBe('Signal')
		expect(cards[1].attributes('data-provider')).toBe('Telegram')
	})

	it('hydrates from initial data without an extra bootstrap fetch', async () => {
		const api = createGatewayAdminApiMock()
		const wrapper = mountAdminSettings(api, {
			initialData: {
				gateways: [
					{
						id: 'signal',
						name: 'Signal',
						instructions: '',
						allowMarkdown: false,
						fields: [],
						instances: [makeInstance({ id: 'hydrated-1', providerId: 'signal', label: 'Hydrated Signal' })],
					},
				],
				groups: [
					{ id: 'admins', displayName: 'Admins' },
				],
				items: [
					{
						orderKey: 'signal:hydrated-1',
						gatewayId: 'signal',
						providerName: 'Signal',
						fields: [],
						instance: makeInstance({ id: 'hydrated-1', providerId: 'signal', label: 'Hydrated Signal' }),
						groupNames: [],
						showRoutingAction: true,
					},
				],
			},
		})

		await flushPromises()

		expect(api.listGateways).not.toHaveBeenCalled()
		expect(api.listGroups).not.toHaveBeenCalled()
		expect(wrapper.findAll('.gateway-instance-card')).toHaveLength(1)
		expect(wrapper.text()).toContain('Hydrated Signal')
	})

	it('lets the host narrow visible actions through allowedActions', async () => {
		const api = createGatewayAdminApiMock()
		vi.mocked(api.listGateways).mockResolvedValueOnce([
			{
				id: 'signal',
				name: 'Signal',
				instructions: '',
				allowMarkdown: false,
				fields: [],
				instances: [makeInstance({ id: 's1', providerId: 'signal', label: 'Signal Prod', default: false })],
			},
		])

		const wrapper = mountAdminSettings(api, {
			allowedActions: {
				canCreateInstances: false,
				canEditInstances: false,
				canDeleteInstances: false,
				canSetDefaultInstances: false,
				canManageRouting: false,
				canTestInstances: false,
				canReorderInstances: false,
			},
		})

		await flushPromises()

		expect(wrapper.text()).not.toContain('tr:Add provider configuration')
		expect(wrapper.find('.drag-handle').exists()).toBe(false)

		const card = wrapper.find('.gateway-instance-card')
		expect(card.attributes('data-routing')).toBe('false')
		expect(card.attributes('data-edit')).toBe('false')
		expect(card.attributes('data-delete')).toBe('false')
		expect(card.attributes('data-test')).toBe('false')
		expect(card.attributes('data-default')).toBe('false')
	})

	it('renders nothing and skips loading when view action is disabled', async () => {
		const api = createGatewayAdminApiMock()
		const wrapper = mountAdminSettings(api, {
			allowedActions: {
				canView: false,
			},
		})

		await flushPromises()

		expect(api.listGateways).not.toHaveBeenCalled()
		expect(api.listGroups).not.toHaveBeenCalled()
		expect(wrapper.find('.settings-section').exists()).toBe(false)
	})

	it('shows an error state when the API call fails', async () => {
		const api = createGatewayAdminApiMock()
		vi.mocked(api.listGateways).mockRejectedValueOnce(new Error('Network error'))

		const wrapper = mountAdminSettings(api)
		await flushPromises()

		expect(wrapper.find('.nc-empty-content').exists()).toBe(true)
		expect(wrapper.find('.nc-empty-content .name').text()).toContain('tr:Failed to load gateways')
	})

	it('retries loading when the retry button is clicked after an error', async () => {
		const api = createGatewayAdminApiMock()
		vi.mocked(api.listGateways)
			.mockRejectedValueOnce(new Error('First error'))
			.mockResolvedValueOnce([
				{
					id: 'signal',
					name: 'Signal',
					instructions: '',
					allowMarkdown: false,
					fields: [],
					instances: [makeInstance({ id: 's1', providerId: 'signal', label: 'Signal Prod' })],
				},
			])

		const wrapper = mountAdminSettings(api)
		await flushPromises()

		// Error state shown
		expect(wrapper.find('.nc-empty-content').exists()).toBe(true)

		// Click retry
		await wrapper.find('button').trigger('click')
		await flushPromises()

		// Now the unified list renders cards
		expect(wrapper.find('.nc-empty-content').exists()).toBe(false)
		expect(wrapper.findAll('.gateway-instance-card')).toHaveLength(1)
	})

	it('opens create modal from the single add button', async () => {
		const api = createGatewayAdminApiMock()
		vi.mocked(api.listGateways).mockResolvedValueOnce([])

		const wrapper = mountAdminSettings(api)
		await flushPromises()

		const addButton = wrapper.findAll('button').find((button) => button.text().includes('tr:Add provider configuration'))
		expect(addButton).toBeDefined()
		await addButton?.trigger('click')

		expect(wrapper.findComponent({ name: 'GatewayInstanceModal' }).props('show')).toBe(true)
	})

	it('preserves routing metadata when saving general edits', async () => {
		const api = createGatewayAdminApiMock()
		vi.mocked(api.listGateways).mockResolvedValueOnce([
			{
				id: 'signal',
				name: 'Signal',
				instructions: '',
				allowMarkdown: false,
				fields: [],
				instances: [makeInstance({ id: 's1', label: 'Signal Prod', priority: 20, groupIds: ['admins'] })],
			},
		])

		const wrapper = mountAdminSettings(api)
		await flushPromises()

		await (wrapper.vm as unknown as {
			onSaved: (payload: { gatewayId: string; instanceId: string; label: string; config: Record<string, string> }) => Promise<void>
		}).onSaved({
			gatewayId: 'signal',
			instanceId: 's1',
			label: 'Signal Prod 2',
			config: { token: 'abc' },
		})

		expect(api.updateInstance).toHaveBeenCalledWith('signal', 's1', 'Signal Prod 2', { token: 'abc' }, ['admins'], 20)
	})

	it('passes selected groups when creating a new instance', async () => {
		const api = createGatewayAdminApiMock()
		vi.mocked(api.listGateways).mockResolvedValueOnce([
			{
				id: 'signal',
				name: 'Signal',
				instructions: '',
				allowMarkdown: false,
				fields: [],
				instances: [],
			},
		])
		vi.mocked(api.listGroups).mockResolvedValueOnce([
			{ id: 'staff', displayName: 'Staff' },
			{ id: 'admins', displayName: 'Admins' },
		])

		const wrapper = mountAdminSettings(api)
		await flushPromises()

		await (wrapper.vm as unknown as {
			onSaved: (payload: { gatewayId: string; instanceId: string; label: string; config: Record<string, string>; groupIds?: string[] }) => Promise<void>
		}).onSaved({
			gatewayId: 'signal',
			instanceId: '',
			label: 'Signal Team A',
			config: { account: '+5511999999999' },
			groupIds: ['admins', 'staff'],
		})

		expect(api.createInstance).toHaveBeenCalledWith(
			'signal',
			'Signal Team A',
			{ account: '+5511999999999' },
			['admins', 'staff'],
			0,
		)
	})

	it('uses catalog provider name for flattened instances', async () => {
		const api = createGatewayAdminApiMock()
		vi.mocked(api.listGateways).mockResolvedValueOnce([
			{
				id: 'whatsapp',
				name: 'WhatsApp',
				instructions: '',
				allowMarkdown: false,
				fields: [],
				providerSelector: { field: 'provider', prompt: 'Provider', default: '', optional: false },
				providerCatalog: [
					{ id: 'whatsapp', name: 'WhatsApp', fields: [] },
					{ id: 'gowhatsapp', name: 'WhatsApp', fields: [] },
				],
				instances: [makeInstance({ id: 'gowhatsapp:1', providerId: 'gowhatsapp', config: { provider: 'gowhatsapp' } })],
			},
		])

		const wrapper = mountAdminSettings(api)
		await flushPromises()

		const cards = wrapper.findAll('.gateway-instance-card')
		expect(cards).toHaveLength(1)
		expect(cards[0].attributes('data-provider')).toBe('WhatsApp')
	})

	it('resolves edit target by emitted instance id', async () => {
		const api = createGatewayAdminApiMock()
		vi.mocked(api.listGateways).mockResolvedValueOnce([
			{
				id: 'whatsapp',
				name: 'WhatsApp',
				instructions: '',
				allowMarkdown: false,
				fields: [],
				providerSelector: { field: 'provider', prompt: 'Provider', default: '', optional: false },
				providerCatalog: [
					{ id: 'whatsapp', name: 'WhatsApp', fields: [] },
					{ id: 'gowhatsapp', name: 'WhatsApp', fields: [] },
				],
				instances: [makeInstance({ id: 'gowhatsapp:1', providerId: 'gowhatsapp', config: { provider: 'gowhatsapp' } })],
			},
		])

		const wrapper = mountAdminSettings(api)
		await flushPromises()

		;(wrapper.vm as unknown as {
			openEditById: (gatewayId: string, instanceId: string) => void
			editingGatewayId: string
			editingInstanceId: string
			showModal: boolean
		}).openEditById('whatsapp', 'gowhatsapp:1')

		expect((wrapper.vm as unknown as { editingGatewayId: string }).editingGatewayId).toBe('whatsapp')
		expect((wrapper.vm as unknown as { editingInstanceId: string }).editingInstanceId).toBe('gowhatsapp:1')
		expect((wrapper.vm as unknown as { showModal: boolean }).showModal).toBe(true)
	})

	it('resolves routing target by emitted instance id', async () => {
		const api = createGatewayAdminApiMock()
		vi.mocked(api.listGateways).mockResolvedValueOnce([
			{
				id: 'whatsapp',
				name: 'WhatsApp',
				instructions: '',
				allowMarkdown: false,
				fields: [],
				instances: [makeInstance({ id: 'gw-1', label: 'WhatsApp Ops' })],
			},
		])

		const wrapper = mountAdminSettings(api)
		await flushPromises()

		;(wrapper.vm as unknown as {
			openRoutingById: (gatewayId: string, instanceId: string) => void
			showRoutingModal: boolean
			routingItem: { instance: { id: string } } | null
		}).openRoutingById('whatsapp', 'gw-1')

		expect((wrapper.vm as unknown as { showRoutingModal: boolean }).showRoutingModal).toBe(true)
		expect((wrapper.vm as unknown as { routingItem: { instance: { id: string } } | null }).routingItem?.instance.id).toBe('gw-1')
	})

	it('shows routing action when a gateway has only one instance and no routing metadata', async () => {
		const api = createGatewayAdminApiMock()
		vi.mocked(api.listGateways).mockResolvedValueOnce([
			{
				id: 'whatsapp',
				name: 'WhatsApp',
				instructions: '',
				allowMarkdown: false,
				fields: [],
				instances: [makeInstance({ id: 'gw-1', priority: 0, groupIds: [] })],
			},
		])

		const wrapper = mountAdminSettings(api)
		await flushPromises()

		expect(wrapper.find('.gateway-instance-card').attributes('data-routing')).toBe('true')
	})

	it('keeps routing action visible when routing metadata already exists', async () => {
		const api = createGatewayAdminApiMock()
		vi.mocked(api.listGateways).mockResolvedValueOnce([
			{
				id: 'whatsapp',
				name: 'WhatsApp',
				instructions: '',
				allowMarkdown: false,
				fields: [],
				instances: [makeInstance({ id: 'gw-1', priority: 10, groupIds: ['admins'] })],
			},
		])

		const wrapper = mountAdminSettings(api)
		await flushPromises()

		expect(wrapper.find('.gateway-instance-card').attributes('data-routing')).toBe('true')
	})

	it('requires a second confirmation if an instance became the last one', async () => {
		const gateway = {
			id: 'signal',
			name: 'Signal',
			instructions: '',
			allowMarkdown: false,
			fields: [],
			instances: [makeInstance({ id: 's1', isLastInstance: false })],
		}
		const api = createGatewayAdminApiMock()
		vi.mocked(api.listGateways).mockResolvedValue([gateway])
		vi.mocked(api.deleteInstance).mockRejectedValueOnce({
			response: { status: 409, data: { ocs: { data: { needsPurge: true } } } },
		})
		const wrapper = mountAdminSettings(api)
		await flushPromises()

		await wrapper.get('.delete-instance').trigger('click')
		expect(wrapper.get('.nc-dialog .message').text()).not.toContain('lose it as a second factor')
		await wrapper.findAll('.nc-dialog button')[1].trigger('click')
		await flushPromises()

		expect(api.deleteInstance).toHaveBeenCalledTimes(1)
		expect(api.deleteInstance).toHaveBeenNthCalledWith(1, 'signal', 's1', false)
		expect(wrapper.get('.nc-dialog .message').text()).toContain('lose it as a second factor')
		await wrapper.findAll('.nc-dialog button')[1].trigger('click')
		await flushPromises()

		expect(api.deleteInstance).toHaveBeenNthCalledWith(2, 'signal', 's1', true)
		expect(wrapper.find('.nc-dialog').exists()).toBe(false)
		wrapper.unmount()
	})

	it('does not let another instance replace an in-flight deletion', async () => {
		const api = createGatewayAdminApiMock()
		vi.mocked(api.listGateways).mockResolvedValue([{
			id: 'signal',
			name: 'Signal',
			instructions: '',
			allowMarkdown: false,
			fields: [],
			instances: [makeInstance({ id: 's1', label: 'First' }), makeInstance({ id: 's2', label: 'Second' })],
		}])
		let rejectDelete: (reason: unknown) => void = () => {}
		vi.mocked(api.deleteInstance).mockReturnValueOnce(new Promise<void>((_resolve, reject) => { rejectDelete = reject }))
		const wrapper = mountAdminSettings(api)
		await flushPromises()

		await wrapper.findAll('.delete-instance')[0].trigger('click')
		await wrapper.findAll('.nc-dialog button')[1].trigger('click')
		await wrapper.findAll('.delete-instance')[1].trigger('click')
		expect(wrapper.get('.nc-dialog .message').text()).toContain('First')
		expect(wrapper.findAll('.nc-dialog button')[0].attributes('disabled')).toBeDefined()

		rejectDelete({ response: { status: 409, data: { ocs: { data: { needsPurge: true } } } } })
		await flushPromises()
		expect(wrapper.get('.nc-dialog .message').text()).toContain('First')
		expect(api.deleteInstance).toHaveBeenCalledTimes(1)
		wrapper.unmount()
	})

	it('updates priorities when instances are reordered via drag and drop', async () => {
		const api = createGatewayAdminApiMock()
		vi.mocked(api.listGateways)
			.mockResolvedValueOnce([
				{
					id: 'signal',
					name: 'Signal',
					instructions: '',
					allowMarkdown: false,
					fields: [],
					instances: [
						makeInstance({ id: 's1', label: 'Signal', priority: 2 }),
					],
				},
				{
					id: 'telegram',
					name: 'Telegram',
					instructions: '',
					allowMarkdown: false,
					fields: [],
					instances: [
						makeInstance({ id: 't1', providerId: 'telegram', label: 'Telegram', default: false, priority: 1 }),
					],
				},
			])
			.mockResolvedValueOnce([
				{
					id: 'signal',
					name: 'Signal',
					instructions: '',
					allowMarkdown: false,
					fields: [],
					instances: [makeInstance({ id: 's1', label: 'Signal', priority: 1 })],
				},
				{
					id: 'telegram',
					name: 'Telegram',
					instructions: '',
					allowMarkdown: false,
					fields: [],
					instances: [makeInstance({ id: 't1', providerId: 'telegram', label: 'Telegram', default: false, priority: 2 })],
				},
			])

		const wrapper = mountAdminSettings(api)
		await flushPromises()

		const vm = wrapper.vm as unknown as {
			orderedInstances: Array<{
				gatewayId: string
				instance: {
					id: string
					label: string
					config: Record<string, string>
					groupIds: string[]
					priority: number
				}
			}>
			onInstancesReordered: (payload: { oldIndex: number; newIndex: number }) => Promise<void>
		}

		const [first, second] = vm.orderedInstances
		vm.orderedInstances = [second, first]
		await vm.onInstancesReordered({ oldIndex: 1, newIndex: 0 })

		expect(api.updateInstance).toHaveBeenCalledWith('telegram', 't1', 'Telegram', {}, [], 2)
		expect(api.updateInstance).toHaveBeenCalledWith('signal', 's1', 'Signal', {}, [], 1)
	})
})

describe('GatewaySection', () => {
	it('preserves unknown last-instance status after delegated create and delete', async () => {
		const first = makeInstance({ id: 's1', label: 'First' })
		const added = makeInstance({ id: 's2', label: 'Second' })
		const api = createGatewayAdminApiMock({
			createInstance: vi.fn().mockResolvedValue(added),
		})
		const wrapper = mount(GatewaySection, {
			props: {
				gateway: { id: 'signal', name: 'Signal', instructions: '', allowMarkdown: false, fields: [], instances: [first] },
			},
			global: { provide: { [gatewayAdminApiKey as symbol]: api } },
		})

		wrapper.getComponent({ name: 'GatewayInstanceModal' }).vm.$emit('saved', {
			gatewayId: 'signal',
			instanceId: '',
			label: 'Second',
			config: {},
		})
		await flushPromises()
		const cards = wrapper.findAllComponents({ name: 'GatewayInstanceCard' })
		expect(cards).toHaveLength(2)
		expect(cards[0].props('instance').isLastInstance).toBeUndefined()

		cards[1].vm.$emit('delete', 's2')
		await wrapper.vm.$nextTick()
		await wrapper.findAll('.nc-dialog button')[1].trigger('click')
		await flushPromises()
		expect(api.deleteInstance).toHaveBeenCalledWith('signal', 's2', false)
		const remaining = wrapper.getComponent({ name: 'GatewayInstanceCard' })
		expect(remaining.props('instance').isLastInstance).toBeUndefined()

		remaining.vm.$emit('delete', 's1')
		await wrapper.vm.$nextTick()
		expect(wrapper.get('.nc-dialog .message').text()).not.toContain('lose it as a second factor')
		wrapper.unmount()
	})
})
