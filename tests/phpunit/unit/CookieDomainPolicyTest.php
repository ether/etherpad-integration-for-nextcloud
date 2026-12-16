<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Copyright (c) 2026 Jacob Bühler
 */

namespace OCA\EtherpadNextcloud\Tests\Unit;

use OCA\EtherpadNextcloud\Service\CookieDomainDecision;
use OCA\EtherpadNextcloud\Service\CookieDomainPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CookieDomainPolicyTest extends TestCase {
	private CookieDomainPolicy $policy;

	protected function setUp(): void {
		parent::setUp();
		$this->policy = new CookieDomainPolicy();
	}

	public function testSharedParentDomainYieldsThatDomain(): void {
		$decision = $this->policy->decide('https://cloud.example.org', 'https://pad.example.org', null);

		$this->assertSame('.example.org', $decision->effectiveDomain);
		$this->assertTrue($decision->isOk());
		$this->assertSame(CookieDomainDecision::REASON_COMMON_PARENT, $decision->reason);
		$this->assertSame(CookieDomainDecision::SOURCE_DERIVED, $decision->source);
	}

	public function testUnrelatedDomainsWarnAndNameBothHosts(): void {
		$decision = $this->policy->decide('https://cloud.example.org', 'https://pad.other.net', null);

		$this->assertSame(CookieDomainDecision::STATUS_WARNING, $decision->status);
		$this->assertSame(CookieDomainDecision::REASON_NO_COMMON_PARENT, $decision->reason);
		$this->assertSame('cloud.example.org', $decision->nextcloudHost);
		$this->assertSame('pad.other.net', $decision->etherpadHost);
		// No domain is better than one the browser would reject anyway.
		$this->assertSame('', $decision->effectiveDomain);
	}

	/**
	 * The old runtime derived from the Etherpad host alone and would have used
	 * `.example.org` here. Both work, but the shared parent is narrower.
	 */
	public function testNestedHostsNarrowToTheSharedParent(): void {
		$decision = $this->policy->decide('https://cloud.pad.example.org', 'https://pad.example.org', null);

		$this->assertSame('.pad.example.org', $decision->effectiveDomain);
		$this->assertTrue($decision->isOk());
	}

	public function testIdenticalHostsUseAHostOnlyCookie(): void {
		$decision = $this->policy->decide('https://pad.example.org', 'https://pad.example.org/', null);

		$this->assertSame('', $decision->effectiveDomain);
		$this->assertTrue($decision->isOk());
		$this->assertSame(CookieDomainDecision::REASON_SAME_HOST, $decision->reason);
		$this->assertSame(CookieDomainDecision::SOURCE_HOST_ONLY, $decision->source);
	}

	/**
	 * Identical hosts are checked before cookie capability, so a local
	 * single-host install is not warned about a domain it never needs.
	 */
	public function testIdenticalLocalhostAndIpHostsAreAccepted(): void {
		foreach (['http://localhost:8080', 'http://192.168.1.10'] as $url) {
			$decision = $this->policy->decide($url, $url, null);
			$this->assertTrue($decision->isOk(), $url);
			$this->assertSame(CookieDomainDecision::REASON_SAME_HOST, $decision->reason, $url);
		}
	}

	public function testDifferentLocalhostOrIpHostsCannotShareACookie(): void {
		$decision = $this->policy->decide('http://localhost:8080', 'http://127.0.0.1:9001', null);

		$this->assertSame(CookieDomainDecision::STATUS_WARNING, $decision->status);
		$this->assertSame(CookieDomainDecision::REASON_HOST_NOT_COOKIE_CAPABLE, $decision->reason);
	}

	public function testConfiguredDomainMustCoverBothHosts(): void {
		$ok = $this->policy->decide('https://cloud.example.org', 'https://pad.example.org', '.example.org');
		$this->assertTrue($ok->isOk());
		$this->assertSame('.example.org', $ok->effectiveDomain);
		$this->assertSame(CookieDomainDecision::SOURCE_CONFIGURED, $ok->source);

		$bad = $this->policy->decide('https://cloud.example.org', 'https://pad.other.net', '.example.org');
		$this->assertSame(CookieDomainDecision::STATUS_WARNING, $bad->status);
		$this->assertSame(CookieDomainDecision::REASON_CONFIGURED_DOMAIN_MISMATCH, $bad->reason);
	}

	/**
	 * A wrong domain is easier to fix when the message names the one that
	 * would work, rather than leaving the admin to work it out.
	 */
	public function testMismatchSuggestsTheDomainThatWouldWork(): void {
		$decision = $this->policy->decide('https://cloud.example.org', 'https://pad.example.org', '.example.orgs');

		$this->assertSame(CookieDomainDecision::REASON_CONFIGURED_DOMAIN_MISMATCH, $decision->reason);
		$this->assertSame('.example.org', $decision->suggestedDomain);
	}

	public function testDeliberateHostOnlyAcrossHostsSuggestsTheSharedParent(): void {
		$decision = $this->policy->decide('https://cloud.example.org', 'https://pad.example.org', '');

		$this->assertSame(CookieDomainDecision::REASON_HOST_ONLY_ACROSS_HOSTS, $decision->reason);
		$this->assertSame('.example.org', $decision->suggestedDomain);
	}

	/** Nothing to suggest when the hosts share no parent — that is the problem. */
	public function testNoSuggestionWhenTheHostsShareNoParent(): void {
		$decision = $this->policy->decide('https://cloud.example.org', 'https://pad.other.net', '.example.org');

		$this->assertSame(CookieDomainDecision::REASON_CONFIGURED_DOMAIN_MISMATCH, $decision->reason);
		$this->assertSame('', $decision->suggestedDomain);
	}

	/** A public suffix is no better a suggestion than the wrong value. */
	public function testNoSuggestionWhenTheSharedParentIsAPublicSuffix(): void {
		$decision = $this->policy->decide('https://cloud.co.uk', 'https://pad.co.uk', '.co.uks');

		$this->assertSame('', $decision->suggestedDomain);
	}

	/** A suffix match must not cross a label boundary. */
	public function testLookalikeDomainDoesNotCount(): void {
		$decision = $this->policy->decide('https://cloud.example.org', 'https://pad.evil-example.org', 'example.org');

		$this->assertSame(CookieDomainDecision::STATUS_WARNING, $decision->status);
		$this->assertSame(CookieDomainDecision::REASON_CONFIGURED_DOMAIN_MISMATCH, $decision->reason);
	}

	public function testConfiguredDomainIsNormalisedToALeadingDot(): void {
		$decision = $this->policy->decide('https://cloud.example.org', 'https://pad.example.org', 'EXAMPLE.ORG');

		$this->assertSame('.example.org', $decision->effectiveDomain);
		$this->assertTrue($decision->isOk());
	}

	/**
	 * null means "never configured, derive one"; an empty string means the
	 * admin deliberately asked for a host-only cookie. Only the first can
	 * produce a domain.
	 */
	public function testNullAndEmptyStringAreNotTheSame(): void {
		$derived = $this->policy->decide('https://cloud.example.org', 'https://pad.example.org', null);
		$hostOnly = $this->policy->decide('https://cloud.example.org', 'https://pad.example.org', '');

		$this->assertSame('.example.org', $derived->effectiveDomain);
		$this->assertTrue($derived->isOk());

		$this->assertSame('', $hostOnly->effectiveDomain);
		$this->assertSame(CookieDomainDecision::STATUS_WARNING, $hostOnly->status);
		$this->assertSame(CookieDomainDecision::REASON_HOST_ONLY_ACROSS_HOSTS, $hostOnly->reason);
	}

	public function testHostOnlyIsFineWhenTheHostsMatch(): void {
		$decision = $this->policy->decide('https://pad.example.org', 'https://pad.example.org', '');

		$this->assertTrue($decision->isOk());
		$this->assertSame(CookieDomainDecision::REASON_SAME_HOST, $decision->reason);
	}

	/** @return list<array{string,string}> */
	public static function publicSuffixProvider(): array {
		return [
			['https://cloud.example.co.uk', 'https://pad.other.co.uk'],
			['https://cloud.github.io', 'https://pad.github.io'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('publicSuffixProvider')]
	public function testSharedPublicSuffixIsFlaggedRatherThanTrusted(string $nextcloud, string $etherpad): void {
		$decision = $this->policy->decide($nextcloud, $etherpad, null);

		$this->assertSame(CookieDomainDecision::STATUS_WARNING, $decision->status);
		$this->assertSame(CookieDomainDecision::REASON_MAY_BE_PUBLIC_SUFFIX, $decision->reason);
	}

	public function testMissingConfigurationIsUnknownRatherThanAWarning(): void {
		foreach ([['', 'https://pad.example.org'], ['https://cloud.example.org', '']] as [$nextcloud, $etherpad]) {
			$decision = $this->policy->decide($nextcloud, $etherpad, null);
			$this->assertSame(CookieDomainDecision::STATUS_UNKNOWN, $decision->status);
			$this->assertSame(CookieDomainDecision::REASON_NOT_CONFIGURED, $decision->reason);
		}
	}

	/** A host that is set but unparseable is a different problem from an unset one. */
	public function testUnparseableHostIsReportedAsInvalidRatherThanUnset(): void {
		$decision = $this->policy->decide('https://bad_host/', 'https://pad.example.org', null);

		$this->assertSame(CookieDomainDecision::STATUS_UNKNOWN, $decision->status);
		$this->assertSame(CookieDomainDecision::REASON_INVALID_HOST, $decision->reason);
	}

	/**
	 * Covering both hosts is not sufficient for an explicitly configured
	 * domain either — the browser rejects a public suffix regardless.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('configuredPublicSuffixProvider')]
	public function testConfiguredPublicSuffixIsFlaggedToo(string $nextcloud, string $etherpad, string $configured): void {
		$decision = $this->policy->decide($nextcloud, $etherpad, $configured);

		$this->assertSame(CookieDomainDecision::STATUS_WARNING, $decision->status);
		$this->assertSame(CookieDomainDecision::REASON_MAY_BE_PUBLIC_SUFFIX, $decision->reason);
	}

	/** @return list<array{string,string,string}> */
	public static function configuredPublicSuffixProvider(): array {
		return [
			['https://cloud.co.uk', 'https://pad.co.uk', '.co.uk'],
			['https://cloud.github.io', 'https://pad.github.io', '.github.io'],
			['https://cloud.localhost', 'https://pad.localhost', 'localhost'],
			['https://cloud.lan', 'https://pad.lan', '.lan'],
		];
	}

	/**
	 * No set domain reaches an IP host, not even one that ends in the digits
	 * two addresses share and covers both as text, so the warning says so
	 * rather than ask for a domain that covers them.
	 */
	#[DataProvider('ipHostsUnderASetDomain')]
	public function testASetDomainDoesNotReachAnIpHost(string $nextcloud, string $etherpad, string $configured, string $domain): void {
		$decision = $this->policy->decide($nextcloud, $etherpad, $configured);

		$this->assertSame(CookieDomainDecision::STATUS_WARNING, $decision->status);
		$this->assertSame(CookieDomainDecision::REASON_HOST_NOT_COOKIE_CAPABLE, $decision->reason);
		$this->assertSame($domain, $decision->effectiveDomain);
		$this->assertSame(CookieDomainDecision::SOURCE_CONFIGURED, $decision->source);
	}

	/** @return array<string, array{string, string, string, string}> */
	public static function ipHostsUnderASetDomain(): array {
		return [
			'two IPv4 addresses' => ['https://192.0.2.10', 'https://198.0.2.10', '.0.2.10', '.0.2.10'],
			'an IPv4 address for Nextcloud' => ['https://192.0.2.10', 'https://pad.example.org', 'example.org', '.example.org'],
			'an IPv6 address for Etherpad' => ['https://cloud.example.org', 'https://[::ffff:198.0.2.10]', '.example.org', '.example.org'],
		];
	}

	/**
	 * Identical hosts short-circuit before the configured value is read. That
	 * is deliberate: a host-only cookie always reaches the single host, and no
	 * `Domain=` is needed to get there.
	 */
	public function testIdenticalHostsIgnoreAConfiguredDomain(): void {
		$decision = $this->policy->decide('https://pad.example.org', 'https://pad.example.org', '.example.org');

		$this->assertSame('', $decision->effectiveDomain);
		$this->assertTrue($decision->isOk());
		$this->assertSame(CookieDomainDecision::REASON_SAME_HOST, $decision->reason);
		$this->assertSame(CookieDomainDecision::SOURCE_HOST_ONLY, $decision->source);
	}

	public function testBareHostnamesWorkAsWellAsUrls(): void {
		$decision = $this->policy->decide('cloud.example.org', 'pad.example.org', null);

		$this->assertSame('.example.org', $decision->effectiveDomain);
		$this->assertTrue($decision->isOk());
	}

	/**
	 * Installations predating the "was configured" flag carry only the value.
	 * Treating those as unset would re-derive over a domain an admin chose.
	 */
	public function testStoredValueKeepsALegacyDomainWithoutTheFlag(): void {
		$this->assertSame('.example.org', $this->policy->storedValue('.example.org', false));
		$this->assertSame('.example.org', $this->policy->storedValue('  .example.org  ', false));
	}

	public function testStoredValueDistinguishesNeverSetFromDeliberatelyEmpty(): void {
		$this->assertNull($this->policy->storedValue('', false));
		$this->assertSame('', $this->policy->storedValue('', true));
	}

	public function testResolveReturnsTheDomainOfTheSameDecision(): void {
		$this->assertSame(
			$this->policy->decide('https://cloud.example.org', 'https://pad.example.org', null)->effectiveDomain,
			$this->policy->resolve('https://cloud.example.org', 'https://pad.example.org', null),
		);
	}

	/**
	 * What the derived domain is, or why there is none, for hosts the cases
	 * above do not reach. A two-letter top-level domain alone is no public
	 * suffix; hosts that differ in one label share only what follows it;
	 * names under .localhost, an IP address beside a name, and IPv6
	 * addresses are no ground for a domain cookie. An IPv6 address is read
	 * without its brackets, with which it would be no valid host, and
	 * without its port: the same address on two ports is the same host.
	 */
	#[DataProvider('derivedCases')]
	public function testDerivesOrRefusesADomainFor(string $nextcloud, string $etherpad, string $reason, string $domain): void {
		$decision = $this->policy->decide($nextcloud, $etherpad, null);

		$this->assertSame($reason, $decision->reason);
		$this->assertSame($domain, $decision->effectiveDomain);
	}

	/** @return array<string, array{string, string, string, string}> */
	public static function derivedCases(): array {
		return [
			'a country-code domain' => ['https://cloud.example.de', 'https://pad.example.de', CookieDomainDecision::REASON_COMMON_PARENT, '.example.de'],
			'the same first label' => ['https://a.x.example.org', 'https://a.y.example.org', CookieDomainDecision::REASON_COMMON_PARENT, '.example.org'],
			'names under .localhost' => ['http://nc.localhost', 'http://pad.localhost', CookieDomainDecision::REASON_HOST_NOT_COOKIE_CAPABLE, ''],
			'an IP address beside a name' => ['https://192.168.1.10', 'https://pad.example.org', CookieDomainDecision::REASON_HOST_NOT_COOKIE_CAPABLE, ''],
			'bracketed IPv6, the same host' => ['http://[::1]:8080', 'http://[::1]:9001', CookieDomainDecision::REASON_SAME_HOST, ''],
			// With dots in them, so only the test for an IP address refuses them.
			'two IPv4-mapped IPv6 addresses' => ['https://[::ffff:10.0.0.1]', 'https://[::ffff:11.0.0.1]', CookieDomainDecision::REASON_HOST_NOT_COOKIE_CAPABLE, ''],
			'URLs with spaces around them' => [' https://cloud.example.org ', ' https://pad.example.org ', CookieDomainDecision::REASON_COMMON_PARENT, '.example.org'],
		];
	}

	/** Spaces around a stored URL do not make it set; spaces around a stored domain do not change it. */
	public function testReadsStoredValuesWithoutTheirSurroundingSpace(): void {
		$this->assertSame(CookieDomainDecision::REASON_NOT_CONFIGURED, $this->policy->decide('  ', 'https://pad.example.org', null)->reason);
		$this->assertSame(CookieDomainDecision::REASON_NOT_CONFIGURED, $this->policy->decide('https://cloud.example.org', '  ', null)->reason);

		$configured = $this->policy->decide('https://cloud.example.org', 'https://pad.example.org', ' .example.org ');
		$this->assertSame(CookieDomainDecision::REASON_CONFIGURED, $configured->reason);
		$this->assertSame('.example.org', $configured->effectiveDomain);
	}

	/**
	 * Built to the DNS limits, 253 characters for a name and 63 for a
	 * label: the longest name holds both, and each refused one breaks only
	 * one of them.
	 */
	public function testTakesHostsUpToTheLengthLimits(): void {
		$label = str_repeat('a', 63);
		$longest = $label . '.' . $label . '.' . $label . '.' . str_repeat('b', 57) . '.org';
		$this->assertSame(253, strlen($longest));

		$this->assertSame(CookieDomainDecision::REASON_SAME_HOST, $this->policy->decide('https://' . $longest, 'https://' . $longest, null)->reason);
		$tooLong = $label . '.' . $label . '.' . $label . '.' . str_repeat('b', 58) . '.org';
		$this->assertSame(CookieDomainDecision::REASON_INVALID_HOST, $this->policy->decide('https://' . $tooLong, 'https://pad.example.org', null)->reason);
		$this->assertSame(CookieDomainDecision::REASON_INVALID_HOST, $this->policy->decide('https://' . $label . 'a.example.org', 'https://pad.example.org', null)->reason);
	}

	#[DataProvider('coverage')]
	public function testTellsWhetherADomainCoversAnOrigin(string $origin, string $domain, bool $covered): void {
		$this->assertSame($covered, $this->policy->isCoveredBy($origin, $domain));
	}

	/** @return array<string, array{string, string, bool}> */
	public static function coverage(): array {
		return [
			'a subdomain' => ['https://intranet.example.org', '.example.org', true],
			'the domain itself' => ['https://example.org:8443', 'example.org', true],
			'a domain written with spaces and capitals' => ['https://intranet.example.org', ' .Example.ORG ', true],
			'a lookalike' => ['https://evil-example.org', '.example.org', false],
			'no domain' => ['https://intranet.example.org', '', false],
			'no valid origin' => ['https://bad_host', '.example.org', false],
			// Both read as empty: without the guard, the two empty strings would count as equal.
			'neither a valid origin nor a domain' => ['https://bad_host', '', false],
		];
	}

	#[DataProvider('reach')]
	public function testTellsWhetherTheDecidedCookieReachesAnOrigin(string $origin, string $nextcloud, string $etherpad, ?string $configured, bool $reached): void {
		$this->assertSame($reached, $this->policy->reaches($origin, $this->policy->decide($nextcloud, $etherpad, $configured)));
	}

	/** @return array<string, array{string, string, string, ?string, bool}> */
	public static function reach(): array {
		return [
			'host-only, the same host on another port' => ['https://cloud.example.org:8443', 'https://cloud.example.org', 'https://cloud.example.org', null, true],
			'host-only, the same IPv6 host on another port' => ['https://[::1]:8443', 'https://[::1]', 'https://[::1]', null, true],
			'host-only, the same host in capitals' => ['https://CLOUD.example.org', 'https://cloud.example.org', 'https://cloud.example.org', null, true],
			'host-only, a subdomain of the host' => ['https://portal.cloud.example.org', 'https://cloud.example.org', 'https://cloud.example.org', null, false],
			'host-only, another host' => ['https://portal.example.org', 'https://cloud.example.org', 'https://cloud.example.org', null, false],
			// Set by Nextcloud, so it stays there even where Etherpad runs elsewhere.
			'host-only across hosts, the Nextcloud host' => ['https://cloud.example.org:8443', 'https://cloud.example.org', 'https://pad.example.org', '', true],
			'host-only across hosts, the Etherpad host' => ['https://pad.example.org', 'https://cloud.example.org', 'https://pad.example.org', '', false],
			'a domain cookie, a host it covers' => ['https://portal.example.org', 'https://cloud.example.org', 'https://pad.example.org', null, true],
			'a set domain that misses Nextcloud, the Nextcloud host' => ['https://cloud.example.org', 'https://cloud.example.org', 'https://pad.example.org', '.other.org', false],
			'a domain cookie, a host outside' => ['https://portal.example.com', 'https://cloud.example.org', 'https://pad.example.org', null, false],
			// No hosts at all: without the guard, the two empty strings would count as equal.
			'neither a valid origin nor a decided host' => ['https://bad_host', '', '', null, false],
		];
	}
}
