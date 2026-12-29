<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Copyright (c) 2026 Jacob Bühler
 */

namespace OCA\EtherpadNextcloud\Service;

use OCA\EtherpadNextcloud\Exception\AdminHealthCheckException;
use OCA\EtherpadNextcloud\Exception\EtherpadClientException;
use OCA\EtherpadNextcloud\Exception\EtherpadKeyRejectedException;
use OCA\EtherpadNextcloud\Util\DiagnosticText;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use OCP\IURLGenerator;

class EtherpadHealthCheckService {
	private const REASON_API_KEY_REJECTED = 'api_key_rejected';
	private const REASON_DENIED_IN_FRONT = 'denied_in_front';
	private const REASON_API_NOT_FOUND = 'api_not_found';
	private const REASON_SERVER_ERROR = 'server_error';
	private const REASON_DNS = 'dns';
	private const REASON_CONNECTION_REFUSED = 'connection_refused';
	private const REASON_TIMEOUT = 'timeout';
	private const REASON_TLS = 'tls';
	private const REASON_TRANSPORT = 'transport';
	private const REASON_INVALID_JSON = 'invalid_json';
	private const REASON_API_KEY_OTHER = 'api_key_other';
	/**
	 * Named rather than empty: the reason is the only machine-readable
	 * record of a failure, and '' is what a thrower that passed none
	 * would log.
	 */
	private const REASON_UNKNOWN = 'unknown';

	public function __construct(
		private EtherpadClient $etherpadClient,
		private BindingService $bindingService,
		private IL10N $l10n,
		private CookieDomainPolicy $cookieDomainPolicy,
		private BaseUrlReachabilityCheck $baseUrlCheck,
		private IURLGenerator $urlGenerator,
		private EtherpadReleasePolicy $releasePolicy,
		private PadSessionService $padSessionService,
		private TrustedEmbedOriginsNormalizer $trustedEmbedOriginsNormalizer,
		private ITimeFactory $timeFactory,
	) {
	}

	public function check(ValidatedAdminSettings $settings): HealthCheckResult {
		$startedAt = $this->nowSeconds();
		try {
			$this->etherpadClient->assertApiKeyAccepted(
				$settings->effectiveApiHost(),
				$settings->effectiveApiKey(),
				$settings->etherpadApiVersion,
			);
		} catch (EtherpadClientException $e) {
			// EtherpadClient::apiCall wraps low-level transport failures in
			// a generic 'Etherpad API request failed: <method>' exception
			// with the real cause stored as previous. We surface both so
			// the user sees the actionable detail and the hint matcher has
			// the inner text to work with.
			$detail = $e->getMessage();
			$previous = $e->getPrevious();
			if ($previous instanceof \Throwable && $previous->getMessage() !== '') {
				$detail .= ' (' . $previous->getMessage() . ')';
			}
			// Classify on the full text: a keyword can sit behind the cut, and
			// losing it would drop both the hint and the field. Only what the
			// admin reads is shortened — a transport failure can carry a long
			// tail of internal hostnames and addresses.
			$reason = $this->classifyFailure($e, $detail);
			// Redacted before it is cut, or a key straddling the cut survives
			// as a prefix, and before the hint is appended, which is
			// translated and would make the log follow the admin's language.
			$detail = DiagnosticText::withoutSecret($detail, $settings->effectiveApiKey()->reveal());
			$detail = DiagnosticText::shorten($detail);
			$cause = $detail;
			$hint = $this->hintForReason($reason);
			if ($hint !== '') {
				$detail .= ' ' . $hint;
			}
			// Filled after translating: IL10N fills parameters with vsprintf(),
			// which knows no {name}.
			// TRANSLATORS: {detail} is the technical error message, sometimes
			// followed by a translated hint.
			$template = $this->l10n->t('Etherpad connection test failed: {detail}');
			throw new AdminHealthCheckException(
				str_replace('{detail}', $detail, $template),
				0,
				$e,
				$this->fieldForReason($reason, $settings),
				$reason,
				$cause,
			);
		}

		// The submitted settings, not the stored ones: the health check tests
		// the form as it stands, so a toggle the admin just flipped has to
		// count before it is saved.
		$nextcloudUrl = $this->urlGenerator->getBaseUrl();
		$cookieDomain = $settings->enableProtectedPads
			? $this->cookieDomainPolicy->decide(
				$nextcloudUrl,
				$settings->etherpadHost,
				$this->cookieDomainPolicy->storedValue($settings->etherpadCookieDomain, $settings->cookieDomainConfigured),
			)
			: null;

		$latencyMs = (int)round(($this->nowSeconds() - $startedAt) * 1000.0);
		$target = EtherpadClient::buildApiUrl(
			$settings->effectiveApiHost(),
			$settings->etherpadApiVersion,
			EtherpadClient::API_KEY_PROBE_METHOD,
		);

		// Read once, so the line and `session_cookie_release` cannot name two
		// releases when the record turns stale in between.
		$savedRelease = $this->releasePolicy->knownRelease();

		// Each part gets its own line, tied to the field it came from. The
		// protected-pads line is added by the caller from $cookieDomain, so the
		// summary and the payload cannot disagree about it. A single
		// verdict hid the fact that only the API host is contacted, so a typo in
		// the base URL — which every pad link in the browser uses — still read
		// as a clean pass.
		$checks = [
			new HealthCheckItem(
				'api',
				HealthCheckItem::STATUS_OK,
				$this->l10n->t('Etherpad API reachable'),
				field: $this->apiField($settings),
			),
			new HealthCheckItem(
				'api_key',
				HealthCheckItem::STATUS_OK,
				$this->l10n->t('API key accepted'),
				field: 'etherpad_api_key',
			),
			$this->withSameOriginNote($this->baseUrlCheck->check($settings->etherpadHost), $settings->etherpadHost, $nextcloudUrl),
			$this->sessionCookieCheck($settings, $cookieDomain, $nextcloudUrl, $savedRelease),
			...$this->externalPadsCheck($settings),
		];

		return new HealthCheckResult(
			$settings->etherpadHost,
			$settings->effectiveApiHost(),
			$settings->etherpadApiVersion,
			$latencyMs,
			$target,
			$this->bindingService->countPendingDeletes(),
			$savedRelease,
			$cookieDomain,
			$checks,
		);
	}

	/**
	 * Warns when Etherpad has Nextcloud's own origin, where a script in
	 * Etherpad has the access of the user logged in to Nextcloud. Added to
	 * the base URL's line, as the settings page shows one line per field.
	 */
	private function withSameOriginNote(HealthCheckItem $item, string $etherpadUrl, string $nextcloudUrl): HealthCheckItem {
		$origin = $this->etherpadClient->normalizeOrigin($etherpadUrl);
		if ($origin !== $this->etherpadClient->normalizeOrigin($nextcloudUrl)) {
			return $item;
		}
		$note = $this->fill(
			// TRANSLATORS: {origin} is the address both share, such as
			// https://cloud.example.org. A shared parent domain is, for
			// example, example.org for cloud.example.org and
			// pad.example.org.
			$this->l10n->t('Nextcloud and Etherpad both run on {origin}, so a malicious script in Etherpad could act as the logged-in Nextcloud user. Give Etherpad its own hostname under a shared parent domain.'),
			['origin' => $origin],
		);
		return new HealthCheckItem(
			$item->id,
			HealthCheckItem::STATUS_WARNING,
			$item->label,
			($item->status === HealthCheckItem::STATUS_OK ? $item->label . '.' : $item->detail) . ' ' . $note,
			$item->field,
		);
	}

	/**
	 * External pads with an empty allowlist are fetched from any public
	 * HTTPS host (ExternalPadExportFetcher). A warning says so when the
	 * tested values allow external pads and leave the list empty; there is
	 * no line otherwise.
	 *
	 * @return list<HealthCheckItem>
	 */
	private function externalPadsCheck(ValidatedAdminSettings $settings): array {
		if (!$settings->allowExternalPads || trim($settings->externalPadAllowlist) !== '') {
			return [];
		}
		return [new HealthCheckItem(
			'external_pads',
			HealthCheckItem::STATUS_WARNING,
			$this->l10n->t('All public HTTPS hosts trusted for external pads'),
			// TRANSLATORS: A line of the connection test, at the allowlist of
			// external pads, worded as the field and its hint are. External
			// pads are pads on Etherpad servers other than this Nextcloud's own.
			$this->l10n->t('The external Etherpad host allowlist is empty, so all public HTTPS hosts are trusted. Add trusted Etherpad hostnames or HTTPS origins.'),
			field: 'external_pad_allowlist',
		)];
	}

	/**
	 * What the Etherpad session cookie will look like, and why — the one
	 * place an admin can see it. When the detection is wrong the symptom is
	 * that no protected pad opens and nothing else says why.
	 *
	 * Reads the answer the open path is using and probes the submitted host
	 * separately: those two disagreeing *is* the lockout.
	 *
	 * Read, never resolved. Resolving would refresh an expired cache, which
	 * probes the stored host and writes — so testing an unsaved form would
	 * teach the open path something, and park real opens in the failure
	 * backoff because somebody pressed a button.
	 *
	 * Everything lands on `etherpad_session_cookie`: the panel keeps the
	 * highest severity per field, so sharing one with the API lines means
	 * losing to them.
	 */
	private function sessionCookieCheck(ValidatedAdminSettings $settings, ?CookieDomainDecision $cookieDomain, string $nextcloudUrl, string $savedRelease): HealthCheckItem {
		// check() decides the cookie domain exactly when protected pads are on.
		if ($cookieDomain === null) {
			return $this->sessionCookieItem(
				HealthCheckItem::STATUS_SKIPPED,
				$this->l10n->t('Session cookie: not checked, protected pads are off'),
			);
		}

		// Nothing else on the line matters while no browser keeps the cookie.
		if ($this->refusesSecureCookie($nextcloudUrl, $cookieDomain->nextcloudHost)) {
			return $this->sessionCookieItem(
				HealthCheckItem::STATUS_WARNING,
				detail: $this->fill(
					// TRANSLATORS: {url} is the address Nextcloud reports for
					// itself, such as http://cloud.example.org. Secure is the
					// name of a cookie attribute; keep it. Keep overwriteprotocol
					// and https as they are: a Nextcloud setting and its value.
					// Opening for editing is the open that needs an Etherpad
					// session; readers still see the pad.
					$this->l10n->t('Nextcloud reports its address as {url}. Over plain HTTP, browsers refuse the Secure session cookie and protected pads will not open for editing. Serve Nextcloud over HTTPS; if an HTTPS proxy already does, set overwriteprotocol to https.'),
					['url' => $nextcloudUrl],
				),
			);
		}

		return $this->withCrossSiteNote(
			$this->sessionCookieDiagnosis($settings, $savedRelease),
			$this->crossSiteNote($settings, $cookieDomain),
		);
	}

	/**
	 * Whether every browser refuses a Secure cookie from this address: plain
	 * HTTP off loopback. On loopback some accept one.
	 */
	private function refusesSecureCookie(string $nextcloudUrl, string $nextcloudHost): bool {
		if (parse_url($nextcloudUrl, PHP_URL_SCHEME) !== 'http') {
			return false;
		}

		return !($nextcloudHost === 'localhost'
			|| str_ends_with($nextcloudHost, '.localhost')
			|| (str_starts_with($nextcloudHost, '127.') && filter_var($nextcloudHost, FILTER_VALIDATE_IP) !== false)
			|| inet_pton($nextcloudHost) === inet_pton('::1'));
	}

	/** @param string $savedRelease the release seen earlier at the saved address, or '' */
	private function sessionCookieDiagnosis(ValidatedAdminSettings $settings, string $savedRelease): HealthCheckItem {
		$unrecognised = $this->releasePolicy->unrecognisedOverride();
		if ($unrecognised !== '') {
			return $this->sessionCookieItem(
				HealthCheckItem::STATUS_WARNING,
				detail: $this->fill(
					// TRANSLATORS: {value} is what the app setting
					// etherpad_http_only_session_cookie holds. Keep auto, yes
					// and no in English: they are the values it takes. The
					// release is the Etherpad version, which then decides how
					// the cookie is sent.
					$this->l10n->t('"{value}" is not one of auto, yes or no, so it is being ignored and the release decides. Set one of those three, or remove the setting.'),
					['value' => $unrecognised],
				),
			);
		}

		try {
			// The full timeout, not the open path's three seconds: a slow
			// but healthy pad server is not a misconfiguration.
			$release = $this->etherpadClient->detectReleaseVersion(
				$settings->effectiveApiHost(),
				EtherpadClient::REQUEST_TIMEOUT_SECONDS,
			);
			$probeError = null;
		} catch (\Throwable $e) {
			$release = '';
			$probeError = $e;
		}

		// The stored host is the one the open path resolves. Comparing a
		// probe of an address being typed against what pads are doing would
		// read every planned migration as a live lockout. occ stores it as
		// typed, so it counts in other letters too.
		// Before the first save there is none, and no address is in use: the
		// one tested is not it either.
		$configuredHost = $this->etherpadClient->configuredApiHost();
		$testsSavedAddress = AdminSettingsValidator::spellsTheSameAddress($configuredHost, $settings->effectiveApiHost());
		$known = $testsSavedAddress ? $savedRelease : '';

		$override = $this->releasePolicy->overrideMode();
		if ($override !== EtherpadReleasePolicy::OVERRIDE_AUTO) {
			return $this->overriddenSessionCookieItem($override, $release, $known);
		}

		if ($release === '') {
			// Not a warning: pads go on by the release the app saw at the
			// saved address, or with a readable cookie, which every Etherpad
			// before 3.0 needs. The reason still matters — DNS, TLS, an
			// unrouted /health and proxy auth are different fixes, and this
			// class already tells them apart.
			//
			// Of an address only typed in, nothing is said about the cookie:
			// once saved, pads go by what the app still has on record for it,
			// which can be a release seen there before another address was
			// saved.
			$unread = match (true) {
				!$testsSavedAddress => $this->l10n->t('This address did not report an Etherpad release.'),
				// TRANSLATORS: /health is a path on the Etherpad server; keep
				// it. The release is the version of Etherpad. "Left readable"
				// means that scripts in the browser can still read the cookie.
				$known === '' => $this->l10n->t('The Etherpad release could not be read from /health, so the cookie is left readable.'),
				default => $this->fill(
					// TRANSLATORS: /health is a path on the Etherpad server; keep
					// it. The release is the version of Etherpad. {known} is the
					// Etherpad version the app saw earlier at this address.
					$this->l10n->t('The Etherpad release could not be read from /health, so the cookie is sent as for Etherpad {known} seen earlier.'),
					['known' => DiagnosticText::shorten($known)],
				),
			};
			return $this->sessionCookieItem(
				HealthCheckItem::STATUS_SKIPPED,
				detail: $unread . ' ' . $this->describeProbeFailure($probeError),
			);
		}

		if (!$testsSavedAddress) {
			return $this->sessionCookieItem(
				HealthCheckItem::STATUS_OK,
				$this->fill(
					EtherpadReleasePolicy::allowsHttpOnly($release)
						// TRANSLATORS: {release} is the Etherpad version
						// reported by the address entered in the form; until
						// the settings are saved, pads keep using the address
						// saved before. HttpOnly is the name of a cookie
						// attribute; keep it. A release that allows HttpOnly
						// reads the session server-side; one that rules it out
						// reads the cookie in the browser.
						? $this->l10n->t('Session cookie: Etherpad {release} at this unsaved address allows HttpOnly')
						// TRANSLATORS: {release} is the Etherpad version
						// reported by the address entered in the form; until
						// the settings are saved, pads keep using the address
						// saved before. HttpOnly is the name of a cookie
						// attribute; keep it. A release that allows HttpOnly
						// reads the session server-side; one that rules it out
						// reads the cookie in the browser.
						: $this->l10n->t('Session cookie: Etherpad {release} at this unsaved address rules out HttpOnly'),
					['release' => DiagnosticText::shorten($release)],
				),
			);
		}

		if ($known === '') {
			return $this->sessionCookieItem(
				HealthCheckItem::STATUS_OK,
				$this->fill(
					// TRANSLATORS: {release} is the Etherpad version the
					// address tested reports, the address pads use. The app has
					// not read the version recently: it reads it, and so
					// decides how to send the session cookie, when a protected
					// pad is next opened for editing. Opening for editing is
					// the open that needs an Etherpad session; readers still
					// see the pad.
					$this->l10n->t('Session cookie decided when a protected pad is next opened for editing (Etherpad {release})'),
					['release' => DiagnosticText::shorten($release)],
				),
			);
		}

		$sending = EtherpadReleasePolicy::allowsHttpOnly($known);
		if ($sending !== EtherpadReleasePolicy::allowsHttpOnly($release)) {
			return $this->sessionCookieItem(
				HealthCheckItem::STATUS_WARNING,
				detail: $this->fill(
					$sending
						// TRANSLATORS: "This address" is the Etherpad address
						// tested, the one pads use. {known} is the Etherpad
						// version the app saw earlier, {release} the one the
						// address reports now; the release is the Etherpad
						// version. HttpOnly is the name of a cookie attribute;
						// keep it. Keep etherpad_http_only_session_cookie=no as
						// it is. Opening for editing is the open that needs an
						// Etherpad session; readers still see the pad.
						? $this->l10n->t('Pads may still get an HttpOnly cookie for Etherpad {known} seen earlier, but this address reports Etherpad {release}, which reads the cookie in the browser. Until the app reads the release again, protected pads may fail to open for editing. To open them now, set etherpad_http_only_session_cookie=no.')
						// TRANSLATORS: "This address" is the Etherpad address
						// tested, the one pads use. {release} is the Etherpad
						// version it reports now, {known} the one the app saw
						// earlier. A script-readable cookie is one that scripts
						// in the browser can read.
						: $this->l10n->t('This address reports Etherpad {release}, which reads the session server-side, but pads may still get a script-readable cookie for Etherpad {known} seen earlier.'),
					['release' => DiagnosticText::shorten($release), 'known' => DiagnosticText::shorten($known)],
				),
			);
		}

		return $this->sessionCookieItem(
			HealthCheckItem::STATUS_OK,
			$this->fill(
				$sending
					// TRANSLATORS: "Kept from scripts" means that scripts in
					// the browser cannot read the cookie.
					? $this->l10n->t('Session cookie kept from scripts (Etherpad {release})')
					: $this->l10n->t('Session cookie readable by scripts (Etherpad {release})'),
				['release' => DiagnosticText::shorten($known)],
			),
		);
	}

	/**
	 * Adds to whatever the line says what crossSiteNote() has to say about
	 * how far the cookie travels.
	 *
	 * A cross-site embed needs `SameSite=None` on the Etherpad cookie, set by
	 * hand, and Nextcloud authenticating without its session cookie. Whether
	 * Nextcloud authenticates that way, this app cannot tell. The SameSite
	 * attribute of Nextcloud's own session cookie, read at runtime, can say
	 * why that cookie does not reach such a frame; it does not confirm that
	 * a frame is logged in.
	 */
	private function withCrossSiteNote(HealthCheckItem $item, string $note): HealthCheckItem {
		if ($note === '') {
			return $item;
		}

		// One slot, two things worth saying. Folded in rather than returned
		// instead: the line underneath can be the one announcing that no
		// protected pad opens at all, and a note about how far the cookie
		// travels must not push that off the panel.
		//
		// The label moves into the detail when there was none, as a sentence
		// the note can follow.
		return $this->sessionCookieItem(
			HealthCheckItem::STATUS_WARNING,
			detail: ($item->detail !== '' ? $item->detail : $item->label . '.') . ' ' . $note,
		);
	}

	/** What is worth saying about how far the cookie travels, or ''. */
	private function crossSiteNote(ValidatedAdminSettings $settings, CookieDomainDecision $cookieDomain): string {
		$unrecognised = $this->padSessionService->unrecognisedSameSite();
		if ($unrecognised !== '') {
			return $this->fill(
				// TRANSLATORS: {value} is what the app setting
				// etherpad_session_cookie_samesite holds. Keep lax and none in
				// English: they are the values it takes.
				$this->l10n->t('"{value}" is not one of lax or none, so the session cookie stays same-site. Set one of those two, or remove the setting.'),
				['value' => $unrecognised],
			);
		}

		if ($this->padSessionService->sameSiteMode() !== PadSessionService::SAME_SITE_NONE) {
			return $this->embedOriginNote($settings, $cookieDomain);
		}

		// TRANSLATORS: Keep SameSite=None and REMOTE_USER as they are. To frame
		// is to show a page inside another website; the embed routes are the
		// app's pages made for that.
		$note = $this->l10n->t('SameSite=None is set by hand, so the browser sends the session cookie to Etherpad even when a foreign site frames the embed routes. It only works where Nextcloud authenticates without a cookie — proxy REMOTE_USER, Kerberos, SAML in environment mode.');
		$nextcloudSameSite = $this->nextcloudSessionSameSite();
		if (in_array($nextcloudSameSite, ['lax', 'strict'], true)) {
			$note .= ' ' . $this->fill(
				// TRANSLATORS: {samesite} is Lax or Strict, a value of the
				// SameSite cookie attribute; keep it.
				$this->l10n->t('Nextcloud sends its own session cookie as {samesite}, so a cross-site frame is not logged in through it.'),
				['samesite' => ucfirst($nextcloudSameSite)],
			);
		}

		return $note;
	}

	/**
	 * Trusted embed origins outside the session cookie's scope while the
	 * cookie stays same-site. Such an origin can still be on the same site,
	 * so this only asks an admin to check; if it is not, the embedded pad
	 * gets no session and nothing else says why. Where the cookie domain
	 * decision is not ok, the protected-pads line already reports it, so
	 * nothing is added.
	 */
	private function embedOriginNote(ValidatedAdminSettings $settings, CookieDomainDecision $cookieDomain): string {
		$origins = $this->trustedEmbedOriginsNormalizer->parse($settings->trustedEmbedOrigins);
		if ($origins === [] || !$cookieDomain->isOk()) {
			return '';
		}

		$domain = $cookieDomain->effectiveDomain;
		$outside = array_filter(
			$origins,
			fn (string $origin): bool => !$this->cookieDomainPolicy->reaches($origin, $cookieDomain),
		);
		if ($outside === []) {
			return '';
		}

		$listed = DiagnosticText::shorten(implode(', ', $outside));
		return $domain !== ''
			? $this->fill(
				// TRANSLATORS: The trusted embed origins are the setting of
				// that name: websites that may show the app's pad pages inside
				// their own. {origins} is one or more of them, such as
				// https://example.org, separated by commas. {domain} is the
				// session cookie domain. A registrable domain is the domain
				// someone registers, such as example.org; cloud.example.org and
				// intranet.example.org share it. Use the same term as in the
				// hint of the Trusted embed origins field. Keep
				// etherpad_session_cookie_samesite=none as it is.
				$this->l10n->t('Trusted embed origins outside the session cookie domain {domain}: {origins}. Pads embedded on another registrable domain get no Etherpad session unless etherpad_session_cookie_samesite=none.'),
				['origins' => $listed, 'domain' => $domain],
			)
			: $this->fill(
				// TRANSLATORS: The trusted embed origins are the setting of
				// that name: websites that may show the app's pad pages inside
				// their own. {origins} is one or more of them, such as
				// https://example.org, separated by commas. A host-only session
				// cookie has no domain and stays on the host that sets it. A
				// registrable domain is the domain someone registers, such as
				// example.org; cloud.example.org and intranet.example.org share
				// it. Use the same term as in the hint of the Trusted embed
				// origins field. Keep etherpad_session_cookie_samesite=none as
				// it is.
				$this->l10n->t('Trusted embed origins not covered by the host-only session cookie: {origins}. Pads embedded on another registrable domain get no Etherpad session unless etherpad_session_cookie_samesite=none.'),
				['origins' => $listed],
			);
	}

	/** Seam: there is no session in a unit test, so this is overridable. */
	protected function nextcloudSessionSameSite(): string {
		return strtolower(trim(session_get_cookie_params()['samesite'] ?? ''));
	}

	/** The same vocabulary the rest of this class uses for a failed call. */
	private function describeProbeFailure(?\Throwable $error): string {
		if ($error === null) {
			return '';
		}

		$detail = $error->getMessage();
		$previous = $error->getPrevious();
		if ($previous instanceof \Throwable && $previous->getMessage() !== '') {
			$detail .= ' (' . $previous->getMessage() . ')';
		}
		$hint = $this->hintForReason($this->classifyFailure($error, $detail));

		return DiagnosticText::shorten($detail) . ($hint !== '' ? ' ' . $hint : '');
	}

	/**
	 * A hand-set flag, reported by what it costs. The two values are not
	 * symmetric: `yes` below 3.0 stops every protected pad and has to
	 * shout, `no` only gives up a hardening — warning on that teaches an
	 * admin to ignore the line that matters. Both name the release, so
	 * somebody who reached for the escape hatch can see if they may stop;
	 * `no` warns when stopping now could lock pads out.
	 *
	 * @param string $known the release seen earlier at the address tested
	 *   when it is the saved one, else ''
	 */
	private function overriddenSessionCookieItem(string $override, string $release, string $known): HealthCheckItem {
		if ($override !== EtherpadReleasePolicy::OVERRIDE_YES) {
			// The open path does not read the release while this is no. On
			// auto it would start from the stored one and keep it while
			// reading again fails.
			if ($release !== '' && EtherpadReleasePolicy::allowsHttpOnly($known) && !EtherpadReleasePolicy::allowsHttpOnly($release)) {
				return $this->sessionCookieItem(
					HealthCheckItem::STATUS_WARNING,
					detail: $this->fill(
						// TRANSLATORS: "This address" is the Etherpad address
						// tested, the one pads use. {known} is the Etherpad
						// version the app saw earlier, {release} the one this
						// address reports now; the release is the Etherpad
						// version. Keep etherpad_http_only_session_cookie=no and
						// auto as they are: the app setting and its values.
						// HttpOnly is the name of a cookie attribute; keep it.
						// Opening for editing is the open that needs an Etherpad
						// session; readers still see the pad.
						$this->l10n->t('Keep etherpad_http_only_session_cookie=no for now: on auto, pads could get an HttpOnly cookie for Etherpad {known} seen earlier, though this address reports Etherpad {release}, and then protected pads would not open for editing until the app reads the release again.'),
						['release' => DiagnosticText::shorten($release), 'known' => DiagnosticText::shorten($known)],
					),
				);
			}

			return $this->sessionCookieItem(
				HealthCheckItem::STATUS_OK,
				match (true) {
					// TRANSLATORS: "Set by hand" means that the app setting
					// etherpad_http_only_session_cookie is no. The address
					// tested did not report its Etherpad version.
					$release === '' && $known === '' => $this->l10n->t('Session cookie readable by scripts (set by hand; Etherpad release unknown)'),
					$release === '' => $this->fill(
						// TRANSLATORS: "Set by hand" means that the app setting
						// etherpad_http_only_session_cookie is no. The address
						// tested did not report its Etherpad version; {known} is
						// the one the app saw there earlier. Keep auto as it is:
						// a value of that setting.
						$this->l10n->t('Session cookie readable by scripts (set by hand; Etherpad release unknown, auto would go by Etherpad {known} seen earlier)'),
						['known' => DiagnosticText::shorten($known)],
					),
					EtherpadReleasePolicy::allowsHttpOnly($release) => $this->fill(
						// TRANSLATORS: "Set by hand" means that the app setting
						// etherpad_http_only_session_cookie is no. {release} is
						// the Etherpad version the address tested reports.
						// HttpOnly is the name of a cookie attribute; keep it.
						// A release that allows HttpOnly reads the session
						// server-side; one that rules it out reads the cookie
						// in the browser.
						$this->l10n->t('Session cookie readable by scripts (set by hand; Etherpad {release} allows HttpOnly)'),
						['release' => DiagnosticText::shorten($release)],
					),
					default => $this->fill(
						// TRANSLATORS: "Set by hand" means that the app setting
						// etherpad_http_only_session_cookie is no. {release} is
						// the Etherpad version the address tested reports.
						// HttpOnly is the name of a cookie attribute; keep it.
						// A release that allows HttpOnly reads the session
						// server-side; one that rules it out reads the cookie
						// in the browser.
						$this->l10n->t('Session cookie readable by scripts (set by hand; Etherpad {release} rules out HttpOnly)'),
						['release' => DiagnosticText::shorten($release)],
					),
				},
			);
		}

		$serverReads = $release === ''
			// TRANSLATORS: "This address" is the Etherpad address tested. The
			// release is the version of Etherpad.
			? $this->l10n->t('This address did not report an Etherpad release.')
			: $this->fill(
				EtherpadReleasePolicy::allowsHttpOnly($release)
					// TRANSLATORS: "This address" is the Etherpad address
					// tested. HttpOnly is the name of a cookie attribute; keep
					// it.
					? $this->l10n->t('This address reports Etherpad {release}, which reads the session server-side and allows HttpOnly.')
					// TRANSLATORS: "This address" is the Etherpad address
					// tested. HttpOnly is the name of a cookie attribute; keep
					// it.
					: $this->l10n->t('This address reports Etherpad {release}, which reads the session in the browser and rules out HttpOnly.'),
				['release' => DiagnosticText::shorten($release)],
			);

		return $this->sessionCookieItem(
			HealthCheckItem::STATUS_WARNING,
			// TRANSLATORS: HttpOnly is the name of a cookie attribute; keep it.
			// Opening for editing is the open that needs an Etherpad session;
			// readers still see the pad.
			detail: $this->l10n->t('HttpOnly is switched on by hand. An Etherpad below 3.0 cannot read the cookie, and no protected pad will open for editing.') . ' ' . $serverReads,
		);
	}

	private function sessionCookieItem(string $status, string $label = '', string $detail = ''): HealthCheckItem {
		return new HealthCheckItem('session_cookie', $status, $label, $detail, 'etherpad_session_cookie');
	}

	/**
	 * Classify a failure once, then derive both the hint and the field from
	 * the result. Two separate matchers over the same strings could hand out
	 * a correct hint with the wrong field.
	 *
	 * A rejected key is told by its type, other failures by their message,
	 * as EtherpadClient gives them no types of their own. A message nothing
	 * matches is REASON_UNKNOWN; the error itself still reaches the admin.
	 */
	private function classifyFailure(\Throwable $e, string $rawMessage): string {
		if ($e instanceof EtherpadKeyRejectedException) {
			return self::REASON_API_KEY_REJECTED;
		}

		$message = strtolower($rawMessage);

		// HTTP statuses come before transport reasons because they distinguish
		// "Etherpad reachable but unhappy" from "cannot reach Etherpad at all".
		// A 401 or 403 without Etherpad's code 4 does not say who refused; a
		// 407 asks for a proxy's own credentials.
		if (str_contains($message, 'http error (401)') || str_contains($message, 'http error (403)') || str_contains($message, 'http error (407)')) {
			return self::REASON_DENIED_IN_FRONT;
		}
		if (str_contains($message, 'http error (404)')) {
			return self::REASON_API_NOT_FOUND;
		}
		if (preg_match('/http error \(5\d{2}\)/', $message) === 1) {
			return self::REASON_SERVER_ERROR;
		}

		// Transport level — Nextcloud HTTP client (IClientService) failures.
		if (str_contains($message, 'transport error')) {
			if (str_contains($message, 'getaddrinfo') || str_contains($message, 'name or service not known') || str_contains($message, 'could not resolve host')) {
				return self::REASON_DNS;
			}
			if (str_contains($message, 'connection refused')) {
				return self::REASON_CONNECTION_REFUSED;
			}
			if (str_contains($message, 'timed out') || str_contains($message, 'timeout')) {
				return self::REASON_TIMEOUT;
			}
			if (str_contains($message, 'ssl') || str_contains($message, 'tls') || str_contains($message, 'certificate')) {
				return self::REASON_TLS;
			}
			return self::REASON_TRANSPORT;
		}

		if (str_contains($message, 'invalid json response')) {
			return self::REASON_INVALID_JSON;
		}

		// Last resort, so it never shadows a more specific reason and its
		// hint: anything else that mentions the key is still about the key,
		// even when we have nothing to advise. Without this a message like
		// "API key file could not be read" would mark no field at all.
		if (str_contains($message, 'api key') || str_contains($message, 'apikey')) {
			return self::REASON_API_KEY_OTHER;
		}

		return self::REASON_UNKNOWN;
	}

	/** Empty when no hint applies — the bare error stays in the detail field. */
	private function hintForReason(string $reason): string {
		return match ($reason) {
			// TRANSLATORS: Keep APIKEY.txt, settings.json, authenticationMethod
			// and apikey as they are.
			self::REASON_API_KEY_REJECTED => $this->l10n->t('Hint: Etherpad rejected the API key. Check that the key matches Etherpad\'s APIKEY.txt and that Etherpad\'s settings.json has "authenticationMethod": "apikey".'),
			self::REASON_DENIED_IN_FRONT => $this->l10n->t('Hint: The request was refused, but not with Etherpad\'s answer to a wrong key. Check the access rules of Etherpad and of any proxy or firewall in front of it, then the API key.'),
			self::REASON_API_NOT_FOUND => $this->l10n->t('Hint: API endpoint not found. Check the API host and that the configured API version is supported by your Etherpad.'),
			self::REASON_SERVER_ERROR => $this->l10n->t('Hint: Etherpad returned a server error. Check the Etherpad server logs.'),
			self::REASON_DNS => $this->l10n->t('Hint: The configured Etherpad host did not resolve. Check the hostname for typos and that DNS reaches it from this server.'),
			self::REASON_CONNECTION_REFUSED => $this->l10n->t('Hint: Connection refused. Etherpad does not appear to be running on the configured host and port.'),
			self::REASON_TIMEOUT => $this->l10n->t('Hint: Connection timed out. Check that this server can reach the Etherpad host (firewall, network).'),
			self::REASON_TLS => $this->l10n->t('Hint: TLS handshake failed. Check the Etherpad certificate and that the configured URL uses the right scheme.'),
			self::REASON_TRANSPORT => $this->l10n->t('Hint: Could not reach Etherpad. Check the API host and that this server can connect to it.'),
			self::REASON_INVALID_JSON => $this->l10n->t('Hint: Etherpad returned non-JSON. Likely a reverse proxy or HTML error page in front of the API host.'),
			default => '',
		};
	}

	/**
	 * The field that supplied the API address: the API URL, or the base URL
	 * where there is no API URL of its own (left empty, or the base URL
	 * again).
	 */
	private function apiField(ValidatedAdminSettings $settings): string {
		return $settings->etherpadApiHost !== '' ? 'etherpad_api_host' : 'etherpad_host';
	}

	/**
	 * Which input the failure points at. A rejected key is about the key; an
	 * address that does not resolve, refuses the connection or answers 404 is
	 * about the address, in the field apiField() names. A server error, a
	 * non-JSON answer, or a 401, 403 or 407 not in Etherpad's own words,
	 * which a proxy may have put in place of Etherpad's answer to the key,
	 * does not say which input is wrong, so neither field is marked.
	 */
	private function fieldForReason(string $reason, ValidatedAdminSettings $settings): string {
		$apiField = $this->apiField($settings);

		return match ($reason) {
			self::REASON_API_KEY_REJECTED,
			self::REASON_API_KEY_OTHER => 'etherpad_api_key',
			self::REASON_API_NOT_FOUND,
			self::REASON_DNS,
			self::REASON_CONNECTION_REFUSED,
			self::REASON_TIMEOUT,
			self::REASON_TLS,
			self::REASON_TRANSPORT => $apiField,
			default => '',
		};
	}

	/** @param array<string,string> $parameters */
	private function fill(string $text, array $parameters): string {
		foreach ($parameters as $key => $value) {
			$text = str_replace('{' . $key . '}', $value, $text);
		}
		return $text;
	}

	private function nowSeconds(): float {
		return (float)$this->timeFactory->now()->format('U.u');
	}
}
