<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Copyright (c) 2026 Jacob Bühler
 *
 */

namespace OCA\EtherpadNextcloud\Util;

/**
 * How the app spells a host and an origin. Its origins are compared as
 * exact strings, so one copy that spelled them differently would make two
 * equal origins unequal.
 */
final class Origin {
	/** Lower case, and an IPv6 address in brackets, as in a URL. */
	public static function host(string $host): string {
		$host = strtolower($host);
		return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? '[' . $host . ']' : $host;
	}

	/** Without the scheme's default port, which a browser leaves out of an origin. */
	public static function format(string $scheme, string $host, ?int $port): string {
		$scheme = strtolower($scheme);
		$origin = $scheme . '://' . self::host($host);
		$isDefaultPort = ($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80);
		return $port === null || $isDefaultPort ? $origin : $origin . ':' . $port;
	}

	/**
	 * Whether a host can go into a Content-Security-Policy header, where
	 * whitespace ends a source, `;` a directive and `,` a policy.
	 * parse_url() leaves spaces, `;` and `,` in a host.
	 */
	public static function isHeaderSafeHost(string $host): bool {
		return preg_match('/[\s;,]/', $host) !== 1;
	}
}
