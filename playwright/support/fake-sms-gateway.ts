// SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { AddressInfo } from 'node:net'

import { createServer } from 'node:http'

export interface FakeSmsGateway {
	/** URL to configure in the PlaySMS provider */
	url: string
	/** Code carried by the last message that the gateway received */
	lastCode(): string
	stop(): Promise<void>
}

/**
 * Start a local server that accepts messages as PlaySMS does and
 * delivers nothing, so no account or credential is needed.
 *
 * When Nextcloud runs in a container, set FAKE_GATEWAY_HOST to the name that
 * the container uses to reach this machine, such as host.docker.internal.
 */
export async function startFakeSmsGateway(): Promise<FakeSmsGateway> {
	const host = process.env.FAKE_GATEWAY_HOST
	let code = ''

	const server = createServer((request, response) => {
		const message = new URL(request.url ?? '/', 'http://localhost').searchParams.get('msg') ?? ''
		code = message.match(/\d{6}/)?.[0] ?? ''
		response.writeHead(200, { 'Content-Type': 'application/json' })
		response.end(JSON.stringify({ status: 'OK' }))
	})
	await new Promise<void>((resolve, reject) => {
		server.once('error', reject)
		server.listen(0, host ? '0.0.0.0' : '127.0.0.1', resolve)
	})

	return {
		url: `http://${host ?? '127.0.0.1'}:${(server.address() as AddressInfo).port}`,
		lastCode: () => code,
		stop: () => new Promise((resolve) => {
			server.close(() => resolve())
			server.closeAllConnections()
		}),
	}
}
