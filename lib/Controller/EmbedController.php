<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * Copyright (c) 2026 Jacob Bühler
 */

namespace OCA\EtherpadNextcloud\Controller;

use OCA\EtherpadNextcloud\Exception\NotAPadFileException;
use OCA\EtherpadNextcloud\Exception\PadParentFolderNotWritableException;
use OCA\EtherpadNextcloud\Exception\UnauthorizedRequestException;
use OCA\EtherpadNextcloud\Service\EmbedResponseBuilder;
use OCA\EtherpadNextcloud\Service\UserNodeResolver;
use OCA\EtherpadNextcloud\Util\PadFileType;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;

/**
 * @psalm-api
 */
class EmbedController extends Controller {
	use ReadsPositiveIds;

	public function __construct(
		string $appName,
		IRequest $request,
		private IUserSession $userSession,
		private IURLGenerator $urlGenerator,
		private IL10N $l10n,
		private EmbedResponseBuilder $responseBuilder,
		private UserNodeResolver $userNodeResolver,
		private EmbedControllerErrorMapper $errors,
	) {
		parent::__construct($appName, $request);
	}

	#[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
	#[\OCP\AppFramework\Http\Attribute\NoCSRFRequired]
	public function showById(mixed $fileId): TemplateResponse {
		return $this->errors->runForTemplate(
			function () use ($fileId): array {
				$user = $this->requireUser();
				$id = $this->requirePositiveInt($fileId, $this->l10n->t('Invalid file ID.'));
				$fileNode = $this->userNodeResolver->resolveUserFileNodeById($user->getUID(), $id);
				if (!PadFileType::isPad($fileNode->getName())) {
					throw new NotAPadFileException($this->l10n->t('Selected file is not a .pad file.'));
				}
				return ['file_id' => $id];
			},
			fn(array $resolved): TemplateResponse => $this->responseBuilder->build('embed', [
				'file_id' => $resolved['file_id'],
				'open_by_id_url' => $this->urlGenerator->linkToRoute($this->appName . '.padSession.openById'),
				'initialize_by_id_url_template' => $this->urlGenerator->linkToRoute(
					$this->appName . '.padSession.initializeById',
					['fileId' => '__FILE_ID__']
				),
				'recover_url_template' => $this->urlGenerator->linkToRoute(
					$this->appName . '.padLifecycle.recoverByFileId',
					['fileId' => '__FILE_ID__']
				),
				'find_original_url_template' => $this->urlGenerator->linkToRoute(
					$this->appName . '.padLifecycle.findOriginalByFileId',
					['fileId' => '__FILE_ID__']
				),
				'l10n' => [
					'loading' => $this->l10n->t('Loading pad...'),
					'error_title' => $this->l10n->t('Could not open pad'),
					'content_empty' => $this->l10n->t('This pad is still empty.'),
					'content_empty_file' => $this->l10n->t('This file contains no saved pad content.'),
					'content_loading' => $this->l10n->t('Loading pad content...'),
					'content_error' => $this->l10n->t('Could not load the pad content.'),
					'content_no_url' => $this->l10n->t('The server did not say where to load this pad from.'),
					'content_retry' => $this->l10n->t('Try again'),
					// TRANSLATORS: Button that reloads the content of a pad
					// that is shown read-only.
					'content_refresh' => $this->l10n->t('Refresh'),
					// TRANSLATORS: Label of the button that loads the read-only pad
					// content again, while it loads.
					'content_refreshing' => $this->l10n->t('Refreshing...'),
					// TRANSLATORS: Button that opens the pad, whose content is
					// shown here read-only, in a new tab on the Etherpad server
					// it lives on, where it can be edited.
					'external_link' => $this->l10n->t('Edit pad'),
					// TRANSLATORS: Shown while looking for another .pad file
					// in Nextcloud that is linked to the pad this file names.
					'recovery_checking' => $this->l10n->t('Checking for the original .pad file...'),
					'recovery_copy_body' => $this->l10n->t('This file looks like a copy of an existing .pad file in your account. Open the original to keep editing the linked pad, or create a new pad to fork the content stored in this file.'),
					'recovery_orphan_body' => $this->l10n->t("We couldn't find a matching pad in this Nextcloud. You can create a new pad from the text stored in this file; from then on, opening this file will load the new pad."),
					'recovery_open_original' => $this->l10n->t('Open the original .pad file'),
					'recovery_create_new' => $this->l10n->t('Create new pad from this file'),
					'recovery_creating' => $this->l10n->t('Creating new pad...'),
					'unanswered' => $this->l10n->t('Nextcloud did not answer. Check your connection and try again.'),
					'request_failed' => $this->l10n->t('Request failed.'),
					'initialize_failed' => $this->l10n->t('Could not initialize .pad file.'),
					'recovery_failed' => $this->l10n->t('Could not recover pad from this file.'),
					'incomplete_config' => $this->l10n->t('Embed configuration is incomplete.'),
					'too_many' => $this->l10n->t('Too many requests. Try again later.'),
					// TRANSLATORS: This page sits inside another website,
					// where Nextcloud's login cannot open.
					'logged_out' => $this->l10n->t('Your Nextcloud session has ended. Log in to Nextcloud again, then reload this page.'),
					'stale_token' => $this->l10n->t('Reload the page and try again.'),
					// TRANSLATORS: Button that loads the whole page again.
					'reload' => $this->l10n->t('Reload page'),
				],
			]),
			errorTitle: $this->l10n->t('Could not open pad'),
		);
	}

	#[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
	#[\OCP\AppFramework\Http\Attribute\NoCSRFRequired]
	public function createByParent(mixed $parentFolderId): TemplateResponse {
		return $this->errors->runForTemplate(
			function () use ($parentFolderId): array {
				$user = $this->requireUser();
				$id = $this->requirePositiveInt($parentFolderId, $this->l10n->t('Invalid parent folder ID.'));
				$parentFolder = $this->userNodeResolver->resolveUserFolderNodeById($user->getUID(), $id);
				PadParentFolderNotWritableException::unlessCreatable($parentFolder);
				return ['parent_folder_id' => $id];
			},
			fn(array $resolved): TemplateResponse => $this->responseBuilder->build('embed-create', [
				'parent_folder_id' => $resolved['parent_folder_id'],
				'create_by_parent_url' => $this->urlGenerator->linkToRoute($this->appName . '.padCreate.createByParent'),
				'l10n' => [
					'loading' => $this->l10n->t('Creating new pad...'),
					'error_title' => $this->l10n->t('Could not create pad'),
					'missing_name' => $this->l10n->t('Pad name is required.'),
					'invalid_access_mode' => $this->l10n->t('Invalid access mode.'),
					'incomplete_config' => $this->l10n->t('Embed configuration is incomplete.'),
					'not_embedded' => $this->l10n->t('This page creates a pad only inside the page that embeds it.'),
					'unanswered' => $this->l10n->t('Nextcloud did not answer. The pad may have been created anyway; look in the folder before you try again.'),
					'failed' => $this->l10n->t('Pad creation failed.'),
					'no_url' => $this->l10n->t('The server did not say where to load this pad from.'),
					'too_many' => $this->l10n->t('Too many requests. Try again later.'),
					'logged_out' => $this->l10n->t('Your Nextcloud session has ended. Log in to Nextcloud again, then reload this page.'),
					'stale_token' => $this->l10n->t('Reload the page and try again.'),
				],
			]),
			errorTitle: $this->l10n->t('Could not create pad'),
			notFoundMessage: $this->l10n->t('Cannot find the selected parent folder.'),
		);
	}

	private function requireUser(): IUser {
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new UnauthorizedRequestException();
		}
		return $user;
	}
}
