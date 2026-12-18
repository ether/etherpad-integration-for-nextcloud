<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Copyright (c) 2026 Jacob Bühler
 */

namespace OCA\EtherpadNextcloud\Exception;

use OCA\EtherpadNextcloud\Service\ParsedPadFile;
use OCA\EtherpadNextcloud\Util\FederatedShare;
use OCP\Files\Node;

/**
 * The file lives on another Nextcloud (FederatedShare), which makes, links,
 * restores and syncs its pad: a pad made here would be a second one, linked
 * under an id the other instance does not know.
 */
class PadOnFederatedShareException extends \RuntimeException {
	/** Refuses $node a pad of this instance's where the sharing Nextcloud keeps it. */
	public static function unlessHeldHere(Node $node, ?ParsedPadFile $pad = null): void {
		if (FederatedShare::keepsPad($node, $pad)) {
			throw new self('The .pad file lives on another Nextcloud, which keeps its pad.');
		}
	}
}
