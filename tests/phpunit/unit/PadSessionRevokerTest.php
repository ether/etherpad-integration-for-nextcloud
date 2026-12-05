<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * Copyright (c) 2026 Jacob Bühler
 */

namespace OCA\EtherpadNextcloud\Tests\Unit;

use OCA\EtherpadNextcloud\Exception\EtherpadClientException;
use OCA\EtherpadNextcloud\Exception\EtherpadKeyRejectedException;
use OCA\EtherpadNextcloud\Exception\EtherpadRefusedException;
use OCA\EtherpadNextcloud\BackgroundJob\RevokeAuthorSessionsJob;
use OCA\EtherpadNextcloud\Service\AuthorSessionRevoker;
use OCA\EtherpadNextcloud\Service\EtherpadClient;
use OCA\EtherpadNextcloud\Service\GroupSessionRevoker;
use OCA\EtherpadNextcloud\Service\PadSessionRevoker;
use OCA\EtherpadNextcloud\Service\PadSessionService;
use OCA\EtherpadNextcloud\Service\ManagedPadLifecycle;
use OCA\EtherpadNextcloud\Service\SessionDeletes;
use OCA\EtherpadNextcloud\Tests\Support\BuildsErrorMappers;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use OCA\EtherpadNextcloud\Tests\Support\FixedClock;

/**
 * An Etherpad session is a bearer token with a lifetime: nothing about
 * losing the share, the file or the account reaches it, and the only thing
 * that ever removed one was deleting its whole group.
 */
class PadSessionRevokerTest extends TestCase {
	use BuildsErrorMappers;

	private const AUTHOR = 'a.author';

	/** The job a revoke beginning at FixedClock::NOW queues: its author, and every session issued by then. */
	private const JOB_UNLISTED = [RevokeAuthorSessionsJob::class, ['authorId' => self::AUTHOR, 'expiryCutoff' => FixedClock::NOW + PadSessionService::SESSION_TTL_SECONDS]];

	/** As JOB_UNLISTED, after a listing, whose entries Etherpad cannot describe the request has said. */
	private const JOB = [RevokeAuthorSessionsJob::class, ['authorId' => self::AUTHOR, 'expiryCutoff' => FixedClock::NOW + PadSessionService::SESSION_TTL_SECONDS, 'listed' => true]];

	public function testRemovesEverySessionOfTheUser(): void {
		$client = $this->createMock(EtherpadClient::class);
		// A logout reads its listing whole: ending access is worth the memory.
		$client->method('listSessionsOfAuthor')->with(self::AUTHOR, self::anything(), self::anything(), self::isNull())->willReturn([
			's.one' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3600],
			's.two' => ['groupID' => 'g.BBBBBBBBBBBBBBBB', 'validUntil' => FixedClock::NOW + 3600],
		]);
		$removed = [];
		$client->method('deleteSession')->willReturnCallback(
			static function (string $id) use (&$removed): void {
				$removed[] = $id;
			}
		);

		self::assertSame(2, $this->revoker($client)->revokeAll('alice', false));
		self::assertSame(['s.one', 's.two'], $removed);
	}

	/** No author means no session was ever issued, and no round trip. */
	public function testAsksNothingForAUserWhoNeverOpenedAProtectedPad(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->expects(self::never())->method('listSessionsOfAuthor');

		self::assertSame(0, $this->revoker($client, author: '')->revokeAll('alice', false));
	}

	/**
	 * Best effort: this runs beside a logout or an unshare, and neither may
	 * fail because a pad server is unreachable.
	 */
	public function testSurvivesAnUnreachablePadServer(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')
			->willThrowException(new EtherpadClientException('Connection timed out'));

		self::assertSame(0, $this->revoker($client)->revokeAll('alice', false));
	}

	/** A session already gone is the outcome asked for, not a failure. */
	public function testCountsOnlyWhatItActuallyRemoved(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willReturn([
			's.gone' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3600],
			's.here' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3600],
		]);
		$client->method('deleteSession')->willReturnCallback(
			static function (string $id): void {
				if ($id === 's.gone') {
					throw new EtherpadClientException('sessionID does not exist');
				}
			}
		);

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::never())->method('warning');

		self::assertSame(1, $this->revoker($client, logger: $logger)->revokeAll('alice', false));
	}

	/**
	 * Etherpad keeps expired sessions until something deletes them, so an
	 * author who has used protected pads for a while carries hundreds of
	 * them. They grant nothing, and this runs inside a logout the user is
	 * waiting for — one round trip each would put the whole backlog in
	 * front of them.
	 */
	public function testLeavesExpiredSessionsToABackgroundJob(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willReturn([
			's.old' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW - 3600],
			's.live' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3600],
		]);
		$client->expects(self::once())->method('deleteSession')->with('s.live');

		self::assertSame(1, $this->revoker($client)->revokeAll('alice', false));
	}

	/**
	 * A user who has opened pads all morning holds one live session per
	 * open. Without a ceiling, a half-broken Etherpad would hold the logout
	 * for minutes; what does not fit goes to the background job, and what
	 * Etherpad cannot describe to none.
	 */
	public function testLeavesTheTailToTheJobRatherThanHoldingTheRequest(): void {
		$live = [];
		for ($i = 0; $i < 40; $i++) {
			$live['s.' . $i] = ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3600];
		}
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willReturnCallback(static function (string $authorId, ?int $timeout = null, ?int &$unreadable = null) use ($live): array {
			$unreadable = 2;
			return $live;
		});
		$client->expects(self::exactly(25))->method('deleteSession');
		$lines = [];
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('info')->willReturnCallback(static function (string $message, array $context) use (&$lines): void {
			$lines[] = [$message, $context['uid'], $context['count'], $context['leftToTheJob'], $context['leftToExpire']];
		});
		$queued = [];

		self::assertSame(25, $this->revoker($client, logger: $logger, queued: $queued)->revokeAll('alice', false));
		self::assertSame([self::JOB], $queued);
		self::assertSame([['Revoked Etherpad sessions.', 'alice', 25, 15, 2]], $lines);
	}

	/**
	 * One issued after the revoke began, which the listing still shows - it
	 * takes a second here -, goes too, and first, as no job would take it.
	 * Nothing left, no job.
	 */
	public function testASessionIssuedWhileTheRevokeListsGoesToo(): void {
		$clock = new FixedClock();
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willReturnCallback(static function () use ($clock): array {
			$clock->advance(1);
			return [
				's.later' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + PadSessionService::SESSION_TTL_SECONDS + 1],
				's.bythen' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + PadSessionService::SESSION_TTL_SECONDS],
			];
		});
		$tried = [];
		$client->method('deleteSession')->willReturnCallback(static function (string $id) use (&$tried): void {
			$tried[] = $id;
		});
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::never())->method('warning');
		$logger->expects(self::once())->method('info')->with('Revoked Etherpad sessions.', self::callback(static fn (array $context): bool => $context['count'] === 2 && $context['leftToExpire'] === 0));
		$queued = [];

		self::assertSame(2, $this->revoker($client, logger: $logger, queued: $queued, clock: $clock)->revokeAll('alice', false));
		self::assertSame(['s.later', 's.bythen'], $tried);
		self::assertSame([], $queued);
	}

	/**
	 * Every live session the listing shows goes, past the cutoff too: one
	 * the cookie held before the logout, though a server whose clock runs
	 * ahead issued it past the cutoff - an hour, beyond any allowance for
	 * skew -, and one valid a few seconds past it. An expired one in the
	 * cookie is not tried.
	 */
	public function testTakesEveryLiveSessionPastTheCutoffToo(): void {
		$pastIt = FixedClock::NOW + PadSessionService::SESSION_TTL_SECONDS + 3600;
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willReturn([
			's.later' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + PadSessionService::SESSION_TTL_SECONDS + 3],
			's.inthecookie' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => $pastIt],
			's.expired' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW - 3600],
		]);
		$tried = [];
		$client->method('deleteSession')->willReturnCallback(static function (string $id) use (&$tried): void {
			$tried[] = $id;
		});
		$queued = [];

		self::assertSame(2, $this->revoker($client, carriedIds: ['s.inthecookie', 's.expired'], queued: $queued)->revokeAll('alice', false));
		self::assertSame(['s.inthecookie', 's.later'], $tried);
		self::assertSame([], $queued);
	}

	/**
	 * A session past the cutoff the request cannot delete is left to
	 * expire, carried or not: the job takes only what the cutoff allows.
	 * Only what it takes queues it, and the line says what goes where.
	 */
	public function testASessionPastTheCutoffIsLeftToExpire(): void {
		$pastIt = FixedClock::NOW + PadSessionService::SESSION_TTL_SECONDS + 3600;
		$cases = [
			'alone' => [[], ['s.inthecookie'], [], ['Revoked no Etherpad sessions; they will expire on their own.', null, 1]],
			'not carried' => [[], [], [], ['Revoked no Etherpad sessions; they will expire on their own.', null, 1]],
			'beside one the job takes' => [
				['s.other' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3600]],
				['s.inthecookie'],
				[self::JOB],
				['Revoked no Etherpad sessions yet; a background job takes some, the rest will expire on their own.', 1, 1],
			],
		];
		foreach ($cases as $case => [$others, $carried, $jobs, $line]) {
			$client = $this->createMock(EtherpadClient::class);
			$client->method('listSessionsOfAuthor')->willReturn(['s.inthecookie' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => $pastIt]] + $others);
			$client->method('deleteSession')->willThrowException(new EtherpadRefusedException('Etherpad API error (deleteSession): internal error'));
			$lines = [];
			$logger = $this->createMock(LoggerInterface::class);
			$logger->method('warning')->willReturnCallback(static function (string $message, array $context) use (&$lines): void {
				if (array_key_exists('leftToExpire', $context)) {
					$lines[] = [$message, $context['leftToTheJob'] ?? null, $context['leftToExpire']];
				}
			});
			$queued = [];

			self::assertSame(0, $this->revoker($client, logger: $logger, carriedIds: $carried, queued: $queued)->revokeAll('alice', false), $case);
			self::assertSame($jobs, $queued, $case);
			self::assertSame([$line], $lines, $case);
		}
	}

	/**
	 * The listing comes oldest first and must not decide the order: the
	 * carried sessions expire before the others here, and each kind is
	 * listed, and carried, in the order it expires, so a part taken in the
	 * listing's or the cookie's order, or a carried one behind the others,
	 * would show. The four parts share one ceiling of 25 attempts and count
	 * what they leave apart - all of it to expire when no job can be
	 * queued.
	 */
	public function testTheFourPartsShareTheCeilingAndTheCount(): void {
		$pastIt = FixedClock::NOW + PadSessionService::SESSION_TTL_SECONDS + 3600;
		$sessions = [];
		for ($i = 0; $i < 30; $i++) {
			$sessions['s.other' . $i] = ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3600 + $i];
		}
		foreach (['s.carried0', 's.carried1'] as $i => $id) {
			$sessions[$id] = ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 60 + $i];
		}
		foreach (['s.past0', 's.past1', 's.past2', 's.past3'] as $i => $id) {
			$sessions[$id] = ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => $pastIt + $i];
		}
		$expected = ['s.past1', 's.past0', 's.carried1', 's.carried0', 's.past3', 's.past2'];
		for ($i = 29; $i > 10; $i--) {
			$expected[] = 's.other' . $i;
		}
		foreach ([true, false] as $queues) {
			$client = $this->createMock(EtherpadClient::class);
			$client->method('listSessionsOfAuthor')->willReturnCallback(static function (string $authorId, ?int $timeout = null, ?int &$unreadable = null) use ($sessions): array {
				$unreadable = 2;
				return $sessions;
			});
			$tried = [];
			$client->method('deleteSession')->willReturnCallback(static function (string $id) use (&$tried): void {
				$tried[] = $id;
				if (str_starts_with($id, 's.past')) {
					throw new EtherpadRefusedException('Etherpad API error (deleteSession): internal error');
				}
			});
			$lines = [];
			$logger = $this->createMock(LoggerInterface::class);
			$logger->method('info')->willReturnCallback(static function (string $message, array $context) use (&$lines): void {
				$lines[] = [$context['count'], $context['leftToTheJob'] ?? null, $context['leftToExpire']];
			});
			$queued = [];

			self::assertSame(21, $this->revoker($client, logger: $logger, carriedIds: ['s.carried0', 's.past0', 's.carried1', 's.past1'], queued: $queued, queues: $queues)->revokeAll('alice', false));
			self::assertSame($expected, $tried);
			self::assertSame($queues ? [[21, 11, 6]] : [[21, null, 17]], $lines);
			self::assertSame($queues ? [self::JOB] : [], $queued);
		}
	}

	/**
	 * A part that spends the budget - its time, or twenty refusals in a
	 * row - starts no delete of the parts after it: those issued by the
	 * cutoff go to the job whole, and what is left past it expires.
	 */
	public function testASpentPartLeavesTheRestToTheJob(): void {
		$pastIt = FixedClock::NOW + PadSessionService::SESSION_TTL_SECONDS + 3600;
		$cases = [
			'out of time' => [2, false, ['s.past0'], ['Revoked Etherpad sessions.', 3, 1]],
			'twenty refusals' => [21, true, array_map(static fn (int $i): string => 's.past' . $i, range(0, 19)), ['Revoked no Etherpad sessions yet; a background job takes some, the rest will expire on their own.', 3, 21]],
		];
		foreach ($cases as $case => [$pastCount, $refuses, $expected, $line]) {
			$clock = new FixedClock();
			$sessions = [];
			for ($i = 0; $i < 3; $i++) {
				$sessions['s.other' . $i] = ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3600];
			}
			$carried = [];
			for ($i = 0; $i < $pastCount; $i++) {
				$carried[] = 's.past' . $i;
				$sessions['s.past' . $i] = ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => $pastIt];
			}
			$client = $this->createMock(EtherpadClient::class);
			$client->method('listSessionsOfAuthor')->willReturn($sessions);
			$tried = [];
			$client->method('deleteSession')->willReturnCallback(static function (string $id) use ($clock, $refuses, &$tried): void {
				$tried[] = $id;
				if ($refuses) {
					throw new EtherpadRefusedException('Etherpad API error (deleteSession): internal error');
				}
				// Most of the request's two seconds.
				$clock->advanceMicros(1_500_000);
			});
			$lines = [];
			$logger = $this->createMock(LoggerInterface::class);
			foreach (['info', 'warning'] as $level) {
				$logger->method($level)->willReturnCallback(static function (string $message, array $context) use (&$lines): void {
					if (array_key_exists('leftToExpire', $context)) {
						$lines[] = [$message, $context['leftToTheJob'] ?? null, $context['leftToExpire']];
					}
				});
			}
			$queued = [];

			$this->revoker($client, logger: $logger, carriedIds: $carried, queued: $queued, clock: $clock)->revokeAll('alice', false);
			self::assertSame($expected, $tried, $case);
			self::assertSame([$line], $lines, $case);
			self::assertSame([self::JOB], $queued, $case);
		}
	}

	/**
	 * A delete or a disable queues the account's job a minute out whatever
	 * its request left: an open under way may issue its session after the
	 * listing, also when the listing held nothing. What the request left
	 * goes to a job at once too, which does not wait for them, and counts
	 * what Etherpad cannot describe where the request did not. Only what
	 * the request left is said to go to the job, and only a job that was
	 * queued.
	 */
	public function testCatchingOpensUnderWayQueuesTheJobAMinuteOut(): void {
		$live = ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3600];
		$later = static fn (array $job): array => [$job[0], $job[1] + ['opensUnderWay' => true], FixedClock::NOW + 60];
		$notQueued = ['Could not queue the revocation of an account\'s remaining Etherpad sessions; they will expire on their own.', null, null];
		// [listed, entries it cannot describe, whether the job list takes rows, the rows, the lines]
		$cases = [
			'none listed' => [[], 0, true, [$later(self::JOB)], []],
			'only entries it cannot describe' => [[], 2, true, [$later(self::JOB)], [['Revoked no Etherpad sessions; they will expire on their own.', null, 2]]],
			'all taken' => [['s.a' => $live], 0, true, [$later(self::JOB)], [['Revoked Etherpad sessions.', null, 0]]],
			'some left' => [['s.a' => $live, 's.refused' => $live], 0, true, [self::JOB, $later(self::JOB)], [['Revoked Etherpad sessions.', 1, 0]]],
			'some left, not queued' => [['s.a' => $live, 's.refused' => $live], 0, false, [], [$notQueued, $notQueued, ['Revoked Etherpad sessions.', null, 1]]],
			'not listed' => [null, 0, true, [self::JOB_UNLISTED, $later(self::JOB)], [['Could not list the Etherpad sessions to revoke; a background job takes them.', null, null]]],
			'not listed, not queued' => [null, 0, false, [], [$notQueued, $notQueued, ['Could not list the Etherpad sessions to revoke; they will expire on their own.', null, null]]],
		];
		foreach ($cases as $case => [$sessions, $undescribed, $queues, $jobs, $lines]) {
			$client = $this->createMock(EtherpadClient::class);
			if ($sessions === null) {
				$client->method('listSessionsOfAuthor')->willThrowException(new EtherpadClientException('Etherpad API request failed: timeout'));
			} else {
				$client->method('listSessionsOfAuthor')->willReturnCallback(static function (string $authorId, ?int $timeout = null, ?int &$unreadable = null) use ($sessions, $undescribed): array {
					$unreadable = $undescribed;
					return $sessions;
				});
			}
			$client->method('deleteSession')->willReturnCallback(static function (string $id): void {
				if ($id === 's.refused') {
					throw new EtherpadRefusedException('Etherpad API error (deleteSession): internal error');
				}
			});
			$said = [];
			$logger = $this->createMock(LoggerInterface::class);
			foreach (['info', 'warning'] as $level) {
				$logger->method($level)->willReturnCallback(static function (string $message, array $context) use (&$said): void {
					if ($message !== 'Could not revoke an Etherpad session.') {
						$said[] = [$message, $context['leftToTheJob'] ?? null, $context['leftToExpire'] ?? null];
					}
				});
			}
			$queued = [];

			$this->revoker($client, logger: $logger, queued: $queued, queues: $queues)->revokeAll('alice', true);
			self::assertSame($jobs, $queued, $case);
			self::assertSame($lines, $said, $case);
		}
	}

	/**
	 * An open under way issues its session after the request's listing,
	 * which found nothing: the job a minute later takes it, as its open set
	 * its expiry by the cutoff, and leaves a session valid past it.
	 */
	public function testTheJobTakesWhatAnOpenUnderWayIssued(): void {
		$clock = new FixedClock();
		$cutoff = FixedClock::NOW + PadSessionService::SESSION_TTL_SECONDS;
		$listings = [[], [
			's.underway' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => $cutoff],
			's.later' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => $cutoff + 1],
		]];
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willReturnCallback(static function () use (&$listings): array {
			return array_shift($listings);
		});
		$deleted = [];
		$client->method('deleteSession')->willReturnCallback(static function (string $id) use (&$deleted): void {
			$deleted[] = $id;
		});
		$logger = $this->createMock(LoggerInterface::class);
		$sessions = $this->createMock(PadSessionService::class);
		$sessions->method('cachedAuthorId')->willReturn(self::AUTHOR);
		$sessions->method('carriedSessionIds')->willReturn([]);
		$queued = [];
		$authorSessions = $this->authorSessions($client, $logger, $queued, $clock);
		$revoker = new PadSessionRevoker($client, $sessions, $logger, $clock, $this->createMock(GroupSessionRevoker::class), $this->deletes($client, $logger), $this->apiErrorLog(), $authorSessions);

		self::assertSame(0, $revoker->revokeAll('alice', true));
		self::assertCount(1, $queued);
		[, $argument, $runAfter] = $queued[0];
		$clock->advance($runAfter - $clock->getTime());
		self::assertSame(1, $authorSessions->revokeRest($argument['authorId'], $argument['expiryCutoff'], ($argument['listed'] ?? null) === true)['deleted']);
		self::assertSame(['s.underway'], $deleted);
	}

	/** An author Etherpad does not know, one kept across a reset of it, holds nothing: no line, no job. */
	public function testAnAuthorEtherpadDoesNotKnowHoldsNothing(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willThrowException(new EtherpadRefusedException('Etherpad API error (listSessionsOfAuthor): authorID does not exist'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::never())->method('warning');
		$logger->expects(self::never())->method('error');
		$queued = [];

		self::assertSame(0, $this->revoker($client, logger: $logger, queued: $queued)->revokeAll('alice', false));
		self::assertSame([], $queued);
	}

	/**
	 * Etherpad not answering the listing hands the whole revoke to the job;
	 * a job that cannot be queued leaves the sessions to expire, and says
	 * so twice: the queue's line and the revoke's.
	 */
	public function testAListingWithoutAnAnswerGoesToTheJob(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willThrowException(new EtherpadClientException('Connection timed out'));
		foreach ([true, false] as $queues) {
			$lines = [];
			$logger = $this->createMock(LoggerInterface::class);
			$logger->method('warning')->willReturnCallback(static function (string $message, array $context) use (&$lines): void {
				$lines[] = [$message, $context['app'], $context['uid'] ?? $context['authorId'], isset($context['error'])];
			});
			$queued = [];

			self::assertSame(0, $this->revoker($client, logger: $logger, queued: $queued, queues: $queues)->revokeAll('alice', false));
			self::assertSame($queues ? [[
				'Could not list the Etherpad sessions to revoke; a background job takes them.', 'etherpad_nextcloud', 'alice', true,
			]] : [
				['Could not queue the revocation of an account\'s remaining Etherpad sessions; they will expire on their own.', 'etherpad_nextcloud', self::AUTHOR, true],
				['Could not list the Etherpad sessions to revoke; they will expire on their own.', 'etherpad_nextcloud', 'alice', true],
			], $lines);
			self::assertSame($queues ? [self::JOB_UNLISTED] : [], $queued);
		}
	}

	/** What is left with no job queued is left to expire, and the line says so. */
	public function testWhatNoJobTakesIsLeftToExpire(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willReturn([
			's.refused' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3600],
		]);
		$client->method('deleteSession')->willThrowException(new EtherpadRefusedException('Etherpad API error (deleteSession): internal error'));
		$lines = [];
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(static function (string $message, array $context) use (&$lines): void {
			if (array_key_exists('leftToExpire', $context)) {
				$lines[] = [$message, $context['leftToExpire'], $context['leftToTheJob'] ?? null];
			}
		});

		self::assertSame(0, $this->revoker($client, logger: $logger, queues: false)->revokeAll('alice', false));
		self::assertSame([['Revoked no Etherpad sessions; they will expire on their own.', 1, null]], $lines);
	}

	/**
	 * An Etherpad that fails fast - a rotated api key, a 500 - spends a few
	 * calls and lines, not one per live session: twenty refusals in a row
	 * end the revoke, and in a request five failures without an answer do,
	 * with no call spent on asking whether it answers.
	 */
	public function testAFastFailingPadServerIsStoppedEarly(): void {
		$live = [];
		for ($i = 0; $i < 400; $i++) {
			$live['s.' . $i] = ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3600];
		}
		$failures = [
			'refused' => [new EtherpadRefusedException('Etherpad API error (deleteSession): internal error'), 20],
			'no answer' => [new EtherpadClientException('Etherpad API HTTP error (500)'), 5],
		];
		foreach ($failures as $case => [$failure, $calls]) {
			$client = $this->createMock(EtherpadClient::class);
			$client->method('listSessionsOfAuthor')->willReturn($live);
			$client->expects(self::never())->method('assertAnswering');
			$client->expects(self::exactly($calls))->method('deleteSession')->willThrowException($failure);

			self::assertSame(0, $this->revoker($client)->revokeAll('alice', false), $case);
		}
	}

	/**
	 * A full cookie whose every delete Etherpad refuses: twenty calls, all
	 * on carried sessions, and every live session is reported as left to
	 * the job - the five carried ones never tried among them.
	 */
	public function testACookieOfRefusedDeletesIsReportedAsLeft(): void {
		$carried = [];
		$sessions = [];
		for ($i = 0; $i < 25; $i++) {
			$carried[] = 's.carried' . $i;
			$sessions['s.carried' . $i] = ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3600];
		}
		// Others the author holds, which the carried ones go before.
		for ($i = 0; $i < 10; $i++) {
			$sessions = ['s.other' . $i => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3600]] + $sessions;
		}
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willReturn($sessions);
		$tried = [];
		$client->method('deleteSession')->willReturnCallback(static function (string $id) use (&$tried): void {
			$tried[] = $id;
			throw new EtherpadRefusedException('Etherpad API error (deleteSession): refused');
		});
		$left = null;
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(static function (string $message, array $context) use (&$left): void {
			if (array_key_exists('leftToTheJob', $context)) {
				$left = [$message, $context['app'], $context['leftToTheJob']];
			}
		});

		self::assertSame(0, $this->revoker($client, logger: $logger, carriedIds: $carried)->revokeAll('alice', false));
		self::assertSame(array_slice($carried, 0, 20), $tried);
		self::assertSame(['Revoked no Etherpad sessions yet; a background job takes them.', 'etherpad_nextcloud', 35], $left);
	}

	/**
	 * Answers that are neither deletes nor a row of refusals - sessions
	 * already gone between refusals - still stop at the ceiling of 25.
	 */
	public function testMixedAnswersStopAtTheCeiling(): void {
		$live = [];
		for ($i = 0; $i < 400; $i++) {
			$live['s.' . $i] = ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3600];
		}
		$calls = 0;
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willReturn($live);
		$client->method('deleteSession')->willReturnCallback(static function () use (&$calls): void {
			$calls++;
			throw new EtherpadRefusedException($calls % 2 === 0 ? 'Etherpad API error (deleteSession): sessionID does not exist' : 'Etherpad API error (deleteSession): internal error');
		});

		self::assertSame(0, $this->revoker($client)->revokeAll('alice', false));
		self::assertSame(25, $calls);
	}

	/**
	 * What is reported as left behind is only ever a live session: the
	 * expired tail, hundreds of entries, would hide the one number that
	 * says a revoke did not finish.
	 */
	public function testTheExpiredTailIsNotReportedAsLeftBehind(): void {
		$sessions = [];
		for ($i = 0; $i < 30; $i++) {
			$sessions['live.' . $i] = ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3600];
		}
		// Well past expiry: a session that ran out ten seconds ago is
		// treated as live here, because Etherpad's clock decides and ours
		// may be ahead of it.
		for ($i = 0; $i < 800; $i++) {
			$sessions['dead.' . $i] = ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW - 3600];
		}
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willReturn($sessions);

		$reported = null;
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('info')->willReturnCallback(
			static function (string $message, array $context) use (&$reported): void {
				$reported = $context['leftToTheJob'] ?? null;
			}
		);

		self::assertSame(25, $this->revoker($client, logger: $logger)->revokeAll('alice', false));
		self::assertSame(5, $reported);
	}

	/**
	 * Etherpad judges `validUntil` against its own clock. If ours runs
	 * ahead, a session we would call expired is one it still honours, and
	 * skipping it leaves exactly the access a logout is meant to take away.
	 */
	public function testRevokesASessionThatOnlyOurClockCallsExpired(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willReturn([
			's.justexpired' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW - 30],
			's.longgone' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW - 3600],
		]);
		$client->expects(self::once())->method('deleteSession')->with('s.justexpired');

		self::assertSame(1, $this->revoker($client)->revokeAll('alice', false));
	}

	/**
	 * The budget only describes the run if it reaches the calls it bounds.
	 * A deadline checked between them says when the last one may start, not
	 * when it must end – with the client's own timeout that is two seconds
	 * promised and seventeen possible, inside a logout somebody is waiting
	 * for.
	 */
	public function testGivesEveryCallWhatIsLeftOfTheBudget(): void {
		$client = $this->createMock(EtherpadClient::class);
		$listingTimeout = 'unset';
		$client->method('listSessionsOfAuthor')->willReturnCallback(
			static function (string $authorId, ?int $timeout = null) use (&$listingTimeout): array {
				$listingTimeout = $timeout;
				return ['s.one' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3600]];
			}
		);
		$deleteTimeout = 'unset';
		$client->method('deleteSession')->willReturnCallback(
			static function (string $id, ?int $timeout = null) use (&$deleteTimeout): void {
				$deleteTimeout = $timeout;
			}
		);

		$this->revoker($client)->revokeAll('alice', false);

		foreach (['listing' => $listingTimeout, 'delete' => $deleteTimeout] as $what => $timeout) {
			self::assertNotSame('unset', $timeout, "the {$what} was never made");
			self::assertNotNull($timeout, "the {$what} went out with the client default");
			self::assertLessThanOrEqual(2, $timeout, "the {$what} may not outlast the budget");
			self::assertGreaterThanOrEqual(1, $timeout);
		}
	}

	/**
	 * The ceiling must not spend itself on other sessions and leave the
	 * one in front of the person who just logged out. Those opened since
	 * in another browser expire later here, and would go first without
	 * the carried ones ahead of them.
	 */
	public function testTakesTheSessionThisBrowserIsCarryingFirst(): void {
		$sessions = [];
		for ($i = 0; $i < 30; $i++) {
			$sessions['s.since' . $i] = ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3600];
		}
		$sessions['s.inthecookie'] = ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 60];

		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willReturn($sessions);
		$removed = [];
		$client->method('deleteSession')->willReturnCallback(
			static function (string $id) use (&$removed): void {
				$removed[] = $id;
			}
		);

		$this->revoker($client, carriedIds: ['s.inthecookie'])->revokeAll('alice', false);

		self::assertContains('s.inthecookie', $removed, 'the cookie session outlived the ceiling');
		self::assertSame('s.inthecookie', $removed[0], 'and it should have gone first');
	}

	/**
	 * A full cookie is revoked in full.
	 *
	 * Taking the carried ids first only reaches all of them if the ceiling
	 * covers a whole cookie; a lower one would revoke a prefix and leave
	 * the tail. This asks for the property rather than the number, so it
	 * stays green while the two move together and falls when they part.
	 * A session of another browser past the cutoff, which no job takes
	 * either, must not take a carried one's place.
	 */
	public function testRevokesEveryIdAFullCookieCanHold(): void {
		$carried = [];
		$sessions = [];
		for ($i = 0; $i < PadSessionService::MAX_SESSION_IDS; $i++) {
			$id = 's.carried' . $i;
			$carried[] = $id;
			$sessions[$id] = ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3600];
		}
		// Plenty more behind them, so the ceiling is the only thing that
		// could stop the carried ones being reached.
		for ($i = 0; $i < 200; $i++) {
			$sessions['s.other' . $i] = ['groupID' => 'g.BBBBBBBBBBBBBBBB', 'validUntil' => FixedClock::NOW + 3600];
		}
		$sessions['s.pastit'] = ['groupID' => 'g.BBBBBBBBBBBBBBBB', 'validUntil' => FixedClock::NOW + PadSessionService::SESSION_TTL_SECONDS + 3600];

		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willReturn($sessions);
		$removed = [];
		$client->method('deleteSession')->willReturnCallback(
			static function (string $id) use (&$removed): void {
				$removed[] = $id;
			}
		);

		$this->revoker($client, carriedIds: $carried)->revokeAll('alice', false);

		foreach ($carried as $id) {
			self::assertContains($id, $removed, "{$id} was in the cookie and survived the logout");
		}
	}

	/** An id the cookie carries for some other author changes nothing. */
	public function testIgnoresCarriedIdsThatAreNotThisAuthorsSessions(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willReturn([
			's.mine' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3600],
		]);
		$client->expects(self::once())->method('deleteSession')->with('s.mine');

		self::assertSame(1, $this->revoker($client, carriedIds: ['s.somebodyelse'])->revokeAll('alice', false));
	}

	/**
	 * Reading the cached author is a database round trip. If it took the
	 * budget, no listing starts on top of it: it would overrun by a call.
	 * The job takes it all, with the cutoff of the second the revoke began,
	 * and for a delete or a disable a minute out as well, leaving what
	 * Etherpad cannot describe to the row due at once where there is one.
	 */
	public function testDoesNotStartTheListingWithoutTimeForIt(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->expects(self::never())->method('listSessionsOfAuthor');
		$notQueued = ['Could not queue the revocation of an account\'s remaining Etherpad sessions; they will expire on their own.', 'etherpad_nextcloud', null, self::AUTHOR];
		$taken = ['No time left to revoke Etherpad sessions; a background job takes them.', 'etherpad_nextcloud', 'alice', self::AUTHOR];
		$expiring = ['No time left to revoke Etherpad sessions; they will expire on their own.', 'etherpad_nextcloud', 'alice', self::AUTHOR];
		// [queued at once, queued a minute out, a delete or a disable, the rows, the lines]
		$cases = [
			'a logout' => [true, true, false, ['at once'], [$taken]],
			'a logout, not queued' => [false, false, false, [], [$notQueued, $expiring]],
			'a disable' => [true, true, true, ['at once', 'later, left to it'], [$taken]],
			'a disable, only a minute out' => [false, true, true, ['later'], [$notQueued, $taken]],
			'a disable, not queued' => [false, false, true, [], [$notQueued, $notQueued, $expiring]],
		];

		foreach ($cases as $case => [$queues, $schedules, $catchOpensUnderWay, $rows, $said]) {
			// The lookup moves the clock rather than the test sleeping through
			// it: 2.1 seconds of real time bought one assertion and made the
			// result depend on the runner, which is what the injected clock is
			// for.
			$clock = new FixedClock();
			$sessions = $this->createMock(PadSessionService::class);
			$sessions->method('cachedAuthorId')->willReturnCallback(
				static function () use ($clock): string {
					$clock->advanceMicros(2_100_000);
					return self::AUTHOR;
				}
			);
			$lines = [];
			$logger = $this->createMock(LoggerInterface::class);
			$logger->method('warning')->willReturnCallback(static function (string $message, array $context) use (&$lines): void {
				$lines[] = [$message, $context['app'], $context['uid'] ?? null, $context['authorId']];
			});
			$queued = [];

			$revoker = new PadSessionRevoker($client, $sessions, $logger, $clock, $this->createMock(GroupSessionRevoker::class), $this->deletes($client, $logger), $this->apiErrorLog(), $this->authorSessions($client, $logger, $queued, $clock, $queues, $schedules));

			self::assertSame(0, $revoker->revokeAll('alice', $catchOpensUnderWay), $case);
			self::assertSame(array_map(static fn (string $row): array => match ($row) {
				'at once' => self::JOB_UNLISTED,
				'later' => [self::JOB_UNLISTED[0], self::JOB_UNLISTED[1] + ['opensUnderWay' => true], $clock->getTime() + 60],
				'later, left to it' => [self::JOB[0], self::JOB[1] + ['opensUnderWay' => true], $clock->getTime() + 60],
			}, $rows), $queued, $case);
			self::assertSame($said, $lines, $case);
		}
	}

	/**
	 * A live session the pad server refused is exactly as left behind as
	 * one the budget never reached, and the summary is what says whether a
	 * logout finished its job.
	 */
	public function testCountsARefusedDeleteAsLeftBehind(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willReturn([
			's.ok' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3600],
			's.refused' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3600],
		]);
		$client->method('deleteSession')->willReturnCallback(
			static function (string $id): void {
				if ($id === 's.refused') {
					throw new EtherpadClientException('internal error');
				}
			}
		);

		$reported = null;
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('info')->willReturnCallback(
			static function (string $message, array $context) use (&$reported): void {
				$reported = $context['leftToTheJob'] ?? null;
			}
		);

		self::assertSame(1, $this->revoker($client, logger: $logger)->revokeAll('alice', false));
		self::assertSame(1, $reported, 'the refused session is left behind, not merely warned about');
	}

	/**
	 * A run that removed nothing must not be logged as one that revoked.
	 * That line is the shape of the failure an admin greps for.
	 */
	public function testDoesNotClaimToHaveRevokedWhenItDidNot(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willReturn([
			's.refused' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3600],
		]);
		$client->method('deleteSession')->willThrowException(new EtherpadClientException('internal error'));

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::never())->method('info');
		$logger->expects(self::exactly(2))->method('warning');

		self::assertSame(0, $this->revoker($client, logger: $logger)->revokeAll('alice', false));
	}

	/**
	 * An index entry Etherpad cannot describe cannot be revoked either —
	 * deleteSession answers that it does not exist — so it belongs in the
	 * number that says a logout did not finish. The client counts them; the
	 * revoke must not drop the count on the way in.
	 */
	public function testCountsIndexEntriesItCannotClassify(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willReturnCallback(
			static function (string $authorId, ?int $timeout = null, ?int &$unreadable = null): array {
				$unreadable = 3;
				return ['s.live' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3600]];
			}
		);

		$reported = null;
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('info')->willReturnCallback(
			static function (string $message, array $context) use (&$reported): void {
				$reported = $context['leftToExpire'] ?? null;
			}
		);
		$queued = [];

		self::assertSame(1, $this->revoker($client, logger: $logger, queued: $queued)->revokeAll('alice', false));
		self::assertSame(3, $reported, 'the entries it could not read are left behind too');
		self::assertSame([], $queued, 'and to no job, which could not read them either');
	}

	/**
	 * The pads of files leaving Files take their groups' live sessions
	 * along, each group asked once, within one budget. A group that holds
	 * other pads too keeps them - a legacy file may name someone else's -
	 * and a group gone already has none left. A public pad has no group.
	 * A group without a live session is not asked what it holds.
	 */
	public function testThePadsOfDeletedFilesTakeTheirGroupsSessions(): void {
		$client = $this->createMock(EtherpadClient::class);
		$padsAsked = [];
		$client->method('listPads')->willReturnCallback(static function (string $group) use (&$padsAsked): array {
			$padsAsked[] = $group;
			return match ($group) {
				'g.AAAAAAAAAAAAAAAA' => ['g.AAAAAAAAAAAAAAAA$one'],
				'g.BBBBBBBBBBBBBBBB' => [],
				'g.CCCCCCCCCCCCCCCC' => ['g.CCCCCCCCCCCCCCCC$three', 'g.CCCCCCCCCCCCCCCC$someone-elses'],
				default => throw new EtherpadClientException('groupID does not exist'),
			};
		});
		$listed = [];
		$client->method('listSessionsOfGroup')->willReturnCallback(static function (string $group) use (&$listed): array {
			$listed[] = $group;
			$old = ['s.old.' . $group => ['groupID' => $group, 'validUntil' => FixedClock::NOW - 3600]];
			return $group === 'g.EEEEEEEEEEEEEEEE' ? $old : $old + ['s.' . $group => ['groupID' => $group, 'validUntil' => FixedClock::NOW + 3600]];
		});
		$removed = [];
		$client->method('deleteSession')->willReturnCallback(static function (string $id) use (&$removed): void {
			$removed[] = $id;
		});
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::never())->method('warning');
		$queued = [];

		$count = $this->revoker($client, logger: $logger, groupSessions: $this->queueRecorder($queued))->revokeForPads([
			'g.AAAAAAAAAAAAAAAA$one',
			'g.AAAAAAAAAAAAAAAA$one',
			'g.BBBBBBBBBBBBBBBB$two',
			'g.CCCCCCCCCCCCCCCC$three',
			'g.DDDDDDDDDDDDDDDD$gone',
			'g.EEEEEEEEEEEEEEEE$quiet',
			'nc-public',
		]);

		self::assertSame(2, $count);
		self::assertSame(['g.AAAAAAAAAAAAAAAA', 'g.BBBBBBBBBBBBBBBB', 'g.CCCCCCCCCCCCCCCC', 'g.DDDDDDDDDDDDDDDD', 'g.EEEEEEEEEEEEEEEE'], $listed);
		self::assertSame(['g.AAAAAAAAAAAAAAAA', 'g.BBBBBBBBBBBBBBBB', 'g.CCCCCCCCCCCCCCCC', 'g.DDDDDDDDDDDDDDDD'], $padsAsked, 'not a group without a live session');
		self::assertSame(['s.g.AAAAAAAAAAAAAAAA', 's.g.BBBBBBBBBBBBBBBB'], $removed);
		// Every group but the one gone goes to the background job, which
		// takes what an open under way makes after the listing here, and
		// judges C by where its other pad's file is.
		self::assertSame(['g.AAAAAAAAAAAAAAAA', 'g.BBBBBBBBBBBBBBBB', 'g.CCCCCCCCCCCCCCCC', 'g.EEEEEEEEEEEEEEEE'], $queued);
	}

	/**
	 * A group that cannot be asked is a warning, and the others go on; a
	 * budget spent leaves the groups not yet asked, with a line that says
	 * how many. Each of them goes to the background job.
	 */
	public function testAGroupThatCannotBeAskedGoesToTheBackground(): void {
		$client = $this->createMock(EtherpadClient::class);
		$clock = new FixedClock();
		$client->method('listSessionsOfGroup')->willReturnCallback(static function (string $group) use ($clock): array {
			if ($group === 'g.AAAAAAAAAAAAAAAA') {
				throw new EtherpadClientException('Connection timed out');
			}
			$clock->advance(2);
			return [];
		});
		$lines = [];
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(static function (string $message, array $context) use (&$lines): void {
			$lines[] = [$message, $context['groupId'] ?? $context['groupsLeft'] ?? null];
		});
		$queued = [];
		$revoker = new PadSessionRevoker($client, $this->createMock(PadSessionService::class), $logger, $clock, $this->queueRecorder($queued), $this->deletes($client, $logger), $this->apiErrorLog(), $this->authorSessions($client, $logger));

		$revoker->revokeForPads(['g.AAAAAAAAAAAAAAAA$a', 'g.BBBBBBBBBBBBBBBB$b', 'g.CCCCCCCCCCCCCCCC$c', 'g.DDDDDDDDDDDDDDDD$d']);

		self::assertSame([
			['Could not tell which Etherpad sessions to revoke; a background job tries again.', 'g.AAAAAAAAAAAAAAAA'],
			// B's sessions took the rest: C's and D's go unasked.
			['Not every group could be asked for its Etherpad sessions to revoke; a background job takes them.', 2],
		], $lines);
		self::assertSame(['g.AAAAAAAAAAAAAAAA', 'g.BBBBBBBBBBBBBBBB', 'g.CCCCCCCCCCCCCCCC', 'g.DDDDDDDDDDDDDDDD'], $queued);
	}

	/**
	 * A key Etherpad rejects is said as that too, beside what could not be
	 * revoked: an account's sessions, and a deleted pad's group's.
	 */
	public function testARejectedKeyIsSaidBesideWhatCouldNotBeRevoked(): void {
		$rejected = new EtherpadKeyRejectedException('Etherpad API request failed: listSessionsOfAuthor');
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willThrowException($rejected);
		$client->method('listSessionsOfGroup')->willThrowException($rejected);
		$lines = [];
		$logger = $this->createMock(LoggerInterface::class);
		foreach (['error', 'warning'] as $level) {
			$logger->method($level)->willReturnCallback(static function (string $message) use (&$lines, $level): void {
				$lines[] = [$level, $message];
			});
		}

		$this->revoker($client, logger: $logger)->revokeAll('alice', false);
		$this->revoker($client, logger: $logger)->revokeForPads(['g.AAAAAAAAAAAAAAAA$a']);

		self::assertSame(['error', 'warning', 'error', 'warning'], array_column($lines, 0));
		self::assertStringStartsWith('Etherpad rejected this Nextcloud\'s API key', $lines[0][1]);
		self::assertSame('Could not list the Etherpad sessions to revoke; a background job takes them.', $lines[1][1]);
		self::assertStringStartsWith('Etherpad rejected this Nextcloud\'s API key', $lines[2][1]);
		self::assertSame('Could not tell which Etherpad sessions to revoke; a background job tries again.', $lines[3][1]);
	}

	/**
	 * Each group's sessions go before the next group is asked. With every
	 * call taking 0.3 s, listing three groups first took the budget, and
	 * no session went; now the first group's does. The second group's
	 * sessions are listed, and left to the background job with the third,
	 * which is not asked.
	 */
	public function testASlowPadServerStillRevokesTheFirstGroupsSessions(): void {
		$clock = new FixedClock();
		$slow = static function () use ($clock): void {
			$clock->advanceMicros(300_000);
		};
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listPads')->willReturnCallback(static function (string $group) use ($slow): array {
			$slow();
			return [$group . '$pad'];
		});
		$client->method('listSessionsOfGroup')->willReturnCallback(static function (string $group) use ($slow): array {
			$slow();
			return ['s.' . $group => ['groupID' => $group, 'validUntil' => FixedClock::NOW + 3600]];
		});
		$removed = [];
		$client->method('deleteSession')->willReturnCallback(static function (string $id) use ($slow, &$removed): void {
			$slow();
			$removed[] = $id;
		});
		$lines = [];
		$logger = $this->createMock(LoggerInterface::class);
		foreach (['info', 'warning'] as $level) {
			$logger->method($level)->willReturnCallback(static function (string $message, array $context) use (&$lines): void {
				$lines[] = [$message, $context['count'] ?? $context['groupsLeft'] ?? null, $context['leftToTheJob'] ?? null];
			});
		}
		$queued = [];
		$revoker = new PadSessionRevoker($client, $this->createMock(PadSessionService::class), $logger, $clock, $this->queueRecorder($queued), $this->deletes($client, $logger), $this->apiErrorLog(), $this->authorSessions($client, $logger));

		$count = $revoker->revokeForPads(['g.AAAAAAAAAAAAAAAA$pad', 'g.BBBBBBBBBBBBBBBB$pad', 'g.CCCCCCCCCCCCCCCC$pad']);

		self::assertSame(1, $count);
		self::assertSame(['s.g.AAAAAAAAAAAAAAAA'], $removed);
		self::assertSame([
			['Not every group could be asked for its Etherpad sessions to revoke; a background job takes them.', 1, null],
			['Revoked Etherpad sessions.', 1, 1],
		], $lines);
		self::assertSame(['g.AAAAAAAAAAAAAAAA', 'g.BBBBBBBBBBBBBBBB', 'g.CCCCCCCCCCCCCCCC'], $queued);
	}

	/**
	 * A legacy group whose pads all leave together - two Ownpad files in a
	 * folder deleted - holds nothing that stays: its sessions go. One that
	 * keeps a pad of someone else's keeps them.
	 */
	public function testAGroupWhosePadsAllLeaveLosesItsSessions(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfGroup')->willReturnCallback(static fn (string $group): array => ['s.' . $group => ['groupID' => $group, 'validUntil' => FixedClock::NOW + 3600]]);
		$client->method('listPads')->willReturnCallback(static fn (string $group): array => [$group . '$a', $group . '$b']);
		$removed = [];
		$client->method('deleteSession')->willReturnCallback(static function (string $id) use (&$removed): void {
			$removed[] = $id;
		});

		$queued = [];

		$this->revoker($client, groupSessions: $this->queueRecorder($queued))->revokeForPads(['g.AAAAAAAAAAAAAAAA$a', 'g.AAAAAAAAAAAAAAAA$b', 'g.BBBBBBBBBBBBBBBB$a']);

		$this->assertSame(['s.g.AAAAAAAAAAAAAAAA'], $removed);
		$this->assertSame(['g.AAAAAAAAAAAAAAAA', 'g.BBBBBBBBBBBBBBBB'], $queued, 'B\'s other pad is the job\'s to judge');
	}

	/**
	 * Every open makes a session, so a pad opened often holds more than a
	 * cookie can: a delete takes up to a hundred, those that expire last
	 * first - most often whoever is at it now.
	 */
	public function testADeleteTakesTheSessionsThatExpireLastFirst(): void {
		$sessions = [];
		for ($i = 1; $i <= 120; $i++) {
			$sessions['s.' . $i] = ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + $i];
		}
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfGroup')->willReturn($sessions);
		$client->method('listPads')->willReturn(['g.AAAAAAAAAAAAAAAA$pad']);
		$removed = [];
		$client->method('deleteSession')->willReturnCallback(static function (string $id) use (&$removed): void {
			$removed[] = $id;
		});

		$queued = [];

		$count = $this->revoker($client, groupSessions: $this->queueRecorder($queued))->revokeForPads(['g.AAAAAAAAAAAAAAAA$pad']);

		self::assertSame(100, $count);
		self::assertSame(array_map(static fn (int $i): string => 's.' . $i, range(120, 21)), $removed);
		self::assertSame(['g.AAAAAAAAAAAAAAAA'], $queued, 'the oldest twenty to the background job');
	}

	/**
	 * A delete Etherpad refused leaves its session as live as one the
	 * budget never reached: the job takes it. An entry Etherpad lists and
	 * cannot describe no job can delete: it is left to expire.
	 */
	public function testARefusedDeleteIsLeftToTheJobAndAnUnreadableEntryToExpire(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfGroup')->willReturnCallback(static function (string $group, ?int $timeout = null, ?int &$unreadable = null): array {
			$unreadable = 1;
			return ['s.' . $group => ['groupID' => $group, 'validUntil' => FixedClock::NOW + 3600]];
		});
		$client->method('listPads')->willReturnCallback(static fn (string $group): array => [$group . '$pad']);
		$client->method('deleteSession')->willReturnCallback(static function (string $id): void {
			if ($id === 's.g.AAAAAAAAAAAAAAAA') {
				throw new EtherpadClientException('Etherpad answered 500');
			}
		});
		$info = [];
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('info')->willReturnCallback(static function (string $message, array $context) use (&$info): void {
			$info[] = [$context['count'], $context['leftToTheJob'], $context['groupsToTheJob'], $context['leftToExpire']];
		});

		$this->revoker($client, logger: $logger)->revokeForPads(['g.AAAAAAAAAAAAAAAA$pad', 'g.BBBBBBBBBBBBBBBB$pad']);

		self::assertSame([[1, 1, 2, 2]], $info);
	}

	public function testGroupsPastTheCeilingGoToTheBackgroundUnasked(): void {
		$sessions = [];
		for ($i = 1; $i <= 120; $i++) {
			$sessions['s.' . $i] = ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + $i];
		}
		$client = $this->createMock(EtherpadClient::class);
		$listed = [];
		$client->method('listSessionsOfGroup')->willReturnCallback(static function (string $group) use ($sessions, &$listed): array {
			$listed[] = $group;
			return $sessions;
		});
		$client->method('listPads')->willReturnCallback(static fn (string $group): array => [$group . '$pad']);
		$queued = [];

		$count = $this->revoker($client, groupSessions: $this->queueRecorder($queued))->revokeForPads(['g.AAAAAAAAAAAAAAAA$pad', 'g.BBBBBBBBBBBBBBBB$pad']);

		self::assertSame(100, $count);
		self::assertSame(['g.AAAAAAAAAAAAAAAA'], $listed, 'B is not asked');
		self::assertSame(['g.AAAAAAAAAAAAAAAA', 'g.BBBBBBBBBBBBBBBB'], $queued);
	}

	/**
	 * One ceiling of attempts across every group a delete takes: the
	 * second group gets what the first left of it, the rest goes to the
	 * background job.
	 */
	public function testOneCeilingSpansEveryGroupOfADelete(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfGroup')->willReturnCallback(static function (string $group): array {
			$sessions = [];
			for ($i = 1; $i <= 60; $i++) {
				$sessions['s.' . $group . $i] = ['groupID' => $group, 'validUntil' => FixedClock::NOW + $i];
			}
			return $sessions;
		});
		$client->method('listPads')->willReturnCallback(static fn (string $group): array => [$group . '$pad']);
		$client->expects(self::exactly(100))->method('deleteSession');
		$queued = [];

		self::assertSame(100, $this->revoker($client, groupSessions: $this->queueRecorder($queued))->revokeForPads(['g.AAAAAAAAAAAAAAAA$pad', 'g.BBBBBBBBBBBBBBBB$pad']));
		self::assertSame(['g.AAAAAAAAAAAAAAAA', 'g.BBBBBBBBBBBBBBBB'], $queued, 'the rest to the background job');
	}

	/**
	 * The ceiling counts attempts across the groups: the first group's
	 * refusals and sessions already gone count as surely as its deletes.
	 */
	public function testOneCeilingCountsEveryAttemptAcrossTheGroups(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfGroup')->willReturnCallback(static function (string $group): array {
			$sessions = [];
			for ($i = 1; $i <= 60; $i++) {
				$sessions['s.' . $group . '.' . $i] = ['groupID' => $group, 'validUntil' => FixedClock::NOW + 1000 - $i];
			}
			return $sessions;
		});
		$client->method('listPads')->willReturnCallback(static fn (string $group): array => [$group . '$pad']);
		$calls = 0;
		$client->method('deleteSession')->willReturnCallback(static function (string $id) use (&$calls): void {
			$calls++;
			// The first group: 40 deleted, then 10 refused, then 10 gone.
			if (str_starts_with($id, 's.g.AAAAAAAAAAAAAAAA.')) {
				$n = (int)substr($id, strrpos($id, '.') + 1);
				if ($n > 50) {
					throw new EtherpadRefusedException('Etherpad API error (deleteSession): sessionID does not exist');
				}
				if ($n > 40) {
					throw new EtherpadRefusedException('Etherpad API error (deleteSession): internal error');
				}
			}
		});

		self::assertSame(80, $this->revoker($client)->revokeForPads(['g.AAAAAAAAAAAAAAAA$pad', 'g.BBBBBBBBBBBBBBBB$pad']));
		self::assertSame(100, $calls);
	}

	/**
	 * The limits on refusals hold across the groups of a delete, not for
	 * each: twenty in a row end it, and the groups not yet asked go to the
	 * background job.
	 */
	public function testTwentyRefusalsInARowEndADeleteAcrossItsGroups(): void {
		$groups = ['g.AAAAAAAAAAAAAAAA', 'g.BBBBBBBBBBBBBBBB', 'g.CCCCCCCCCCCCCCCC', 'g.DDDDDDDDDDDDDDDD', 'g.EEEEEEEEEEEEEEEE'];
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfGroup')->willReturnCallback(static function (string $group): array {
			$sessions = [];
			for ($i = 1; $i <= 10; $i++) {
				$sessions['s.' . $group . '.' . $i] = ['groupID' => $group, 'validUntil' => FixedClock::NOW + 3600];
			}
			return $sessions;
		});
		$client->method('listPads')->willReturnCallback(static fn (string $group): array => [$group . '$pad']);
		$client->expects(self::exactly(20))->method('deleteSession')->willThrowException(new EtherpadRefusedException('Etherpad API error (deleteSession): internal error'));
		$queued = [];

		self::assertSame(0, $this->revoker($client, groupSessions: $this->queueRecorder($queued))->revokeForPads(array_map(static fn (string $group): string => $group . '$pad', $groups)));
		self::assertSame($groups, $queued);
	}

	/** And fifty in all, scattered among deletes across the groups. */
	public function testFiftyRefusalsInAllEndADeleteAcrossItsGroups(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfGroup')->willReturnCallback(static function (string $group): array {
			$sessions = [];
			for ($i = 1; $i <= 60; $i++) {
				$sessions['s.' . $group . '.' . $i] = ['groupID' => $group, 'validUntil' => FixedClock::NOW + 3600];
			}
			return $sessions;
		});
		$client->method('listPads')->willReturnCallback(static fn (string $group): array => [$group . '$pad']);
		$calls = 0;
		// Two refused, one deleted, and again.
		$client->method('deleteSession')->willReturnCallback(static function () use (&$calls): void {
			$calls++;
			if ($calls % 3 !== 0) {
				throw new EtherpadRefusedException('Etherpad API error (deleteSession): internal error');
			}
		});

		self::assertSame(24, $this->revoker($client)->revokeForPads(['g.AAAAAAAAAAAAAAAA$pad', 'g.BBBBBBBBBBBBBBBB$pad']));
		self::assertSame(74, $calls);
	}

	/**
	 * Listings that fail without an answer count towards an outage: five
	 * end the asking, and the groups after them go to the job unasked.
	 */
	public function testListingsWithoutAnAnswerEndTheAsking(): void {
		$groups = array_map(static fn (string $letter): string => 'g.' . str_repeat($letter, 16), range('A', 'J'));
		$client = $this->createMock(EtherpadClient::class);
		$client->expects(self::exactly(5))->method('listSessionsOfGroup')->willThrowException(new EtherpadClientException('Connection refused'));
		$queued = [];

		self::assertSame(0, $this->revoker($client, groupSessions: $this->queueRecorder($queued))->revokeForPads(array_map(static fn (string $group): string => $group . '$pad', $groups)));
		self::assertSame($groups, $queued);
	}

	/**
	 * A group whose listing comes back empty has gone through, and starts
	 * the count of failures again: a 502 now and then among the listings
	 * leaves no group unasked.
	 */
	public function testAFailedListingNowAndThenLeavesNoGroupUnasked(): void {
		$groups = array_map(static fn (int $i): string => sprintf('g.GROUP%011d', $i), range(1, 20));
		$listed = 0;
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfGroup')->willReturnCallback(static function () use (&$listed): array {
			$listed++;
			if ($listed % 2 === 0) {
				throw new EtherpadClientException('Etherpad API HTTP error (502)');
			}
			return [];
		});

		$this->revoker($client)->revokeForPads(array_map(static fn (string $group): string => $group . '$pad', $groups));

		self::assertSame(20, $listed);
	}

	/**
	 * A listing Etherpad refuses - a code other than 0 with HTTP 2xx - is
	 * no outage: it ends no asking.
	 */
	public function testARefusedListingIsNoOutage(): void {
		$groups = array_map(static fn (int $i): string => sprintf('g.GROUP%011d', $i), range(1, 10));
		$client = $this->createMock(EtherpadClient::class);
		$client->expects(self::exactly(10))->method('listSessionsOfGroup')->willThrowException(new EtherpadRefusedException('Etherpad API error (listSessionsOfGroup): refused'));

		$this->revoker($client)->revokeForPads(array_map(static fn (string $group): string => $group . '$pad', $groups));
	}

	/**
	 * Nor does a refused listing start the count of failures again: only a
	 * group gone through does. Four failures, a refusal and one more end
	 * the asking.
	 */
	public function testARefusedListingStartsNoCountAgain(): void {
		$groups = array_map(static fn (int $i): string => sprintf('g.GROUP%011d', $i), range(1, 10));
		$listed = 0;
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfGroup')->willReturnCallback(static function () use (&$listed): array {
			$listed++;
			throw $listed === 5
				? new EtherpadRefusedException('Etherpad API error (listSessionsOfGroup): refused')
				: new EtherpadClientException('Etherpad API HTTP error (502)');
		});

		$this->revoker($client)->revokeForPads(array_map(static fn (string $group): string => $group . '$pad', $groups));

		self::assertSame(6, $listed);
	}

	/**
	 * A group with live sessions has gone through only once its pads are
	 * listed too: a proxy that passes the session listings and fails the
	 * pad listings ends the asking after five groups.
	 */
	public function testAGroupWhosePadsCannotBeListedIsNotGoneThrough(): void {
		$groups = array_map(static fn (int $i): string => sprintf('g.GROUP%011d', $i), range(1, 10));
		$client = $this->createMock(EtherpadClient::class);
		$client->expects(self::exactly(5))->method('listSessionsOfGroup')->willReturnCallback(static fn (string $group): array => ['s.' . $group => ['groupID' => $group, 'validUntil' => FixedClock::NOW + 3600]]);
		$client->method('listPads')->willThrowException(new EtherpadClientException('Etherpad API HTTP error (502)'));
		$client->expects(self::never())->method('deleteSession');
		$queued = [];

		$this->revoker($client, groupSessions: $this->queueRecorder($queued))->revokeForPads(array_map(static fn (string $group): string => $group . '$pad', $groups));

		self::assertSame($groups, $queued);
	}

	/**
	 * A group whose pads were listed is through, though it holds other pads
	 * too and nothing is deleted in it: failures between such groups leave
	 * none unasked.
	 */
	public function testAGroupHoldingOtherPadsIsGoneThroughToo(): void {
		$groups = array_map(static fn (int $i): string => sprintf('g.GROUP%011d', $i), range(1, 10));
		$listed = 0;
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfGroup')->willReturnCallback(static function (string $group) use (&$listed): array {
			$listed++;
			if ($listed % 2 === 1) {
				throw new EtherpadClientException('Etherpad API HTTP error (502)');
			}
			return ['s.' . $group => ['groupID' => $group, 'validUntil' => FixedClock::NOW + 3600]];
		});
		$client->method('listPads')->willReturnCallback(static fn (string $group): array => [$group . '$pad', $group . '$other']);
		$client->expects(self::never())->method('deleteSession');

		$this->revoker($client)->revokeForPads(array_map(static fn (string $group): string => $group . '$pad', $groups));

		self::assertSame(10, $listed);
	}

	/**
	 * Five deletes without an answer in the first group end the asking:
	 * its listings went through, its deletes did not, and the next group
	 * goes to the job unasked.
	 */
	public function testFiveDeletesWithoutAnAnswerEndTheAsking(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->expects(self::once())->method('listSessionsOfGroup')->willReturnCallback(static function (string $group): array {
			$sessions = [];
			for ($i = 1; $i <= 5; $i++) {
				$sessions['s.' . $i] = ['groupID' => $group, 'validUntil' => FixedClock::NOW + 3600];
			}
			return $sessions;
		});
		$client->method('listPads')->willReturnCallback(static fn (string $group): array => [$group . '$pad']);
		$client->expects(self::exactly(5))->method('deleteSession')->willThrowException(new EtherpadClientException('Etherpad API HTTP error (502)'));
		$queued = [];

		$this->revoker($client, groupSessions: $this->queueRecorder($queued))->revokeForPads(['g.AAAAAAAAAAAAAAAA$pad', 'g.BBBBBBBBBBBBBBBB$pad']);

		self::assertSame(['g.AAAAAAAAAAAAAAAA', 'g.BBBBBBBBBBBBBBBB'], $queued);
	}

	/**
	 * A group holding only the pads leaving has gone through once its pads
	 * are listed, though Etherpad then refuses its deletes: failures
	 * between such groups leave none unasked.
	 */
	public function testAGroupOfTheLeavingPadsIsGoneThroughThoughItsDeletesAreRefused(): void {
		$groups = array_map(static fn (int $i): string => sprintf('g.GROUP%011d', $i), range(1, 10));
		$listed = 0;
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfGroup')->willReturnCallback(static function (string $group) use (&$listed): array {
			$listed++;
			if ($listed % 2 === 1) {
				throw new EtherpadClientException('Etherpad API HTTP error (502)');
			}
			return ['s.' . $group => ['groupID' => $group, 'validUntil' => FixedClock::NOW + 3600]];
		});
		$client->method('listPads')->willReturnCallback(static fn (string $group): array => [$group . '$pad']);
		$client->method('deleteSession')->willThrowException(new EtherpadRefusedException('Etherpad API error (deleteSession): refused'));

		$this->revoker($client)->revokeForPads(array_map(static fn (string $group): string => $group . '$pad', $groups));

		self::assertSame(10, $listed);
	}

	/** A group Etherpad no longer has has gone through, as a session already gone has. */
	public function testAGroupGoneAlreadyIsGoneThrough(): void {
		$groups = array_map(static fn (int $i): string => sprintf('g.GROUP%011d', $i), range(1, 10));
		$listed = 0;
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfGroup')->willReturnCallback(static function () use (&$listed): array {
			$listed++;
			throw $listed % 2 === 1
				? new EtherpadClientException('Etherpad API HTTP error (502)')
				: new EtherpadRefusedException('Etherpad API error (listSessionsOfGroup): groupID does not exist');
		});

		$this->revoker($client)->revokeForPads(array_map(static fn (string $group): string => $group . '$pad', $groups));

		self::assertSame(10, $listed);
	}

	/**
	 * A group that goes while it is asked takes the entries it listed with
	 * it: they are not reported as left to expire.
	 */
	public function testAGroupGoneWhileAskedTakesItsEntriesWithIt(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfGroup')->willReturnCallback(static function (string $group, ?int $timeout = null, ?int &$unreadable = null): array {
			if ($group === 'g.AAAAAAAAAAAAAAAA') {
				$unreadable = 2;
				return [
					's.a1' => ['groupID' => $group, 'validUntil' => FixedClock::NOW + 3600],
					's.a2' => ['groupID' => $group, 'validUntil' => FixedClock::NOW + 3600],
					's.a3' => ['groupID' => $group, 'validUntil' => FixedClock::NOW + 3600],
				];
			}
			return ['s.b1' => ['groupID' => $group, 'validUntil' => FixedClock::NOW + 3600]];
		});
		$client->method('listPads')->willReturnCallback(static function (string $group): array {
			if ($group === 'g.AAAAAAAAAAAAAAAA') {
				throw new EtherpadRefusedException('Etherpad API error (listPads): groupID does not exist');
			}
			return [$group . '$pad'];
		});
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('info')->with('Revoked Etherpad sessions.', self::callback(static fn (array $context): bool => $context['count'] === 1 && $context['leftToExpire'] === 0));

		self::assertSame(1, $this->revoker($client, logger: $logger)->revokeForPads(['g.AAAAAAAAAAAAAAAA$pad', 'g.BBBBBBBBBBBBBBBB$pad']));
	}

	/**
	 * A listing that takes the budget leaves the group's sessions to the
	 * background job, without asking which pads it holds.
	 */
	public function testAListingThatTakesTheBudgetLeavesTheGroupToTheJob(): void {
		$clock = new FixedClock();
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfGroup')->willReturnCallback(static function () use ($clock): array {
			$clock->advance(2);
			return [
				's.1' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3600],
				's.2' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3600],
			];
		});
		$client->expects(self::never())->method('listPads');
		$client->expects(self::never())->method('deleteSession');
		$left = null;
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(static function (string $message, array $context) use (&$left): void {
			$left = $context['leftToTheJob'] ?? $left;
		});
		$queued = [];
		$revoker = new PadSessionRevoker($client, $this->createMock(PadSessionService::class), $logger, $clock, $this->queueRecorder($queued), $this->deletes($client, $logger), $this->apiErrorLog(), $this->authorSessions($client, $logger));

		self::assertSame(0, $revoker->revokeForPads(['g.AAAAAAAAAAAAAAAA$pad']));
		self::assertSame(2, $left);
		self::assertSame(['g.AAAAAAAAAAAAAAAA'], $queued);
	}

	/** A session already gone is not left behind: it is what a revoke asks for. */
	public function testASessionAlreadyGoneIsNotLeftBehind(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfAuthor')->willReturn([
			's.gone' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3600],
			's.live' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3600],
		]);
		$client->method('deleteSession')->willReturnCallback(static function (string $id): void {
			if ($id === 's.gone') {
				throw new EtherpadRefusedException('Etherpad API error (deleteSession): sessionID does not exist');
			}
		});
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('info')->with('Revoked Etherpad sessions.', self::callback(static fn (array $context): bool => $context['count'] === 1 && $context['leftToExpire'] === 0 && !array_key_exists('leftToTheJob', $context)));
		$queued = [];

		self::assertSame(1, $this->revoker($client, logger: $logger, queued: $queued)->revokeAll('alice', false));
		self::assertSame([], $queued);
	}

	/**
	 * The line says where the rest went: the sessions left in groups the
	 * job takes, how many groups it takes - one it never listed among
	 * them - and what Etherpad lists and cannot describe, which expires.
	 */
	public function testSaysWhatGoesToTheJobAndWhatExpires(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfGroup')->willReturnCallback(static function (string $group, ?int $timeout = null, ?int &$unreadable = null): array {
			if ($group === 'g.AAAAAAAAAAAAAAAA') {
				throw new EtherpadClientException('Connection timed out');
			}
			$unreadable = 2;
			return ['s.b' => ['groupID' => $group, 'validUntil' => FixedClock::NOW + 3600]];
		});
		$client->method('listPads')->willReturnCallback(static fn (string $group): array => [$group . '$pad']);
		$info = [];
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('info')->willReturnCallback(static function (string $message, array $context) use (&$info): void {
			$info[] = [$message, $context['count'], $context['leftToTheJob'], $context['groupsToTheJob'], $context['leftToExpire']];
		});
		$queued = [];

		$this->revoker($client, logger: $logger, groupSessions: $this->queueRecorder($queued))->revokeForPads(['g.AAAAAAAAAAAAAAAA$pad', 'g.BBBBBBBBBBBBBBBB$pad']);

		self::assertSame([['Revoked Etherpad sessions.', 1, 0, 2, 2]], $info);
		self::assertSame(['g.AAAAAAAAAAAAAAAA', 'g.BBBBBBBBBBBBBBBB'], $queued);
	}

	/**
	 * A group that cannot be queued goes to no job: what it left expires,
	 * and the line says so - not that a job takes all of it.
	 */
	public function testAGroupThatCannotBeQueuedIsNotSaidToGoToTheJob(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfGroup')->willReturnCallback(static fn (string $group): array => ['s.' . $group => ['groupID' => $group, 'validUntil' => FixedClock::NOW + 3600]]);
		$client->method('listPads')->willReturnCallback(static fn (string $group): array => [$group . '$pad', $group . '$other']);
		$groupSessions = $this->createMock(GroupSessionRevoker::class);
		$groupSessions->method('queue')->willReturnCallback(static fn (string $group): bool => $group === 'g.BBBBBBBBBBBBBBBB');
		$lines = [];
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(static function (string $message, array $context) use (&$lines): void {
			if (array_key_exists('leftToTheJob', $context)) {
				$lines[] = [$message, $context['leftToTheJob'], $context['groupsToTheJob'], $context['leftToExpire']];
			}
		});

		$this->revoker($client, logger: $logger, groupSessions: $groupSessions)->revokeForPads(['g.AAAAAAAAAAAAAAAA$pad', 'g.BBBBBBBBBBBBBBBB$pad']);

		self::assertSame([['Revoked no Etherpad sessions yet; a background job takes some, the rest will expire on their own.', 1, 1, 1]], $lines);
	}

	/**
	 * A group with no live session is no warning: nothing was left, though
	 * it goes to the job like every other.
	 */
	public function testAGroupWithoutALiveSessionIsNoWarning(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfGroup')->willReturn([]);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::never())->method('warning');
		$logger->expects(self::never())->method('info');
		$queued = [];

		$this->revoker($client, logger: $logger, groupSessions: $this->queueRecorder($queued))->revokeForPads(['g.AAAAAAAAAAAAAAAA$pad']);

		self::assertSame(['g.AAAAAAAAAAAAAAAA'], $queued);
	}

	/**
	 * Only entries Etherpad cannot describe left: nothing for the job, and
	 * the line says they expire.
	 */
	public function testOnlyUnreadableEntriesLeftExpire(): void {
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfGroup')->willReturnCallback(static function (string $group, ?int $timeout = null, ?int &$unreadable = null): array {
			$unreadable = 3;
			return [];
		});
		$lines = [];
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(static function (string $message, array $context) use (&$lines): void {
			$lines[] = [$message, $context['leftToTheJob'], $context['leftToExpire'], $context['groupsToTheJob']];
		});

		$this->revoker($client, logger: $logger)->revokeForPads(['g.AAAAAAAAAAAAAAAA$pad']);

		self::assertSame([['Revoked no Etherpad sessions; they will expire on their own.', 0, 3, 1]], $lines);
	}

	/**
	 * A group that holds other pads too loses no session here: whether it
	 * should - every other pad's file in a trash too - is the background
	 * job's to judge, which costs the request no lookup.
	 */
	public function testAGroupHoldingOtherPadsIsTheJobsToJudge(): void {
		$client = $this->createMock(EtherpadClient::class);
		// A delete reads its listing whole, as a logout does.
		$client->method('listSessionsOfGroup')->with('g.AAAAAAAAAAAAAAAA', self::anything(), self::anything(), self::isNull())->willReturn(['s.a' => ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + 3600]]);
		$client->method('listPads')->willReturn(['g.AAAAAAAAAAAAAAAA$a', 'g.AAAAAAAAAAAAAAAA$trashed-earlier']);
		$client->expects(self::never())->method('deleteSession');
		$queued = [];
		// Listed, and the job's to take: counted as left to it.
		$left = [];
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(static function (string $message, array $context) use (&$left): void {
			if (array_key_exists('leftToTheJob', $context)) {
				$left[] = [$message, $context['leftToTheJob'], $context['leftToExpire']];
			}
		});

		$this->revoker($client, logger: $logger, groupSessions: $this->queueRecorder($queued))->revokeForPads(['g.AAAAAAAAAAAAAAAA$a']);

		self::assertSame(['g.AAAAAAAAAAAAAAAA'], $queued);
		self::assertSame([['Revoked no Etherpad sessions yet; a background job takes them.', 1, 0]], $left);
	}

	/**
	 * Sessions listed before the group could be asked what else it holds
	 * are left as surely as those never listed, and the line counts them.
	 */
	public function testSessionsListedBeforeAFailureAreCountedAsLeftToTheJob(): void {
		$sessions = [];
		for ($i = 1; $i <= 40; $i++) {
			$sessions['s.' . $i] = ['groupID' => 'g.AAAAAAAAAAAAAAAA', 'validUntil' => FixedClock::NOW + $i];
		}
		$client = $this->createMock(EtherpadClient::class);
		$client->method('listSessionsOfGroup')->willReturn($sessions);
		$client->method('listPads')->willThrowException(new EtherpadClientException('Connection timed out'));
		$left = [];
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(static function (string $message, array $context) use (&$left): void {
			if (array_key_exists('leftToTheJob', $context)) {
				$left[] = [$message, $context['leftToTheJob'], $context['groupsToTheJob']];
			}
		});

		$this->revoker($client, logger: $logger)->revokeForPads(['g.AAAAAAAAAAAAAAAA$pad']);

		self::assertSame([['Revoked no Etherpad sessions yet; a background job takes them.', 40, 1]], $left);
	}

	/**
	 * A GroupSessionRevoker that records the groups queued into $queued.
	 *
	 * @param list<string> $queued
	 */
	private function queueRecorder(array &$queued): GroupSessionRevoker {
		$groupSessions = $this->createMock(GroupSessionRevoker::class);
		$groupSessions->method('queue')->willReturnCallback(static function (string $groupId) use (&$queued): bool {
			$queued[] = $groupId;
			return true;
		});
		return $groupSessions;
	}

	/**
	 * @param ?list<array{0: string, 1: mixed, 2?: int}> $queued the account jobs queued, with when a later one is due
	 * @param bool $queues whether the job list takes them
	 */
	private function revoker(
		EtherpadClient $client,
		string $author = self::AUTHOR,
		?LoggerInterface $logger = null,
		array $carriedIds = [],
		?GroupSessionRevoker $groupSessions = null,
		?array &$queued = null,
		bool $queues = true,
		?FixedClock $clock = null,
	): PadSessionRevoker {
		$groupsQueued = [];
		$clock ??= new FixedClock();
		$sessions = $this->createMock(PadSessionService::class);
		$sessions->method('cachedAuthorId')->willReturn($author);
		$sessions->method('carriedSessionIds')->willReturn($carriedIds);

		$logger ??= $this->createMock(LoggerInterface::class);
		return new PadSessionRevoker(
			$client,
			$sessions,
			$logger,
			$clock,
			$groupSessions ?? $this->queueRecorder($groupsQueued),
			$this->deletes($client, $logger),
			$this->apiErrorLog($logger),
			$this->authorSessions($client, $logger, $queued, $clock, $queues),
		);
	}

	/**
	 * The real AuthorSessionRevoker, on a job list that records the jobs
	 * queued into $queued, or refuses those due at once unless $queues and
	 * those due later unless $schedules, which defaults to $queues.
	 *
	 * @param ?list<array{0: string, 1: mixed, 2?: int}> $queued
	 */
	private function authorSessions(EtherpadClient $client, LoggerInterface $logger, ?array &$queued = null, ?FixedClock $clock = null, bool $queues = true, ?bool $schedules = null): AuthorSessionRevoker {
		$schedules ??= $queues;
		$jobList = $this->createMock(IJobList::class);
		$jobList->method('add')->willReturnCallback(static function (string $job, mixed $argument) use (&$queued, $queues): void {
			if (!$queues) {
				throw new \RuntimeException('database went away');
			}
			$queued[] = [$job, $argument];
		});
		// Where it is due goes with the job: only a delete or a disable waits.
		$jobList->method('scheduleAfter')->willReturnCallback(static function (string $job, int $runAfter, mixed $argument) use (&$queued, $schedules): void {
			if (!$schedules) {
				throw new \RuntimeException('database went away');
			}
			$queued[] = [$job, $argument, $runAfter];
		});
		return new AuthorSessionRevoker($client, $this->deletes($client, $logger), $jobList, $logger, $clock ?? new FixedClock(), $this->apiErrorLog($logger));
	}

	/** The real delete loop: what it counts and stops at is what a revoke reports. */
	private function deletes(EtherpadClient $client, LoggerInterface $logger): SessionDeletes {
		return new SessionDeletes($client, new ManagedPadLifecycle($client, $logger), $logger);
	}
}
