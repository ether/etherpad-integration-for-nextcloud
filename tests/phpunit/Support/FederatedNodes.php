<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Copyright (c) 2026 Jacob Bühler
 */

namespace OCA\EtherpadNextcloud\Tests\Support;

use OCP\Files\Node;
use OCP\Files\Storage\IStorage;
use PHPUnit\Framework\MockObject\MockObject;

/** Nodes on a share received from another Nextcloud (FederatedShare). */
trait FederatedNodes {
	private function putOnAFederatedShare(Node&MockObject $node): void {
		$storage = $this->createMock(IStorage::class);
		$storage->method('instanceOfStorage')->willReturnCallback(
			static fn (string $class): bool => $class === 'OCA\Files_Sharing\External\Storage',
		);
		$node->method('getStorage')->willReturn($storage);
	}
}
