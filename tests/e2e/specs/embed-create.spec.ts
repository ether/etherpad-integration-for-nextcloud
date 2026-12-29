/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * Copyright (c) 2026 Jacob Bühler
 */

import type { Page } from '@playwright/test'
import { test, expect } from '../fixtures/browser-noise'
import { E2E } from '../fixtures/env'
import { gotoFiles, uniqueName, uniquePadName } from '../fixtures/nextcloud'
import { deleteViaDav, existsViaDav, mkcolViaDav, propfindFileId } from '../fixtures/dav'

/** What the launcher tells the page that frames it. */
const toldTheHost = (page: Page, src: string): Promise<Record<string, unknown>> => page.evaluate((url) => new Promise((resolve) => {
	window.addEventListener('message', (event) => {
		if (String(event.data?.type).startsWith('epnc:create-')) {
			resolve(event.data)
		}
	})
	setTimeout(() => resolve({ type: 'no answer' }), 30_000)
	const frame = document.createElement('iframe')
	frame.src = url
	document.body.append(frame)
}), src)

test.describe('embed create', () => {
	const folder = uniqueName('embed-create')
	let launcher = ''

	test.beforeAll(async () => {
		await mkcolViaDav(folder)
		launcher = `${E2E.baseURL}/apps/etherpad_nextcloud/embed/create-by-parent/${await propfindFileId(folder)}`
	})

	test.afterAll(async () => {
		await deleteViaDav(folder).catch(() => {})
	})

	test('creates nothing from a link opened on its own', async ({ page }) => {
		const padName = uniquePadName('embed-create-link')
		const creates: string[] = []
		page.on('request', (request) => {
			if (request.method() === 'POST' && request.url().includes('create-by-parent')) {
				creates.push(request.url())
			}
		})

		await page.goto(`${launcher}?name=${encodeURIComponent(padName)}&accessMode=protected`)

		const refusal = await page.locator('#etherpad-nextcloud-embed-create').getAttribute('data-l10n-not-embedded')
		await expect(page.locator('[data-epnc-embed-create-error-message]')).toHaveText(String(refusal))
		expect(creates).toEqual([])
		expect(await existsViaDav(`${folder}/${padName}`)).toBe(false)
	})

	/** The control: without it the test above would pass for a page that never creates. */
	test('creates inside an iframe', async ({ page }) => {
		const padName = uniquePadName('embed-create-framed')
		await gotoFiles(page)

		const told = await toldTheHost(page, `${launcher}?name=${encodeURIComponent(padName)}&accessMode=protected`)

		expect(told.type).toBe('epnc:create-succeeded')
		expect(await existsViaDav(`${folder}/${padName}`)).toBe(true)
		// The frame goes on to the page that opens the pad.
		const pad = page.frameLocator('iframe[src*="create-by-parent"]').locator('[data-epnc-embed-iframe]')
		await expect(pad).toHaveAttribute('src', /\/p\//)
		await expect(pad).toHaveAttribute('referrerpolicy', 'no-referrer')
	})

	test('tells the page around it that the folder is gone', async ({ page }) => {
		const gone = uniqueName('embed-create-gone')
		await mkcolViaDav(gone)
		const goneId = await propfindFileId(gone)
		await deleteViaDav(gone)
		await gotoFiles(page)

		const told = await toldTheHost(page, `${E2E.baseURL}/apps/etherpad_nextcloud/embed/create-by-parent/${goneId}?name=Notes&accessMode=protected`)

		expect(told).toMatchObject({ type: 'epnc:create-failed', status: 404 })
		// Shown in the frame too, as an alert: getByRole() finds nothing hidden.
		await expect(page.frameLocator('iframe[src*="create-by-parent"]').getByRole('alert')).toHaveText(String(told.message))
	})
})
