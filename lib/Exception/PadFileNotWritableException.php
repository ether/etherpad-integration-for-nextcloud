<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Copyright (c) 2026 Jacob Bühler
 */

namespace OCA\EtherpadNextcloud\Exception;

use OCP\Files\File;

/** The requested operation requires write access to the .pad file. */
class PadFileNotWritableException extends \RuntimeException {
	public static function unlessUpdateable(File $file): void {
		if (!$file->isUpdateable()) {
			throw new self('The user may not change this .pad file.');
		}
	}
}
