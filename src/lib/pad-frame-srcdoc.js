/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * Copyright (c) 2026 Jacob Bühler
 */

const escapeAttribute = (value) => value
	.replace(/&/g, '&amp;')
	.replace(/"/g, '&quot;')
	.replace(/</g, '&lt;')
	.replace(/>/g, '&gt;')

/**
 * The page the viewer puts around the pad. It may frame the pad's origin
 * and nothing else; not the address, as a source with a path matches that
 * path alone. Where Nextcloud has the same origin, `'self'` stands beside it:
 * Chromium reads no IPv6 address in a policy, and Firefox no `'self'` in a
 * srcdoc page.
 *
 * @param {string} url an address padUrlFrom() let through
 * @return {string}
 */
export const buildPadFrameSrcdoc = (url) => {
	const { origin } = new URL(url)
	const self = origin === window.location.origin ? " 'self'" : ''
	const csp = `default-src 'none'; frame-src ${origin}${self}; style-src 'unsafe-inline'`
	return '<!doctype html><html><head><meta charset="utf-8">'
	+ '<meta http-equiv="Content-Security-Policy" content="' + escapeAttribute(csp) + '">'
	+ '<style>html,body,iframe{width:100%;height:100%;margin:0;border:0;overflow:hidden}iframe{display:block}</style>'
	+ '</head><body><iframe src="' + escapeAttribute(url) + '" title="Etherpad" referrerpolicy="no-referrer"></iframe></body></html>'
}
