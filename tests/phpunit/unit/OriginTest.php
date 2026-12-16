<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Copyright (c) 2026 Jacob Bühler
 */

namespace OCA\EtherpadNextcloud\Tests\Unit;

use OCA\EtherpadNextcloud\Util\Origin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OriginTest extends TestCase {
	/** @return iterable<string, array{string, string}> */
	public static function hosts(): iterable {
		yield 'a name in capitals' => ['Pad.Example.TEST', 'pad.example.test'];
		yield 'IPv4' => ['192.0.2.1', '192.0.2.1'];
		yield 'bare IPv6 in capitals' => ['FE80::1', '[fe80::1]'];
		yield 'IPv6 already in brackets' => ['[::1]', '[::1]'];
	}

	#[DataProvider('hosts')]
	public function testHostIsWrittenAsInAUrl(string $host, string $written): void {
		self::assertSame($written, Origin::host($host));
	}

	/** @return iterable<string, array{string, string, ?int, string}> */
	public static function origins(): iterable {
		yield 'https without a port' => ['https', 'pad.example.test', null, 'https://pad.example.test'];
		yield 'https on its default port' => ['https', 'pad.example.test', 443, 'https://pad.example.test'];
		yield 'http on its default port' => ['http', 'pad.example.test', 80, 'http://pad.example.test'];
		yield "https on http's port" => ['https', 'pad.example.test', 80, 'https://pad.example.test:80'];
		yield "http on https's port" => ['http', 'pad.example.test', 443, 'http://pad.example.test:443'];
		yield 'another port' => ['https', 'pad.example.test', 8443, 'https://pad.example.test:8443'];
		yield 'capitals' => ['HTTPS', 'Pad.Example.TEST', 443, 'https://pad.example.test'];
		yield 'bare IPv6 with a port' => ['https', 'fe80::1', 8443, 'https://[fe80::1]:8443'];
	}

	#[DataProvider('origins')]
	public function testFormatWritesAnOriginAsABrowserDoes(string $scheme, string $host, ?int $port, string $origin): void {
		self::assertSame($origin, Origin::format($scheme, $host, $port));
	}

	/** @return iterable<string, array{string, bool}> */
	public static function headerHosts(): iterable {
		yield 'a name' => ['pad.example.test', true];
		yield 'a space' => ['pad example.test', false];
		yield 'a tab' => ["pad\texample.test", false];
		yield 'a semicolon' => ['pad.example.test;script-src', false];
		yield 'a comma' => ['pad.example.test,evil.test', false];
	}

	#[DataProvider('headerHosts')]
	public function testHeaderSafeHostHasNothingThatEndsASourceOrDirective(string $host, bool $safe): void {
		self::assertSame($safe, Origin::isHeaderSafeHost($host));
	}
}
