// SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { defineComponent } from 'vue'
import GatewaySettings from '../../views/GatewaySettings.vue'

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

vi.mock('@nextcloud/axios', () => ({
	default: {
		get: vi.fn(),
		post: vi.fn(),
	},
}))

vi.mock('@nextcloud/router', () => ({
	generateOcsUrl: (url: string, params: Record<string, string> = {}) => Object.entries(params).reduce(
		(acc, [key, value]) => acc.replace(`{${key}}`, value),
		url,
	),
}))

vi.mock('dompurify', () => ({
	default: { sanitize: (value: string) => value },
}))

vi.mock('@nextcloud/vue/components/NcButton', () => ({
	default: defineComponent({
		emits: ['click'],
		template: '<button type="button" @click="$emit(\'click\', $event)"><slot /></button>',
	}),
}))

vi.mock('@nextcloud/vue/components/NcLoadingIcon', () => ({
	default: defineComponent({ template: '<div class="nc-loading-icon" />' }),
}))

vi.mock('@nextcloud/vue/components/NcTextField', () => ({
	default: defineComponent({
		props: ['modelValue', 'error', 'helperText'],
		emits: ['update:modelValue'],
		template: '<div><input type="text" :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)"><span v-if="error">{{ helperText }}</span></div>',
	}),
}))

const makeProps = () => ({
	gatewayName: 'signal',
	displayName: 'Signal',
	instructions: 'Install Signal first',
})

describe('GatewaySettings verification', () => {
	it.each([
		{ step: 'start', state: 0, message: 'Invalid gateway', button: 'Verify', identifier: '0123456789' },
		{ step: 'finish', state: 2, message: 'Wrong code', button: 'Confirm', identifier: '000000' },
	])('displays the server error when $step fails', async ({ step, state, message, button, identifier }) => {
		const axios = (await import('@nextcloud/axios')).default
		vi.mocked(axios.get).mockResolvedValueOnce({ data: { state, phoneNumber: state === 2 ? '+33' : null } })
		vi.mocked(axios.post).mockRejectedValueOnce({ response: { data: { message } } })

		const wrapper = mount(GatewaySettings, { props: makeProps() })
		await flushPromises()
		if (state === 0) {
			await wrapper.get('button').trigger('click')
		}
		await wrapper.get('input[type="text"]').setValue(identifier)
		expect(wrapper.get('button').text()).toContain(button)
		await wrapper.get('button').trigger('click')
		await flushPromises()

		expect(axios.post).toHaveBeenLastCalledWith(
			'/apps/twofactor_gateway/settings/signal/verification/' + step,
			step === 'start' ? { identifier } : { verificationCode: identifier },
		)
		expect(wrapper.text()).toContain(message)
		expect(wrapper.find('input[type="text"]').exists()).toBe(true)
		wrapper.unmount()
	})

	it('shows the confirmation step after a successful start', async () => {
		const axios = (await import('@nextcloud/axios')).default
		vi.mocked(axios.get).mockResolvedValueOnce({ data: { state: 0, phoneNumber: null } })
		vi.mocked(axios.post).mockResolvedValueOnce({ data: { phoneNumber: '+33' } })
		const wrapper = mount(GatewaySettings, { props: makeProps() })
		await flushPromises()
		await wrapper.get('button').trigger('click')
		await wrapper.get('input[type="text"]').setValue('0123456789')
		await wrapper.get('button').trigger('click')
		await flushPromises()
		expect(wrapper.text()).toContain('+33')
		expect(wrapper.get('button').text()).toContain('Confirm')
		wrapper.unmount()
	})

	it('shows the enabled state after a successful confirmation', async () => {
		const axios = (await import('@nextcloud/axios')).default
		vi.mocked(axios.get).mockResolvedValueOnce({ data: { state: 2, phoneNumber: '+33' } })
		vi.mocked(axios.post).mockResolvedValueOnce({ data: {} })
		const wrapper = mount(GatewaySettings, { props: makeProps() })
		await flushPromises()
		await wrapper.get('input[type="text"]').setValue('123456')
		await wrapper.get('button').trigger('click')
		await flushPromises()
		expect(wrapper.text()).toContain('Your account was successfully configured')
		expect(wrapper.get('button').text()).toContain('Disable')
		wrapper.unmount()
	})
})
