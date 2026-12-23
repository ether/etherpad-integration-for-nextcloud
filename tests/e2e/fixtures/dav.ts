/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * Copyright (c) 2026 Jacob Bühler
 */
import { E2E } from './env'

export const basicAuthHeader = (): string => {
	const auth = Buffer.from(`${E2E.user}:${E2E.appPassword}`).toString('base64')
	return `Basic ${auth}`
}

const parseJsonResponse = async (res: Response): Promise<unknown> => {
	const text = await res.text()
	try {
		return text !== '' ? JSON.parse(text) : null
	} catch (error) {
		throw new Error(`Expected JSON response but got HTTP ${res.status}: ${text.slice(0, 200)}`)
	}
}

const davUrl = (relativePath: string, uid: string = E2E.user): string => {
	const path = relativePath.replace(/^\/+/, '').split('/').map(encodeURIComponent).join('/')
	return `${E2E.baseURL}/remote.php/dav/files/${encodeURIComponent(uid)}/${path}`
}

/**
 * The trash helpers run in globalTeardown, which Playwright does not put a
 * timeout on. Without a bound, a wedged instance leaves the runner hanging
 * after the report is already written until CI kills the job — housekeeping
 * deciding whether the run passed, which is exactly what it must not do.
 */
const TRASH_REQUEST_TIMEOUT_MS = 30_000

const sleep = (ms: number): Promise<void> => new Promise((resolve) => setTimeout(resolve, ms))

/** Decode the XML entities WebDAV property text can carry (not URL-encoding). */
const xmlUnescape = (value: string): string => value
	.replace(/&lt;/g, '<')
	.replace(/&gt;/g, '>')
	.replace(/&quot;/g, '"')
	.replace(/&apos;/g, "'")
	.replace(/&#(\d+);/g, (_, code) => String.fromCharCode(Number(code)))
	.replace(/&amp;/g, '&')

/**
 * Run `request()` until it stops returning a transient WebDAV state.
 * A freshly created/just-closed .pad is briefly held by NC's sync write
 * while Etherpad mirrors content back, and PROPFIND just after a UI
 * create can race the filecache; both surfaces as one of the codes in
 * `retryOn`. Up to `maxAttempts` tries with linear backoff.
 *
 * `accept` returns true for terminal success (typically 2xx + 207).
 */
const withDavRetry = async (
	request: () => Promise<Response>,
	options: { retryOn: number[], accept: (status: number) => boolean, maxAttempts?: number, label: string },
): Promise<Response> => {
	const maxAttempts = options.maxAttempts ?? 5
	let lastStatus = 0
	for (let attempt = 0; attempt < maxAttempts; attempt++) {
		const res = await request()
		if (options.accept(res.status)) {
			return res
		}
		lastStatus = res.status
		if (!options.retryOn.includes(res.status)) {
			throw new Error(`WebDAV ${options.label} failed with HTTP ${res.status}`)
		}
		await sleep(500 + attempt * 500)
	}
	throw new Error(`WebDAV ${options.label} still failing after ${maxAttempts} attempts (last HTTP ${lastStatus})`)
}

/**
 * Delete a file or folder through WebDAV. Used for teardown so browser
 * specs do not leave pads behind on a shared target instance.
 *
 * With `pastTrash`, the delete skips the trash (`X-NC-Skip-Trashbin`), as a
 * client may ask it to: the file is gone for good at once.
 */
export const deleteViaDav = async (relativePath: string, options: { pastTrash?: boolean } = {}): Promise<void> => {
	const path = relativePath.replace(/^\/+/, '')
	const headers: Record<string, string> = { Authorization: basicAuthHeader() }
	if (options.pastTrash === true) {
		headers['X-NC-Skip-Trashbin'] = 'true'
	}
	// 404 is a successful no-op for cleanup (file already gone). 423
	// (Locked) is briefly hit when a pad was just closed and Etherpad's
	// sync write still holds the file lock — retry until it clears.
	await withDavRetry(
		() => fetch(davUrl(path), { method: 'DELETE', headers }),
		{
			retryOn: [423],
			accept: (status) => status < 300 || status === 404,
			label: `DELETE ${path}`,
		},
	)
}

export const putFileViaDav = async (relativePath: string, content: string): Promise<void> => {
	const path = relativePath.replace(/^\/+/, '')
	const res = await fetch(davUrl(path), {
		method: 'PUT',
		headers: {
			Authorization: basicAuthHeader(),
			'Content-Type': 'text/plain; charset=UTF-8',
		},
		body: content,
	})
	if (!res.ok && res.status !== 201 && res.status !== 204) {
		throw new Error(`WebDAV PUT ${path} failed with HTTP ${res.status}`)
	}
}

/** Create a collection (folder) via WebDAV MKCOL. 405 (already exists) is a no-op. */
export const mkcolViaDav = async (relativePath: string): Promise<void> => {
	const path = relativePath.replace(/^\/+/, '')
	const res = await fetch(davUrl(path), { method: 'MKCOL', headers: { Authorization: basicAuthHeader() } })
	if (!res.ok && res.status !== 201 && res.status !== 405) {
		throw new Error(`WebDAV MKCOL ${path} failed with HTTP ${res.status}`)
	}
}

/**
 * Shared MOVE/COPY driver with a bounded lock retry.
 *
 * A pad that was just created/closed may still be locked by the sync
 * write. NC surfaces that lock inconsistently as either 423 (Locked) or
 * an uncaught LockedException — and in the 500 case the response body is
 * NC's generic HTML error page with no "locked" marker (confirmed in the
 * server log: `OCP\Lock\LockedException` rendered as a plain 500). So the
 * lock is *not* distinguishable from the response alone; we retry both
 * 423 and 500 with backoff.
 *
 * This does not weaken what the move/rename specs verify. They assert the
 * binding survives a move — which would regress as a *failed reopen
 * afterwards*, not as a MOVE returning 500 (MOVE/COPY status is NC-core
 * plumbing, not our plugin). A genuinely broken, deterministic 500 here
 * would also exhaust the bounded retries and still fail loudly.
 */
const davMoveOrCopy = async (method: 'MOVE' | 'COPY', srcPath: string, destPath: string): Promise<void> => {
	await withDavRetry(
		() => fetch(davUrl(srcPath), {
			method,
			headers: { Authorization: basicAuthHeader(), Destination: davUrl(destPath), Overwrite: 'F' },
		}),
		{ retryOn: [423, 500], accept: (status) => status < 300, label: `${method} ${srcPath} -> ${destPath}` },
	)
}

/** Move/rename a file via WebDAV MOVE. The file id is preserved across a move. */
export const moveViaDav = async (srcRelativePath: string, destRelativePath: string): Promise<void> => {
	await davMoveOrCopy('MOVE', srcRelativePath.replace(/^\/+/, ''), destRelativePath.replace(/^\/+/, ''))
}

/** Read a file's raw bytes via WebDAV GET. Retries on the post-create lock race. */
export const getFileViaDav = async (relativePath: string): Promise<string> => {
	const path = relativePath.replace(/^\/+/, '')
	const res = await withDavRetry(
		() => fetch(davUrl(path), { method: 'GET', headers: { Authorization: basicAuthHeader() } }),
		{ retryOn: [423, 404], accept: (status) => status >= 200 && status < 300, label: `GET ${path}` },
	)
	return res.text()
}

/**
 * Ask one of the plugin's authenticated `/api/v1/...` endpoints using the
 * app password over BasicAuth, with $form as the body of a POST - as
 * another account when $as names one. Returns the parsed JSON body plus
 * the HTTP status.
 */
const padApi = async (
	method: 'GET' | 'POST',
	endpoint: string,
	form: Record<string, string> | null = null,
	as: { uid: string, password: string } | null = null,
): Promise<{ status: number, body: unknown }> => {
	const url = `${E2E.baseURL}/index.php/apps/etherpad_nextcloud/api/v1/${endpoint.replace(/^\/+/, '')}`
	const res = await fetch(url, {
		method,
		headers: {
			Authorization: as === null ? basicAuthHeader() : `Basic ${Buffer.from(`${as.uid}:${as.password}`).toString('base64')}`,
			Accept: 'application/json',
			'OCS-APIRequest': 'true',
			...(form === null ? {} : { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' }),
		},
		body: form === null ? undefined : new URLSearchParams(form).toString(),
	})
	const text = await res.text()
	let body: unknown = null
	try {
		body = text !== '' ? JSON.parse(text) : null
	} catch {
		body = text
	}
	return { status: res.status, body }
}

/** POST to one of the plugin's endpoints; see padApi(). */
export const padApiPost = (
	endpoint: string,
	form: Record<string, string> | null = null,
	as: { uid: string, password: string } | null = null,
): Promise<{ status: number, body: unknown }> => padApi('POST', endpoint, form, as)

/** GET one of the plugin's endpoints; see padApi(). */
export const padApiGet = (
	endpoint: string,
	as: { uid: string, password: string } | null = null,
): Promise<{ status: number, body: unknown }> => padApi('GET', endpoint, null, as)

/**
 * Whether a file or folder is there, asked once: the readers above wait
 * out a 404 as a create not yet visible, which here is the answer.
 */
export const existsViaDav = async (relativePath: string): Promise<boolean> => {
	const res = await fetch(davUrl(relativePath.replace(/^\/+/, '')), {
		method: 'PROPFIND',
		headers: { Authorization: basicAuthHeader(), Depth: '0' },
	})
	if (res.status === 404) {
		return false
	}
	if (res.status === 207) {
		return true
	}
	throw new Error(`PROPFIND ${relativePath} answered HTTP ${res.status}`)
}

const appConfigUrl = (key: string): string =>
	`${E2E.baseURL}/ocs/v2.php/apps/provisioning_api/api/v1/config/apps/etherpad_nextcloud/${key}`

/**
 * The login password, not the app password the helpers around this use:
 * writing app config needs Nextcloud's password confirmation, which a
 * session opened with a token never holds.
 */
const adminAuthHeader = (): string =>
	`Basic ${Buffer.from(`${E2E.user}:${E2E.password}`).toString('base64')}`

const ocsAppConfig = async (key: string, init: RequestInit, what: string): Promise<unknown> => {
	const res = await fetch(appConfigUrl(key), {
		...init,
		headers: {
			Authorization: adminAuthHeader(),
			'OCS-APIRequest': 'true',
			Accept: 'application/json',
			...(init.headers ?? {}),
		},
	})
	const payload = await parseJsonResponse(res) as {
		ocs?: { meta?: { statuscode?: number, message?: string }, data?: unknown }
	}
	const statusCode = Number(payload?.ocs?.meta?.statuscode ?? 0)
	if (!res.ok || statusCode < 100 || statusCode >= 300) {
		throw new Error(`${what} ${key} failed with HTTP ${res.status} / OCS ${statusCode}: ${payload?.ocs?.meta?.message || 'unknown error'}`)
	}
	return payload?.ocs?.data
}

/**
 * Read one of the app's config values; an unset key answers ''.
 *
 * The provisioning API wraps the value once more, `{ data: value }`. Made
 * a string as it came, that object read `[object Object]`, which a spec
 * then wrote back as the admin's value. Anything but a string is refused
 * for the same reason: a restore must not write what was never there.
 */
export const getAppConfig = async (key: string): Promise<string> => {
	const answer = await ocsAppConfig(key, { method: 'GET' }, 'Reading') as { data?: unknown } | null
	const value = answer?.data
	if (typeof value !== 'string') {
		throw new Error(`Reading ${key} answered no value: ${JSON.stringify(answer)}`)
	}
	return value
}

/** Remove one of the app's config values, so it reads its default again. */
export const deleteAppConfig = async (key: string): Promise<void> => {
	await ocsAppConfig(key, { method: 'DELETE' }, 'Deleting')
}

/** Set one of the app's config values; the E2E account is the admin. */
export const setAppConfig = async (key: string, value: string): Promise<void> => {
	await ocsAppConfig(key, {
		method: 'POST',
		headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
		body: new URLSearchParams({ value }).toString(),
	}, 'Setting')
}

/**
 * Put back a config value as getAppConfig() read it before a spec changed
 * it: unset again if it was, rather than set to ''.
 */
export const restoreAppConfig = async (key: string, before: string): Promise<void> => {
	await (before === '' ? deleteAppConfig(key) : setAppConfig(key, before))
}

/**
 * The pad a file opens on, as the open answers it to someone who may write
 * the file; anything but an opened pad is thrown.
 */
export const padOfFile = async (fileId: number): Promise<string> => {
	const opened = await padApiPost('pads/open-by-id', { fileId: String(fileId) })
	const padId = (opened.body as { pad_id?: unknown } | null)?.pad_id
	if (opened.status !== 200 || typeof padId !== 'string' || padId === '') {
		throw new Error(`Opening file ${fileId} answered HTTP ${opened.status}: ${JSON.stringify(opened.body)}`)
	}
	return padId
}

/** Return the display name NC exposes for the primary E2E account. */
export const getCurrentUserDisplayName = async (): Promise<string> => {
	const res = await fetch(`${E2E.baseURL}/ocs/v2.php/cloud/user?format=json`, {
		headers: {
			Authorization: basicAuthHeader(),
			'OCS-APIRequest': 'true',
			Accept: 'application/json',
		},
	})
	const payload = await parseJsonResponse(res) as {
		ocs?: { meta?: { statuscode?: number, message?: string }, data?: Record<string, unknown> }
	}
	const statusCode = Number(payload?.ocs?.meta?.statuscode ?? 0)
	if (!res.ok || statusCode < 100 || statusCode >= 300) {
		throw new Error(`OCS current-user lookup failed with HTTP ${res.status} / OCS ${statusCode}: ${payload?.ocs?.meta?.message || 'unknown error'}`)
	}
	const data = payload?.ocs?.data || {}
	const displayName = String(data['display-name'] || data.displayname || data.displayName || '').trim()
	return displayName !== '' ? displayName : E2E.user
}

/**
 * Server-side WebDAV COPY. The copy receives a new file id, so any
 * existing binding row stays attached to the source — the destination
 * shows up as an orphaned .pad in the viewer flow. Used by the orphan-
 * recovery spec to set up that exact state without poking the DB.
 */
export const copyViaDav = async (srcRelativePath: string, destRelativePath: string): Promise<void> => {
	await davMoveOrCopy('COPY', srcRelativePath.replace(/^\/+/, ''), destRelativePath.replace(/^\/+/, ''))
}

const trashbinUrl = (subpath: string = ''): string => {
	const tail = subpath.replace(/^\/+/, '').split('/').map(encodeURIComponent).join('/')
	const suffix = tail === '' ? '' : `/${tail}`
	return `${E2E.baseURL}/remote.php/dav/trashbin/${encodeURIComponent(E2E.user)}${suffix}`
}

/**
 * List trashbin entries that originally carried `originalFileName`. NC
 * renames trashed files to `<name>.d<timestamp>` server-side, so the
 * trashed entry's `name` does not equal the file's pre-trash name; the
 * original name is exposed via the `nc:trashbin-filename` property.
 *
 * Returns the trashbin path (relative to trashbin root) so callers can
 * issue a MOVE for restore.
 */
export const findTrashbinEntry = async (originalFileName: string): Promise<string | null> => {
	const match = (await listTrashbinEntries())
		.find((candidate) => candidate.originalName === originalFileName)
	return match ? match.entry : null
}

/**
 * Every entry currently in the trash, as `{ entry, originalName }` — the
 * entry being the path below the trash root, which is what a MOVE or
 * DELETE needs. Used by `findTrashbinEntry` and by the global teardown's
 * sweep.
 */
export const listTrashbinEntries = async (): Promise<{ entry: string, originalName: string }[]> => {
	const body = '<?xml version="1.0"?>\n'
		+ '<d:propfind xmlns:d="DAV:" xmlns:nc="http://nextcloud.org/ns" xmlns:oc="http://owncloud.org/ns">\n'
		+ '  <d:prop><nc:trashbin-filename/><oc:trashbin-original-filename/></d:prop>\n'
		+ '</d:propfind>'
	const res = await withDavRetry(
		() => fetch(trashbinUrl('trash'), {
			method: 'PROPFIND',
			headers: {
				Authorization: basicAuthHeader(),
				Depth: '1',
				'Content-Type': 'application/xml; charset=UTF-8',
			},
			body,
			signal: AbortSignal.timeout(TRASH_REQUEST_TIMEOUT_MS),
		}),
		{ retryOn: [423], accept: (status) => status < 300, label: 'PROPFIND trashbin' },
	)
	const xml = await res.text()
	// Parse minimally: walk each <d:response>, extract href + the
	// original-filename property.
	const prefix = `/remote.php/dav/trashbin/${E2E.user}/`
	const entries: { entry: string, originalName: string }[] = []
	for (const chunk of xml.split(/<d:response[\s>]/i).slice(1)) {
		const hrefMatch = chunk.match(/<d:href[^>]*>([^<]+)<\/d:href>/i)
		const originalMatch = chunk.match(/<(?:oc:trashbin-original-filename|nc:trashbin-filename)[^>]*>([^<]+)<\/(?:oc:trashbin-original-filename|nc:trashbin-filename)>/i)
		if (!hrefMatch || !originalMatch) {
			continue
		}
		// One entry with a stray % sequence must not take the whole listing
		// down with it — that is the failure this listing exists to survive.
		let href: string
		try {
			href = decodeURIComponent(hrefMatch[1].trim())
		} catch {
			continue
		}
		if (!href.startsWith(prefix)) {
			continue
		}
		entries.push({
			entry: href.slice(prefix.length).replace(/\/+$/, ''),
			// The property value is XML text (XML-escaped), not URL-encoded,
			// so unescape XML entities — not decodeURIComponent, which would
			// throw on a literal '%' and leave entities like &amp; intact.
			originalName: xmlUnescape(originalMatch[1].trim()),
		})
	}
	return entries
}

/** What a trashed entry holds now. `entry` is a path as returned by `listTrashbinEntries`. */
export const getTrashbinEntryContent = async (entry: string): Promise<string> => {
	const res = await withDavRetry(
		() => fetch(trashbinUrl(entry), {
			method: 'GET',
			headers: { Authorization: basicAuthHeader() },
			signal: AbortSignal.timeout(TRASH_REQUEST_TIMEOUT_MS),
		}),
		{ retryOn: [423], accept: (status) => status >= 200 && status < 300, label: `GET ${entry}` },
	)
	return res.text()
}

/**
 * Permanently remove one trashed entry, the way the trash view's "Delete
 * permanently" action does. `entry` is a path as returned by
 * `listTrashbinEntries`.
 */
export const purgeTrashbinEntry = async (entry: string): Promise<void> => {
	await withDavRetry(
		() => fetch(trashbinUrl(entry), {
			method: 'DELETE',
			headers: { Authorization: basicAuthHeader() },
			signal: AbortSignal.timeout(TRASH_REQUEST_TIMEOUT_MS),
		}),
		// 404 means it is already gone — same end state.
		{ retryOn: [423], accept: (status) => status < 300 || status === 404, label: `DELETE ${entry}` },
	)
}

/**
 * Restore a trashed file via WebDAV MOVE — the Files-app trash UI does
 * the same thing under the hood, but driving it through the API instead
 * of the virtualized trash row list keeps the spec stable when NC's
 * trash view changes its DOM shape across releases.
 */
export const restoreFromTrashViaDav = async (originalFileName: string): Promise<void> => {
	const entry = await findTrashbinEntry(originalFileName)
	if (entry === null) {
		throw new Error(`No trashbin entry found for "${originalFileName}".`)
	}
	await withDavRetry(
		() => fetch(trashbinUrl(entry), {
			method: 'MOVE',
			headers: {
				Authorization: basicAuthHeader(),
				Destination: trashbinUrl('restore/' + originalFileName),
			},
			signal: AbortSignal.timeout(TRASH_REQUEST_TIMEOUT_MS),
		}),
		{ retryOn: [423], accept: (status) => status < 300, label: `MOVE restore ${originalFileName}` },
	)
}

/**
 * The paths currently shared with the secondary account, read through the
 * OCS share API as that user.
 *
 * The user-share spec calls its own docblock's bluff with this: "NC's
 * share API is the authoritative boundary". Asserting a revoke through
 * the Files UI depends on when the view finishes rendering, and a list
 * that has not rendered yet looks exactly like one the row is gone from.
 */
export const sharedWithMePaths = async (): Promise<string[]> => {
	const user = E2E.secondaryUser
	const password = E2E.secondaryAppPassword
	if (user === null || password === null) {
		throw new Error('sharedWithMePaths needs E2E_USER2 and E2E_USER2_APP_PASSWORD.')
	}
	const res = await fetch(`${E2E.baseURL}/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json&shared_with_me=true`, {
		headers: {
			Authorization: `Basic ${Buffer.from(`${user}:${password}`).toString('base64')}`,
			'OCS-APIRequest': 'true',
			Accept: 'application/json',
		},
	})
	const payload = await parseJsonResponse(res) as {
		ocs?: { meta?: { statuscode?: number, message?: string }, data?: { path?: string }[] }
	}
	const statusCode = Number(payload?.ocs?.meta?.statuscode ?? 0)
	if (!res.ok || statusCode < 100 || statusCode >= 300) {
		throw new Error(`OCS shared-with-me lookup failed with HTTP ${res.status} / OCS ${statusCode}: ${payload?.ocs?.meta?.message || 'unknown error'}`)
	}
	return (payload?.ocs?.data || []).map((share) => String(share.path || ''))
}

/**
 * Create a pad at an exact path through the app's own API, and return the
 * Etherpad address it was given. As the E2E account, or as `as`.
 *
 * The address is what makes a test able to say *which* pad was opened.
 * Asserting that a viewer appeared is not enough: the bug this guards
 * against opened a viewer just as happily, for the wrong document.
 */
export const createPadAtPath = async (
	absolutePath: string,
	accessMode = 'public',
	as: { uid: string, password: string } | null = null,
): Promise<{ path: string, padUrl: string }> => {
	const res = await fetch(`${E2E.baseURL}/index.php/apps/etherpad_nextcloud/api/v1/pads`, {
		method: 'POST',
		headers: {
			Authorization: as === null ? basicAuthHeader() : `Basic ${Buffer.from(`${as.uid}:${as.password}`).toString('base64')}`,
			'OCS-APIRequest': 'true',
			'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
			Accept: 'application/json',
		},
		body: new URLSearchParams({ file: absolutePath, accessMode }),
	})
	// Status first, body second: an HTML error page would make
	// parseJsonResponse throw its own generic message, and the path that
	// failed — the one detail that says which of two confusable names it
	// was — would never reach the report.
	const text = await res.text()
	let payload: { file?: string, pad_url?: string, message?: string } | null = null
	try {
		payload = text !== '' ? JSON.parse(text) : null
	} catch {
		payload = null
	}
	if (!res.ok) {
		const detail = payload?.message || text.slice(0, 200) || 'no response body'
		throw new Error(`Pad create failed for "${absolutePath}" with HTTP ${res.status}: ${detail}`)
	}
	if (payload === null) {
		throw new Error(`Pad create for "${absolutePath}" answered HTTP ${res.status} with a non-JSON body: ${text.slice(0, 200)}`)
	}
	const path = String(payload?.file || '')
	const padUrl = String(payload?.pad_url || '')
	if (path === '' || padUrl === '') {
		throw new Error(`Pad create response for "${absolutePath}" carried no path and pad URL.`)
	}
	return { path, padUrl }
}

/**
 * PROPFIND for the file's fileid. Used by specs that need the numeric id
 * for cross-user / API permission checks. Throws if the file is missing
 * or the fileid prop cannot be parsed.
 */
export const propfindFileId = async (
	relativePath: string,
	as: { uid: string, password: string } | null = null,
): Promise<number> => {
	const path = relativePath.replace(/^\/+/, '')
	const body = '<?xml version="1.0"?>\n'
		+ '<d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">\n'
		+ '  <d:prop><oc:fileid/></d:prop>\n'
		+ '</d:propfind>'

	// PROPFIND right after a UI-driven create sometimes hits 404 because
	// NC's filecache propagation lags the create response by a few ms;
	// retry until the file is visible to DAV.
	const res = await withDavRetry(
		() => fetch(davUrl(path, as?.uid), {
			method: 'PROPFIND',
			headers: {
				Authorization: as === null ? basicAuthHeader() : `Basic ${Buffer.from(`${as.uid}:${as.password}`).toString('base64')}`,
				Depth: '0',
				'Content-Type': 'application/xml; charset=UTF-8',
			},
			body,
		}),
		{
			retryOn: [404],
			accept: (status) => status === 207 || (status >= 200 && status < 300),
			label: `PROPFIND ${path}`,
		},
	)
	const text = await res.text()
	const match = text.match(/<oc:fileid[^>]*>(\d+)<\/oc:fileid>/i)
	const parsed = match ? Number(match[1]) : NaN
	if (!Number.isFinite(parsed) || parsed <= 0) {
		throw new Error(`Could not extract oc:fileid for ${path} from PROPFIND response.`)
	}
	return parsed
}

/**
 * Permission bitmask for a public link share, as OCS spells it.
 * Read alone makes a pad open read-only, which is a different code path
 * in the app — a spec that wants to compare against the pad's own
 * address has to hand out edit rights, because a read-only open
 * deliberately serves the read-only pad id or a snapshot instead.
 */
export const SHARE_PERMISSION_READ = 1
export const SHARE_PERMISSION_READ_WRITE = 3

export const createPublicShare = async (
	relativePath: string,
	permissions: number,
	password?: string,
): Promise<{ token: string, url: string }> => {
	const body = new URLSearchParams()
	body.set('path', '/' + relativePath.replace(/^\/+/, ''))
	body.set('shareType', '3')
	body.set('permissions', String(permissions))
	if (password !== undefined) {
		body.set('password', password)
	}

	const res = await fetch(`${E2E.baseURL}/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json`, {
		method: 'POST',
		headers: {
			Authorization: basicAuthHeader(),
			'OCS-APIRequest': 'true',
			'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
			Accept: 'application/json',
		},
		body,
	})
	const payload = await parseJsonResponse(res) as {
		ocs?: { meta?: { statuscode?: number, message?: string }, data?: { token?: string, url?: string } }
	}
	const statusCode = Number(payload?.ocs?.meta?.statuscode ?? 0)
	if (!res.ok || statusCode < 100 || statusCode >= 300) {
		throw new Error(`OCS share create failed with HTTP ${res.status} / OCS ${statusCode}: ${payload?.ocs?.meta?.message || 'unknown error'}`)
	}
	const token = String(payload?.ocs?.data?.token || '')
	const url = String(payload?.ocs?.data?.url || '')
	if (token === '' || url === '') {
		throw new Error('OCS share create response did not include token and url.')
	}
	return { token, url }
}

/** Read-only public link share — the common case. */
export const createPublicReadShare = async (relativePath: string): Promise<{ token: string, url: string }> =>
	createPublicShare(relativePath, SHARE_PERMISSION_READ)

/**
 * Create a share through the OCS share API, as the E2E account or as `as`,
 * and return its id; `what` names it in an error.
 *
 * A file created moments ago is visible over WebDAV — the spec may have
 * read its file id already — but the share API can still answer 404 for
 * the same path. Seen on a Nextcloud 31 CI runner, never on a local stack,
 * which is what a propagation race looks like. Retry that one status;
 * anything else is a real answer and is raised as-is.
 */
const createShare = async (
	body: URLSearchParams,
	what: string,
	as: { uid: string, password: string } | null = null,
): Promise<string> => {
	let payload: {
		ocs?: { meta?: { statuscode?: number, message?: string }, data?: { id?: string | number } }
	} = {}
	let res!: Response
	for (let attempt = 0; attempt < 5; attempt++) {
		res = await fetch(`${E2E.baseURL}/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json`, {
			method: 'POST',
			headers: {
				Authorization: as === null ? basicAuthHeader() : `Basic ${Buffer.from(`${as.uid}:${as.password}`).toString('base64')}`,
				'OCS-APIRequest': 'true',
				'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
				Accept: 'application/json',
			},
			body,
		})
		payload = await parseJsonResponse(res) as typeof payload
		if (Number(payload?.ocs?.meta?.statuscode ?? 0) !== 404) {
			break
		}
		await sleep(500 + attempt * 500)
	}
	const statusCode = Number(payload?.ocs?.meta?.statuscode ?? 0)
	if (!res.ok || statusCode < 100 || statusCode >= 300) {
		throw new Error(`OCS ${what} failed with HTTP ${res.status} / OCS ${statusCode}: ${payload?.ocs?.meta?.message || 'unknown error'}`)
	}
	const id = String(payload?.ocs?.data?.id ?? '')
	if (id === '') {
		throw new Error(`OCS ${what} response did not include an id.`)
	}
	return id
}

/**
 * Create a user-to-user share (`shareType=0`) granting `shareWith` the
 * given permissions on the file at `relativePath` — the shared
 * implementation behind the read and write helpers below. Returns the OCS
 * share id so callers can revoke through `deleteShareById`.
 */
export const createUserShare = async (
	relativePath: string,
	shareWith: string,
	permissions: number = SHARE_PERMISSION_READ,
	as: { uid: string, password: string } | null = null,
): Promise<{ id: string }> => {
	const body = new URLSearchParams()
	body.set('path', '/' + relativePath.replace(/^\/+/, ''))
	body.set('shareType', '0')
	body.set('shareWith', shareWith)
	body.set('permissions', String(permissions))
	return { id: await createShare(body, 'user-share create', as) }
}

/**
 * Read-only user share. For a protected pad the recipient gets the stored
 * snapshot and no pad at all; for a public one they get Etherpad's
 * read-only view, which is still a pad URL.
 */
export const createUserReadShare = async (relativePath: string, shareWith: string): Promise<{ id: string }> =>
	createUserShare(relativePath, shareWith, SHARE_PERMISSION_READ)

/** Writable user share: the recipient opens the editable pad. */
export const createUserWriteShare = async (
	relativePath: string,
	shareWith: string,
	as: { uid: string, password: string } | null = null,
): Promise<{ id: string }> => createUserShare(relativePath, shareWith, SHARE_PERMISSION_READ_WRITE, as)

/**
 * Share a folder with the secondary account as a federated share
 * (`shareType=6`) addressed to this same Nextcloud, and accept it as that
 * account. Returns the OCS share id, which `deleteShareById` revokes, the
 * recipient's mount with it, and the path the share is mounted at in the
 * recipient's files.
 */
export const createFederatedShareWithSecondary = async (relativePath: string): Promise<{ id: string, mountPath: string }> => {
	const user = E2E.secondaryUser
	const password = E2E.secondaryAppPassword
	if (user === null || password === null) {
		throw new Error('createFederatedShareWithSecondary needs E2E_USER2 and E2E_USER2_APP_PASSWORD.')
	}
	const ocs = async <T>(path: string, init: RequestInit, auth: string, what: string): Promise<T> => {
		const res = await fetch(`${E2E.baseURL}/ocs/v2.php/apps/files_sharing/api/v1/${path}?format=json`, {
			...init,
			headers: { Authorization: auth, 'OCS-APIRequest': 'true', Accept: 'application/json', ...(init.headers ?? {}) },
		})
		const payload = await parseJsonResponse(res) as { ocs?: { meta?: { statuscode?: number, message?: string }, data?: T } }
		const statusCode = Number(payload?.ocs?.meta?.statuscode ?? 0)
		if (!res.ok || statusCode < 100 || statusCode >= 300) {
			throw new Error(`OCS ${what} failed with HTTP ${res.status} / OCS ${statusCode}: ${payload?.ocs?.meta?.message || 'unknown error'}`)
		}
		return payload?.ocs?.data as T
	}
	const recipient = `Basic ${Buffer.from(`${user}:${password}`).toString('base64')}`

	const folder = '/' + relativePath.replace(/^\/+|\/+$/g, '')
	const id = await createShare(new URLSearchParams({
		path: folder,
		shareType: '6',
		shareWith: `${user}@${E2E.baseURL.replace(/^https?:\/\//, '')}`,
		// Read, update, create, delete: the recipient may write.
		permissions: '15',
	}), 'federated share create')

	// Offered under the shared folder's name.
	const name = '/' + folder.split('/').pop()
	let pendingId = ''
	for (let attempt = 0; attempt < 10 && pendingId === ''; attempt++) {
		const pending = await ocs<{ id?: string | number, name?: string }[]>('remote_shares/pending', {}, recipient, 'pending federated shares')
		pendingId = String((pending || []).find((offer) => offer.name === name)?.id ?? '')
		if (pendingId === '') {
			await sleep(500 + attempt * 500)
		}
	}
	if (pendingId === '') {
		throw new Error(`No federated share of ${name} reached ${user}.`)
	}
	await ocs(`remote_shares/pending/${encodeURIComponent(pendingId)}`, { method: 'POST' }, recipient, 'federated share accept')
	const accepted = await ocs<{ id?: string | number, mountpoint?: string }[]>('remote_shares', {}, recipient, 'accepted federated shares')
	const mountPath = String((accepted || []).find((share) => String(share.id) === pendingId)?.mountpoint ?? '')
	if (mountPath === '') {
		throw new Error(`The accepted federated share of ${name} has no mount point.`)
	}
	return { id, mountPath }
}

/**
 * Revoke a share by its OCS id. Used by both link-share and user-share
 * teardown paths. 404 from a stale id is treated as a successful no-op.
 */
export const deleteShareById = async (id: string): Promise<void> => {
	if (id === '') {
		return
	}
	const res = await fetch(`${E2E.baseURL}/ocs/v2.php/apps/files_sharing/api/v1/shares/${encodeURIComponent(id)}?format=json`, {
		method: 'DELETE',
		headers: {
			Authorization: basicAuthHeader(),
			'OCS-APIRequest': 'true',
			Accept: 'application/json',
		},
	})
	if (!res.ok && res.status !== 404) {
		throw new Error(`OCS share delete failed with HTTP ${res.status}`)
	}
}

/** The id of the link share with this token, or '' when there is none. */
const publicShareId = async (token: string): Promise<string> => {
	const lookup = await fetch(`${E2E.baseURL}/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json`, {
		headers: {
			Authorization: basicAuthHeader(),
			'OCS-APIRequest': 'true',
			Accept: 'application/json',
		},
	})
	if (!lookup.ok) {
		throw new Error(`OCS share lookup failed with HTTP ${lookup.status}`)
	}
	const payload = await parseJsonResponse(lookup) as {
		ocs?: { data?: Array<{ id?: string | number, token?: string }> }
	}
	const share = (payload?.ocs?.data || []).find((item) => String(item.token || '') === token)
	return share?.id === undefined || share.id === null ? '' : String(share.id)
}

export const deletePublicShare = async (token: string): Promise<void> => {
	if (token === '') {
		return
	}
	await deleteShareById(await publicShareId(token))
}

/** Give the link share with this token another password, as its owner does in Files. */
export const setPublicSharePassword = async (token: string, password: string): Promise<void> => {
	const id = await publicShareId(token)
	if (id === '') {
		throw new Error(`No link share has the token ${token}`)
	}
	const res = await fetch(`${E2E.baseURL}/ocs/v2.php/apps/files_sharing/api/v1/shares/${encodeURIComponent(id)}?format=json`, {
		method: 'PUT',
		headers: {
			Authorization: basicAuthHeader(),
			'OCS-APIRequest': 'true',
			'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
			Accept: 'application/json',
		},
		body: new URLSearchParams({ password }),
	})
	const payload = await parseJsonResponse(res) as { ocs?: { meta?: { statuscode?: number, message?: string } } }
	const statusCode = Number(payload?.ocs?.meta?.statuscode ?? 0)
	if (!res.ok || statusCode < 100 || statusCode >= 300) {
		throw new Error(`OCS share update failed with HTTP ${res.status} / OCS ${statusCode}: ${payload?.ocs?.meta?.message || 'unknown error'}`)
	}
}
