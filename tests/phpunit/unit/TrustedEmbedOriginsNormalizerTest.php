<?php

declare(strict_types=1);

namespace OCA\EtherpadNextcloud\Tests\Unit;

use OCA\EtherpadNextcloud\Exception\AdminValidationException;
use OCA\EtherpadNextcloud\Service\TrustedEmbedOriginsNormalizer;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

class TrustedEmbedOriginsNormalizerTest extends TestCase {
	private const SENTENCES = [
		'Trusted embed origins must look like https://portal.example.org: {origin}',
		'Trusted embed origins must not include a path: {origin}',
		'Trusted embed origins must not include credentials, query, or fragment: {origin}',
		'Trusted embed origins must use https: {origin}',
		'Trusted embed origins must use a valid TCP port: {origin}',
	];

	/**
	 * Each refusal in its own sentence, translated and then filled with the
	 * entry: the admin has to see which one.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
	public function testNormalizeRefusesWithTheEntry(string $entry, string $sentence): void {
		try {
			$this->buildNormalizer()->normalize($entry);
			$this->fail('not refused');
		} catch (AdminValidationException $e) {
			$this->assertSame('[de] ' . str_replace('{origin}', $entry, $sentence), $e->getMessage());
		}
	}

	/** @return array<string, array{string, string}> */
	public static function refusals(): array {
		return [
			'no scheme' => ['portal.example.test', self::SENTENCES[0]],
			'a path' => ['https://portal.example.test/app', self::SENTENCES[1]],
			'credentials' => ['https://user@portal.example.test', self::SENTENCES[2]],
			'http' => ['http://portal.example.test', self::SENTENCES[3]],
			'port zero' => ['https://portal.example.test:0', self::SENTENCES[4]],
			'a wildcard' => ['https://*.portal.example.test', self::SENTENCES[0]],
			'a space in the host' => ['https://portal example.test', self::SENTENCES[0]],
			'a dot at the end' => ['https://portal.example.test.', self::SENTENCES[0]],
			'a dot at the start' => ['https://.portal.example.test', self::SENTENCES[0]],
			'two dots in a row' => ['https://portal..example.test', self::SENTENCES[0]],
			'an underscore' => ['https://my_portal.example.test', self::SENTENCES[0]],
			'a name in brackets' => ['https://[portal.example.test]:8443', self::SENTENCES[0]],
			'IPv4 in brackets' => ['https://[192.0.2.1]', self::SENTENCES[0]],
			'an IPv6 zone' => ['https://[fe80::1%25eth0]', self::SENTENCES[0]],
			'IPv6 without brackets or a port' => ['https://fe80::1', self::SENTENCES[0]],
			'IPv6 without brackets' => ['https://fe80::1:8443', self::SENTENCES[0]],
			'a bracket that does not close' => ['https://[::1:8443', self::SENTENCES[0]],
			'a bracket that does not open' => ['https://2001:db8::1]:8443', self::SENTENCES[0]],
			'one number' => ['https://3232235777', self::SENTENCES[0]],
			'three numbers' => ['https://192.168.1', self::SENTENCES[0]],
			'five numbers' => ['https://1.2.3.4.5', self::SENTENCES[0]],
			'numbers out of range' => ['https://999.999.999.999', self::SENTENCES[0]],
			'a leading zero' => ['https://010.0.0.1', self::SENTENCES[0]],
			'a hex number at the end' => ['https://pad.0x7f', self::SENTENCES[0]],
			'a hex prefix alone' => ['https://pad.0x', self::SENTENCES[0]],
			'a port that ends in a letter' => ['https://portal.example.test:443x', self::SENTENCES[0]],
			'a space in the port' => ['https://portal.example.test:4 4', self::SENTENCES[0]],
		];
	}

	public function testNormalizeAcceptsLowerTcpPortBoundary(): void {
		$this->assertSame(
			'https://portal.example.test:1',
			$this->buildNormalizer()->normalize('https://portal.example.test:1')
		);
	}

	public function testNormalizeAcceptsUpperTcpPortBoundary(): void {
		$this->assertSame(
			'https://portal.example.test:65535',
			$this->buildNormalizer()->normalize('https://portal.example.test:65535')
		);
	}

	/**
	 * The browser sends an origin without its default port, and the embed
	 * page compares the host's messages with the stored entries as they
	 * are: one kept with `:443` would never match. Read back too, so an
	 * entry saved that way works without saving again.
	 */
	public function testTheDefaultPortIsLeftOut(): void {
		$normalizer = $this->buildNormalizer();
		$this->assertSame('https://portal.example.test', $normalizer->normalize('https://portal.example.test:443'));
		$this->assertSame(['https://[::1]'], $normalizer->parse('https://[::1]:443'));
	}

	/** @return iterable<string, array{string, string}> */
	public static function hostsABrowserCanName(): iterable {
		yield 'a name in capitals' => ['https://Portal.Example.TEST', 'https://portal.example.test'];
		yield 'IPv4' => ['https://192.0.2.1', 'https://192.0.2.1'];
		yield 'IPv6 in brackets' => ['https://[::1]', 'https://[::1]'];
		yield 'a name that starts with a digit' => ['https://3d.example.test', 'https://3d.example.test'];
		yield 'one name that ends in a digit' => ['https://intranet2', 'https://intranet2'];
		yield 'a slash at the end' => ['https://portal.example.test/', 'https://portal.example.test'];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('hostsABrowserCanName')]
	public function testNormalizeWritesAHostABrowserCanNameAsTheBrowserDoes(string $entry, string $origin): void {
		$this->assertSame($origin, $this->buildNormalizer()->normalize($entry));
	}

	/**
	 * A stored entry may not have passed this check (occ stores what it is
	 * given), and frame-ancestors honours a wildcard: reading it back keeps
	 * it. One whose host holds more than visible ASCII goes, as the embed
	 * page splits its list on any whitespace, U+00A0 too.
	 */
	public function testParseKeepsAStoredHostOnlyInVisibleAscii(): void {
		$this->assertSame(
			['https://*.portal.example.test', 'https://portal.example.test.', 'https://portal.example.test'],
			$this->buildNormalizer()->parse("https://*.portal.example.test\nhttps://portal.example.test.\nhttps://portal example.test\nhttps://portal\u{00A0}example.test\nhttps://portal\xFFexample.test\nhttps://portal.example.test"),
		);
	}

	/**
	 * parse_url() leaves the first of two ports in the host. Saving refuses
	 * such an entry, and reading it back must not make it a working origin.
	 */
	public function testParseDropsAStoredHostWithAColonOutsideBrackets(): void {
		$this->assertSame(
			['https://[::1]:8443'],
			$this->buildNormalizer()->parse("https://portal.example.test:8443:443\nhttps://[::1]:8443"),
		);
	}

	public function testNormalizePreservesIpv6Brackets(): void {
		$this->assertSame(
			'https://[::1]:8443',
			$this->buildNormalizer()->normalize('https://[::1]:8443')
		);
	}

	public function testParseSkipsInvalidEntriesWhenNotStrict(): void {
		$this->assertSame(
			['https://portal.example.test'],
			$this->buildNormalizer()->parse('http://bad.example.test, https://portal.example.test')
		);
	}

	private function buildNormalizer(): TrustedEmbedOriginsNormalizer {
		return new TrustedEmbedOriginsNormalizer($this->buildL10n());
	}

	/**
	 * As Nextcloud's does it: parameters go through vsprintf(), so a
	 * `{name}` in the sentence stays as it is unless the caller fills it.
	 * It knows only the sentences as written, so one filled before it is
	 * translated comes back untranslated.
	 */
	private function buildL10n(): IL10N {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, array $parameters = []): string => (in_array($text, self::SENTENCES, true) ? '[de] ' : '') . vsprintf($text, array_values($parameters)),
		);

		return $l10n;
	}
}
