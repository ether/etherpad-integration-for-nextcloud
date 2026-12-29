/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * Copyright (c) 2026 Jacob Bühler
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushAsyncWork } from './flush.js'
import { FILE_CHANGED, LOCKED, LOST_RACE, MISSING_BINDING, MISSING_FRONTMATTER, UNANSWERED_TEXT, UNREACHABLE } from './answers.js'
import { brokenBody, errorResponse, jsonResponse, pageResponse } from './responses.js'

// The page's sentences for an answer without one of its own, for a throttle
// and for a page missing what it needs: its visitors read them, so they come
// from the page.
const REQUEST_FAILED = 'Anfrage fehlgeschlagen.'
const INITIALIZE_FAILED = 'Initialisieren fehlgeschlagen.'
const RECOVERY_FAILED = 'Wiederherstellen fehlgeschlagen.'
const INCOMPLETE_CONFIG = 'Einbettung unvollständig.'
const TOO_MANY = 'Zu viele Anfragen.'
const CONTENT_ERROR = 'Inhalt nicht geladen.'
const NO_URL = 'Keine Adresse für das Pad.'
const LOGGED_OUT = 'Sitzung abgelaufen.'
const STALE_TOKEN = 'Seite neu laden.'
const RELOAD = 'Neu laden'

// A successful open starts an interval and registers document and window
// listeners that nothing here can stop again. `sync` answers as the real one
// does with no pad to write.
vi.mock('../../src/lib/pad-sync.js', () => ({
	createPadSync: () => ({
		configure: vi.fn(),
		start: vi.fn(),
		stop: vi.fn(),
		sync: vi.fn(async () => ({ status: 'disabled' })),
		fireAndForget: vi.fn(),
		installLifecycleHandlers: vi.fn(),
		removeLifecycleHandlers: vi.fn(),
	}),
}))

vi.mock('../../src/lib/pad-content.js', () => ({
	loadPadContent: vi.fn(async () => ({ html: '', isEmpty: true })),
}))

const { loadPadContent } = await import('../../src/lib/pad-content.js')

const setupEmbedDom = () => {
	document.body.innerHTML = `
		<div id="etherpad-nextcloud-embed"
			data-file-id="42"
			data-open-by-id-url="/api/open-by-id"
			data-initialize-by-id-url-template="/api/init/__FILE_ID__"
			data-recover-url-template="/api/recover/__FILE_ID__"
			data-find-original-url-template="/api/find-original/__FILE_ID__"
			data-request-token="csrf"
			data-trusted-origins="https://host.example"
			data-l10n-request-failed="${REQUEST_FAILED}"
			data-l10n-initialize-failed="${INITIALIZE_FAILED}"
			data-l10n-recovery-failed="${RECOVERY_FAILED}"
			data-l10n-incomplete-config="${INCOMPLETE_CONFIG}"
			data-l10n-too-many="${TOO_MANY}"
			data-l10n-logged-out="${LOGGED_OUT}"
			data-l10n-stale-token="${STALE_TOKEN}"
			data-l10n-reload="${RELOAD}"
			data-l10n-content-error="${CONTENT_ERROR}"
			data-l10n-content-no-url="${NO_URL}">
			<div data-epnc-embed-loading>loading</div>
			<div data-epnc-embed-error hidden>
				<p data-epnc-embed-error-message></p>
				<div data-epnc-embed-error-actions></div>
			</div>
			<div data-epnc-embed-recovery hidden>
				<p data-epnc-embed-recovery-message></p>
				<p data-epnc-embed-recovery-body></p>
				<div data-epnc-embed-recovery-actions></div>
			</div>
			<iframe data-epnc-embed-iframe hidden></iframe>
		</div>
	`
}

const root = () => document.getElementById('etherpad-nextcloud-embed')
const errorMessage = () => document.querySelector('[data-epnc-embed-error-message]').textContent
const errorActions = () => document.querySelector('[data-epnc-embed-error-actions]')

const recoveryMessage = () => document.querySelector('[data-epnc-embed-recovery-message]').textContent
const recoveryBody = () => document.querySelector('[data-epnc-embed-recovery-body]').textContent
const recoveryActions = () => document.querySelector('[data-epnc-embed-recovery-actions]')
const iframe = () => document.querySelector('[data-epnc-embed-iframe]')

const PAD = { url: 'https://pad.example.test/p/abc' }

/** A request that answers only when told to, and fails on an abort as fetch does. */
const slowWrite = (answer) => {
	const write = { settle: null }
	write.fetch = (url, init) => new Promise((resolve, reject) => {
		init.signal.addEventListener('abort', () => reject(new DOMException('aborted', 'AbortError')))
		write.settle = () => resolve(jsonResponse(answer))
	})
	return write
}

const isHidden = (selector) => {
	const el = document.querySelector(selector)
	return el === null || el.hidden === true
}

const importEmbed = async () => {
	vi.resetModules()
	await import('../../src/embed-main.js')
}

beforeEach(() => {
	setupEmbedDom()
	window.OC = { requestToken: 'csrf' }
	globalThis.fetch = vi.fn()
	loadPadContent.mockReset()
	loadPadContent.mockResolvedValue({ html: '', isEmpty: true })
})

afterEach(() => {
	// happy-dom tries to fetch the iframe.src on disconnect, which throws
	// AbortError noise into the test output. Strip the src first.
	const frame = document.querySelector('[data-epnc-embed-iframe]')
	if (frame) frame.removeAttribute('src')
	document.body.innerHTML = ''
	delete window.OC
	delete globalThis.fetch
})

describe('embed-main', () => {
	it('renders the iframe with the returned pad URL on a clean open', async () => {
		// One slash: the frame gets the address as checked, not as sent.
		fetch.mockResolvedValueOnce(jsonResponse({
			url: 'https:/pad.example.test/p/abc',
			sync_url: '/api/sync/42',
			sync_interval_seconds: 60,
		}))

		await importEmbed()
		await flushAsyncWork()

		expect(fetch).toHaveBeenCalledOnce()
		expect(fetch.mock.calls[0][0]).toBe('/api/open-by-id')
		// Not `src`, which hands back a corrected address either way.
		expect(iframe().getAttribute('src')).toBe('https://pad.example.test/p/abc')
		// Error and recovery panels stay hidden.
		expect(isHidden('[data-epnc-embed-error]')).toBe(true)
		expect(isHidden('[data-epnc-embed-recovery]')).toBe(true)
	})

	it('renders the external pad view when is_external is set', async () => {
		fetch.mockResolvedValueOnce(jsonResponse({
			url: 'https://pad.remote.test/p/foreign',
			is_external: true,
			content_url: '/api/content/42',
		}))
		loadPadContent.mockResolvedValueOnce({ html: '<p>remote body</p>', isEmpty: false })

		await importEmbed()
		await flushAsyncWork()

		// Iframe stays hidden — external pads render our own view instead.
		expect(iframe().hidden).toBe(true)
		expect(loadPadContent).toHaveBeenCalledWith('/api/content/42', { fallbackMessage: CONTENT_ERROR })
		expect(document.body.textContent).toContain('remote body')
		// The "Edit pad" link points at the remote URL.
		const link = document.querySelector('a.epnc-pad-doc__link')
		expect(link).not.toBeNull()
		expect(link.href).toContain('https://pad.remote.test/p/foreign')
		expect(link.target).toBe('_blank')
	})

	it('renders the read-only view for a share without write permission', async () => {
		fetch.mockResolvedValueOnce(jsonResponse({
			url: '',
			is_readonly_view: true,
			content_url: '/api/content/42',
			sync_url: '',
		}))
		loadPadContent.mockResolvedValueOnce({ html: '<p>shared body</p>', isEmpty: false, fromFile: false, notice: '' })

		await importEmbed()
		await flushAsyncWork()

		// Accepted at all: the payload carries no url, which the open used
		// to reject outright and answer with the error card.
		expect(document.body.textContent).toContain('shared body')
		expect(iframe().hidden).toBe(true)
		// Nothing to click through to: the pad the link would point at is
		// the one being withheld.
		expect(document.querySelector('a.epnc-pad-doc__link')).toBeNull()
		expect(document.querySelector('button.epnc-pad-doc__refresh').hidden).toBe(false)
		expect(document.querySelector('.epnc-pad-doc__toolbar-note').hidden).toBe(true)
	})

	/**
	 * Available whatever the state, not only after a failure — the view
	 * shows the pad as of the last fetch, and an embed has no reload of
	 * its own the reader can reach.
	 */
	it('refreshes on demand without re-running the open', async () => {
		fetch.mockResolvedValueOnce(jsonResponse({ url: '', is_readonly_view: true, content_url: '/api/content/42', sync_url: '' }))
		loadPadContent.mockResolvedValueOnce({ html: '<p>first</p>', isEmpty: false })

		await importEmbed()
		await flushAsyncWork()
		expect(document.body.textContent).toContain('first')

		const refresh = document.querySelector('button.epnc-pad-doc__refresh')
		expect(refresh).not.toBeNull()
		expect(refresh.disabled).toBe(false)

		loadPadContent.mockResolvedValueOnce({ html: '<p>second</p>', isEmpty: false })
		refresh.click()
		await flushAsyncWork()

		expect(loadPadContent).toHaveBeenCalledTimes(2)
		expect(document.body.textContent).toContain('second')
		// One open, and no second one: refreshing asks the content endpoint
		// and nothing else.
		expect(fetch).toHaveBeenCalledTimes(1)
		expect(refresh.disabled).toBe(false)
	})

	/**
	 * The pad stays on screen while the next answer is on its way — a
	 * refresh that blanks the view first is a flash of nothing on every
	 * press.
	 */
	it('keeps the last content visible while refreshing, and says so on the button', async () => {
		fetch.mockResolvedValueOnce(jsonResponse({ url: '', is_readonly_view: true, content_url: '/api/content/42', sync_url: '' }))
		loadPadContent.mockResolvedValueOnce({ html: '<p>first</p>', isEmpty: false })

		await importEmbed()
		await flushAsyncWork()

		let release
		loadPadContent.mockImplementationOnce(() => new Promise((resolve) => { release = () => resolve({ html: '<p>second</p>', isEmpty: false }) }))
		const refresh = document.querySelector('button.epnc-pad-doc__refresh')
		refresh.click()
		await flushAsyncWork()

		expect(document.body.textContent).toContain('first')
		expect(document.body.textContent).not.toContain('Loading pad content...')
		expect(refresh.disabled).toBe(true)
		expect(refresh.textContent).toBe('Refreshing...')

		release()
		await flushAsyncWork()

		expect(document.body.textContent).toContain('second')
		expect(refresh.textContent).toBe('Refresh')
	})

	/**
	 * A failed refresh must not take the pad away: what is on screen is
	 * still the last thing the pad said.
	 */
	it('keeps the content when a refresh fails and reports it beside the button', async () => {
		fetch.mockResolvedValueOnce(jsonResponse({ url: '', is_readonly_view: true, content_url: '/api/content/42', sync_url: '' }))
		loadPadContent.mockResolvedValueOnce({ html: '<p>first</p>', isEmpty: false })

		await importEmbed()
		await flushAsyncWork()

		loadPadContent.mockRejectedValueOnce(new Error('pad server unreachable'))
		document.querySelector('button.epnc-pad-doc__refresh').click()
		await flushAsyncWork()

		expect(document.body.textContent).toContain('first')
		const toolbarError = document.querySelector('.epnc-pad-doc__toolbar-error')
		expect(toolbarError.hidden).toBe(false)
		expect(toolbarError.textContent).toBe('pad server unreachable')
		// The same load may work later.
		expect(document.querySelector('button.epnc-pad-doc__refresh').hidden).toBe(false)
	})

	/** Beside what the file saved, a refresh only where its server may answer later. */
	it.each([false, true])('shows the refresh beside content the file saved exactly when retryable (%s)', async (retryable) => {
		fetch.mockResolvedValueOnce(jsonResponse({ url: '', is_readonly_view: true, content_url: '/api/content/42', sync_url: '' }))
		loadPadContent.mockResolvedValueOnce({ html: '<p>saved</p>', isEmpty: false, fromFile: true, notice: 'Saved in the file.', retryable })

		await importEmbed()
		await flushAsyncWork()

		expect(document.body.textContent).toContain('saved')
		expect(document.querySelector('button.epnc-pad-doc__refresh').hidden).toBe(!retryable)
		expect(document.querySelector('.epnc-pad-doc__toolbar-note').hidden).toBe(false)
		expect(document.querySelector('.epnc-pad-doc__toolbar-note').textContent).toBe('Saved in the file.')
	})

	/** Its server failed this time: asked again, it may answer, and what it said before stays. */
	it('keeps the refresh and the live content when the server failed once', async () => {
		fetch.mockResolvedValueOnce(jsonResponse({ url: '', is_readonly_view: true, content_url: '/api/content/42', sync_url: '' }))
		loadPadContent.mockResolvedValueOnce({ html: '<p>now</p>', isEmpty: false, fromFile: false, notice: '', retryable: false })

		await importEmbed()
		await flushAsyncWork()

		loadPadContent.mockResolvedValueOnce({ html: '<p>older</p>', isEmpty: false, fromFile: true, notice: 'Saved in the file.', retryable: true })
		document.querySelector('button.epnc-pad-doc__refresh').click()
		await flushAsyncWork()

		expect(document.body.textContent).toContain('now')
		expect(document.body.textContent).not.toContain('older')
		expect(document.querySelector('.epnc-pad-doc__toolbar-error').hidden).toBe(false)
		expect(document.querySelector('.epnc-pad-doc__toolbar-error').textContent).toBe(CONTENT_ERROR)
		expect(document.querySelector('button.epnc-pad-doc__refresh').hidden).toBe(false)
		expect(document.querySelector('.epnc-pad-doc__toolbar-note').hidden).toBe(true)
	})

	it('drops the note when a refresh of what the file saved gets the live content', async () => {
		fetch.mockResolvedValueOnce(jsonResponse({ url: '', is_readonly_view: true, content_url: '/api/content/42', sync_url: '' }))
		loadPadContent.mockResolvedValueOnce({ html: '<p>saved</p>', isEmpty: false, fromFile: true, notice: 'Saved in the file.', retryable: true })

		await importEmbed()
		await flushAsyncWork()

		loadPadContent.mockResolvedValueOnce({ html: '<p>now</p>', isEmpty: false, fromFile: false, notice: '', retryable: false })
		document.querySelector('button.epnc-pad-doc__refresh').click()
		await flushAsyncWork()

		expect(document.body.textContent).toContain('now')
		expect(document.body.textContent).not.toContain('saved')
		expect(document.querySelector('.epnc-pad-doc__toolbar-note').hidden).toBe(true)
		expect(document.querySelector('button.epnc-pad-doc__refresh').hidden).toBe(false)
	})

	it('says so when the pad loaded and is empty', async () => {
		fetch.mockResolvedValueOnce(jsonResponse({ url: '', is_readonly_view: true, content_url: '/api/content/42', sync_url: '' }))
		loadPadContent.mockResolvedValueOnce({ html: '', isEmpty: true })

		await importEmbed()
		await flushAsyncWork()

		expect(document.body.textContent).toContain('This pad is still empty.')
	})

	it('does not call a pad empty when its file saved nothing', async () => {
		fetch.mockResolvedValueOnce(jsonResponse({ url: '', is_readonly_view: true, content_url: '/api/content/42', sync_url: '' }))
		loadPadContent.mockResolvedValueOnce({ html: '', isEmpty: true, fromFile: true, notice: 'Saved in the file.' })

		await importEmbed()
		await flushAsyncWork()

		expect(document.body.textContent).toContain('This file contains no saved pad content.')
		expect(document.body.textContent).not.toContain('This pad is still empty.')
	})

	/**
	 * The retry re-runs the fetch, which re-runs the access check on the
	 * server — so a reader whose access ended meanwhile is not served from
	 * anything kept in the page.
	 */
	it('offers a retry that loads again after a failure', async () => {
		fetch.mockResolvedValueOnce(jsonResponse({ url: '', is_readonly_view: true, content_url: '/api/content/42', sync_url: '' }))
		loadPadContent.mockRejectedValueOnce(new Error('pad server unreachable'))

		await importEmbed()
		await flushAsyncWork()

		expect(document.body.textContent).toContain('pad server unreachable')
		const retry = [...document.querySelectorAll('button')].find((button) => button.textContent === 'Try again')
		expect(retry).toBeDefined()

		loadPadContent.mockResolvedValueOnce({ html: '<p>second try</p>', isEmpty: false })
		retry.click()
		await flushAsyncWork()

		expect(loadPadContent).toHaveBeenCalledTimes(2)
		expect(document.body.textContent).toContain('second try')
	})

	it('runs initialize + re-opens when the first open reports missing frontmatter', async () => {
		fetch
			.mockResolvedValueOnce(errorResponse(MISSING_FRONTMATTER))
			.mockResolvedValueOnce(jsonResponse({ status: 'initialized', file_id: 42 }))
			.mockResolvedValueOnce(jsonResponse({ url: 'https://pad.example.test/p/abc' }))

		await importEmbed()
		await flushAsyncWork()

		expect(fetch).toHaveBeenCalledTimes(3)
		expect(fetch.mock.calls[0][0]).toBe('/api/open-by-id')
		expect(fetch.mock.calls[1][0]).toBe('/api/init/42')
		expect(fetch.mock.calls[2][0]).toBe('/api/open-by-id')
		expect(iframe().src).toContain('https://pad.example.test/p/abc')
	})

	it('renders the recovery card with the copy-detected body when find-original hits', async () => {
		fetch
			.mockResolvedValueOnce(errorResponse(MISSING_BINDING))
			.mockResolvedValueOnce(jsonResponse({ found: true, embed_url: '/embed/by-id/99', viewer_url: '/files/99' }))

		await importEmbed()
		await flushAsyncWork()

		expect(isHidden('[data-epnc-embed-recovery]')).toBe(false)
		expect(recoveryMessage()).toBe('no binding')
		// The two action buttons land: the primary link to the original embed,
		// plus a secondary "Create new pad" button.
		const link = recoveryActions().querySelector('a')
		expect(link).not.toBeNull()
		expect(link.getAttribute('href')).toBe('/embed/by-id/99')
		const button = recoveryActions().querySelector('button')
		expect(button).not.toBeNull()
		// Nobody clicked anything yet.
		expect(document.activeElement).toBe(document.body)
	})

	// The file is the original: no lookup, no body under the server's message.
	it('offers a new pad when Etherpad has lost the pad, without looking for an original', async () => {
		fetch.mockResolvedValueOnce(errorResponse({ message: 'pad lost', code: 'pad_missing' }))

		await importEmbed()
		await flushAsyncWork()

		expect(isHidden('[data-epnc-embed-recovery]')).toBe(false)
		expect(recoveryMessage()).toBe('pad lost')
		expect(recoveryBody()).toBe('')
		expect(recoveryActions().querySelector('a')).toBeNull()
		expect(recoveryActions().querySelectorAll('button')).toHaveLength(1)
		expect(fetch).toHaveBeenCalledTimes(1)
	})

	it('renders the orphan body when find-original misses', async () => {
		fetch
			.mockResolvedValueOnce(errorResponse(MISSING_BINDING))
			.mockResolvedValueOnce(jsonResponse({ found: false }))

		await importEmbed()
		await flushAsyncWork()

		expect(isHidden('[data-epnc-embed-recovery]')).toBe(false)
		expect(recoveryMessage()).toBe('no binding')
		// No "open original" link, only the create button.
		expect(recoveryActions().querySelector('a')).toBeNull()
		expect(recoveryActions().querySelectorAll('button')).toHaveLength(1)
	})

	it('renders the orphan body when find-original throws (silently degrades)', async () => {
		fetch
			.mockResolvedValueOnce(errorResponse(MISSING_BINDING))
			.mockRejectedValueOnce(new Error('lookup network error'))

		await importEmbed()
		await flushAsyncWork()

		expect(isHidden('[data-epnc-embed-recovery]')).toBe(false)
		// The recovery message stays the original missing-binding wording, not the lookup error.
		expect(recoveryMessage()).toBe('no binding')
		// Only the create-new button is rendered.
		expect(recoveryActions().querySelectorAll('button')).toHaveLength(1)
	})

	it('clicking the create-new button posts recover-from-snapshot and re-opens', async () => {
		fetch
			.mockResolvedValueOnce(errorResponse(MISSING_BINDING))
			.mockResolvedValueOnce(jsonResponse({ found: false }))
			.mockResolvedValueOnce(jsonResponse({ status: 'restored', new_pad_id: 'fresh' }))
			.mockResolvedValueOnce(jsonResponse({ url: 'https://pad.example.test/p/fresh' }))

		await importEmbed()
		await flushAsyncWork()

		const button = recoveryActions().querySelector('button')
		button.click()
		await flushAsyncWork()

		// 1) open (400), 2) find-original (200 miss), 3) recover-from-snapshot, 4) open retry.
		expect(fetch).toHaveBeenCalledTimes(4)
		expect(fetch.mock.calls[2][0]).toBe('/api/recover/42')
		expect(fetch.mock.calls[3][0]).toBe('/api/open-by-id')
		expect(iframe().src).toContain('https://pad.example.test/p/fresh')
	})

	it('shows the error panel on a non-binding, non-frontmatter failure', async () => {
		fetch.mockResolvedValueOnce(errorResponse({ message: 'Internal server error' }, 500))

		await importEmbed()
		await flushAsyncWork()

		expect(isHidden('[data-epnc-embed-error]')).toBe(false)
		expect(errorMessage()).toBe('Internal server error')
		// The error panel alone: no loading state left up, no recovery card.
		expect(isHidden('[data-epnc-embed-loading]')).toBe(true)
		expect(isHidden('[data-epnc-embed-recovery]')).toBe(true)
		// Nothing says the same open would do better later.
		expect(errorActions().children).toHaveLength(0)
	})

	/**
	 * The server's `retryable` is a second try on the error panel, as in the
	 * viewer. It runs the whole open again, and a success clears the panel.
	 */
	it.each([
		['the file locked for a moment', LOCKED, 503],
		['Etherpad not reachable', UNREACHABLE, 503],
		['another request made the file\'s row first', LOST_RACE, 400],
	])('offers to try the open again after %s', async (_, body, status) => {
		fetch
			.mockResolvedValueOnce(errorResponse(body, status))
			.mockResolvedValueOnce(jsonResponse({ url: 'https://pad.example.test/p/abc', sync_url: '', sync_interval_seconds: 60 }))

		await importEmbed()
		await flushAsyncWork()

		expect(errorMessage()).toBe(body.message)
		const retry = [...errorActions().querySelectorAll('button')].find((button) => button.textContent === 'Try again')
		expect(retry).toBeDefined()

		retry.click()
		await flushAsyncWork()

		expect(fetch).toHaveBeenCalledTimes(2)
		expect(fetch.mock.calls[1][0]).toBe('/api/open-by-id')
		expect(iframe().src).toContain('https://pad.example.test/p/abc')
		expect(isHidden('[data-epnc-embed-error]')).toBe(true)
	})

	/** No answer at all is worth another try too, said in the page's own words. */
	it('offers to try again when no answer comes, in its own words', async () => {
		root().setAttribute('data-l10n-unanswered', 'Nextcloud hat nicht geantwortet.')
		fetch.mockRejectedValueOnce(new TypeError('Failed to fetch'))

		await importEmbed()
		await flushAsyncWork()

		expect(errorMessage()).toBe('Nextcloud hat nicht geantwortet.')
		expect(errorActions().querySelectorAll('button')).toHaveLength(1)
	})

	it('offers to try again when the file changed while it was being set up', async () => {
		fetch
			.mockResolvedValueOnce(errorResponse(MISSING_FRONTMATTER))
			.mockResolvedValueOnce(errorResponse(FILE_CHANGED, 409))

		await importEmbed()
		await flushAsyncWork()

		expect(errorActions().querySelectorAll('button')).toHaveLength(1)
	})

	// The second try opens first, and finds the pad the first set up.
	it('offers a second try after an initialise that got no answer', async () => {
		fetch
			.mockResolvedValueOnce(errorResponse(MISSING_FRONTMATTER))
			.mockRejectedValueOnce(new TypeError('Failed to fetch'))
			.mockResolvedValueOnce(jsonResponse(PAD))

		await importEmbed()
		await flushAsyncWork()

		expect(errorMessage()).toBe(UNANSWERED_TEXT)
		errorActions().querySelector('button').click()
		await flushAsyncWork()

		expect(fetch.mock.calls[2][0]).toBe('/api/open-by-id')
		expect(iframe().src).toContain(PAD.url)
	})

	it.each([
		['an initialise', (write) => {
			fetch
				.mockResolvedValueOnce(errorResponse(MISSING_FRONTMATTER))
				.mockImplementationOnce(write.fetch)
				.mockResolvedValueOnce(jsonResponse(PAD))
		}, async () => {}],
		['a recovery', (write) => {
			fetch
				.mockResolvedValueOnce(errorResponse(MISSING_BINDING))
				.mockResolvedValueOnce(jsonResponse({ found: false }))
				.mockImplementationOnce(write.fetch)
				.mockResolvedValueOnce(jsonResponse(PAD))
		}, async () => {
			recoveryActions().querySelector('button').click()
		}],
	])('waits for %s however long it takes', async (_, stub, start) => {
		vi.useFakeTimers()
		try {
			const write = slowWrite({ status: 'ok' })
			stub(write)

			await importEmbed()
			await flushAsyncWork()
			await start()
			const sent = fetch.mock.calls.length
			await vi.advanceTimersByTimeAsync(60_000)
			// Cut short, a recovery is answered by opening again.
			expect(fetch).toHaveBeenCalledTimes(sent)
			write.settle()
			await flushAsyncWork()

			expect(iframe().src).toContain(PAD.url)
		} finally {
			vi.useRealTimers()
		}
	})

	it('gives up on an open that never answers, later than the server may take', async () => {
		vi.useFakeTimers()
		try {
			fetch.mockImplementationOnce(slowWrite(PAD).fetch)

			await importEmbed()
			await vi.advanceTimersByTimeAsync(55_000)
			expect(isHidden('[data-epnc-embed-error]')).toBe(true)
			await vi.advanceTimersByTimeAsync(6_000)

			expect(errorMessage()).toBe(UNANSWERED_TEXT)
			expect(errorActions().querySelectorAll('button')).toHaveLength(1)
		} finally {
			vi.useRealTimers()
		}
	})

	// Another recovery would meet the first; the open tells whether it went through.
	it('opens again after a recovery that got no answer', async () => {
		fetch
			.mockResolvedValueOnce(errorResponse(MISSING_BINDING))
			.mockResolvedValueOnce(jsonResponse({ found: false }))
			.mockRejectedValueOnce(new TypeError('Load failed'))
			.mockResolvedValueOnce(jsonResponse(PAD))

		await importEmbed()
		await flushAsyncWork()
		recoveryActions().querySelector('button').click()
		await flushAsyncWork()

		expect(fetch.mock.calls[3][0]).toBe('/api/open-by-id')
		expect(iframe().src).toContain(PAD.url)
	})

	// Another recovery got there first: the open finds its pad.
	it.each([
		['made the binding first', { message: 'Try again.', retryable: true }, 400],
		['moved the binding first', { status: 'skipped', reason: 'binding_state_transition_conflict' }, 409],
	])('opens again after another recovery %s', async (_, body, status) => {
		fetch
			.mockResolvedValueOnce(errorResponse(MISSING_BINDING))
			.mockResolvedValueOnce(jsonResponse({ found: false }))
			.mockResolvedValueOnce(errorResponse(body, status))
			.mockResolvedValueOnce(jsonResponse(PAD))

		await importEmbed()
		await flushAsyncWork()
		recoveryActions().querySelector('button').click()
		await flushAsyncWork()

		expect(fetch.mock.calls[3][0]).toBe('/api/open-by-id')
		expect(iframe().src).toContain(PAD.url)
	})

	// A file that names an external pad: opened again, the same card would
	// come back without a word, at every click.
	it('keeps the sentence when the recovery does not apply', async () => {
		fetch
			.mockResolvedValueOnce(errorResponse(MISSING_BINDING))
			.mockResolvedValueOnce(jsonResponse({ found: false }))
			.mockResolvedValueOnce(errorResponse({ status: 'skipped', reason: 'external_pad' }, 409))

		await importEmbed()
		await flushAsyncWork()
		recoveryActions().querySelector('button').click()
		await flushAsyncWork()

		expect(fetch).toHaveBeenCalledTimes(3)
		expect(recoveryMessage()).toBe(RECOVERY_FAILED)
		expect(recoveryActions().querySelector('button').disabled).toBe(false)
	})

	// A throttle in front of Nextcloud: the same recovery works later.
	it('says there were too many requests when a recovery is held back', async () => {
		fetch
			.mockResolvedValueOnce(errorResponse(MISSING_BINDING))
			.mockResolvedValueOnce(jsonResponse({ found: false }))
			.mockResolvedValueOnce(errorResponse({ message: 'Too many requests.' }, 429))

		await importEmbed()
		await flushAsyncWork()
		recoveryActions().querySelector('button').click()
		await flushAsyncWork()

		expect(fetch).toHaveBeenCalledTimes(3)
		expect(recoveryMessage()).toBe(TOO_MANY)
		expect(recoveryActions().querySelector('button').disabled).toBe(false)
	})

	// Held back by a lock: the sentence stays, with the button to try again.
	it('hands the focus back to the recovery card when a recovery fails', async () => {
		fetch
			.mockResolvedValueOnce(errorResponse(MISSING_BINDING))
			.mockResolvedValueOnce(jsonResponse({ found: false }))
			.mockResolvedValueOnce(errorResponse({ message: 'Pad file is temporarily locked. Please retry.', retryable: true }, 503))

		await importEmbed()
		await flushAsyncWork()
		recoveryActions().querySelector('button').click()
		await flushAsyncWork()

		expect(recoveryMessage()).toBe('Pad file is temporarily locked. Please retry.')
		expect(document.activeElement).toBe(recoveryActions().querySelector('button'))
	})

	it('shows the loading state, and nothing else, while a second try runs', async () => {
		let answer
		fetch
			.mockResolvedValueOnce(errorResponse(LOCKED, 503))
			.mockImplementationOnce(() => new Promise((resolve) => { answer = resolve }))

		await importEmbed()
		await flushAsyncWork()
		errorActions().querySelector('button').click()
		await flushAsyncWork()

		expect(isHidden('[data-epnc-embed-loading]')).toBe(false)
		expect(isHidden('[data-epnc-embed-error]')).toBe(true)
		answer(jsonResponse(PAD))
		await flushAsyncWork()
	})

	/** One button at a time over two failures; the focus moves only after a click. */
	it('keeps one second try at a time and hands the focus on after one', async () => {
		fetch
			.mockResolvedValueOnce(errorResponse(LOCKED, 503))
			.mockResolvedValueOnce(errorResponse(LOCKED, 503))
			.mockResolvedValueOnce(errorResponse({ message: 'Internal server error' }, 500))
		const focus = vi.spyOn(HTMLElement.prototype, 'focus')
		try {
			await importEmbed()
			await flushAsyncWork()

			expect(document.activeElement).toBe(document.body)

			errorActions().querySelector('button').click()
			await flushAsyncWork()

			expect(errorActions().querySelectorAll('button')).toHaveLength(1)
			expect(document.activeElement).toBe(errorActions().querySelector('button'))
			// A retry can take long enough for the host page to have scrolled on.
			expect(focus).toHaveBeenCalledWith({ preventScroll: true })

			errorActions().querySelector('button').click()
			await flushAsyncWork()

			expect(errorMessage()).toBe('Internal server error')
			expect(errorActions().querySelectorAll('button')).toHaveLength(0)
			expect(document.activeElement).toBe(document.querySelector('[data-epnc-embed-error-message]'))
		} finally {
			focus.mockRestore()
		}
	})

	it('leaves the focus with the page around it once someone works there', async () => {
		fetch.mockResolvedValue(errorResponse(LOCKED, 503))
		await importEmbed()
		await flushAsyncWork()
		const hasFocus = vi.spyOn(document, 'hasFocus').mockReturnValue(false)
		try {
			errorActions().querySelector('button').click()
			await flushAsyncWork()

			expect(errorMessage()).toBe(LOCKED.message)
			expect(document.activeElement).toBe(document.body)
		} finally {
			hasFocus.mockRestore()
		}
	})

	it('hands the focus on when the open after a recovery fails', async () => {
		fetch
			.mockResolvedValueOnce(errorResponse(MISSING_BINDING))
			.mockResolvedValueOnce(jsonResponse({ found: false }))
			.mockResolvedValueOnce(jsonResponse({ status: 'restored' }))
			.mockResolvedValueOnce(errorResponse(LOCKED, 503))

		await importEmbed()
		await flushAsyncWork()
		recoveryActions().querySelector('button').click()
		await flushAsyncWork()

		expect(document.activeElement).toBe(errorActions().querySelector('button'))
	})

	it('hands the focus to the recovery card when a second try finds no pad', async () => {
		fetch
			.mockResolvedValueOnce(errorResponse(LOCKED, 503))
			.mockResolvedValueOnce(errorResponse(MISSING_BINDING))
			.mockResolvedValueOnce(jsonResponse({ found: true, embed_url: '/embed/by-id/99' }))

		await importEmbed()
		await flushAsyncWork()
		errorActions().querySelector('button').click()
		await flushAsyncWork()

		expect(document.activeElement).toBe(recoveryActions().querySelector('a'))
	})

	it('lets an open that answers late not undo a newer one', async () => {
		let answerFirst
		fetch
			.mockResolvedValueOnce(errorResponse(LOCKED, 503))
			.mockImplementationOnce(() => new Promise((resolve) => { answerFirst = resolve }))
			.mockResolvedValueOnce(jsonResponse(PAD))

		await importEmbed()
		await flushAsyncWork()
		const retry = errorActions().querySelector('button')
		retry.click()
		retry.click()
		await flushAsyncWork()
		answerFirst(errorResponse(LOCKED, 503))
		await flushAsyncWork()

		expect(iframe().src).toContain(PAD.url)
		expect(isHidden('[data-epnc-embed-error]')).toBe(true)
	})

	it('lets an open that succeeds late not undo a newer failure', async () => {
		let answerFirst
		fetch
			.mockResolvedValueOnce(errorResponse(LOCKED, 503))
			.mockImplementationOnce(() => new Promise((resolve) => { answerFirst = resolve }))
			.mockResolvedValueOnce(errorResponse(UNREACHABLE, 503))

		await importEmbed()
		await flushAsyncWork()
		const retry = errorActions().querySelector('button')
		retry.click()
		retry.click()
		await flushAsyncWork()
		answerFirst(jsonResponse(PAD))
		await flushAsyncWork()

		expect(iframe().getAttribute('src')).toBeNull()
		expect(errorMessage()).toBe(UNREACHABLE.message)
		expect(isHidden('[data-epnc-embed-error]')).toBe(false)
	})

	it('refuses to run without a CSRF request token', async () => {
		root().setAttribute('data-request-token', '')
		delete window.OC

		await importEmbed()
		await flushAsyncWork()

		expect(fetch).not.toHaveBeenCalled()
		expect(isHidden('[data-epnc-embed-error]')).toBe(false)
		expect(errorMessage()).toBe(INCOMPLETE_CONFIG)
	})

	it('refuses to run when the embed config is incomplete', async () => {
		root().setAttribute('data-open-by-id-url', '')

		await importEmbed()
		await flushAsyncWork()

		expect(fetch).not.toHaveBeenCalled()
		expect(errorMessage()).toBe(INCOMPLETE_CONFIG)
	})

	it.each([
		['without one', {}],
		['with one that is no web address', { url: 'javascript:alert(1)' }],
	])('says the server named no place for the pad when the open answers %s', async (_, place) => {
		fetch.mockResolvedValueOnce(jsonResponse({ sync_url: '', ...place }))

		await importEmbed()
		await flushAsyncWork()

		expect(errorMessage()).toBe(NO_URL)
		expect(iframe().getAttribute('src')).toBeNull()
	})

	/** A proxy's page: no sentence of this app's. */
	it('says the request failed, in its own words, when the open answers without a sentence', async () => {
		fetch.mockResolvedValueOnce(pageResponse(404))

		await importEmbed()
		await flushAsyncWork()

		expect(errorMessage()).toBe(REQUEST_FAILED)
	})

	it('says the initialise failed, in its own words, when it answers without a sentence', async () => {
		fetch
			.mockResolvedValueOnce(errorResponse(MISSING_FRONTMATTER))
			.mockResolvedValueOnce(errorResponse({}, 403))

		await importEmbed()
		await flushAsyncWork()

		expect(fetch.mock.calls[1][0]).toBe('/api/init/42')
		expect(errorMessage()).toBe(INITIALIZE_FAILED)
	})

	// A throttle in front of Nextcloud: no sentence, and the same open works later.
	it('says there were too many requests, and offers to try again', async () => {
		fetch.mockResolvedValueOnce(errorResponse({}, 429))

		await importEmbed()
		await flushAsyncWork()

		expect(errorMessage()).toBe(TOO_MANY)
		expect(errorActions().querySelectorAll('button')).toHaveLength(1)
	})

	it('says there were too many requests when the content is held back', async () => {
		fetch.mockResolvedValueOnce(jsonResponse({ is_readonly_view: true, content_url: '/api/content/42' }))
		loadPadContent.mockRejectedValueOnce(Object.assign(new Error('Could not load the pad content.'), { status: 429 }))

		await importEmbed()
		await flushAsyncWork()

		expect(document.querySelector('.epnc-pad-doc__text').textContent).toContain(TOO_MANY)
	})

	/**
	 * Nextcloud refuses an ended session and an outdated token in English.
	 * A new page brings a new token, but no new login: that opens only
	 * outside the site the page sits in.
	 */
	describe.each([
		[401, LOGGED_OUT, 0],
		[412, STALE_TOKEN, 1],
	])('when Nextcloud answers %i', (status, sentence, reloads) => {
		const buttonsOf = (node) => [...node.querySelectorAll('button')].map((button) => button.textContent)

		it('says what helps when the open is refused', async () => {
			const reload = vi.spyOn(window.location, 'reload').mockImplementation(() => {})
			fetch.mockResolvedValueOnce(errorResponse({ message: 'Nextcloud\'s English' }, status))

			await importEmbed()
			await flushAsyncWork()

			expect(errorMessage()).toBe(sentence)
			expect(buttonsOf(errorActions())).toEqual(reloads ? [RELOAD] : [])
			errorActions().querySelector('button')?.click()
			expect(reload).toHaveBeenCalledTimes(reloads)
			reload.mockRestore()
		})

		// The status is known even when the body breaks off after it.
		it('offers no second try when the body of the refusal broke off', async () => {
			fetch.mockResolvedValueOnce(brokenBody(status))

			await importEmbed()
			await flushAsyncWork()

			expect(buttonsOf(errorActions())).toEqual(reloads ? [RELOAD] : [])
		})

		it('says what helps when the content is refused', async () => {
			const reload = vi.spyOn(window.location, 'reload').mockImplementation(() => {})
			fetch.mockResolvedValueOnce(jsonResponse({ is_readonly_view: true, content_url: '/api/content/42' }))
			loadPadContent.mockRejectedValueOnce(Object.assign(new Error('Nextcloud\'s English'), { status }))

			await importEmbed()
			await flushAsyncWork()

			const body = document.querySelector('.epnc-pad-doc__text')
			expect(body.textContent).toContain(sentence)
			expect(buttonsOf(body)).toEqual(reloads ? [RELOAD] : [])
			// Another load meets the same refusal.
			expect(document.querySelector('.epnc-pad-doc__refresh').hidden).toBe(true)
			body.querySelector('button')?.click()
			expect(reload).toHaveBeenCalledTimes(reloads)
			expect(loadPadContent).toHaveBeenCalledTimes(1)
			reload.mockRestore()
		})

		it('says what helps when a refresh of the shown pad is refused', async () => {
			const reload = vi.spyOn(window.location, 'reload').mockImplementation(() => {})
			fetch.mockResolvedValueOnce(jsonResponse({ url: '', is_readonly_view: true, content_url: '/api/content/42', sync_url: '' }))
			loadPadContent.mockResolvedValueOnce({ html: '<p>first</p>', isEmpty: false })

			await importEmbed()
			await flushAsyncWork()
			loadPadContent.mockRejectedValueOnce(Object.assign(new Error('Nextcloud\'s English'), { status }))
			document.querySelector('button.epnc-pad-doc__refresh').click()
			await flushAsyncWork()

			const toolbar = document.querySelector('.epnc-pad-doc__toolbar')
			expect(document.body.textContent).toContain('first')
			expect(toolbar.textContent).toContain(sentence)
			// Refresh too would only send the refused request again.
			const shown = [...toolbar.querySelectorAll('button')].filter((button) => !button.hidden)
			expect(shown.map((button) => button.textContent)).toEqual(reloads ? [RELOAD] : [])
			shown[0]?.click()
			expect(reload).toHaveBeenCalledTimes(reloads)
			reload.mockRestore()
		})

		it('keeps the note and hides the refresh when a refresh of what the file saved is refused', async () => {
			fetch.mockResolvedValueOnce(jsonResponse({ url: '', is_readonly_view: true, content_url: '/api/content/42', sync_url: '' }))
			loadPadContent.mockResolvedValueOnce({ html: '<p>saved</p>', isEmpty: false, fromFile: true, notice: 'Saved in the file.', retryable: true })

			await importEmbed()
			await flushAsyncWork()
			loadPadContent.mockRejectedValueOnce(Object.assign(new Error('Nextcloud\'s English'), { status }))
			document.querySelector('button.epnc-pad-doc__refresh').click()
			await flushAsyncWork()

			const toolbar = document.querySelector('.epnc-pad-doc__toolbar')
			expect(document.body.textContent).toContain('saved')
			expect(document.querySelector('.epnc-pad-doc__toolbar-note').hidden).toBe(false)
			expect(document.querySelector('button.epnc-pad-doc__refresh').hidden).toBe(true)
			expect([...toolbar.querySelectorAll('button')].filter((button) => !button.hidden).map((button) => button.textContent)).toEqual(reloads ? [RELOAD] : [])
		})

		it('offers no second recovery when the recovery is refused', async () => {
			fetch
				.mockResolvedValueOnce(errorResponse(MISSING_BINDING))
				.mockResolvedValueOnce(jsonResponse({ found: false }))
				.mockResolvedValueOnce(errorResponse({ message: 'Nextcloud\'s English' }, status))

			await importEmbed()
			await flushAsyncWork()
			recoveryActions().querySelector('button').click()
			await flushAsyncWork()

			expect(isHidden('[data-epnc-embed-recovery]')).toBe(true)
			expect(errorMessage()).toBe(sentence)
			expect(buttonsOf(errorActions())).toEqual(reloads ? [RELOAD] : [])
			expect(document.activeElement).toBe(errorActions().querySelector('button') ?? document.querySelector('[data-epnc-embed-error-message]'))
			expect(fetch).toHaveBeenCalledTimes(3)
		})
	})

	it('says the page is incomplete when it has no frame for the pad', async () => {
		document.querySelector('[data-epnc-embed-iframe]').remove()
		fetch.mockResolvedValueOnce(jsonResponse({ url: PAD.url }))

		await importEmbed()
		await flushAsyncWork()

		expect(errorMessage()).toBe(INCOMPLETE_CONFIG)
	})

	it('says the page is incomplete when it has no address to recover at', async () => {
		root().setAttribute('data-recover-url-template', '')
		fetch
			.mockResolvedValueOnce(errorResponse(MISSING_BINDING))
			.mockResolvedValueOnce(jsonResponse({ found: false }))

		await importEmbed()
		await flushAsyncWork()
		recoveryActions().querySelector('button').click()
		await flushAsyncWork()

		expect(fetch).toHaveBeenCalledTimes(2)
		expect(errorMessage()).toBe(INCOMPLETE_CONFIG)
	})

	describe('a host that is about to close the page', () => {
		const HOST = 'https://host.example'

		/** Sends it to this page alone: the pages of earlier tests still listen. */
		const hostCloses = async (origin) => {
			const listen = vi.spyOn(window, 'addEventListener')
			await importEmbed()
			await flushAsyncWork()
			const [, onMessage] = listen.mock.calls.find(([type]) => type === 'message')
			listen.mockRestore()
			const source = { postMessage: vi.fn() }
			onMessage({ origin, source, data: { type: 'epnc:host-before-close' } })
			await flushAsyncWork()
			return source.postMessage.mock.calls
		}

		it.each([
			['a failed open', () => Promise.resolve(errorResponse(LOCKED, 503))],
			['an open still running', () => new Promise(() => {})],
		])('is answered with %s', async (_, open) => {
			fetch.mockImplementationOnce(open)

			expect(await hostCloses(HOST)).toEqual([
				[{ type: 'epnc:sync-flush-started', fileId: 42, reason: 'before-close' }, HOST],
				[{ type: 'epnc:sync-flush-finished', fileId: 42, reason: 'before-close', result: { status: 'disabled' } }, HOST],
			])
		})

		it('gets no answer from an origin that is not trusted', async () => {
			expect(await hostCloses('https://other.example')).toEqual([])
		})
	})
})
