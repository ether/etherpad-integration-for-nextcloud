<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * Copyright (c) 2026 Jacob Bühler
 */

namespace OCA\EtherpadNextcloud\Tests\Unit;

use OCA\EtherpadNextcloud\BackgroundJob\RevokeAuthorSessionsJob;
use OCA\EtherpadNextcloud\Exception\EtherpadClientException;
use OCA\EtherpadNextcloud\Exception\EtherpadKeyRejectedException;
use OCA\EtherpadNextcloud\Exception\EtherpadRefusedException;
use OCA\EtherpadNextcloud\Exception\EtherpadTooLargeException;
use OCA\EtherpadNextcloud\Service\AuthorSessionRevoker;
use OCA\EtherpadNextcloud\Service\EtherpadClient;
use OCA\EtherpadNextcloud\Service\ManagedPadLifecycle;
use OCA\EtherpadNextcloud\Service\PadSessionService;
use OCA\EtherpadNextcloud\Service\SessionDeletes;
use OCA\EtherpadNextcloud\Tests\Support\BuildsErrorMappers;
use OCA\EtherpadNextcloud\Tests\Support\FixedClock;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** The rest of an account's sessions: those issued by the cutoff, and no others. */
class AuthorSessionRevokerTest extends TestCase {
	use BuildsErrorMappers;

	private const AUTHOR = 'a.author';
	private const CUTOFF = FixedClock::NOW + 3600;

	/** Under the author and the cutoff, and whether the revoke has listed the sessions. */
	public function testQueuesTheJobUnderTheAuthorAndTheCutoff(): void {
		$queued = [];
		$jobList = $this->createMock(IJobList::class);
		$jobList->method('add')->willReturnCallback(static function (string $job, mixed $argument) use (&$queued): void {
			$queued[] = [$job, $argument];
		});
		$revoker = $this->revoker($this->createMock(EtherpadClient::class), jobList: $jobList);

		self::assertTrue($revoker->queue(self::AUTHOR, self::CUTOFF, false));
		self::assertTrue($revoker->queue(self::AUTHOR, self::CUTOFF, true));
		self::assertSame([
			[RevokeAuthorSessionsJob::class, ['authorId' => self::AUTHOR, 'expiryCutoff' => self::CUTOFF]],
			[RevokeAuthorSessionsJob::class, ['authorId' => self::AUTHOR, 'expiryCutoff' => self::CUTOFF, 'listed' => true]],
		], $queued);
	}

	public function testAJobThatCannotBeQueuedSaysSo(): void {
		$jobList = $this->createMock(IJobList::class);
		$jobList->method('add')->willThrowException(new \RuntimeException('database went away'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('warning')->with(
			'Could not queue the revocation of an account\'s remaining Etherpad sessions; they will expire on their own.',
			self::callback(static fn (array $context): bool => $context['app'] === 'etherpad_nextcloud' && $context['authorId'] === self::AUTHOR && isset($context['error'])),
		);

		self::assertFalse($this->revoker($this->createMock(EtherpadClient::class), $logger, $jobList)->queue(self::AUTHOR, self::CUTOFF, false));
	}

	/**
	 * The live sessions issued by the cutoff, the latest to expire first;
	 * one issued later, a new login's, stays, and an expired one is the
	 * sweep's. The listing is read up to 16 MiB.
	 */
	public function testTakesTheLiveSessionsIssuedByTheCutoff(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->expects(self::once())->method('listSessionsOfAuthor')->with(self::AUTHOR, EtherpadClient::REQUEST_TIMEOUT_SECONDS, null, 16_777_216)->willReturn([
			's.early' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 60],
			's.later' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => self::CUTOFF + 1],
			's.expired' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW - 3600],
			's.last' => ['groupID' => 'g.BBBBBBBBBBBBBBBB', 'validUntil' => self::CUTOFF],
		]);
		$deleted = [];
		$client->method('deleteSession')->willReturnCallback(static function (string $id) use (&$deleted): void {
			$deleted[] = $id;
		});
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('info')->with('Revoked remaining Etherpad sessions of an account.', ['app' => 'etherpad_nextcloud', 'authorId' => self::AUTHOR, 'count' => 2, 'remaining' => 0]);

		self::assertSame(['deleted' => 2, 'failed' => false, 'ended' => false, 'listed' => true], $this->revoker($client, $logger)->revokeRest(self::AUTHOR, self::CUTOFF, false));
		self::assertSame(['s.last', 's.early'], $deleted);
	}

	/** None of them left ends the job: a later login's sessions are not its to wait for. */
	public function testEndsWithNoneOfThemLeft(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willReturn([
			's.later' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => self::CUTOFF + 1],
			's.expired' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW - 3600],
		]);
		$client->expects(self::never())->method('deleteSession');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::never())->method('warning');

		self::assertSame(['deleted' => 0, 'failed' => false, 'ended' => true, 'listed' => false], $this->revoker($client, $logger)->revokeRest(self::AUTHOR, self::CUTOFF, false));
	}

	/**
	 * From the cutoff and the clock-skew allowance on, every session the
	 * job was after has expired, and Etherpad is not asked; a second
	 * before, the last of them is still taken.
	 */
	public function testEndsWithoutAskingOnceEverySessionItWasAfterHasExpired(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->expects(self::never())->method('listSessionsOfAuthor');
		$pastIt = new FixedClock(self::CUTOFF + EtherpadClient::CLOCK_SKEW_ALLOWANCE_SECONDS);
		self::assertSame(['deleted' => 0, 'failed' => false, 'ended' => true, 'listed' => false], $this->revoker($client, clock: $pastIt)->revokeRest(self::AUTHOR, self::CUTOFF, false));

		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willReturn([
			's.bythen' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => self::CUTOFF],
		]);
		$client->expects(self::once())->method('deleteSession')->with('s.bythen');
		$justBefore = new FixedClock(self::CUTOFF + EtherpadClient::CLOCK_SKEW_ALLOWANCE_SECONDS - 1);
		self::assertSame(['deleted' => 1, 'failed' => false, 'ended' => false, 'listed' => true], $this->revoker($client, clock: $justBefore)->revokeRest(self::AUTHOR, self::CUTOFF, false));
	}

	/**
	 * Entries Etherpad lists and cannot describe stay, as whether one is
	 * live cannot be told. The revoke's first listing says how many, the
	 * job's when the request made none, while it takes the others; a later
	 * listing says nothing more.
	 */
	public function testSaysWhatItCannotTellAtTheRevokesFirstListing(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willReturnCallback(static function (string $authorId, ?int $timeout = null, ?int &$unreadable = null): array {
			$unreadable = 2;
			return ['s.live' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 60]];
		});
		$warned = [];
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(static function (string $message, array $context) use (&$warned): void {
			$warned[] = [$message, $context];
		});

		foreach ([false, true] as $listed) {
			self::assertSame(['deleted' => 1, 'failed' => false, 'ended' => false, 'listed' => true], $this->revoker($client, $logger)->revokeRest(self::AUTHOR, self::CUTOFF, $listed));
		}
		self::assertSame([[
			'Left Etherpad session entries of an account that Etherpad cannot describe; they will expire on their own.',
			['app' => 'etherpad_nextcloud', 'authorId' => self::AUTHOR, 'leftToExpire' => 2],
		]], $warned);
	}

	/**
	 * A listing of nothing but entries Etherpad cannot describe says so and
	 * ends the job: there is nothing else for it to take.
	 */
	public function testAListingOfOnlyEntriesItCannotTellSaysSoAndEnds(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willReturnCallback(static function (string $authorId, ?int $timeout = null, ?int &$unreadable = null): array {
			$unreadable = 2;
			return [];
		});
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('warning')->with(
			'Left Etherpad session entries of an account that Etherpad cannot describe; they will expire on their own.',
			['app' => 'etherpad_nextcloud', 'authorId' => self::AUTHOR, 'leftToExpire' => 2],
		);

		self::assertSame(['deleted' => 0, 'failed' => false, 'ended' => true, 'listed' => false], $this->revoker($client, $logger)->revokeRest(self::AUTHOR, self::CUTOFF, false));
	}

	/**
	 * A cutoff later than a revoke beginning now sets, as from a server
	 * whose clock is ahead, asks for a backoff without a call; once this
	 * clock has caught up, the same cutoff takes the sessions issued
	 * before it and leaves a later login's.
	 */
	public function testACutoffAheadOfThisClockWaitsForIt(): void {
		$cutoff = FixedClock::NOW + PadSessionService::SESSION_TTL_SECONDS + 1;
		$clock = new FixedClock();
		$client = $this->createMock(EtherpadClient::class);
		$client->expects(self::never())->method('listSessionsOfAuthor');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::never())->method('warning');
		$revoker = $this->revoker($client, $logger, clock: $clock);
		self::assertSame(['deleted' => 0, 'failed' => true, 'ended' => false, 'listed' => false], $revoker->revokeRest(self::AUTHOR, $cutoff, false));
		self::assertSame(['deleted' => 0, 'failed' => true, 'ended' => false, 'listed' => true], $revoker->revokeRest(self::AUTHOR, $cutoff, true));

		$clock->advance(60);
		$client = $this->createMock(EtherpadClient::class);
		$client->expects(self::once())->method('listSessionsOfAuthor')->willReturn([
			's.before' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => $cutoff],
			's.after' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => $clock->getTime() + PadSessionService::SESSION_TTL_SECONDS],
		]);
		$client->expects(self::once())->method('deleteSession')->with('s.before');
		self::assertSame(['deleted' => 1, 'failed' => false, 'ended' => false, 'listed' => true], $this->revoker($client, clock: $clock)->revokeRest(self::AUTHOR, $cutoff, true));
	}

	/** The latest cutoff a revoke beginning now sets is taken at once. */
	public function testTheLatestCutoffOfThisClockIsTaken(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->expects(self::once())->method('listSessionsOfAuthor')->willReturn([]);
		self::assertSame(['deleted' => 0, 'failed' => false, 'ended' => true, 'listed' => false], $this->revoker($client)->revokeRest(self::AUTHOR, FixedClock::NOW + PadSessionService::SESSION_TTL_SECONDS, false));
	}

	/** A pass has a job's 20 s: a slow Etherpad leaves the rest to the next. */
	public function testEndsThePassWithItsBudget(): void {
		$clock = new FixedClock();
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willReturn([
			's.one' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3600],
			's.two' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3500],
			's.three' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3400],
		]);
		$client->expects(self::exactly(2))->method('deleteSession')->willReturnCallback(static function () use ($clock): void {
			$clock->advance(10);
		});

		self::assertSame(['deleted' => 2, 'failed' => false, 'ended' => false, 'listed' => true], $this->revoker($client, clock: $clock)->revokeRest(self::AUTHOR, self::CUTOFF, false));
	}

	/**
	 * A delete without an answer from an Etherpad that answers otherwise is
	 * a refusal to a job, not an outage: twenty in a row end the pass, not
	 * five.
	 */
	public function testAsksWhetherEtherpadAnswersBeforeCountingAnOutage(): void {
		$sessions = [];
		for ($i = 0; $i < 30; $i++) {
			$sessions['s.' . $i] = ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3600];
		}
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willReturn($sessions);
		$client->method('assertAnswering');
		$client->expects(self::exactly(20))->method('deleteSession')->willThrowException(new EtherpadClientException('Connection timed out'));

		self::assertSame(['deleted' => 0, 'failed' => true, 'ended' => false, 'listed' => true], $this->revoker($client)->revokeRest(self::AUTHOR, self::CUTOFF, false));
	}

	/** A listing past 16 MiB ends the job, with a warning and no retry. */
	public function testEndsOnAListingTooLargeToRead(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willThrowException(new EtherpadTooLargeException('Etherpad API response exceeds 16777216 bytes.'));
		$client->expects(self::never())->method('deleteSession');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('warning')->with(
			'Ended the revocation of an account\'s Etherpad sessions: they are too many to list in the background; the rest expires on its own.',
			['app' => 'etherpad_nextcloud', 'authorId' => self::AUTHOR],
		);

		self::assertSame(['deleted' => 0, 'failed' => false, 'ended' => true, 'listed' => false], $this->revoker($client, $logger)->revokeRest(self::AUTHOR, self::CUTOFF, false));
	}

	/** An author Etherpad does not know holds no session. */
	public function testEndsForAnAuthorEtherpadDoesNotKnow(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willThrowException(new EtherpadRefusedException('Etherpad API error (listSessionsOfAuthor): authorID does not exist'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::never())->method('warning');

		self::assertSame(['deleted' => 0, 'failed' => false, 'ended' => true, 'listed' => false], $this->revoker($client, $logger)->revokeRest(self::AUTHOR, self::CUTOFF, false));
	}

	public function testAFailedListingAsksForTheBackoff(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willThrowException(new EtherpadClientException('Connection timed out'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('warning')->with(
			'Could not list the Etherpad sessions of an account to revoke.',
			self::callback(static fn (array $context): bool => $context['app'] === 'etherpad_nextcloud' && $context['authorId'] === self::AUTHOR && isset($context['error'])),
		);

		self::assertSame(['deleted' => 0, 'failed' => true, 'ended' => false, 'listed' => false], $this->revoker($client, $logger)->revokeRest(self::AUTHOR, self::CUTOFF, false));
	}

	/** A failed listing keeps what the revoke has listed before. */
	public function testAFailedListingKeepsAnEarlierOne(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willThrowException(new EtherpadClientException('Connection timed out'));

		self::assertSame(['deleted' => 0, 'failed' => true, 'ended' => false, 'listed' => true], $this->revoker($client)->revokeRest(self::AUTHOR, self::CUTOFF, true));
	}

	/** A key Etherpad rejects is said as that too. */
	public function testARejectedKeyIsSaidBesideTheListingThatFailed(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willThrowException(new EtherpadKeyRejectedException('Etherpad API request failed: listSessionsOfAuthor'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('error')->with(self::stringStartsWith('Etherpad rejected this Nextcloud\'s API key'));
		$logger->expects(self::once())->method('warning')->with('Could not list the Etherpad sessions of an account to revoke.');

		self::assertSame(['deleted' => 0, 'failed' => true, 'ended' => false, 'listed' => false], $this->revoker($client, $logger)->revokeRest(self::AUTHOR, self::CUTOFF, false));
	}

	/**
	 * A refused delete asks for the backoff; what was deleted still counts,
	 * and what is left is what is still there.
	 */
	public function testARefusedDeleteAsksForTheBackoff(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willReturn([
			's.refused' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 120],
			's.gone' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 90],
			's.ok' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 60],
		]);
		$client->method('deleteSession')->willReturnCallback(static function (string $id): void {
			if ($id === 's.refused') {
				throw new EtherpadRefusedException('Etherpad API error (deleteSession): internal error');
			}
			if ($id === 's.gone') {
				throw new EtherpadRefusedException('Etherpad API error (deleteSession): sessionID does not exist');
			}
		});
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('info')->with('Revoked remaining Etherpad sessions of an account.', self::callback(static fn (array $context): bool => $context['count'] === 1 && $context['remaining'] === 1));
		$logger->expects(self::once())->method('warning')->with('Could not revoke an Etherpad session of an account.', self::callback(static fn (array $context): bool => $context['authorId'] === self::AUTHOR));

		self::assertSame(['deleted' => 1, 'failed' => true, 'ended' => false, 'listed' => true], $this->revoker($client, $logger)->revokeRest(self::AUTHOR, self::CUTOFF, false));
	}

	/** Sessions found gone already are not counted as deleted, and leave no line. */
	public function testAPassThatFoundThemGoneSaysNothing(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willReturn([
			's.gone' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 60],
		]);
		$client->method('deleteSession')->willThrowException(new EtherpadRefusedException('Etherpad API error (deleteSession): sessionID does not exist'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::never())->method('info');

		self::assertSame(['deleted' => 0, 'failed' => false, 'ended' => false, 'listed' => true], $this->revoker($client, $logger)->revokeRest(self::AUTHOR, self::CUTOFF, false));
	}

	/** A pass ends at 250 deletes, and counts the ten past them as remaining. */
	public function testAPassTakesAtMost250(): void {
		$sessions = [];
		for ($i = 0; $i < 260; $i++) {
			$sessions['s.' . $i] = ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 60];
		}
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willReturn($sessions);
		$client->expects(self::exactly(250))->method('deleteSession');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('info')->with(self::anything(), self::callback(static fn (array $context): bool => $context['count'] === 250 && $context['remaining'] === 10));

		self::assertSame(['deleted' => 250, 'failed' => false, 'ended' => false, 'listed' => true], $this->revoker($client, $logger)->revokeRest(self::AUTHOR, self::CUTOFF, false));
	}

	private function revoker(EtherpadClient $client, ?LoggerInterface $logger = null, ?IJobList $jobList = null, ?FixedClock $clock = null): AuthorSessionRevoker {
		$logger ??= $this->createMock(LoggerInterface::class);
		return new AuthorSessionRevoker(
			$client,
			new SessionDeletes($client, new ManagedPadLifecycle($client, $logger), $logger),
			$jobList ?? $this->createMock(IJobList::class),
			$logger,
			$clock ?? new FixedClock(),
			$this->apiErrorLog($logger),
		);
	}
}
