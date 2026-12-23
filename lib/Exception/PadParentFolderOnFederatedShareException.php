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

/**
 * The folder a `.pad` is to be made in lives on another Nextcloud
 * (FederatedShare), which makes the pads of its files. Asked before the
 * file is made, so a refused create leaves none. A storage that cannot
 * answer stops the create: newFile() may judge a name, not whose pad it is.
 */
class PadParentFolderOnFederatedShareException extends PadOnFederatedShareException {
	/** Refuses $folder a new file for a pad of this instance's. */
	public static function unlessPadsMadeHere(Folder $folder): void {
		if (FederatedShare::holds($folder)) {
			throw new self('The folder lives on another Nextcloud, which makes its pads.');
		}
	}
}
