<?php
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * Copyright (c) 2026 Jacob Bühler
 */
?>
<?php $docCssUrl = link_to('etherpad_nextcloud', 'css/pad-document.css') . '?v=' . rawurlencode((string)filemtime(__DIR__ . '/../css/pad-document.css')); ?>
<?php $embedCssUrl = link_to('etherpad_nextcloud', 'css/embed.css') . '?v=' . rawurlencode((string)filemtime(__DIR__ . '/../css/embed.css')); ?>
<?php $embedJsUrl = link_to('etherpad_nextcloud', 'js/etherpad_nextcloud-embed-main.mjs') . '?v=' . rawurlencode((string)filemtime(__DIR__ . '/../js/etherpad_nextcloud-embed-main.mjs')); ?>
<link rel="stylesheet" href="<?php p($docCssUrl); ?>">
<link rel="stylesheet" href="<?php p($embedCssUrl); ?>">
<script nonce="<?php p((string)$_['cspNonce']); ?>" type="module" src="<?php p($embedJsUrl); ?>"></script>
<div id="etherpad-nextcloud-embed"
	class="epnc-embed"
	data-file-id="<?php p((string)$_['file_id']); ?>"
	data-open-by-id-url="<?php p((string)$_['open_by_id_url']); ?>"
	data-initialize-by-id-url-template="<?php p((string)$_['initialize_by_id_url_template']); ?>"
	data-recover-url-template="<?php p((string)($_['recover_url_template'] ?? '')); ?>"
	data-find-original-url-template="<?php p((string)($_['find_original_url_template'] ?? '')); ?>"
	data-request-token="<?php p((string)($_['requesttoken'] ?? '')); ?>"
	data-trusted-origins="<?php p(implode(' ', array_map('strval', $_['trusted_embed_origins'] ?? []))); ?>"
	data-l10n-content-empty="<?php p((string)($_['l10n']['content_empty'] ?? 'This pad is still empty.')); ?>"
	data-l10n-content-empty-file="<?php p((string)($_['l10n']['content_empty_file'] ?? 'This file contains no saved pad content.')); ?>"
	data-l10n-content-loading="<?php p((string)($_['l10n']['content_loading'] ?? 'Loading pad content...')); ?>"
	data-l10n-content-error="<?php p((string)($_['l10n']['content_error'] ?? 'Could not load the pad content.')); ?>"
	data-l10n-content-no-url="<?php p((string)($_['l10n']['content_no_url'] ?? 'The server did not say where to load this pad from.')); ?>"
	data-l10n-content-retry="<?php p((string)($_['l10n']['content_retry'] ?? 'Try again')); ?>"
	data-l10n-content-refresh="<?php p((string)($_['l10n']['content_refresh'] ?? 'Refresh')); ?>"
	data-l10n-content-refreshing="<?php p((string)($_['l10n']['content_refreshing'] ?? 'Refreshing...')); ?>"
	data-l10n-external-link="<?php p((string)($_['l10n']['external_link'] ?? 'Edit pad')); ?>"
	data-l10n-recovery-checking="<?php p((string)($_['l10n']['recovery_checking'] ?? 'Checking for the original .pad file...')); ?>"
	data-l10n-recovery-copy-body="<?php p((string)($_['l10n']['recovery_copy_body'] ?? '')); ?>"
	data-l10n-recovery-orphan-body="<?php p((string)($_['l10n']['recovery_orphan_body'] ?? '')); ?>"
	data-l10n-recovery-open-original="<?php p((string)($_['l10n']['recovery_open_original'] ?? 'Open the original .pad file')); ?>"
	data-l10n-recovery-create-new="<?php p((string)($_['l10n']['recovery_create_new'] ?? 'Create new pad from this file')); ?>"
	data-l10n-recovery-creating="<?php p((string)($_['l10n']['recovery_creating'] ?? 'Creating new pad...')); ?>"
	data-l10n-unanswered="<?php p((string)($_['l10n']['unanswered'] ?? 'Nextcloud did not answer. Check your connection and try again.')); ?>"
	data-l10n-request-failed="<?php p((string)$_['l10n']['request_failed']); ?>"
	data-l10n-initialize-failed="<?php p((string)$_['l10n']['initialize_failed']); ?>"
	data-l10n-recovery-failed="<?php p((string)$_['l10n']['recovery_failed']); ?>"
	data-l10n-incomplete-config="<?php p((string)$_['l10n']['incomplete_config']); ?>"
	data-l10n-too-many="<?php p((string)$_['l10n']['too_many']); ?>"
	data-l10n-logged-out="<?php p((string)$_['l10n']['logged_out']); ?>"
	data-l10n-stale-token="<?php p((string)$_['l10n']['stale_token']); ?>"
	data-l10n-reload="<?php p((string)$_['l10n']['reload']); ?>">
	<div class="epnc-embed__loading" data-epnc-embed-loading>
		<?php p((string)$_['l10n']['loading']); ?>
	</div>
	<div class="epnc-embed__error" data-epnc-embed-error hidden>
		<h2 class="epnc-embed__error-title"><?php p((string)$_['l10n']['error_title']); ?></h2>
		<p class="epnc-embed__error-message" data-epnc-embed-error-message role="alert"></p>
		<div class="epnc-embed__error-actions" data-epnc-embed-error-actions></div>
	</div>
	<div class="epnc-embed__recovery" data-epnc-embed-recovery hidden>
		<h2 class="epnc-embed__recovery-title"><?php p((string)$_['l10n']['error_title']); ?></h2>
		<p class="epnc-embed__recovery-message" data-epnc-embed-recovery-message role="alert"></p>
		<p class="epnc-embed__recovery-body" data-epnc-embed-recovery-body></p>
		<div class="epnc-embed__recovery-actions" data-epnc-embed-recovery-actions></div>
	</div>
	<iframe class="epnc-embed__iframe" data-epnc-embed-iframe title="Etherpad" referrerpolicy="no-referrer" hidden></iframe>
</div>
