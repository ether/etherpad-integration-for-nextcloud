<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Copyright (c) 2026 Jacob Bühler
 */

namespace OCA\EtherpadNextcloud\Service;

use OCA\EtherpadNextcloud\Exception\BindingException;
use OCA\EtherpadNextcloud\Exception\EtherpadClientException;
use OCA\EtherpadNextcloud\Exception\PadLostException;
use OCA\EtherpadNextcloud\Exception\PadFileFormatException;
use OCA\EtherpadNextcloud\Util\FederatedShare;
use OCA\EtherpadNextcloud\Util\PathNormalizer;
use OCP\Files\File;
use OCP\Files\NotFoundException;
use OCP\Lock\LockedException;

class PadOpenService {
	public function __construct(
		private PadFileService $padFileService,
		private PathNormalizer $padPaths,
		private UserNodeResolver $userNodeResolver,
		private PadFileLockRetryService $lockRetryService,
		private BindingService $bindingService,
		private EtherpadClient $etherpadClient,
		private ManagedPadLifecycle $padLifecycle,
		private ExternalPadExportFetcher $externalPadExportFetcher,
		private PadSessionService $padSessionService,
	) {
	}

	/**
	 * @throws NotFoundException
	 */
	public function openByPath(string $uid, string $displayName, string $file): PadOpenTarget {
		$path = $this->padPaths->normalizeViewerFilePath($file);
		if ($path === '') {
			throw new \InvalidArgumentException('Invalid file path.');
		}
		$node = $this->userNodeResolver->resolveUserFileNodeByPath($uid, $path);
		$absolutePath = $this->userNodeResolver->toUserAbsolutePath($uid, $node);
		return $this->openNode($uid, $displayName, $node, $absolutePath);
	}

	/**
	 * @throws NotFoundException
	 */
	public function openById(string $uid, string $displayName, int $fileId): PadOpenTarget {
		$node = $this->userNodeResolver->resolveUserFileNodeById($uid, $fileId);
		$absolutePath = $this->userNodeResolver->toUserAbsolutePath($uid, $node);
		return $this->openNode($uid, $displayName, $node, $absolutePath);
	}

	/**
	 * @throws BindingException PadLostException when Etherpad has lost the pad
	 * @throws EtherpadClientException
	 * @throws LockedException
	 * @throws PadFileFormatException
	 */
	private function openNode(string $uid, string $displayName, File $node, string $absolutePath): PadOpenTarget {
		$content = $this->lockRetryService->readContentWithOpenLockRetry($node);
		$fileId = (int)$node->getId();
		if ($fileId <= 0) {
			throw new \RuntimeException('Could not resolve file ID.');
		}

		$pad = $this->padFileService->readPad($content);
		// Not "what the share granted": this is the update permission bit
		// on the file as this user sees it — `(permissions & UPDATE)` —
		// which the share and the mount both feed into. It is not a lock
		// check; Nextcloud treats locks separately, and so does the sync
		// path here.
		//
		// It is the right question anyway, though not because edits would
		// be lost — Etherpad stores the pad itself, and a failed sync
		// leaves a stale copy here rather than lost text. The point is
		// narrower: without write permission in Nextcloud, this open may
		// not issue a session that writes on the pad server.
		$mayWrite = $node->isUpdateable();
		if (FederatedShare::keepsPad($node, $pad)) {
			return $this->federatedTarget($absolutePath, $fileId, $pad, $mayWrite);
		}
		$this->bindingService->assertTextMatchesRow($fileId, $pad->padId, $pad->accessMode, $pad->isExternal);

		return $this->buildOpenContext($uid, $displayName, $absolutePath, $fileId, $pad, $mayWrite);
	}

	private function buildOpenContext(
		string $uid,
		string $displayName,
		string $path,
		int $fileId,
		ParsedPadFile $pad,
		// Deliberately without a default: a caller that forgets this grants
		// edit access, and nothing would fail to say so.
		bool $mayWrite
	): PadOpenTarget {
		$padId = $pad->padId;
		$accessMode = $pad->accessMode;
		$isExternal = $pad->isExternal;

		$externalPadUrl = $isExternal ? $pad->externalPadUrl() : '';

		// Before any address is built. A protected pad without write
		// permission gets no address of any kind, so this should not depend
		// on the pad server being reachable to say so — and the URL built
		// here would only be discarded.
		if (!$mayWrite && $accessMode === BindingService::ACCESS_PROTECTED) {
			return $this->readOnlyViewTarget($path, $fileId, $padId);
		}

		// Etherpad may have lost the pad: without a word, a public pad's
		// address would bring back an empty one, and a protected pad's
		// session a page that says nothing. The file's own content is what
		// is left, and someone who may write the file can make a new pad
		// from it. A reader is shown what the pad server has, as ever. Only
		// a definite answer stops the open.
		if (!$isExternal && $mayWrite && $this->padLifecycle->isKnownLost($padId, $accessMode, $pad)) {
			throw new PadLostException('Etherpad has lost the pad of this file.');
		}

		$originalPadUrl = '';

		if ($isExternal) {
			$normalized = $this->externalPadExportFetcher->normalizeAndValidateExternalPublicPadUrl($externalPadUrl);
			$effectivePadUrl = $normalized['pad_url'];
			$originalPadUrl = $normalized['pad_url'];
		} elseif ($mayWrite) {
			$effectivePadUrl = $this->etherpadClient->buildPadUrl($padId);
		} else {
			// A public pad has no session to withhold: its editable URL lets
			// whoever has it write. A reader gets Etherpad's read-only URL.
			// Where Etherpad cannot name it, the open fails as other calls to
			// it do: this app's own view would ask the same Etherpad for the
			// content.
			$effectivePadUrl = $this->etherpadClient->getReadOnlyPadUrl($padId);
		}

		$cookieHeader = '';
		if ($accessMode === BindingService::ACCESS_PROTECTED) {
			// A user without a display name is shown by their uid.
			$openContext = $this->padSessionService->createProtectedOpenContext($uid, trim($displayName) !== '' ? $displayName : $uid, $padId);
			$url = $openContext['url'];
			$cookieHeader = $this->padSessionService->buildSetCookieHeader($openContext['cookie']);
		} else {
			// Public pads intentionally open without an Etherpad session so
			// Nextcloud user identity is not shared unless protected access needs it.
			$url = $effectivePadUrl;
		}

		return new PadOpenTarget(
			file: $path,
			fileId: $fileId,
			padId: $padId,
			accessMode: $accessMode,
			padUrl: $effectivePadUrl,
			isExternal: $isExternal,
			originalPadUrl: $originalPadUrl,
			url: $url,
			cookieHeader: $cookieHeader,
			isReadOnlyView: false,
			mayWrite: $mayWrite,
		);
	}

	/**
	 * A pad of the Nextcloud the file is shared from, shown as a pad on
	 * another server. Nothing here writes to it, so `mayWrite` is false. A
	 * public pad's link edits it, so it goes only to one who may write the
	 * file.
	 */
	private function federatedTarget(string $path, int $fileId, ParsedPadFile $pad, bool $mayWriteFile): PadOpenTarget {
		$padUrl = $mayWriteFile ? $this->externalPadExportFetcher->publicPadLink($pad, $this->etherpadClient->getConfiguredOrigin()) : '';
		return new PadOpenTarget(
			file: $path,
			fileId: $fileId,
			padId: $pad->padId,
			accessMode: $pad->accessMode,
			padUrl: $padUrl,
			isExternal: $padUrl !== '',
			originalPadUrl: $padUrl,
			url: $padUrl,
			cookieHeader: '',
			isReadOnlyView: $padUrl === '',
			mayWrite: false,
		);
	}

	/**
	 * What a reader of a protected pad gets: no address of any kind.
	 *
	 * `padUrl` is emptied too. The response ships it as `pad_url`, and
	 * handing back the editable address under a second key would undo the
	 * withholding. The content arrives over the separate content endpoint,
	 * which never discloses an address either.
	 *
	 * Only reached for pads this app holds itself, so there is no external
	 * URL to carry.
	 */
	private function readOnlyViewTarget(string $path, int $fileId, string $padId): PadOpenTarget {
		return new PadOpenTarget(
			file: $path,
			fileId: $fileId,
			padId: $padId,
			accessMode: BindingService::ACCESS_PROTECTED,
			padUrl: '',
			isExternal: false,
			originalPadUrl: '',
			url: '',
			cookieHeader: '',
			isReadOnlyView: true,
			mayWrite: false,
		);
	}

}
