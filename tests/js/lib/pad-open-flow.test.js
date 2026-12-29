/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * Copyright (c) 2026 Jacob Bühler
 */
import { describe, expect, it, vi } from 'vitest'
import {
	assertOpenPayload,
	contentUrlFrom,
	contentViewFrom,
	isMissingBindingError,
	isMissingFrontmatterError,
	isRetryableOpenError,
	openWithFrontmatterRecovery,
	opensAgainAfterRecovery,
	padUrlFrom,
	syncSettingsFrom,
} from '../../../src/lib/pad-open-flow.js'

const withCode = (code) => Object.assign(new Error('nope'), { code })
const unanswered = () => Object.assign(new Error('Request timed out.'), { unanswered: true })

describe('isMissingFrontmatterError', () => {
	it('reads the code, not the sentence written for a person', () => {
		expect(isMissingFrontmatterError(withCode('missing_frontmatter'))).toBe(true)
		expect(isMissingFrontmatterError(new Error('This .pad file has no pad metadata yet.'))).toBe(false)
		expect(isMissingFrontmatterError(withCode('missing_binding'))).toBe(false)
		expect(isMissingFrontmatterError(null)).toBe(false)
	})
})

describe('isMissingBindingError', () => {
	it('reads the code, not the sentence written for a person', () => {
		expect(isMissingBindingError(withCode('missing_binding'))).toBe(true)
		expect(isMissingBindingError(new Error('This .pad file has no matching pad in this Nextcloud.'))).toBe(false)
		expect(isMissingBindingError(withCode('missing_frontmatter'))).toBe(false)
		expect(isMissingBindingError(null)).toBe(false)
	})
})

describe('isRetryableOpenError', () => {
	it.each([
		['the server says it may work later', Object.assign(new Error('locked'), { retryable: true }), true],
		['the file changed while it was being initialised', withCode('pad_file_changed'), true],
		['no answer came', unanswered(), true],
		['Nextcloud refused it as one too many', Object.assign(new Error('Request failed.'), { status: 429 }), true],
		['the server refused', withCode('missing_binding'), false],
		['Nextcloud found no one logged in, though the body broke off', Object.assign(unanswered(), { status: 401 }), false],
		['Nextcloud refused before the app, though the body broke off', Object.assign(unanswered(), { status: 412 }), false],
		['nothing says more', new Error('Internal server error'), false],
		['there is no error', null, false],
	])('offers another try, or not, when %s', (_, error, expected) => {
		expect(isRetryableOpenError(error)).toBe(expected)
	})
})

describe('opensAgainAfterRecovery', () => {
	const skipped = (reason) => Object.assign(new Error('Recovery failed.'), { status: 409, reason })
	it.each([
		['no answer came', unanswered(), true],
		['another recovery made the binding first', Object.assign(new Error('Try again.'), { status: 400, retryable: true }), true],
		['another recovery moved the binding first', skipped('binding_state_transition_conflict'), true],
		['the file was written while the pad was seeded', skipped('file_changed'), true],
		['the row is not one to replace', Object.assign(new Error('This .pad file is already linked to a pad.'), { status: 409 }), true],
		['the file names an external pad', skipped('external_pad'), false],
		['the file moved while the pad was seeded', skipped('file_moved'), false],
		['the file names a mode the app does not know', skipped('unknown_access_mode'), false],
		['a lock or Etherpad held it back', Object.assign(new Error('Pad file is temporarily locked. Please retry.'), { status: 503, retryable: true }), false],
		['Nextcloud refused it as one too many', Object.assign(new Error('Request failed.'), { status: 429 }), false],
		['the server refused', Object.assign(withCode('missing_frontmatter'), { status: 400 }), false],
		['there is no error', null, false],
	])('opens again, or not, when %s', (_, error, expected) => {
		expect(opensAgainAfterRecovery(error)).toBe(expected)
	})
})

describe('assertOpenPayload', () => {
	it('refuses a payload that names no pad, in the caller\'s words', () => {
		expect(() => assertOpenPayload(null, 'Keine Adresse.')).toThrow('Keine Adresse.')
		expect(() => assertOpenPayload({}, 'Keine Adresse.')).toThrow('Keine Adresse.')
		expect(() => assertOpenPayload({ url: '   ' }, 'Keine Adresse.')).toThrow('Keine Adresse.')
	})

	it('lets a read-only view through, which carries no pad URL by design', () => {
		const data = { is_readonly_view: true }
		expect(assertOpenPayload(data)).toBe(data)
	})

	it('returns the payload it was given', () => {
		const data = { url: 'https://pad.example/p/x' }
		expect(assertOpenPayload(data)).toBe(data)
	})
})

describe('openWithFrontmatterRecovery', () => {
	it('opens once when the file already has its metadata', async () => {
		const open = vi.fn().mockResolvedValue({ url: 'u' })
		const initialize = vi.fn()

		await expect(openWithFrontmatterRecovery({ open, initialize })).resolves.toEqual({ url: 'u' })
		expect(initialize).not.toHaveBeenCalled()
	})

	it('initialises and opens again when the file has none', async () => {
		const open = vi.fn()
			.mockRejectedValueOnce(withCode('missing_frontmatter'))
			.mockResolvedValueOnce({ url: 'u' })
		const initialize = vi.fn().mockResolvedValue(undefined)

		await expect(openWithFrontmatterRecovery({ open, initialize })).resolves.toEqual({ url: 'u' })
		expect(open).toHaveBeenCalledTimes(2)
		expect(initialize).toHaveBeenCalledTimes(1)
	})

	it('leaves every other failure to the caller', async () => {
		const open = vi.fn().mockRejectedValue(withCode('missing_binding'))
		const initialize = vi.fn()

		await expect(openWithFrontmatterRecovery({ open, initialize })).rejects.toThrow('nope')
		expect(initialize).not.toHaveBeenCalled()
	})

	it('leaves a failed initialise to the caller', async () => {
		const open = vi.fn().mockRejectedValue(withCode('missing_frontmatter'))
		const initialize = vi.fn().mockRejectedValue(new Error('could not write the file'))

		await expect(openWithFrontmatterRecovery({ open, initialize })).rejects.toThrow('could not write the file')
		expect(open).toHaveBeenCalledTimes(1)
	})

	/** A second try opens first: an initialise that got no answer may have gone through. */
	it.each([
		['the first open', [unanswered()], undefined],
		['the initialise', [withCode('missing_frontmatter')], unanswered()],
		['the open after it', [withCode('missing_frontmatter'), unanswered()], undefined],
	])('leaves a second try open when %s got no answer', async (_, openFailures, initializeFailure) => {
		const open = vi.fn()
		openFailures.forEach((failure) => open.mockRejectedValueOnce(failure))
		const initialize = initializeFailure ? vi.fn().mockRejectedValue(initializeFailure) : vi.fn().mockResolvedValue(undefined)

		const error = await openWithFrontmatterRecovery({ open, initialize }).catch((e) => e)

		expect(error.unanswered).toBe(true)
		expect(isRetryableOpenError(error)).toBe(true)
	})

	/** The card the viewer shows is built from whatever comes back out. */
	it('leaves a failed second open to the caller', async () => {
		const open = vi.fn()
			.mockRejectedValueOnce(withCode('missing_frontmatter'))
			.mockRejectedValueOnce(withCode('missing_binding'))
		const initialize = vi.fn().mockResolvedValue(undefined)

		await expect(openWithFrontmatterRecovery({ open, initialize })).rejects.toMatchObject({ code: 'missing_binding' })
		expect(open).toHaveBeenCalledTimes(2)
	})

	/** That second open mints an Etherpad session and a cookie for nobody. */
	it('does not open again once the caller has moved on', async () => {
		const open = vi.fn().mockRejectedValueOnce(withCode('missing_frontmatter'))
		const initialize = vi.fn().mockResolvedValue(undefined)

		const data = await openWithFrontmatterRecovery({ open, initialize, stillWanted: () => false })

		expect(data).toBeNull()
		expect(initialize).toHaveBeenCalledTimes(1)
		expect(open).toHaveBeenCalledTimes(1)
	})
})

describe('syncSettingsFrom', () => {
	it('takes the interval the server asked for', () => {
		expect(syncSettingsFrom({ sync_url: '/sync/42', sync_interval_seconds: 60 }))
			.toEqual({ syncUrl: '/sync/42', intervalMs: 60000 })
	})

	it('will not call home more often than the floor', () => {
		expect(syncSettingsFrom({ sync_interval_seconds: 0.001 }).intervalMs).toBe(5000)
	})

	/** Capping it would ask the server for more than it said it wanted. */
	it('leaves a long interval as long as it was asked for', () => {
		expect(syncSettingsFrom({ sync_interval_seconds: 86400 }).intervalMs).toBe(86400000)
	})

	/** A delay past the signed 32-bit limit wraps and fires almost at once. */
	it('will not hand a timer a delay it cannot hold', () => {
		expect(syncSettingsFrom({ sync_interval_seconds: 3000000 }).intervalMs).toBe(2147483647)
	})

	it('falls back when there is no usable interval', () => {
		expect(syncSettingsFrom({}).intervalMs).toBe(120000)
		expect(syncSettingsFrom({ sync_interval_seconds: 0 }).intervalMs).toBe(120000)
		expect(syncSettingsFrom({ sync_interval_seconds: -5 }).intervalMs).toBe(120000)
		expect(syncSettingsFrom({ sync_interval_seconds: 'soon' }).intervalMs).toBe(120000)
		expect(syncSettingsFrom(null).intervalMs).toBe(120000)
	})

	it('reads no URL as no syncing', () => {
		expect(syncSettingsFrom({}).syncUrl).toBe('')
		expect(syncSettingsFrom({ sync_url: '  ' }).syncUrl).toBe('')
		expect(syncSettingsFrom({ sync_url: ' /sync/42 ' }).syncUrl).toBe('/sync/42')
	})
})

describe('padUrlFrom', () => {
	it('hands back the value it validated, not the one it was sent', () => {
		expect(padUrlFrom({ url: '  https://pad.example/p/x  ' })).toBe('https://pad.example/p/x')
		// As it stands, a frame on an https page would take this for a path.
		expect(padUrlFrom({ url: 'https:/pad.example/p/x' })).toBe('https://pad.example/p/x')
		expect(padUrlFrom({})).toBe('')
		expect(padUrlFrom(null)).toBe('')
	})

	it('takes http too, for an Etherpad set up through occ', () => {
		expect(padUrlFrom({ url: 'http://localhost:9001/p/x' })).toBe('http://localhost:9001/p/x')
	})

	it.each([
		['a script', 'javascript:alert(1)'],
		['a page of its own', 'data:text/html,<script>alert(1)</script>'],
		['a path alone', '/p/x'],
		['a user name', 'https://user@pad.example/p/x'],
		['a password', 'https://:pass@pad.example/p/x'],
	])('takes no address with %s', (_, url) => {
		expect(padUrlFrom({ url })).toBe('')
	})
})

describe('contentViewFrom', () => {
	it('draws an editable pad in its own iframe, not in our view', () => {
		expect(contentViewFrom({ url: 'https://pad.example/p/x' }))
			.toEqual({ isContentView: false, externalUrl: '' })
	})

	it('offers the original of an external pad', () => {
		expect(contentViewFrom({ is_external: true, url: ' https://other.example/p/y ' }))
			.toEqual({ isContentView: true, externalUrl: 'https://other.example/p/y' })
	})

	it('has nothing to offer for an external pad that names none', () => {
		expect(contentViewFrom({ is_external: true, url: '  ' }))
			.toEqual({ isContentView: false, externalUrl: '' })
	})

	/** A pad the reader may not reach directly has no original to link. */
	it('offers no link from a read-only view, whatever else the payload says', () => {
		expect(contentViewFrom({ is_readonly_view: true }))
			.toEqual({ isContentView: true, externalUrl: '' })
		expect(contentViewFrom({ is_readonly_view: true, is_external: true, url: 'https://other.example/p/y' }))
			.toEqual({ isContentView: true, externalUrl: '' })
	})
})

describe('contentUrlFrom', () => {
	it('reads the endpoint, or nothing at all', () => {
		expect(contentUrlFrom({ content_url: ' /content/42 ' })).toBe('/content/42')
		expect(contentUrlFrom({})).toBe('')
		expect(contentUrlFrom(null)).toBe('')
	})
})
