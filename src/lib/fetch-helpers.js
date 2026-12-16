/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * Copyright (c) 2026 Jacob Bühler
 */

const DEFAULT_REQUEST_TIMEOUT_MS = 10000
const GATEWAY_STATUSES = [502, 503, 504]

/**
 * `init.signal` is chained rather than replaced: the timeout needs a
 * controller of its own, and a caller that brought a signal — a viewer
 * abandoning an open, say — must still be able to cancel. Whichever fires
 * first wins.
 *
 * `timeoutMs: null` waits indefinitely, and is for requests that *write*:
 * cutting one short does not stop the server's work, it only leaves its
 * outcome unknown. Cutting a read short costs a retry.
 *
 * An error carries the server's `code`, `reason` and `retryable` when it
 * sent them, `status` whenever one came, and `unanswered` when nothing came
 * back from this app (docs/architecture.md, "Errors of the API", says which
 * failures count). Only that fact: whether the same request is worth
 * another try depends on whether it writes, which the caller knows
 * (`isRetryableOpenError` for an open).
 */
export const fetchJsonWithTimeout = async (url, init = {}, options = {}) => {
	const { timeoutMs = DEFAULT_REQUEST_TIMEOUT_MS, fallbackMessage = 'Request failed.' } = options
	const controller = new AbortController()
	const timeoutId = timeoutMs === null || timeoutMs === 0
		? null
		: window.setTimeout(() => controller.abort(), timeoutMs)
	const callerSignal = init.signal
	let abortOnCaller
	if (callerSignal) {
		if (callerSignal.aborted) {
			controller.abort()
		} else {
			abortOnCaller = () => controller.abort()
			callerSignal.addEventListener('abort', abortOnCaller)
		}
	}
	const headers = Object.assign({ Accept: 'application/json' }, init.headers || {})
	let status = null
	try {
		const response = await fetch(url, Object.assign({}, init, {
			credentials: 'same-origin',
			headers,
			signal: controller.signal,
		}))
		status = response.status
		// Only a body that is not JSON counts as none. A timeout or a failed
		// network while it streams in is no answer, and is handled below.
		let isJson = true
		const data = await response.json().catch((error) => {
			if (!(error instanceof SyntaxError)) {
				throw error
			}
			isJson = false
			return {}
		})
		if (!response.ok) {
			const error = new Error((data && data.message) || fallbackMessage)
			if (data && typeof data.code === 'string') {
				error.code = data.code
			}
			// Why a lifecycle step was skipped (`status: skipped`, a 409).
			if (data && typeof data.reason === 'string') {
				error.reason = data.reason
			}
			// The server's word that the same request may succeed later (the
			// cases are in docs/api-reference.md).
			if (data && data.retryable === true) {
				error.retryable = true
			}
			// A 5xx that cannot be this app's (docs/architecture.md, "Errors of the API").
			const isGateway = GATEWAY_STATUSES.includes(response.status) && error.retryable !== true
			if (response.status >= 500 && (!isJson || isGateway)) {
				error.unanswered = true
			}
			error.status = response.status
			throw error
		}
		return data
	} catch (error) {
		if (error && typeof error === 'object' && 'name' in error && error.name === 'AbortError') {
			// A caller's own abort is not a timeout. No caller distinguishes
			// them today — both recognise a superseded request by the
			// generation guard instead — but rewriting a deliberate abort as
			// "Request timed out." would be a lie the moment one does.
			if (timeoutId === null || (callerSignal && callerSignal.aborted)) {
				throw error
			}
			const timedOut = new Error('Request timed out.')
			timedOut.unanswered = true
			if (status !== null) {
				timedOut.status = status
			}
			throw timedOut
		}
		// fetch() and reading the body reject with a TypeError when the
		// network fails.
		if (error instanceof TypeError) {
			error.unanswered = true
			if (status !== null) {
				error.status = status
			}
		}
		throw error
	} finally {
		if (timeoutId !== null) {
			window.clearTimeout(timeoutId)
		}
		if (abortOnCaller) {
			callerSignal.removeEventListener('abort', abortOnCaller)
		}
	}
}

/**
 * Whether nothing came back from this app (see fetchJsonWithTimeout()).
 *
 * @param {unknown} error
 * @return {boolean}
 */
export const isUnanswered = (error) => Boolean(error) && error.unanswered === true

/**
 * Whether Nextcloud refused the request as one too many (429): a route's
 * throttle, which lets it through again once its minute is over, or the
 * protection against guessing, which can hold an address back for up to
 * half an hour. Either answers with no sentence and no `retryable`, and
 * the same request works later.
 *
 * @param {unknown} error
 * @return {boolean}
 */
export const isThrottled = (error) => Boolean(error) && error.status === 429

/**
 * Whether the request was answered as coming from no one logged in (401),
 * by Nextcloud in English or by this app: the page outlived its session,
 * and only a new login helps.
 *
 * @param {unknown} error
 * @return {boolean}
 */
export const isLoggedOut = (error) => Boolean(error) && error.status === 401

/**
 * Whether Nextcloud refused the request, in English, before this app saw
 * it (412): an outdated request token, or this app no longer enabled for
 * the user. Only a new page helps: it brings a new token, or Nextcloud's
 * own word on the app.
 *
 * @param {unknown} error
 * @return {boolean}
 */
export const isPreconditionFailed = (error) => Boolean(error) && error.status === 412

/**
 * Whether only a new page helps (401, 412): another try meets the same
 * refusal, also when the body broke off after the status.
 *
 * @param {unknown} error
 * @return {boolean}
 */
export const needsNewPage = (error) => isLoggedOut(error) || isPreconditionFailed(error)

/**
 * What to show for a failed request: the server's sentence, or, when
 * nothing came back, the caller's translated `unansweredText` rather than
 * the browser's own English ("Failed to fetch", "Load failed", ...).
 *
 * @param {unknown} error
 * @param {string} unansweredText
 * @param {string} fallbackText
 * @return {string}
 */
export const requestErrorMessage = (error, unansweredText, fallbackText) => {
	if (isUnanswered(error)) {
		return unansweredText
	}
	return error instanceof Error && error.message ? error.message : fallbackText
}
