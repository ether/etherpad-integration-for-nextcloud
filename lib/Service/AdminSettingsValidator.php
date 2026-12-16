<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Copyright (c) 2026 Jacob Bühler
 */

namespace OCA\EtherpadNextcloud\Service;

use OCA\EtherpadNextcloud\Exception\AdminValidationException;
use OCA\EtherpadNextcloud\Exception\EtherpadClientException;
use OCA\EtherpadNextcloud\Util\Origin;
use OCA\EtherpadNextcloud\Util\SafeError;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

class AdminSettingsValidator {
	public function __construct(
		private IL10N $l10n,
		private AllowlistNormalizer $allowlistNormalizer,
		private TrustedEmbedOriginsNormalizer $trustedEmbedOriginsNormalizer,
		private EtherpadClient $etherpadClient,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Save and health-check currently share validation rules. The separate entry
	 * points keep endpoint intent explicit if persistence-only rules return later.
	 *
	 * @param array<string,mixed> $payload
	 */
	public function validateForSave(array $payload, StoredAdminSettings $stored): ValidatedAdminSettings {
		$apiKey = $this->resolveApiKey($payload, $stored);
		return $this->validate($payload, $stored, $apiKey['to_store'], $apiKey['effective']);
	}

	/**
	 * See validateForSave(): health checks intentionally use the same normalized
	 * values as saving, without persisting them.
	 *
	 * @param array<string,mixed> $payload
	 */
	public function validateForHealthCheck(array $payload, StoredAdminSettings $stored): ValidatedAdminSettings {
		$apiKey = $this->resolveApiKey($payload, $stored);
		return $this->validate($payload, $stored, $apiKey['to_store'], $apiKey['effective']);
	}

	/** @param array<string,mixed> $payload */
	private function validate(array $payload, StoredAdminSettings $stored, ?string $apiKeyToStore, string $effectiveApiKey): ValidatedAdminSettings {
		$host = $this->normalizeEtherpadHost((string)($payload['etherpad_host'] ?? ''));
		$apiHost = $this->normalizeEtherpadApiHost((string)($payload['etherpad_api_host'] ?? ''), $host);
		$cookieDomain = $this->normalizeCookieDomain((string)($payload['etherpad_cookie_domain'] ?? $stored->cookieDomain));
		$syncIntervalSeconds = $this->normalizeSyncInterval($payload['sync_interval_seconds'] ?? 120);
		$deletePadWithFile = $this->toBool($payload['delete_pad_with_file'] ?? $stored->deletePadWithFile);
		$allowExternalPads = $this->toBool($payload['allow_external_pads'] ?? $stored->allowExternalPads);
		$enableProtectedPads = $this->toBool($payload[PadTypePolicy::SETTING_PROTECTED] ?? $stored->enableProtectedPads);
		$enablePublicPads = $this->toBool($payload[PadTypePolicy::SETTING_PUBLIC] ?? $stored->enablePublicPads);
		$allowLegacyProtectedImport = $this->toBool(
			$payload[LegacyImportPolicy::SETTING_PROTECTED_IMPORT] ?? $stored->allowLegacyProtectedImport
		);
		// Taken only while external pads are on. The page disables the field
		// otherwise and sends it empty, and an empty list trusts every public
		// host the day they are switched back on; a list stored by hand is
		// not checked for a feature that is off.
		$externalAllowlist = $allowExternalPads && array_key_exists('external_pad_allowlist', $payload)
			? $this->allowlistNormalizer->normalize((string)$payload['external_pad_allowlist'])
			: $stored->externalPadAllowlist;
		$trustedEmbedOrigins = $this->trustedEmbedOriginsNormalizer->normalize(
			(string)($payload['trusted_embed_origins'] ?? $stored->trustedEmbedOrigins)
		);

		return new ValidatedAdminSettings(
			$host,
			// An API URL that normalizes to the base URL is stored empty, so
			// the API follows a later change of the base URL.
			$apiHost === $host ? '' : $apiHost,
			$cookieDomain,
			$apiKeyToStore,
			$effectiveApiKey,
			$this->resolveApiVersion((string)($payload['etherpad_api_version'] ?? ''), $apiHost, $stored),
			$syncIntervalSeconds,
			$deletePadWithFile,
			$allowExternalPads,
			$externalAllowlist,
			$trustedEmbedOrigins,
			$enableProtectedPads,
			$enablePublicPads,
			// The form always submits the field, so a value present here means
			// the admin set one — whether or not it was ever saved before.
			array_key_exists('etherpad_cookie_domain', $payload) || $stored->cookieDomainConfigured,
			$allowLegacyProtectedImport,
		);
	}

	/**
	 * @param array<string,mixed> $payload
	 * @return array{to_store:?string,effective:string}
	 */
	private function resolveApiKey(array $payload, StoredAdminSettings $stored): array {
		$rawApiKey = trim((string)($payload['etherpad_api_key'] ?? ''));
		$effectiveApiKey = $rawApiKey !== '' ? $rawApiKey : $stored->apiKey()->reveal();
		if ($effectiveApiKey === '') {
			throw new AdminValidationException('etherpad_api_key', $this->l10n->t('Etherpad API key is required.'));
		}
		return [
			'to_store' => $rawApiKey === '' ? null : $rawApiKey,
			'effective' => $effectiveApiKey,
		];
	}

	private function normalizeEtherpadHost(string $rawHost): string {
		$trimmed = trim($rawHost);
		if ($trimmed === '') {
			throw new AdminValidationException('etherpad_host', $this->l10n->t('Etherpad base URL is required.'));
		}
		if (preg_match('#^https://#i', $trimmed) !== 1) {
			throw new AdminValidationException('etherpad_host', $this->l10n->t('Etherpad base URL must use https.'));
		}

		// parse_url() writes a control character as `_`, so the address
		// stored would not be the one typed.
		if (preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
			throw new AdminValidationException('etherpad_host', $this->l10n->t('Invalid Etherpad base URL.'));
		}
		$parts = parse_url($trimmed);
		// EtherpadClient::normalizeOrigin() would leave such a host out of frame-src.
		if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || !Origin::isHeaderSafeHost($parts['host'])) {
			throw new AdminValidationException('etherpad_host', $this->l10n->t('Invalid Etherpad base URL.'));
		}
		if (isset($parts['query']) || isset($parts['fragment'])) {
			throw new AdminValidationException('etherpad_host', $this->l10n->t('Etherpad base URL must not include query or fragment.'));
		}

		return self::normalizeHostUrl($trimmed);
	}

	private function normalizeEtherpadApiHost(string $rawHost, string $fallbackPublicHost): string {
		$trimmed = trim($rawHost);
		if ($trimmed === '') {
			return $fallbackPublicHost;
		}

		$parts = parse_url($trimmed);
		if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
			throw new AdminValidationException('etherpad_api_host', $this->l10n->t('Invalid Etherpad API URL.'));
		}
		if (isset($parts['query']) || isset($parts['fragment'])) {
			throw new AdminValidationException('etherpad_api_host', $this->l10n->t('Etherpad API URL must not include query or fragment.'));
		}

		$scheme = strtolower($parts['scheme']);
		if (!in_array($scheme, ['http', 'https'], true)) {
			throw new AdminValidationException('etherpad_api_host', $this->l10n->t('Etherpad API URL must use http or https.'));
		}

		return self::normalizeHostUrl($trimmed);
	}

	/**
	 * Whether a stored address, set through occ say, is the one saving
	 * wrote as $saved. Only the letter case of its scheme and host and
	 * slashes at the end may differ: the client sends the rest as it is.
	 */
	public static function spellsTheSameAddress(string $stored, string $saved): bool {
		$normalized = self::normalizeHostUrl($stored);
		return $normalized === $saved && strcasecmp($normalized, rtrim($stored, '/')) === 0;
	}

	/** Scheme, host, port and path of an address as this class stores them, or '' without a scheme and host. */
	private static function normalizeHostUrl(string $address): string {
		$parts = parse_url($address);
		if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
			return '';
		}
		$port = $parts['port'] ?? 0;
		$path = $parts['path'] ?? '';

		$normalized = strtolower($parts['scheme']) . '://' . Origin::host($parts['host']);
		if ($port > 0) {
			$normalized .= ':' . $port;
		}
		// Leading slashes stay, as the client sends them: //tenant may be
		// routed apart from /tenant.
		if ($path !== '') {
			$normalized = rtrim($normalized . $path, '/');
		}
		return $normalized;
	}

	private function normalizeCookieDomain(string $rawDomain): string {
		$domain = strtolower(trim($rawDomain));
		if ($domain === '') {
			return '';
		}

		if (str_contains($domain, '://') || str_contains($domain, '/') || str_contains($domain, ':')) {
			throw new AdminValidationException('etherpad_cookie_domain', $this->l10n->t('Cookie domain must be a hostname, not a URL.'));
		}

		$isParentDomain = str_starts_with($domain, '.');
		$host = ltrim($domain, '.');
		if ($host === '' || !str_contains($host, '.') || filter_var($host, FILTER_VALIDATE_IP) !== false) {
			// TRANSLATORS: "Shared" means common to several hosts: a cookie
			// domain such as example.org is shared by cloud.example.org and
			// pad.example.org. It does not mean shared as in Nextcloud's
			// sharing.
			throw new AdminValidationException('etherpad_cookie_domain', $this->l10n->t('Cookie domain must be a valid shared hostname.'));
		}

		foreach (explode('.', $host) as $label) {
			if ($label === '' || strlen($label) > 63 || preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/', $label) !== 1) {
				throw new AdminValidationException('etherpad_cookie_domain', $this->l10n->t('Cookie domain must be a valid shared hostname.'));
			}
		}

		return ($isParentDomain ? '.' : '') . $host;
	}

	private function normalizeApiVersion(string $rawVersion): string {
		$version = trim($rawVersion);
		if ($version === '') {
			return EtherpadClient::DEFAULT_API_VERSION;
		}
		if (!self::isApiVersion($version)) {
			// English: the admin page sends no version, it has one detected
			// (docs/i18n.md).
			throw new AdminValidationException('etherpad_api_version', 'Invalid Etherpad API version format.');
		}
		return $version;
	}

	private static function isApiVersion(string $version): bool {
		return preg_match('/^\d+\.\d+\.\d+$/D', $version) === 1;
	}

	private function normalizeSyncInterval(mixed $value): int {
		$interval = (int)$value;
		if ($interval < 5 || $interval > 3600) {
			throw new AdminValidationException('sync_interval_seconds', $this->l10n->t('Sync interval must be between 5 and 3600 seconds.'));
		}
		return $interval;
	}

	private function toBool(mixed $value): bool {
		if (is_bool($value)) {
			return $value;
		}
		if (is_numeric($value)) {
			return (int)$value !== 0;
		}
		$normalized = strtolower(trim((string)$value));
		return in_array($normalized, ['1', 'true', 'yes', 'on'], true);
	}

	/**
	 * Read on every save and connection test, so the version follows the
	 * server behind the address: an update, or an older Etherpad put in
	 * its place, whose calls a version kept from before would break. When
	 * the read fails, the version stored for the same API host stays; the
	 * default is for a host nothing is known about.
	 */
	private function resolveApiVersion(string $rawVersion, string $host, StoredAdminSettings $stored): string {
		$manual = trim($rawVersion);
		if ($manual !== '') {
			return $this->normalizeApiVersion($manual);
		}

		try {
			return $this->normalizeApiVersion($this->etherpadClient->detectApiVersion($host));
		} catch (EtherpadClientException $e) {
			$storedVersion = trim($stored->apiVersion);
			$known = self::isApiVersion($storedVersion)
				&& self::spellsTheSameAddress($this->etherpadClient->configuredApiHost(), $host);
			$this->logger->info(
				$known
					? 'Etherpad API version auto-detection failed; keeping the stored API version.'
					: 'Etherpad API version auto-detection failed; using default API version.',
				[
					'app' => 'etherpad_nextcloud',
					'host' => $host,
					...SafeError::context($e),
				],
			);
			return $known ? $storedVersion : EtherpadClient::DEFAULT_API_VERSION;
		}
	}
}
