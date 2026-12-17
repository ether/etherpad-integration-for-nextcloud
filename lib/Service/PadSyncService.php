<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Copyright (c) 2026 Jacob Bühler
 */

namespace OCA\EtherpadNextcloud\Service;

use OCA\EtherpadNextcloud\Exception\NotAPadFileException;
use OCA\EtherpadNextcloud\Exception\PadFileLockRetryExhaustedException;
use OCA\EtherpadNextcloud\Exception\PadFileNotWritableException;
use OCA\EtherpadNextcloud\Exception\PadLostException;
use OCA\EtherpadNextcloud\Exception\PadOnFederatedShareException;
use OCA\EtherpadNextcloud\Util\PadFileType;
use OCA\EtherpadNextcloud\Util\SafeError;
use OCP\Files\File;
use OCP\Files\NotFoundException;
use Psr\Log\LoggerInterface;

class PadSyncService {
	public const STATUS_UNCHANGED = 'unchanged';
	public const STATUS_UPDATED = 'updated';
	public const STATUS_LOCKED = 'locked';
	public const STATUS_SYNCED = 'synced';
	public const STATUS_OUT_OF_SYNC = 'out_of_sync';
	public const STATUS_UNAVAILABLE = 'unavailable';
	/** Not run: a viewer's timed sync, and another timed sync tried within the last half interval, or another sync looked at the file (RecentSyncs). */
	public const STATUS_DEFERRED = 'deferred';

	public function __construct(
		private PadFileService $padFileService,
		private UserNodeResolver $userNodeResolver,
		private PadFileLockRetryService $lockRetryService,
		private PadSyncLock $syncLock,
		private BindingService $bindingService,
		private EtherpadClient $etherpadClient,
		private ExternalPadExportFetcher $externalPadExportFetcher,
		private RecentSyncs $recentSyncs,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @param bool $periodic sent on a viewer's timer, and paced (RecentSyncs); $force wins over it
	 * @throws NotFoundException
	 * @throws NotAPadFileException
	 * @throws PadFileNotWritableException for a reader who may not change the file, before Etherpad is asked
	 * @throws PadLostException when Etherpad made the pad anew in place of the file's
	 * @throws PadOnFederatedShareException
	 */
	public function syncById(string $uid, int $fileId, bool $force, bool $periodic = false): PadSyncResult {
		$node = $this->userNodeResolver->resolveUserFileNodeById($uid, $fileId);
		$absolutePath = $this->userNodeResolver->toUserAbsolutePath($uid, $node);
		self::refuseUnlessSyncable($node);
		$paced = $periodic && !$force;
		if ($paced && !$this->recentSyncs->claim($fileId)) {
			return $this->deferred($fileId);
		}

		// One sync of the file at a time (PadSyncLock); one that waits in
		// vain answers as for a locked file.
		try {
			$result = $this->syncLock->hold($fileId, fn (): PadSyncResult => $this->syncHeld($node, $fileId, $absolutePath, $force));
		} catch (PadFileLockRetryExhaustedException $e) {
			return $this->lockedSyncResponse('Pad sync not run: the file\'s sync lock stayed taken through every wait', $e, $fileId, $absolutePath, '', '', false, $force);
		}
		// After a look that went through, not after one that failed: that may
		// have failed for its caller alone, and a timed sync may then try what
		// it could not. Nor after a timed sync: its claim, from its start,
		// holds the others off already, and a note from its end could hold
		// off its own viewer's next one.
		if (!$paced && ($result->status === self::STATUS_UPDATED || $result->status === self::STATUS_UNCHANGED)) {
			$this->recentSyncs->note($fileId);
		}
		return $result;
	}

	/**
	 * @throws NotAPadFileException
	 * @throws PadFileNotWritableException
	 */
	private static function refuseUnlessSyncable(File $node): void {
		if (!PadFileType::isPad($node->getName())) {
			throw new NotAPadFileException('Selected file is not a .pad file.');
		}
		PadFileNotWritableException::unlessUpdateable($node);
	}

	private function deferred(int $fileId): PadSyncResult {
		return new PadSyncResult(
			status: self::STATUS_DEFERRED,
			fileId: $fileId,
			padId: '',
			external: false,
			forced: false,
		);
	}

	/**
	 * @throws PadLostException
	 * @throws PadOnFederatedShareException
	 */
	private function syncHeld(File $node, int $fileId, string $absolutePath, bool $force): PadSyncResult {
		$padId = '';
		$accessMode = '';
		$isExternal = false;

		try {
			$pad = $this->padFileService->readPad($this->lockRetryService->readContentWithSyncLockRetry($node));
			$padId = $pad->padId;
			$accessMode = $pad->accessMode;
			$isExternal = $pad->isExternal;
			PadOnFederatedShareException::unlessHeldHere($node, $pad);
			$this->bindingService->assertTextMatchesRow($fileId, $padId, $accessMode, $isExternal);

			if ($isExternal) {
				return $this->syncExternalPad($node, $fileId, $pad, $force);
			}

			return $this->syncInternalPad($node, $fileId, $pad, $force);
		} catch (PadFileLockRetryExhaustedException $e) {
			return $this->lockedSyncResponse('Pad sync not run: the .pad file stayed locked through every wait', $e, $fileId, $absolutePath, $padId, $accessMode, $isExternal, $force);
		}
		// Anything else reaches the error mapper, which reports it once.
	}

	/**
	 * Only someone who may sync the file may ask for its sync status.
	 *
	 * @throws NotFoundException
	 * @throws NotAPadFileException
	 * @throws PadFileNotWritableException
	 * @throws PadOnFederatedShareException
	 */
	public function syncStatusById(string $uid, int $fileId): PadSyncStatus {
		$node = $this->userNodeResolver->resolveUserFileNodeById($uid, $fileId);
		self::refuseUnlessSyncable($node);

		$pad = $this->padFileService->readPad((string)$node->getContent());
		$padId = $pad->padId;
		PadOnFederatedShareException::unlessHeldHere($node, $pad);
		$this->bindingService->assertTextMatchesRow($fileId, $pad->padId, $pad->accessMode, $pad->isExternal);
		if ($pad->isExternal) {
			return new PadSyncStatus(
				status: self::STATUS_UNAVAILABLE,
				inSync: null,
				reason: 'external_no_revision',
			);
		}

		$currentRev = $this->etherpadClient->getRevisionsCount($padId);
		$snapshotRev = $pad->snapshotRev;
		$inSync = $snapshotRev >= $currentRev;

		return new PadSyncStatus(
			status: $inSync ? self::STATUS_SYNCED : self::STATUS_OUT_OF_SYNC,
			inSync: $inSync,
			snapshotRev: $snapshotRev,
			currentRev: $currentRev,
		);
	}

	private function syncExternalPad(
		File $node,
		int $fileId,
		ParsedPadFile $pad,
		bool $force,
	): PadSyncResult {
		$padId = $pad->padId;
		$padUrl = $pad->externalPadUrl();
		// External sync already performs a live upstream text fetch on every call.
		// force=1 therefore only marks caller intent while preserving the no-blind-rewrite invariant.
		$external = $this->externalPadExportFetcher->normalizeAndFetchExternalPublicPadText($padUrl);
		$text = $external['text'];

		$existingText = $this->padFileService->getSnapshotPartsFromBody($pad->body())['text'];
		if ($existingText === $text) {
			return new PadSyncResult(
				status: self::STATUS_UNCHANGED,
				fileId: $fileId,
				padId: $padId,
				external: true,
				forced: $force,
			);
		}

		$previousRev = $pad->snapshotRev;
		$nextRev = max(0, $previousRev + 1);
		$updatedContent = $this->padFileService->withExportSnapshot($pad, new PadSnapshot($text, '', $nextRev));
		// The fetch takes a while, and a row made meanwhile wins over this text.
		$lockRetries = $this->lockRetryService->putContentWithSyncLockRetry(
			$node,
			$updatedContent,
			fn () => $this->bindingService->assertTextMatchesRow($fileId, $padId, $pad->accessMode, $pad->isExternal),
		);

		return new PadSyncResult(
			status: self::STATUS_UPDATED,
			fileId: $fileId,
			padId: $padId,
			external: true,
			forced: $force,
			snapshotRev: $nextRev,
			lockRetries: $lockRetries,
		);
	}

	private function syncInternalPad(
		File $node,
		int $fileId,
		ParsedPadFile $pad,
		bool $force,
	): PadSyncResult {
		$padId = $pad->padId;
		$currentRev = $this->etherpadClient->getRevisionsCount($padId);
		$snapshotRev = $pad->snapshotRev;
		if (!$force && $snapshotRev >= $currentRev) {
			return new PadSyncResult(
				status: self::STATUS_UNCHANGED,
				fileId: $fileId,
				padId: $padId,
				external: false,
				forced: false,
				snapshotRev: $snapshotRev,
				currentRev: $currentRev,
			);
		}

		$text = $this->etherpadClient->getText($padId);
		$html = $this->etherpadClient->getHTML($padId);
		if ($force && $snapshotRev >= $currentRev) {
			// force=1 bypasses the cheap revision short-circuit and performs a live content re-check.
			$existing = $this->padFileService->getSnapshotPartsFromBody($pad->body());
			if ($existing['text'] === $text && $existing['html'] === $html) {
				return new PadSyncResult(
					status: self::STATUS_UNCHANGED,
					fileId: $fileId,
					padId: $padId,
					external: false,
					forced: true,
					snapshotRev: $snapshotRev,
					currentRev: $currentRev,
				);
			}
		}

		// A pad Etherpad made anew in place of the file's - at revision 0,
		// with its default text - is not the file's document, and its text
		// written over the file would leave the saved content to the file's
		// versions: the open would no longer find the pad lost and offer a
		// new pad from the file. Refused, as the open refuses it. Only a
		// forced sync gets this far with such a pad. A pad behind the
		// snapshot that holds a revision still syncs: files a restore in
		// 1.1.0-beta.1 left kept the old pad's revision count, and only a
		// forced sync brings them up to date.
		if (ManagedPadLifecycle::isMadeAnew($currentRev, $text, $pad)) {
			throw new PadLostException('Etherpad has lost the pad of this file.');
		}

		$updatedContent = $this->padFileService->withExportSnapshot($pad, new PadSnapshot($text, $html, $currentRev));
		// With file locking disabled, a restore onto a new pad can rebind the
		// file during the sync. Recheck the binding before every write
		// attempt, including retries, to narrow that race.
		$lockRetries = $this->lockRetryService->putContentWithSyncLockRetry(
			$node,
			$updatedContent,
			fn () => $this->bindingService->assertConsistentMapping($fileId, $padId, $pad->accessMode),
		);

		return new PadSyncResult(
			status: self::STATUS_UPDATED,
			fileId: $fileId,
			padId: $padId,
			external: false,
			forced: $force,
			snapshotRev: $currentRev,
			lockRetries: $lockRetries,
		);
	}

	private function lockedSyncResponse(
		string $message,
		PadFileLockRetryExhaustedException $e,
		int $fileId,
		string $absolutePath,
		string $padId,
		string $accessMode,
		bool $isExternal,
		bool $force,
	): PadSyncResult {
		$lockRetries = $e->getRetryAttempts();
		$this->logger->info($message, [
			'app' => 'etherpad_nextcloud',
			'fileId' => $fileId,
			'path' => $absolutePath,
			'accessMode' => $accessMode,
			'external' => $isExternal,
			'force' => $force,
			'lockRetryAttempts' => $lockRetries,
			...SafeError::context($e->getLockedException()),
		]);

		return new PadSyncResult(
			status: self::STATUS_LOCKED,
			fileId: $fileId,
			padId: $padId,
			external: $isExternal,
			forced: $force,
			lockRetries: $lockRetries,
			retryable: true,
		);
	}
}
