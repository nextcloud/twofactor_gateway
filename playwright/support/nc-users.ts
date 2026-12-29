// SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { APIRequestContext } from '@playwright/test'

function headers(adminUser: string, adminPassword: string): Record<string, string> {
	return {
		'OCS-APIRequest': 'true',
		Accept: 'application/json',
		Authorization: 'Basic ' + Buffer.from(`${adminUser}:${adminPassword}`).toString('base64'),
	}
}

export async function createUser(
	request: APIRequestContext,
	adminUser: string,
	adminPassword: string,
	user: { userid: string, password: string, displayName: string, language: string },
): Promise<void> {
	await request.post('./ocs/v2.php/cloud/users?format=json', {
		headers: headers(adminUser, adminPassword),
		form: user,
		failOnStatusCode: true,
	})
}

/** Does not throw if the user does not exist. */
export async function deleteUser(
	request: APIRequestContext,
	adminUser: string,
	adminPassword: string,
	userId: string,
): Promise<void> {
	await request.delete(`./ocs/v2.php/cloud/users/${encodeURIComponent(userId)}?format=json`, {
		headers: headers(adminUser, adminPassword),
		failOnStatusCode: false,
	})
}
