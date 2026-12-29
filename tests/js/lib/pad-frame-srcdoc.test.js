/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * Copyright (c) 2026 Jacob Bühler
 */
import { describe, expect, it } from 'vitest'

import { buildPadFrameSrcdoc } from '../../../src/lib/pad-frame-srcdoc.js'

describe('pad frame srcdoc builder', () => {
	it('embeds a normal Etherpad URL', () => {
		const srcdoc = buildPadFrameSrcdoc('https://pad.example.test/p/demo')

		expect(srcdoc).toContain('<iframe src="https://pad.example.test/p/demo" title="Etherpad" referrerpolicy="no-referrer"></iframe>')
	})

	it('escapes ampersands in query strings', () => {
		const srcdoc = buildPadFrameSrcdoc('https://pad.example.test/p/demo?foo=1&bar=2')

		expect(srcdoc).toContain('src="https://pad.example.test/p/demo?foo=1&amp;bar=2"')
	})

	it('escapes quotes in the iframe src attribute', () => {
		const srcdoc = buildPadFrameSrcdoc('https://pad.example.test/p/"demo"')

		expect(srcdoc).toContain('src="https://pad.example.test/p/&quot;demo&quot;"')
	})

	it('escapes angle brackets instead of allowing tag injection', () => {
		const srcdoc = buildPadFrameSrcdoc('https://pad.example.test/p/<script>alert(1)</script>')

		expect(srcdoc).toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
		expect(srcdoc).not.toContain('<script>alert(1)</script>')
	})

	it('lets the wrapper frame the pad\'s origin alone', () => {
		const srcdoc = buildPadFrameSrcdoc('https://pad.example.test:9001/sub/p/demo?foo=1')

		expect(srcdoc).toContain('http-equiv="Content-Security-Policy"')
		expect(srcdoc).toContain("default-src 'none'; frame-src https://pad.example.test:9001; style-src 'unsafe-inline'")
	})

	it('adds \'self\' for a pad on Nextcloud\'s own origin', () => {
		const { origin } = window.location

		expect(buildPadFrameSrcdoc(`${origin}/etherpad/p/demo`)).toContain(`frame-src ${origin} 'self';`)
	})
})
