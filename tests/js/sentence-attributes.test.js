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
// template: a name spelt differently on one side falls back without a
// sound, a sentence to English, the trusted origins to none.
describe('the attributes a page takes from its template', () => {
	it.each([
		['templates/embed.php', 'data-', 'src/embed-main.js'],
		['templates/embed-create.php', 'data-', 'src/embed-create-main.js'],
		['templates/admin-settings.php', 'data-l10n-', 'src/admin-settings.js'],
	])('%s writes each %s attribute %s reads, and no other', (template, prefix, script) => {
		const read = namesIn(script, new RegExp(`getAttribute\\('(${prefix}[a-z0-9-]+)'\\)`, 'g'))

		expect(read.length).toBeGreaterThan(0)
		expect(namesIn(template, new RegExp(`\\s(${prefix}[a-z0-9-]+)="`, 'g'))).toEqual(read)
	})

	/** Read as text, as no test renders a template: the scripts split at the space. */
	it.each(['templates/embed.php', 'templates/embed-create.php'])('%s joins the trusted origins with a space', (template) => {
		expect(readFileSync(template, 'utf8')).toMatch(/data-trusted-origins="<\?php p\(implode\(' ', .*\$_\['trusted_embed_origins'\]/)
	})
})
