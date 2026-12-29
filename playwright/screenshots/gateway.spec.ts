/*!
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Regenerates screenshots/settings.png and screenshots/challenge.png.
 *
 * Usage: npm run screenshots:refresh
 *
 * Environment variables:
 * - PLAYWRIGHT_BASE_URL: Nextcloud URL, defaults to https://localhost
 * - NEXTCLOUD_ADMIN_USER / NEXTCLOUD_ADMIN_PASSWORD: administrator that
 *   configures the gateway, defaults to admin/admin
 * - FAKE_GATEWAY_HOST: see playwright/support/fake-sms-gateway.ts
 * - SCREENSHOTS_ALLOW_REMOTE_TARGET=1: allow a target that is not a local
 *   instance (see playwright/screenshots.config.ts)
 *
 * The app must be enabled, without any gateway configured, and Nextcloud must
 * allow requests to local servers (allow_local_remote_servers). The gateways
 * and the user created here are deleted at the end.
 *
 * The page font is pinned to the Noto Sans files shipped by Nextcloud, so the
 * images do not depend on the fonts of the machine running the browser.
 */

import type { Locator, Page } from '@playwright/test'
import type { FakeSmsGateway } from '../support/fake-sms-gateway'

import { expect, test } from '@playwright/test'
import { randomBytes } from 'node:crypto'
import path from 'node:path'
import { startFakeSmsGateway } from '../support/fake-sms-gateway'
import {
	confirmGatewayVerification,
	createGatewayInstance,
	deleteGatewayInstance,
	listGatewayInstances,
	startGatewayVerification,
	updateGatewayInstance,
} from '../support/gateway-api'
import { deleteAppConfig, getAppConfig, setAppConfig } from '../support/nc-app-config'
import { login } from '../support/nc-login'
import { createUser, deleteUser } from '../support/nc-users'

const adminUser = process.env.NEXTCLOUD_ADMIN_USER ?? 'admin'
const adminPassword = process.env.NEXTCLOUD_ADMIN_PASSWORD ?? 'admin'

const user = {
	userid: 'twofactor-gateway-screenshots',
	password: randomBytes(16).toString('hex'),
	displayName: 'Alice',
	language: 'en',
}
// A number reserved for fiction, and a code that does not change between runs.
const userNumber = '+14155550123'
const shownCode = '123456'

// The provider of the SMS gateway is not a field of the instance, but a setting of the app.
const smsProviderKey = 'sms_provider_name'
const smsConfig = {
	url: 'https://playsms.example.com',
	user: 'nextcloud',
	password: 'example',
}
// Shown in the settings. Nothing is sent to them.
const gateways: { id: string, label: string, config: Record<string, string> }[] = [
	{ id: 'sms', label: 'SMS', config: smsConfig },
	{ id: 'telegram', label: 'Telegram', config: { provider: 'telegram_bot', token: '123456:example' } },
]

let fakeGateway: FakeSmsGateway | undefined
const instanceIds = new Map<string, string>()
let smsProviderChanged = false

test.beforeAll(async ({ request }) => {
	if (await getAppConfig(request, adminUser, adminPassword, smsProviderKey) !== '') {
		throw new Error('An SMS provider is already configured on the target instance. Use a disposable instance to generate the screenshots.')
	}
	for (const { id } of gateways) {
		if ((await listGatewayInstances(request, adminUser, adminPassword, id)).length > 0) {
			throw new Error(`The gateway "${id}" is already configured on the target instance. Use a disposable instance to generate the screenshots.`)
		}
	}
	// Left behind when an earlier run was interrupted.
	await deleteUser(request, adminUser, adminPassword, user.userid)

	await setAppConfig(request, adminUser, adminPassword, smsProviderKey, 'playsms')
	smsProviderChanged = true
	fakeGateway = await startFakeSmsGateway()
	for (const { id, label, config } of gateways) {
		const instance = await createGatewayInstance(request, adminUser, adminPassword, id, label, config)
		instanceIds.set(id, instance.id)
	}
	await createUser(request, adminUser, adminPassword, user)
})

test.afterAll(async ({ request }) => {
	await deleteUser(request, adminUser, adminPassword, user.userid)
	for (const [id, instanceId] of instanceIds) {
		await deleteGatewayInstance(request, adminUser, adminPassword, id, instanceId, true)
	}
	if (smsProviderChanged) {
		await deleteAppConfig(request, adminUser, adminPassword, smsProviderKey)
	}
	await fakeGateway?.stop()
})

async function takeScreenshot(page: Page, name: string, target: Page | Locator = page): Promise<void> {
	const fontUrl = (file: string) => new URL(`core/fonts/${file}`, test.info().project.use.baseURL!.replace(/\/*$/, '/')).href
	await page.addStyleTag({
		content: `
			@font-face { font-family: 'Noto Sans'; font-weight: 400; src: url('${fontUrl('NotoSans-Regular-latin.woff2')}') format('woff2'); }
			@font-face { font-family: 'Noto Sans'; font-weight: 700; src: url('${fontUrl('NotoSans-Bold-latin.woff2')}') format('woff2'); }
			* { --font-face: 'Noto Sans', sans-serif !important; }
			/* The login pages do not use the variable */
			body, input { font-family: 'Noto Sans', sans-serif !important; }
		`,
	})
	await page.evaluate(() => Promise.all([
		document.fonts.load('400 16px "Noto Sans"'),
		document.fonts.load('700 16px "Noto Sans"'),
	]))
	await page.waitForFunction(() => Array.from(document.images).every((image) => image.complete))
	await page.evaluate(() => document.fonts.ready)
	await page.mouse.move(0, 0)
	await target.screenshot({
		path: path.resolve(process.cwd(), 'screenshots', name),
		animations: 'disabled',
		caret: 'hide',
		// The button of the navigation floats over the content
		style: '.app-navigation-toggle-wrapper { visibility: hidden; }',
	})
}

test('settings screenshot', async ({ page }) => {
	await page.setViewportSize({ width: 1100, height: 900 })
	await login(page.request, adminUser, adminPassword)
	await page.goto('./settings/admin/security')

	const settings = page.locator('#twofactor-gateway-admin')
	await expect(settings.locator('.gateway-instance-card')).toHaveCount(gateways.length)
	await expect(settings.getByText('Configured', { exact: true })).toHaveCount(gateways.length)
	// The creation date changes on every run
	await settings.getByText(/^\s*Created:/).evaluateAll((elements) => elements.forEach((element) => {
		element.textContent = 'Created: Jan 1, 2026'
	}))
	await takeScreenshot(page, 'settings.png', settings)
})

test('challenge screenshot', async ({ page, request }) => {
	// From here on the codes are needed, so send them to the fake gateway
	await updateGatewayInstance(request, adminUser, adminPassword, 'sms', instanceIds.get('sms')!, 'SMS', {
		...smsConfig,
		url: fakeGateway!.url,
	})
	await startGatewayVerification(page.request, user.userid, user.password, 'sms', userNumber)
	await confirmGatewayVerification(page.request, user.userid, user.password, 'sms', fakeGateway!.lastCode())
	await page.context().clearCookies()

	await page.setViewportSize({ width: 640, height: 560 })
	await page.goto('./login')
	await page.getByRole('textbox', { name: 'Account name or email' }).fill(user.userid)
	await page.getByRole('textbox', { name: 'Password' }).fill(user.password)
	await page.getByRole('button', { name: 'Log in', exact: true }).click()
	await expect(page).toHaveURL(/\/login\/challenge\/gateway_sms/)
	await expect(page.getByRole('heading', { name: 'Message gateway verification' })).toBeVisible()
	await expect(page.getByText('An access code has been sent to')).toBeVisible()
	await page.getByPlaceholder('Authentication code').fill(shownCode)
	await takeScreenshot(page, 'challenge.png')
})
