<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Copyright (c) 2026 Jacob Bühler
 */

namespace OCA\EtherpadNextcloud\Exception;

use OCA\EtherpadNextcloud\Util\FederatedShare;
use OCP\Files\Folder;
use OCP\Files\StorageNotAvailableException;

/**
 * The folder a `.pad` is to be made in lives on another Nextcloud
 * (FederatedShare), which makes the pads of its files. Asked before the
 * file is made, so a refused create leaves none.
 */
class PadParentFolderOnFederatedShareException extends PadOnFederatedShareException {
	/** Refuses $folder a new file for a pad of this instance's. */
	public static function unlessPadsMadeHere(Folder $folder): void {
		try {
			$federated = FederatedShare::holds($folder);
		} catch (StorageNotAvailableException) {
			// No verdict on an unreachable mount, as none on the name
			// (PadFileCreator): the create goes on, and newFile() decides.
			return;
		}
		if ($federated) {
			throw new self('The folder lives on another Nextcloud, which makes its pads.');
		}
	}
}
