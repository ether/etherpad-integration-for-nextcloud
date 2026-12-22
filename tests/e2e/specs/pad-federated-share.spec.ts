/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * Copyright (c) 2026 Jacob Bühler
 */
import { test, expect } from '../fixtures/browser-noise'
import { gotoFilesDir, openPadFromFileList, uniqueName, uniquePadName } from '../fixtures/nextcloud'
import {
	createFederatedShareWithSecondary,
	createPadAtPath,
	deleteShareById,
	deleteViaDav,
	existsViaDav,
	mkcolViaDav,
	padApiPost,
	propfindFileId,
} from '../fixtures/dav'
import { etherpadApiPost, padIdOfPadUrl } from '../fixtures/etherpad'
import { E2E, needsEtherpadApi } from '../fixtures/env'
import { SECONDARY_STATE_FILE } from '../fixtures/auth'

/**
 * A pad in a folder shared from another Nextcloud stays with the server
 * that shares it; the receiving one shows what the file saved.
 *
 * The instance shares with its own second account, as the e2e stack runs
 * one Nextcloud: the app tells a federated share by the class of the
 * storage Nextcloud mounts it with, and this share has it too. Should a
 * version rename that class, the unit tests, which fake the mount, still
 * pass; this one fails. Both sides use one Etherpad here, so the "Edit
 * pad" link and the live read of a public pad, which need a pad server
 * other than the receiving side's, stay untested.
 */
test.describe('pad on a federated share', () => {
	test.describe.configure({ timeout: 150_000 })
	test.skip(E2E.etherpadApi === null, needsEtherpadApi)

	test('shows what the file saved and leaves the pad to the sharing side', async ({ browser, browserNoise }) => {
		test.skip(
			!E2E.hasSecondaryBrowserAccount(),
			'E2E_USER2 / E2E_USER2_PASS / E2E_USER2_APP_PASSWORD not configured; two-user spec skipped.',
		)

		const folder = uniqueName('federated')
		const padName = uniquePadName('federated')
		const savedMarker = 'federated-saved-5d1e9a'
		const asB = { uid: E2E.secondaryUser!, password: E2E.secondaryAppPassword! }
		let shareId = ''
		const userBCtx = await browser.newContext({ storageState: SECONDARY_STATE_FILE })
		browserNoise.watch(userBCtx)
		try {
			await mkcolViaDav(folder)
			const pad = await createPadAtPath(`/${folder}/${padName}`, 'protected')
			await etherpadApiPost('setText', { padID: padIdOfPadUrl(pad.padUrl), text: savedMarker })
			const synced = await padApiPost(`pads/sync/${await propfindFileId(`${folder}/${padName}`)}`)
			expect(synced.status, JSON.stringify(synced.body)).toBe(200)

			const share = await createFederatedShareWithSecondary(folder)
			shareId = share.id
			const fileId = await propfindFileId(`${share.mountPath}/${padName}`, asB)

			const opened = await padApiPost('pads/open-by-id', { fileId: String(fileId) }, asB)
			expect(opened.status, JSON.stringify(opened.body)).toBe(200)
			expect(opened.body, 'no pad to type into and nothing to sync').toMatchObject({
				is_readonly_view: true,
				url: '',
				sync_url: '',
				sync_status_url: '',
			})

			const userB = await userBCtx.newPage()
			await gotoFilesDir(userB, share.mountPath)
			await openPadFromFileList(userB, padName)
			const doc = userB.locator('.epnc-pad-doc').first()
			await expect(doc).toContainText(savedMarker, { timeout: 30_000 })
			await expect(doc.locator('.epnc-pad-doc__toolbar-note')).toHaveText(/another Nextcloud|anderen Nextcloud/)
			await expect(userB.locator('iframe[title="Etherpad"]')).toHaveCount(0)
			await userB.close()

			// 409, not the 403 of a reader: the recipient may write the folder.
			const sync = await padApiPost(`pads/sync/${fileId}`, null, asB)
			expect(sync.status, JSON.stringify(sync.body)).toBe(409)
			const newName = uniquePadName('federated-new')
			const created = await padApiPost('pads', { file: `${share.mountPath}/${newName}`, accessMode: 'protected' }, asB)
			expect(created.status, JSON.stringify(created.body)).toBe(409)
			expect(created.body).toMatchObject({ code: 'on_federated_share' })
			// Refused before the file is made: the owner's folder has none.
			expect(await existsViaDav(`${folder}/${newName}`)).toBe(false)
		} finally {
			if (shareId !== '') {
				await deleteShareById(shareId).catch(() => {})
			}
			await userBCtx.close()
			await deleteViaDav(folder).catch(() => {})
		}
	})
})
