<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Copyright (c) 2026 Jacob Bühler
 */

namespace OCA\EtherpadNextcloud\Service;

use OCA\EtherpadNextcloud\BackgroundJob\RevokeAuthorSessionsJob;
use OCA\EtherpadNextcloud\Util\EtherpadErrorClassifier;
use OCA\EtherpadNextcloud\Util\SafeError;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use Psr\Log\LoggerInterface;

/**
 * The rest of an account's Etherpad sessions, in the background, after a
 * logout, a delete or a disable took what fit in its request
 * (PadSessionRevoker::revokeAll()): what did not fit, and what Etherpad
 * refused or did not answer for.
 *
 * Only the sessions issued by the second that revoke began go (cutoff()).
 * A later login, in another browser or once the account is enabled again,
 * keeps its own.
 */
class AuthorSessionRevoker {
	/** Deletes a pass makes at most: a backlog goes on in the next. */
	private const MAX_PER_RUN = 250;

	/** None of the sessions is left: the job is over. */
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
	 * The cutoff of a revoke that begins now: every session issued to an
	 * account so far is valid until it at the latest, as each is issued for
	 * PadSessionService::SESSION_TTL_SECONDS - by this server's clock, which
	 * holds for another server only as far as their clocks agree. No revoke
	 * has a later one.
	 */
	public function cutoff(): int {
		return $this->timeFactory->getTime() + PadSessionService::SESSION_TTL_SECONDS;
	}

	/**
	 * The ones among $sessions a revoke with the cutoff $issuedUntil takes.
	 *
	 * @template K of array-key
	 * @param array<K,array{groupID:string,validUntil:int}> $sessions
	 * @return array<K,array{groupID:string,validUntil:int}>
	 */
	public static function issuedBy(array $sessions, int $issuedUntil): array {
		return array_filter($sessions, static fn (array $info): bool => $info['validUntil'] <= $issuedUntil);
	}

	/**
	 * Queue the job for the rest of the sessions issued to $authorId up to
	 * $issuedUntil; $listed says the revoke has listed them and said what it
	 * could not read (revokeRest()). False when it could not be queued,
	 * which it says. Never fails what called it.
	 */
	public function queue(string $authorId, int $issuedUntil, bool $listed): bool {
		try {
			$this->jobList->add(RevokeAuthorSessionsJob::class, ['authorId' => $authorId, 'issuedUntil' => $issuedUntil] + ($listed ? ['listed' => true] : []));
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
	 * One pass over the author's live sessions issued up to $issuedUntil,
	 * the latest to expire first, within a run's budget and MAX_PER_RUN.
	 * Never throws.
	 *
	 * Entries Etherpad lists and cannot describe stay, as in the request
	 * (PadSessionRevoker::revokeAll()). They are said at the revoke's first
	 * listing: here, unless $listed says it was made already.
	 *
	 * `ended` says the job is over: none of the sessions can be live from
	 * SessionDeletes::expiredAt($issuedUntil) on, which takes no call, the
	 * listing holds none, or Etherpad does not know the author. A cutoff
	 * later than cutoff() ends it too, with a warning, as taking it would
	 * take a later login's sessions. Nextcloud's cron hands a queued job
	 * out only once the clock of the server running it has reached the
	 * time it was queued at, so only a broken argument, or a run by hand
	 * (`occ background-job:execute`) on a server whose clock runs behind,
	 * gets there.
	 * `failed` says the listing or a delete failed. `listed` says, of a
	 * pass that did not end, whether the revoke has listed them by now.
	 *
	 * @return array{deleted:int,failed:bool,ended:bool,listed:bool}
	 */
	public function revokeRest(string $authorId, int $issuedUntil, bool $listed): array {
		if (SessionDeletes::expiredAt($issuedUntil) <= $this->timeFactory->getTime()) {
			return self::ENDED;
		}
		$context = ['app' => 'etherpad_nextcloud', 'authorId' => $authorId];
		if ($issuedUntil > $this->cutoff()) {
			$this->logger->warning('Ended the revocation of an account\'s Etherpad sessions: its cutoff is later than this server\'s clock allows; the rest expires on its own.', $context);
			return self::ENDED;
		}
		$budget = new RunBudget($this->timeFactory, RunBudget::DEFAULT_SECONDS);
		try {
			// Whole, as in the request (EtherpadClient::SESSION_LISTING_MAX_BYTES).
			$sessions = $this->etherpadClient->listSessionsOfAuthor($authorId, $budget->callTimeout(), $unreadable);
		} catch (\Throwable $e) {
			if (EtherpadErrorClassifier::isAuthorUnknown($e)) {
				return self::ENDED;
			}
			$this->apiErrorLog->reportIfKeyRejected($e);
			$this->logger->warning('Could not list the Etherpad sessions of an account to revoke.', [...$context, ...SafeError::context($e)]);
			return ['deleted' => 0, 'failed' => true, 'ended' => false, 'listed' => $listed];
		}
		if (!$listed && ($unreadable ?? 0) > 0) {
			$this->logger->warning('Left Etherpad session entries of an account that Etherpad cannot describe; they will expire on their own.', [...$context, 'leftToExpire' => $unreadable]);
		}

		$live = SessionDeletes::latestFirst(self::issuedBy(SessionDeletes::live($sessions, $this->timeFactory->getTime()), $issuedUntil));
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
