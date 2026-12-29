/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * Copyright (c) 2026 Jacob Bühler
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushAsyncWork } from './flush.js'
import { FILE_CHANGED, LOCKED } from './answers.js'
import { brokenBody, errorResponse, jsonResponse, pageResponse } from './responses.js'

// The page's sentences for no answer and for a failure without one.
const NO_ANSWER = 'No answer; look in the folder first.'
const CREATE_FAILED = 'Anlegen fehlgeschlagen.'
const NOT_EMBEDDED = 'Only embedded.'
// The page's sentences for what the embedding site sent wrong: its visitors
// read them, so they come from the page, in the user's language.
const INVALID_ACCESS_MODE = 'Ungültiger Zugriffsmodus.'
const INCOMPLETE_CONFIG = 'Einbettung unvollständig.'
// A create the server answered without a place this page can go to.
const NO_URL = 'Keine Adresse für das Pad.'
// A throttle's refusal, which works later.
const TOO_MANY = 'Zu viele Anfragen.'
// Nextcloud's own refusals, in English, which only a new page or login helps.
const LOGGED_OUT = 'Sitzung abgelaufen.'
const STALE_TOKEN = 'Seite neu laden.'

const setupEmbedCreateDom = () => {
	document.body.innerHTML = `
		<div id="etherpad-nextcloud-embed-create"
			class="epnc-embed"
			data-parent-folder-id="42"
			data-create-by-parent-url="/api/create-by-parent"
			data-request-token="csrf"
			data-l10n-missing-name="Pad name is required."
			data-l10n-invalid-access-mode="${INVALID_ACCESS_MODE}"
			data-l10n-incomplete-config="${INCOMPLETE_CONFIG}"
			data-l10n-not-embedded="${NOT_EMBEDDED}"
			data-l10n-unanswered="${NO_ANSWER}"
			data-l10n-failed="${CREATE_FAILED}"
			data-l10n-no-url="${NO_URL}"
			data-l10n-too-many="${TOO_MANY}"
			data-l10n-logged-out="${LOGGED_OUT}"
			data-l10n-stale-token="${STALE_TOKEN}">
			<div data-epnc-embed-create-loading>loading</div>
			<div data-epnc-embed-create-error hidden>
				<p data-epnc-embed-create-error-message></p>
			</div>
		</div>
	`
}

const errorMessageText = () => document.querySelector('[data-epnc-embed-create-error-message]').textContent
const errorPanelHidden = () => document.querySelector('[data-epnc-embed-create-error]').hidden

let parentPostSpy
let locationReplaceSpy
let originalLocationDescriptor

const importEmbedCreate = async (search) => {
	const url = `http://localhost/embed/create-by-parent/42${search ?? '?name=My%20Pad&accessMode=protected'}`
	// happy-dom doesn't let us simply reassign window.location; redefine just
	// the bits we touch. `configurable: true` is required so afterEach can
	// restore the original descriptor and the next test can redefine again.
	Object.defineProperty(window, 'location', {
		configurable: true,
		writable: true,
		value: {
			href: url,
			origin: 'http://localhost',
			pathname: '/embed/create-by-parent/42',
			search: search ?? '?name=My%20Pad&accessMode=protected',
			replace: locationReplaceSpy,
		},
	})
	vi.resetModules()
	await import('../../src/embed-create-main.js')
}

beforeEach(() => {
	setupEmbedCreateDom()
	window.OC = { requestToken: 'csrf' }
	globalThis.fetch = vi.fn()
	// Pretend we're embedded inside another window so window.parent !== window.
	parentPostSpy = vi.fn()
	Object.defineProperty(window, 'parent', {
		configurable: true,
		value: { postMessage: parentPostSpy },
	})
	locationReplaceSpy = vi.fn()
	// Cache the original `location` descriptor so afterEach can restore it
	// instead of leaving the test's mock around for the next file.
	originalLocationDescriptor = Object.getOwnPropertyDescriptor(window, 'location')
})

afterEach(() => {
	document.body.innerHTML = ''
	delete window.OC
	delete globalThis.fetch
	// Restore parent (point back at window so happy-dom's defaults hold).
	Object.defineProperty(window, 'parent', { configurable: true, value: window })
	// Restore the location descriptor we cached in beforeEach (if any).
	if (originalLocationDescriptor) {
		Object.defineProperty(window, 'location', originalLocationDescriptor)
	}
})

describe('embed-create-main', () => {
	it('creates nothing when opened on its own, as anyone can send the link', async () => {
		Object.defineProperty(window, 'parent', { configurable: true, value: window })
		const selfPostSpy = vi.spyOn(window, 'postMessage')

		await importEmbedCreate()
		await flushAsyncWork()

		expect(fetch).not.toHaveBeenCalled()
		expect(locationReplaceSpy).not.toHaveBeenCalled()
		expect(errorPanelHidden()).toBe(false)
		expect(errorMessageText()).toBe(NOT_EMBEDDED)
		expect(selfPostSpy).not.toHaveBeenCalled()
		selfPostSpy.mockRestore()
	})

	it('refuses on its own before it looks at the link', async () => {
		Object.defineProperty(window, 'parent', { configurable: true, value: window })
		const selfPostSpy = vi.spyOn(window, 'postMessage')

		await importEmbedCreate('?accessMode=protected')
		await flushAsyncWork()

		expect(errorMessageText()).toBe(NOT_EMBEDDED)
		expect(selfPostSpy).not.toHaveBeenCalled()
		selfPostSpy.mockRestore()
	})

	it('posts epnc:create-succeeded and redirects on a clean create', async () => {
		fetch.mockResolvedValueOnce(jsonResponse({
			embed_url: '/embed/by-id/777',
			file_id: 777,
			pad_id: 'g.abc$mypad',
			access_mode: 'protected',
		}))

		await importEmbedCreate()
		await flushAsyncWork()

		expect(fetch).toHaveBeenCalledOnce()
		expect(fetch.mock.calls[0][0]).toBe('/api/create-by-parent')

		// Host gets a structured success event with the new pad's identity.
		expect(parentPostSpy).toHaveBeenCalledOnce()
		const [payload, targetOrigin] = parentPostSpy.mock.calls[0]
		expect(payload).toEqual({
			type: 'epnc:create-succeeded',
			embed_url: '/embed/by-id/777',
			file_id: 777,
			pad_id: 'g.abc$mypad',
			access_mode: 'protected',
		})
		expect(targetOrigin).toBe('http://localhost')

		// And the iframe redirects to the embed open URL.
		expect(locationReplaceSpy).toHaveBeenCalledWith('http://localhost/embed/by-id/777')
	})

	it('addresses its own origin and each trusted one, once, and skips an entry the browser cannot read', async () => {
		document.getElementById('etherpad-nextcloud-embed-create')
			.setAttribute('data-trusted-origins', 'https://192.168.1.999 http://localhost https://[0:0:0:0:0:0:0:1] https://[::1]')

		await importEmbedCreate('')
		await flushAsyncWork()

		expect(parentPostSpy.mock.calls.map(([, target]) => target))
			.toEqual(['http://localhost', 'https://[::1]'])
	})

	/** The other mode reaches the server too, not only the default one. */
	it('sends a public pad through as readily as a protected one', async () => {
		fetch.mockResolvedValueOnce(jsonResponse({
			embed_url: '/embed/by-id/778',
			file_id: 778,
			pad_id: 'nc-abc',
			access_mode: 'public',
		}))

		await importEmbedCreate('?name=Test&accessMode=public')
		await flushAsyncWork()

		expect(fetch).toHaveBeenCalledOnce()
		expect(String(fetch.mock.calls[0][1].body)).toContain('accessMode=public')

		// The mode has to survive the round trip, not only the request.
		expect(parentPostSpy.mock.calls[0][0]).toEqual({
			type: 'epnc:create-succeeded',
			embed_url: '/embed/by-id/778',
			file_id: 778,
			pad_id: 'nc-abc',
			access_mode: 'public',
		})
		expect(locationReplaceSpy).toHaveBeenCalledWith('http://localhost/embed/by-id/778')
	})

	/**
	 * What the host is told, and the page shows, for each way a create can
	 * fail. Which failures count as no answer is the helper's to test; here
	 * one of each kind.
	 */
	it.each([
		['the network failing', new TypeError('Failed to fetch'), 'network', null, NO_ANSWER],
		['the browser stopping the request', new DOMException('The operation was aborted.', 'AbortError'), 'network', null, NO_ANSWER],
		['a proxy whose backend is gone', pageResponse(502), 'network', 502, NO_ANSWER],
		['a success whose body broke off', brokenBody(200), 'network', 200, NO_ANSWER],
		['a name taken', errorResponse({ message: 'A file with this name already exists.' }, 409), 'conflict', 409, 'A file with this name already exists.'],
		['a file changed while its pad was set up', errorResponse(FILE_CHANGED, 409), 'conflict', 409, FILE_CHANGED.message, { code: 'pad_file_changed' }],
		['a name taken whose body broke off', brokenBody(409), 'conflict', 409, CREATE_FAILED],
		['a pad type switched off', errorResponse({ message: 'This pad type is disabled on this instance.', code: 'pad_type_disabled', access_mode: 'protected' }, 403), 'server', 403, 'This pad type is disabled on this instance.', { code: 'pad_type_disabled' }],
		['a proxy refusing a body too large', pageResponse(413), 'server', 413, CREATE_FAILED],
		['a throttle', pageResponse(429), 'server', 429, TOO_MANY],
		['a throttle with an English sentence', errorResponse({ message: 'Too many requests.' }, 429), 'server', 429, TOO_MANY],
		['an ended session', errorResponse({ message: 'Current user is not logged in' }, 401), 'server', 401, LOGGED_OUT],
		['an ended session whose body broke off', brokenBody(401), 'server', 401, LOGGED_OUT],
		['an outdated token', errorResponse({ message: 'CSRF check failed' }, 412), 'server', 412, STALE_TOKEN],
		['this app failing', errorResponse({ message: 'Could not create pad' }, 500), 'server', 500, 'Could not create pad'],
		['this app failing without a sentence', errorResponse({}, 500), 'server', 500, CREATE_FAILED],
		['this app, the folder locked', errorResponse(LOCKED, 503), 'server', 503, LOCKED.message, { retryable: true }],
	])('tells the host what came of %s', async (_, outcome, reason, status, message, answer = {}) => {
		if (outcome instanceof Error) {
			fetch.mockRejectedValueOnce(outcome)
		} else {
			fetch.mockResolvedValueOnce(outcome)
		}

		await importEmbedCreate()
		await flushAsyncWork()

		expect(parentPostSpy).toHaveBeenCalledOnce()
		expect(parentPostSpy.mock.calls[0][0]).toEqual({
			type: 'epnc:create-failed',
			reason,
			status,
			message,
			code: answer.code ?? null,
			retryable: answer.retryable ?? false,
		})
		// Inline too, for those who can see the iframe, and no redirect.
		expect(errorPanelHidden()).toBe(false)
		expect(errorMessageText()).toBe(message)
		expect(locationReplaceSpy).not.toHaveBeenCalled()
	})

	// A write: cut short, it would go on creating with nobody told.
	it('waits for a slow create instead of calling it failed', async () => {
		vi.useFakeTimers()
		try {
			let settle
			fetch.mockImplementationOnce((url, init) => new Promise((resolve, reject) => {
				init.signal.addEventListener('abort', () => reject(new DOMException('aborted', 'AbortError')))
				settle = () => resolve(jsonResponse({ embed_url: '/embed/by-id/777', file_id: 777, pad_id: 'g.abc$mypad', access_mode: 'protected' }))
			}))

			await importEmbedCreate()
			await vi.advanceTimersByTimeAsync(60_000)
			expect(parentPostSpy).not.toHaveBeenCalled()
			settle()
			await flushAsyncWork()

			expect(parentPostSpy).toHaveBeenCalledOnce()
			expect(parentPostSpy.mock.calls[0][0].type).toBe('epnc:create-succeeded')
			expect(locationReplaceSpy).toHaveBeenCalledWith('http://localhost/embed/by-id/777')
		} finally {
			vi.useRealTimers()
		}
	})

	it('posts epnc:create-failed with reason=invalid when launcher params are missing', async () => {
		await importEmbedCreate('?accessMode=protected') // no name param

		await flushAsyncWork()

		expect(fetch).not.toHaveBeenCalled()
		const payload = parentPostSpy.mock.calls[0][0]
		expect(payload.type).toBe('epnc:create-failed')
		expect(payload.reason).toBe('invalid')
		expect(payload.message).toBe('Pad name is required.')
	})

	/** Refused here, not by the server, so the host gets `invalid` not `server`. */
	it('posts epnc:create-failed with reason=invalid for an access mode that is not one', async () => {
		await importEmbedCreate('?name=Test&accessMode=external')

		await flushAsyncWork()

		expect(fetch).not.toHaveBeenCalled()
		expect(parentPostSpy).toHaveBeenCalledTimes(1)
		const payload = parentPostSpy.mock.calls[0][0]
		expect(payload.type).toBe('epnc:create-failed')
		expect(payload.reason).toBe('invalid')
		expect(payload.message).toBe(INVALID_ACCESS_MODE)
		expect(errorMessageText()).toBe(INVALID_ACCESS_MODE)
	})

	it('emits epnc:create-failed with reason=invalid when embed config is incomplete', async () => {
		// Simulates the host page mounting the iframe without the
		// data-create-by-parent-url attribute (or with a non-numeric
		// parent-folder-id). The flow should bail before doing any fetch
		// AND still send the host a structured signal.
		document.body.innerHTML = `
			<div id="etherpad-nextcloud-embed-create"
				class="epnc-embed"
				data-parent-folder-id=""
				data-create-by-parent-url=""
				data-request-token="csrf"
				data-l10n-missing-name="Pad name is required."
				data-l10n-incomplete-config="${INCOMPLETE_CONFIG}">
				<div data-epnc-embed-create-loading>loading</div>
				<div data-epnc-embed-create-error hidden>
					<p data-epnc-embed-create-error-message></p>
				</div>
			</div>
		`
		await importEmbedCreate()
		await flushAsyncWork()

		expect(fetch).not.toHaveBeenCalled()
		expect(locationReplaceSpy).not.toHaveBeenCalled()

		const payload = parentPostSpy.mock.calls[0][0]
		expect(payload.type).toBe('epnc:create-failed')
		expect(payload.reason).toBe('invalid')
		expect(payload.status).toBe(null)
		expect(payload.message).toBe(INCOMPLETE_CONFIG)
		expect(errorMessageText()).toBe(INCOMPLETE_CONFIG)
	})

	it('emits epnc:create-failed with reason=invalid when the CSRF token is missing', async () => {
		// data-request-token empty AND no window.OC fallback. The script
		// should refuse to call fetch and surface a structured invalid
		// signal to the host.
		document.body.innerHTML = `
			<div id="etherpad-nextcloud-embed-create"
				class="epnc-embed"
				data-parent-folder-id="42"
				data-create-by-parent-url="/api/create-by-parent"
				data-request-token=""
				data-l10n-missing-name="Pad name is required."
				data-l10n-incomplete-config="${INCOMPLETE_CONFIG}">
				<div data-epnc-embed-create-loading>loading</div>
				<div data-epnc-embed-create-error hidden>
					<p data-epnc-embed-create-error-message></p>
				</div>
			</div>
		`
		delete window.OC
		await importEmbedCreate()
		await flushAsyncWork()

		expect(fetch).not.toHaveBeenCalled()
		expect(locationReplaceSpy).not.toHaveBeenCalled()

		const payload = parentPostSpy.mock.calls[0][0]
		expect(payload.type).toBe('epnc:create-failed')
		expect(payload.reason).toBe('invalid')
		expect(payload.message).toBe(INCOMPLETE_CONFIG)
		expect(errorMessageText()).toBe(INCOMPLETE_CONFIG)
	})

	it('stays on this origin for a path that starts with two slashes', async () => {
		fetch.mockResolvedValueOnce(jsonResponse({ embed_url: 'http://localhost//evil.example/frame', file_id: 777, pad_id: 'p', access_mode: 'protected' }))

		await importEmbedCreate()
		await flushAsyncWork()

		expect(locationReplaceSpy).toHaveBeenCalledWith('http://localhost//evil.example/frame')
	})

	/** An embed_url the page will not follow: one event, in the page's words. */
	it.each([
		['no embed_url', {}],
		['an empty one', { embed_url: '' }],
		['one of spaces', { embed_url: '   ' }],
		['one that is no string', { embed_url: 7 }],
		['one the browser cannot read', { embed_url: 'http://[' }],
		['one on another origin', { embed_url: 'https://evil.example/whatever' }],
		['one on another origin behind a no-break space', { embed_url: '\u00a0https://evil.example/whatever' }],
	])('tells the host and the reader when the server sends %s', async (_, answer) => {
		fetch.mockResolvedValueOnce(jsonResponse({ file_id: 777, pad_id: 'p', access_mode: 'protected', ...answer }))

		await importEmbedCreate()
		await flushAsyncWork()

		expect(parentPostSpy).toHaveBeenCalledOnce()
		const payload = parentPostSpy.mock.calls[0][0]
		expect(payload.type).toBe('epnc:create-failed')
		expect(payload.reason).toBe('server')
		expect(payload.message).toBe(NO_URL)
		expect(errorMessageText()).toBe(NO_URL)
		expect(locationReplaceSpy).not.toHaveBeenCalled()
	})
})
