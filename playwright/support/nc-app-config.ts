// SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { APIRequestContext } from '@playwright/test'

function options(adminUser: string, adminPassword: string) {
	return {
		headers: {
			'OCS-APIRequest': 'true',
			Accept: 'application/json',
			Authorization: 'Basic ' + Buffer.from(`${adminUser}:${adminPassword}`).toString('base64'),
		},
		failOnStatusCode: true,
	}
}

function configUrl(key: string): string {
	return `./ocs/v2.php/apps/provisioning_api/api/v1/config/apps/twofactor_gateway/${key}?format=json`
}

/** Returns an empty string when the key is not set. */
export async function getAppConfig(request: APIRequestContext, adminUser: string, adminPassword: string, key: string): Promise<string> {
	const response = await request.get(configUrl(key), options(adminUser, adminPassword))
	const body = await response.json() as { ocs: { data: { data: string } } }
	return body.ocs.data.data
}

export async function setAppConfig(request: APIRequestContext, adminUser: string, adminPassword: string, key: string, value: string): Promise<void> {
	await request.post(configUrl(key), { ...options(adminUser, adminPassword), form: { value } })
}

export async function deleteAppConfig(request: APIRequestContext, adminUser: string, adminPassword: string, key: string): Promise<void> {
	await request.delete(configUrl(key), options(adminUser, adminPassword))
}
