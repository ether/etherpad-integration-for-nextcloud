/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * Copyright (c) 2026 Jacob Bühler
 */
import { readFileSync } from 'node:fs'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushAsyncWork } from './flush.js'

const MODULE = '../../src/admin-settings.js'

const setupAdminDom = () => {
	document.body.innerHTML = `
		<div id="etherpad-nextcloud-admin-settings"
			data-save-url="/save"
			data-health-url="/health"
			data-consistency-url="/consistency"
			data-settle-pending-url="/settle"
			data-delete-vanished-url="/delete-vanished"
			data-delete-all-vanished-url="/delete-all-vanished"
			data-forget-vanished-url="/forget-vanished"
			data-l10n-vanished-delete-label="Pad {pad} löschen"
			data-l10n-delete-vanished-one-confirm="Pad {pad} löschen?"
			data-l10n-forget-vanished-confirm="{pad} vergessen?"
			data-l10n-vanished-shown="{shown} von {total}:"
			data-l10n-saving="Saving..."
			data-l10n-saved="Saved."
			data-l10n-checking="Checking..."
			data-l10n-settle-running="Ausstehende Pads werden geprüft ..."
			data-l10n-delete-vanished-one-failed="Das Pad wurde nicht gelöscht."
			data-l10n-saving-failed="Einstellungen konnten nicht gespeichert werden."
			data-l10n-logged-out="Sitzung abgelaufen."
			data-l10n-stale-token="Seite neu laden."
			data-templates-url="/templates"
			data-templates-delete-url="/templates/delete"
			data-l10n-template-delete="Delete"
			data-l10n-template-delete-label="Vorlage {name} löschen"
			data-l10n-template-too-large="Template file is too large."
			data-l10n-template-confirm-delete="Delete this template for everyone?"
			data-l10n-template-confirm-replace="Replace the existing template of that name?">
			<form id="etherpad-nextcloud-admin-form">
				<input name="etherpad_host" value="https://pad.example.org">
				<span class="ep-check-result" data-check-result="etherpad_host"></span>
				<span class="ep-check-result" data-check-result="etherpad_cookie_domain"></span>
				<input name="etherpad_api_host" value="">
				<input name="etherpad_cookie_domain" value="">
				<input name="etherpad_api_key" value="">
				<span class="ep-field-error" data-field-error="etherpad_api_key"></span>
				<input name="sync_interval_seconds" value="120">
				<input type="checkbox" name="enable_protected_pads" checked>
				<input type="checkbox" name="enable_public_pads" checked>
				<input type="checkbox" name="allow_legacy_protected_import" checked>
				<p id="pad-types-none-hint" class="ep-field-hint" role="status" data-message="No pad type is enabled."></p>
				<input type="checkbox" name="delete_pad_with_file" checked>
				<input type="checkbox" name="allow_external_pads">
				<textarea name="external_pad_allowlist"></textarea>
				<textarea name="trusted_embed_origins"></textarea>
				<button type="submit">Save</button>
				<p id="etherpad-nextcloud-admin-status" class="ep-status"></p>
				<button type="button" id="etherpad-nextcloud-health-check">Test</button>
				<button type="button" id="etherpad-nextcloud-consistency-check">Check</button>
				<p id="etherpad-nextcloud-connection-status" class="ep-status"></p>
				<p id="etherpad-nextcloud-diagnostics-status" class="ep-status"></p>
				<div id="etherpad-nextcloud-vanished" style="display:none;">
					<p id="etherpad-nextcloud-vanished-shown"></p>
					<ul id="etherpad-nextcloud-vanished-list"></ul>
					<button type="button" id="etherpad-nextcloud-delete-vanished">Delete</button>
				</div>
				<div id="etherpad-nextcloud-pending-actions" style="display:none;">
					<button type="button" id="etherpad-nextcloud-settle-pending">Check</button>
					<span id="etherpad-nextcloud-pending-count"></span>
				</div>
				<ul id="epnc-template-list"></ul>
				<p id="epnc-template-empty"></p>
				<input type="file" id="epnc-template-file">
				<button type="button" id="epnc-template-upload">Upload</button>
				<p id="epnc-template-status" class="ep-status"></p>
			</form>
		</div>
	`
}

const saveStatus = () => document.getElementById('etherpad-nextcloud-admin-status')
const diagnosticsStatus = () => document.getElementById('etherpad-nextcloud-diagnostics-status')
const connectionStatus = () => document.getElementById('etherpad-nextcloud-connection-status')

/** The client only treats a body carrying `ok: true` as success. */
const okResponse = (body) => ({
	ok: true,
	status: 200,
	text: () => Promise.resolve(JSON.stringify({ ok: true, ...body })),
})

/**
 * The save posts form-encoded, so a boolean reaches the server as a string.
 * Picked by URL because loading the module fetches the template list first.
 */
const savedBody = (fetchMock) => {
	const call = fetchMock.mock.calls.find(([url]) => url === '/save')
	return call && call[1].body
}

const sentField = (fetchMock, name) =>
	new URLSearchParams(savedBody(fetchMock)).get(name)

/** A response the test resolves itself, to answer overlapping requests in the order it chooses. */
const deferred = () => {
	let resolve
	const promise = new Promise((r) => {
		resolve = r
	})
	return {
		promise,
		respond: (body) => resolve(okResponse(body)),
	}
}


describe('admin settings status areas', () => {
	beforeEach(async () => {
		vi.resetModules()
		global.OC = { requestToken: 'token' }
		setupAdminDom()
	})

	afterEach(() => {
		document.body.innerHTML = ''
		delete global.OC
		vi.unstubAllGlobals()
	})

	it('submits the legacy import switch as a boolean, checked or not', async () => {
		const fetchMock = vi.fn(() => Promise.resolve(okResponse({})))
		vi.stubGlobal('fetch', fetchMock)
		await import(MODULE)

		const box = document.querySelector('[name="allow_legacy_protected_import"]')
		document.querySelector('form').requestSubmit()
		await vi.waitFor(() => expect(savedBody(fetchMock)).toBeDefined())
		expect(sentField(fetchMock, 'allow_legacy_protected_import')).toBe('true')

		fetchMock.mockClear()
		box.checked = false
		document.querySelector('form').requestSubmit()
		await vi.waitFor(() => expect(savedBody(fetchMock)).toBeDefined())
		expect(sentField(fetchMock, 'allow_legacy_protected_import')).toBe('false')
	})

	it('reports saving and diagnostics next to their own actions', async () => {
		vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(okResponse({ message: 'All checks passed.' }))))
		await import(MODULE)

		document.getElementById('etherpad-nextcloud-health-check').click()
		await flushAsyncWork()

		expect(connectionStatus().textContent).toContain('All checks passed.')
		// Success, not the error path.
		expect(connectionStatus().classList.contains('ep-status-success')).toBe(true)
		expect(saveStatus().textContent).toBe('')
		expect(diagnosticsStatus().textContent).toBe('')
	})

	const hostWarning = { message: 'Needs attention.', checks: [{ status: 'warning', label: 'Host', detail: 'Wrong host.', field: 'etherpad_host' }] }
	const keyFailure = { ok: false, message: 'Wrong key.', field: 'etherpad_api_key' }
	const connectionTestAnswers = [['warning', hostWarning], ['failure', keyFailure]]

	it.each([
		['warning', 'before', hostWarning],
		['warning', 'after', hostWarning],
		['failure', 'before', keyFailure],
		['failure', 'after', keyFailure],
	])('shows the %s of a connection test when it comes %s the answer of a save of the same values', async (_, order, result) => {
		const health = deferred()
		const save = deferred()
		vi.stubGlobal('fetch', vi.fn((url) => (url === '/health' ? health.promise : save.promise)))
		await import(MODULE)

		document.getElementById('etherpad-nextcloud-health-check').click()
		document.querySelector('button[type="submit"]').click()
		const respond = [() => health.respond(result), () => save.respond({ message: 'Saved.' })]
		for (const next of order === 'before' ? respond : respond.reverse()) {
			next()
			await flushAsyncWork()
		}

		expect(connectionStatus().textContent).toBe(result.message)
		expect(document.querySelector('[data-check-result="etherpad_host"]').textContent).toBe(result.checks ? 'Wrong host.' : '')
		expect(document.querySelector('[data-field-error="etherpad_api_key"]').textContent).toBe(result.checks ? '' : 'Wrong key.')
		expect(saveStatus().textContent).toBe('Saved.')
		expect(saveStatus().classList.contains('ep-status-success')).toBe(true)
	})

	it.each(connectionTestAnswers)('ignores the %s of a connection test of other values than a later save stored', async (_, late) => {
		const health = deferred()
		vi.stubGlobal('fetch', vi.fn((url) => (url === '/health' ? health.promise : Promise.resolve(okResponse({ message: 'Saved.' })))))
		await import(MODULE)

		document.getElementById('etherpad-nextcloud-health-check').click()
		// The whole form counts, not only what the test checks.
		document.querySelector('[name="sync_interval_seconds"]').value = '60'
		document.querySelector('button[type="submit"]').click()
		await flushAsyncWork()
		health.respond(late)
		await flushAsyncWork()

		expect(saveStatus().textContent).toBe('Saved.')
		expect(connectionStatus().textContent).toBe('')
		expect(document.querySelector('[data-check-result="etherpad_host"]').textContent).toBe('')
		expect(document.querySelector('[data-field-error="etherpad_api_key"]').textContent).toBe('')
	})

	it.each(['save', 'test'])('shows the cookie verdict of a save beside the failure of a test of the same values, the %s answering first', async (first) => {
		const health = deferred()
		const save = deferred()
		vi.stubGlobal('fetch', vi.fn((url) => (url === '/health' ? health.promise : save.promise)))
		await import(MODULE)

		document.querySelector('button[type="submit"]').click()
		document.getElementById('etherpad-nextcloud-health-check').click()
		const respond = [
			() => save.respond({ message: 'Saved.', checks: [{ status: 'warning', label: 'Cookie', detail: 'Wrong domain.', field: 'etherpad_cookie_domain' }] }),
			() => health.respond(keyFailure),
		]
		for (const next of first === 'save' ? respond : respond.reverse()) {
			next()
			await flushAsyncWork()
		}

		expect(document.querySelector('[data-check-result="etherpad_cookie_domain"]').textContent).toBe('Wrong domain.')
		expect(connectionStatus().textContent).toBe('Wrong key.')
	})

	it('takes one save at a time', async () => {
		const answers = [deferred(), deferred()]
		let saves = 0
		vi.stubGlobal('fetch', vi.fn((url) => (url === '/save' ? answers[saves++].promise : Promise.resolve(okResponse({})))))
		await import(MODULE)
		const button = document.querySelector('button[type="submit"]')

		button.click()
		button.click()
		expect(saves).toBe(1)

		answers[0].respond({ ok: false, message: 'Refused.', field: 'etherpad_api_key' })
		await flushAsyncWork()
		expect(document.querySelector('[data-field-error="etherpad_api_key"]').textContent).toBe('Refused.')
		button.click()
		expect(saves).toBe(2)

		answers[1].respond({ message: 'Saved.' })
		await flushAsyncWork()
		expect(button.disabled).toBe(false)
	})

	it.each(connectionTestAnswers)('ignores the %s of a connection test that a newer one has superseded', async (_, late) => {
		const answers = [deferred(), deferred(), deferred()]
		let tests = 0
		vi.stubGlobal('fetch', vi.fn((url) => (url === '/health' ? answers[tests++].promise : Promise.resolve(okResponse({})))))
		await import(MODULE)
		const button = document.getElementById('etherpad-nextcloud-health-check')

		button.click()
		button.click()
		button.click()
		answers[0].respond({ pending_delete_count: 0, ...late })
		await flushAsyncWork()
		expect(connectionStatus().textContent).toBe('Checking...')

		answers[2].respond({ message: 'New.', pending_delete_count: 1, checks: [{ status: 'ok', label: 'Reachable', field: 'etherpad_host' }] })
		await flushAsyncWork()
		answers[1].respond({ pending_delete_count: 0, ...late })
		await flushAsyncWork()

		expect(connectionStatus().textContent).toBe('New.')
		expect(document.querySelector('[data-check-result="etherpad_host"]').textContent).toBe('Reachable')
		expect(document.querySelector('[data-field-error="etherpad_api_key"]').textContent).toBe('')
		expect(document.getElementById('etherpad-nextcloud-pending-actions').style.display).toBe('')
	})

	it.each([
		['success', { message: 'Saved.', checks: [{ status: 'ok', label: 'Cookie', field: 'etherpad_cookie_domain' }] }],
		['failure', { ok: false, message: 'Refused.', field: 'etherpad_api_key' }],
	])('keeps the line of a running save, and on its %s the results of a test of other values started meanwhile', async (_, late) => {
		const save = deferred()
		vi.stubGlobal('fetch', vi.fn((url) => (url === '/save'
			? save.promise
			: Promise.resolve(okResponse({ message: 'New.', checks: [{ status: 'ok', label: 'Reachable', field: 'etherpad_host' }] })))))
		await import(MODULE)

		document.querySelector('button[type="submit"]').click()
		document.querySelector('[name="etherpad_host"]').value = 'https://other.example.org'
		document.getElementById('etherpad-nextcloud-health-check').click()
		await flushAsyncWork()
		expect(saveStatus().textContent).toBe('Saving...')
		save.respond(late)
		await flushAsyncWork()

		expect(saveStatus().textContent).toBe(late.message)
		expect(connectionStatus().textContent).toBe('New.')
		expect(document.querySelector('[data-check-result="etherpad_host"]').textContent).toBe('Reachable')
		expect(document.querySelector('[data-check-result="etherpad_cookie_domain"]').textContent).toBe('')
		expect(document.querySelector('[data-field-error="etherpad_api_key"]').textContent).toBe('')
	})

	it('clears the other area when a new action starts', async () => {
		vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(okResponse({ message: 'All checks passed.' }))))
		await import(MODULE)

		document.getElementById('etherpad-nextcloud-health-check').click()
		await flushAsyncWork()
		expect(connectionStatus().textContent).toContain('All checks passed.')

		document.getElementById('etherpad-nextcloud-admin-form').requestSubmit()
		await flushAsyncWork()

		expect(connectionStatus().textContent).toBe('')
		expect(connectionStatus().classList.contains('ep-status-success')).toBe(false)
		expect(saveStatus().textContent).toBe('All checks passed.')

		document.getElementById('etherpad-nextcloud-health-check').click()
		expect(saveStatus().textContent).toBe('')
	})

	it('counts the pads that wait to go, and checks them', async () => {
		const fetchMock = vi.fn((url) => Promise.resolve(okResponse({
			'/health': { message: 'All checks passed.', pending_delete_count: 2 },
			'/settle': { message: 'Pending pad check finished.', checked: 2, settled: 1, pending_delete_count: 1 },
		}[url] || {})))
		vi.stubGlobal('fetch', fetchMock)
		await import(MODULE)
		const settleButton = document.getElementById('etherpad-nextcloud-settle-pending')

		document.getElementById('etherpad-nextcloud-health-check').click()
		await flushAsyncWork()

		expect(document.getElementById('etherpad-nextcloud-pending-count').textContent).toBe('Pending pads: 2')
		expect(settleButton.disabled).toBe(false)

		settleButton.click()
		await flushAsyncWork()

		expect(diagnosticsStatus().textContent).toContain('settled=1')
		expect(document.getElementById('etherpad-nextcloud-pending-count').textContent).toBe('Pending pads: 1')
		// One still waits - Etherpad refused it, say - so there is still something to check.
		expect(document.getElementById('etherpad-nextcloud-pending-actions').style.display).toBe('')
		expect(settleButton.disabled).toBe(false)
		expect(diagnosticsStatus().classList.contains('ep-status-success')).toBe(true)
	})

	/** A check that deleted nothing while pads still wait - deleting switched off, say - is no success. */
	it('warns when the pending check deleted nothing', async () => {
		let settled = { message: 'Deleting pads is switched off.', checked: 0, settled: 0, pending_delete_count: 3 }
		vi.stubGlobal('fetch', vi.fn((url) => Promise.resolve(okResponse({
			'/health': { message: 'All checks passed.', pending_delete_count: 3 },
			'/settle': settled,
		}[url] || {}))))
		await import(MODULE)

		document.getElementById('etherpad-nextcloud-health-check').click()
		await flushAsyncWork()
		document.getElementById('etherpad-nextcloud-settle-pending').click()
		await flushAsyncWork()
		expect(diagnosticsStatus().classList.contains('ep-status-warning')).toBe(true)

		// Nothing left to wait - the job was quicker, say - is all it was for.
		settled = { message: 'Pending pad check finished.', checked: 0, settled: 0, pending_delete_count: 0 }
		document.getElementById('etherpad-nextcloud-settle-pending').click()
		await flushAsyncWork()
		expect(diagnosticsStatus().classList.contains('ep-status-success')).toBe(true)
	})

	it('lists the pads of vanished files, and only while there are any', async () => {
		let vanished = [{ file_id: 7, pad_id: 'g.abc$Notes', access_mode: 'protected' }, { file_id: 9, pad_id: '<b>pad</b>' }]
		vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(okResponse({
			message: 'Consistency check finished with issues.',
			vanished_file_count: vanished.length,
			pending_delete_count: 3,
			samples: { vanished_files: vanished },
		}))))
		await import(MODULE)
		const node = document.getElementById('etherpad-nextcloud-vanished')
		const items = () => [...document.querySelectorAll('#etherpad-nextcloud-vanished-list .epnc-vanished-pad')].map((label) => label.textContent)

		document.getElementById('etherpad-nextcloud-consistency-check').click()
		await flushAsyncWork()
		expect(diagnosticsStatus().textContent).toContain('vanished_file=2')
		expect(diagnosticsStatus().classList.contains('ep-status-error')).toBe(true)
		expect(node.style.display).toBe('')
		// As text: a pad id is data, never markup.
		expect(items()).toEqual(['g.abc$Notes (protected, fileid 7)', '<b>pad</b> (fileid 9)'])
		expect(document.getElementById('etherpad-nextcloud-vanished-shown').textContent).toBe('2 von 2:')
		// The check says how many pads wait, too, and offers their check.
		expect(document.getElementById('etherpad-nextcloud-pending-count').textContent).toBe('Pending pads: 3')
		expect(document.getElementById('etherpad-nextcloud-pending-actions').style.display).toBe('')

		vanished = []
		document.getElementById('etherpad-nextcloud-consistency-check').click()
		await flushAsyncWork()
		expect(node.style.display).toBe('none')
		expect(items()).toEqual([])
		expect(diagnosticsStatus().classList.contains('ep-status-success')).toBe(true)
	})

	/**
	 * The admin deletes them all, not only those listed, asked first with
	 * how many there are - and the server is held to that count. A refusal
	 * sends nothing, and a double click sends once. The answer carries the
	 * list as it is after: marked, they wait for the job, so the pending
	 * pads show and the list goes; one grown since is shown to confirm
	 * again, as a warning.
	 */
	it('offers no Delete for a pad the app leaves in Etherpad', async () => {
		vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(okResponse({
			message: 'Consistency check finished with issues.',
			vanished_file_count: 2,
			pending_delete_count: 0,
			samples: { vanished_files: [
				{ file_id: 7, pad_id: 'nc-own', access_mode: 'public', can_delete: true },
				{ file_id: 9, pad_id: 'imported', access_mode: 'public', can_delete: false },
			] },
		}))))
		await import(MODULE)

		document.getElementById('etherpad-nextcloud-consistency-check').click()
		await flushAsyncWork()

		const buttons = [...document.querySelectorAll('#etherpad-nextcloud-vanished-list li')].map((item) => [...item.querySelectorAll('button')].length)
		expect(buttons).toEqual([2, 1])
		expect(document.querySelector('#etherpad-nextcloud-vanished-list li:last-child button').getAttribute('aria-label')).toContain('imported')
	})

	it('offers no Delete for all where the whole list stays in Etherpad', async () => {
		let answer = { vanished_file_count: 1, samples: { vanished_files: [{ file_id: 9, pad_id: 'imported', access_mode: 'public', can_delete: false }] } }
		vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(okResponse({ message: 'Issues.', pending_delete_count: 0, ...answer }))))
		await import(MODULE)
		const deleteAll = document.getElementById('etherpad-nextcloud-delete-vanished')
		const check = document.getElementById('etherpad-nextcloud-consistency-check')

		check.click()
		await flushAsyncWork()
		expect(deleteAll.style.display).toBe('none')

		// Of a longer list, the rows not shown may be pads it can delete.
		answer = { ...answer, vanished_file_count: 30 }
		check.click()
		await flushAsyncWork()
		expect(deleteAll.style.display).toBe('')

		// Back to nothing to delete, for the next answer to change.
		answer = { ...answer, vanished_file_count: 1 }
		check.click()
		await flushAsyncWork()
		expect(deleteAll.style.display).toBe('none')

		// A pad it can delete among the whole list brings it back.
		answer = { vanished_file_count: 2, samples: { vanished_files: [answer.samples.vanished_files[0], { file_id: 7, pad_id: 'nc-own', access_mode: 'public', can_delete: true }] } }
		check.click()
		await flushAsyncWork()
		expect(deleteAll.style.display).toBe('')
	})

	it('deletes the pads of all vanished files, as many as confirmed', async () => {
		let answer = { message: 'Marked.', marked: 30, vanished_file_count: 0, pending_delete_count: 30, samples: { vanished_files: [] } }
		const fetchMock = vi.fn((url) => Promise.resolve(okResponse(url === '/delete-all-vanished'
			? answer
			: { message: 'Consistency check finished with issues.', vanished_file_count: 30, samples: { vanished_files: [{ file_id: 7, pad_id: 'g.abc$Notes', access_mode: 'protected' }] } })))
		vi.stubGlobal('fetch', fetchMock)
		const confirm = vi.fn(() => false)
		vi.stubGlobal('confirm', confirm)
		// Nextcloud's n(): the language, not the code, picks the form.
		const plural = vi.fn((app, singular, pluralText, count) => (count === 1
			? 'Das Pad der einen verschwundenen Datei löschen?'
			: 'Pads aller %n verschwundenen Dateien löschen?').replace('%n', String(count)))
		vi.stubGlobal('n', plural)
		await import(MODULE)
		const posted = () => fetchMock.mock.calls.filter(([url]) => url === '/delete-all-vanished').map(([, init]) => new URLSearchParams(init.body).get('expected'))
		const deleteAll = document.getElementById('etherpad-nextcloud-delete-vanished')

		document.getElementById('etherpad-nextcloud-consistency-check').click()
		await flushAsyncWork()
		expect(document.getElementById('etherpad-nextcloud-vanished-shown').textContent).toBe('1 von 30:')

		deleteAll.click()
		await flushAsyncWork()
		expect(confirm).toHaveBeenCalledWith('Pads aller 30 verschwundenen Dateien löschen?')
		expect(plural).toHaveBeenLastCalledWith('etherpad_nextcloud', expect.stringContaining('%n vanished file?'), expect.stringContaining('%n vanished files?'), 30)
		expect(posted()).toEqual([])

		answer = { message: 'Changed.', marked: 0, vanished_file_count: 1, pending_delete_count: 0, samples: { vanished_files: [{ file_id: 8, pad_id: 'late', access_mode: 'public' }] } }
		confirm.mockReturnValue(true)
		deleteAll.click()
		deleteAll.click()
		await flushAsyncWork()
		expect(posted()).toEqual(['30'])
		expect(diagnosticsStatus().classList.contains('ep-status-warning')).toBe(true)
		expect(document.getElementById('etherpad-nextcloud-vanished-shown').textContent).toBe('1 von 1:')

		answer = { message: 'More than a run.', marked: 500, vanished_file_count: 1, pending_delete_count: 500, samples: { vanished_files: [{ file_id: 8, pad_id: 'late', access_mode: 'public' }] } }
		deleteAll.click()
		await flushAsyncWork()
		expect(posted()).toEqual(['30', '1'])
		expect(diagnosticsStatus().classList.contains('ep-status-warning')).toBe(true)

		answer = { message: 'Marked.', marked: 1, vanished_file_count: 0, pending_delete_count: 1, samples: { vanished_files: [] } }
		document.getElementById('etherpad-nextcloud-delete-vanished').click()
		await flushAsyncWork()
		expect(confirm).toHaveBeenLastCalledWith('Das Pad der einen verschwundenen Datei löschen?')
		expect(posted()).toEqual(['30', '1', '1'])
		expect(diagnosticsStatus().textContent).toContain('marked=1')
		expect(diagnosticsStatus().classList.contains('ep-status-success')).toBe(true)
		expect(document.getElementById('etherpad-nextcloud-pending-actions').style.display).toBe('')
		expect(document.getElementById('etherpad-nextcloud-vanished').style.display).toBe('none')
		// The button clicked went with the list: the answer takes the focus.
		expect(document.activeElement).toBe(diagnosticsStatus())
	})

	/**
	 * Each listed pad has its own way out, asked first with the pad's id as
	 * it is - a group pad's `$` and all: deleted, its row marked for the
	 * job, or - a public pad only - forgotten, its row removed and the pad
	 * left in Etherpad. The answer carries the list as it is after, so a
	 * pad the server left - deleting switched off - stays, with a warning.
	 */
	it('deletes or forgets one vanished pad at a time, and lists what is left', async () => {
		const protectedPad = { file_id: 7, pad_id: "g.abc$&Notes$'", access_mode: 'protected' }
		const publicPad = { file_id: 9, pad_id: 'public-pad', access_mode: 'public' }
		let rows = [protectedPad, publicPad]
		let deleting = false
		const list = () => ({ vanished_file_count: rows.length + 1, samples: { vanished_files: rows } })
		const fetchMock = vi.fn((url, init) => {
			const fileId = Number(new URLSearchParams(init.body).get('fileId'))
			if (url === '/delete-vanished') {
				if (!deleting) {
					return Promise.resolve(okResponse({ message: 'Switched off.', marked: 0, pending_delete_count: 0, ...list() }))
				}
				rows = rows.filter((row) => row.file_id !== fileId)
				return Promise.resolve(okResponse({ message: 'Marked.', marked: 1, pending_delete_count: 1, ...list() }))
			}
			if (url === '/forget-vanished') {
				rows = rows.filter((row) => row.file_id !== fileId)
				return Promise.resolve(okResponse({ message: 'Forgotten.', forgotten: true, pending_delete_count: 1, ...list() }))
			}
			return Promise.resolve(okResponse({ message: 'Consistency check finished with issues.', ...list() }))
		})
		vi.stubGlobal('fetch', fetchMock)
		const confirm = vi.fn(() => false)
		vi.stubGlobal('confirm', confirm)
		await import(MODULE)
		const sent = (url) => fetchMock.mock.calls.filter(([called]) => called === url).map(([, init]) => new URLSearchParams(init.body).get('fileId'))
		const rowButtons = (text) => [...document.querySelectorAll('#etherpad-nextcloud-vanished-list li')].map((li) => [...li.querySelectorAll('button')].find((button) => button.textContent === text))
		const shown = () => document.getElementById('etherpad-nextcloud-vanished-shown').textContent

		document.getElementById('etherpad-nextcloud-consistency-check').click()
		await flushAsyncWork()
		expect(shown()).toBe('2 von 3:')
		expect(rowButtons('Delete')[0].getAttribute('aria-label')).toBe("Pad g.abc$&Notes$' löschen")
		expect(rowButtons('Delete')[0].type).toBe('button')
		expect(rowButtons('Forget')).toEqual([undefined, expect.anything()])

		rowButtons('Delete')[0].click()
		await flushAsyncWork()
		expect(confirm).toHaveBeenLastCalledWith("Pad g.abc$&Notes$' löschen?")
		expect(sent('/delete-vanished')).toEqual([])

		confirm.mockReturnValue(true)
		rowButtons('Delete')[0].click()
		await flushAsyncWork()
		expect(sent('/delete-vanished')).toEqual(['7'])
		expect(diagnosticsStatus().classList.contains('ep-status-warning')).toBe(true)
		expect(shown()).toBe('2 von 3:')
		// The row's button went with the old list; the new list's first takes the focus.
		expect(document.activeElement).toBe(rowButtons('Delete')[0])

		deleting = true
		rowButtons('Delete')[0].click()
		await flushAsyncWork()
		expect(sent('/delete-vanished')).toEqual(['7', '7'])
		expect(diagnosticsStatus().textContent).toContain('marked=1')
		expect(diagnosticsStatus().classList.contains('ep-status-success')).toBe(true)
		expect(document.getElementById('etherpad-nextcloud-pending-count').textContent).toContain('1')
		expect(shown()).toBe('1 von 2:')

		rowButtons('Forget')[0].click()
		await flushAsyncWork()
		expect(confirm).toHaveBeenLastCalledWith('public-pad vergessen?')
		expect(sent('/forget-vanished')).toEqual(['9'])
		expect(diagnosticsStatus().textContent).toContain('forgotten=true')
		expect(shown()).toBe('0 von 1:')
		expect(document.getElementById('etherpad-nextcloud-vanished').style.display).toBe('')
	})

	/**
	 * One request for the list at a time. While an action is under way the
	 * check's button and the list's are disabled: a check started after it
	 * could still read the list before the action changed it, and draw the
	 * forgotten pad back. While a check is under way the list's buttons are
	 * disabled too, so its older answer cannot follow an action's.
	 */
	it('takes one request for the list at a time', async () => {
		const row = { file_id: 9, pad_id: 'public-pad', access_mode: 'public' }
		let release
		let hold = false
		const fetchMock = vi.fn((url) => {
			const body = url === '/forget-vanished'
				? { message: 'Forgotten.', forgotten: true, vanished_file_count: 0, samples: { vanished_files: [] } }
				: { message: 'Checked.', vanished_file_count: 1, samples: { vanished_files: [row] } }
			if (!hold || (url !== '/forget-vanished' && url !== '/consistency')) {
				return Promise.resolve(okResponse(body))
			}
			return new Promise((resolve) => {
				release = () => resolve(okResponse(body))
			})
		})
		vi.stubGlobal('fetch', fetchMock)
		vi.stubGlobal('confirm', vi.fn(() => true))
		await import(MODULE)
		const check = document.getElementById('etherpad-nextcloud-consistency-check')
		const listButtons = () => [...document.querySelectorAll('#etherpad-nextcloud-vanished button')]
		const sent = (url) => fetchMock.mock.calls.filter(([called]) => called === url).length

		check.click()
		await flushAsyncWork()
		expect(listButtons().some((button) => button.disabled)).toBe(false)

		// A check under way: the list takes no action.
		hold = true
		check.click()
		await flushAsyncWork()
		expect([check, ...listButtons()].every((button) => button.disabled)).toBe(true)
		document.querySelector('#etherpad-nextcloud-vanished-list button:last-child').click()
		await flushAsyncWork()
		expect(sent('/forget-vanished')).toBe(0)
		release()
		await flushAsyncWork()
		expect([check, ...listButtons()].some((button) => button.disabled)).toBe(false)

		// An action under way: no check is started.
		document.querySelector('#etherpad-nextcloud-vanished-list button:last-child').click()
		await flushAsyncWork()
		expect([check, ...listButtons()].every((button) => button.disabled)).toBe(true)
		check.click()
		await flushAsyncWork()
		expect(sent('/consistency')).toBe(2)
		release()
		await flushAsyncWork()
		expect(document.getElementById('etherpad-nextcloud-vanished').style.display).toBe('none')
		expect(check.disabled).toBe(false)
	})

	/**
	 * The check of pending pads takes its turn with them: started during
	 * an action, its answer could count the pads that wait before the
	 * action marked, arrive after the action's, and hide the pads just
	 * marked. With nothing waiting its button stays disabled, busy or not.
	 */
	it('takes the pending check in turn with the list', async () => {
		const row = { file_id: 9, pad_id: 'public-pad', access_mode: 'public' }
		let release
		let hold = false
		let pending = 2
		const fetchMock = vi.fn((url) => {
			const body = url === '/settle'
				? { message: 'Pending pad check finished.', checked: pending, settled: pending, pending_delete_count: 0 }
				: { message: 'Done.', marked: 1, vanished_file_count: 1, pending_delete_count: pending, samples: { vanished_files: [row] } }
			if (!hold || (url !== '/delete-vanished' && url !== '/settle')) {
				return Promise.resolve(okResponse(body))
			}
			return new Promise((resolve) => {
				release = () => resolve(okResponse(body))
			})
		})
		vi.stubGlobal('fetch', fetchMock)
		vi.stubGlobal('confirm', vi.fn(() => true))
		await import(MODULE)
		const check = document.getElementById('etherpad-nextcloud-consistency-check')
		const settle = document.getElementById('etherpad-nextcloud-settle-pending')
		const listButtons = () => [...document.querySelectorAll('#etherpad-nextcloud-vanished button')]
		const sent = (url) => fetchMock.mock.calls.filter(([called]) => called === url).length

		check.click()
		await flushAsyncWork()
		expect(settle.disabled).toBe(false)

		// An action under way: no pending check is started.
		hold = true
		pending = 3
		document.querySelector('#etherpad-nextcloud-vanished-list button').click()
		await flushAsyncWork()
		expect(settle.disabled).toBe(true)
		settle.click()
		await flushAsyncWork()
		expect(sent('/settle')).toBe(0)
		// Nor does a health check's count of them open it meanwhile.
		document.getElementById('etherpad-nextcloud-health-check').click()
		await flushAsyncWork()
		expect(settle.disabled).toBe(true)
		release()
		await flushAsyncWork()
		expect(settle.disabled).toBe(false)
		expect(document.getElementById('etherpad-nextcloud-pending-count').textContent).toBe('Pending pads: 3')

		// A pending check under way: no action, no check, no second one.
		settle.click()
		await flushAsyncWork()
		expect(diagnosticsStatus().textContent).toBe('Ausstehende Pads werden geprüft ...')
		expect([check, settle, ...listButtons()].every((button) => button.disabled)).toBe(true)
		document.querySelector('#etherpad-nextcloud-vanished-list button').click()
		settle.click()
		await flushAsyncWork()
		expect([sent('/delete-vanished'), sent('/settle')]).toEqual([1, 1])
		release()
		await flushAsyncWork()
		expect([check, ...listButtons()].some((button) => button.disabled)).toBe(false)
		// Nothing waits any more: nothing to check.
		expect(settle.disabled).toBe(true)
	})

	it('says in the singular that the pad of one vanished file was not deleted', async () => {
		const row = { file_id: 9, pad_id: 'public-pad', access_mode: 'public' }
		vi.stubGlobal('fetch', vi.fn((url) => url === '/delete-vanished'
			? Promise.reject(new TypeError('Failed to fetch'))
			: Promise.resolve(okResponse({ message: 'Done.', vanished_file_count: 1, pending_delete_count: 0, samples: { vanished_files: [row] } }))))
		vi.stubGlobal('confirm', vi.fn(() => true))
		await import(MODULE)
		document.getElementById('etherpad-nextcloud-consistency-check').click()
		await flushAsyncWork()

		document.querySelector('#etherpad-nextcloud-vanished-list button').click()
		await flushAsyncWork()

		expect(diagnosticsStatus().textContent).toBe('Das Pad wurde nicht gelöscht.')
	})

	it('says its own sentence, not the browser\'s, when the network fails', async () => {
		vi.stubGlobal('fetch', vi.fn(() => Promise.reject(new TypeError('Failed to fetch'))))
		await import(MODULE)

		document.querySelector('form').requestSubmit()
		await flushAsyncWork()

		expect(saveStatus().textContent).toBe('Einstellungen konnten nicht gespeichert werden.')
	})

	/**
	 * An action that fails may have done part of what it was asked - a
	 * chunk of marks before the one that failed: the list is asked again,
	 * and shows what is left, beside the failure. What it marked waits,
	 * so the check for pending pads is offered with its count.
	 */
	it('asks the list again when an action fails', async () => {
		let left = 900
		const fetchMock = vi.fn((url) => {
			if (url === '/delete-all-vanished') {
				left = 400
				return Promise.resolve({ ok: false, status: 500, text: () => Promise.resolve(JSON.stringify({ ok: false, message: 'Some may be marked already.' })) })
			}
			return Promise.resolve(okResponse({ message: 'Checked.', vanished_file_count: left, pending_delete_count: 900 - left, samples: { vanished_files: [{ file_id: 9, pad_id: 'pad', access_mode: 'public' }] } }))
		})
		vi.stubGlobal('fetch', fetchMock)
		vi.stubGlobal('confirm', vi.fn(() => true))
		await import(MODULE)

		document.getElementById('etherpad-nextcloud-consistency-check').click()
		await flushAsyncWork()
		expect(document.getElementById('etherpad-nextcloud-pending-actions').style.display).toBe('none')
		document.getElementById('etherpad-nextcloud-delete-vanished').click()
		await flushAsyncWork()

		expect(document.getElementById('etherpad-nextcloud-pending-actions').style.display).toBe('')
		expect(document.getElementById('etherpad-nextcloud-pending-count').textContent).toBe('Pending pads: 500')
		expect(document.getElementById('etherpad-nextcloud-settle-pending').disabled).toBe(false)
		expect(diagnosticsStatus().textContent).toContain('Some may be marked already.')
		expect(diagnosticsStatus().classList.contains('ep-status-error')).toBe(true)
		expect(document.getElementById('etherpad-nextcloud-vanished-shown').textContent).toBe('1 von 400:')
		expect(document.getElementById('etherpad-nextcloud-delete-vanished').disabled).toBe(false)
	})

	it('leaves the counts alone when a response carries none', async () => {
		// An older server, or a partial payload: no counts is not zero counts.
		vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(okResponse({ message: 'All checks passed.' }))))
		await import(MODULE)

		document.getElementById('etherpad-nextcloud-health-check').click()
		await flushAsyncWork()

		expect(document.getElementById('etherpad-nextcloud-pending-count').textContent).toBe('')
	})
})

// The page tests build their own DOM, and the renderer skips a check
// without a slot in silence: only this keeps the allowlist warning on the
// page, in the same section as the connection test's result.
it('has a slot for the allowlist warning below the connection test\'s result', () => {
	const afterTheResult = readFileSync('templates/admin-settings.php', 'utf8').split('id="etherpad-nextcloud-connection-status"')[1]
	expect(afterTheResult.split('<h3')[0]).toContain('data-check-result="external_pad_allowlist"')
})

describe('protected pads cookie warning', () => {
	const cookieSlot = () => document.querySelector('[data-check-result="etherpad_cookie_domain"]')

	beforeEach(() => {
		vi.resetModules()
		global.OC = { requestToken: 'token' }
		setupAdminDom()
	})

	afterEach(() => {
		document.body.innerHTML = ''
		delete global.OC
		vi.unstubAllGlobals()
	})

	it('shows each result at the field it came from', async () => {
		vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(okResponse({
			message: 'Check finished. Some settings need attention.',
			checks: [
				{ id: 'base_url', status: 'ok', label: 'Etherpad base URL reachable', detail: 'https://pad.example.org', field: 'etherpad_host' },
				{ id: 'protected_pads', status: 'warning', label: 'Protected pads: session cookie', detail: 'Hosts do not share a parent domain.', field: 'etherpad_cookie_domain' },
			],
		}))))
		await import(MODULE)

		document.getElementById('etherpad-nextcloud-health-check').click()
		await flushAsyncWork()

		const base = document.querySelector('[data-check-result="etherpad_host"]')
		const cookie = document.querySelector('[data-check-result="etherpad_cookie_domain"]')
		// A passing field only needs the label; a failing one needs the reason.
		expect(base.classList.contains('ep-check-ok')).toBe(true)
		expect(base.textContent).toBe('Etherpad base URL reachable')
		expect(cookie.classList.contains('ep-check-warning')).toBe(true)
		expect(cookie.textContent).toBe('Hosts do not share a parent domain.')
	})

	it('lets a warning win over a pass on the same field', async () => {
		// With no separate API URL both lines describe the base URL input.
		vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(okResponse({
			message: 'Check finished. Some settings need attention.',
			checks: [
				{ id: 'api', status: 'ok', label: 'Etherpad API reachable', detail: '', field: 'etherpad_host' },
				{ id: 'base_url', status: 'warning', label: 'Etherpad base URL reachable', detail: 'Points into this server\'s own network.', field: 'etherpad_host' },
			],
		}))))
		await import(MODULE)

		document.getElementById('etherpad-nextcloud-health-check').click()
		await flushAsyncWork()

		const slot = document.querySelector('[data-check-result="etherpad_host"]')
		expect(slot.classList.contains('ep-check-warning')).toBe(true)
		expect(slot.textContent).toContain('own network')
	})

	it('keeps the warning even when the passing line comes last', async () => {
		vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(okResponse({
			message: 'Check finished. Some settings need attention.',
			checks: [
				{ id: 'base_url', status: 'warning', label: 'Etherpad base URL reachable', detail: 'Points into this server\'s own network.', field: 'etherpad_host' },
				{ id: 'api', status: 'ok', label: 'Etherpad API reachable', detail: '', field: 'etherpad_host' },
			],
		}))))
		await import(MODULE)

		document.getElementById('etherpad-nextcloud-health-check').click()
		await flushAsyncWork()

		const slot = document.querySelector('[data-check-result="etherpad_host"]')
		expect(slot.classList.contains('ep-check-warning')).toBe(true)
	})

	it('clears field results while the new run is still in flight', async () => {
		const cookie = document.querySelector('[data-check-result="etherpad_cookie_domain"]')
		cookie.className = 'ep-check-result ep-check-warning'
		cookie.textContent = 'Stale problem.'
		const health = deferred()
		vi.stubGlobal('fetch', vi.fn(() => health.promise))
		await import(MODULE)

		document.getElementById('etherpad-nextcloud-health-check').click()
		await flushAsyncWork()

		// Still waiting: a green tick or an old problem next to "Testing…"
		// would describe the previous values.
		expect(cookie.textContent).toBe('')
		expect(cookie.classList.contains('ep-check-warning')).toBe(false)

		health.respond({
			message: 'All checks passed.',
			checks: [{ id: 'protected_pads', status: 'ok', label: 'Protected pads: session cookie', detail: '.example.org', field: 'etherpad_cookie_domain' }],
		})
		await flushAsyncWork()

		expect(cookie.classList.contains('ep-check-ok')).toBe(true)
	})

	it('marks the field a failed connection test points at', async () => {
		// 200 with ok:false is what the server sends: a verdict about the
		// configured Etherpad is not a failure of this request, and a 5xx
		// would invite a proxy to replace the body carrying the reason.
		vi.stubGlobal('fetch', vi.fn(() => Promise.resolve({
			ok: true,
			status: 200,
			text: () => Promise.resolve(JSON.stringify({
				ok: false,
				message: 'Etherpad connection test failed: no or wrong API Key',
				field: 'etherpad_api_key',
			})),
		})))
		await import(MODULE)

		document.getElementById('etherpad-nextcloud-health-check').click()
		await flushAsyncWork()

		const error = document.querySelector('[data-field-error="etherpad_api_key"]')
		expect(error.classList.contains('is-visible')).toBe(true)
		expect(error.textContent).toContain('wrong API Key')
	})

	// Nextcloud refuses these itself, in English, and only a new page helps.
	it.each([
		[401, 'Current user is not logged in', 'Sitzung abgelaufen.'],
		[412, 'CSRF check failed', 'Seite neu laden.'],
		// The status says it all, even when the body breaks off.
		[401, null, 'Sitzung abgelaufen.'],
		[412, null, 'Seite neu laden.'],
	])('says what helps when Nextcloud answers %i', async (status, english, sentence) => {
		vi.stubGlobal('fetch', vi.fn(() => Promise.resolve({
			ok: false,
			status,
			text: () => (english === null ? Promise.reject(new TypeError('network error')) : Promise.resolve(JSON.stringify({ message: english }))),
		})))
		await import(MODULE)

		document.getElementById('etherpad-nextcloud-health-check').click()
		await flushAsyncWork()

		const target = document.getElementById('etherpad-nextcloud-connection-status')
		expect(target.textContent).toBe(sentence)
	})

	it('names the status instead of quoting a body that is not ours', async () => {
		vi.stubGlobal('fetch', vi.fn(() => Promise.resolve({
			ok: false,
			status: 504,
			text: () => Promise.resolve('<!DOCTYPE html>\n<html style="font-family: sans-serif;">'),
		})))
		await import(MODULE)

		document.getElementById('etherpad-nextcloud-health-check').click()
		await flushAsyncWork()

		const status = document.getElementById('etherpad-nextcloud-connection-status')
		expect(status.textContent).toContain('504')
		expect(status.textContent).not.toContain('DOCTYPE')
	})

	it('drops field results when a save fails', async () => {
		const cookie = document.querySelector('[data-check-result="etherpad_cookie_domain"]')
		cookie.className = 'ep-check-result ep-check-ok'
		cookie.textContent = 'Protected pads: session cookie'
		vi.stubGlobal('fetch', vi.fn(() => Promise.resolve({
			ok: false,
			status: 400,
			text: () => Promise.resolve(JSON.stringify({ ok: false, message: 'Failed.' })),
		})))
		await import(MODULE)

		document.getElementById('etherpad-nextcloud-admin-form').requestSubmit()
		await flushAsyncWork()

		// The form values changed, so the old verdict no longer describes them.
		expect(cookie.textContent).toBe('')
	})

	it('drops stale per-field results when settings are saved', async () => {
		// The save answers with the cookie verdict only, so results from the
		// earlier connection test must not linger at the other fields.
		vi.stubGlobal('fetch', vi.fn((url) => Promise.resolve(okResponse(url === '/health'
			? { message: 'All checks passed.', checks: [{ id: 'base_url', status: 'ok', label: 'Etherpad base URL reachable', detail: '', field: 'etherpad_host' }] }
			: { message: 'Saved.', checks: [{ id: 'protected_pads', status: 'ok', label: 'Protected pads: session cookie', detail: '.example.org', field: 'etherpad_cookie_domain' }] }))))
		await import(MODULE)
		document.getElementById('etherpad-nextcloud-health-check').click()
		await flushAsyncWork()
		expect(document.querySelector('[data-check-result="etherpad_host"]').textContent).not.toBe('')

		// Saving does not re-run the checks, so keeping them would show a
		// verdict about values that no longer apply.
		document.getElementById('etherpad-nextcloud-admin-form').requestSubmit()
		await flushAsyncWork()

		expect(document.querySelector('[data-check-result="etherpad_host"]').textContent).toBe('')
	})

	it('marks the summary as a warning when any check needs attention', async () => {
		vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(okResponse({
			message: 'Check finished. Some settings need attention.',
			checks: [
				{ id: 'api', status: 'ok', label: 'Etherpad API reachable', detail: '', field: 'etherpad_api_host' },
				{ id: 'protected_pads', status: 'warning', label: 'Protected pads: session cookie', detail: 'Hosts do not share a parent domain.', field: 'etherpad_cookie_domain' },
			],
		}))))
		await import(MODULE)

		document.getElementById('etherpad-nextcloud-health-check').click()
		await flushAsyncWork()

		// The API answered, so not an error — but not an unqualified pass either.
		const status = document.getElementById('etherpad-nextcloud-connection-status')
		expect(status.textContent).toContain('Some settings need attention')
		expect(status.classList.contains('ep-status-warning')).toBe(true)
		expect(status.classList.contains('ep-status-success')).toBe(false)
	})

	it('keeps the summary green when every check passes', async () => {
		vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(okResponse({
			message: 'All checks passed.',
			checks: [{ id: 'api', status: 'ok', label: 'Etherpad API reachable', detail: '', field: 'etherpad_api_host' }],
		}))))
		await import(MODULE)

		document.getElementById('etherpad-nextcloud-health-check').click()
		await flushAsyncWork()

		const status = document.getElementById('etherpad-nextcloud-connection-status')
		expect(status.classList.contains('ep-status-success')).toBe(true)
		expect(status.classList.contains('ep-status-warning')).toBe(false)
	})

	it('refreshes the verdict when settings are saved', async () => {
		cookieSlot().textContent = 'Hosts do not share a parent domain.'
		cookieSlot().className = 'ep-check-result ep-check-warning'
		// The save fixed the domain, so the stale warning has to go without a
		// reload or a separate connection test.
		vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(okResponse({
			message: 'Saved.',
			checks: [{ id: 'protected_pads', status: 'ok', label: 'Protected pads: session cookie', detail: '.example.org', field: 'etherpad_cookie_domain' }],
		}))))
		await import(MODULE)

		document.getElementById('etherpad-nextcloud-admin-form').requestSubmit()
		await flushAsyncWork()

		expect(cookieSlot().classList.contains('ep-check-warning')).toBe(false)
		expect(cookieSlot().textContent).toBe('Protected pads: session cookie')
	})

	it('raises a new warning on save when the domain was broken', async () => {
		vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(okResponse({
			message: 'Saved.',
			checks: [{ id: 'protected_pads', status: 'warning', label: 'Protected pads: session cookie', detail: 'Hosts do not share a parent domain.', field: 'etherpad_cookie_domain' }],
		}))))
		await import(MODULE)

		document.getElementById('etherpad-nextcloud-admin-form').requestSubmit()
		await flushAsyncWork()

		expect(cookieSlot().textContent).toBe('Hosts do not share a parent domain.')
	})

	it('marks the verdict as skipped when protected pads are switched off', async () => {
		cookieSlot().textContent = 'Hosts do not share a parent domain.'
		cookieSlot().className = 'ep-check-result ep-check-warning'
		// Skipped, not a problem: there is nothing to fix on an instance that
		// only offers public pads.
		vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(okResponse({
			message: 'Saved.',
			checks: [{ id: 'protected_pads', status: 'skipped', label: 'Protected pads: session cookie', detail: 'Protected pads are switched off.', field: 'etherpad_cookie_domain' }],
		}))))
		await import(MODULE)

		document.getElementById('etherpad-nextcloud-admin-form').requestSubmit()
		await flushAsyncWork()

		expect(cookieSlot().classList.contains('ep-check-skipped')).toBe(true)
		expect(cookieSlot().classList.contains('ep-check-warning')).toBe(false)
	})
})

describe('pad types live region', () => {
	const hint = () => document.getElementById('pad-types-none-hint')
	const protectedBox = () => document.querySelector('[name="enable_protected_pads"]')
	const publicBox = () => document.querySelector('[name="enable_public_pads"]')

	const uncheck = (box) => {
		box.checked = false
		box.dispatchEvent(new Event('change', { bubbles: true }))
	}

	beforeEach(() => {
		vi.resetModules()
		global.OC = { requestToken: 'token' }
		setupAdminDom()
		vi.stubGlobal('fetch', vi.fn())
	})

	afterEach(() => {
		document.body.innerHTML = ''
		delete global.OC
		vi.unstubAllGlobals()
	})

	it('writes the message as text so the live region announces it', async () => {
		await import(MODULE)
		expect(hint().textContent).toBe('')

		uncheck(protectedBox())
		uncheck(publicBox())

		expect(hint().textContent).toBe('No pad type is enabled.')
		expect(hint().style.display).toBe('')
	})

	it('clears the text again once a pad type is re-enabled', async () => {
		await import(MODULE)
		uncheck(protectedBox())
		uncheck(publicBox())
		expect(hint().textContent).not.toBe('')

		publicBox().checked = true
		publicBox().dispatchEvent(new Event('change', { bubbles: true }))

		expect(hint().textContent).toBe('')
	})

	it('leaves already-rendered text untouched on load', async () => {
		// Server-rendered state: a rewrite would announce it as if the admin
		// had just changed something.
		hint().textContent = 'No pad type is enabled.'
		protectedBox().checked = false
		publicBox().checked = false
		const observed = []
		new MutationObserver((records) => observed.push(...records))
			.observe(hint(), { childList: true, characterData: true, subtree: true })

		await import(MODULE)
		await flushAsyncWork()

		expect(hint().textContent).toBe('No pad type is enabled.')
		expect(observed).toHaveLength(0)
	})
})

describe('shared templates', () => {
	const list = () => document.getElementById('epnc-template-list')
	const status = () => document.getElementById('epnc-template-status')
	const rows = () => [...list().querySelectorAll('.ep-template-row')]

	const templateResponse = (names) => okResponse({ templates: names.map((name) => ({ name, size: 1, modified: 1 })) })

	beforeEach(() => {
		vi.resetModules()
		global.OC = { requestToken: 'token' }
		setupAdminDom()
	})

	afterEach(() => {
		document.body.innerHTML = ''
		delete global.OC
		vi.unstubAllGlobals()
	})

	it('lists what the server reports', async () => {
		vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(templateResponse(['Meeting notes.pad', 'Retro.pad']))))
		await import(MODULE)
		await flushAsyncWork()

		expect(rows().map((row) => row.querySelector('.ep-template-name').textContent))
			.toEqual(['Meeting notes.pad', 'Retro.pad'])
		expect(document.getElementById('epnc-template-empty').style.display).toBe('none')
	})

	/**
	 * A failing listing used to look exactly like an empty one, so broken
	 * appdata permissions read as "no templates yet".
	 */
	it('reports a failing listing instead of showing an empty one', async () => {
		vi.stubGlobal('fetch', vi.fn(() => Promise.resolve({
			ok: false,
			status: 500,
			text: () => Promise.resolve(JSON.stringify({ ok: false, message: 'Could not read the templates.' })),
		})))
		await import(MODULE)
		await flushAsyncWork()

		expect(status().textContent).toContain('Could not read the templates.')
		expect(status().classList.contains('ep-status-error')).toBe(true)
		// The claim "none uploaded" is exactly what we do not know here.
		expect(document.getElementById('epnc-template-empty').style.display).toBe('none')
	})

	/** Each row's only visible label is "Delete", so the name has to be read out. */
	it('names the template each delete button removes', async () => {
		vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(templateResponse(['Meeting $& notes.pad']))))
		await import(MODULE)
		await flushAsyncWork()

		const remove = list().querySelector('button')
		// Read from the page, not glued together here: the sentence differs per
		// language, and only the placeholder is ours to fill - with the name as
		// it is, `$&` and all.
		expect(remove.getAttribute('aria-label')).toBe('Vorlage Meeting $& notes.pad löschen')
	})

	/**
	 * Uploading a template says nothing about the connection test or the last
	 * save, so it must not wipe their results.
	 */
	it('keeps the template status apart from the other results', async () => {
		vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(templateResponse([]))))
		await import(MODULE)
		await flushAsyncWork()

		const saved = document.getElementById('etherpad-nextcloud-admin-status')
		saved.textContent = 'Settings saved.'
		saved.classList.add('ep-status-success')

		await uploadFile('agenda.pad', '---\n---\n')

		expect(saved.textContent).toBe('Settings saved.')
		expect(saved.classList.contains('ep-status-success')).toBe(true)
	})

	/**
	 * The server refuses it anyway, but only after the whole file has been read
	 * into memory and posted — where it can hit post_max_size instead, and the
	 * admin gets a failure that says nothing.
	 */
	it('refuses an oversized file before reading it', async () => {
		const posts = []
		vi.stubGlobal('fetch', vi.fn((url, options) => {
			if (options && options.method === 'POST') {
				posts.push(url)
			}
			return Promise.resolve(templateResponse([]))
		}))
		await import(MODULE)
		await flushAsyncWork()

		let read = false
		const input = document.getElementById('epnc-template-file')
		Object.defineProperty(input, 'files', {
			configurable: true,
			value: [{
				name: 'huge.pad',
				size: 3 * 1024 * 1024,
				text: () => { read = true; return Promise.resolve('x') },
			}],
		})
		input.dispatchEvent(new Event('change'))
		await flushAsyncWork()

		expect(read).toBe(false)
		expect(posts).toHaveLength(0)
		expect(status().textContent).toContain('too large')
	})

	/**
	 * An upload or delete starts a second listing while the first may still be
	 * in flight. Whichever answer arrives last used to win, which could put a
	 * deleted template back on the page.
	 */
	it('ignores a listing answer that a newer request has superseded', async () => {
		let releaseFirst
		const first = new Promise((resolve) => { releaseFirst = resolve })
		let call = 0
		vi.stubGlobal('fetch', vi.fn(() => {
			call += 1
			if (call === 1) {
				return first.then(() => templateResponse(['Stale.pad']))
			}
			return Promise.resolve(templateResponse(['Fresh.pad']))
		}))
		await import(MODULE)
		await flushAsyncWork()

		// Second listing answers first, then the first one comes back late.
		await uploadFile('Fresh.pad', '---\n---\n')
		releaseFirst()
		await flushAsyncWork()

		const names = [...list().querySelectorAll('.ep-template-name')].map((n) => n.textContent)
		expect(names).toEqual(['Fresh.pad'])
	})

	/** A file name is data, never markup. */
	it('renders a template name as text', async () => {
		vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(templateResponse(['<img src=x onerror=alert(1)>.pad']))))
		await import(MODULE)
		await flushAsyncWork()

		const name = list().querySelector('.ep-template-name')
		expect(name.textContent).toBe('<img src=x onerror=alert(1)>.pad')
		expect(name.querySelector('img')).toBeNull()
	})

	it('uploads as JSON and reloads the list', async () => {
		const calls = []
		vi.stubGlobal('fetch', vi.fn((url, options) => {
			calls.push({ url, options })
			return Promise.resolve(url === '/templates' && options && options.method === 'POST'
				? okResponse({ message: 'Template saved.' })
				: templateResponse(['Meeting notes.pad']))
		}))
		await import(MODULE)
		await flushAsyncWork()

		await uploadFile('Meeting notes.pad', 'content')

		const upload = calls.find((c) => c.options && c.options.method === 'POST')
		expect(upload.options.headers['Content-Type']).toBe('application/json')
		expect(JSON.parse(upload.options.body)).toMatchObject({ name: 'Meeting notes.pad', replace: false })
		expect(status().textContent).toContain('Template saved.')
	})

	/**
	 * The server refuses to overwrite unless asked, so a taken name comes back
	 * as a question. Confirming repeats the upload with replace set.
	 */
	it('asks before replacing a template of the same name', async () => {
		const bodies = []
		vi.stubGlobal('fetch', vi.fn((url, options) => {
			if (options && options.method === 'POST') {
				bodies.push(JSON.parse(options.body))
				return Promise.resolve(bodies.length === 1
					? { ok: false, status: 400, text: () => Promise.resolve(JSON.stringify({ ok: false, message: 'exists', field: 'template_exists' })) }
					: okResponse({ message: 'Template saved.' }))
			}
			return Promise.resolve(templateResponse([]))
		}))
		vi.stubGlobal('confirm', vi.fn(() => true))
		await import(MODULE)
		await flushAsyncWork()

		await uploadFile('Meeting notes.pad', 'content')

		expect(bodies.map((b) => b.replace)).toEqual([false, true])
		expect(status().textContent).toContain('Template saved.')
	})

	it('leaves the template alone when the replace prompt is declined', async () => {
		const bodies = []
		vi.stubGlobal('fetch', vi.fn((url, options) => {
			if (options && options.method === 'POST') {
				bodies.push(JSON.parse(options.body))
				return Promise.resolve({ ok: false, status: 400, text: () => Promise.resolve(JSON.stringify({ ok: false, message: 'exists', field: 'template_exists' })) })
			}
			return Promise.resolve(templateResponse([]))
		}))
		vi.stubGlobal('confirm', vi.fn(() => false))
		await import(MODULE)
		await flushAsyncWork()

		await uploadFile('Meeting notes.pad', 'content')

		expect(bodies).toHaveLength(1)
		expect(status().textContent).toBe('')
	})

	it('deletes after confirmation and skips it otherwise', async () => {
		const posts = []
		vi.stubGlobal('fetch', vi.fn((url, options) => {
			if (options && options.method === 'POST') {
				posts.push(url)
				return Promise.resolve(okResponse({ message: 'Template deleted.', name: 'Retro.pad' }))
			}
			return Promise.resolve(templateResponse(['Retro.pad']))
		}))
		const confirmMock = vi.fn(() => false)
		vi.stubGlobal('confirm', confirmMock)
		await import(MODULE)
		await flushAsyncWork()

		rows()[0].querySelector('button').click()
		await flushAsyncWork()
		expect(posts).toHaveLength(0)

		confirmMock.mockReturnValue(true)
		rows()[0].querySelector('button').click()
		await flushAsyncWork()
		expect(posts).toEqual(['/templates/delete'])
	})

	const uploadFile = async (name, content, size = content.length) => {
		const input = document.getElementById('epnc-template-file')
		Object.defineProperty(input, 'files', {
			configurable: true,
			value: [{ name, size, text: () => Promise.resolve(content) }],
		})
		input.dispatchEvent(new Event('change'))
		await flushAsyncWork()
	}
})
