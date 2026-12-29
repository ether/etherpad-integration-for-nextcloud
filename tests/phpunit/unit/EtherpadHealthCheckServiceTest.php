<?php

declare(strict_types=1);

namespace OCA\EtherpadNextcloud\Tests\Unit;

use OCA\EtherpadNextcloud\Util\ApiKey;
use OCA\EtherpadNextcloud\Exception\AdminHealthCheckException;
use OCA\EtherpadNextcloud\Exception\EtherpadClientException;
use OCA\EtherpadNextcloud\Exception\EtherpadKeyRejectedException;
use OCA\EtherpadNextcloud\Service\BaseUrlReachabilityCheck;
use OCA\EtherpadNextcloud\Service\CookieDomainDecision;
use OCA\EtherpadNextcloud\Service\CookieDomainPolicy;
use OCA\EtherpadNextcloud\Service\EtherpadClient;
use OCA\EtherpadNextcloud\Service\EtherpadHealthCheckService;
use OCA\EtherpadNextcloud\Service\HealthCheckItem;
use OCA\EtherpadNextcloud\Service\BindingService;
use OCA\EtherpadNextcloud\Service\TrustedEmbedOriginsNormalizer;
use OCA\EtherpadNextcloud\Service\ValidatedAdminSettings;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use OCA\EtherpadNextcloud\Tests\Support\ScriptedClock;
use OCA\EtherpadNextcloud\Tests\Support\FixedClock;

class EtherpadHealthCheckServiceTest extends TestCase {
	/**
	 * The verdict follows the submitted form, not the stored configuration: a
	 * toggle the admin just flipped has to count before it is saved. Both
	 * directions matter, so the pair below covers on and off, each across the
	 * two surfaces it reaches — the decision in the payload and the line the
	 * settings page renders.
	 */
	public function testCheckReportsACookieProblemWhenProtectedPadsAreSubmittedAsEnabled(): void {
		$etherpad = $this->createMock(EtherpadClient::class);

		// Unrelated domains and no saved cookie domain: the API answers, but
		// the policy cannot derive one that spans both hosts.
		$result = $this->buildService($etherpad, $this->bindingCounts(), 'https://cloud.example.test')
			->check($this->settings('https://pad.unrelated.test', true, ''));

		$this->assertNotNull($result->cookieDomain);
		$this->assertFalse($result->cookieDomain->isOk());
		$this->assertSame(CookieDomainDecision::REASON_NO_COMMON_PARENT, $result->cookieDomain->reason);
		$this->assertSame('cloud.example.test', $result->cookieDomain->nextcloudHost);
		$this->assertSame('pad.unrelated.test', $result->cookieDomain->etherpadHost);

	}

	public function testCheckSkipsTheCookieVerdictWhenProtectedPadsAreSubmittedAsDisabled(): void {
		$etherpad = $this->createMock(EtherpadClient::class);

		$result = $this->buildService($etherpad, $this->bindingCounts())
			->check($this->settings('https://pad.unrelated.test', false));

		$this->assertNull($result->cookieDomain);
	}



	/** With no separate API URL the address failure is about the base URL. */
	public function testTransportFailureFallsBackToTheBaseUrlFieldWhenNoApiUrlIsSet(): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('assertApiKeyAccepted')->willThrowException(new EtherpadClientException('Etherpad transport error: connection refused'));

		$settings = new ValidatedAdminSettings(
			'https://pad.example.test',
			'',
			'.example.test',
			'ep-api-0123456789abcdef',
			'ep-api-0123456789abcdef',
			'1.3.0',
			120,
			true,
			true,
			'',
			'',
		);

		try {
			$this->buildService($etherpad, $this->bindingCounts())->check($settings);
			$this->fail('Expected AdminHealthCheckException');
		} catch (AdminHealthCheckException $e) {
			$this->assertSame('etherpad_host', $e->getField());
		}
	}

	public function testCheckReportsEachPartOnItsOwnLine(): void {
		$etherpad = $this->createMock(EtherpadClient::class);

		$result = $this->buildService($etherpad, $this->bindingCounts())->check($this->settings());

		$byId = [];
		foreach ($result->checks as $item) {
			$byId[$item->id] = $item;
		}
		// The protected-pads line is appended by the controller from
		// $cookieDomain, so summary and payload cannot disagree about it.
		$this->assertSame(['api', 'api_key', 'base_url', 'session_cookie'], array_keys($byId));
		$this->assertSame(HealthCheckItem::STATUS_OK, $byId['api']->status);
		$this->assertSame('etherpad_api_host', $byId['api']->field);
	}

	public function testWarnsAtTheAllowlistWhenExternalPadsMayComeFromAnyHost(): void {
		$lines = function (ValidatedAdminSettings $settings): array {
			$byId = [];
			foreach ($this->buildService($this->createMock(EtherpadClient::class), $this->bindingCounts())->check($settings)->checks as $item) {
				$byId[$item->id] = $item;
			}
			return $byId;
		};

		$warning = $lines($this->settings(externalPadAllowlist: " \n "))['external_pads'];
		$this->assertSame(HealthCheckItem::STATUS_WARNING, $warning->status);
		$this->assertSame('external_pad_allowlist', $warning->field);
		$this->assertSame('The external Etherpad host allowlist is empty, so all public HTTPS hosts are trusted. Add trusted Etherpad hostnames or HTTPS origins.', $warning->detail);

		$this->assertArrayNotHasKey('external_pads', $lines($this->settings(allowExternalPads: false, externalPadAllowlist: '')));
		$this->assertArrayNotHasKey('external_pads', $lines($this->settings(externalPadAllowlist: 'pads.example.org')));
	}

	public function testTheBaseUrlLineWarnsWhenEtherpadHasNextcloudsOrigin(): void {
		$line = fn (string $etherpadHost, string $baseUrlWarning = ''): HealthCheckItem => array_column(
			$this->buildService($this->createMock(EtherpadClient::class), $this->bindingCounts(), 'https://cloud.example.test/nextcloud', baseUrlWarning: $baseUrlWarning)
				->check($this->settings($etherpadHost))->checks,
			null,
			'id',
		)['base_url'];
		$note = 'Nextcloud and Etherpad both run on https://cloud.example.test, so a malicious script in Etherpad could act as the logged-in Nextcloud user. Give Etherpad its own hostname under a shared parent domain.';

		$reachable = $line('https://cloud.example.test/etherpad');
		$this->assertSame(HealthCheckItem::STATUS_WARNING, $reachable->status);
		$this->assertSame('etherpad_host', $reachable->field);
		$this->assertSame('Etherpad base URL reachable. ' . $note, $reachable->detail);
		$this->assertSame('It answered with HTTP 404. ' . $note, $line('https://cloud.example.test/etherpad', 'It answered with HTTP 404.')->detail);

		$this->assertSame(HealthCheckItem::STATUS_OK, $line('https://cloud.example.test:8443/etherpad')->status);
	}

	/**
	 * With no API URL of its own, the base URL is called, named and in use.
	 * An empty host would reach the client, which takes the saved API host
	 * in its place, and test that address instead of the form's.
	 */
	public function testTheApiLineNamesTheBaseUrlFieldWithoutAnApiUrl(): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->expects($this->once())->method('assertApiKeyAccepted')
			->with('https://pad.example.test', $this->anything(), '1.3.0');
		$etherpad->method('detectReleaseVersion')
			->with('https://pad.example.test', $this->anything())->willReturn('2.7.3');

		$result = $this->buildService($etherpad, $this->bindingCounts(), configuredApiHost: 'https://pad.example.test')
			->check($this->settingsWithoutSeparateApiHost());

		$this->assertSame('https://pad.example.test', $result->apiHost);
		$this->assertSame('https://pad.example.test/api/1.3.0/checkToken', $result->target);
		$this->assertSame('etherpad_host', $result->checks[0]->field);
		// The release probe sits in a catch-all, so a call to another
		// address shows only in the line it leaves behind.
		$session = $result->checks[3];
		$this->assertSame('Session cookie decided when a protected pad is next opened for editing (Etherpad 2.7.3)', $session->label);
	}


	private function buildService(
		EtherpadClient $etherpad,
		BindingService $bindings,
		string $nextcloudUrl = 'https://cloud.example.test',
		string $httpOnlyOverride = 'auto',
		string $knownRelease = '',
		string $unrecognisedOverride = '',
		string $configuredApiHost = 'https://pad-api.example.test',
		string $sameSiteSetting = 'lax',
		string $unrecognisedSameSite = '',
		string $nextcloudSameSite = '',
		string $baseUrlWarning = '',
	): EtherpadHealthCheckService {
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('getBaseUrl')->willReturn($nextcloudUrl);
		// The stored API host. The session-cookie line compares it with the
		// submitted one, because a form being typed says nothing about what
		// pads are doing right now. '' before the first save.
		$etherpad->method('configuredApiHost')->willReturn($configuredApiHost);
		$etherpad->method('normalizeOrigin')->willReturnCallback(
			static fn (string $url): string => preg_replace('~^(https?://[^/]+).*$~', '$1', $url) ?? '',
		);
		// What the open path is doing, which is the thing this line reports.
		// It answers from a cache, so it can disagree with the server.
		$releasePolicy = $this->createMock(\OCA\EtherpadNextcloud\Service\EtherpadReleasePolicy::class);
		$releasePolicy->method('overrideMode')->willReturn($httpOnlyOverride);
		$releasePolicy->method('unrecognisedOverride')->willReturn($unrecognisedOverride);
		// Read, never resolved: resolving would refresh the cache against
		// the stored host and write to app config from a form that may not
		// be saved.
		$releasePolicy->expects(self::never())->method('supportsHttpOnlySessionCookie');
		// The record is kept under the stored spelling; null asks for the
		// stored host. Read at most once per answer, or the line and the
		// release field could name two releases.
		$releasePolicy->expects(self::atMost(1))->method('knownRelease')->willReturnCallback(
			static fn (?string $host = null): string => $host === null || $host === $configuredApiHost ? $knownRelease : '',
		);
		$padSessions = $this->createMock(\OCA\EtherpadNextcloud\Service\PadSessionService::class);
		$padSessions->method('sameSiteMode')->willReturn(
			$sameSiteSetting === 'none'
				? \OCA\EtherpadNextcloud\Service\PadSessionService::SAME_SITE_NONE
				: \OCA\EtherpadNextcloud\Service\PadSessionService::SAME_SITE_LAX
		);
		$padSessions->method('unrecognisedSameSite')->willReturn($unrecognisedSameSite);

		// There is no session in a unit test, so the runtime read of
		// Nextcloud's own cookie needs a seam to be exercised at all.
		return new class(
			$etherpad,
			$bindings,
			$this->buildL10n(),
			new CookieDomainPolicy(),
			$this->baseUrlCheck($baseUrlWarning),
			$urlGenerator,
			$releasePolicy,
			$padSessions,
			new TrustedEmbedOriginsNormalizer($this->buildL10n()),
			$nextcloudSameSite,
		) extends EtherpadHealthCheckService {
			public function __construct(
				EtherpadClient $etherpadClient,
				BindingService $bindingService,
				IL10N $l10n,
				CookieDomainPolicy $cookieDomainPolicy,
				BaseUrlReachabilityCheck $baseUrlCheck,
				IURLGenerator $urlGenerator,
				\OCA\EtherpadNextcloud\Service\EtherpadReleasePolicy $releasePolicy,
				\OCA\EtherpadNextcloud\Service\PadSessionService $padSessionService,
				TrustedEmbedOriginsNormalizer $trustedEmbedOriginsNormalizer,
				private string $nextcloudSameSite,
			) {
				parent::__construct($etherpadClient, $bindingService, $l10n, $cookieDomainPolicy, $baseUrlCheck, $urlGenerator, $releasePolicy, $padSessionService, $trustedEmbedOriginsNormalizer, new FixedClock());
			}

			protected function nextcloudSessionSameSite(): string {
				return $this->nextcloudSameSite;
			}
		};
	}

	/**
	 * The release decides whether the session cookie may be kept from
	 * JavaScript, it is discovered rather than configured, and it lives in
	 * an app value with no field of its own. Without a line here, a wrong
	 * answer shows up only as "no protected pad opens".
	 */
	private function sessionCookieLine(
		EtherpadClient $etherpad,
		string $override = 'auto',
		string $knownRelease = '',
		string $unrecognisedOverride = '',
		string $configuredApiHost = 'https://pad-api.example.test',
		string $sameSiteSetting = 'lax',
		string $unrecognisedSameSite = '',
		string $nextcloudSameSite = '',
		string $nextcloudUrl = 'https://cloud.example.test',
		?ValidatedAdminSettings $settings = null,
	): HealthCheckItem {
		$result = $this->buildService(
			$etherpad,
			$this->bindingCounts(),
			$nextcloudUrl,
			httpOnlyOverride: $override,
			knownRelease: $knownRelease,
			unrecognisedOverride: $unrecognisedOverride,
			configuredApiHost: $configuredApiHost,
			sameSiteSetting: $sameSiteSetting,
			unrecognisedSameSite: $unrecognisedSameSite,
			nextcloudSameSite: $nextcloudSameSite,
		)->check($settings ?? $this->settings());
		foreach ($result->checks as $item) {
			if ($item->id === 'session_cookie') {
				return $item;
			}
		}
		self::fail('no session_cookie line in the health check');
	}

	public function testSessionCookieLineNamesTheReleaseThatAllowsHttpOnly(): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')->willReturn('3.3.3');

		$line = $this->sessionCookieLine($etherpad, knownRelease: '3.3.3');
		self::assertSame(HealthCheckItem::STATUS_OK, $line->status);
		// The label, not the detail: the admin panel shows only the label
		// for a passing line, so that is where the release has to be.
		self::assertStringContainsString('3.3.3', $line->label);
		self::assertSame('etherpad_session_cookie', $line->field);
	}

	public function testSessionCookieLineNamesTheReleaseThatNeedsAReadableCookie(): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')->willReturn('2.7.3');

		$line = $this->sessionCookieLine($etherpad, knownRelease: '2.7.3');
		self::assertSame(HealthCheckItem::STATUS_OK, $line->status);
		self::assertStringContainsString('2.7.3', $line->label);
		self::assertStringContainsString('readable', $line->label);
	}

	/**
	 * The moment this line exists for: the open path answers from a cached
	 * release, so right after a downgrade it is still sending an HttpOnly
	 * cookie to a pad server that cannot read it. Reporting what this host
	 * says now, and calling it OK, would state the opposite of the lockout
	 * the admin came here to explain.
	 */
	public function testSessionCookieLineWarnsWhenTheCookieDisagreesWithTheServer(): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')->willReturn('2.7.3');

		$line = $this->sessionCookieLine($etherpad, knownRelease: '3.3.3');
		self::assertSame(HealthCheckItem::STATUS_WARNING, $line->status);
		self::assertStringContainsString('2.7.3', $line->detail);
		self::assertStringContainsString('3.3.3', $line->detail);
		self::assertStringContainsString('Pads may still get an HttpOnly cookie for Etherpad 3.3.3 seen earlier', $line->detail);
		self::assertStringContainsString('To open them now, set etherpad_http_only_session_cookie=no.', $line->detail);
	}

	/** @return iterable<string, array{string}> */
	public static function overridesThatReadTheStoredHost(): iterable {
		yield 'auto' => ['auto'];
		yield 'no' => ['no'];
	}

	/**
	 * occ stores the address as typed. Saving would write it in lower case,
	 * and it is still the one pads use, with its record under that spelling.
	 */
	#[DataProvider('overridesThatReadTheStoredHost')]
	public function testAStoredApiHostInOtherLettersIsTheSavedAddress(string $override): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')->willReturn('2.7.3');

		$line = $this->sessionCookieLine($etherpad, $override, knownRelease: '3.3.3', configuredApiHost: 'HTTPS://PAD-API.Example.test/');
		self::assertSame(HealthCheckItem::STATUS_WARNING, $line->status);
		self::assertStringContainsString('HttpOnly cookie for Etherpad 3.3.3 seen earlier', $line->detail);
	}

	/** @return iterable<string, array{string}> */
	public static function storedApiHostsOfAnotherRequest(): iterable {
		yield 'another path' => ['https://pad-api.example.test/other'];
		yield 'credentials' => ['https://user:secret@pad-api.example.test'];
	}

	/** The client sends the stored address as it is. */
	#[DataProvider('storedApiHostsOfAnotherRequest')]
	public function testAStoredApiHostOfAnotherRequestIsAnotherAddress(string $configuredApiHost): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')->willReturn('2.7.3');

		$line = $this->sessionCookieLine($etherpad, knownRelease: '3.3.3', configuredApiHost: $configuredApiHost);
		self::assertSame(HealthCheckItem::STATUS_OK, $line->status);
		self::assertStringContainsString('at this unsaved address', $line->label);
	}

	/** The other way round: an upgrade the open path has not seen yet. */
	public function testSessionCookieLineWarnsWhenTheServerCouldKeepTheCookieFromScripts(): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')->willReturn('3.3.3');

		$line = $this->sessionCookieLine($etherpad, knownRelease: '2.7.3');
		self::assertSame(HealthCheckItem::STATUS_WARNING, $line->status);
		self::assertStringContainsString('but pads may still get a script-readable cookie for Etherpad 2.7.3', $line->detail);
	}

	/** The admin test is as patient as the calls beside it. */
	public function testSessionCookieLineGivesThePadServerTheFullTimeout(): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->expects(self::once())
			->method('detectReleaseVersion')
			->with(self::anything(), EtherpadClient::REQUEST_TIMEOUT_SECONDS)
			->willReturn('3.3.3');

		self::assertSame(HealthCheckItem::STATUS_OK, $this->sessionCookieLine($etherpad, knownRelease: '3.3.3')->status);
	}

	/** The case with no other signal at all: /health unreachable. */
	public function testSessionCookieLineIsSkippedWhenTheReleaseCannotBeRead(): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')
			->willThrowException(new EtherpadClientException('Connection timed out'));

		// Not a warning: the cookie stays readable, which is what every
		// Etherpad before 3.0 needs anyway. A pad server without /health, or
		// a proxy that routes /api and not /health, works and merely misses
		// a hardening.
		$line = $this->sessionCookieLine($etherpad);
		self::assertSame(HealthCheckItem::STATUS_SKIPPED, $line->status);
		// Its own slot. Sharing a field with the API lines means losing to
		// them: the panel keeps the highest severity per field, and a
		// passing `api` outranks a skip — so on the very deployment this
		// branch describes, the line would render nowhere.
		self::assertSame('etherpad_session_cookie', $line->field);
	}

	/**
	 * Pads go by the release seen at the saved address while /health does
	 * not answer, as on the open path, and without a record of it the
	 * cookie stays readable. Of an address only typed into the form nothing
	 * is said about the cookie.
	 */
	public static function unreadReleasesAndWhatTheCookieGoesBy(): iterable {
		yield 'a 3.x seen at the saved address' => ['3.3.3', 'https://pad-api.example.test', 'The Etherpad release could not be read from /health, so the cookie is sent as for Etherpad 3.3.3 seen earlier.'];
		yield 'a 2.x seen at the saved address' => ['2.7.3', 'https://pad-api.example.test', 'The Etherpad release could not be read from /health, so the cookie is sent as for Etherpad 2.7.3 seen earlier.'];
		yield 'no record' => ['', 'https://pad-api.example.test', 'The Etherpad release could not be read from /health, so the cookie is left readable.'];
		yield 'an address only typed in, with a release on record' => ['3.3.3', 'https://old-api.example.test', 'This address did not report an Etherpad release.'];
		yield 'an address only typed in, with none on record' => ['', 'https://old-api.example.test', 'This address did not report an Etherpad release.'];
	}

	#[DataProvider('unreadReleasesAndWhatTheCookieGoesBy')]
	public function testAnUnreadReleaseSaysWhatTheCookieGoesBy(string $knownRelease, string $configuredApiHost, string $sentence): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')
			->willThrowException(new EtherpadClientException('Connection timed out'));

		$line = $this->sessionCookieLine($etherpad, knownRelease: $knownRelease, configuredApiHost: $configuredApiHost);
		self::assertSame(HealthCheckItem::STATUS_SKIPPED, $line->status);
		self::assertStringStartsWith($sentence . ' Connection timed out', $line->detail);
	}

	/**
	 * The answer also carries the release on record for the saved address,
	 * the one pads go by, whichever address the form tests.
	 */
	public function testTheAnswerCarriesTheReleaseOnRecord(): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')
			->willThrowException(new EtherpadClientException('Connection timed out'));

		foreach (['the saved address' => 'https://pad-api.example.test', 'an address only typed in' => 'https://old-api.example.test'] as $case => $configuredApiHost) {
			$result = $this->buildService($etherpad, $this->bindingCounts(), knownRelease: '3.3.3', configuredApiHost: $configuredApiHost)->check($this->settings());
			self::assertSame('3.3.3', $result->sessionCookieRelease, $case);
		}
	}

	private function settingsWithoutSeparateApiHost(): ValidatedAdminSettings {
		return new ValidatedAdminSettings(
			'https://pad.example.test',
			'',
			'.example.test',
			'ep-api-0123456789abcdef',
			'ep-api-0123456789abcdef',
			'1.3.0',
			120,
			true,
			true,
			'',
			'',
			true,
		);
	}

	/**
	 * Typing a new address and pressing Test is not a lockout. Pads are
	 * still going to the saved server, and comparing a probe of the typed
	 * address against what they are doing would read every planned
	 * migration as one.
	 */
	public function testSessionCookieLineDoesNotCallAnUnsavedAddressALockout(): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')->willReturn('2.7.3');

		// Saved: a different server, which is still an Etherpad 3 as far as
		// the open path is concerned.
		$line = $this->sessionCookieLine(
			$etherpad,
			knownRelease: '3.3.3',
			configuredApiHost: 'https://old-api.example.test',
		);

		self::assertSame(HealthCheckItem::STATUS_OK, $line->status);
		self::assertStringContainsString('2.7.3', $line->label);
		// The label, which is all the panel shows for a passing line.
		self::assertStringContainsString('Session cookie: Etherpad 2.7.3 at this unsaved address rules out HttpOnly', $line->label);

		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')->willReturn('3.3.3');
		$line = $this->sessionCookieLine($etherpad, knownRelease: '2.7.3', configuredApiHost: 'https://old-api.example.test');
		self::assertStringContainsString('at this unsaved address allows HttpOnly', $line->label);
	}

	/**
	 * Before the first save no address is in use. Testing the one typed is
	 * the first thing an admin does, and must not end the whole check.
	 */
	public function testSessionCookieLineBeforeTheFirstSave(): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')->willReturn('2.7.3');

		$line = $this->sessionCookieLine($etherpad, configuredApiHost: '');

		self::assertSame(HealthCheckItem::STATUS_OK, $line->status);
		self::assertStringContainsString('2.7.3', $line->label);
		self::assertStringContainsString('at this unsaved address', $line->label);
	}

	/**
	 * DNS, a TLS mismatch, a 404 from a proxy that does not route /health
	 * and proxy auth are four different fixes. A fixed sentence points at
	 * none of them, and the class already knows this vocabulary.
	 */
	public function testSessionCookieLineCarriesTheReasonTheProbeFailed(): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')
			->willThrowException(new EtherpadClientException('cURL error 6: Could not resolve host: pad.example.test'));

		$line = $this->sessionCookieLine($etherpad);
		self::assertSame(HealthCheckItem::STATUS_SKIPPED, $line->status);
		self::assertStringContainsString('Could not resolve host', $line->detail);
	}

	/** /health takes no key, so a 401 there does not get the rejected key's hint. */
	public function testSessionCookieLineNamesWhatSitsInFrontForARefusedProbe(): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')->willThrowException(new EtherpadClientException('HTTP error (401)'));

		$line = $this->sessionCookieLine($etherpad);
		self::assertStringContainsString('proxy or firewall', $line->detail);
		self::assertStringNotContainsString('rejected the API key', $line->detail);
	}

	/**
	 * `SameSite=None` is the one setting here that hands the cookie to other
	 * sites, and it works only where Nextcloud authenticates without a
	 * cookie. Whether that holds is not this app's to decide — but
	 * Nextcloud's own session cookie says which half of the question the
	 * admin is in, so it is reported rather than assumed.
	 */
	public function testSessionCookieLineWarnsWhenTheCookieIsSentToOtherSites(): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')->willReturn('2.7.3');

		$line = $this->sessionCookieLine($etherpad, sameSiteSetting: 'none');
		self::assertSame(HealthCheckItem::STATUS_WARNING, $line->status);
		self::assertStringContainsString('SameSite=None', $line->detail);
		self::assertStringContainsString('REMOTE_USER', $line->detail);
	}

	/**
	 * The panel shows a label only while the status is ok. Folding the note
	 * in makes the line a warning, so a passing line's text — the release,
	 * the cookie verdict — has to move into the detail or it is gone.
	 */
	public function testTheCrossSiteNoteKeepsWhatThePassingLineSaid(): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')->willReturn('3.3.3');

		$line = $this->sessionCookieLine($etherpad, knownRelease: '3.3.3', sameSiteSetting: 'none');
		self::assertSame(HealthCheckItem::STATUS_WARNING, $line->status);
		self::assertStringContainsString('3.3.3', $line->detail);
		self::assertStringContainsString('SameSite=None', $line->detail);
	}

	/** The runtime read, in both directions. */
	public function testTheCrossSiteNoteNamesWhatNextcloudDoesWithItsOwnCookie(): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')->willReturn('2.7.3');

		$named = $this->sessionCookieLine($etherpad, sameSiteSetting: 'none', nextcloudSameSite: 'lax');
		self::assertStringContainsString('SAML in environment mode. Nextcloud sends its own session cookie as Lax, so a cross-site frame is not logged in through it.', $named->detail);

		$silent = $this->sessionCookieLine($etherpad, sameSiteSetting: 'none', nextcloudSameSite: '');
		self::assertStringNotContainsString('sends its own session cookie', $silent->detail);
	}

	/** An origin outside `.example.test` while the cookie stays same-site. */
	public function testAnEmbedOriginOutsideTheCookieDomainIsNamed(): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')->willReturn('2.7.3');

		$line = $this->sessionCookieLine($etherpad, settings: $this->settings(trustedEmbedOrigins: 'https://partner.example.com'));
		self::assertSame(HealthCheckItem::STATUS_WARNING, $line->status);
		// The passing label ends as a sentence before the note follows it.
		self::assertStringContainsString('next opened for editing (Etherpad 2.7.3). Trusted embed origins outside the session cookie domain .example.test: https://partner.example.com.', $line->detail);
	}

	/** One the cookie already reaches is certainly fine and stays quiet. */
	public function testAnEmbedOriginInsideTheCookieDomainIsNotNamed(): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')->willReturn('2.7.3');

		$line = $this->sessionCookieLine($etherpad, settings: $this->settings(trustedEmbedOrigins: 'https://portal.example.test'));
		self::assertSame(HealthCheckItem::STATUS_OK, $line->status);
	}

	public static function cookieDomainsForTheEmbedNote(): iterable {
		yield 'a set domain wider than the derived one' => ['https://nc.team.example.test', 'https://pad.team.example.test', '.example.test', 'https://www.example.test', null];
		// The protected-pads line says the cookie never reaches Etherpad.
		yield 'host-only across two hosts' => ['https://cloud.example.test', 'https://pad.example.test', '', 'https://partner.example.com', null];
		// The field says .example.test, which would cover the origin; one
		// host for both makes the cookie host-only all the same.
		yield 'one host for both' => ['https://cloud.example.test', 'https://cloud.example.test', '.example.test', 'https://portal.example.test', 'Trusted embed origins not covered by the host-only session cookie: https://portal.example.test.'];
		yield 'one host for both, embedded from that host on another port' => ['https://cloud.example.test', 'https://cloud.example.test', '.example.test', 'https://cloud.example.test:8443', null];
	}

	/**
	 * The note reads the decided cookie domain, which can differ from the
	 * domain field and from one derived from the two hosts.
	 */
	#[DataProvider('cookieDomainsForTheEmbedNote')]
	public function testTheEmbedNoteReadsTheDecidedCookieDomain(string $nextcloudUrl, string $etherpadHost, string $cookieDomain, string $origin, ?string $named): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')->willReturn('2.7.3');

		$line = $this->sessionCookieLine(
			$etherpad,
			nextcloudUrl: $nextcloudUrl,
			settings: $this->settings($etherpadHost, cookieDomain: $cookieDomain, trustedEmbedOrigins: $origin, cookieDomainConfigured: true),
		);

		self::assertSame($named === null ? HealthCheckItem::STATUS_OK : HealthCheckItem::STATUS_WARNING, $line->status);
		if ($named !== null) {
			self::assertStringContainsString($named, $line->detail);
		}
	}

	/** A value that is neither lax nor none is said out loud, like its sibling. */
	public function testAnUnrecognisedSameSiteValueIsNamed(): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')->willReturn('2.7.3');

		$line = $this->sessionCookieLine($etherpad, unrecognisedSameSite: 'strict');
		self::assertSame(HealthCheckItem::STATUS_WARNING, $line->status);
		self::assertStringContainsString('strict', $line->detail);
	}

	/**
	 * There is one session-cookie slot. A note about how far the cookie
	 * travels must not push off the line saying that no protected pad opens
	 * at all — which is what `yes` below Etherpad 3.0 means.
	 */
	public function testTheCrossSiteNoteDoesNotHideALockout(): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')->willReturn('2.7.3');

		$line = $this->sessionCookieLine($etherpad, 'yes', sameSiteSetting: 'none');
		self::assertSame(HealthCheckItem::STATUS_WARNING, $line->status);
		// The lockout, still there.
		self::assertStringContainsString('HttpOnly is switched on by hand', $line->detail);
		self::assertStringContainsString('2.7.3', $line->detail);
		// And the note beside it, after the detail's own period.
		self::assertStringContainsString('in the browser and rules out HttpOnly. SameSite=None is set by hand', $line->detail);
	}

	/** Same for a value nobody meant: the ignored setting still gets named. */
	public function testTheCrossSiteNoteDoesNotHideAnUnrecognisedOverride(): void {
		$etherpad = $this->createMock(EtherpadClient::class);

		$line = $this->sessionCookieLine($etherpad, unrecognisedOverride: 'true', sameSiteSetting: 'none');
		self::assertStringContainsString('true', $line->detail);
		self::assertStringContainsString('SameSite=None', $line->detail);
	}

	/**
	 * The dangerous half of the override shouts, and says what the server
	 * actually is so somebody who reached for it during an outage can see
	 * whether they may put it back.
	 */
	public function testSessionCookieLineWarnsWhenHttpOnlyIsForcedOn(): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')->willReturn('2.7.3');

		$line = $this->sessionCookieLine($etherpad, 'yes');
		self::assertSame(HealthCheckItem::STATUS_WARNING, $line->status);
		self::assertStringContainsString('by hand', $line->detail);
		self::assertStringContainsString('This address reports Etherpad 2.7.3, which reads the session in the browser and rules out HttpOnly.', $line->detail);

		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')->willReturn('3.3.3');
		$line = $this->sessionCookieLine($etherpad, 'yes');
		self::assertSame(HealthCheckItem::STATUS_WARNING, $line->status);
		self::assertStringContainsString('This address reports Etherpad 3.3.3, which reads the session server-side and allows HttpOnly.', $line->detail);


		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')->willThrowException(new \RuntimeException('no answer'));
		$line = $this->sessionCookieLine($etherpad, 'yes');
		self::assertSame(HealthCheckItem::STATUS_WARNING, $line->status);
		self::assertStringContainsString('no protected pad will open for editing. This address did not report an Etherpad release.', $line->detail);
	}

	/**
	 * The safe half does not. It gives up a hardening and is what this app
	 * did before any of this — warning on it teaches an admin to ignore the
	 * line that would have told them about the other one.
	 */
	public function testSessionCookieLineDoesNotWarnWhenHttpOnlyIsForcedOff(): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')->willReturn('3.3.3');

		$line = $this->sessionCookieLine($etherpad, 'no');
		self::assertSame(HealthCheckItem::STATUS_OK, $line->status);
		// The label, which is all the panel shows for a passing line: whether
		// the override may go.
		self::assertSame('Session cookie readable by scripts (set by hand; Etherpad 3.3.3 allows HttpOnly)', $line->label);

		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')->willReturn('2.7.3');
		$line = $this->sessionCookieLine($etherpad, 'no');
		self::assertSame('Session cookie readable by scripts (set by hand; Etherpad 2.7.3 rules out HttpOnly)', $line->label);
	}

	/**
	 * What auto would go by is the release seen at the saved address, as on
	 * the open path; a record of the saved address says nothing about one
	 * only typed into the form.
	 */
	public static function forcedOffWithTheReleaseUnread(): iterable {
		yield 'a 3.x seen at the saved address' => ['3.3.3', 'https://pad-api.example.test', 'Session cookie readable by scripts (set by hand; Etherpad release unknown, auto would go by Etherpad 3.3.3 seen earlier)'];
		yield 'a 2.x seen at the saved address' => ['2.7.3', 'https://pad-api.example.test', 'Session cookie readable by scripts (set by hand; Etherpad release unknown, auto would go by Etherpad 2.7.3 seen earlier)'];
		yield 'no record' => ['', 'https://pad-api.example.test', 'Session cookie readable by scripts (set by hand; Etherpad release unknown)'];
		yield 'an unsaved address' => ['3.3.3', 'https://old-api.example.test', 'Session cookie readable by scripts (set by hand; Etherpad release unknown)'];
	}

	#[DataProvider('forcedOffWithTheReleaseUnread')]
	public function testForcedOffWithTheReleaseUnreadNamesWhatAutoWouldGoBy(string $knownRelease, string $configuredApiHost, string $label): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')->willThrowException(new \RuntimeException('no answer'));

		$line = $this->sessionCookieLine($etherpad, 'no', knownRelease: $knownRelease, configuredApiHost: $configuredApiHost);
		self::assertSame([HealthCheckItem::STATUS_OK, $label], [$line->status, $line->label]);
	}

	/**
	 * `--value=true`, `--value=1`, `--value=off`: the words an admin reaches
	 * for while pads are down. All of them silently mean auto, and the line
	 * would otherwise confirm the automatic behaviour as fine.
	 */
	public function testSessionCookieLineNamesAnUnrecognisedOverride(): void {
		$etherpad = $this->createMock(EtherpadClient::class);

		$line = $this->sessionCookieLine($etherpad, unrecognisedOverride: 'true');
		self::assertSame(HealthCheckItem::STATUS_WARNING, $line->status);
		self::assertStringContainsString('true', $line->detail);
	}

	/** An earlier 3.x on record, a 2.x reported now: auto could lock this 2.x out. */
	public function testForcedOffWarnsWhileAutoCouldGoByAnEarlierRelease(): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')->willReturn('2.7.3');

		$line = $this->sessionCookieLine($etherpad, 'no', knownRelease: '3.3.3');
		self::assertSame(HealthCheckItem::STATUS_WARNING, $line->status);
		self::assertSame('Keep etherpad_http_only_session_cookie=no for now: on auto, pads could get an HttpOnly cookie for Etherpad 3.3.3 seen earlier, though this address reports Etherpad 2.7.3, and then protected pads would not open for editing until the app reads the release again.', $line->detail);
	}

	public static function forcedOffWithNothingAutoWouldGetWrong(): iterable {
		yield 'both allow HttpOnly' => ['3.3.3', '3.3.3', 'https://pad-api.example.test'];
		yield 'only the address allows it' => ['2.7.3', '3.3.3', 'https://pad-api.example.test'];
		yield 'no record' => ['', '2.7.3', 'https://pad-api.example.test'];
		// The record is about the saved address, not the one in the form.
		yield 'an unsaved address' => ['3.3.3', '2.7.3', 'https://old-api.example.test'];
		yield 'a release the address does not report' => ['3.3.3', '', 'https://pad-api.example.test'];
	}

	#[DataProvider('forcedOffWithNothingAutoWouldGetWrong')]
	public function testForcedOffStaysQuietWhenAutoCouldNotLockPadsOut(string $knownRelease, string $release, string $configuredApiHost): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		if ($release === '') {
			$etherpad->method('detectReleaseVersion')->willThrowException(new \RuntimeException('no answer'));
		} else {
			$etherpad->method('detectReleaseVersion')->willReturn($release);
		}

		$line = $this->sessionCookieLine($etherpad, 'no', knownRelease: $knownRelease, configuredApiHost: $configuredApiHost);
		self::assertSame(HealthCheckItem::STATUS_OK, $line->status);
		self::assertStringStartsWith('Session cookie readable by scripts (set by hand;', $line->label);
	}

	public static function plainHttpAddresses(): iterable {
		yield 'an address on the LAN' => ['http://192.168.1.10'];
		yield 'a host with a path' => ['http://cloud.example.org/nextcloud'];
		// Names outside localhost resolve wherever DNS says, however they look.
		yield 'a loopback address as a label' => ['http://127.0.0.1.nip.io'];
		yield 'localhost as a label' => ['http://localhost.example.org'];
		yield 'a name ending in localhost' => ['http://mylocalhost'];
	}

	/** The release is not probed: nothing it says helps while the cookie is refused. */
	#[DataProvider('plainHttpAddresses')]
	public function testPlainHttpWarnsThatBrowsersRefuseTheCookie(string $nextcloudUrl): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->expects(self::never())->method('detectReleaseVersion');

		$line = $this->sessionCookieLine($etherpad, nextcloudUrl: $nextcloudUrl);
		self::assertSame(HealthCheckItem::STATUS_WARNING, $line->status);
		self::assertSame('Nextcloud reports its address as ' . $nextcloudUrl . '. Over plain HTTP, browsers refuse the Secure session cookie and protected pads will not open for editing. Serve Nextcloud over HTTPS; if an HTTPS proxy already does, set overwriteprotocol to https.', $line->detail);
	}

	public static function addressesSomeBrowserTakesTheCookieFrom(): iterable {
		yield 'localhost with a port' => ['http://localhost:8080'];
		yield 'localhost in capitals' => ['http://LocalHost'];
		yield 'IPv4 loopback' => ['http://127.0.0.1'];
		yield 'another IPv4 loopback address' => ['http://127.0.0.2:8080'];
		yield 'IPv6 loopback' => ['http://[::1]'];
		yield 'IPv6 loopback in full' => ['http://[0:0:0:0:0:0:0:1]'];
		yield 'a name under localhost' => ['http://cloud.localhost'];
		yield 'HTTPS' => ['https://192.168.1.10'];
	}

	#[DataProvider('addressesSomeBrowserTakesTheCookieFrom')]
	public function testPlainHttpIsNotNamedWhereSomeBrowserKeepsTheCookie(string $nextcloudUrl): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')->willReturn('2.7.3');

		$line = $this->sessionCookieLine($etherpad, knownRelease: '2.7.3', nextcloudUrl: $nextcloudUrl);
		self::assertSame(HealthCheckItem::STATUS_OK, $line->status);
		self::assertSame('Session cookie readable by scripts (Etherpad 2.7.3)', $line->label);
	}

	public function testPlainHttpIsNotNamedWhileProtectedPadsAreOff(): void {
		$etherpad = $this->createMock(EtherpadClient::class);

		$line = $this->sessionCookieLine($etherpad, nextcloudUrl: 'http://192.168.1.10', settings: $this->settings(enableProtectedPads: false));
		self::assertSame(HealthCheckItem::STATUS_SKIPPED, $line->status);
	}

	/** It comes first: the lockout, a forced HttpOnly and the embed note are all moot. */
	public function testPlainHttpOutranksTheRestOfTheLine(): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('detectReleaseVersion')->willReturn('2.7.3');
		$http = 'Nextcloud reports its address as http://cloud.example.test. Over plain HTTP,';

		$lockout = $this->sessionCookieLine($etherpad, knownRelease: '3.3.3', nextcloudUrl: 'http://cloud.example.test');
		self::assertStringStartsWith($http, $lockout->detail);

		$forced = $this->sessionCookieLine($etherpad, 'yes', nextcloudUrl: 'http://cloud.example.test');
		self::assertStringStartsWith($http, $forced->detail);

		$embedded = $this->sessionCookieLine(
			$etherpad,
			knownRelease: '2.7.3',
			nextcloudUrl: 'http://cloud.example.test',
			settings: $this->settings(trustedEmbedOrigins: 'https://partner.example.com'),
		);
		self::assertStringStartsWith($http, $embedded->detail);
		self::assertStringNotContainsString('Trusted embed origins', $embedded->detail);
	}

	/**
	 * The base URL row does real I/O, so every case here stubs it. Its own
	 * behaviour is covered in BaseUrlReachabilityCheckTest.
	 */
	private function baseUrlCheck(string $warning = ''): BaseUrlReachabilityCheck {
		$check = $this->createMock(BaseUrlReachabilityCheck::class);
		$check->method('check')->willReturnCallback(static fn (string $baseUrl): HealthCheckItem => $warning === ''
			? new HealthCheckItem('base_url', HealthCheckItem::STATUS_OK, 'Etherpad base URL reachable', $baseUrl, 'etherpad_host')
			: new HealthCheckItem('base_url', HealthCheckItem::STATUS_WARNING, 'Etherpad base URL reachable', $warning, 'etherpad_host'));
		return $check;
	}

	public function testCheckReturnsHealthCheckResult(): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->expects($this->once())
			->method('assertApiKeyAccepted')
			->with('https://pad-api.example.test', new ApiKey('ep-api-0123456789abcdef'), '1.3.0');
		$result = ($this->buildService($etherpad, $this->bindingCounts(3)))->check($this->settings());

		$this->assertSame(3, $result->pendingDeleteCount);
		$this->assertSame('https://pad-api.example.test/api/1.3.0/checkToken', $result->target);
	}


	public function testCheckRoundsLatencyMilliseconds(): void {
		$etherpad = $this->createMock(EtherpadClient::class);

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('getBaseUrl')->willReturn('https://cloud.example.test');
		$service = new EtherpadHealthCheckService(
			$etherpad,
			$this->bindingCounts(),
			$this->buildL10n(),
			new CookieDomainPolicy(),
			$this->baseUrlCheck(),
			$urlGenerator,
			$this->createMock(\OCA\EtherpadNextcloud\Service\EtherpadReleasePolicy::class),
			$this->createMock(\OCA\EtherpadNextcloud\Service\PadSessionService::class),
			new TrustedEmbedOriginsNormalizer($this->buildL10n()),
			new ScriptedClock([100.0000, 100.1246]),
		);

		$result = $service->check($this->settings());

		$this->assertSame(125, $result->latencyMs);
	}

	/**
	 * A transport failure can carry a long tail of internal hostnames and
	 * addresses. The admin needs the actionable part, not all of it — but the
	 * classification has to see the whole thing, or a keyword behind the cut
	 * would take the hint and the field with it.
	 */
	public function testLongFailuresAreShortenedWithoutLosingTheClassification(): void {
		$tail = str_repeat('internal-host.example.invalid ', 20);
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('assertApiKeyAccepted')->willThrowException(
			new EtherpadClientException('Etherpad transport error: ' . $tail . 'Connection refused')
		);

		try {
			$this->buildService($etherpad, $this->bindingCounts())->check($this->settings());
			$this->fail('Expected health check exception.');
		} catch (AdminHealthCheckException $e) {
			$this->assertStringContainsString('…', $e->getMessage());
			$this->assertLessThan(strlen($tail), strlen($e->getMessage()));
			// Classified from the full text, so hint and field survive.
			$this->assertStringContainsString('Etherpad does not appear to be running', $e->getMessage());
			$this->assertSame('etherpad_api_host', $e->getField());
		}
	}

	/** @return iterable<string,array{0:EtherpadClientException,1:string,2:string,3:string}> */
	public static function failureCaseProvider(): iterable {
		yield 'code 4 under a 200' => [
			new EtherpadKeyRejectedException('Etherpad API error (checkToken): no or wrong API Key'),
			'authenticationMethod',
			'etherpad_api_key',
			'api_key_rejected',
		];
		yield 'code 4 under a 401, as the client wraps it' => [
			new EtherpadKeyRejectedException('Etherpad API request failed: checkToken', 0, new EtherpadKeyRejectedException('Etherpad API HTTP error (401)')),
			'APIKEY.txt',
			'etherpad_api_key',
			'api_key_rejected',
		];
		yield 'dns failure' => [
			new EtherpadClientException('Etherpad transport error: php_network_getaddresses: getaddrinfo for pad.example failed'),
			'did not resolve',
			'etherpad_api_host',
			'dns',
		];
		yield 'connection refused' => [
			new EtherpadClientException('Etherpad transport error: Connection refused'),
			'Etherpad does not appear to be running',
			'etherpad_api_host',
			'connection_refused',
		];
		yield 'timeout' => [
			new EtherpadClientException('Etherpad transport error: stream_socket_client(): timed out'),
			'Connection timed out',
			'etherpad_api_host',
			'timeout',
		];
		// A transport failure none of the above names.
		yield 'other transport failure' => [
			new EtherpadClientException('Etherpad transport error: cURL error 56: Recv failure: Connection reset by peer'),
			'Could not reach Etherpad',
			'etherpad_api_host',
			'transport',
		];
		yield 'tls handshake' => [
			new EtherpadClientException('Etherpad transport error: SSL operation failed with code 1. OpenSSL Error'),
			'TLS handshake failed',
			'etherpad_api_host',
			'tls',
		];
		// Not in Etherpad's own words: a proxy may have sent it, or put its
		// own page in place of Etherpad's answer to the key.
		yield 'http 401 without code 4' => [
			new EtherpadClientException('Etherpad API HTTP error (401)'),
			'proxy or firewall',
			'',
			'denied_in_front',
		];
		yield 'http 403 without code 4, as the client wraps it' => [
			new EtherpadClientException('Etherpad API request failed: checkToken', 0, new EtherpadClientException('Etherpad API HTTP error (403)')),
			'proxy or firewall',
			'',
			'denied_in_front',
		];
		yield 'http 407, a proxy that wants its own credentials' => [
			new EtherpadClientException('Etherpad API HTTP error (407)'),
			'proxy or firewall',
			'',
			'denied_in_front',
		];
		yield 'http 404' => [
			new EtherpadClientException('Etherpad API HTTP error (404)'),
			'API endpoint not found',
			'etherpad_api_host',
			'api_not_found',
		];
		// Neither says which input is wrong: no field to mark.
		yield 'http 502' => [
			new EtherpadClientException('Etherpad API HTTP error (502)'),
			'server error',
			'',
			'server_error',
		];
		yield 'invalid json' => [
			new EtherpadClientException('Invalid JSON response from Etherpad API.'),
			'non-JSON',
			'',
			'invalid_json',
		];
		// No advice to give, but still about the key: the field must survive.
		yield 'other api key trouble' => [
			new EtherpadClientException('Etherpad API request failed: API key file could not be read'),
			'',
			'etherpad_api_key',
			'api_key_other',
		];
		yield 'unrecognised' => [
			new EtherpadClientException('Etherpad API request failed: something new upstream'),
			'',
			'',
			'unknown',
		];
	}

	/**
	 * The reason alone cannot separate two failures the matcher does not
	 * recognise, so the cause carries the wording - untranslated, and with
	 * the one secret in scope taken out of it.
	 */
	public function testUnknownFailuresCarryDistinguishableCauses(): void {
		$causes = [];
		foreach (['something new upstream', 'something else entirely'] as $message) {
			$etherpad = $this->createMock(EtherpadClient::class);
			$etherpad->method('assertApiKeyAccepted')
				->willThrowException(new EtherpadClientException('Etherpad API request failed: ' . $message));
			try {
				$this->buildService($etherpad, $this->bindingCounts())
					->check($this->settings());
				$this->fail('Expected health check exception.');
			} catch (AdminHealthCheckException $e) {
				$this->assertSame('unknown', $e->getReason());
				$causes[] = $e->getCause();
			}
		}

		$this->assertNotSame($causes[0], $causes[1]);
		$this->assertStringContainsString('something new upstream', $causes[0]);
	}

	/**
	 * Redaction has to happen before the text is cut: a key that straddles
	 * the cut is no longer there to be matched, and its prefix travels on.
	 */
	public function testAShortApiKeyIsRedactedToo(): void {
		// The validator accepts any non-empty key, so a short one is a real
		// configuration - and just as much a credential as a long one.
		$secret = 'k7xq2pd';
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('assertApiKeyAccepted')->willThrowException(
			new EtherpadClientException('Etherpad transport error: rejected apikey=' . $secret),
		);

		try {
			$this->buildService($etherpad, $this->bindingCounts())
				->check($this->settings('https://pad.example.test', true, '.example.test', $secret));
			$this->fail('Expected health check exception.');
		} catch (AdminHealthCheckException $e) {
			$this->assertStringNotContainsString($secret, $e->getCause());
		}
	}

	public function testAKeyStraddlingTheLengthCutIsStillRedacted(): void {
		$secret = 'abcdefghijklmnopqrstuvwxyz0123';
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('assertApiKeyAccepted')->willThrowException(
			new EtherpadClientException(str_repeat('x', 145) . ' apikey=' . $secret . ' tail'),
		);

		try {
			$this->buildService($etherpad, $this->bindingCounts())
				->check($this->settings('https://pad.example.test', true, '.example.test', $secret));
			$this->fail('Expected health check exception.');
		} catch (AdminHealthCheckException $e) {
			// A prefix, not the whole value: the cut is what makes the whole
			// value absent, so looking for it would pass against the defect.
			$this->assertStringNotContainsString(substr($secret, 0, 6), $e->getCause());
			$this->assertStringNotContainsString(substr($secret, 0, 6), $e->getMessage());
		}
	}

	public function testTheCauseDoesNotCarryTheApiKey(): void {
		$secret = 'super-secret-etherpad-key-987';
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('assertApiKeyAccepted')->willThrowException(
			new EtherpadClientException('Etherpad transport error: rejected apikey=' . $secret),
		);

		try {
			$this->buildService($etherpad, $this->bindingCounts())
				->check($this->settings('https://pad.example.test', true, '.example.test', $secret));
			$this->fail('Expected health check exception.');
		} catch (AdminHealthCheckException $e) {
			$this->assertStringNotContainsString($secret, $e->getCause());
			$this->assertStringContainsString('***', $e->getCause());
		}
	}

	/**
	 * Hint, field and reason come from one classification, so they are
	 * asserted from one table — separate matchers over the same strings could
	 * hand out a correct hint with the wrong field or reason.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('failureCaseProvider')]
	public function testCheckClassifiesAFailureOnce(EtherpadClientException $failure, string $expectedHintFragment, string $expectedField, string $expectedReason): void {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('assertApiKeyAccepted')->willThrowException($failure);

		try {
			$this->buildService($etherpad, $this->bindingCounts())->check($this->settings());
			$this->fail('Expected health check exception.');
		} catch (AdminHealthCheckException $e) {
			$this->assertStringContainsString($failure->getMessage(), $e->getMessage());
			if ($expectedHintFragment === '') {
				$this->assertStringNotContainsString('Hint:', $e->getMessage());
			} else {
				$this->assertStringContainsString($expectedHintFragment, $e->getMessage());
			}
			$this->assertSame($expectedField, $e->getField());
			// The reason is what the log gets, and the only machine-readable
			// record of why: a thrower that drops it would leave no trace.
			$this->assertSame($expectedReason, $e->getReason());
		}
	}

	public function testCheckMatchesHintAgainstWrappedPreviousException(): void {
		// EtherpadClient::apiCall wraps transport-level failures as
		// 'Etherpad API request failed: <method>' with the real cause as
		// previous. The hint matcher must read through the chain.
		$inner = new EtherpadClientException('Etherpad transport error: php_network_getaddresses: getaddrinfo for pad.does-not-exist.invalid failed');
		$wrapped = new EtherpadClientException('Etherpad API request failed: checkToken', 0, $inner);

		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('assertApiKeyAccepted')->willThrowException($wrapped);

		try {
			($this->buildService($etherpad, $this->bindingCounts()))
				->check($this->settings());
			$this->fail('Expected health check exception.');
		} catch (AdminHealthCheckException $e) {
			$this->assertStringContainsString('Etherpad API request failed: checkToken', $e->getMessage());
			$this->assertStringContainsString('getaddrinfo', $e->getMessage());
			$this->assertStringContainsString('did not resolve', $e->getMessage());
		}
	}


	private function settings(
		string $etherpadHost = 'https://pad.example.test',
		bool $enableProtectedPads = true,
		string $cookieDomain = '.example.test',
		string $apiKey = 'ep-api-0123456789abcdef',
		string $trustedEmbedOrigins = '',
		bool $cookieDomainConfigured = false,
		bool $allowExternalPads = true,
		string $externalPadAllowlist = 'pads.example.org',
	): ValidatedAdminSettings {
		return new ValidatedAdminSettings(
			$etherpadHost,
			'https://pad-api.example.test',
			$cookieDomain,
			$apiKey,
			$apiKey,
			'1.3.0',
			120,
			true,
			$allowExternalPads,
			$externalPadAllowlist,
			$trustedEmbedOrigins,
			$enableProtectedPads,
			cookieDomainConfigured: $cookieDomainConfigured,
		);
	}

	private function bindingCounts(int $pendingDeletes = 0): BindingService {
		$bindings = $this->createMock(BindingService::class);
		$bindings->method('countPendingDeletes')->willReturn($pendingDeletes);
		return $bindings;
	}

	private function buildL10n(): IL10N {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static function (string $text, array $parameters = []): string {
				foreach ($parameters as $key => $value) {
					$text = str_replace('{' . $key . '}', (string)$value, $text);
				}
				return $text;
			}
		);
		return $l10n;
	}
}
