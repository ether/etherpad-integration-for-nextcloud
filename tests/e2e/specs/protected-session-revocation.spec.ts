/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * Copyright (c) 2026 Jacob Bühler
 */
import { createHash } from 'node:crypto'
import { type BrowserContext } from '@playwright/test'
import { test, expect } from '../fixtures/browser-noise'
import {
	closeViewer,
	expectEtherpadViewerMounted,
	gotoFiles,
	openPadFromFileList,
	readEtherpadUrlFromViewer,
	uniqueName,
	uniquePadName,
} from '../fixtures/nextcloud'
import {
	createPadAtPath,
	deleteViaDav,
	padApiPost,
	propfindFileId,
} from '../fixtures/dav'
import { createAccount, deleteAccount, disableAccount, enableAccount } from '../fixtures/admin-api'
import { revocationJobsFallDue } from '../fixtures/background-jobs'
import { authorIdForUid, etherpadApiPost, groupIdOfPadUrl, liveSessionCount } from '../fixtures/etherpad'
import { E2E, needsEtherpadApi } from '../fixtures/env'
import { loginAs, logout } from '../fixtures/auth'

/**
 * An Etherpad session is a bearer token with its own lifetime, on its own
 * host. A Nextcloud logout does not reach it, so the app takes it away
 * itself — and whether it did is a question only the pad server can
 * answer. The unit tests pin which call is made; this asks Etherpad
 * whether the access is actually gone.
 *
 * The logout test ends at the pad URL rather than at a session count,
 * because the count is the mechanism and the URL is the claim: someone who
 * knows the address of a pad they may no longer open must not get in.
 *
 * `#permissionDenied` is Etherpad's own marker for a refused pad. It is
 * shown on `accessStatus: 'deny'` from the socket handshake, which is
 * where a group pad without a valid session lands.
 */
test.describe('protected pad session revocation', () => {
	// A form login, an Etherpad mount and the create flow, which is
	// several UI steps on its own.
	test.describe.configure({ timeout: 120_000 })

	const expectDeniedAt = async (context: BrowserContext, padUrl: string): Promise<void> => {
		const page = await context.newPage()
		try {
			await page.goto(padUrl)
			await expect(
				page.locator('#permissionDenied'),
				`Etherpad still let ${padUrl} be opened`,
			).toBeVisible({ timeout: 30_000 })
		} finally {
			await page.close()
		}
	}

	/**
	 * The same check in the other direction, run before the logout.
	 *
	 * `#permissionDenied` is in Etherpad's markup on every pad page and is
	 * only shown when the handshake is refused, so asserting that it is
	 * visible would also pass against a pad server that refuses everyone,
	 * or a stack where the pad never loaded at all. Asserting first that
	 * this same context reaches an editable pad rules both out — and it
	 * pins the premise the test rests on: the access was there to lose.
	 */
	const expectReachableAt = async (context: BrowserContext, padUrl: string): Promise<void> => {
		const page = await context.newPage()
		try {
			await page.goto(padUrl)
			await expect(
				page.locator('#editorcontainer .ace_outer, iframe[name="ace_outer"]').first(),
				`Etherpad did not open ${padUrl}`,
			).toBeVisible({ timeout: 30_000 })
			await expect(page.locator('#permissionDenied')).toBeHidden()
		} finally {
			await page.close()
		}
	}

	/**
	 * On its own login, not the stored one every other spec shares.
	 * Logging out ends the Nextcloud session behind whatever cookie the
	 * browser is carrying, and the setup project mints that cookie once for
	 * the whole run — so logging out of it would leave every spec after
	 * this one unauthenticated. Costs one form login; buys a suite that
	 * does not depend on file order.
	 */
	test('logging out of Nextcloud closes the pad the browser still has a cookie for', async ({ browser, browserNoise }) => {
		test.skip(E2E.etherpadApi === null, needsEtherpadApi)

		const padName = uniquePadName('revoke-logout')
		// Explicitly empty, not merely "new": a context created inside a test
		// picks up the project's stored session, and the login form would
		// then never be reached — the request would land on the dashboard
		// already signed in.
		const context = await browser.newContext({ storageState: { cookies: [], origins: [] } })
		browserNoise.watch(context)
		const page = await context.newPage()
		try {
			await loginAs(page, E2E.user, E2E.password)
			await createPadAtPath(`/${padName}`, 'protected')

			// Through the UI, not the API: the session is minted when the pad
			// is opened, and the cookie has to end up in this browser for the
			// last assertion to mean anything.
			await gotoFiles(page)
			await openPadFromFileList(page, padName)
			await expectEtherpadViewerMounted(page)
			const padUrl = await readEtherpadUrlFromViewer(page)
			await closeViewer(page)

			const groupId = groupIdOfPadUrl(padUrl)
			const authorId = await authorIdForUid(E2E.user)
			expect(
				await liveSessionCount(groupId, authorId),
				'opening a protected pad should have issued a session',
			).toBeGreaterThan(0)

			await expectReachableAt(context, padUrl)

			await logout(page)

			await expect.poll(
				() => liveSessionCount(groupId, authorId),
				{ timeout: 30_000, message: 'logout should have revoked the sessions for this pad' },
			).toBe(0)

			// The cookie outlives the logout — a listener has no response to
			// clear it with, and the app says so. Asserting it is still here
			// is what makes the next line about revocation rather than about
			// a browser that happens to have forgotten something.
			//
			// It also settles what the unit tests cannot: they hand the
			// revoker its carried ids directly, so nothing there shows the
			// cookie actually reaching Nextcloud. This one is set for the
			// parent domain of both hosts, and the logout is a same-site
			// top-level GET — so a cookie still present here is a cookie the
			// logout request carried.
			const cookies = await context.cookies(padUrl)
			expect(
				cookies.some((cookie) => cookie.name === 'sessionID'),
				'the Etherpad cookie is expected to survive the logout',
			).toBe(true)

			await expectDeniedAt(context, padUrl)
		} finally {
			await context.close()
			await deleteViaDav(padName).catch(() => {})
		}
	})

	/**
	 * Etherpad is asked, not the browser: like a logout, a disable leaves the
	 * cookie in place. Through the API rather than a login: the open mints
	 * the session, and the claim is about what Etherpad still holds for the
	 * account. The disable answers once its listener has run, so the
	 * sessions are gone by then, not later by a job.
	 */
	test('disabling an account takes its Etherpad sessions', async () => {
		test.skip(E2E.etherpadApi === null, needsEtherpadApi)

		const account = await createAccount(uniqueName('revoke-disabled'))
		try {
			const name = uniquePadName('revoke-disabled')
			const pad = await createPadAtPath(`/${name}`, 'protected', account)
			const opened = await padApiPost('pads/open-by-id', { fileId: String(await propfindFileId(name, account)) }, account)
			expect(opened.status, JSON.stringify(opened.body)).toBe(200)
			const groupId = groupIdOfPadUrl(pad.padUrl)
			const authorId = await authorIdForUid(account.uid)
			expect(
				await liveSessionCount(groupId, authorId),
				'opening a protected pad should have issued a session',
			).toBeGreaterThan(0)

			await disableAccount(account.uid)

			expect(
				await liveSessionCount(groupId, authorId),
				'disabling the account should have revoked its sessions in the request',
			).toBe(0)
		} finally {
			await deleteAccount(account.uid)
		}
	})

	/** The account's live sessions in the group, each by a digest of its id: the id is the credential. */
	const liveSessionRefs = async (groupId: string, authorId: string): Promise<string[]> => {
		const sessions = await etherpadApiPost<Record<string, { authorID: string, validUntil: number } | null>>('listSessionsOfGroup', { groupID: groupId })
		const now = Math.floor(Date.now() / 1000)
		return Object.entries(sessions ?? {})
			.filter(([, info]) => info !== null && info.authorID === authorId && info.validUntil > now)
			.map(([id]) => createHash('sha256').update(id).digest('hex').slice(0, 12))
			.sort()
	}

	/**
	 * More sessions than a request takes, 25 at most: a background job
	 * takes the rest. It takes those issued by the second the disable's
	 * revoke began, and no later one: the account enabled again keeps the
	 * session of its next open.
	 */
	test('a background job takes what a disable leaves, and not a later session', async () => {
		test.skip(E2E.etherpadApi === null, needsEtherpadApi)
		test.skip(!E2E.throwawayStack, 'It runs whatever jobs the instance has waiting.')
		// Nightly runs keep the jobs' real delays (E2E.realJobWait).
		test.setTimeout((E2E.realJobWait ? 15 : 7) * 60_000)

		const account = await createAccount(uniqueName('revoke-rest'))
		try {
			const name = uniquePadName('revoke-rest')
			const pad = await createPadAtPath(`/${name}`, 'protected', account)
			const fileId = String(await propfindFileId(name, account))
			// Each open of an account makes a session of its own.
			const open = async (): Promise<void> => {
				const opened = await padApiPost('pads/open-by-id', { fileId }, account)
				expect(opened.status, JSON.stringify(opened.body)).toBe(200)
			}
			for (let opens = 0; opens < 30; opens++) {
				await open()
			}
			const groupId = groupIdOfPadUrl(pad.padUrl)
			const authorId = await authorIdForUid(account.uid)
			expect(
				(await liveSessionRefs(groupId, authorId)).length,
				'each open should have issued a session of its own',
			).toBeGreaterThanOrEqual(30)

			await disableAccount(account.uid)
			const left = await liveSessionRefs(groupId, authorId)
			expect(left.length, 'the request should have left the job some').toBeGreaterThan(0)

			// Past the second the revoke began: a session issued in it is the revoke's.
			await new Promise((resolve) => setTimeout(resolve, 1_100))
			await enableAccount(account.uid)
			await open()
			const later = (await liveSessionRefs(groupId, authorId)).filter((ref) => !left.includes(ref))
			expect(later, 'the open after the disable should have issued a session').toHaveLength(1)

			await expect.poll(async () => {
				revocationJobsFallDue()
				// Each HTTP cron call runs at most one job; a burst advances the queue.
				for (let request = 0; request < 25; request++) {
					const cron = await fetch(`${E2E.baseURL}/cron.php`)
					expect(cron.status, 'cron.php should answer').toBe(200)
					expect((await cron.json() as { status?: string }).status, 'cron.php should run without an error').toBe('success')
				}
				return (await liveSessionRefs(groupId, authorId)).length
			}, { message: 'the job should take the sessions the disable left', timeout: (E2E.realJobWait ? 12 : 5) * 60_000, intervals: [1_000] }).toBeLessThanOrEqual(1)
			expect(await liveSessionRefs(groupId, authorId), 'the session of the open after the disable should stay').toEqual(later)
		} finally {
			await deleteAccount(account.uid)
		}
	})
})
