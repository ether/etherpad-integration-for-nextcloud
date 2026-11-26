<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Copyright (c) 2026 Jacob Bühler
 */

namespace OCA\EtherpadNextcloud\BackgroundJob;

use OCA\EtherpadNextcloud\Service\AuthorSessionRevoker;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use Psr\Log\LoggerInterface;

/**
 * Takes the rest of an account's Etherpad sessions after a logout, a
 * delete or a disable (AuthorSessionRevoker), under the account's Etherpad
 * author, which Etherpad keeps after the account is deleted, and the
 * revoke's cutoff. It ends when a pass finds none of those sessions left -
 * a pass that deleted some is followed by another a minute later - or
 * after three retries without progress: then the rest expires on its own.
 */
class RevokeAuthorSessionsJob extends ResumingJob {
	public function __construct(
		ITimeFactory $time,
		private AuthorSessionRevoker $revoker,
		IJobList $jobList,
		LoggerInterface $logger,
	) {
		parent::__construct($time, $jobList, $logger);
	}

	protected function pass(array $argument): ?array {
		$authorId = $argument['authorId'] ?? null;
		$issuedUntil = (int)($argument['issuedUntil'] ?? null);
		if (!is_string($authorId) || $authorId === '' || $issuedUntil <= 0) {
			return null;
		}
		$pass = $this->revoker->revokeRest($authorId, $issuedUntil);
		if ($pass['ended']) {
			return null;
		}
		return [
			'next' => ['authorId' => $authorId, 'issuedUntil' => $issuedUntil],
			'progress' => $pass['deleted'] > 0,
			'failed' => $pass['failed'],
			'context' => ['authorId' => $authorId],
		];
	}

	protected function gaveUpMessage(): string {
		return 'Gave up revoking an account\'s Etherpad sessions after three retries without progress; the rest expires on its own.';
	}

	protected function lostRunMessage(): string {
		return 'Could not queue the next revocation of an account\'s Etherpad sessions; the rest expires on its own.';
	}
}
