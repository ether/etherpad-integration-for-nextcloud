<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * Copyright (c) 2026 Jacob Bühler
 */

namespace OCA\EtherpadNextcloud\Settings;

use OCA\EtherpadNextcloud\AppInfo\Application;
use OCA\EtherpadNextcloud\Service\AdminSettingsRepository;
use OCA\EtherpadNextcloud\Service\AppConfigService;
use OCA\EtherpadNextcloud\Service\CookieDomainDecision;
use OCA\EtherpadNextcloud\Service\CookieDomainMessages;
use OCA\EtherpadNextcloud\Service\CookieDomainPolicy;
use OCA\EtherpadNextcloud\Service\EtherpadClient;
use OCA\EtherpadNextcloud\Service\LegacyImportPolicy;
use OCA\EtherpadNextcloud\Service\PadTypePolicy;
use OCA\EtherpadNextcloud\Util\PadAccessMode;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Settings\ISettings;
use OCP\Util;

/**
 * @psalm-api
 */
class AdminSettings implements ISettings {
	public function __construct(
		private IConfig $config,
		private IURLGenerator $urlGenerator,
		private IL10N $l10n,
		private AppConfigService $appConfigService,
		private AdminSettingsRepository $settingsRepository,
		private CookieDomainPolicy $cookieDomainPolicy,
		private CookieDomainMessages $cookieDomainMessages,
		private PadTypePolicy $padTypePolicy,
	) {
	}

	public function getForm(): TemplateResponse {
		Util::addStyle(Application::APP_ID, 'admin-settings');
		Util::addScript(Application::APP_ID, 'etherpad_nextcloud-admin-settings');

		$etherpadHost = (string)$this->config->getAppValue(Application::APP_ID, 'etherpad_host', '');
		$etherpadApiHost = (string)$this->config->getAppValue(Application::APP_ID, 'etherpad_api_host', '');
		// Older versions stored an empty field as a copy of the base URL. It
		// shows empty, so the next save stores it empty and the API follows
		// the base URL from then on. Any other address stays: it may be the
		// admin's own.
		if ($etherpadApiHost === $etherpadHost) {
			$etherpadApiHost = '';
		}
		$cookieDomainConfigured = (string)$this->config->getAppValue(Application::APP_ID, 'etherpad_cookie_domain_configured', 'no') === 'yes';
		$storedCookieDomain = (string)$this->config->getAppValue(Application::APP_ID, 'etherpad_cookie_domain', '');
		$configuredCookieDomain = $this->cookieDomainPolicy->storedValue($storedCookieDomain, $cookieDomainConfigured);
		$decision = $this->cookieDomainPolicy->decide($this->urlGenerator->getBaseUrl(), $etherpadHost, $configuredCookieDomain);
		// The field shows the saved value, falling back to the derived one when
		// nothing was saved. That is not always what gets sent: identical hosts
		// use a host-only cookie and ignore any saved domain.
		$cookieDomain = $configuredCookieDomain ?? $decision->effectiveDomain;
		$apiVersion = (string)$this->config->getAppValue(Application::APP_ID, 'etherpad_api_version', EtherpadClient::DEFAULT_API_VERSION);
		$syncInterval = (int)$this->config->getAppValue(Application::APP_ID, 'sync_interval_seconds', '120');
		if ($syncInterval < 5) {
			$syncInterval = 5;
		}
		if ($syncInterval > 3600) {
			$syncInterval = 3600;
		}

		// Only relevant when protected pads are actually offered — an instance
		// that only serves public pads needs no session cookie at all.
		$protectedPadsEnabled = $this->padTypePolicy->isEnabled(PadAccessMode::Protected);
		$cookieWarning = ($protectedPadsEnabled && $decision->status === CookieDomainDecision::STATUS_WARNING)
			? $this->cookieDomainMessages->describe($decision)
			: '';
		// Rendered into the same slot the connection test writes to, so the
		// page has one place per field for a verdict rather than two.

		return new TemplateResponse(Application::APP_ID, 'admin-settings', [
			'cookie_domain_warning' => $cookieWarning,
			'etherpad_host' => $etherpadHost,
			'etherpad_api_host' => $etherpadApiHost,
			'etherpad_cookie_domain' => $cookieDomain,
			'etherpad_api_version' => $apiVersion,
			'sync_interval_seconds' => $syncInterval,
			'enable_protected_pads' => (string)$this->config->getAppValue(Application::APP_ID, PadTypePolicy::SETTING_PROTECTED, 'yes') === 'yes',
			'enable_public_pads' => (string)$this->config->getAppValue(Application::APP_ID, PadTypePolicy::SETTING_PUBLIC, 'yes') === 'yes',
			'allow_legacy_protected_import' => (string)$this->config->getAppValue(Application::APP_ID, LegacyImportPolicy::SETTING_PROTECTED_IMPORT, LegacyImportPolicy::DEFAULT_PROTECTED_IMPORT) === 'yes',
			'delete_pad_with_file' => $this->appConfigService->isDeletePadWithFileEnabled(),
			'allow_external_pads' => (string)$this->config->getAppValue(Application::APP_ID, 'allow_external_pads', 'no') === 'yes',
			'external_pad_allowlist' => (string)$this->config->getAppValue(Application::APP_ID, 'external_pad_allowlist', ''),
			'trusted_embed_origins' => $this->appConfigService->getTrustedEmbedOriginsRaw(),
			'has_api_key' => $this->settingsRepository->hasApiKey(),
			'save_settings_url' => $this->urlGenerator->linkToRoute('etherpad_nextcloud.admin.saveSettings'),
			'health_check_url' => $this->urlGenerator->linkToRoute('etherpad_nextcloud.admin.healthCheck'),
			'consistency_check_url' => $this->urlGenerator->linkToRoute('etherpad_nextcloud.admin.consistencyCheck'),
			'settle_pending_url' => $this->urlGenerator->linkToRoute('etherpad_nextcloud.admin.settlePending'),
			'delete_vanished_url' => $this->urlGenerator->linkToRoute('etherpad_nextcloud.admin.deleteVanished'),
			'delete_all_vanished_url' => $this->urlGenerator->linkToRoute('etherpad_nextcloud.admin.deleteAllVanished'),
			'forget_vanished_url' => $this->urlGenerator->linkToRoute('etherpad_nextcloud.admin.forgetVanished'),
			'templates_url' => $this->urlGenerator->linkToRoute('etherpad_nextcloud.admin.listPadTemplates'),
			'templates_delete_url' => $this->urlGenerator->linkToRoute('etherpad_nextcloud.admin.deletePadTemplate'),
			'l10n' => [
				// TRANSLATORS: The app's section in Nextcloud's administration
				// settings. A pad is a document on an Etherpad server that
				// several people edit at once.
				'section_title' => $this->l10n->t('Pads'),
				'intro' => $this->l10n->t('Configure the Etherpad server and external pad security policy.'),
				'section_server' => $this->l10n->t('Etherpad server'),
				'section_pad_types' => $this->l10n->t('Pad types and behaviour'),
				// TRANSLATORS: External pads are public pads on another
				// Etherpad server that a .pad file links to; embedding shows
				// pads inside another website.
				'section_external' => $this->l10n->t('External pads and embedding'),
				// TRANSLATORS: Heading. The templates are shared: the
				// administrator offers them to everyone who creates a pad.
				'section_templates' => $this->l10n->t('Shared pad templates'),
				// TRANSLATORS: Keep {{date}} as it is: it is written in
				// templates, and the app replaces it there.
				'section_templates_hint' => $this->l10n->t('Templates offered to everyone when creating a pad. Upload a .pad file: its content becomes the new pad, and placeholders such as {{date}} are resolved on creation. The pad type of the template is used when that type is enabled; otherwise the pad is created with the type that is available, which can turn a protected template into a public pad.'),
				'templates_none' => $this->l10n->t('No shared templates yet.'),
				'templates_upload_button' => $this->l10n->t('Upload template'),
				// TRANSLATORS: Button that deletes a shared template. The same
				// word labels the button that marks the pad of a vanished file
				// for deletion.
				'templates_delete_button' => $this->l10n->t('Delete'),
				// Its own sentence: gluing the button label to the file name
				// gives "Löschen Meeting.pad" in German, which no translator
				// can fix from the parts.
				// TRANSLATORS: Read out by screen readers in place of the label
				// of the "Delete" button of a shared template; {name} is the
				// template's file name. Use the same word as for that button.
				'templates_delete_label' => $this->l10n->t('Delete template {name}'),
				// Same sentence the server answers with, so the page can say it
				// before reading a file it would only be refused for.
				'templates_too_large' => $this->l10n->t('Template file is too large.'),
				'templates_uploading' => $this->l10n->t('Uploading template...'),
				'templates_confirm_delete' => $this->l10n->t('Delete this template for everyone?'),
				'templates_confirm_replace' => $this->l10n->t('Replace the existing template of that name?'),
				'section_diagnostics' => $this->l10n->t('Diagnostics'),
				// TRANSLATORS: Describes what the "Test Etherpad connection"
				// button does.
				'section_connection_hint' => $this->l10n->t('Checks that Nextcloud reaches the Etherpad API with the values above.'),
				// TRANSLATORS: Describes what the "Consistency check" button
				// does.
				'section_consistency_hint' => $this->l10n->t('Looks for pads whose .pad file no longer exists.'),
				// TRANSLATORS: Ownpad is the name of another Nextcloud app;
				// keep it. To forget a pad is what the "Forget" button does:
				// the app takes the pad off its list and leaves it in Etherpad.
				// Use the same word as for that button.
				'vanished_pads_hint' => $this->l10n->t('Pads whose .pad file is gone without a deletion the app saw, for example a file removed outside Nextcloud and then dropped by a scan. The app leaves them in place until you delete them here. Delete them only when no .pad file names them any more: after the file cache was rebuilt, or files were restored from a backup, a file may still be there under a new id, and its pad would go with the others. A public pad imported from a .pad file in Ownpad\'s format can only be forgotten: the app does not delete it.'),
				// TRANSLATORS: Above the list of vanished files: {shown} of
				// the {total} found are listed.
				'vanished_shown' => $this->l10n->t('Showing {shown} of {total}:'),
				// TRANSLATORS: Button. A vanished file is a .pad file that is
				// gone from Nextcloud without the app having seen it deleted;
				// its pad is still in Etherpad.
				'delete_vanished_button' => $this->l10n->t('Delete the pads of all vanished files'),
				'delete_vanished_running' => $this->l10n->t('Marking the pads of the vanished files for deletion...'),
				'delete_vanished_failed' => $this->l10n->t('Could not delete the pads of all vanished files. Some may be marked for deletion already: check the list again.'),
				'delete_vanished_one_failed' => $this->l10n->t('Could not delete the pad of the vanished file. It may be marked for deletion already: check the list again.'),
				'vanished_delete_one' => $this->l10n->t('Delete'),
				// TRANSLATORS: Button that takes the pad of a vanished file
				// off the list and leaves it in Etherpad.
				'vanished_forget_one' => $this->l10n->t('Forget'),
				// TRANSLATORS: Read out by screen readers in place of the label
				// of the "Delete" button, which marks the pad for deletion;
				// {pad} is the pad's ID in Etherpad. Use the same word as for
				// that button.
				'vanished_delete_label' => $this->l10n->t('Delete pad {pad}'),
				// TRANSLATORS: Read out by screen readers in place of the label
				// of the "Forget" button, which takes the pad off the list and
				// leaves it in Etherpad; {pad} is the pad's ID in Etherpad. Use
				// the same word as for that button.
				'vanished_forget_label' => $this->l10n->t('Forget pad {pad}'),
				// TRANSLATORS: {pad} is the ID of the pad in Etherpad.
				'delete_vanished_one_confirm' => $this->l10n->t('Delete the pad {pad}? Etherpad deletes it for good.'),
				// TRANSLATORS: {pad} is the ID of the pad in Etherpad.
				'forget_vanished_confirm' => $this->l10n->t('Take {pad} off this list and leave it in Etherpad? The app never cleans it up after that, and anyone with its link can still open it.'),
				// TRANSLATORS: To forget a pad is what the "Forget" button
				// does: the app takes the pad off its list and leaves it in
				// Etherpad. Use the same word as for that button.
				'forget_vanished_failed' => $this->l10n->t('Could not forget the pad of the vanished file. The app may have forgotten it already: check the list again.'),
				'delete_vanished_one_running' => $this->l10n->t('Marking the pad for deletion...'),
				// TRANSLATORS: To forget a pad is what the "Forget" button
				// does: the app takes the pad off its list and leaves it in
				// Etherpad. Use the same word as for that button.
				'forget_vanished_running' => $this->l10n->t('Forgetting the pad...'),
				'etherpad_base_url' => $this->l10n->t('Etherpad base URL'),
				'etherpad_api_url' => $this->l10n->t('Etherpad API URL (optional)'),
				'etherpad_api_url_hint' => $this->l10n->t('Optional internal URL for server-side API calls. Leave empty to use the Etherpad base URL.'),
				'etherpad_cookie_domain' => $this->l10n->t('Etherpad session cookie domain'),
				'etherpad_cookie_domain_hint' => $this->l10n->t('Required for protected pads unless Nextcloud and Etherpad run on the same host: the session cookie must be valid for both. Auto-filled from the two hosts when they share a parent domain. Leave empty for a host-only cookie.'),
				'etherpad_api_key' => $this->l10n->t('Etherpad API key'),
				'detected_api_version' => $this->l10n->t('Detected API version:'),
				'copy_interval' => $this->l10n->t('.pad file sync interval (seconds)'),
				'copy_interval_hint' => $this->l10n->t('Controls how often pad content is copied from Etherpad into the .pad file while the pad is open.'),
				// TRANSLATORS: A pad type, named so throughout the app: only
				// people who may open the pad's .pad file in Nextcloud can
				// open the pad.
				'enable_protected_pads' => $this->l10n->t('Protected pads'),
				'enable_protected_pads_hint' => $this->l10n->t('Only people who can open the .pad file in Nextcloud can open the pad. Created as Etherpad group pads, which require a session issued by Nextcloud.'),
				// TRANSLATORS: A pad type, named so throughout the app: anyone
				// with the pad's link can open it.
				'enable_public_pads' => $this->l10n->t('Public pads'),
				'enable_public_pads_hint' => $this->l10n->t('Anyone with the pad link can open it, without a Nextcloud account. Created as ordinary Etherpad pads.'),
				'pad_types_none_hint' => $this->l10n->t('With both types switched off, no new pads can be created. Existing pads keep working.'),
				// TRANSLATORS: Ownpad is the name of another Nextcloud app;
				// keep it.
				'allow_legacy_protected_import' => $this->l10n->t('Allow importing protected pads from legacy Ownpad files'),
				// TRANSLATORS: Hint under the setting "Allow importing
				// protected pads from legacy Ownpad files"; "this" is that
				// setting. The groups are Etherpad groups, not Nextcloud's user
				// groups: a hand-written .pad file could open the pads of a
				// group that something other than this Nextcloud created on the
				// same Etherpad server.
				'allow_legacy_protected_import_hint' => $this->l10n->t('Safe only where this Nextcloud alone creates group pads on your Etherpad server. Anywhere else, a hand-written .pad file can reach another group while this is on.'),
				'delete_pad_with_file' => $this->l10n->t('Delete the Etherpad pad when its .pad file is deleted permanently'),
				// TRANSLATORS: "Past it" means deleted without going through
				// the trash; "with its account" means deleted along with the
				// account that owns the file. Ownpad is the name of another
				// Nextcloud app; keep it.
				'delete_pad_with_file_hint' => $this->l10n->t('The trash keeps a pad. If enabled, the pad is deleted once its file is deleted permanently: from the trash, past it, or with its account. A public pad imported from a .pad file in Ownpad\'s format stays in Etherpad.'),
				'allow_external_pads' => $this->l10n->t('Allow linking external public pads'),
				'external_allowlist' => $this->l10n->t('External Etherpad host allowlist (optional)'),
				'external_allowlist_hint' => $this->l10n->t('Add trusted Etherpad hostnames or HTTPS origins. Leave empty only if all public HTTPS hosts should be trusted.'),
				// TRANSLATORS: Label of a field for the websites that may show
				// the app's pad pages inside their own. An origin is a
				// website's address without a path, such as
				// https://example.org.
				'trusted_embed_origins' => $this->l10n->t('Trusted embed origins (optional)'),
				// TRANSLATORS: Keep /embed/by-id, /embed/create-by-parent,
				// REMOTE_USER and etherpad_session_cookie_samesite=none as they are.
				// A registrable domain is the domain someone registers, such as
				// example.org; cloud.example.org and intranet.example.org share it.
				'trusted_embed_origins_hint' => $this->l10n->t('Absolute https origins allowed to embed the /embed/by-id and /embed/create-by-parent routes. Leave empty to disable external embedding. An origin on another registrable domain also needs Nextcloud to authenticate without a cookie (proxy REMOTE_USER, Kerberos, SAML in environment mode) and the app setting etherpad_session_cookie_samesite=none; without both, the embedded pad has no Etherpad session.'),
				'save_button' => $this->l10n->t('Save settings'),
				'health_button' => $this->l10n->t('Test Etherpad connection'),
				// TRANSLATORS: Button that looks for pads whose .pad file is
				// gone.
				'consistency_button' => $this->l10n->t('Consistency check'),
				// TRANSLATORS: Button that starts deleting the pads waiting for
				// deletion now, instead of leaving them to the background job.
				'settle_pending_button' => $this->l10n->t('Check pending pads'),
				// TRANSLATORS: {count} is the number of pads that "Check pending
				// pads" works through. Use the same translation for "pending
				// pads" as in that button.
				'pending_delete_label' => $this->l10n->t('Pending pads: {count}'),
				'saving' => $this->l10n->t('Saving settings...'),
				'saved' => $this->l10n->t('Settings saved.'),
				'checking' => $this->l10n->t('Testing Etherpad connection...'),
				// TRANSLATORS: Shown while the "Check pending pads" button runs.
				'settle_running' => $this->l10n->t('Checking pending pads...'),
				'consistency_running' => $this->l10n->t('Running consistency check...'),
				'consistency_ok' => $this->l10n->t('Consistency check successful. No issues found.'),
				'request_failed' => $this->l10n->t('Request failed.'),
				'logged_out' => $this->l10n->t('Your session has ended. Reload the page to log in again.'),
				'stale_token' => $this->l10n->t('Reload the page and try again.'),
				'saving_failed' => $this->l10n->t('Failed to save settings.'),
				'health_failed' => $this->l10n->t('Etherpad connection test failed.'),
				'consistency_failed' => $this->l10n->t('Consistency check failed.'),
				'settle_failed' => $this->l10n->t('Pending pad check failed.'),
			],
		]);
	}

	public function getSection(): string {
		return 'etherpad_nextcloud_pads';
	}

	public function getPriority(): int {
		return 10;
	}
}
