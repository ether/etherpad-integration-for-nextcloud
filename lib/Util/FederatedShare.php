<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Copyright (c) 2026 Jacob Bühler
 */

namespace OCA\EtherpadNextcloud\Util;

use OCA\EtherpadNextcloud\Service\ParsedPadFile;
use OCP\Files\Node;
use OCP\Files\Storage\IStorage;

/**
 * Whether a file lives on another Nextcloud: shared from there and received
 * here, alone or in a folder, or in a local share of what was received.
 */
final class FederatedShare {
	/**
	 * By name: files_sharing may be disabled. Asked of the storage, as the
	 * class sits under Nextcloud's own wrappers and under a local share of
	 * what was received, whose mount names no remote provider.
	 */
	private const REMOTE_STORAGE = 'OCA\Files_Sharing\External\Storage';

	/**
	 * Whether the sharing Nextcloud keeps the pad of $node. A pad on another
	 * Etherpad server, as $pad says, is no Nextcloud's; a file not read yet
	 * counts as kept there.
	 */
	public static function keepsPad(Node $node, ?ParsedPadFile $pad = null): bool {
		return !($pad?->isExternal ?? false) && self::holds($node);
	}

	public static function holds(Node $node): bool {
		$storage = $node->getStorage();
		/** @psalm-suppress ArgumentTypeCoercion The class is files_sharing's, which this app does not load; Nextcloud's instanceOfStorage() takes it by name. */
		return $storage instanceof IStorage && $storage->instanceOfStorage(self::REMOTE_STORAGE);
	}
}
