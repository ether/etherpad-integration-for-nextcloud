/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * Copyright (c) 2026 Jacob Bühler
 */
import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'

const namesIn = (file, pattern) => [...new Set(
	[...readFileSync(file, 'utf8').matchAll(pattern)].map((match) => match[1]),
)].sort()

// The page tests build their own DOM, so only this ties a page to its
// template: a name spelt differently on one side falls back to English
// without a sound.
describe('the sentences a page takes from its template', () => {
	it.each([
		['templates/embed.php', 'src/embed-main.js'],
		['templates/embed-create.php', 'src/embed-create-main.js'],
		['templates/admin-settings.php', 'src/admin-settings.js'],
	])('%s writes each data-l10n attribute %s reads, and no other', (template, script) => {
		const read = namesIn(script, /getAttribute\('(data-l10n-[a-z-]+)'\)/g)

		expect(read.length).toBeGreaterThan(0)
		expect(namesIn(template, /\s(data-l10n-[a-z-]+)="/g)).toEqual(read)
	})
})
