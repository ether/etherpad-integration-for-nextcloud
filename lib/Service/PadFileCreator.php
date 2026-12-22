<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Copyright (c) 2026 Jacob Bühler
 */

namespace OCA\EtherpadNextcloud\Service;

use OCA\EtherpadNextcloud\AppInfo\Application;
use OCA\EtherpadNextcloud\Exception\InvalidPadNameException;
use OCA\EtherpadNextcloud\Exception\PadFileAlreadyExistsException;
use OCA\EtherpadNextcloud\Exception\PadParentFolderNotFoundException;
use OCA\EtherpadNextcloud\Exception\PadParentFolderNotWritableException;
use OCA\EtherpadNextcloud\Exception\PadParentFolderOnFederatedShareException;
use OCA\EtherpadNextcloud\Util\SafeError;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;
use OCP\Files\InvalidPathException;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\IStorage;
use OCP\Files\StorageNotAvailableException;
use OCP\Lock\ILockingProvider;
use OCP\IL10N;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * Creates the Nextcloud file behind a pad.
 *
 * The serialisation below relies on Nextcloud's locking provider. On an
 * instance with `filelocking.enabled` set to false that provider is a no-op,
 * and creating falls back to check-then-create with the window this class
 * exists to close.
 */
class PadFileCreator {
	public function __construct(
		private UserNodeResolver $userNodeResolver,
		private ILockingProvider $lockingProvider,
		private IFilenameValidator $filenameValidator,
		private IL10N $l10n,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * The `.pad` at a path in the user's files. Its folder has to be there -
	 * one the user may not look into is not, to them - and take a new file
	 * (createUserFileInFolder()): the path endpoints answer 404 and 403 for
	 * those, as the endpoint that names the folder by id does.
	 *
	 * @throws \RuntimeException
	 * @throws PadFileAlreadyExistsException
	 * @throws InvalidPadNameException
	 * @throws PadParentFolderNotFoundException
	 * @throws PadParentFolderNotWritableException
	 * @throws PadParentFolderOnFederatedShareException
	 */
	public function createUserFile(string $uid, string $absolutePath, bool $forExternalPad = false): File {
		$relativePath = ltrim($absolutePath, '/');
		if ($relativePath === '') {
			throw new \RuntimeException('Invalid empty create path.');
		}

		$parentPath = dirname($relativePath);
		$fileName = basename($relativePath);
		if ($fileName === '.' || $fileName === '..') {
			throw new \RuntimeException('Invalid target filename.');
		}

		try {
			$parent = $this->userNodeResolver->resolveUserFolderNodeByPath($uid, $parentPath);
		} catch (NotFoundException $e) {
			throw new PadParentFolderNotFoundException('Target parent folder does not exist.', 0, $e);
		}

		return $this->createUserFileInFolder($parent, $fileName, $forExternalPad);
	}

	/**
	 * Create the target `.pad`, or refuse because the name is taken. A
	 * folder the user may not create in is refused first, then one shared
	 * from another Nextcloud, which makes its pads - unless the file is
	 * $forExternalPad: a pad on another Etherpad server is no Nextcloud's.
	 *
	 * Checking and creating are two steps, and another request can take the
	 * name between them: creates of one name at once failed with server
	 * errors, at times every one of them. So the two are serialised on the
	 * target name, and a loser hears that the name is taken. Only within
	 * Nextcloud's locking (see the class): a name taken outside it, by a
	 * sync client say, is found after the failed create.
	 *
	 * @throws \RuntimeException
	 * @throws PadFileAlreadyExistsException
	 * @throws InvalidPadNameException
	 * @throws PadParentFolderNotWritableException
	 * @throws PadParentFolderOnFederatedShareException
	 */
	public function createUserFileInFolder(Folder $parent, string $fileName, bool $forExternalPad = false): File {
		PadParentFolderNotWritableException::unlessCreatable($parent);
		if (!$forExternalPad) {
			PadParentFolderOnFederatedShareException::unlessPadsMadeHere($parent);
		}
		$this->requireNameThisFolderAccepts($parent, $fileName);

		$lock = $this->lockKey($parent, $fileName);
		try {
			$this->lockingProvider->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (LockedException $e) {
			// Another create holds this exact name right now. Whether it
			// succeeds or not, this request may not have it.
			//
			// Logged, because it is not the same thing as the file being
			// there: a request killed between acquire and release leaves the
			// row behind for up to an hour, and the user then sees "that name
			// is taken" for a folder that is empty. Without this line there
			// is nothing to explain it.
			$this->logger->warning('A pad create was refused because the name is locked by another create', [
				'app' => 'etherpad_nextcloud',
				'file' => $fileName,
				'lock' => $lock,
			]);
			throw new PadFileAlreadyExistsException('Target .pad file already exists.', 0, $e);
		}

		try {
			return $this->createInLockedName($parent, $fileName);
		} finally {
			$this->lockingProvider->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/**
	 * @throws \RuntimeException
	 * @throws PadFileAlreadyExistsException
	 */
	private function createInLockedName(Folder $parent, string $fileName): File {
		if ($parent->nodeExists($fileName)) {
			throw new PadFileAlreadyExistsException('Target .pad file already exists.');
		}

		try {
			$node = $parent->newFile($fileName);
		} catch (InvalidPathException $e) {
			// Some storages only judge a name when the write happens, so
			// asking beforehand cannot be complete. Nextcloud is the
			// authority either way; this just keeps the answer a 400.
			throw $this->refusedName($e, trustMessage: false);
		} catch (\Throwable $e) {
			// Something else created it outside our lock — the Files UI, a
			// sync client, another app.
			if ($parent->nodeExists($fileName)) {
				throw new PadFileAlreadyExistsException('Target .pad file already exists.', 0, $e);
			}
			throw new \RuntimeException('Could not create .pad file.', 0, $e);
		}
		if (!$node instanceof File) {
			throw new \RuntimeException('Could not create .pad file.');
		}

		return $node;
	}

	/**
	 * Ask whether this name may be used *here*: by the instance's rules,
	 * and by the storage behind this folder.
	 *
	 * @throws InvalidPadNameException
	 */
	private function requireNameThisFolderAccepts(Folder $parent, string $fileName): void {
		// The filename validator knows Nextcloud's own rules - configured
		// forbidden characters and names, control characters - and its
		// refusal carries a translated sentence naming the rule: that one
		// is worth showing the user.
		try {
			$this->filenameValidator->validateFilename($fileName);
		} catch (InvalidPathException $e) {
			throw $this->refusedName($e, trustMessage: true);
		}

		// The storage behind this folder may add rules of its own, and an
		// external or mounted folder often does; unasked, a name would fail
		// deep in it, with a 500. Its message is not shown:
		// these exception classes are public, so a storage app is free to
		// put a mount point, a bucket name or a driver error in one, and
		// this reaches a browser.
		try {
			$storage = $parent->getStorage();
			$internalPath = $parent->getInternalPath();
		} catch (StorageNotAvailableException $e) {
			$this->logStorageSilence($fileName, $e);
			return;
		}
		if (!$storage instanceof IStorage) {
			return;
		}

		try {
			$storage->verifyPath($internalPath, $fileName);
		} catch (InvalidPathException $e) {
			throw $this->refusedName($e, trustMessage: false);
		} catch (StorageNotAvailableException $e) {
			// Not a verdict on the name — an unreachable mount. The create
			// goes on and newFile() decides. Anything else that throws here
			// is a defect and is left to surface.
			$this->logStorageSilence($fileName, $e);
		}
	}

	private function logStorageSilence(string $fileName, \Throwable $e): void {
		$this->logger->warning('Could not ask the storage whether it accepts a pad name', [
			'app' => 'etherpad_nextcloud',
			'file' => $fileName,
			...SafeError::context($e),
		]);
	}

	/**
	 * @param bool $trustMessage whether the exception came from the
	 *        filename validator, whose message is Nextcloud's own and safe
	 *        to show. The exception classes alone do not establish that:
	 *        they are public, and any storage app may throw them.
	 */
	private function refusedName(InvalidPathException $e, bool $trustMessage): InvalidPadNameException {
		$message = trim($e->getMessage());
		return new InvalidPadNameException($trustMessage && $message !== ''
			? $message
			: $this->l10n->t('That file name is not allowed on this server.'), 0, $e);
	}

	/**
	 * Keyed on the folder's file id, not its path.
	 *
	 * A shared folder has a different path for its owner than for everyone
	 * it is shared with, so a path-based key would hand the same target two
	 * different locks — and "two people create the same pad at once" is
	 * exactly the case a shared folder makes likely. The file id is the same
	 * number for all of them.
	 *
	 * `oc_file_locks.key` is varchar(64), hence the hash.
	 */
	private function lockKey(Folder $parent, string $fileName): string {
		return Application::APP_ID . ':create:' . substr(sha1($parent->getId() . "\0" . $fileName), 0, 32);
	}
}
