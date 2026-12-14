/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * Copyright (c) 2026 Jacob Bühler
 */
import { afterEach, describe, expect, it, vi } from 'vitest'
import { n } from '../../../src/lib/oc-compat.js'

describe('n', () => {
	afterEach(() => {
		vi.unstubAllGlobals()
	})

	it('hands the plural to Nextcloud, which picks the form for the language', () => {
		const translatePlural = vi.fn(() => 'übersetzt')
		vi.stubGlobal('n', translatePlural)
		expect(n('etherpad_nextcloud', '%n file', '%n files', 21)).toBe('übersetzt')
		expect(translatePlural).toHaveBeenCalledWith('etherpad_nextcloud', '%n file', '%n files', 21)
	})

	it('falls back to the English forms without Nextcloud', () => {
		vi.stubGlobal('n', undefined)
		expect(n('etherpad_nextcloud', '%n file', '%n files', 1)).toBe('1 file')
		expect(n('etherpad_nextcloud', '%n file', '%n files', 0)).toBe('0 files')
		expect(n('etherpad_nextcloud', '%n file', '%n files', 30)).toBe('30 files')
	})
})
