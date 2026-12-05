<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * Copyright (c) 2026 Jacob Bühler
 */

namespace OCA\EtherpadNextcloud\Tests\Unit;

use OCA\EtherpadNextcloud\BackgroundJob\RevokeAuthorSessionsJob;
use OCA\EtherpadNextcloud\Service\AuthorSessionRevoker;
use OCA\EtherpadNextcloud\Tests\Support\FixedClock;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** Back a minute after a pass that deleted some, backed off after one that did not, and over once none is left. */
class RevokeAuthorSessionsJobTest extends TestCase {
	private const NOW = 1_000_000;
	private const ARGUMENT = ['authorId' => 'a.author', 'expiryCutoff' => 1_021_600];

	public function testEndsWithNoneLeft(): void {
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($this->never())->method('scheduleAfter');

		$this->start(['deleted' => 0, 'failed' => false, 'ended' => true, 'listed' => false], $jobList, self::ARGUMENT);
	}

	/** Also after a pass that deleted them all: its next pass is the look for an open that made one since. */
	public function testComesBackAfterAMinuteAfterAPassThatDeletedSome(): void {
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($this->once())->method('scheduleAfter')->with(RevokeAuthorSessionsJob::class, self::NOW + 60, self::ARGUMENT);

		$this->start(['deleted' => 3, 'failed' => false, 'ended' => false, 'listed' => false], $jobList, self::ARGUMENT + ['attempt' => 2]);
	}

	/** @return iterable<string, array{array{deleted:int,failed:bool,ended:bool,listed:bool}, int, int, int}> */
	public static function backoff(): iterable {
		yield 'a failure, the first' => [['deleted' => 0, 'failed' => true, 'ended' => false, 'listed' => false], 0, 60, 1];
		yield 'no progress, the second' => [['deleted' => 0, 'failed' => false, 'ended' => false, 'listed' => false], 1, 300, 2];
		yield 'a failure, the third' => [['deleted' => 0, 'failed' => true, 'ended' => false, 'listed' => false], 2, 900, 3];
		yield 'a failure after progress starts it over' => [['deleted' => 1, 'failed' => true, 'ended' => false, 'listed' => false], 2, 60, 1];
	}

	/** @param array{deleted:int,failed:bool,ended:bool,listed:bool} $pass */
	#[\PHPUnit\Framework\Attributes\DataProvider('backoff')]
	public function testBacksOffWithoutProgress(array $pass, int $attempt, int $delay, int $next): void {
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($this->once())->method('scheduleAfter')->with(RevokeAuthorSessionsJob::class, self::NOW + $delay, self::ARGUMENT + ['attempt' => $next]);

		$this->start($pass, $jobList, self::ARGUMENT + ['attempt' => $attempt]);
	}

	public function testGivesUpAfterThreeRetriesWithoutProgress(): void {
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($this->never())->method('scheduleAfter');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with('Gave up revoking an account\'s Etherpad sessions after three retries without progress; the rest expires on its own.', ['app' => 'etherpad_nextcloud', 'authorId' => 'a.author']);

		$this->start(['deleted' => 0, 'failed' => true, 'ended' => false, 'listed' => false], $jobList, self::ARGUMENT + ['attempt' => 3], $logger);
	}

	public function testANextRunThatCannotBeQueuedSaysSo(): void {
		$jobList = $this->createMock(IJobList::class);
		$jobList->method('scheduleAfter')->willThrowException(new \RuntimeException('database went away'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'Could not queue the next revocation of an account\'s Etherpad sessions; the rest expires on its own.',
			$this->callback(static fn (array $context): bool => $context['app'] === 'etherpad_nextcloud' && $context['authorId'] === 'a.author' && isset($context['error'])),
		);

		$this->start(['deleted' => 3, 'failed' => false, 'ended' => false, 'listed' => false], $jobList, self::ARGUMENT, $logger);
	}

	/** Stored as text, the cutoff still names its second. */
	public function testACutoffAsTextCounts(): void {
		$revoker = $this->createMock(AuthorSessionRevoker::class);
		$revoker->expects($this->once())->method('revokeRest')->with('a.author', 1_021_600, false)->willReturn(['deleted' => 0, 'failed' => false, 'ended' => true, 'listed' => false]);

		$this->pass($revoker, $this->createMock(IJobList::class), ['authorId' => 'a.author', 'expiryCutoff' => '1021600']);
	}

	/** The first second is a cutoff too: only none and less are refused. */
	public function testTheFirstSecondIsACutoff(): void {
		$revoker = $this->createMock(AuthorSessionRevoker::class);
		$revoker->expects($this->once())->method('revokeRest')->with('a.author', 1, false)->willReturn(['deleted' => 0, 'failed' => false, 'ended' => true, 'listed' => false]);

		$this->pass($revoker, $this->createMock(IJobList::class), ['authorId' => 'a.author', 'expiryCutoff' => 1]);
	}

	/**
	 * Whether the revoke has listed the sessions goes to the pass, and once
	 * a pass has, to every pass after it; only `true` says so. A first
	 * pass's wait for opens under way goes to none after it.
	 */
	public function testAListingMadeIsCarriedOn(): void {
		$revoker = $this->createMock(AuthorSessionRevoker::class);
		$revoker->expects($this->exactly(4))->method('revokeRest')->willReturnCallback(static fn (string $authorId, int $expiryCutoff, bool $listed): array => ['deleted' => 1, 'failed' => false, 'ended' => false, 'listed' => $listed || $expiryCutoff === 1_021_000]);
		$scheduled = [];
		$jobList = $this->createMock(IJobList::class);
		$jobList->method('scheduleAfter')->willReturnCallback(static function (string $job, int $at, array $argument) use (&$scheduled): void {
			$scheduled[] = $argument;
		});

		$this->pass($revoker, $jobList, ['authorId' => 'a.author', 'expiryCutoff' => 1_021_600, 'listed' => true]);
		$this->pass($revoker, $jobList, ['authorId' => 'a.author', 'expiryCutoff' => 1_021_000]);
		$this->pass($revoker, $jobList, ['authorId' => 'a.author', 'expiryCutoff' => 1_021_600, 'listed' => 'yes']);
		$this->pass($revoker, $jobList, ['authorId' => 'a.author', 'expiryCutoff' => 1_021_600, 'listed' => true, 'opensUnderWay' => true]);
		self::assertSame([
			['authorId' => 'a.author', 'expiryCutoff' => 1_021_600, 'listed' => true],
			['authorId' => 'a.author', 'expiryCutoff' => 1_021_000, 'listed' => true],
			['authorId' => 'a.author', 'expiryCutoff' => 1_021_600],
			['authorId' => 'a.author', 'expiryCutoff' => 1_021_600, 'listed' => true],
		], $scheduled);
	}

	/** @return iterable<string, array{mixed}> */
	public static function notArguments(): iterable {
		yield 'not an array' => ['a.author'];
		yield 'no author' => [['expiryCutoff' => 1_021_600]];
		yield 'an empty author' => [['authorId' => '', 'expiryCutoff' => 1_021_600]];
		yield 'an author not text' => [['authorId' => ['a.author'], 'expiryCutoff' => 1_021_600]];
		yield 'no cutoff' => [['authorId' => 'a.author']];
		yield 'a cutoff of none' => [['authorId' => 'a.author', 'expiryCutoff' => 0]];
		yield 'a cutoff in an exponent' => [['authorId' => 'a.author', 'expiryCutoff' => '1e20']];
		yield 'a cutoff with a fraction' => [['authorId' => 'a.author', 'expiryCutoff' => '1021600.5']];
		yield 'a cutoff not a number' => [['authorId' => 'a.author', 'expiryCutoff' => ['1021600']]];
	}

	/** @param mixed $argument */
	#[\PHPUnit\Framework\Attributes\DataProvider('notArguments')]
	public function testAnArgumentNamingNoAuthorOrCutoffDoesNothing($argument): void {
		$revoker = $this->createMock(AuthorSessionRevoker::class);
		$revoker->expects($this->never())->method('revokeRest');
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($this->never())->method('scheduleAfter');

		$this->pass($revoker, $jobList, $argument);
	}

	/**
	 * @param array{deleted:int,failed:bool,ended:bool,listed:bool} $pass
	 * @param array<string,int|string> $argument
	 */
	private function start(array $pass, IJobList $jobList, array $argument, ?LoggerInterface $logger = null): void {
		$revoker = $this->createMock(AuthorSessionRevoker::class);
		$revoker->expects($this->once())->method('revokeRest')->with('a.author', 1_021_600, false)->willReturn($pass);
		$this->pass($revoker, $jobList, $argument, $logger);
	}

	/** @param mixed $argument */
	private function pass(AuthorSessionRevoker $revoker, IJobList $jobList, $argument, ?LoggerInterface $logger = null): void {
		$job = new RevokeAuthorSessionsJob(new FixedClock(self::NOW), $revoker, $jobList, $logger ?? $this->createMock(LoggerInterface::class));
		$job->setArgument($argument);
		$job->start($jobList);
	}
}
