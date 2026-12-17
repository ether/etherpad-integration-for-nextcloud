<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Copyright (c) 2026 Jacob Bühler
 */

namespace OCA\EtherpadNextcloud\Service;

use OCA\EtherpadNextcloud\Exception\BindingNotCreatedException;
use OCA\EtherpadNextcloud\Exception\EtherpadClientException;
use OCA\EtherpadNextcloud\Exception\LifecycleException;
use OCA\EtherpadNextcloud\Exception\NotAPadFileException;
use OCA\EtherpadNextcloud\Exception\PadAlreadyHasBindingException;
use OCA\EtherpadNextcloud\Exception\PadFileFormatException;
use OCA\EtherpadNextcloud\Exception\PadFileLockRetryExhaustedException;
use OCA\EtherpadNextcloud\Exception\PadFileNotWritableException;
use OCA\EtherpadNextcloud\Exception\PadOnFederatedShareException;
use OCA\EtherpadNextcloud\Exception\RunBudgetSpentException;
use OCA\EtherpadNextcloud\Util\FederatedShare;
use OCA\EtherpadNextcloud\Util\PadAccessMode;
use OCA\EtherpadNextcloud\Util\PadFileType;
use OCA\EtherpadNextcloud\Util\PadId;
use OCA\EtherpadNextcloud\Util\SafeError;
use OCP\Files\File;
use OCP\Lock\LockedException;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;

/**
 * A .pad file gets a pad from its own content when it has none any more.
 * The trash leaves a file's pad as it is, so a restore mostly finds it
 * there and does nothing. It makes a new pad from the file's snapshot for
 * a file without a row - its pad went with the trash of an earlier
 * version - and for one whose pad Etherpad lost while the file was away.
 * A new pad's id is never the one the file names, so a file's text cannot
 * point a row at an existing pad.
 *
 * Two ways in: a restore from the trash (restore(), from
 * RestoreFromTrashListener), and the recovery the API offers when an open
 * finds no pad (recoverFromSnapshot(), from PadLifecycleController).
 */
class RestoreService {
	/** Etherpad gave no answer for a restored file's pad: the next open asks again. */
	public const REASON_PRESENCE_UNKNOWN = 'pad_presence_unknown';
	/** The file could not be read, or reads as no `.pad`: its next open reads it again. */
	public const REASON_FILE_UNREADABLE = 'file_unreadable';
	/** A file back with an active row whose pad Etherpad has: taken back as it is. */
	private const REASON_PAD_PRESENT = 'pad_present';
	/** A public pad whose file holds no saved content: nothing to make a new pad from, whatever Etherpad has. */
	private const REASON_NOTHING_SAVED = 'nothing_saved';
	/** A file whose row names another pad than the file: the open's to settle. */
	private const REASON_ROW_NAMES_OTHER_PAD = 'row_names_other_pad';
	/** A file back without a row whose pad another file's row names: a copy, whose open offers the original. */
	private const REASON_COPY = 'copy_of_another_file';
	/** The file moved after the restore read it - deleted again, say - so its row is no longer the restore's to change. */
	private const REASON_FILE_MOVED = 'file_moved';

	/** The file was written after the restore read it: what the new pad holds is no longer what the file holds. */
	private const REASON_FILE_CHANGED = 'file_changed';

	public function __construct(
		private BindingService $bindingService,
		private PadFileService $padFileService,
		private EtherpadClient $etherpadClient,
		private ManagedPadLifecycle $padLifecycle,
		private LoggerInterface $logger,
		private ISecureRandom $secureRandom,
		private ProvisionedPadRollback $provisionedPadRollback,
		private UserNodeResolver $userNodeResolver,
		private PadFileLockRetryService $lockRetry,
		private PadSyncLock $syncLock,
	) {
	}

	/**
	 * A file back from the trash, its pad taken back or made anew. What
	 * fails reaches the caller - the trash listener, which reports it - as
	 * the restore's own failure (LifecycleException), its cause inside; the
	 * paths a recovery shares throw the cause as it is (recoverFromSnapshot()).
	 *
	 * @return array{status: string, reason?: string, old_pad_id?: string, new_pad_id?: string}
	 * @throws LifecycleException
	 */
	public function restore(File $file): array {
		$fileId = $file->getId();
		if (!PadFileType::isPad($file->getName())) {
			return LifecycleResult::skipped('not_pad_file', $fileId, $this->logger);
		}
		// Back on the Nextcloud the file lives on, it is a new file there,
		// which offers its recovery on the next open.
		if (FederatedShare::holds($file)) {
			return LifecycleResult::skipped('on_federated_share', $fileId, $this->logger);
		}

		try {
			$binding = $this->bindingService->findByFileId($fileId);
			if ($binding === null) {
				return $this->restoreFileWithoutRow($file, $fileId);
			}
			if ($binding->state === BindingService::STATE_PENDING_DELETE) {
				// Seen deleted for good, yet back: the deletion did not happen.
				$this->bindingService->transition($fileId, $binding->padId, BindingService::STATE_PENDING_DELETE, BindingService::STATE_ACTIVE);
			}
			return $this->restoreActiveRow($file, $fileId, $binding);
		} catch (LifecycleException $e) {
			throw $e;
		} catch (\Throwable $e) {
			throw LifecycleException::failed('Restore', $e);
		}
	}

	/**
	 * Point the row at the replacement, if it still names the old pad in
	 * the state it was read in. Three outcomes, kept apart: true when this
	 * restore holds the row, false when another flow moved it first, and an
	 * exception when neither can be told - which the caller treats as the
	 * failure it is, so the file is not written on a claim nobody has seen.
	 *
	 * An update can commit and still fail to say so, so a throw is settled
	 * by asking the row. Only a row that names the replacement settles it as
	 * claimed; one that names another pad, or cannot be read, leaves the
	 * claim's own error standing.
	 */
	private function claimForReplacement(int $fileId, string $oldPadId, string $newPadId): bool {
		try {
			return $this->bindingService->rebind($fileId, $oldPadId, BindingService::STATE_ACTIVE, $newPadId, BindingService::STATE_ACTIVE);
		} catch (\Throwable $claimError) {
			try {
				if ($this->bindingService->isBoundTo($fileId, $newPadId)) {
					return true;
				}
			} catch (\Throwable) {
				// No answer either way; the claim's own error says why.
			}
			throw $claimError;
		}
	}

	/**
	 * A pad no row names any more, replaced, that Etherpad has said does not
	 * exist. A public one takes no call; for a protected pad its group can
	 * still be standing with nothing in it, and discardIfPresent() is what
	 * takes an empty group down. Best effort, after the row: the row is
	 * settled, and a group left over is garbage, not a way in - there is no
	 * pad in it for a session to open. On the client's own timeouts, and
	 * waited for; a failure is logged and does not undo the restore.
	 */
	private function discardWhatIsLeftOf(int $fileId, string $padId): void {
		try {
			$this->padLifecycle->discardIfPresent($padId, knownAbsent: true);
		} catch (\Throwable $e) {
			// No row names the pad now, so nothing else leads here.
			$this->logger->warning('Could not remove what was left of a pad that is gone.', [
				'app' => 'etherpad_nextcloud',
				'fileId' => $fileId,
				'padId' => $padId,
				...SafeError::context($e),
			]);
		}
	}

	/**
	 * A new pad holding the file's snapshot, and the `.pad` content naming
	 * it. A seed that fails has the pad taken down (provisionSeeded()); a
	 * later failure here lets it go unless this file's row names it, or
	 * cannot be read to say.
	 *
	 * @return array{string,string} the new pad's id, and the content that names it
	 */
	private function seedFromSnapshot(int $fileId, ParsedPadFile $pad, string $accessMode, string $oldPadId): array {
		$snapshot = $this->padFileService->getSnapshotPartsFromBody($pad->body());
		// Nobody else knows the new pad's id yet to have changed it, so the
		// file records what seeding left as synced.
		[$newPadId, $revisions] = $this->padLifecycle->provisionSeeded(
			$accessMode,
			fn (): string => $this->buildPublicRestorePadId($oldPadId),
			$this->buildProtectedRestorePadName(...),
			$snapshot['text'],
			$snapshot['html'],
			['fileId' => $fileId, 'operation' => 'restore from snapshot'],
		);
		try {
			$content = $this->padFileService->withRestoredSnapshot(
				$pad,
				$snapshot['text'],
				$snapshot['html'],
				$newPadId,
				$this->etherpadClient->buildPadUrl($newPadId),
				$revisions,
			);
		} catch (\Throwable $e) {
			$this->provisionedPadRollback->discardUnlessBoundToFile($fileId, $newPadId, 'restore from snapshot');
			throw $e;
		}
		return [$newPadId, $content];
	}

	/**
	 * The API's recovery of a file from its own content (docs/api-reference.md
	 * says when one needs it). A file without a row takes the path a
	 * restore takes for such a file (restoreWithoutBinding()); a file whose
	 * row names a pad Etherpad has lost, the path a restore takes for a row
	 * whose pad is gone (recoverLostPad()). Refused for any other row. The
	 * pad id the file names is never reused.
	 *
	 * Refused, before Etherpad is asked, to whoever may not change the
	 * file - a read-only share, say: a recovery writes the file, and on a
	 * row it moves the row first. The open offers it to a reader of a file
	 * without a row too, which the card cannot tell apart, and the
	 * endpoint answers anyone who can see the file.
	 *
	 * The endpoint's caller hears what went wrong as it is - Etherpad not
	 * answering or refusing, a locked file, one that is no `.pad`
	 * the app can read or is gone, a row another recovery made first - for
	 * the API to answer each as it answers it elsewhere. What was made is
	 * let go first. The one failure that keeps what it made, a write that
	 * may have cut the file short, is the restore's own (LifecycleException).
	 *
	 * @return array{status: string, reason?: string, old_pad_id?: string, new_pad_id?: string}
	 * @throws NotAPadFileException
	 * @throws PadFileNotWritableException
	 * @throws PadOnFederatedShareException
	 * @throws PadAlreadyHasBindingException
	 * @throws PadFileFormatException the file is no `.pad` the app can read
	 * @throws EtherpadClientException Etherpad not answering, or refusing
	 * @throws LockedException
	 * @throws BindingNotCreatedException another recovery made the row first
	 * @throws LifecycleException a write that may have cut the file short
	 */
	public function recoverFromSnapshot(File $file): array {
		$fileId = $file->getId();
		if (!PadFileType::isPad($file->getName())) {
			throw new NotAPadFileException('File is not a .pad file.');
		}
		PadFileNotWritableException::unlessUpdateable($file);
		PadOnFederatedShareException::unlessHeldHere($file);
		$binding = $this->bindingService->findByFileId($fileId);
		if ($binding !== null) {
			return $this->recoverLostPad($file, $fileId, $binding);
		}
		$pad = $this->padFileService->readPad($file->getContent());
		$result = $this->restoreWithoutBinding($file, $fileId, $pad);
		if (($result['status'] ?? '') === LifecycleResult::RESTORED) {
			$this->logger->info('Pad recovered from snapshot.', [
				'app' => 'etherpad_nextcloud',
				'fileId' => $fileId,
			]);
		}
		return $result;
	}

	/**
	 * The API's recovery of an active row whose pad Etherpad has lost
	 * (ManagedPadLifecycle::howLost()): a new pad from the file's content,
	 * the row moved onto it. Whether the pad is lost is asked again, as the
	 * open that offered the recovery may be stale. A row that waits, or one
	 * lostPadOf() finds no case for a new pad (another pad named, nothing
	 * saved, the pad present), is refused with PadAlreadyHasBindingException;
	 * errors reading the file or asking Etherpad reach the caller as they are.
	 *
	 * @return array{status: string, reason?: string, old_pad_id?: string, new_pad_id?: string}
	 * @throws PadAlreadyHasBindingException
	 * @throws LifecycleException
	 */
	private function recoverLostPad(File $file, int $fileId, Binding $binding): array {
		if ($binding->state !== BindingService::STATE_ACTIVE) {
			throw new PadAlreadyHasBindingException('A binding already exists for this file.');
		}
		$found = $this->lostPadOf($file, $binding);
		if (is_string($found)) {
			throw new PadAlreadyHasBindingException('A binding already exists for this file.');
		}
		return $this->replaceLostPad($file, $fileId, $binding, $found[0], $found[1]);
	}

	/**
	 * A file back from the trash whose row stayed active: its pad is taken
	 * back as it is - unless Etherpad has lost it while the file was away.
	 * Then the file gets a new pad from its content at once, as an open
	 * would only offer: coming back from the trash, the file is surely the
	 * one the pad was. Etherpad not answering, or a file that cannot be
	 * read, leave the row as it is, and the next open asks again - and,
	 * with the pad lost, offers the new one.
	 *
	 * @return array{status: string, reason?: string, old_pad_id?: string, new_pad_id?: string}
	 * @throws EtherpadClientException when Etherpad refuses to say, which restore() reports as its own
	 */
	private function restoreActiveRow(File $file, int $fileId, Binding $binding): array {
		try {
			$found = $this->lostPadOf($file, $binding);
		} catch (\Throwable $e) {
			if (EtherpadClientException::isEtherpadUnreachable($e)) {
				return LifecycleResult::skipped(self::REASON_PRESENCE_UNKNOWN, $fileId, $this->logger);
			}
			if ($e instanceof EtherpadClientException) {
				throw $e;
			}
			// The open reads the file again, and says what is wrong with it.
			return LifecycleResult::skipped(self::REASON_FILE_UNREADABLE, $fileId, $this->logger);
		}
		if (is_string($found)) {
			return LifecycleResult::skipped($found, $fileId, $this->logger);
		}
		return $this->replaceLostPad($file, $fileId, $binding, $found[0], $found[1]);
	}

	/**
	 * Whether Etherpad has lost the pad of the file's active row: the file
	 * as read and how the pad is lost, or why the file is no case for a new
	 * pad - it names another pad than its row (or one on another server),
	 * it is a public pad whose file holds nothing saved, or Etherpad has
	 * the pad.
	 *
	 * @return array{ParsedPadFile, PadPresence}|string
	 * @throws \Throwable reading the file, or asking Etherpad
	 */
	private function lostPadOf(File $file, Binding $binding): array|string {
		$pad = $this->padFileService->readPad($file->getContent());
		if ($pad->isExternal || $pad->padId !== $binding->padId) {
			return self::REASON_ROW_NAMES_OTHER_PAD;
		}
		if (!ManagedPadLifecycle::holdsSavedContent($binding->accessMode, $pad)) {
			return self::REASON_NOTHING_SAVED;
		}
		$lost = $this->padLifecycle->howLost($binding->padId, $binding->accessMode, $pad);
		return $lost === null ? self::REASON_PAD_PRESENT : [$pad, $lost];
	}

	/**
	 * A file back from the trash without a row: its pad went with the trash
	 * of an earlier version, so it gets one from its content whatever the
	 * setting says now - nothing is left to keep. Unless another file's row
	 * names the pad: then this is a copy, never opened, whose pad lives on
	 * with the original, and its open offers the choice, the original or a
	 * pad of its own.
	 *
	 * @return array{status: string, reason?: string, old_pad_id?: string, new_pad_id?: string}
	 * @throws \Throwable reading the rows, which restore() reports as its own
	 */
	private function restoreFileWithoutRow(File $file, int $fileId): array {
		try {
			$pad = $this->padFileService->readPad($file->getContent());
		} catch (\Throwable) {
			// A legacy Ownpad link without metadata, or a file that cannot be
			// read now: the open reads it again, and migrates it, offers its
			// recovery or says what is wrong - as for an active row.
			return LifecycleResult::skipped(self::REASON_FILE_UNREADABLE, $fileId, $this->logger);
		}
		$original = $this->bindingService->findByPadId($pad->padId);
		// A copy only while the original is there: one whose file is gone -
		// deleted for good, its pad about to go, or vanished - leaves the
		// copy the file's content, and it gets a pad of its own.
		$isCopy = $original !== null && $original->fileId !== $fileId && !$this->bindingService->isFileGone($original->fileId);
		if ($isCopy) {
			return LifecycleResult::skipped(self::REASON_COPY, $fileId, $this->logger);
		}
		return $this->restoreWithoutBinding($file, $fileId, $pad);
	}

	/**
	 * The file's new pad in place of the one Etherpad lost - no such pad, or
	 * one made anew - for a restore and a recovery alike: the snapshot is
	 * all that is left of the file's pad, and a new pad is made from it, on
	 * the row as it was read.
	 *
	 * @return array{status: string, reason?: string, old_pad_id?: string, new_pad_id?: string}
	 * @throws LifecycleException
	 */
	private function replaceLostPad(File $file, int $fileId, Binding $binding, ParsedPadFile $pad, PadPresence $lost): array {
		if (PadAccessMode::tryFrom($binding->accessMode) === null) {
			// No pad can be made on this row, a record the app did not write.
			// The row stays as it is.
			return LifecycleResult::skipped('unknown_access_mode', $fileId, $this->logger);
		}

		// A failure leaves the row on the lost pad, moved back onto it if it
		// was claimed already: the pad is the file's, only lost, and the
		// next open offers the new pad again - a failure that passes,
		// Etherpad gone while seeding or the file locked, costs nothing. A
		// row that cannot be moved back may go with the new pad instead
		// (letGoOfNewPad()).
		$result = $this->restoreOntoNewPad(
			$file,
			$file->getPath(),
			$fileId,
			$pad,
			$binding->accessMode,
			$binding->padId,
			'restore with replacement',
			fn (string $newPadId): bool => $this->claimForReplacement($fileId, $binding->padId, $newPadId),
			rowStays: true,
		);
		if ($result['status'] !== LifecycleResult::RESTORED) {
			return $result;
		}

		$this->logger->info('A pad Etherpad had lost was made anew from its file.', [
			'app' => 'etherpad_nextcloud',
			'fileId' => $fileId,
			'padId' => $binding->padId,
		]);
		// After the row on purpose: the restore is done and recorded, and
		// nothing about clearing up after it may turn that into a failure.
		if ($lost === PadPresence::Absent) {
			$this->discardWhatIsLeftOf($fileId, $binding->padId);
		}
		return $result;
	}

	/**
	 * A new pad from the snapshot of a file without a row, the row made for
	 * it: for a restore and a recovery alike.
	 *
	 * @return array{status: string, reason?: string, old_pad_id?: string, new_pad_id?: string}
	 */
	private function restoreWithoutBinding(File $file, int $fileId, ParsedPadFile $pad): array {
		if ($pad->namesAnExternalPad()) {
			return LifecycleResult::skipped('external_pad', $fileId, $this->logger);
		}
		// The unique constraint on file_id is the claim: should another
		// request have made the row first, createBinding throws before the
		// file is written.
		return $this->restoreOntoNewPad(
			$file,
			$file->getPath(),
			$fileId,
			$pad,
			$pad->accessMode,
			$pad->padId,
			'restore without binding',
			function (string $newPadId) use ($fileId, $pad): bool {
				$this->bindingService->createBinding($fileId, $newPadId, $pad->accessMode);
				return true;
			},
		);
	}

	/**
	 * Whether the file, read again, holds what was read of it before: the
	 * snapshot a new pad was seeded from. What reads as no `.pad` at all
	 * does not.
	 *
	 * @throws \Throwable reading the file
	 */
	private function stillHolds(File $file, ParsedPadFile $pad): bool {
		$content = $file->getContent();
		try {
			return $this->padFileService->readPad($content) == $pad;
		} catch (\Throwable) {
			return false;
		}
	}

	/**
	 * Holds the file's sync lock from seeding through the write and
	 * rollback. Where the lock holds, this prevents a concurrent sync from
	 * writing the old pad's snapshot after rebinding. If acquiring the lock
	 * times out, provisioning never starts.
	 *
	 * @param \Closure(string): bool $claim true when this restore holds the row
	 * @return array{status: string, reason?: string, old_pad_id?: string, new_pad_id?: string}
	 * @throws LifecycleException
	 * @throws LockedException the file was locked, or its sync lock stayed taken
	 */
	private function restoreOntoNewPad(File $file, string $path, int $fileId, ParsedPadFile $pad, string $accessMode, string $oldPadId, string $flow, \Closure $claim, bool $rowStays = false): array {
		try {
			return $this->syncLock->hold($fileId, fn (): array => $this->restoreOntoNewPadHeld($file, $path, $fileId, $pad, $accessMode, $oldPadId, $flow, $claim, $rowStays));
		} catch (PadFileLockRetryExhaustedException $e) {
			throw $e->getLockedException();
		}
	}

	/**
	 * A failed claim or write tries to take back the new pad and the row
	 * (letGoOfNewPad()). After a failed write, a file that names the new pad
	 * counts as restored. If the file's pad cannot be determined, the
	 * restore attempts to remove the binding and keeps the new pad as a
	 * possible last intact copy.
	 *
	 * @param \Closure(string): bool $claim
	 * @return array{status: string, reason?: string, old_pad_id?: string, new_pad_id?: string}
	 * @throws LifecycleException
	 */
	private function restoreOntoNewPadHeld(File $file, string $path, int $fileId, ParsedPadFile $pad, string $accessMode, string $oldPadId, string $flow, \Closure $claim, bool $rowStays): array {
		[$newPadId, $updatedContent] = $this->seedFromSnapshot($fileId, $pad, $accessMode, $oldPadId);

		try {
			$moved = $this->userNodeResolver->hasMoved($fileId, $path);
			$changed = !$moved && !$this->stillHolds($file, $pad);
		} catch (\Throwable $e) {
			$this->provisionedPadRollback->discardUnlessBoundToFile($fileId, $newPadId, $flow);
			throw $e;
		}
		if ($moved || $changed) {
			// Seeding takes a while. Moved - deleted again, say - a write
			// through the old node would make a new file where it was;
			// written meanwhile, it would write over what was written. Its
			// next open asks again, from what it holds then.
			$this->provisionedPadRollback->discardUnlessBoundToFile($fileId, $newPadId, $flow);
			return LifecycleResult::skipped($moved ? self::REASON_FILE_MOVED : self::REASON_FILE_CHANGED, $fileId, $this->logger);
		}

		try {
			if (!$claim($newPadId)) {
				$this->provisionedPadRollback->discardUnlessBoundToFile($fileId, $newPadId, $flow);
				return LifecycleResult::skipped('binding_state_transition_conflict', $fileId, $this->logger);
			}
		} catch (\Throwable $e) {
			// Nothing written, so the file is not read for it.
			$this->letGoOfNewPad($fileId, $newPadId, $oldPadId, $flow, $rowStays);
			throw $e;
		}

		try {
			$file->putContent($updatedContent);
		} catch (\Throwable $e) {
			$names = $this->fileNames($file, $newPadId);
			if ($names === true) {
				// The write landed, and something after it failed - a hook,
				// say. Row and file both name the new pad: taking either back
				// would leave them naming different pads.
				$this->logger->warning('A restored .pad file reported a failed write, yet names its new pad; the new pad is kept.', [
					'app' => 'etherpad_nextcloud',
					'fileId' => $fileId,
					...SafeError::context($e),
				]);
				return LifecycleResult::restored($oldPadId, $newPadId);
			}
			if ($names === null) {
				$this->logger->warning('A restored .pad file reported a failed write and cannot be read; its row is removed, and its new pad is kept, as the write may have cut the file short.', [
					'app' => 'etherpad_nextcloud',
					'fileId' => $fileId,
					'padId' => $newPadId,
					...SafeError::context($e),
				]);
				$this->removeRowOf($fileId, $newPadId);
				throw LifecycleException::failed('Restore', $e);
			}
			$this->letGoOfNewPad($fileId, $newPadId, $oldPadId, $flow, $rowStays);
			// Said here, with the pad: a recovery's caller may answer it as
			// nothing worse than a lock, and a restore's report names only
			// the file. The rollback says so itself when it keeps the pad.
			$this->logger->warning('Could not write a restored .pad file; its claim was taken back, and its new pad let go unless a row still names it.', [
				'app' => 'etherpad_nextcloud',
				'fileId' => $fileId,
				'padId' => $newPadId,
				'flow' => $flow,
				...SafeError::context($e),
			]);
			throw $e;
		}
		return LifecycleResult::restored($oldPadId, $newPadId);
	}

	/**
	 * The new pad let go after a claim or a write that failed, the file
	 * still naming the old pad: the active row a replacement claimed moved
	 * back onto it ($rowStays), then an active row still naming the new pad
	 * gone with it - one the claim never reached is not touched.
	 */
	private function letGoOfNewPad(int $fileId, string $newPadId, string $oldPadId, string $flow, bool $rowStays): void {
		if ($rowStays) {
			try {
				$this->bindingService->rebind($fileId, $newPadId, BindingService::STATE_ACTIVE, $oldPadId, BindingService::STATE_ACTIVE);
			} catch (\Throwable $e) {
				// The rollback below asks the row again, and takes it with the
				// new pad should it still name that.
				$this->logger->warning('Could not make sure the row of a restored .pad file names its old pad.', [
					'app' => 'etherpad_nextcloud',
					'fileId' => $fileId,
					'flow' => $flow,
					...SafeError::context($e),
				]);
			}
		}
		$this->provisionedPadRollback->removeMatchingBindingAndDiscard($fileId, $newPadId, $flow);
	}

	/**
	 * The active row naming the new pad gone, the pad left: a row that
	 * cannot be removed now stays too, for the file's open to say what is
	 * wrong.
	 */
	private function removeRowOf(int $fileId, string $newPadId): void {
		try {
			$this->bindingService->deleteActiveBinding($fileId, $newPadId);
		} catch (\Throwable $e) {
			$this->logger->warning('Could not remove the row of a restored .pad file whose write failed.', [
				'app' => 'etherpad_nextcloud',
				'fileId' => $fileId,
				...SafeError::context($e),
			]);
		}
	}

	/**
	 * Whether the file names this pad after a write that threw; null when
	 * that cannot be told. Read under its lock, after a short wait for a
	 * lock to pass: a write refused for a lock was refused for someone
	 * else's write, and what the file holds while that runs is no answer -
	 * read past the lock, it may name the old pad with half its content
	 * written, and taking the new pad down on that would lose the last
	 * whole copy should that write break off. A file still locked is not
	 * read.
	 */
	private function fileNames(File $file, string $padId): ?bool {
		try {
			return $this->padFileService->readPad($this->lockRetry->readContentWithOpenLockRetry($file))->padId === $padId;
		} catch (\Throwable) {
			return null;
		}
	}

	/**
	 * `r-<base>-<suffix>`, within the length Etherpad allows a pad name
	 * (PadId::MAX_NAME_UNITS) - in bytes here, as the name is ASCII once
	 * normalised. The base is the old id without an earlier restore's `r-`
	 * and suffix, so a pad restored again does not grow by them each time,
	 * and is cut to what is left. `$` stays out: in a public id Etherpad
	 * refuses it, since it marks a group pad.
	 */
	private function buildPublicRestorePadId(string $oldPadId): string {
		$suffix = $this->secureRandom->generate(12, ISecureRandom::CHAR_LOWER . ISecureRandom::CHAR_DIGITS);
		$base = preg_replace('/^r-(.+)-[a-z0-9]{12}$/', '$1', $oldPadId) ?? $oldPadId;
		$normalized = trim(preg_replace('/[^a-zA-Z0-9._-]+/', '-', $base) ?? '', '-');
		$normalized = rtrim(substr($normalized, 0, PadId::MAX_NAME_UNITS - strlen('r--') - strlen($suffix)), '-');
		return 'r-' . ($normalized === '' ? 'pad' : $normalized) . '-' . $suffix;
	}

	private function buildProtectedRestorePadName(): string {
		$suffix = $this->secureRandom->generate(14, ISecureRandom::CHAR_LOWER . ISecureRandom::CHAR_DIGITS);
		return 'restored-' . $suffix;
	}
}
