<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Copyright (c) 2026 Jacob Bühler
 */

namespace OCA\EtherpadNextcloud\Service;

use OCA\EtherpadNextcloud\Exception\AdminValidationException;
use OCA\EtherpadNextcloud\Util\Origin;
use OCP\IL10N;

class TrustedEmbedOriginsNormalizer {
	public function __construct(
		private IL10N $l10n,
	) {
	}

	public function normalize(string $rawOrigins): string {
		return implode("\n", $this->parse($rawOrigins, true));
	}

	/**
	 * @return list<string>
	 * @throws AdminValidationException
	 */
	public function parse(string $rawOrigins, bool $throwOnInvalid = false): array {
		$tokens = preg_split('/[\r\n,;]+/', trim($rawOrigins)) ?: [];
		$normalized = [];

		foreach ($tokens as $token) {
			$entry = trim($token);
			if ($entry === '') {
				continue;
			}

			$origin = $this->normalizeOrigin($entry, $throwOnInvalid);
			if ($origin !== '') {
				$normalized[$origin] = true;
			}
		}

		return array_keys($normalized);
	}

	private function normalizeOrigin(string $entry, bool $throwOnInvalid): string {
		$parts = parse_url($entry);
		if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
			return $this->notAnOrigin($throwOnInvalid, $entry);
		}
		if (isset($parts['path']) && trim($parts['path'], '/') !== '') {
			return $this->invalid(
				$throwOnInvalid,
				// TRANSLATORS: "Trusted embed origins" is the setting of that
				// name; {origin} is one of its entries as it was entered.
				$this->l10n->t('Trusted embed origins must not include a path: {origin}'),
				$entry,
			);
		}
		if (isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
			return $this->invalid(
				$throwOnInvalid,
				// TRANSLATORS: "Trusted embed origins" is the setting of that
				// name; {origin} is one of its entries as it was entered.
				$this->l10n->t('Trusted embed origins must not include credentials, query, or fragment: {origin}'),
				$entry,
			);
		}

		$scheme = strtolower($parts['scheme']);
		if ($scheme !== 'https') {
			return $this->invalid(
				$throwOnInvalid,
				// TRANSLATORS: "Trusted embed origins" is the setting of that
				// name; {origin} is one of its entries as it was entered.
				$this->l10n->t('Trusted embed origins must use https: {origin}'),
				$entry,
			);
		}

		$host = strtolower($parts['host']);
		$port = $parts['port'] ?? null;
		// Saving takes a host name, an IPv4 address or an IPv6 address in
		// brackets, and an entry only as parse_url() reads it. A stored entry
		// stays in frame-ancestors, which honours *.example.org, while its host
		// holds only visible ASCII and no colon: the embed page splits its list
		// on whitespace, and parse_url() leaves the first of two ports in the host.
		$asWritten = strtolower(rtrim($entry, '/')) === $scheme . '://' . $host . ($port === null ? '' : ':' . $port);
		if ((!$asWritten || !self::namesAHost($host)) && ($throwOnInvalid || preg_match('/[^!-~]|:/', $host) === 1)) {
			return $this->notAnOrigin($throwOnInvalid, $entry);
		}
		if ($port !== null && ($port < 1 || $port > 65535)) {
			return $this->invalid(
				$throwOnInvalid,
				// TRANSLATORS: "Trusted embed origins" is the setting of
				// that name; {origin} is one of its entries as it was
				// entered.
				$this->l10n->t('Trusted embed origins must use a valid TCP port: {origin}'),
				$entry,
			);
		}
		return Origin::format($scheme, $host, $port);
	}

	/** Whether the host is a name, an IPv4 address or an IPv6 address in brackets. */
	private static function namesAHost(string $host): bool {
		$inBrackets = substr($host, 1, -1);
		if ($host === '[' . $inBrackets . ']') {
			return filter_var($inBrackets, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
		}
		// Without brackets an IPv6 address and the port run together.
		if (str_contains($host, ':')) {
			return false;
		}
		// A browser reads a host whose last label is a number as an IPv4
		// address, 192.168.1 as 192.168.0.1 say, so only a whole one fits.
		if (preg_match('/(?:^|\.)(?:\d+|0x[0-9a-f]*)$/', $host) === 1) {
			return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
		}
		return CookieDomainPolicy::isValidHost($host);
	}

	private function notAnOrigin(bool $throwOnInvalid, string $entry): string {
		return $this->invalid(
			$throwOnInvalid,
			// TRANSLATORS: "Trusted embed origins" is the setting of that
			// name; {origin} is one of its entries as it was entered. Keep
			// https://portal.example.org as it is.
			$this->l10n->t('Trusted embed origins must look like https://portal.example.org: {origin}'),
			$entry,
		);
	}

	private function invalid(bool $throwOnInvalid, string $message, string $origin): string {
		if ($throwOnInvalid) {
			throw new AdminValidationException(
				'trusted_embed_origins',
				// Filled after translating: Nextcloud fills parameters with
				// vsprintf(), which knows no {name}.
				str_replace('{origin}', $origin, $message)
			);
		}
		return '';
	}
}
