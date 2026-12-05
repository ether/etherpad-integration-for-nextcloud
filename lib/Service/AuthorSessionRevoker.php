<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Copyright (c) 2026 Jacob Bühler
 */

namespace OCA\EtherpadNextcloud\Service;

use OCA\EtherpadNextcloud\BackgroundJob\RevokeAuthorSessionsJob;
use OCA\EtherpadNextcloud\Exception\EtherpadTooLargeException;
use OCA\EtherpadNextcloud\Util\EtherpadErrorClassifier;
use OCA\EtherpadNextcloud\Util\SafeError;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use Psr\Log\LoggerInterface;

/**
 * The rest of an account's Etherpad sessions, in the background, after a
 * logout, a delete or a disable took what fit in its request
 * (PadSessionRevoker::revokeAll()): what did not fit, what Etherpad
 * refused or did not answer for, and after a delete or a disable what an
 * open under way issued after the request's listing.
 *
 * Only the sessions valid until that revoke's cutoff go (cutoff()), so
 * that a later login, in another browser or once the account is enabled
 * again, keeps its own.
 */
class AuthorSessionRevoker {
	/** Deletes a pass makes at most: a backlog goes on in the next. */
	private const MAX_PER_RUN = 250;

	/**
	 * What a pass's listing may weigh: reading one takes about ten times its
	 * size in memory, which keeps this well within the 512 MB Nextcloud
	 * recommends for PHP. Past it the job ends: a process out of memory
	 * reaches no catch, and Nextcloud has taken the job's row by then, so
	 * no retry would come.
	 */
	private const LISTING_MAX_BYTES = 16777216;

	/**
	 * How long a job queued for opens under way waits: an open under way
	 * when the request listed the sessions has most often issued its own
	 * by then.
	 */
	private const OPENS_UNDER_WAY_SECONDS = 60;

	private const ENDED = ['deleted' => 0, 'failed' => false, 'ended' => true, 'listed' => false];

	public function __construct(
		private EtherpadClient $etherpadClient,
		private SessionDeletes $deletes,
		private IJobList $jobList,
		private LoggerInterface $logger,
		private ITimeFactory $timeFactory,
		private ApiErrorLog $apiErrorLog,
	) {
	}

	/**
	 * The cutoff of a revoke that begins now. Etherpad tells a session's
	 * `validUntil`, not when it was issued, and each is issued for
	 * PadSessionService::SESSION_TTL_SECONDS: every session issued by now,
	 * in this second too, is valid until the cutoff at the latest, and one
	 * issued later past it. That holds by this server's clock and lifetime;
	 * another server's clock apart, or a lifetime lowered since, puts a
	 * session on the wrong side.
	 */
	public function cutoff(): int {
		return $this->timeFactory->getTime() + PadSessionService::SESSION_TTL_SECONDS;
	}

	/**
	 * The ones among $sessions valid until $expiryCutoff at the latest: what
	 * the account's job with that cutoff takes.
	 *
	 * @template K of array-key
	 * @param array<K,array{groupID:string,validUntil:int}> $sessions
	 * @return array<K,array{groupID:string,validUntil:int}>
	 */
	public static function issuedBy(array $sessions, int $expiryCutoff): array {
		return array_filter($sessions, static fn (array $info): bool => $info['validUntil'] <= $expiryCutoff);
	}

	/**
	 * Queue the job for the rest of $authorId's sessions that expire by
	 * $expiryCutoff; $listed leaves what Etherpad cannot describe to
	 * another listing of the revoke, the request's or that of a row due at
	 * once beside this one (revokeRest()), and $afterOpensUnderWay has the
	 * job wait OPENS_UNDER_WAY_SECONDS (PadSessionRevoker::revokeAll()).
	 * False when it could not be queued, which it says. Never fails what
	 * called it.
	 */
	public function queue(string $authorId, int $expiryCutoff, bool $listed, bool $afterOpensUnderWay): bool {
		$argument = RevokeAuthorSessionsJob::argument($authorId, $expiryCutoff, $listed, $afterOpensUnderWay);
		try {
			if ($afterOpensUnderWay) {
				$this->jobList->scheduleAfter(RevokeAuthorSessionsJob::class, $this->timeFactory->getTime() + self::OPENS_UNDER_WAY_SECONDS, $argument);
			} else {
				$this->jobList->add(RevokeAuthorSessionsJob::class, $argument);
			}
			return true;
		} catch (\Throwable $e) {
			$this->logger->warning('Could not queue the revocation of an account\'s remaining Etherpad sessions; they will expire on their own.', [
				'app' => 'etherpad_nextcloud',
				'authorId' => $authorId,
				...SafeError::context($e),
			]);
			return false;
		}
	}

	/**
	 * One pass over the author's live sessions that expire by $expiryCutoff,
	 * the latest to expire first, within a run's budget and MAX_PER_RUN.
	 * Never throws.
	 *
	 * Entries Etherpad lists and cannot describe are not deleted, as in the
	 * request (PadSessionRevoker::revokeAll()). One listing of the revoke
	 * logs them as left to expire: here the first that succeeds, unless
	 * $listed leaves them to another (queue()).
	 *
	 * `ended` says the job is over, `failed` that the listing or a delete
	 * failed, which asks for a backoff, and `listed`, of a pass that did
	 * not end, what the next pass takes as $listed.
	 *
	 * @return array{deleted:int,failed:bool,ended:bool,listed:bool}
	 */
	public function revokeRest(string $authorId, int $expiryCutoff, bool $listed): array {
		if (SessionDeletes::expiredAt($expiryCutoff) <= $this->timeFactory->getTime()) {
			return self::ENDED;
		}
		$context = ['app' => 'etherpad_nextcloud', 'authorId' => $authorId];
		$budget = new RunBudget($this->timeFactory, RunBudget::DEFAULT_SECONDS);
		try {
			$sessions = $this->etherpadClient->listSessionsOfAuthor($authorId, $budget->callTimeout(), $unreadable, self::LISTING_MAX_BYTES);
		} catch (\Throwable $e) {
			if (EtherpadErrorClassifier::isAuthorUnknown($e)) {
				return self::ENDED;
			}
			if ($e instanceof EtherpadTooLargeException) {
				$this->logger->warning('Ended the revocation of an account\'s Etherpad sessions: they are too many to list in the background; the rest expires on its own.', $context);
				return self::ENDED;
			}
			$this->apiErrorLog->reportIfKeyRejected($e);
			$this->logger->warning('Could not list the Etherpad sessions of an account to revoke.', [...$context, ...SafeError::context($e)]);
			return ['deleted' => 0, 'failed' => true, 'ended' => false, 'listed' => $listed];
		}
		if (!$listed && $unreadable > 0) {
			$this->logger->warning('Left Etherpad session entries of an account that Etherpad cannot describe; they will expire on their own.', [...$context, 'leftToExpire' => $unreadable]);
		}

		$live = SessionDeletes::latestFirst(self::issuedBy(SessionDeletes::live($sessions, $this->timeFactory->getTime()), $expiryCutoff));
		if ($live === []) {
			return self::ENDED;
		}
		$run = $this->deletes->within($budget, $live, self::MAX_PER_RUN, ['authorId' => $authorId], 'Could not revoke an Etherpad session of an account.');
		if ($run['deleted'] > 0) {
			$this->logger->info('Revoked remaining Etherpad sessions of an account.', [
				...$context,
				'count' => $run['deleted'],
				'remaining' => count($live) - $run['handled'],
			]);
		}
		return ['deleted' => $run['deleted'], 'failed' => $run['refused'], 'ended' => false, 'listed' => true];
	}
}
