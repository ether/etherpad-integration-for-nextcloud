/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * Copyright (c) 2026 Jacob Bühler
 */
import { DEFAULT_PAD_ACCESS_MODE, isPadAccessMode } from './lib/constants.js'
import { ocRequestToken } from './lib/oc-compat.js'
import { fetchJsonWithTimeout as fetchJson, isLoggedOut, isPreconditionFailed, isThrottled, isUnanswered } from './lib/fetch-helpers.js'

(function () {
	const root = document.getElementById('etherpad-nextcloud-embed-create')
	if (!(root instanceof HTMLElement)) {
		return
	}

	const parentFolderId = Number(root.getAttribute('data-parent-folder-id') || '')
	const createByParentUrl = String(root.getAttribute('data-create-by-parent-url') || '').trim()
	const templateRequestToken = String(root.getAttribute('data-request-token') || '').trim()
	const missingNameMessage = String(root.getAttribute('data-l10n-missing-name') || 'Pad name is required.')
	const invalidAccessModeMessage = String(root.getAttribute('data-l10n-invalid-access-mode') || 'Invalid access mode.')
	const incompleteConfigMessage = String(root.getAttribute('data-l10n-incomplete-config') || 'Embed configuration is incomplete.')
	const notEmbeddedMessage = String(root.getAttribute('data-l10n-not-embedded') || 'This page creates a pad only inside the page that embeds it.')
	const unansweredMessage = String(root.getAttribute('data-l10n-unanswered') || 'Nextcloud did not answer. The pad may have been created anyway; look in the folder before you try again.')
	const failedMessage = String(root.getAttribute('data-l10n-failed') || 'Pad creation failed.')
	const noUrlMessage = String(root.getAttribute('data-l10n-no-url') || 'The server did not say where to load this pad from.')
	const tooManyMessage = String(root.getAttribute('data-l10n-too-many') || 'Too many requests. Try again later.')
	const loggedOutMessage = String(root.getAttribute('data-l10n-logged-out') || 'Your Nextcloud session has ended. Log in to Nextcloud again, then reload this page.')
	const staleTokenMessage = String(root.getAttribute('data-l10n-stale-token') || 'Reload the page and try again.')
	const loadingNode = root.querySelector('[data-epnc-embed-create-loading]')
	const errorNode = root.querySelector('[data-epnc-embed-create-error]')
	const errorMessageNode = root.querySelector('[data-epnc-embed-create-error-message]')

	const requestToken = () => ocRequestToken(templateRequestToken)

	// As the browser spells them, so that one origin written two ways is one.
	const allowedOrigins = new Set([window.location.origin])
	for (const entry of String(root.getAttribute('data-trusted-origins') || '').split(' ')) {
		try {
			allowedOrigins.add(new URL(entry).origin)
		} catch {
			// No page has an address the browser cannot read.
		}
	}

	/**
	 * Post an `epnc:*` event to the host page that's embedding this iframe.
	 *
	 * The page cannot always tell which of the allowed origins embeds it, so
	 * it addresses each; never `*`, as the pad ID of a public pad is the
	 * right to edit it.
	 */
	const postHostMessage = (type, payload) => {
		for (const origin of allowedOrigins) {
			window.parent.postMessage(Object.assign({ type }, payload || {}), origin)
		}
	}

	const showError = (message) => {
		if (loadingNode instanceof HTMLElement) {
			loadingNode.hidden = true
		}
		if (errorMessageNode instanceof HTMLElement) {
			errorMessageNode.textContent = message
		}
		if (errorNode instanceof HTMLElement) {
			errorNode.hidden = false
		}
	}

	// A throttle's refusal works later, a 401 or 412 not at all: each gets
	// the sentence that says what helps, not "Pad creation failed." or what
	// came back.
	const refusalMessage = (error) => {
		if (isThrottled(error)) {
			return tooManyMessage
		}
		if (isLoggedOut(error)) {
			return loggedOutMessage
		}
		return isPreconditionFailed(error) ? staleTokenMessage : null
	}

	/**
	 * Emit a structured `epnc:create-failed` event AND render the inline error,
	 * both with the same message.
	 *
	 * The host contract is in docs/architecture.md (the create flow);
	 * `reason` in short:
	 *   - 'invalid' — client-side validation failed
	 *   - 'conflict' — a 409
	 *   - 'server' — refused with another 4xx, this app's own 5xx, or a success
	 *     the page cannot use (the pad exists then)
	 *   - 'network' — no answer from this app; the pad may exist
	 * `code` and `retryable` are the server's, `null` and `false` without.
	 */
	const failCreate = (reason, message, status, answer = null) => {
		showError(message)
		postHostMessage('epnc:create-failed', {
			reason,
			status: typeof status === 'number' ? status : null,
			message,
			code: answer && typeof answer.code === 'string' ? answer.code : null,
			retryable: Boolean(answer) && answer.retryable === true,
		})
	}

	const readLauncherParams = () => {
		const params = new URL(window.location.href).searchParams
		return {
			name: String(params.get('name') || '').trim(),
			accessMode: String(params.get('accessMode') || DEFAULT_PAD_ACCESS_MODE).trim(),
		}
	}

	/** Where to go on this origin, or null for an embed_url the page cannot follow. */
	const redirectTargetOf = (value) => {
		const target = typeof value === 'string' ? value.trim() : ''
		if (target === '') {
			return null
		}
		try {
			const url = new URL(target, window.location.origin)
			// The URL as checked, not its path: resolved again, a path such
			// as "//other.example/" leads to another host.
			return url.origin === window.location.origin ? url.href : null
		} catch {
			return null
		}
	}

	const run = async () => {
		// Loading this launcher can create a pad in the signed-in user's account.
		// Requiring a frame prevents ordinary links from triggering creation;
		// frame-ancestors restricts which origins may embed it, but does not
		// block a page opened on its own.
		// @see https://w3c.github.io/webappsec-csp/#directive-frame-ancestors
		if (window.parent === window) {
			showError(notEmbeddedMessage)
			return
		}
		if (!Number.isFinite(parentFolderId) || parentFolderId <= 0 || createByParentUrl === '' || requestToken() === '') {
			failCreate('invalid', incompleteConfigMessage)
			return
		}

		const { name, accessMode } = readLauncherParams()
		if (name === '') {
			failCreate('invalid', missingNameMessage)
			return
		}
		if (!isPadAccessMode(accessMode)) {
			failCreate('invalid', invalidAccessModeMessage)
			return
		}

		const body = new URLSearchParams()
		body.set('parentFolderId', String(parentFolderId))
		body.set('name', name)
		body.set('accessMode', accessMode)

		// Step 1: server-side create. A write, so it has no time limit (see
		// fetchJsonWithTimeout()): cut short, it would go on creating with
		// nobody told, and a second try would meet the file it made. A slow
		// create is not a failed one.
		let data
		try {
			data = await fetchJson(createByParentUrl, {
				method: 'POST',
				headers: {
					'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
					requesttoken: requestToken(),
				},
				body: body.toString(),
			}, { timeoutMs: null, fallbackMessage: failedMessage })
		} catch (error) {
			const status = (error && typeof error.status === 'number') ? error.status : null
			const unanswered = isUnanswered(error)
			const message = refusalMessage(error)
				?? (!unanswered && error instanceof Error && error.message ? error.message : failedMessage)
			// Refused, even if the body then broke off: no pad was made.
			if (status !== null && status >= 400 && status < 500) {
				failCreate(status === 409 ? 'conflict' : 'server', message, status, error)
				return
			}
			// No answer from this app: whether the pad was made is not known.
			if (status === null || unanswered) {
				failCreate('network', unansweredMessage, status)
				return
			}
			// This app's own 5xx, rolled back as far as it could.
			failCreate('server', message, status, error)
			return
		}

		// Step 2: validate the server's response shape *and* the redirect
		// target before emitting success. A malformed or cross-origin
		// embed_url is a server-side bug, not a network failure — and we
		// must not announce success only to then announce failure to the
		// same host listener, which would leave them with contradictory
		// signals.
		const redirectTarget = redirectTargetOf(data && data.embed_url)
		if (redirectTarget === null) {
			failCreate('server', noUrlMessage)
			return
		}

		// Step 3: announce success once everything is definitively OK, then
		// navigate. Notify *before* the redirect: once we replace the iframe
		// location the host loses its handle on this script.
		postHostMessage('epnc:create-succeeded', {
			embed_url: data.embed_url,
			file_id: typeof data.file_id === 'number' ? data.file_id : null,
			pad_id: typeof data.pad_id === 'string' ? data.pad_id : '',
			access_mode: typeof data.access_mode === 'string' ? data.access_mode : '',
		})
		window.location.replace(redirectTarget)
	}

	void run()
})()
