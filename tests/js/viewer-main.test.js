/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * Copyright (c) 2026 Jacob Bühler
 */

/**
 * Covers path and id resolution, opening and recovery, request supersession,
 * content refresh, sync teardown, and rendered Viewer states.
 *
 * The app does not bundle Vue, so the component's options object is exercised
 * directly with a controlled instance and vnode factory.
 */

import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushAsyncWork } from './flush.js'
import { FILE_CHANGED, LOCKED, LOST_RACE, MISSING_BINDING, MISSING_FRONTMATTER, UNANSWERED_TEXT, UNREACHABLE } from './answers.js'
import { brokenBody, jsonResponse } from './responses.js'

vi.mock('../../src/lib/oc-compat.js', () => ({
	ocGenerateUrl: (path) => path,
	ocRequestToken: () => 'csrf-token',
	t: vi.fn((app, text) => text),
}))
vi.mock('../../src/lib/pad-sync.js', () => ({
	createPadSync: vi.fn(() => ({
		configure: vi.fn(),
		installLifecycleHandlers: vi.fn(),
		removeLifecycleHandlers: vi.fn(),
		start: vi.fn(),
		stop: vi.fn(),
		fireAndForget: vi.fn(),
	})),
}))
vi.mock('../../src/lib/api-client.js', () => ({
	apiFindOriginalPad: vi.fn(),
	apiRecoverFromSnapshot: vi.fn(),
	apiResolvePadByPath: vi.fn(),
}))
vi.mock('../../src/lib/pad-content.js', () => ({
	loadPadContent: vi.fn(async () => ({ html: 'LOADED', isEmpty: false })),
}))
vi.mock('../../src/lib/pad-frame-srcdoc.js', () => ({
	buildPadFrameSrcdoc: vi.fn((url) => `SRCDOC:${url}`),
}))
// Keep isPadName real because it participates in path derivation.
vi.mock('../../src/lib/urls.js', async (importOriginal) => ({
	...await importOriginal(),
	parsePadPathFromDavHref: vi.fn(() => ''),
	parsePublicShareTokenFromLocation: vi.fn(() => ''),
}))

const { apiFindOriginalPad, apiRecoverFromSnapshot, apiResolvePadByPath } = await import('../../src/lib/api-client.js')
const { t } = await import('../../src/lib/oc-compat.js')

/** Runs $check with t() marking what it translates. */
const marked = async (check) => {
	t.mockImplementation((app, text) => '«' + text + '»')
	try {
		await check()
	} finally {
		t.mockImplementation((app, text) => text)
	}
}
const { loadPadContent } = await import('../../src/lib/pad-content.js')
const { parsePadPathFromDavHref, parsePublicShareTokenFromLocation } = await import('../../src/lib/urls.js')

let component

beforeAll(async () => {
	component = (await import('../../src/viewer-main.js')).default
})

beforeEach(() => {
	vi.clearAllMocks()
	parsePublicShareTokenFromLocation.mockReturnValue('')
	parsePadPathFromDavHref.mockReturnValue('')
})

afterEach(() => {
	vi.unstubAllGlobals()
	window.happyDOM?.setURL?.('http://localhost/')
})

// Build a non-reactive stand-in with live computed getters and bound methods.
function makeInstance(overrides = {}) {
	const ctx = {
		filename: '',
		basename: '',
		source: '',
		fileid: null,
		fileId: null,
		fileInfo: null,
		...component.data(),
		$emit: vi.fn(),
		$refs: {},
		// Vue would have drawn the card by then; tests put it into $refs.
		$nextTick: (fn) => { fn() },
		...overrides,
	}
	for (const [key, getter] of Object.entries(component.computed)) {
		Object.defineProperty(ctx, key, { configurable: true, get: () => getter.call(ctx) })
	}
	for (const [key, fn] of Object.entries(component.methods)) {
		ctx[key] = (...args) => fn.call(ctx, ...args)
	}
	return ctx
}

// Endpoint prefixes overlap, so compare their full paths.
const endpoint = (name) => `/apps/etherpad_nextcloud/api/v1/${name}`
const bodyOf = (call) => String(call?.[1]?.body || '')

const stubFetch = (impl) => {
	const mock = typeof impl === 'function' ? vi.fn(impl) : vi.fn().mockResolvedValue(impl)
	vi.stubGlobal('fetch', mock)
	return mock
}

const h = (tag, data, children) => ({
	tag,
	data: data || {},
	children: children == null
		? []
		: (Array.isArray(children) ? children.filter((c) => c != null) : [children]),
})

const hasClass = (node, cls) =>
	typeof node?.data?.class === 'string' && node.data.class.split(/\s+/).includes(cls)

const walk = (node, visit) => {
	if (!node || typeof node !== 'object') return
	visit(node)
	for (const child of node.children || []) walk(child, visit)
}

const findByClass = (root, cls) => {
	let found = null
	walk(root, (n) => { if (!found && hasClass(n, cls)) found = n })
	return found
}

const findByTag = (root, tag) => {
	const out = []
	walk(root, (n) => { if (n.tag === tag) out.push(n) })
	return out
}

const allText = (root) => {
	const parts = []
	walk(root, (n) => {
		for (const child of n.children || []) {
			if (typeof child === 'string') parts.push(child)
		}
	})
	return parts.join(' ')
}

describe('viewer component — computed path/id derivation', () => {
	it('derives filePath from a .pad fileInfo.path', () => {
		const vm = makeInstance({ fileInfo: { path: '/Notes/Standup.pad' } })
		expect(vm.filePath).toBe('/Notes/Standup.pad')
	})

	it('falls back to filename joined with the dir from the URL when fileInfo is absent', () => {
		const vm = makeInstance({ filename: 'Plan.pad' })
		expect(vm.filePath).toBe('/Plan.pad')
	})

	it('prefers the DAV-parsed source path when it is a .pad', () => {
		parsePadPathFromDavHref.mockReturnValue('/From/Dav.pad')
		const vm = makeInstance({ source: 'https://nc/remote.php/dav/files/u/From/Dav.pad' })
		expect(vm.filePath).toBe('/From/Dav.pad')
	})

	it('keeps a space before the extension', () => {
		const vm = makeInstance({ fileInfo: { path: '/Notes/Standup .pad' } })
		expect(vm.filePath).toBe('/Notes/Standup .pad')
	})

	it('keeps a leading space in the file name', () => {
		const vm = makeInstance({ filename: ' A.pad' })
		expect(vm.filePath).toBe('/ A.pad')
	})

	it('keeps a trailing space in the directory name', () => {
		const vm = makeInstance({ filename: 'A.pad', fileInfo: { dirname: '/Folder ' } })
		expect(vm.filePath).toBe('/Folder /A.pad')
	})

	it('keeps a trailing space in a directory taken from the URL', () => {
		window.happyDOM.setURL('http://localhost/apps/files?dir=' + encodeURIComponent('/Folder '))
		const vm = makeInstance({ filename: 'A.pad' })
		expect(vm.filePath).toBe('/Folder /A.pad')
	})

	it('builds a path from whatever name it has, and none from no name at all', () => {
		// A non-pad name still yields a path - the handler is only ever
		// mounted for the pad mime, so filtering here would hide a wiring
		// mistake rather than prevent one.
		const vm = makeInstance({ filename: 'notes.txt', basename: '' })
		expect(vm.filePath).toBe('/notes.txt')
		const empty = makeInstance({})
		expect(empty.filePath).toBe('')
	})

	it('resolves a positive numeric fileId from props, preferring fileid', () => {
		expect(makeInstance({ fileid: '42' }).resolvedFileId).toBe(42)
		expect(makeInstance({ fileId: 7 }).resolvedFileId).toBe(7)
		expect(makeInstance({ fileInfo: { id: 9 } }).resolvedFileId).toBe(9)
	})

	it('returns null resolvedFileId when no positive id is available', () => {
		expect(makeInstance({ fileid: 0 }).resolvedFileId).toBeNull()
		expect(makeInstance({}).resolvedFileId).toBeNull()
	})

	// The route id may describe a previous item after Viewer navigation.
	it('ignores the file id in the Files URL, whatever openfile says', () => {
		window.happyDOM.setURL('http://localhost/apps/files/files/77?openfile=true')
		expect(makeInstance({}).resolvedFileId).toBeNull()

		window.happyDOM.setURL('http://localhost/apps/files/files/77')
		expect(makeInstance({}).resolvedFileId).toBeNull()
	})

	it('still takes an id the Viewer supplies for that file', () => {
		window.happyDOM.setURL('http://localhost/apps/files/files/77?openfile=true')
		expect(makeInstance({ fileInfo: { id: 9, path: '/x.pad' } }).resolvedFileId).toBe(9)
	})
})

describe('viewer component — open key', () => {
	it('watches a single key', () => {
		expect(Object.keys(component.watch)).toEqual(['openKey'])
		expect(component.watch.openKey.immediate).toBe(true)
	})

	it('changes when either the path or the id changes', () => {
		const base = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })
		const otherId = makeInstance({ fileid: 43, fileInfo: { path: '/x.pad' } })
		const otherPath = makeInstance({ fileid: 42, fileInfo: { path: '/y.pad' } })

		expect(base.openKey).not.toBe(otherId.openKey)
		expect(base.openKey).not.toBe(otherPath.openKey)
		expect(base.openKey).toBe(makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } }).openKey)
	})
})

describe('viewer component — resolveOpenUrl', () => {
	it('says so, translated, when no .pad file is selected', () => marked(async () => {
		const vm = makeInstance({})

		await vm.resolveOpenUrl()

		expect(vm.loadError).toBe('«No .pad file selected.»')
	}))

	it('happy path: sets iframeSrc, starts sync, and emits loaded', async () => {
		stubFetch(jsonResponse({ url: 'https://pad.example/p', sync_url: 'https://sync.example', sync_interval_seconds: 60 }))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()

		expect(vm.iframeSrc).toBe('https://pad.example/p')
		expect(vm.isLoading).toBe(false)
		expect(vm.loadError).toBe('')
		expect(vm.$emit).toHaveBeenCalledWith('update:loaded', true)
		expect(vm._padSync.configure).toHaveBeenCalledWith({ syncUrl: 'https://sync.example', intervalMs: 60000 })
		expect(vm._padSync.installLifecycleHandlers).toHaveBeenCalled()
		expect(vm._padSync.start).toHaveBeenCalled()
	})

	// The viewer stays when another file is opened in it: the pad left keeps
	// its last edits only if it is flushed before its URL goes.
	it('flushes the pad it leaves before it opens another', async () => {
		stubFetch(jsonResponse({ url: 'https://pad.example/p', sync_url: 'https://sync.example/a' }))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/a.pad' } })
		await vm.resolveOpenUrl()
		const padSync = vm._padSync

		await vm.resolveOpenUrl()

		expect(padSync.fireAndForget).toHaveBeenCalledWith(true, true)
		expect(padSync.fireAndForget.mock.invocationCallOrder[0]).toBeLessThan(padSync.configure.mock.invocationCallOrder[1])
		expect(padSync.configure.mock.calls[1][0]).toEqual({ syncUrl: '' })
	})

	it('does not start the sync loop when the API returns no sync_url', async () => {
		stubFetch(jsonResponse({ url: 'https://pad.example/p', sync_url: '' }))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()

		expect(vm.iframeSrc).toBe('https://pad.example/p')
		expect(vm._padSync.start).not.toHaveBeenCalled()
	})

	it('external pad: shows the pad itself, loaded from the content endpoint', async () => {
		stubFetch(jsonResponse({
			url: 'https://other.server/p/abc',
			is_external: true,
			content_url: '/content/42',
		}))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()

		expect(vm.contentMode).toBe('content')
		expect(vm.externalOpenUrl).toBe('https://other.server/p/abc')
		expect(loadPadContent).toHaveBeenCalledWith('/content/42', expect.anything())
		expect(vm.iframeSrc).toBe('')
		expect(vm.$emit).toHaveBeenCalledWith('update:loaded', true)
	})

	it('read-only view: enters readonly mode without requiring a url', async () => {
		stubFetch(jsonResponse({ is_readonly_view: true, content_url: '/content/42' }))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()

		expect(vm.contentMode).toBe('content')
		expect(loadPadContent).toHaveBeenCalledWith('/content/42', expect.anything())
	})

	it('read-only view: reports an error when the open names no content endpoint', async () => {
		stubFetch(jsonResponse({ is_readonly_view: true, content_url: '' }))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()
		await vm.loadContent()

		expect(vm.contentState).toBe('error')
		expect(loadPadContent).not.toHaveBeenCalled()
	})

	it('does not initialize on a 400 that carries the old sentence but no code', async () => {
		const fetchMock = stubFetch()
		fetchMock.mockResolvedValue(jsonResponse({ message: 'Missing YAML frontmatter in .pad file.' }, false, 400))
		const vm = makeInstance({ fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()

		expect(fetchMock).toHaveBeenCalledTimes(1)
		expect(fetchMock.mock.calls.some(([url]) => String(url).includes('initialize'))).toBe(false)
		expect(vm.loadError).not.toBe('')
	})

	it('missing frontmatter: initializes once then re-opens', async () => {
		const fetchMock = stubFetch()
		fetchMock
			.mockResolvedValueOnce(jsonResponse(MISSING_FRONTMATTER, false, 400))
			.mockResolvedValueOnce(jsonResponse({ status: 'ok' }))
			.mockResolvedValueOnce(jsonResponse({ url: 'https://pad.example/after-init', sync_url: '' }))
		const vm = makeInstance({ fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()

		expect(fetchMock).toHaveBeenCalledTimes(3)
		expect(fetchMock.mock.calls[0][0]).toBe(endpoint('pads/open'))
		expect(bodyOf(fetchMock.mock.calls[0])).toBe('file=%2Fx.pad')
		expect(fetchMock.mock.calls[1][0]).toBe(endpoint('pads/initialize'))
		expect(vm.iframeSrc).toBe('https://pad.example/after-init')
		expect(vm.loadError).toBe('')
	})

	it('does not open again when it was superseded during the initialize', async () => {
		let releaseInitialize = () => {}
		const initialized = new Promise((resolve) => { releaseInitialize = resolve })
		const fetchMock = stubFetch()
		fetchMock
			.mockResolvedValueOnce(jsonResponse(MISSING_FRONTMATTER, false, 400))
			.mockImplementationOnce(async () => { await initialized; return jsonResponse({ status: 'ok' }) })
			.mockResolvedValueOnce(jsonResponse({ url: 'https://pad.example/after-init', sync_url: '' }))
		const vm = makeInstance({ fileInfo: { path: '/x.pad' } })

		const pending = vm.resolveOpenUrl()
		await flushAsyncWork()
		vm.resolveGeneration += 1
		releaseInitialize()
		await pending

		expect(fetchMock).toHaveBeenCalledTimes(2)
		expect(fetchMock.mock.calls[1][0]).toBe(endpoint('pads/initialize'))
		expect(vm.iframeSrc).toBe('')
	})

	it('initializes by file id (not by path) when an id is available', async () => {
		const fetchMock = stubFetch()
		fetchMock
			.mockResolvedValueOnce(jsonResponse(MISSING_FRONTMATTER, false, 400))
			.mockResolvedValueOnce(jsonResponse({ status: 'migrated_from_legacy' }))
			.mockResolvedValueOnce(jsonResponse({ url: 'https://pad.example/by-id', sync_url: '' }))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()

		expect(fetchMock.mock.calls[0][0]).toBe(endpoint('pads/open-by-id'))
		expect(fetchMock.mock.calls[1][0]).toBe(endpoint('pads/initialize-by-id/42'))
		expect(vm.iframeSrc).toBe('https://pad.example/by-id')
	})

	// A refused id must not fall back to a path that may identify another file.
	it('surfaces an unresolvable file id instead of opening the file at the path', async () => {
		const fetchMock = stubFetch()
		fetchMock.mockResolvedValueOnce(jsonResponse({ message: 'Cannot open selected .pad file.' }, false, 404))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()

		expect(fetchMock).toHaveBeenCalledTimes(1)
		expect(fetchMock.mock.calls[0][0]).toBe(endpoint('pads/open-by-id'))
		expect(bodyOf(fetchMock.mock.calls[0])).toBe('fileId=42')
		expect(vm.loadError).toBe('Cannot open selected .pad file.')
		expect(vm.iframeSrc).toBe('')
		expect(vm.maybeStaleFileId).toBe(true)
	})

	// By the server's `retryable`, not by a code; a second try, not recovery.
	it.each([
		['Etherpad is not reachable', UNREACHABLE, 503],
		['the file is locked for a moment', LOCKED, 503],
		['another request made the file\'s row first', LOST_RACE, 400],
	])('offers a second try, not recovery, when %s', async (_, body, status) => {
		stubFetch(jsonResponse(body, false, status))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()

		expect(vm.loadError).toBe(body.message)
		expect(vm.canRetryOpen).toBe(true)
		expect(vm.canRecover).toBe(false)
	})

	// Nextcloud's throttle answers with an empty body, and the same open
	// works later: its own sentence, and the button.
	it('offers a second try with a sentence of its own when the throttle refused the open', async () => {
		stubFetch(jsonResponse([], false, 429))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()

		expect(vm.loadError).toBe('Too many requests. Try again later.')
		expect(vm.canRetryOpen).toBe(true)
		expect(vm.canRecover).toBe(false)
	})

	/** A proxy's refusal, say: no sentence of this app's, so one of the viewer's. */
	it('says the open failed in the user\'s language when the answer brings no sentence', () => marked(async () => {
		stubFetch(jsonResponse({}, false, 403))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()

		expect(vm.loadError).toBe('«Request failed.»')
	}))

	it('says the initialise failed in the user\'s language when the answer brings no sentence', () => marked(async () => {
		stubFetch()
			.mockResolvedValueOnce(jsonResponse(MISSING_FRONTMATTER, false, 400))
			.mockResolvedValueOnce(jsonResponse({}, false, 403))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()

		expect(vm.loadError).toBe('«Could not initialize .pad file.»')
	}))

	it('hands the content loader its sentence in the user\'s language', () => marked(async () => {
		const vm = makeInstance({ contentMode: 'content', contentUrl: '/content/42', contentState: 'ready' })

		await vm.loadContent()

		expect(loadPadContent).toHaveBeenCalledWith('/content/42', expect.objectContaining({ fallbackMessage: '«Could not load the pad content.»' }))
	}))

	it('says why the content did not load when the throttle refused it', async () => {
		loadPadContent.mockRejectedValueOnce(Object.assign(new Error('Could not load the pad content.'), { status: 429 }))
		const vm = makeInstance({ contentMode: 'content', contentUrl: '/content/42', contentState: 'ready' })

		await vm.loadContent()

		expect(vm.contentState).toBe('error')
		expect(vm.contentError).toBe('Too many requests. Try again later.')
	})

	it('offers a second try when the file changed while it was being set up', async () => {
		const fetchMock = stubFetch()
		fetchMock
			.mockResolvedValueOnce(jsonResponse(MISSING_FRONTMATTER, false, 400))
			.mockResolvedValueOnce(jsonResponse(FILE_CHANGED, false, 409))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()

		expect(vm.loadError).toBe('The file changed while its pad was being set up. Try again.')
		expect(vm.canRetryOpen).toBe(true)
	})

	// The second try opens first: the initialise that got no answer may
	// have gone through.
	it('offers a second try after an initialise that got no answer', async () => {
		const fetchMock = stubFetch()
		fetchMock
			.mockResolvedValueOnce(jsonResponse(MISSING_FRONTMATTER, false, 400))
			.mockRejectedValueOnce(new TypeError('Failed to fetch'))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()

		expect(vm.loadError).toBe(UNANSWERED_TEXT)
		expect(vm.canRetryOpen).toBe(true)
	})

	// Another recovery would meet the first; the open tells whether it went through.
	it('opens again after a recovery that got no answer', async () => {
		apiRecoverFromSnapshot.mockRejectedValue(Object.assign(new TypeError('Failed to fetch'), { unanswered: true }))
		const fetchMock = stubFetch(jsonResponse({ url: 'https://pad.example/recovered', sync_url: '' }))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/copy.pad' }, loadError: 'no binding', canRecover: true, recoveryFileId: 42 })

		await vm.recoverFromSnapshot()

		expect(fetchMock.mock.calls[0][0]).toBe(endpoint('pads/open-by-id'))
		expect(vm.iframeSrc).toBe('https://pad.example/recovered')
		expect(vm.loadError).toBe('')
	})

	// Another recovery got there first: the open finds its pad.
	it.each([
		['made the binding first', { retryable: true, status: 400 }],
		['moved the binding first', { status: 409, reason: 'binding_state_transition_conflict' }],
	])('opens again after another recovery %s', async (_, answer) => {
		apiRecoverFromSnapshot.mockRejectedValue(Object.assign(new Error('Recovery failed.'), answer))
		const fetchMock = stubFetch(jsonResponse({ url: 'https://pad.example/recovered', sync_url: '' }))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/copy.pad' }, loadError: 'no binding', canRecover: true, recoveryFileId: 42 })

		await vm.recoverFromSnapshot()

		expect(fetchMock.mock.calls[0][0]).toBe(endpoint('pads/open-by-id'))
		expect(vm.iframeSrc).toBe('https://pad.example/recovered')
		expect(vm.loadError).toBe('')
	})

	// A file that names an external pad: opened again, the same card would
	// come back without a word, at every click.
	it('keeps the sentence and the button when the recovery does not apply', async () => {
		apiRecoverFromSnapshot.mockRejectedValue(Object.assign(new Error('Recovery failed.'), { status: 409, reason: 'external_pad' }))
		const fetchMock = stubFetch(jsonResponse({ url: 'https://pad.example/never', sync_url: '' }))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/copy.pad' }, loadError: 'no binding', canRecover: true, recoveryFileId: 42 })

		await vm.recoverFromSnapshot()

		expect(fetchMock).not.toHaveBeenCalled()
		expect(vm.loadError).toBe('Recovery failed.')
		expect(vm.canRecover).toBe(true)
	})

	// Another recovery would meet the same refusal.
	it.each([
		[401, 'Your session has ended. Reload the page to log in again.'],
		[412, 'Reload the page and try again.'],
	])('offers a new page instead of another recovery after a %i', async (status, sentence) => {
		apiRecoverFromSnapshot.mockRejectedValue(Object.assign(new Error('Nextcloud\'s English'), { status }))
		const fetchMock = stubFetch(jsonResponse({ url: 'https://pad.example/never', sync_url: '' }))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/copy.pad' }, loadError: 'no binding', canRecover: true, recoveryFileId: 42 })

		await vm.recoverFromSnapshot()

		expect(fetchMock).not.toHaveBeenCalled()
		expect(vm.loadError).toBe(sentence)
		expect(vm.canRecover).toBe(false)
		expect(vm.openNeedsReload).toBe(true)
	})

	it.each([
		['without a code', { message: 'Could not open pad' }, 500],
		['with another code', MISSING_BINDING, 400],
		['Etherpad refusing', { message: 'Etherpad refused the request. Please contact your administrator.' }, 400],
	])('does not offer a second try for an error %s', async (_, body, status) => {
		stubFetch(jsonResponse(body, false, status))
		apiFindOriginalPad.mockResolvedValue({ found: false })
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()
		await flushAsyncWork()

		expect(vm.canRetryOpen).toBe(false)
	})

	it('does not suggest a reload for an error that a reload cannot fix', async () => {
		stubFetch(jsonResponse({ message: 'Could not open pad' }, false, 500))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()

		expect(vm.maybeStaleFileId).toBe(false)
	})

	it('suggests a reload on a public share when the id it sent found nothing', async () => {
		parsePublicShareTokenFromLocation.mockReturnValue('share-token')
		stubFetch(jsonResponse({ message: 'The selected file is not part of this share.' }, false, 404))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()

		expect(vm.maybeStaleFileId).toBe(true)
	})

	it('does not suggest a reload on a public share opened by path', async () => {
		parsePublicShareTokenFromLocation.mockReturnValue('share-token')
		stubFetch(jsonResponse({ message: 'The selected file does not exist in this share.' }, false, 404))
		const vm = makeInstance({ fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()

		expect(vm.maybeStaleFileId).toBe(false)
	})

	it('opens by path when no file id is available at all', async () => {
		const fetchMock = stubFetch(jsonResponse({ url: 'https://pad.example/by-path', sync_url: '' }))
		const vm = makeInstance({ fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()

		expect(fetchMock).toHaveBeenCalledTimes(1)
		expect(fetchMock.mock.calls[0][0]).toBe(endpoint('pads/open'))
		expect(bodyOf(fetchMock.mock.calls[0])).toBe('file=%2Fx.pad')
		expect(vm.iframeSrc).toBe('https://pad.example/by-path')
	})

	it('surfaces an expired session instead of retrying by path', () => marked(async () => {
		const fetchMock = stubFetch(jsonResponse({ message: 'Current user is not logged in' }, false, 401))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()

		expect(fetchMock).toHaveBeenCalledTimes(1)
		expect(vm.loadError).toBe('«Your session has ended. Reload the page to log in again.»')
		expect(vm.openNeedsReload).toBe(true)
		expect(vm.canRetryOpen).toBe(false)
		expect(vm.canRecover).toBe(false)
		expect(vm.iframeSrc).toBe('')
	}))

	it('carries the status through an initialize that no longer finds the file', async () => {
		const fetchMock = stubFetch()
		fetchMock
			.mockResolvedValueOnce(jsonResponse(MISSING_FRONTMATTER, false, 400))
			.mockResolvedValueOnce(jsonResponse({ message: 'Cannot open selected .pad file.' }, false, 404))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()

		expect(fetchMock).toHaveBeenCalledTimes(2)
		expect(vm.loadError).toBe('Cannot open selected .pad file.')
		expect(vm.maybeStaleFileId).toBe(true)
	})

	it('aborts the request a superseded resolve left in flight', async () => {
		const signals = []
		// Model fetch's rejection when its signal is aborted.
		stubFetch((url, init) => {
			const signal = init && init.signal
			signals.push(signal)
			if (signals.length > 1) {
				return Promise.resolve(jsonResponse({ url: 'https://current', sync_url: '' }))
			}
			return new Promise((resolve, reject) => {
				signal.addEventListener('abort', () => reject(new DOMException('The operation was aborted.', 'AbortError')))
			})
		})
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

		const superseded = vm.resolveOpenUrl()
		const current = vm.resolveOpenUrl()
		await Promise.all([superseded, current])

		expect(signals[0].aborted).toBe(true)
		expect(signals[1].aborted).toBe(false)
		// With the slash: the address as it was checked, not as it was sent.
		expect(vm.iframeSrc).toBe('https://current/')
		expect(vm.loadError).toBe('')
		expect(vm.isLoading).toBe(false)
	})

	it('sends Accept: application/json on a POST open, not only on a GET', async () => {
		const fetchMock = stubFetch(jsonResponse({ url: 'https://pad.example/p', sync_url: '' }))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()

		const sent = fetchMock.mock.calls[0][1].headers
		expect(sent.Accept).toBe('application/json')
		expect(sent['Content-Type']).toBe('application/x-www-form-urlencoded;charset=UTF-8')
		expect(sent.requesttoken).toBe('csrf-token')
	})

	it('aborts the open when the viewer is torn down mid-request', async () => {
		let captured
		stubFetch((url, init) => {
			captured = init && init.signal
			return new Promise(() => {})
		})
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

		void vm.resolveOpenUrl()
		await flushAsyncWork()
		component.beforeDestroy.call(vm)

		expect(captured.aborted).toBe(true)
	})

	it('gives up on an open that never answers, later than the server may take', async () => {
		vi.useFakeTimers()
		try {
			stubFetch((url, init) => new Promise((resolve, reject) => {
				init.signal.addEventListener('abort', () => reject(new DOMException('aborted', 'AbortError')))
			}))
			const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

			const pending = vm.resolveOpenUrl()
			await vi.advanceTimersByTimeAsync(55_000)
			expect(vm.isLoading).toBe(true)
			await vi.advanceTimersByTimeAsync(6_000)
			await pending

			// In its own words rather than the client's English, and worth
			// another try, which opens first and goes by what it finds.
			expect(vm.loadError).toBe(UNANSWERED_TEXT)
			expect(vm.canRetryOpen).toBe(true)
			expect(vm.isLoading).toBe(false)
		} finally {
			vi.useRealTimers()
		}
	})

	it('surfaces a stale request token instead of retrying by path', () => marked(async () => {
		const fetchMock = stubFetch(jsonResponse({ message: 'CSRF check failed' }, false, 412))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()

		expect(fetchMock).toHaveBeenCalledTimes(1)
		expect(vm.loadError).toBe('«Reload the page and try again.»')
		expect(vm.openNeedsReload).toBe(true)
		expect(vm.iframeSrc).toBe('')
	}))

	// The status is known even when the body breaks off after it.
	it.each([401, 412])('offers no second try after a %i whose body broke off', async (status) => {
		stubFetch(brokenBody(status))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()

		expect(vm.openNeedsReload).toBe(true)
		expect(vm.canRetryOpen).toBe(false)
	})

	it('drops the reload once an open goes through', async () => {
		stubFetch()
			.mockResolvedValueOnce(jsonResponse({ message: 'CSRF check failed' }, false, 412))
			.mockResolvedValueOnce(jsonResponse({ url: 'https://pad.example/x', sync_url: '' }))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()
		await vm.resolveOpenUrl()

		expect(vm.openNeedsReload).toBe(false)
	})

	// Nextcloud refuses these in English, and loading the content again
	// cannot help.
	it.each([
		[401, 'Your session has ended. Reload the page to log in again.'],
		[412, 'Reload the page and try again.'],
	])('offers a new page when the content load meets a %i', (status, sentence) => marked(async () => {
		loadPadContent.mockRejectedValueOnce(Object.assign(new Error('Nextcloud\'s English'), { status }))
		const vm = makeInstance({ contentMode: 'content', contentUrl: '/content/42', contentState: 'ready' })

		await vm.loadContent()

		expect(vm.contentError).toBe(`«${sentence}»`)
		expect(vm.contentNeedsReload).toBe(true)

		await vm.loadContent()

		expect(vm.contentNeedsReload).toBe(false)
	}))

	it('stays on the public-share route and addresses the file by id', async () => {
		parsePublicShareTokenFromLocation.mockReturnValue('share-token')
		const fetchMock = stubFetch(jsonResponse({ url: 'https://pad.example/public', sync_url: '' }))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()

		expect(fetchMock).toHaveBeenCalledTimes(1)
		expect(fetchMock.mock.calls[0][0]).toContain('/api/v1/public/open/share-token')
		expect(fetchMock.mock.calls[0][0]).toContain('fileId=42')
		expect(fetchMock.mock.calls[0][0]).not.toContain('file=')
		expect(vm.iframeSrc).toBe('https://pad.example/public')
	})

	it('falls back to the path on the public route when no id is available', async () => {
		parsePublicShareTokenFromLocation.mockReturnValue('share-token')
		const fetchMock = stubFetch(jsonResponse({ url: 'https://pad.example/public', sync_url: '' }))
		const vm = makeInstance({ fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()

		expect(fetchMock.mock.calls[0][0]).toContain('/api/v1/public/open/share-token')
		expect(fetchMock.mock.calls[0][0]).toContain('file=%2Fx.pad')
		expect(fetchMock.mock.calls[0][0]).not.toContain('fileId=')
	})

	it('surfaces a payload without a usable URL instead of retrying by path, translated', () => marked(async () => {
		const fetchMock = stubFetch(jsonResponse({ sync_url: 'https://sync.example' }))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()

		expect(fetchMock).toHaveBeenCalledTimes(1)
		expect(vm.loadError).toBe('«The server did not say where to load this pad from.»')
		expect(vm.iframeSrc).toBe('')
	}))

	it('surfaces a server error from the by-id open instead of retrying by path', async () => {
		const fetchMock = stubFetch()
		fetchMock.mockResolvedValueOnce(jsonResponse({ message: 'Could not open pad' }, false, 500))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()

		expect(fetchMock).toHaveBeenCalledTimes(1)
		expect(vm.loadError).toBe('Could not open pad')
		expect(vm.canRecover).toBe(false)
		expect(vm.iframeSrc).toBe('')
	})

	it('offers recovery on a labelled error rather than opening the path', async () => {
		const fetchMock = stubFetch()
		fetchMock.mockResolvedValueOnce(jsonResponse(MISSING_BINDING, false, 400))
		apiFindOriginalPad.mockResolvedValue({ found: false })
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()
		await flushAsyncWork()

		expect(fetchMock).toHaveBeenCalledTimes(1)
		expect(vm.loadError).toBe('no binding')
		expect(vm.canRecover).toBe(true)
	})

	it('surfaces a network failure from the by-id open instead of retrying by path', async () => {
		const fetchMock = stubFetch(() => Promise.reject(new Error('Failed to fetch')))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

		await vm.resolveOpenUrl()

		expect(fetchMock).toHaveBeenCalledTimes(1)
		expect(vm.loadError).toBe('Failed to fetch')
	})

	it('missing_binding for an addressable, non-public file: offers recovery and looks up the original', async () => {
		stubFetch(jsonResponse(MISSING_BINDING, false, 400))
		apiFindOriginalPad.mockResolvedValue({ found: true, viewer_url: 'https://nc/viewer/123', path: '/orig.pad' })
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/copy.pad' } })

		await vm.resolveOpenUrl()
		await flushAsyncWork() // let the fire-and-forget original-pad hint settle

		expect(vm.loadError).toBe('no binding')
		expect(vm.canRecover).toBe(true)
		expect(apiFindOriginalPad).toHaveBeenCalledWith(42)
		expect(vm.originalPad).toEqual({ viewerUrl: 'https://nc/viewer/123', path: '/orig.pad' })
		expect(vm.isCheckingOriginal).toBe(false)
	})

	// The file is the original: nothing to look for, only a new pad to make.
	it('pad_missing: offers recovery without looking up an original', async () => {
		stubFetch(jsonResponse({ message: 'pad lost', code: 'pad_missing' }, false, 400))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/notes.pad' } })

		await vm.resolveOpenUrl()
		await flushAsyncWork()

		expect(vm.loadError).toBe('pad lost')
		expect(vm.canRecover).toBe(true)
		expect(vm.padLost).toBe(true)
		expect(vm.recoveryFileId).toBe(42)
		expect(apiFindOriginalPad).not.toHaveBeenCalled()
	})

	it('resolves recovery\'s file id from the path when the Viewer supplies none', async () => {
		stubFetch(jsonResponse(MISSING_BINDING, false, 400))
		apiResolvePadByPath.mockResolvedValue({ file_id: 99 })
		apiFindOriginalPad.mockResolvedValue({ found: false })
		const vm = makeInstance({ fileInfo: { path: '/copy.pad' } })

		await vm.resolveOpenUrl()
		await flushAsyncWork()

		expect(apiResolvePadByPath).toHaveBeenCalledWith('/copy.pad', { bypassCache: true })
		expect(vm.recoveryFileId).toBe(99)
		expect(vm.canRecover).toBe(true)
		expect(apiFindOriginalPad).toHaveBeenCalledWith(99)
	})

	it('offers no recovery when the path cannot be resolved either', async () => {
		stubFetch(jsonResponse(MISSING_BINDING, false, 400))
		apiResolvePadByPath.mockRejectedValue(new Error('resolve failed'))
		const vm = makeInstance({ fileInfo: { path: '/copy.pad' } })

		await vm.resolveOpenUrl()
		await flushAsyncWork()

		expect(vm.recoveryFileId).toBeNull()
		expect(vm.canRecover).toBe(false)
	})

	it('does not ask for an id it already has', async () => {
		stubFetch(jsonResponse(MISSING_BINDING, false, 400))
		apiFindOriginalPad.mockResolvedValue({ found: false })
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/copy.pad' } })

		await vm.resolveOpenUrl()
		await flushAsyncWork()

		expect(apiResolvePadByPath).not.toHaveBeenCalled()
		expect(vm.recoveryFileId).toBe(42)
	})

	it('does not offer recovery on a public share even with missing_binding', async () => {
		parsePublicShareTokenFromLocation.mockReturnValue('share-token')
		stubFetch(jsonResponse(MISSING_BINDING, false, 400))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/copy.pad' } })

		await vm.resolveOpenUrl()

		expect(vm.canRecover).toBe(false)
		expect(apiFindOriginalPad).not.toHaveBeenCalled()
	})

	it('aborts cleanly when a newer resolve generation supersedes this one', async () => {
		let release
		const gate = new Promise((resolve) => { release = resolve })
		stubFetch(() => gate.then(() => jsonResponse({ url: 'https://stale', sync_url: '' })))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })

		const pending = vm.resolveOpenUrl()
		vm.resolveGeneration += 1
		release()
		await pending

		expect(vm.iframeSrc).toBe('')
	})
})

describe('viewer component — recoverFromSnapshot', () => {
	it('posts the recovery, then opens again, which clears the error', async () => {
		apiRecoverFromSnapshot.mockResolvedValue({})
		stubFetch(jsonResponse({ url: 'https://pad.example/recovered', sync_url: '' }))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' }, recoveryFileId: 42, recoveryPath: '/x.pad', canRecover: true, loadError: 'boom' })

		await vm.recoverFromSnapshot()

		expect(apiRecoverFromSnapshot).toHaveBeenCalledWith(42, '/x.pad')
		expect(vm.iframeSrc).toBe('https://pad.example/recovered')
		expect(vm.loadError).toBe('')
		expect(vm.canRecover).toBe(false)
		expect(vm.isRecovering).toBe(false)
	})

	it('is a no-op when recovery is not available', async () => {
		const vm = makeInstance({ fileid: 42, recoveryFileId: 42, canRecover: false })
		vm.resolveOpenUrl = vi.fn()

		await vm.recoverFromSnapshot()

		expect(apiRecoverFromSnapshot).not.toHaveBeenCalled()
		expect(vm.resolveOpenUrl).not.toHaveBeenCalled()
	})

	it('surfaces the error and stops the spinner when recovery fails', async () => {
		apiRecoverFromSnapshot.mockRejectedValue(new Error('recover failed'))
		const vm = makeInstance({ fileid: 42, recoveryFileId: 42, canRecover: true })
		vm.resolveOpenUrl = vi.fn()

		await vm.recoverFromSnapshot()

		expect(vm.loadError).toBe('recover failed')
		expect(vm.isRecovering).toBe(false)
	})
})

describe('viewer component — teardown', () => {
	it('flushes, stops, and unhooks the sync controller on beforeUnmount', () => {
		const vm = makeInstance({})
		const sync = vm.padSync()
		component.beforeUnmount.call(vm)

		expect(sync.fireAndForget).toHaveBeenCalledWith(true, true)
		expect(sync.stop).toHaveBeenCalled()
		expect(sync.removeLifecycleHandlers).toHaveBeenCalled()
	})

	it('does not construct a controller just to tear it down', () => {
		const vm = makeInstance({})
		expect(() => component.beforeDestroy.call(vm)).not.toThrow()
		expect(vm._padSync).toBeUndefined()
	})
})

describe('viewer component — render', () => {
	it('renders the error card with title and message', () => {
		const vm = makeInstance({ loadError: 'Boom' })
		const tree = component.render.call(vm, h)

		expect(findByClass(tree, 'epnc-native-status--error')).toBeTruthy()
		expect(allText(tree)).toContain('Could not open pad')
		expect(allText(tree)).toContain('Boom')
		// Read out when it appears.
		expect(findByClass(tree, 'epnc-native-error-message').data.attrs.role).toBe('alert')
	})

	it('offers to try the open again while the file\'s row waits', () => {
		const vm = makeInstance({ loadError: 'This pad is still being restored. Try again later.', canRetryOpen: true })
		vm.resolveOpenUrl = vi.fn()
		const tree = component.render.call(vm, h)

		const buttons = findByTag(tree, 'button')
		expect(buttons).toHaveLength(1)
		expect(allText(tree)).toContain('Try again')
		buttons[0].data.on.click()
		// A click, so a failure hands the focus on.
		expect(vm.resolveOpenUrl).toHaveBeenCalledWith(true)
	})

	it('offers a new page, and no second try, when only that helps', () => marked(() => {
		const reload = vi.spyOn(window.location, 'reload').mockImplementation(() => {})
		const tree = component.render.call(makeInstance({ loadError: 'Reload the page and try again.', openNeedsReload: true }), h)

		const buttons = findByTag(tree, 'button')
		expect(buttons.map(allText)).toEqual(['«Reload page»'])
		buttons[0].data.on.click()
		expect(reload).toHaveBeenCalledTimes(1)
		reload.mockRestore()
	}))

	it('names the card, so the focus can be handed to it', () => {
		const tree = component.render.call(makeInstance({ loadError: 'Boom' }), h)

		expect(findByClass(tree, 'epnc-native-error-card').data.ref).toBe('errorCard')
	})

	it('offers no second try for an error a second try cannot fix', () => {
		const vm = makeInstance({ loadError: 'Boom' })
		const tree = component.render.call(vm, h)

		expect(findByTag(tree, 'button')).toHaveLength(0)
	})

	it('renders the reload hint when the file id may be stale', () => {
		const vm = makeInstance({ loadError: 'Cannot open selected .pad file.', maybeStaleFileId: true })
		const tree = component.render.call(vm, h)

		expect(allText(tree)).toContain('Cannot open selected .pad file.')
		expect(allText(tree)).toContain('may have been moved or replaced')
	})

	it('leaves the reload hint out for every other error', () => {
		const vm = makeInstance({ loadError: 'Could not open pad', maybeStaleFileId: false })
		const tree = component.render.call(vm, h)

		expect(allText(tree)).not.toContain('may have been moved or replaced')
	})

	it('shows the "checking for the original" hint while the lookup is in flight', () => {
		const vm = makeInstance({ loadError: 'x', canRecover: true, isCheckingOriginal: true })
		const tree = component.render.call(vm, h)

		expect(allText(tree)).toContain('Checking for the original .pad file...')
		expect(findByTag(tree, 'button')).toHaveLength(0)
	})

	it('offers "Open the original" plus a create action when an original was found', () => {
		const vm = makeInstance({
			loadError: 'x',
			canRecover: true,
			originalPad: { viewerUrl: 'https://nc/viewer/9', path: '/o.pad' },
		})
		const tree = component.render.call(vm, h)

		const link = findByTag(tree, 'a')[0]
		expect(link.data.attrs.href).toBe('https://nc/viewer/9')
		expect(allText(tree)).toContain('Open the original .pad file')
		expect(findByTag(tree, 'button')).toHaveLength(1)
	})

	it('offers only a create action when no original was found', () => {
		const vm = makeInstance({ loadError: 'x', canRecover: true, originalPad: null })
		const tree = component.render.call(vm, h)

		expect(findByTag(tree, 'a')).toHaveLength(0)
		expect(findByTag(tree, 'button')).toHaveLength(1)
		expect(allText(tree)).toContain('Create new pad from this file')
	})

	it('renders the external view with the loaded body and an edit link', () => {
		const vm = makeInstance({
			contentMode: 'content',
			externalOpenUrl: 'https://other/p',
			contentState: 'ready',
			content: { html: '<b>x</b>', isEmpty: false },
		})
		const tree = component.render.call(vm, h)

		expect(findByTag(tree, 'a')[0].data.attrs.href).toBe('https://other/p')
		expect(allText(findByTag(tree, 'a')[0])).toBe('Edit pad')
		expect(findByClass(tree, 'epnc-pad-doc__text--html').data.domProps.innerHTML).toBe('<b>x</b>')
	})

	it('renders the read-only view', () => {
		const vm = makeInstance({ contentMode: 'content', contentState: 'ready', content: { html: '<p>t</p>', isEmpty: false } })
		const tree = component.render.call(vm, h)

		expect(findByClass(tree, 'epnc-pad-doc__text--html').data.domProps.innerHTML).toBe('<p>t</p>')
	})

	it('offers refresh even after a successful load, and disables it while loading', () => {
		const ready = component.render.call(
			makeInstance({ contentMode: 'content', contentState: 'ready', content: { html: '<p>t</p>', isEmpty: false } }),
			h,
		)
		const loading = component.render.call(makeInstance({ contentMode: 'content', contentState: 'loading' }), h)

		expect(allText(ready)).toContain('Refresh')
		expect(findByClass(ready, 'epnc-pad-doc__refresh').data.attrs.disabled).toBe(false)
		expect(findByClass(loading, 'epnc-pad-doc__refresh').data.attrs.disabled).toBe(true)
	})

	it('keeps showing the last content while refreshing', () => {
		const tree = component.render.call(makeInstance({
			contentMode: 'content',
			contentState: 'loading',
			contentLoaded: true,
			content: { html: '<p>still here</p>', isEmpty: false },
		}), h)

		expect(findByClass(tree, 'epnc-pad-doc__text--html').data.domProps.innerHTML).toBe('<p>still here</p>')
		expect(allText(tree)).not.toContain('Loading pad content...')
		expect(allText(tree)).toContain('Refreshing...')
		expect(findByClass(tree, 'epnc-pad-doc__refresh').data.attrs.disabled).toBe(true)
	})

	it('shows the loading state only until the first answer', () => {
		const tree = component.render.call(
			makeInstance({ contentMode: 'content', contentState: 'loading', contentLoaded: false }),
			h,
		)

		expect(allText(tree)).toContain('Loading pad content...')
	})

	it('offers no refresh for content the file saved', () => {
		const saved = component.render.call(makeInstance({
			contentMode: 'content',
			contentState: 'ready',
			contentLoaded: true,
			content: { html: '<p>saved</p>', isEmpty: false, fromFile: true, notice: 'Saved in the file.' },
		}), h)
		expect(findByClass(saved, 'epnc-pad-doc__refresh')).toBeNull()
		expect(allText(findByClass(saved, 'epnc-pad-doc__toolbar-note'))).toBe('Saved in the file.')

		const live = component.render.call(makeInstance({
			contentMode: 'content',
			contentState: 'ready',
			contentLoaded: true,
			content: { html: '<p>now</p>', isEmpty: false, fromFile: false, notice: '' },
		}), h)
		expect(findByClass(live, 'epnc-pad-doc__refresh')).not.toBeNull()

		// Its server failed this time and may answer the next.
		const failedOnce = component.render.call(makeInstance({
			contentMode: 'content',
			contentState: 'ready',
			contentLoaded: true,
			content: { html: '<p>saved</p>', isEmpty: false, fromFile: true, notice: 'Saved in the file.', retryable: true },
		}), h)
		expect(findByClass(failedOnce, 'epnc-pad-doc__refresh')).not.toBeNull()
		expect(allText(findByClass(failedOnce, 'epnc-pad-doc__toolbar-note'))).toBe('Saved in the file.')
	})

	it('keeps live content when a refresh gets what the file saved because the server failed', async () => {
		const vm = makeInstance({
			contentMode: 'content',
			contentUrl: '/content/42',
			contentState: 'ready',
			contentLoaded: true,
			content: { html: '<p>now</p>', isEmpty: false, fromFile: false, notice: '', retryable: false },
		})
		loadPadContent.mockResolvedValueOnce({ html: '<p>older</p>', isEmpty: false, fromFile: true, notice: 'Saved in the file.', retryable: true })

		await vm.loadContent()

		expect(vm.content.html).toBe('<p>now</p>')
		expect(vm.contentState).toBe('error')
		expect(allText(component.render.call(vm, h))).toContain('Could not load the pad content.')

		// Where the settings rule its server out, what the file saved is all there is.
		loadPadContent.mockResolvedValueOnce({ html: '<p>older</p>', isEmpty: false, fromFile: true, notice: 'Saved in the file.', retryable: false })
		await vm.loadContent()
		expect(vm.content.html).toBe('<p>older</p>')
		expect(vm.contentState).toBe('ready')
	})

	it('shows what the file saved where no live content came before, a failed server or not', async () => {
		const vm = makeInstance({ contentMode: 'content', contentUrl: '/content/42' })
		loadPadContent.mockResolvedValueOnce({ html: '<p>saved</p>', isEmpty: false, fromFile: true, notice: 'Saved in the file.', retryable: true })
		await vm.loadContent()
		expect(vm.content.html).toBe('<p>saved</p>')
		expect(vm.contentState).toBe('ready')

		loadPadContent.mockResolvedValueOnce({ html: '<p>saved later</p>', isEmpty: false, fromFile: true, notice: 'Saved in the file.', retryable: true })
		await vm.loadContent()
		expect(vm.content.html).toBe('<p>saved later</p>')
		expect(vm.contentState).toBe('ready')
	})

	it('keeps the content and reports a failed refresh beside the button', () => {
		const tree = component.render.call(makeInstance({
			contentMode: 'content',
			contentState: 'error',
			contentError: 'pad server unreachable',
			contentLoaded: true,
			content: { html: '<p>still here</p>', isEmpty: false },
		}), h)

		expect(findByClass(tree, 'epnc-pad-doc__text--html').data.domProps.innerHTML).toBe('<p>still here</p>')
		expect(findByClass(tree, 'epnc-pad-doc__toolbar-error')).not.toBeNull()
		expect(allText(tree)).toContain('pad server unreachable')
		expect(allText(tree)).not.toContain('Try again')
	})

	it('drops a superseded content answer', async () => {
		const vm = makeInstance({ contentMode: 'content', contentUrl: '/content/42', contentState: 'ready' })
		let releaseFirst
		loadPadContent
			.mockImplementationOnce(() => new Promise((resolve) => { releaseFirst = () => resolve({ html: 'STALE', isEmpty: false }) }))
			.mockResolvedValueOnce({ html: 'FRESH', isEmpty: false })

		const first = vm.loadContent()
		await vm.loadContent()
		releaseFirst()
		await first

		expect(vm.content.html).toBe('FRESH')
	})

	it('says so when the pad loaded and is empty', () => {
		const vm = makeInstance({ contentMode: 'content', contentState: 'ready', content: { html: '', isEmpty: true } })
		const tree = component.render.call(vm, h)

		expect(allText(tree)).toContain('This pad is still empty.')
	})

	it('does not call a pad empty when its file saved nothing', () => {
		const vm = makeInstance({ contentMode: 'content', contentState: 'ready', content: { html: '', isEmpty: true, fromFile: true, notice: 'Saved in the file.' } })
		const text = allText(component.render.call(vm, h))

		expect(text).toContain('This file contains no saved pad content.')
		expect(text).not.toContain('This pad is still empty.')
	})

	it('shows a retry action when the content could not be loaded', () => {
		const vm = makeInstance({ contentMode: 'content', contentState: 'error', contentError: 'boom' })
		const tree = component.render.call(vm, h)

		expect(allText(tree)).toContain('boom')
		expect(allText(tree)).toContain('Try again')
	})

	// Neither the retry nor the toolbar's refresh: another load meets the same refusal.
	it('offers a new page and no other load when only that helps the content', () => marked(() => {
		const reload = vi.spyOn(window.location, 'reload').mockImplementation(() => {})
		const vm = makeInstance({ contentMode: 'content', contentState: 'error', contentError: 'Reload the page and try again.', contentNeedsReload: true })
		vm.loadContent = vi.fn()
		const tree = component.render.call(vm, h)

		const buttons = findByTag(tree, 'button')
		expect(buttons.map(allText)).toEqual(['«Reload page»'])
		buttons[0].data.on.click()
		expect(reload).toHaveBeenCalledTimes(1)
		expect(vm.loadContent).not.toHaveBeenCalled()
		reload.mockRestore()
	}))

	it('offers the new page in the toolbar when the pad stays shown', () => marked(() => {
		const reload = vi.spyOn(window.location, 'reload').mockImplementation(() => {})
		const vm = makeInstance({
			contentMode: 'content',
			contentState: 'error',
			contentError: 'Reload the page and try again.',
			contentNeedsReload: true,
			contentLoaded: true,
			content: { html: '<p>still here</p>', isEmpty: false },
		})
		vm.loadContent = vi.fn()
		const tree = component.render.call(vm, h)

		expect(findByClass(tree, 'epnc-pad-doc__text--html').data.domProps.innerHTML).toBe('<p>still here</p>')
		const buttons = findByTag(findByClass(tree, 'epnc-pad-doc__toolbar'), 'button')
		expect(buttons.map(allText)).toEqual(['«Reload page»'])
		buttons[0].data.on.click()
		expect(reload).toHaveBeenCalledTimes(1)
		expect(vm.loadContent).not.toHaveBeenCalled()
		reload.mockRestore()
	}))

	it('keeps the note and offers only a new page when a refresh of what the file saved is refused', () => marked(() => {
		const vm = makeInstance({
			contentMode: 'content',
			contentState: 'error',
			contentError: 'Reload the page and try again.',
			contentNeedsReload: true,
			contentLoaded: true,
			content: { html: '<p>saved</p>', isEmpty: false, fromFile: true, notice: 'Saved in the file.', retryable: true },
		})
		vm.loadContent = vi.fn()
		const toolbar = findByClass(component.render.call(vm, h), 'epnc-pad-doc__toolbar')

		expect(allText(findByClass(toolbar, 'epnc-pad-doc__toolbar-note'))).toBe('Saved in the file.')
		expect(findByTag(toolbar, 'button').map(allText)).toEqual(['«Reload page»'])
	}))

	it('shows a loading state while the pad is being fetched', () => {
		const vm = makeInstance({ contentMode: 'content', contentState: 'loading' })
		const tree = component.render.call(vm, h)

		expect(allText(tree)).toContain('Loading pad content...')
	})

	it('renders the loading placeholder while resolving, translated', () => marked(() => {
		const vm = makeInstance({ isLoading: true })
		const tree = component.render.call(vm, h)

		expect(allText(tree)).toContain('«Loading pad...»')
	}))

	it('renders the iframe shell with a srcdoc wrapper once a pad URL is set', () => {
		const vm = makeInstance({ isLoading: false, iframeSrc: 'https://pad/p' })
		const tree = component.render.call(vm, h)

		const iframe = findByTag(tree, 'iframe')[0]
		expect(iframe.data.attrs.srcdoc).toBe('SRCDOC:https://pad/p')
		expect(iframe.data.attrs.title).toBe('Etherpad')
	})
})

/**
 * The button a click went to goes away with the focus on it, so the card
 * drawn after the failure takes the focus; not on the first load.
 */
describe('viewer component — focus after a click', () => {
	/**
	 * Stands in for Vue: the card is drawn on the next tick from what was
	 * set before that tick was asked for - there only once there is an
	 * error, its recovery buttons (`data-recover`) disabled while a
	 * recovery runs. A focus asked for earlier finds no card, or a button
	 * it cannot land on.
	 */
	const drawCard = (vm, html) => {
		const card = document.createElement('div')
		card.innerHTML = html
		document.body.appendChild(card)
		vm.$nextTick = (fn) => {
			const drawn = vm.loadError !== ''
			const busy = vm.isRecovering
			return Promise.resolve().then(() => {
				card.querySelectorAll('button[data-recover]').forEach((button) => { button.disabled = busy })
				vm.$refs.errorCard = drawn ? card : undefined
				fn()
			})
		}
		return card
	}

	afterEach(() => {
		document.body.innerHTML = ''
	})

	it('hands it to the new button after a second try that fails, and only then', async () => {
		stubFetch(jsonResponse(LOCKED, false, 503))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })
		const card = drawCard(vm, '<div class="epnc-native-error-message">m</div><button>Try again</button>')

		await vm.resolveOpenUrl()
		await flushAsyncWork()
		expect(document.activeElement).toBe(document.body)

		await vm.resolveOpenUrl(true)
		await flushAsyncWork()
		expect(document.activeElement).toBe(card.querySelector('button'))
	})

	it('hands it to the message when the card has no action', async () => {
		stubFetch(jsonResponse({ message: 'Boom' }, false, 500))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/x.pad' } })
		const card = drawCard(vm, '<div class="epnc-native-error-message">Boom</div>')

		await vm.resolveOpenUrl(true)
		await flushAsyncWork()

		const message = card.querySelector('.epnc-native-error-message')
		expect(document.activeElement).toBe(message)
		// A div takes the focus in a browser only with a tabindex.
		expect(message.getAttribute('tabindex')).toBe('-1')
	})

	it('waits for the recovery card\'s actions when a second try finds no pad', async () => {
		stubFetch(jsonResponse(MISSING_BINDING, false, 400))
		let answer
		apiFindOriginalPad.mockImplementation(() => new Promise((resolve) => { answer = resolve }))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/copy.pad' } })
		const card = drawCard(vm, '<div class="epnc-native-error-message">no binding</div><a href="/o">Open the original .pad file</a><button data-recover>Create new pad from this file</button>')

		await vm.resolveOpenUrl(true)
		await flushAsyncWork()
		expect(document.activeElement).toBe(document.body)

		answer({ found: true, viewer_url: '/o' })
		await flushAsyncWork()
		expect(document.activeElement).toBe(card.querySelector('a'))
	})

	it('hands it on when the open after a recovery fails', async () => {
		apiRecoverFromSnapshot.mockResolvedValue({ status: 'restored' })
		stubFetch(jsonResponse(LOCKED, false, 503))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/copy.pad' }, canRecover: true, recoveryFileId: 42 })
		const card = drawCard(vm, '<div class="epnc-native-error-message">m</div><button>Try again</button>')

		await vm.recoverFromSnapshot()
		await flushAsyncWork()

		expect(document.activeElement).toBe(card.querySelector('button'))
	})

	// Held back by a lock: the sentence stays, with the button to try again.
	it('hands it back to the card when a recovery fails', async () => {
		apiRecoverFromSnapshot.mockRejectedValue(Object.assign(new Error('Pad file is temporarily locked. Please retry.'), { status: 503, retryable: true }))
		const vm = makeInstance({ fileid: 42, fileInfo: { path: '/copy.pad' }, loadError: 'no binding', canRecover: true, recoveryFileId: 42 })
		const card = drawCard(vm, '<div class="epnc-native-error-message">m</div><button data-recover>Create new pad from this file</button>')

		await vm.recoverFromSnapshot()
		await flushAsyncWork()

		expect(vm.loadError).toBe('Pad file is temporarily locked. Please retry.')
		expect(vm.canRecover).toBe(true)
		expect(vm.isRecovering).toBe(false)
		// The clicked button lost it while it was disabled.
		expect(document.activeElement).toBe(card.querySelector('button'))
	})
})
