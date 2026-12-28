// SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { defineComponent } from 'vue'
import { createGatewayAdminApi, gatewayAdminApiKey } from '@lib/twofactor-gateway'
import SetupPanel from '../../../../components/providers/whatsappbusiness/SetupPanel.vue'

vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string, vars?: Record<string, string>) => text.replace(/\{(\w+)\}/g, (_match, key: string) => vars?.[key] ?? `{${key}}`),
}))

vi.mock('@nextcloud/vue/components/NcButton', () => ({
	default: defineComponent({
		props: ['disabled'],
		emits: ['click'],
		template: '<button :disabled="disabled" @click="$emit(\'click\')"><slot /><slot name="icon" /></button>',
	}),
}))

vi.mock('@nextcloud/vue/components/NcLoadingIcon', () => ({
	default: defineComponent({ template: '<span class="nc-loading-icon" />' }),
}))

vi.mock('@nextcloud/vue/components/NcNoteCard', () => ({
	default: defineComponent({ props: ['type'], template: '<div class="nc-note-card" :data-type="type"><slot /></div>' }),
}))

vi.mock('@nextcloud/vue/components/NcPasswordField', () => ({
	default: defineComponent({
		props: ['modelValue', 'label', 'required', 'placeholder'],
		emits: ['update:modelValue'],
		template: '<label class="nc-password-field"><span class="field-label">{{ label }}</span><input type="password" :value="modelValue" :placeholder="placeholder" @input="$emit(\'update:modelValue\', $event.target.value)" /></label>',
	}),
}))

vi.mock('@nextcloud/vue/components/NcTextField', () => ({
	default: defineComponent({
		props: ['modelValue', 'label', 'required', 'placeholder'],
		emits: ['update:modelValue'],
		template: '<label class="nc-text-field"><span class="field-label">{{ label }}</span><input type="text" :value="modelValue" :placeholder="placeholder" @input="$emit(\'update:modelValue\', $event.target.value)" /></label>',
	}),
}))

vi.mock('@nextcloud/vue/components/NcPopover', () => ({
	default: defineComponent({ template: '<div><slot name="trigger" :attrs="{}" /><slot /></div>' }),
}))

vi.mock('@nextcloud/vue/components/NcCheckboxRadioSwitch', () => ({
	default: defineComponent({
		props: ['disabled', 'modelValue', 'value'],
		emits: ['update:modelValue'],
		template: '<label><input type="radio" :checked="modelValue === value" :disabled="disabled" @change="$emit(\'update:modelValue\', value)" /><slot /></label>',
	}),
}))

vi.mock('vue-material-design-icons/HelpCircleOutline.vue', () => ({
	default: defineComponent({ template: '<span />' }),
}))

describe('WhatsApp Business SetupPanel', () => {
	it('cleans up the temporary token session after discovery fails', async () => {
		const cancelInteractiveSetup = vi.fn().mockResolvedValue({ status: 'ok' })
		const gatewayAdminApi = createGatewayAdminApi({
			startInteractiveSetup: vi.fn().mockResolvedValue({
				status: 'ok',
				sessionId: 'session-with-sensitive-token',
			}),
			interactiveSetupStep: vi.fn()
				.mockResolvedValueOnce({ status: 'ok' })
				.mockRejectedValueOnce(new Error('Discovery failed')),
			cancelInteractiveSetup,
		})
		const wrapper = mount(SetupPanel, {
			props: { gatewayId: 'whatsapp', providerId: 'whatsappbusiness', config: {}, canStart: true },
			global: { provide: { [gatewayAdminApiKey as symbol]: gatewayAdminApi } },
		})
		const vm = wrapper.vm as unknown as { bootstrapToken: string, startWizard: () => Promise<void>, wizardSessionId: string }
		vm.bootstrapToken = 'token-not-logged'
		await vm.startWizard()
		expect(cancelInteractiveSetup).toHaveBeenCalledWith('whatsapp', 'session-with-sensitive-token', {
			provider: 'whatsappbusiness',
		})
		expect(vm.wizardSessionId).toBe('')
	})

	const compatible = { name: 'z_otp', language: 'pt_BR', status: 'APPROVED', category: 'AUTHENTICATION', is_selectable: true }
	const incompatible = {
		name: 'a_notification',
		language: 'pt_BR',
		status: 'APPROVED',
		category: 'UTILITY',
		is_selectable: false,
		rejection_codes: ['not_authentication', 'body_parameters', 'unsupported_otp_button'],
	}

	async function mountSelection(templates: object[]) {
		const interactiveSetupStep = vi.fn().mockResolvedValue({ status: 'ok', step: 'complete', result: {} })
		const gatewayAdminApi = createGatewayAdminApi({ startInteractiveSetup: vi.fn(), interactiveSetupStep, cancelInteractiveSetup: vi.fn() })
		const wrapper = mount(SetupPanel, {
			props: { gatewayId: 'whatsapp', providerId: 'whatsappbusiness', config: {}, canStart: true },
			global: { provide: { [gatewayAdminApiKey as symbol]: gatewayAdminApi } },
		})
		await wrapper.setData({ wizardSessionId: 'session', wizardStep: 'template_selection', wizardTemplates: templates })
		return { wrapper, interactiveSetupStep }
	}

	it('orders compatible templates first and explains all incompatibilities', async () => {
		const { wrapper, interactiveSetupStep } = await mountSelection([incompatible, compatible])
		const options = wrapper.findAll('.template-option')
		expect(options[0].text()).toContain('z_otp')
		expect(options[1].text()).toContain('a_notification')
		expect(options[1].find('input').attributes('disabled')).toBeDefined()
		expect(options[1].text()).toContain('Template category must be AUTHENTICATION.')
		expect(options[1].text()).toContain('Template must contain exactly one positional body variable {{1}}.')
		expect(options[1].text()).toContain('Only one Copy Code OTP button at index zero is supported.')
		expect(wrapper.text()).toContain('Authentication templates are approved by Meta')
		await options[0].find('input').setValue(true)
		const button = wrapper.findAll('button').find(b => b.text() === 'Use this template')!
		expect(button.attributes('disabled')).toBeUndefined()
		await button.trigger('click')
		expect(interactiveSetupStep).toHaveBeenCalledWith('whatsapp', 'session', 'finalize', {
			provider: 'whatsappbusiness',
			templateName: 'z_otp',
			templateLanguage: 'pt_BR',
			skipAuthentication: 'false',
		})
	})

	it.each([
		['incompatible', [incompatible], 'a_notification|pt_BR'],
		['empty catalog', [], 'unverified|pt_BR'],
		['missing selection', [compatible], ''],
	])('prevents finalization of %s', async (_name, templates, selection) => {
		const { wrapper, interactiveSetupStep } = await mountSelection(templates)
		await wrapper.setData({ wizardSelectedTemplate: selection })
		const button = wrapper.findAll('button').find(b => b.text() === 'Use this template')!
		expect(button.attributes('disabled')).toBeDefined()
		await button.trigger('click')
		expect(interactiveSetupStep).not.toHaveBeenCalled()
	})

	it('allows explicit transport-only setup even with an empty catalog', async () => {
		const { wrapper, interactiveSetupStep } = await mountSelection([])
		await wrapper.findAll('button').find(b => b.text() === 'Continue without authentication')!.trigger('click')
		expect(interactiveSetupStep).toHaveBeenCalledWith('whatsapp', 'session', 'finalize', {
			provider: 'whatsappbusiness',
			templateName: '',
			templateLanguage: '',
			skipAuthentication: 'true',
		})
	})
})
