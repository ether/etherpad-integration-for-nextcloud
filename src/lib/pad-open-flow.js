/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * Copyright (c) 2026 Jacob Bühler
 */
import { isThrottled, isUnanswered, needsNewPage } from './fetch-helpers.js'

/**
 * A floor, and the largest delay `setInterval` can hold - a signed 32-bit
 * one, past which it wraps and fires almost at once. The upper bound is
 * the timer's limit, not an opinion on how often to sync: capping a long
 * interval would make the client call home more often than it was asked
 * to.
 */
const MIN_INTERVAL_MS = 5000
const MAX_TIMER_MS = 2147483647
const DEFAULT_INTERVAL_MS = 120000

/**
 * How long a client waits for an open, so that the server's answer
 * normally comes first even when Etherpad hangs. The Etherpad calls of a
 * protected open take longest, up to 54 s together: two questions of 3 s
 * whether the pad is lost (`ManagedPadLifecycle::PROBE_TIMEOUT_SECONDS`),
 * three calls of 15 s for the author, their sessions and a new session
 * (`EtherpadClient::REQUEST_TIMEOUT_SECONDS`), and 3 s for `/health`. Not
 * covered: an author Etherpad no longer knows, for whom the three calls
 * are made again.
 *
 * A limit, though an open writes a session: a connection that is gone has
 * to end in "Try again", and opening again is safe, though it may leave a
 * spare session.
 */
export const OPEN_TIMEOUT_MS = 60000

/**
 * The code, not the message: the wording is translated and reworded.
 *
 * @param {unknown} error
 * @return {boolean}
 */
export const isMissingFrontmatterError = (error) => Boolean(error) && error.code === 'missing_frontmatter'

/**
 * The file has no pad here: the clients offer to recover one.
 *
 * @param {unknown} error
 * @return {boolean}
 */
export const isMissingBindingError = (error) => Boolean(error) && error.code === 'missing_binding'

/**
 * Etherpad has lost the file's pad: the clients offer to make a new one
 * from the file's content. The file is the original, so there is none to
 * look for.
 *
 * @param {unknown} error
 * @return {boolean}
 */
export const isPadMissingError = (error) => Boolean(error) && error.code === 'pad_missing'

/**
 * Whether the same open may work later, so a client offers to try it
 * again: the server said so (`retryable`), the file changed while it was
 * being initialised (what the server made is taken back, or kept for the
 * file's next open), no answer came, or
 * Nextcloud refused it as one too many (429). Never by itself: a person
 * presses the button, so a throttled client does not keep asking. Never
 * when only a new page helps (`needsNewPage()`).
 *
 * Also after an initialise that got no answer: the second try opens
 * first, and finds the pad if the first initialise set it up. One still
 * running is safe to meet, since the server compares the file before it
 * writes, a file has one binding row, and a pad that lost either race is
 * rolled back.
 *
 * @param {unknown} error
 * @return {boolean}
 */
export const isRetryableOpenError = (error) => Boolean(error)
	&& !needsNewPage(error)
	&& (error.retryable === true || error.code === 'pad_file_changed' || isUnanswered(error) || isThrottled(error))

/**
 * The `409` reasons of a file no longer the case a recovery was offered
 * for: another recovery moved its row, or the file was written meanwhile.
 * `undefined` is a `409` without a reason: a row a recovery does not
 * replace.
 */
const REASONS_TO_OPEN_AGAIN = ['binding_state_transition_conflict', 'file_changed', undefined]

/**
 * Whether a failed recovery is answered by opening again rather than with
 * its error: when it may have gone through, or the answer says the file is
 * no longer the case the recovery was offered for (a `400` with
 * `retryable` is a row another recovery made). The open shows what is
 * there now; every other failure stays on the recovery card.
 *
 * @param {unknown} error
 * @return {boolean}
 */
export const opensAgainAfterRecovery = (error) => isUnanswered(error)
	|| (Boolean(error) && ((error.status === 409 && REASONS_TO_OPEN_AGAIN.includes(error.reason))
		|| (error.status === 400 && error.retryable === true)))

/**
 * A read-only view carries no pad URL by design; anything else has to name
 * one that padUrlFrom() takes.
 *
 * @param {any} data
 * @param {string} noUrlMessage the caller's sentence, in the reader's
 *   language, for a payload that names no pad
 * @return {any}
 */
export const assertOpenPayload = (data, noUrlMessage) => {
	if (!data || (data.is_readonly_view !== true && padUrlFrom(data) === '')) {
		throw new Error(noUrlMessage)
	}
	return data
}

/**
 * The pad's address as the browser reads it, or '' without one that may go
 * into a frame or a link: http or https, and no credentials in it.
 *
 * @param {any} data
 * @return {string}
 */
export const padUrlFrom = (data) => {
	try {
		const { href, protocol, username, password } = new URL(data.url)
		return ['http:', 'https:'].includes(protocol) && username === '' && password === '' ? href : ''
	} catch {
		return ''
	}
}

/**
 * Open a pad, bootstrapping the file first if it has none yet.
 *
 * @param {object} steps
 * @param {() => Promise<any>} steps.open
 * @param {() => Promise<any>} steps.initialize
 * @param {() => boolean} [steps.stillWanted] asked once, after initialising
 * @return {Promise<any>} the payload; null only when a supplied
 *   `stillWanted` returns false
 */
export const openWithFrontmatterRecovery = async ({ open, initialize, stillWanted = () => true }) => {
	try {
		return await open()
	} catch (error) {
		if (!isMissingFrontmatterError(error)) {
			throw error
		}
		// Not abortable: it creates a pad, writes a binding row and
		// rewrites the file.
		await initialize()
		// The open after it mints a session and a cookie, so a caller that
		// has moved on should not pay for one.
		if (!stillWanted()) {
			return null
		}
		return await open()
	}
}

/**
 * @param {any} data
 * @return {{syncUrl: string, intervalMs: number}}
 */
export const syncSettingsFrom = (data) => {
	const seconds = Number(data && data.sync_interval_seconds)
	return {
		syncUrl: (data && typeof data.sync_url === 'string') ? data.sync_url.trim() : '',
		intervalMs: (Number.isFinite(seconds) && seconds > 0)
			? Math.min(MAX_TIMER_MS, Math.max(MIN_INTERVAL_MS, seconds * 1000))
			: DEFAULT_INTERVAL_MS,
	}
}

/**
 * @param {any} data
 * @return {string}
 */
export const contentUrlFrom = (data) => ((data && typeof data.content_url === 'string') ? data.content_url.trim() : '')

/**
 * Whether one of our own views draws this pad, and what it may link to. A
 * read-only view draws a pad the reader may not reach directly, so it has
 * no original to offer; only an external pad carries a link.
 *
 * @param {any} data
 * @return {{isContentView: boolean, externalUrl: string}}
 */
export const contentViewFrom = (data) => {
	const isReadOnly = Boolean(data && data.is_readonly_view === true)
	const url = padUrlFrom(data)
	const isExternal = Boolean(data && data.is_external === true) && url !== ''
	return {
		isContentView: isReadOnly || isExternal,
		externalUrl: (isExternal && !isReadOnly) ? url : '',
	}
}
