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
 * delete or a disable, under the account's Etherpad author, which
 * Etherpad keeps after the account is deleted, and the revoke's cutoff.
 * AuthorSessionRevoker::revokeRest() picks the sessions and ends the job;
 * ResumingJob brings it back.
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

	/**
	 * The argument for the rest of $authorId's sessions that expire by
	 * $expiryCutoff, and $listed as revokeRest() takes it: the revoke that
	 * queues the job and each pass build it here.
	 *
	 * @return array{authorId: string, expiryCutoff: int, listed?: true}
	 */
	public static function argument(string $authorId, int $expiryCutoff, bool $listed): array {
		return ['authorId' => $authorId, 'expiryCutoff' => $expiryCutoff] + ($listed ? ['listed' => true] : []);
	}

	protected function pass(array $argument): ?array {
		$authorId = $argument['authorId'] ?? null;
		$expiryCutoff = filter_var($argument['expiryCutoff'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		if (!is_string($authorId) || $authorId === '' || $expiryCutoff === false) {
			return null;
		}
		$pass = $this->revoker->revokeRest($authorId, $expiryCutoff, ($argument['listed'] ?? null) === true);
		if ($pass['ended']) {
			return null;
		}
		return [
			'next' => self::argument($authorId, $expiryCutoff, $pass['listed']),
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
