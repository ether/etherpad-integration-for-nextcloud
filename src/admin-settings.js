import { APP_ID } from './lib/constants.js'
import { isLoggedOut, isPreconditionFailed } from './lib/fetch-helpers.js'
import { handFocusTo } from './lib/hand-focus.js'
import { n } from './lib/oc-compat.js'

(function () {
	'use strict'

	const root = document.getElementById('etherpad-nextcloud-admin-settings')
	const form = document.getElementById('etherpad-nextcloud-admin-form')
	const statusNode = document.getElementById('etherpad-nextcloud-admin-status')
	const diagnosticsTarget = document.getElementById('etherpad-nextcloud-diagnostics-status')
	const connectionTarget = document.getElementById('etherpad-nextcloud-connection-status')
	const saveButton = form ? form.querySelector('button[type="submit"]') : null
	const healthButton = document.getElementById('etherpad-nextcloud-health-check')
	const consistencyButton = document.getElementById('etherpad-nextcloud-consistency-check')
	const settlePendingButton = document.getElementById('etherpad-nextcloud-settle-pending')
	const pendingActions = document.getElementById('etherpad-nextcloud-pending-actions')
	const pendingCountNode = document.getElementById('etherpad-nextcloud-pending-count')
	const vanishedNode = document.getElementById('etherpad-nextcloud-vanished')
	const vanishedList = document.getElementById('etherpad-nextcloud-vanished-list')
	const vanishedShownNode = document.getElementById('etherpad-nextcloud-vanished-shown')
	const deleteVanishedButton = document.getElementById('etherpad-nextcloud-delete-vanished')
	const allowExternalCheckbox = form ? form.querySelector('input[name="allow_external_pads"]') : null
	const protectedPadsCheckbox = form ? form.querySelector('input[name="enable_protected_pads"]') : null
	const publicPadsCheckbox = form ? form.querySelector('input[name="enable_public_pads"]') : null
	const padTypesNoneHint = document.getElementById('pad-types-none-hint')
	const allowlistRow = document.getElementById('external-pad-allowlist-row')
	const allowlistHint = document.getElementById('external-pad-allowlist-hint')
	const allowlistTextarea = document.getElementById('external-pad-allowlist')
	const templateListNode = document.getElementById('epnc-template-list')
	const templateEmptyNode = document.getElementById('epnc-template-empty')
	const templateFileInput = document.getElementById('epnc-template-file')
	const templateUploadButton = document.getElementById('epnc-template-upload')
	const templateStatusNode = document.getElementById('epnc-template-status')
	const fieldNodes = {
		etherpad_host: form.querySelector('[name="etherpad_host"]'),
		etherpad_api_host: form.querySelector('[name="etherpad_api_host"]'),
		etherpad_cookie_domain: form.querySelector('[name="etherpad_cookie_domain"]'),
		etherpad_api_key: form.querySelector('[name="etherpad_api_key"]'),
		sync_interval_seconds: form.querySelector('[name="sync_interval_seconds"]'),
		external_pad_allowlist: form.querySelector('[name="external_pad_allowlist"]'),
		trusted_embed_origins: form.querySelector('[name="trusted_embed_origins"]'),
	}

	if (!root || !form || !statusNode || !saveButton || !healthButton) {
		return
	}

	const saveUrl = root.getAttribute('data-save-url') || ''
	const healthUrl = root.getAttribute('data-health-url') || ''
	const consistencyUrl = root.getAttribute('data-consistency-url') || ''
	const settlePendingUrl = root.getAttribute('data-settle-pending-url') || ''
	const deleteVanishedUrl = root.getAttribute('data-delete-vanished-url') || ''
	const deleteAllVanishedUrl = root.getAttribute('data-delete-all-vanished-url') || ''
	const forgetVanishedUrl = root.getAttribute('data-forget-vanished-url') || ''
	const l10n = {
		saving: root.getAttribute('data-l10n-saving') || 'Saving settings...',
		saved: root.getAttribute('data-l10n-saved') || 'Settings saved.',
		checking: root.getAttribute('data-l10n-checking') || 'Testing Etherpad connection...',
		settleRunning: root.getAttribute('data-l10n-settle-running') || 'Checking pending pads...',
		consistencyRunning: root.getAttribute('data-l10n-consistency-running') || 'Running consistency check...',
		consistencyOk: root.getAttribute('data-l10n-consistency-ok') || 'Consistency check successful. No issues found.',
		requestFailed: root.getAttribute('data-l10n-request-failed') || 'Request failed.',
		loggedOut: root.getAttribute('data-l10n-logged-out') || 'Your session has ended. Reload the page to log in again.',
		staleToken: root.getAttribute('data-l10n-stale-token') || 'Reload the page and try again.',
		savingFailed: root.getAttribute('data-l10n-saving-failed') || 'Failed to save settings.',
		healthFailed: root.getAttribute('data-l10n-health-failed') || 'Etherpad connection test failed.',
		consistencyFailed: root.getAttribute('data-l10n-consistency-failed') || 'Consistency check failed.',
		pendingDeleteLabel: root.getAttribute('data-l10n-pending-delete-label') || 'Pending pads: {count}',
		settleFailed: root.getAttribute('data-l10n-settle-failed') || 'Pending pad check failed.',
		vanishedShown: root.getAttribute('data-l10n-vanished-shown') || 'Showing {shown} of {total}:',
		deleteVanishedRunning: root.getAttribute('data-l10n-delete-vanished-running') || 'Marking the pads of the vanished files for deletion...',
		deleteVanishedFailed: root.getAttribute('data-l10n-delete-vanished-failed') || 'Could not delete the pads of all vanished files. Some may be marked for deletion already: check the list again.',
		deleteVanishedOneFailed: root.getAttribute('data-l10n-delete-vanished-one-failed') || 'Could not delete the pad of the vanished file. It may be marked for deletion already: check the list again.',
		vanishedDeleteOne: root.getAttribute('data-l10n-vanished-delete-one') || 'Delete',
		vanishedForgetOne: root.getAttribute('data-l10n-vanished-forget-one') || 'Forget',
		vanishedDeleteLabel: root.getAttribute('data-l10n-vanished-delete-label') || 'Delete pad {pad}',
		vanishedForgetLabel: root.getAttribute('data-l10n-vanished-forget-label') || 'Forget pad {pad}',
		deleteVanishedOneConfirm: root.getAttribute('data-l10n-delete-vanished-one-confirm') || 'Delete the pad {pad}? Etherpad deletes it for good.',
		forgetVanishedConfirm: root.getAttribute('data-l10n-forget-vanished-confirm') || 'Take {pad} off this list and leave it in Etherpad? The app never cleans it up after that, and anyone with its link can still open it.',
		forgetVanishedFailed: root.getAttribute('data-l10n-forget-vanished-failed') || 'Could not forget the pad of the vanished file. The app may have forgotten it already: check the list again.',
		deleteVanishedOneRunning: root.getAttribute('data-l10n-delete-vanished-one-running') || 'Marking the pad for deletion...',
		forgetVanishedRunning: root.getAttribute('data-l10n-forget-vanished-running') || 'Forgetting the pad...',
		templateUploading: root.getAttribute('data-l10n-template-uploading') || 'Uploading template...',
		templateDelete: root.getAttribute('data-l10n-template-delete') || 'Delete',
		templateTooLarge: root.getAttribute('data-l10n-template-too-large') || 'Template file is too large.',
		templateDeleteLabel: root.getAttribute('data-l10n-template-delete-label') || 'Delete template {name}',
		templateConfirmDelete: root.getAttribute('data-l10n-template-confirm-delete') || 'Delete this template for everyone?',
		templateConfirmReplace: root.getAttribute('data-l10n-template-confirm-replace') || 'Replace the existing template of that name?',
	}
	const templatesUrl = root.getAttribute('data-templates-url') || ''
	const templatesDeleteUrl = root.getAttribute('data-templates-delete-url') || ''

	if (saveUrl === '' || healthUrl === '' || consistencyUrl === '' || settlePendingUrl === '') {
		return
	}

	function updateExternalSettingsVisibility() {
		const enabled = !!(allowExternalCheckbox && allowExternalCheckbox.checked)
		if (allowlistRow) {
			allowlistRow.style.display = enabled ? '' : 'none'
		}
		if (allowlistHint) {
			allowlistHint.style.display = enabled ? '' : 'none'
		}
		if (allowlistTextarea instanceof HTMLTextAreaElement) {
			allowlistTextarea.disabled = !enabled
			if (!enabled) {
				allowlistTextarea.classList.remove('ep-input-error')
				const errorNode = form.querySelector('[data-field-error="external_pad_allowlist"]')
				if (errorNode instanceof HTMLElement) {
					errorNode.textContent = ''
					errorNode.classList.remove('is-visible')
				}
			}
		}
	}

	function updatePadTypesHint() {
		const noneEnabled = !!(protectedPadsCheckbox && publicPadsCheckbox)
			&& !protectedPadsCheckbox.checked
			&& !publicPadsCheckbox.checked
		if (padTypesNoneHint instanceof HTMLElement) {
			// Write the text instead of toggling visibility: a live region only
			// announces content changes, and an element returning from
			// `display: none` reads as initial content. `.ep-field-hint:empty`
			// collapses the empty paragraph, so it looks the same.
			const message = noneEnabled ? (padTypesNoneHint.dataset.message || '') : ''
			// Rewriting the same text would announce it again on load.
			if (padTypesNoneHint.textContent !== message) {
				padTypesNoneHint.textContent = message
			}
		}
	}

	function getPayload() {
		const data = new FormData(form)
		return {
			etherpad_host: String(data.get('etherpad_host') || '').trim(),
			etherpad_api_host: String(data.get('etherpad_api_host') || '').trim(),
			etherpad_cookie_domain: String(data.get('etherpad_cookie_domain') || '').trim(),
			etherpad_api_key: String(data.get('etherpad_api_key') || '').trim(),
			sync_interval_seconds: Number(data.get('sync_interval_seconds') || 120),
			delete_pad_with_file: data.has('delete_pad_with_file'),
			enable_protected_pads: data.has('enable_protected_pads'),
			allow_legacy_protected_import: data.has('allow_legacy_protected_import'),
			enable_public_pads: data.has('enable_public_pads'),
			allow_external_pads: data.has('allow_external_pads'),
			external_pad_allowlist: String(data.get('external_pad_allowlist') || ''),
			trusted_embed_origins: String(data.get('trusted_embed_origins') || ''),
		}
	}

	// Writing a status touches only its own area, so a late response cannot
	// wipe out the other action's result.
	function setStatus(message, state, node = statusNode) {
		if (!(node instanceof HTMLElement)) {
			return
		}
		node.textContent = message
		node.classList.remove('ep-status-success', 'ep-status-warning', 'ep-status-error')
		if (state === 'success' || state === 'warning' || state === 'error') {
			node.classList.add(`ep-status-${state}`)
		}
	}

	// Starting one does clear the other: its result predates this action and
	// would be read as belonging to it. The template status is its own group —
	// uploading a template makes neither a connection test nor a save result
	// stale, and vice versa.
	function beginStatus(message, node = statusNode) {
		const group = node === templateStatusNode
			? [templateStatusNode]
			: [statusNode, diagnosticsTarget, connectionTarget]
		for (const other of group) {
			// While a save runs, its line says why the button is disabled.
			const saveRuns = other === statusNode && saveButton.disabled
			if (other instanceof HTMLElement && other !== node && !saveRuns) {
				other.textContent = ''
				other.classList.remove('ep-status-success', 'ep-status-warning', 'ep-status-error')
			}
		}
		setStatus(message, null, node)
	}

	// Higher wins when two checks land on the same field, so a problem is
	// never hidden by a passing verdict that happened to come later.
	const CHECK_SEVERITY = { skipped: 0, ok: 1, warning: 2 }

	function clearConnectionChecks() {
		for (const slot of document.querySelectorAll('[data-check-result]')) {
			slot.textContent = ''
			slot.className = 'ep-check-result'
			delete slot.dataset.checkStatus
		}
	}

	// Each result is shown in the slot the page has for its field: a green
	// tick where things are fine, the message itself where they are not.
	function renderConnectionChecks(checks) {
		if (!Array.isArray(checks)) {
			return
		}
		for (const check of checks) {
			if (!check || typeof check.label !== 'string') {
				continue
			}
			const status = String(check.status || 'skipped')
			const detail = typeof check.detail === 'string' ? check.detail : ''
			const slot = check.field
				? document.querySelector(`[data-check-result="${CSS.escape(String(check.field))}"]`)
				: null
			if (!(slot instanceof HTMLElement)) {
				continue
			}
			const shown = slot.dataset.checkStatus
			if (shown && (CHECK_SEVERITY[shown] ?? 0) > (CHECK_SEVERITY[status] ?? 0)) {
				continue
			}
			slot.dataset.checkStatus = status
			slot.className = `ep-check-result ep-check-${status}`
			// A passing field needs no prose — the tick and the label say it.
			// A failing one needs the reason right there.
			slot.textContent = status === 'ok' ? check.label : (detail || check.label)
		}
	}

	// Shared templates: an admin uploads .pad files that everyone then sees as
	// tiles in Nextcloud's picker.
	function renderTemplates(templates) {
		if (!(templateListNode instanceof HTMLElement)) {
			return
		}
		templateListNode.replaceChildren()
		const list = Array.isArray(templates) ? templates : []
		showTemplateEmptyState(list.length === 0)
		for (const template of list) {
			if (!template || typeof template.name !== 'string') {
				continue
			}
			templateListNode.appendChild(buildTemplateRow(template.name))
		}
	}

	function buildTemplateRow(name) {
		const row = document.createElement('li')
		row.className = 'ep-template-row'

		const label = document.createElement('span')
		label.className = 'ep-template-name'
		label.textContent = name
		row.appendChild(label)

		const remove = document.createElement('button')
		remove.type = 'button'
		remove.textContent = l10n.templateDelete
		// The visible label repeats on every row, so the accessible name has to
		// carry the name of the template this one removes.
		remove.setAttribute('aria-label', l10n.templateDeleteLabel.replace('{name}', () => name))
		remove.addEventListener('click', () => {
			if (!window.confirm(l10n.templateConfirmDelete)) {
				return
			}
			void deleteTemplate(name)
		})
		row.appendChild(remove)
		return row
	}

	function showTemplateEmptyState(visible) {
		if (templateEmptyNode instanceof HTMLElement) {
			templateEmptyNode.style.display = visible ? '' : 'none'
		}
	}

	// Every upload and delete starts another listing while the first may still
	// be in flight. Without this the slower answer wins whenever it happens to
	// arrive last, putting a deleted template back on the page or replacing a
	// fresh result with an old error.
	let templateListGeneration = 0

	async function loadTemplates() {
		if (templatesUrl === '' || !(templateListNode instanceof HTMLElement)) {
			return
		}
		const generation = ++templateListGeneration
		const isCurrent = () => generation === templateListGeneration

		// "No shared templates yet" is an answer, and we do not have one until
		// the request comes back — showing it next to an error would claim the
		// list is empty when we simply could not read it.
		showTemplateEmptyState(false)
		try {
			const response = await fetch(templatesUrl, {
				credentials: 'same-origin',
				headers: { requesttoken: String(OC.requestToken || '') },
			})
			const data = await readJsonResponse(response)
			if (!isCurrent()) {
				return
			}
			renderTemplates(data.templates)
		} catch (error) {
			if (!isCurrent()) {
				return
			}
			showTemplateEmptyState(false)
			setStatus(failureText(error, l10n.requestFailed), 'error', templateStatusNode)
		}
	}

	// The same limit the server enforces. Without it a mis-picked large file is
	// read into memory and posted, only to hit post_max_size or the memory
	// limit — a failure that says nothing, instead of the sentence below.
	const MAX_TEMPLATE_BYTES = 2 * 1024 * 1024

	async function uploadTemplate(file, replace = false) {
		if (typeof file.size === 'number' && file.size > MAX_TEMPLATE_BYTES) {
			setStatus(l10n.templateTooLarge, 'error', templateStatusNode)
			return
		}
		beginStatus(l10n.templateUploading, templateStatusNode)
		try {
			const content = await file.text()
			const data = await postJsonBody(templatesUrl, { name: file.name, content, replace })
			setStatus(String(data.message || ''), 'success', templateStatusNode)
			await loadTemplates()
		} catch (error) {
			// The server refuses to overwrite unless asked, so a name that is
			// already taken comes back as a question rather than a failure.
			if (!replace && error && error.field === 'template_exists') {
				if (window.confirm(l10n.templateConfirmReplace)) {
					await uploadTemplate(file, true)
					return
				}
				setStatus('', null, templateStatusNode)
				return
			}
			setStatus(failureText(error, l10n.requestFailed), 'error', templateStatusNode)
		}
	}

	async function deleteTemplate(name) {
		try {
			const data = await postJson(templatesDeleteUrl, { name })
			setStatus(String(data.message || ''), 'success', templateStatusNode)
			await loadTemplates()
		} catch (error) {
			setStatus(failureText(error, l10n.requestFailed), 'error', templateStatusNode)
		}
	}

	function clearFieldErrors() {
		Object.keys(fieldNodes).forEach((field) => {
			const input = fieldNodes[field]
			if (input instanceof HTMLElement) {
				input.classList.remove('ep-input-error')
			}
			const errorNode = form.querySelector(`[data-field-error="${field}"]`)
			if (errorNode instanceof HTMLElement) {
				errorNode.textContent = ''
				errorNode.classList.remove('is-visible')
			}
		})
	}

	function showFieldError(field, message) {
		if (!field || !message) {
			return
		}
		const input = fieldNodes[field]
		if (input instanceof HTMLElement) {
			input.classList.add('ep-input-error')
		}
		const errorNode = form.querySelector(`[data-field-error="${field}"]`)
		if (errorNode instanceof HTMLElement) {
			errorNode.textContent = message
			errorNode.classList.add('is-visible')
		}
		if (input instanceof HTMLElement && typeof input.focus === 'function') {
			input.focus()
		}
	}

	const bindingCounts = { pendingDeletes: 0 }

	// Only the counts a response carries; one that carries none leaves the
	// panel as it was rather than repainting it from what this page assumed.
	// The health check and the pending pad check name them the same.
	function updateBindingCounts(data) {
		const counts = {}
		if (typeof data.pending_delete_count !== 'undefined') {
			counts.pendingDeletes = data.pending_delete_count
		}
		if (Object.keys(counts).length === 0) {
			return
		}
		for (const [key, value] of Object.entries(counts)) {
			bindingCounts[key] = Number.isFinite(Number(value)) ? Number(value) : 0
		}
		if (pendingActions instanceof HTMLElement) {
			pendingActions.style.display = bindingCounts.pendingDeletes > 0 ? '' : 'none'
		}
		if (pendingCountNode instanceof HTMLElement) {
			pendingCountNode.textContent = l10n.pendingDeleteLabel.replace('{count}', String(bindingCounts.pendingDeletes))
		}
		// The check deletes a pad only once its file is gone for good, and
		// nothing here is more than a nudge to the job that does the same.
		if (settlePendingButton instanceof HTMLButtonElement) {
			settlePendingButton.disabled = vanishedBusy || bindingCounts.pendingDeletes <= 0
		}
	}

	/** A failure answered over HTTP: the app's own sentence, or one of the page's. */
	class AdminResponseError extends Error {}

	/**
	 * The sentence for a failed action: what the response said, else the
	 * action's own. When the network fails, the browser's error speaks the
	 * browser's language, not the admin's.
	 */
	function failureText(error, fallback) {
		return error instanceof AdminResponseError ? error.message : fallback
	}

	// One place decides what a response means, so a caller cannot forget to
	// look at the status or at `ok` in the body.
	async function readJsonResponse(response) {
		// The status of a 401 or 412 says all there is to say, even when the
		// body breaks off.
		if (isLoggedOut(response)) {
			throw new AdminResponseError(l10n.loggedOut)
		}
		if (isPreconditionFailed(response)) {
			throw new AdminResponseError(l10n.staleToken)
		}
		let data = null
		const responseText = await response.text()
		try {
			data = responseText !== '' ? JSON.parse(responseText) : null
		} catch (error) {
			data = null
		}

		if (!response.ok || !data || data.ok !== true) {
			// Only our own JSON is quoted: another body came from something
			// between the browser and the app, and showing its markup reads
			// as an app failure. The status says more than the markup does.
			const message = (data && data.message)
				? String(data.message)
				: `${l10n.requestFailed} (HTTP ${response.status})`
			const err = new AdminResponseError(message)
			err.field = (data && typeof data.field === 'string') ? data.field : ''
			throw err
		}

		return data
	}

	/**
	 * POST a JSON body. Used for the template upload, where URL-encoding a
	 * whole file would inflate it several times over.
	 */
	async function postJsonBody(url, payload) {
		const response = await fetch(url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				requesttoken: String(OC.requestToken || ''),
			},
			body: JSON.stringify(payload),
		})
		return readJsonResponse(response)
	}

	async function postJson(url, payload) {
		const body = new URLSearchParams()
		Object.keys(payload).forEach((key) => {
			body.set(key, String(payload[key]))
		})

		const response = await fetch(url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
				requesttoken: String(OC.requestToken || ''),
			},
			body: body.toString(),
		})

		return readJsonResponse(response)
	}

	// An answer shows its results at the fields only if the save or test
	// started last sent the same values. Of several tests, only the newest
	// counts.
	let lastSentValues = ''
	let connectionTestGeneration = 0

	form.addEventListener('submit', async (event) => {
		event.preventDefault()
		// One save at a time: two could be stored in either order. While the
		// button is disabled, Enter in a field does not save either.
		saveButton.disabled = true
		const payload = getPayload()
		const values = JSON.stringify(payload)
		lastSentValues = values
		const isCurrent = () => values === lastSentValues
		clearFieldErrors()
		// Verdicts describe the values of the previous run: keeping them up
		// while this one is in flight puts a green tick next to a field that
		// is being changed, and a failed save would leave them there.
		clearConnectionChecks()
		beginStatus(l10n.saving)
		try {
			const data = await postJson(saveUrl, payload)
			if (isCurrent()) {
				renderConnectionChecks(data.checks)
			}
			const versionSuffix = data && data.api_version ? ` api=${String(data.api_version)}` : ''
			setStatus(`${String(data.message || l10n.saved)}${versionSuffix}`, 'success')
		} catch (error) {
			if (isCurrent() && error && typeof error.field === 'string' && error.field !== '') {
				showFieldError(error.field, error.message || l10n.savingFailed)
			}
			setStatus(failureText(error, l10n.savingFailed), 'error')
		} finally {
			saveButton.disabled = false
		}
	})

	healthButton.addEventListener('click', async () => {
		const payload = getPayload()
		const values = JSON.stringify(payload)
		lastSentValues = values
		const generation = ++connectionTestGeneration
		const isCurrent = () => generation === connectionTestGeneration && values === lastSentValues
		clearFieldErrors()
		clearConnectionChecks()
		beginStatus(l10n.checking, connectionTarget)
		try {
			const data = await postJson(healthUrl, payload)
			if (!isCurrent()) {
				return
			}
			updateBindingCounts(data)
			renderConnectionChecks(data.checks)
			const needsAttention = Array.isArray(data.checks)
				&& data.checks.some((check) => check && check.status === 'warning')
			setStatus(String(data.message), needsAttention ? 'warning' : 'success', connectionTarget)
		} catch (error) {
			if (!isCurrent()) {
				return
			}
			if (error && typeof error.field === 'string' && error.field !== '') {
				showFieldError(error.field, error.message || l10n.healthFailed)
			}
			setStatus(failureText(error, l10n.healthFailed), 'error', connectionTarget)
		}
	})

	if (consistencyButton instanceof HTMLElement) {
		consistencyButton.addEventListener('click', async () => {
			clearFieldErrors()
			beginStatus(l10n.consistencyRunning, diagnosticsTarget)
			setVanishedBusy(true)
			try {
				const data = await postJson(consistencyUrl, {})
				const vanishedFile = Number(data.vanished_file_count || 0)
				const message = `${String(data.message || l10n.consistencyOk)} vanished_file=${String(vanishedFile)}`
				setStatus(message, vanishedFile > 0 ? 'error' : 'success', diagnosticsTarget)
				updateBindingCounts(data)
				showVanished(data.samples && data.samples.vanished_files, vanishedFile)
			} catch (error) {
				setStatus(failureText(error, l10n.consistencyFailed), 'error', diagnosticsTarget)
			} finally {
				setVanishedBusy(false)
			}
		})
	}

	// All of them, not only those listed: what the confirmation names, and
	// what deleting them all is held to.
	let vanishedTotal = 0
	// One request for the list or the pads that wait at a time - a check,
	// an action, the check of pending pads: while one is under way their
	// buttons are disabled. Two under way could answer in either order, and
	// the later answer need not be the later state - a check started after
	// an action can still read the list before the action changed it, and
	// a pending check can count before an action marked.
	let vanishedBusy = false

	/**
	 * The pads of files gone without a deletion the app saw, which it
	 * leaves in place: the first of them listed, with how many there are,
	 * so an admin can tell whether to delete them all - and each one with
	 * its own way to be deleted, or, a public one, forgotten and left in
	 * Etherpad. From the consistency check, or an action's answer, which
	 * carries the list as it is after the action.
	 */
	function showVanished(rows, total) {
		if (!(vanishedNode instanceof HTMLElement) || !(vanishedList instanceof HTMLElement)) {
			return
		}
		const listed = (Array.isArray(rows) ? rows : [])
			.filter((row) => row && typeof row.pad_id === 'string')
		const items = listed.map(vanishedItem)
		vanishedTotal = Math.max(Number.isFinite(Number(total)) ? Number(total) : 0, items.length)
		// As with a row's own button; of a list shown in part only the rest could say.
		if (deleteVanishedButton instanceof HTMLElement) {
			const noneToDelete = vanishedTotal === items.length && listed.every((row) => row.can_delete === false)
			deleteVanishedButton.style.display = noneToDelete ? 'none' : ''
		}
		vanishedList.replaceChildren(...items)
		if (vanishedShownNode instanceof HTMLElement) {
			vanishedShownNode.textContent = l10n.vanishedShown
				.replace('{shown}', String(items.length))
				.replace('{total}', String(vanishedTotal))
		}
		vanishedNode.style.display = vanishedTotal > 0 ? '' : 'none'
	}

	function setVanishedBusy(busy) {
		vanishedBusy = busy
		const buttons = vanishedNode instanceof HTMLElement ? [...vanishedNode.querySelectorAll('button')] : []
		if (consistencyButton instanceof HTMLButtonElement) {
			buttons.push(consistencyButton)
		}
		for (const button of buttons) {
			button.disabled = busy
		}
		// With nothing waiting it stays disabled, busy or not.
		if (settlePendingButton instanceof HTMLButtonElement) {
			settlePendingButton.disabled = busy || bindingCounts.pendingDeletes <= 0
		}
	}

	/**
	 * The list as the server has it now, and the pads that wait, after an
	 * action that failed: it may have done part of what it was asked, and
	 * what it marked then waits to be checked. Should this fail too, both
	 * stay as they were, and the next check shows them.
	 */
	async function refreshVanished() {
		try {
			const data = await postJson(consistencyUrl, {})
			updateBindingCounts(data)
			showVanished(data.samples && data.samples.vanished_files, data.vanished_file_count)
		} catch {
			// The action's failure stands in the status line.
		}
	}

	/**
	 * An action's answer in the diagnostics line, with the counts it
	 * carries: a success when it did what was asked, a warning when it did
	 * not, or not all of it - deleting switched off, say.
	 */
	function reportAction(data, keys, done) {
		const details = keys
			.filter((key) => typeof data[key] !== 'undefined')
			.map((key) => `${key}=${String(data[key])}`)
		const suffix = details.length > 0 ? ` ${details.join(' | ')}` : ''
		setStatus(`${String(data.message || 'OK')}${suffix}`, done ? 'success' : 'warning', diagnosticsTarget)
	}

	/**
	 * A vanished-files action, once the admin confirms: its answer
	 * reported, the list drawn as the answer carries it, and the focus
	 * handed on, since the button clicked went with the old list.
	 */
	async function runVanishedAction(url, payload, { confirm, running, failed, keys, done }) {
		if (!window.confirm(confirm)) {
			return
		}
		setVanishedBusy(true)
		clearFieldErrors()
		beginStatus(running, diagnosticsTarget)
		try {
			const data = await postJson(url, payload)
			updateBindingCounts(data)
			reportAction(data, keys, done(data))
			showVanished(data.samples && data.samples.vanished_files, data.vanished_file_count)
		} catch (error) {
			setStatus(failureText(error, failed), 'error', diagnosticsTarget)
			await refreshVanished()
		} finally {
			setVanishedBusy(false)
		}
		handFocusTo(vanishedList, diagnosticsTarget)
	}

	function vanishedItem(row) {
		const item = document.createElement('li')
		const label = document.createElement('span')
		label.className = 'epnc-vanished-pad'
		const mode = typeof row.access_mode === 'string' ? `${row.access_mode}, ` : ''
		// As text: a pad id is data, never markup.
		label.textContent = `${row.pad_id} (${mode}fileid ${String(row.file_id)})`
		item.append(label)
		const fileId = Number(row.file_id)
		if (!Number.isInteger(fileId) || fileId <= 0) {
			return item
		}
		// A function, not the id itself: a replacement string reads `$&`,
		// `$'` and the like, and a group pad's id carries a `$`.
		const withPad = (text) => text.replace('{pad}', () => row.pad_id)
		const actions = []
		// A pad the app leaves in Etherpad offers no Delete it would not do.
		if (row.can_delete !== false) {
			actions.push({ url: deleteVanishedUrl, text: l10n.vanishedDeleteOne, label: l10n.vanishedDeleteLabel, confirm: l10n.deleteVanishedOneConfirm, running: l10n.deleteVanishedOneRunning, failed: l10n.deleteVanishedOneFailed, doneKey: 'marked' })
		}
		// Only a public pad is forgotten (docs/deleting-pads.md says why).
		if (row.access_mode === 'public') {
			actions.push({ url: forgetVanishedUrl, text: l10n.vanishedForgetOne, label: l10n.vanishedForgetLabel, confirm: l10n.forgetVanishedConfirm, running: l10n.forgetVanishedRunning, failed: l10n.forgetVanishedFailed, doneKey: 'forgotten' })
		}
		for (const action of actions) {
			if (action.url === '') {
				continue
			}
			const button = document.createElement('button')
			button.type = 'button'
			button.disabled = vanishedBusy
			button.textContent = action.text
			button.setAttribute('aria-label', withPad(action.label))
			button.addEventListener('click', () => {
				void runVanishedAction(action.url, { fileId }, {
					confirm: withPad(action.confirm),
					running: action.running,
					failed: action.failed,
					keys: [action.doneKey, 'vanished_file_count', 'pending_delete_count'],
					done: (data) => Boolean(data[action.doneKey]),
				})
			})
			item.append(' ', button)
		}
		return item
	}

	if (deleteVanishedButton instanceof HTMLElement && deleteAllVanishedUrl !== '') {
		deleteVanishedButton.addEventListener('click', () => {
			const confirm = n(APP_ID,
				// TRANSLATORS: A vanished file is a .pad file that is gone from
				// Nextcloud without the app having seen it deleted. Ownpad is
				// the name of another Nextcloud app; keep it.
				'Delete the pad of %n vanished file? Etherpad deletes it for good. A public pad imported from a .pad file in Ownpad\'s format stays there and only leaves this list.',
				'Delete the pads of all %n vanished files? Etherpad deletes them for good. A public pad imported from a .pad file in Ownpad\'s format stays there and only leaves this list.',
				vanishedTotal)
			// The count the admin confirms is the count the server holds the
			// action to: a list grown since is not taken.
			void runVanishedAction(deleteAllVanishedUrl, { expected: vanishedTotal }, {
				confirm,
				running: l10n.deleteVanishedRunning,
				failed: l10n.deleteVanishedFailed,
				keys: ['marked', 'vanished_file_count', 'pending_delete_count'],
				done: (data) => Number(data.marked) > 0 && Number(data.vanished_file_count) === 0,
			})
		})
	}

	if (settlePendingButton instanceof HTMLElement) {
		settlePendingButton.addEventListener('click', async () => {
			clearFieldErrors()
			beginStatus(l10n.settleRunning, diagnosticsTarget)
			setVanishedBusy(true)
			try {
				const data = await postJson(settlePendingUrl, {})
				updateBindingCounts(data)
				// Nothing deleted while pads still wait - deleting switched off,
				// Etherpad refusing - is no success.
				reportAction(data, ['checked', 'settled', 'pending_delete_count'], Number(data.settled) > 0 || Number(data.pending_delete_count) === 0)
			} catch (error) {
				setStatus(failureText(error, l10n.settleFailed), 'error', diagnosticsTarget)
			} finally {
				setVanishedBusy(false)
			}
		})
	}

	if (templateUploadButton instanceof HTMLElement && templateFileInput instanceof HTMLInputElement) {
		templateUploadButton.addEventListener('click', () => {
			templateFileInput.click()
		})
		templateFileInput.addEventListener('change', () => {
			const file = templateFileInput.files && templateFileInput.files[0]
			if (file) {
				void uploadTemplate(file)
			}
			// Reset so picking the same file twice fires again.
			templateFileInput.value = ''
		})
		void loadTemplates()
	}

	if (allowExternalCheckbox) {
		allowExternalCheckbox.addEventListener('change', updateExternalSettingsVisibility)
	}
	updateExternalSettingsVisibility()

	for (const checkbox of [protectedPadsCheckbox, publicPadsCheckbox]) {
		if (checkbox) {
			checkbox.addEventListener('change', updatePadTypesHint)
		}
	}
	updatePadTypesHint()
})()
