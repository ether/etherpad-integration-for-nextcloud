<?php

declare(strict_types=1);

namespace OCA\EtherpadNextcloud\Tests\Unit;

use OCA\EtherpadNextcloud\Exception\EtherpadClientException;
use OCA\EtherpadNextcloud\Exception\EtherpadKeyRejectedException;
use OCA\EtherpadNextcloud\Exception\EtherpadRefusedException;
use OCA\EtherpadNextcloud\Service\ApiErrorLog;
use OCA\EtherpadNextcloud\Service\AppConfigService;
use OCA\EtherpadNextcloud\Service\Binding;
use OCA\EtherpadNextcloud\Service\BindingService;
use OCA\EtherpadNextcloud\Service\EtherpadClient;
use OCA\EtherpadNextcloud\Service\GoneFileSweep;
use OCA\EtherpadNextcloud\Service\ManagedPadLifecycle;
use OCA\EtherpadNextcloud\Service\RunBudget;
use OCA\EtherpadNextcloud\Service\SnapshotHtmlSanitizer;
use OCA\EtherpadNextcloud\Tests\Support\FixedClock;
use OCA\EtherpadNextcloud\Tests\Support\InMemoryBindingTable;
use OCP\ICacheFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The sweep of files gone for good, over the binding table and file cache
 * as the database would answer: which pads go, and which stay.
 */
class GoneFileSweepTest extends TestCase {
	private InMemoryBindingTable $db;
	private FixedClock $clock;
	/** @var array<string,bool|int> the app config the sweep reads and writes */
	private array $config = [];
	/** @var list<string> pads deleted in Etherpad */
	private array $deletedPads = [];
	/** @var array<string,\Throwable> what deleting a pad throws */
	private array $padErrors = [];
	/** Seconds a delete that throws takes first. */
	private int $padErrorTakes = 0;
	/** @var list<array{string,string,int|null}> level, message and file of each line logged */
	private array $lines = [];
	/** @var list<array<string,mixed>> the context of each line logged */
	private array $contexts = [];
	/** How often the sweep read when it last warned. */
	private int $warnedAtReads = 0;
	/** @var (\Closure(): void)|null what deleting a pad takes, besides */
	private ?\Closure $onDelete = null;
	/** Whether Etherpad answers the question it always can. */
	private bool $answering = true;
	/** @var array<string,int> deletes asked for, by pad */
	private array $attempts = [];

	protected function setUp(): void {
		$this->clock = new FixedClock();
		$this->config = ['delete_pad_with_file' => true];
		$this->deletedPads = [];
		$this->padErrors = [];
		$this->padErrorTakes = 0;
		$this->lines = [];
		$this->contexts = [];
		$this->warnedAtReads = 0;
		$this->answering = true;
		$this->attempts = [];
	}

	/**
	 * A file seen deleted for good and gone from the file cache takes its
	 * pad and row along, in one run, with a line naming the pad. One seen
	 * deleted that the file cache still has keeps its pad - a home's, just
	 * before Nextcloud clears it - and so does one gone without being seen.
	 */
	public function testAFileSeenDeletedForGoodTakesItsPad(): void {
		$this->table(
			[self::row(1, 11, 'r-gone-000000000000', seenAt: 100), self::row(2, 12, 'r-still-there-000000000000', seenAt: FixedClock::NOW - 3000), self::row(3, 13, 'r-unseen-000000000000')],
			[self::cached(12, 'files/Notes.pad')],
		);

		$this->assertSame(['checked' => 1, 'deleted' => 1], $this->sweep());

		$this->assertSame(['r-gone-000000000000'], $this->deletedPads);
		$this->assertSame([12 => BindingService::STATE_PENDING_DELETE, 13 => BindingService::STATE_ACTIVE], $this->states());
		$this->assertSame([['info', 'The file of a pad is gone for good; the pad is deleted.', 11]], $this->lines);
	}

	/**
	 * With deleting off no pad goes; the rows keep waiting all the same, so
	 * switching it on finds them in place.
	 */
	public function testWithDeletingOffNothingGoesButTheRowsWait(): void {
		$this->table([self::row(1, 11, 'r-gone-000000000000', seenAt: 100)], []);
		$this->config['delete_pad_with_file'] = false;

		$this->sweep();

		$this->assertSame([], $this->deletedPads);
		$this->assertSame([11 => BindingService::STATE_PENDING_DELETE], $this->states());

		$this->config['delete_pad_with_file'] = true;
		$this->sweep();
		$this->assertSame(['r-gone-000000000000'], $this->deletedPads);
	}

	/**
	 * A pad Etherpad no longer has is gone as surely: its row goes. A pad
	 * Etherpad refuses to delete keeps its row for another try an hour
	 * later, with a warning the first time, and the run goes on.
	 */
	public function testAPadAlreadyGoneCountsAndARefusalIsTriedAgain(): void {
		$this->table([
			self::row(1, 11, 'r-already-gone-000000000000', seenAt: 100),
			self::row(2, 12, 'r-refused-000000000000', seenAt: 101),
			self::row(3, 13, 'r-fine-000000000000', seenAt: 102),
		], []);
		$this->padErrors = [
			'r-already-gone-000000000000' => new EtherpadRefusedException('padID does not exist'),
			'r-refused-000000000000' => new EtherpadRefusedException('Etherpad API error (deletePad): pad is busy'),
		];

		$this->sweep();

		$this->assertSame(['r-fine-000000000000'], $this->deletedPads);
		$this->assertSame([12], $this->fileIds());
		$this->assertSame([
			['info', 'The file of a pad is gone for good; the pad is deleted.', 11],
			['warning', 'Could not delete the pad of a file gone for good; it is tried again in an hour.', 12],
			['info', 'The file of a pad is gone for good; the pad is deleted.', 13],
		], $this->lines);

		// Not before the hour is up: a refusal neither holds the queue's
		// head nor warns every run.
		$this->lines = [];
		$this->clock->advance(3599);
		$this->sweep();
		$this->assertSame([], $this->lines);
		$this->clock->advance(1);
		$this->sweep();
		$this->assertSame([['info', 'Could not delete the pad of a file gone for good; it is tried again in an hour.', 12]], $this->lines);
	}

	/** Etherpad not answering ends the run, with an info line; the rows wait for the next. */
	public function testEtherpadNotAnsweringEndsTheRun(): void {
		$this->table([self::row(1, 11, 'r-a-000000000000', seenAt: FixedClock::NOW - 600), self::row(2, 12, 'r-b-000000000000', seenAt: FixedClock::NOW - 599)], []);
		$this->padErrors = ['r-a-000000000000' => new EtherpadClientException('Etherpad API request failed: deletePad')];
		$this->answering = false;

		$this->sweep();

		$this->assertSame([], $this->deletedPads);
		$this->assertSame([11, 12], $this->fileIds());
		$this->assertSame([['info', 'Etherpad did not answer the sweep of files gone for good; it tries again next run.', null]], $this->lines);
	}

	/**
	 * Etherpad not answering at a pad that has waited an hour past its due
	 * is a warning, with how long, at most once an hour. The pad is 300 s
	 * past due at first, then 3599 and 3600, 7199 and 7200: each side of
	 * the hour, for the wait and for the time since the last warning. Only
	 * a pad an hour past due has the sweep read when it last warned.
	 */
	public function testAPadWaitingAnHourOnEtherpadIsAWarningAtMostHourly(): void {
		// Due 300 s after it was seen.
		$this->table([self::row(1, 11, 'r-a-000000000000', seenAt: FixedClock::NOW - 600)], []);
		$this->padErrors = ['r-a-000000000000' => new EtherpadClientException('Etherpad API request failed: deletePad')];
		$this->answering = false;
		$info = ['info', 'Etherpad did not answer the sweep of files gone for good; it tries again next run.', null];
		$warning = ['warning', 'Etherpad did not answer the sweep of files gone for good, and the pad it was deleting has waited an hour or more; it tries again next run.', 11];

		$runs = [];
		foreach ([0, 3299, 1, 3599, 1] as $later) {
			$this->clock->advance($later);
			$this->lines = [];
			$this->contexts = [];
			$this->sweep();
			$runs[] = [$this->lines, array_map(static fn (array $context): array => array_intersect_key($context, ['app' => 0, 'error' => 0, 'waitedSeconds' => 0]), $this->contexts), $this->warnedAtReads];
		}

		$named = ['app' => 'etherpad_nextcloud', 'error' => EtherpadClientException::class];
		$this->assertSame([
			[[$info], [$named], 0],
			[[$info], [$named], 0],
			[[$warning], [$named + ['waitedSeconds' => 3600]], 1],
			[[$info], [$named], 2],
			[[$warning], [$named + ['waitedSeconds' => 7200]], 3],
		], $runs);
		$this->assertSame([11], $this->fileIds());
	}

	/**
	 * It is the pad Etherpad did not answer at that counts: a run that
	 * deleted a long-waiting pad before Etherpad stopped answering, at one
	 * due five minutes ago, is an info line.
	 */
	public function testOnlyThePadEtherpadDidNotAnswerAtCounts(): void {
		$this->table([self::row(1, 11, 'r-old-000000000000', seenAt: 100), self::row(2, 12, 'r-new-000000000000', seenAt: FixedClock::NOW - 600)], []);
		$this->padErrors = ['r-new-000000000000' => new EtherpadClientException('Etherpad API request failed: deletePad')];
		$this->answering = false;

		$this->sweep();

		$this->assertSame(['r-old-000000000000'], $this->deletedPads);
		$this->assertSame([
			['info', 'The file of a pad is gone for good; the pad is deleted.', 11],
			['info', 'Etherpad did not answer the sweep of files gone for good; it tries again next run.', null],
		], $this->lines);
	}

	/**
	 * A pad put back after a refusal an hour ago has waited since its due,
	 * not since the refusal.
	 */
	public function testAPadPutBackAfterARefusalHasWaitedSinceItsDue(): void {
		$this->table([self::row(1, 11, 'r-a-000000000000', seenAt: FixedClock::NOW - 7200, triedAt: FixedClock::NOW - 3600)], []);
		$this->padErrors = ['r-a-000000000000' => new EtherpadClientException('Etherpad API request failed: deletePad')];
		$this->answering = false;

		$this->sweep();

		$this->assertSame(['warning'], array_column($this->lines, 0));
		$this->assertSame(6900, $this->contexts[0]['waitedSeconds'] ?? null);
	}

	/**
	 * A row that does not say when its file was seen deleted - findGone()
	 * returns none, but an early version left some - has no wait to warn
	 * of: Etherpad not answering at its pad is an info line.
	 */
	public function testAPadWithoutAKnownWaitIsAnInfoLine(): void {
		$this->table([self::row(1, 11, 'r-a-000000000000', seenAt: 100)], []);
		$bindings = new class($this->db, $this->clock) extends BindingService {
			public function findGone(int $limit, int $graceBy, int $retryBy): array {
				return [new Binding(11, 'r-a-000000000000', BindingService::ACCESS_PUBLIC, BindingService::STATE_PENDING_DELETE)];
			}
		};
		$this->padErrors = ['r-a-000000000000' => new EtherpadClientException('Etherpad API request failed: deletePad')];
		$this->answering = false;

		$this->sweep($bindings);

		$this->assertSame([['info', 'Etherpad did not answer the sweep of files gone for good; it tries again next run.', null]], $this->lines);
	}

	/**
	 * When the sweep last warned is read only at a pad an hour past due: not
	 * by a run with nothing due, nor by an admin's settle Etherpad does not
	 * answer at a pad still in its grace.
	 */
	public function testWhenItLastWarnedIsReadOnlyAtAPadAnHourPastDue(): void {
		$this->table([], []);
		$this->sweep();
		$this->table([self::row(1, 11, 'r-a-000000000000', seenAt: FixedClock::NOW - 60)], []);
		$this->padErrors = ['r-a-000000000000' => new EtherpadClientException('Etherpad API request failed: deletePad')];
		$this->answering = false;
		$this->build()->run(atOnce: true);

		$this->assertSame(['info'], array_column($this->lines, 0));
		$this->assertSame(0, $this->warnedAtReads);
	}

	/**
	 * A last warning later than now - a clock that ran ahead, a value set by
	 * hand - counts as long past: the warning comes, and now is noted. One
	 * at now itself is the hour just begun.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('lastWarnings')]
	public function testOnlyALastWarningUpToNowSilencesTheSweep(int $last, string $level): void {
		$this->table([self::row(1, 11, 'r-a-000000000000', seenAt: 100)], []);
		$this->padErrors = ['r-a-000000000000' => new EtherpadClientException('Etherpad API request failed: deletePad')];
		$this->answering = false;
		$this->config['sweep_warned_at'] = $last;

		$this->sweep();

		$this->assertSame([$level], array_column($this->lines, 0));
		$this->assertSame(FixedClock::NOW, $this->config['sweep_warned_at']);
	}

	/** @return iterable<string, array{int, string}> */
	public static function lastWarnings(): iterable {
		yield 'now' => [FixedClock::NOW, 'info'];
		yield 'a second ahead' => [FixedClock::NOW + 1, 'warning'];
	}

	/**
	 * A delete Etherpad left unanswered with no time left in the run to ask
	 * whether Etherpad answers at all counts as Etherpad not answering: the
	 * pad keeps its row, and the run's line says it waits.
	 */
	public function testNoTimeLeftToAskCountsAsEtherpadNotAnswering(): void {
		$this->table([self::row(1, 11, 'r-a-000000000000', seenAt: 100)], []);
		$this->padErrors = ['r-a-000000000000' => new EtherpadClientException('Etherpad API request failed: deletePad')];
		// Leaves a second of the run's twenty, less than a call is given.
		$this->padErrorTakes = 19;

		$this->sweep();

		$this->assertSame([['warning', 'Etherpad did not answer the sweep of files gone for good, and the pad it was deleting has waited an hour or more; it tries again next run.', 11]], $this->lines);
		$this->assertSame(['pending_delete'], array_values($this->states()));
	}

	/** An app config that cannot say when the sweep last warned does not keep it from warning. */
	public function testAWarningDoesNotWaitOnTheAppConfig(): void {
		$this->table([self::row(1, 11, 'r-a-000000000000', seenAt: 100)], []);
		$this->padErrors = ['r-a-000000000000' => new EtherpadClientException('Etherpad API request failed: deletePad')];
		$this->answering = false;
		$this->config['sweep_warned_at'] = -1;

		$this->sweep();
		$this->sweep();

		$this->assertSame(['warning', 'warning'], array_column($this->lines, 0));
	}

	/**
	 * A key Etherpad rejects fails the check that tells an outage from a
	 * pad's own failure (checkToken) as it fails the delete: the run ends
	 * with the line that names the key rather than the one for an outage,
	 * and no row is set aside - with the key fixed, the next run takes them.
	 */
	public function testARejectedKeyEndsTheRunWithTheLineThatNamesTheKey(): void {
		$this->table([self::row(1, 11, 'r-a-000000000000', seenAt: 100), self::row(2, 12, 'r-b-000000000000', seenAt: 101)], []);
		$this->padErrors = ['r-a-000000000000' => new EtherpadKeyRejectedException('Etherpad API request failed: deletePad')];
		$this->answering = false;

		$this->sweep();

		$this->assertSame([], $this->deletedPads);
		$this->assertSame([11, 12], $this->fileIds());
		$this->assertSame(['pending_delete', 'pending_delete'], array_values($this->states()));
		$this->assertCount(1, $this->lines);
		$this->assertSame('error', $this->lines[0][0]);
		$this->assertStringStartsWith('Etherpad rejected this Nextcloud\'s API key', $this->lines[0][1]);

		$this->padErrors = [];
		$this->answering = true;
		$this->sweep();
		$this->assertSame(['r-a-000000000000', 'r-b-000000000000'], $this->deletedPads);
	}

	/**
	 * An error that reads as Etherpad down - an HTTP 500, say - while
	 * Etherpad answers otherwise is the pad's: it waits its hour, with a
	 * warning, and the run goes on rather than stop at it every time.
	 */
	public function testAPadEtherpadFailsOnWaitsAndTheRunGoesOn(): void {
		$this->table([self::row(1, 11, 'r-broken-000000000000', seenAt: 100), self::row(2, 12, 'r-fine-000000000000', seenAt: 101)], []);
		$this->padErrors = ['r-broken-000000000000' => new EtherpadClientException('Etherpad API HTTP error (500)')];

		$this->sweep();

		$this->assertSame(['r-fine-000000000000'], $this->deletedPads);
		$this->assertSame([11], $this->fileIds());
		$this->assertSame([
			['warning', 'Could not delete the pad of a file gone for good; it is tried again in an hour.', 11],
			['info', 'The file of a pad is gone for good; the pad is deleted.', 12],
		], $this->lines);
		$this->clock->advance(3599);
		$this->lines = [];
		$this->sweep();
		$this->assertSame([], $this->lines, 'not before its hour');
	}

	/**
	 * A run spends its time budget and no more: out of it, the rest waits for
	 * the next run, quietly.
	 */
	public function testARunStopsAtItsTimeBudget(): void {
		$this->table([self::row(1, 11, 'r-1-000000000000', seenAt: 100), self::row(2, 12, 'r-2-000000000000', seenAt: 101)], []);
		$this->onDelete = function (): void {
			$this->clock->advance(19);
		};

		$this->sweep();

		$this->assertSame(['r-1-000000000000'], $this->deletedPads);
		$this->assertSame([12], $this->fileIds());
		$this->assertSame([['info', 'The file of a pad is gone for good; the pad is deleted.', 11]], $this->lines);
	}

	/**
	 * Once its file is gone, a row an earlier version bound under `victim
	 * pad`, which Etherpad's API rewrites onto `victim_pad`, loses only its
	 * row: Etherpad is not asked, and the warning names the file, not the
	 * pad.
	 */
	public function testARowUnderAnIdEtherpadDoesNotTakeAsItIsGoesWithoutItsPad(): void {
		$this->table([
			self::row(1, 11, 'victim pad', seenAt: 100),
			self::row(2, 13, 'r-fine-000000000000', seenAt: 102),
		], []);

		$this->assertSame(['checked' => 2, 'deleted' => 1], $this->sweep());

		$this->assertSame(['r-fine-000000000000' => 1], $this->attempts);
		$this->assertSame([], $this->fileIds());
		$line = 'The file of a pad is gone for good; its row goes, but the pad stays: Etherpad\'s API may not act on its id as it is.';
		$this->assertSame([
			['warning', $line, 11],
			['info', 'The file of a pad is gone for good; the pad is deleted.', 13],
		], $this->lines);
		$this->assertSame(['app' => 'etherpad_nextcloud', 'fileId' => 11], $this->contexts[0]);
	}

	/**
	 * A public pad under a name this app does not give came in by a shortcut
	 * file and may be another installation's: it loses only its row,
	 * Etherpad is not asked, and the line names the file, not the pad. A
	 * group pad under such a name came in past the admin's switch, and goes.
	 */
	public function testAnImportedPublicPadGoesWithoutItsPad(): void {
		$this->table([
			self::row(1, 11, 'team-notes', seenAt: 100),
			self::row(2, 12, 'nc-' . str_repeat('a', 24), seenAt: 101),
			self::row(3, 13, 'g.abcdefghijklmnop$team-notes', seenAt: 102),
		], []);

		$this->assertSame(['checked' => 3, 'deleted' => 2], $this->sweep());

		$this->assertSame(['nc-' . str_repeat('a', 24) => 1], $this->attempts);
		$this->assertSame([], $this->fileIds());
		$this->assertSame([
			['info', 'The file of an imported public pad is gone for good; its row goes, and the pad stays in Etherpad.', 11],
			['info', 'The file of a pad is gone for good; the pad is deleted.', 12],
			['info', 'The file of a pad is gone for good; the pad is deleted.', 13],
		], $this->lines);
		$this->assertSame(['app' => 'etherpad_nextcloud', 'fileId' => 11], $this->contexts[0]);
	}

	/** Out of time, an imported pad's row waits for the next run, as any row. */
	public function testAnImportedPublicPadWaitsOutARunThatHasSpentItsTime(): void {
		$this->table([self::row(1, 11, 'r-1-000000000000', seenAt: 100), self::row(2, 12, 'team-notes', seenAt: 101)], []);
		$this->onDelete = function (): void {
			$this->clock->advance(19);
		};

		$this->sweep();

		$this->assertSame([12], $this->fileIds());
	}

	/**
	 * Only a row whose file the file cache confirms gone, and that still
	 * waits and names the pad, goes - with a warning only then.
	 */
	public function testARowUnderSuchAnIdGoesOnlyAsAnyRowWould(): void {
		$this->table([self::row(1, 11, 'a:b', seenAt: 100)], []);
		$stillThere = new class($this->db, $this->clock) extends BindingService {
			public function isFileGone(int $fileId): bool {
				return false;
			}
		};
		$changed = new class($this->db, $this->clock) extends BindingService {
			public function deleteInState(int $fileId, string $padId, string $state): bool {
				return false;
			}
		};

		$this->assertSame(['checked' => 1, 'deleted' => 0], $this->sweep($stillThere));
		$this->assertSame(['checked' => 1, 'deleted' => 0], $this->sweep($changed));

		$this->assertSame([11], $this->fileIds());
		$this->assertSame([], $this->lines);
	}

	/** A run that has spent its time ends at such a row, leaving it and the rest for the next, as at any other. */
	public function testARowUnderSuchAnIdWaitsOutARunThatHasSpentItsTime(): void {
		$this->table([self::row(1, 11, 'r-1-000000000000', seenAt: 100), self::row(2, 12, 'a:b', seenAt: 101), self::row(3, 13, 'r-3-000000000000', seenAt: 102)], []);
		$this->onDelete = function (): void {
			$this->clock->advance(19);
		};

		$this->assertSame(['checked' => 2, 'deleted' => 1], $this->sweep());

		$this->assertSame([12, 13], $this->fileIds());
		$this->assertSame([['info', 'The file of a pad is gone for good; the pad is deleted.', 11]], $this->lines);
	}

	/**
	 * A file the file cache has again by the time its pad would go keeps it.
	 */
	public function testTheFileCacheIsAskedOnceMoreBeforeAPadGoes(): void {
		$this->table([self::row(1, 11, 'r-1-000000000000', seenAt: 100)], []);
		$bindings = new class($this->db, $this->clock) extends BindingService {
			public function isFileGone(int $fileId): bool {
				return false;
			}
		};

		$this->sweep($bindings);

		$this->assertSame([], $this->deletedPads);
		$this->assertSame([11], $this->fileIds());
	}

	/**
	 * A file seen deleted waits out its grace for the job, but not for an
	 * admin's settle; nor does one whose pad Etherpad refused within the
	 * hour - the admin has fixed Etherpad, say.
	 */
	public function testAFreshRowWaitsForTheJobButNotForAnAdmin(): void {
		$this->table([
			self::row(1, 11, 'r-fresh-000000000000', seenAt: FixedClock::NOW - BindingService::GONE_GRACE_SECONDS + 1),
			self::row(2, 12, 'r-refused-000000000000', seenAt: 100, triedAt: FixedClock::NOW - 10),
		], []);

		$this->sweep();
		$this->assertSame([], $this->deletedPads);

		$this->build()->run(atOnce: true);
		$this->assertSame(['r-fresh-000000000000', 'r-refused-000000000000'], $this->deletedPads);
	}

	/**
	 * A pad Etherpad refuses in the second its file was seen deleted - an
	 * admin's settle right after the delete - counts as tried: it waits its
	 * hour, and its warning is not given twice.
	 */
	public function testARefusalInTheSecondOfTheMarkCountsAsTried(): void {
		$this->table([self::row(1, 11, 'r-refused-000000000000', seenAt: FixedClock::NOW)], []);
		$this->padErrors = ['r-refused-000000000000' => new EtherpadRefusedException('Etherpad API error (deletePad): pad is busy')];

		$this->build()->run(atOnce: true);
		$this->clock->advance(300);
		$this->sweep();

		$this->assertSame(1, $this->attempts['r-refused-000000000000']);
		$this->assertSame([['warning', 'Could not delete the pad of a file gone for good; it is tried again in an hour.', 11]], $this->lines);
	}

	/**
	 * An admin's settle takes the rows Etherpad refused within the hour, but
	 * each once a run: one refused again waits, rather than be asked again
	 * with every batch.
	 */
	public function testASettleAsksForARefusedPadOnceARun(): void {
		$rows = [self::row(1, 11, 'r-refused-000000000000', seenAt: 100, triedAt: 50)];
		foreach (range(2, 201) as $i) {
			$rows[] = self::row($i, 1000 + $i, 'r-' . $i . '-000000000000', seenAt: 100);
		}
		$this->table($rows, []);
		$this->padErrors = ['r-refused-000000000000' => new EtherpadRefusedException('Etherpad API error (deletePad): pad is busy')];

		$this->build()->run(atOnce: true);

		$this->assertSame(1, $this->attempts['r-refused-000000000000']);
		$this->assertCount(200, $this->deletedPads);
		$this->assertSame([11], $this->fileIds());
	}

	/**
	 * A file seen deleted that the file cache still has an hour later was
	 * not deleted after all - a deletion rolled back, an account whose
	 * files were left - and its row is active again, with deleting off too.
	 * Sooner, it waits.
	 */
	public function testADeletionThatDidNotHappenLeavesTheRowActive(): void {
		$this->table([
			self::row(1, 11, 'r-left-000000000000', seenAt: FixedClock::NOW - 3600),
			self::row(2, 12, 'r-recent-000000000000', seenAt: FixedClock::NOW - 3599),
		], [self::cached(11, 'files/Left.pad'), self::cached(12, 'files/Recent.pad')]);
		$this->config['delete_pad_with_file'] = false;

		$this->sweep();

		$this->assertSame([], $this->deletedPads);
		$this->assertSame([11 => BindingService::STATE_ACTIVE, 12 => BindingService::STATE_PENDING_DELETE], $this->states());
		$this->assertSame([['info', 'Files seen deleted for good are still there an hour later; their deletion did not happen, and they keep their pads.', null]], $this->lines);
	}

	/**
	 * A run takes batch after batch while its budget lasts, ten at most: a
	 * folder of thousands of pads deleted for good goes within a few runs.
	 */
	public function testARunTakesTenBatchesAtMost(): void {
		$this->table(array_map(static fn (int $i): array => self::row($i, 1000 + $i, 'r-' . $i . '-000000000000', seenAt: 100), range(1, 2001)), []);

		$this->assertSame(['checked' => 2000, 'deleted' => 2000], $this->sweep());

		$this->assertCount(2000, $this->deletedPads);
		$this->assertSame([3001], $this->fileIds());
	}

	/**
	 * @param list<array<string,mixed>> $rows
	 * @param list<array<string,mixed>> $fileCache
	 */
	private function table(array $rows, array $fileCache): void {
		$this->db = new InMemoryBindingTable($rows, $fileCache);
	}

	/** @return array{checked: int, deleted: int} */
	private function sweep(?BindingService $bindings = null): array {
		return $this->build($bindings)->run();
	}

	private function build(?BindingService $bindings = null): GoneFileSweep {
		$etherpad = $this->createMock(EtherpadClient::class);
		$etherpad->method('assertAnswering')->willReturnCallback(function (): void {
			if (!$this->answering) {
				throw new EtherpadClientException('Etherpad API request failed: checkToken');
			}
		});
		$etherpad->method('deletePad')->willReturnCallback(function (string $padId): void {
			$this->attempts[$padId] = ($this->attempts[$padId] ?? 0) + 1;
			if (isset($this->padErrors[$padId])) {
				$this->clock->advance($this->padErrorTakes);
				throw $this->padErrors[$padId];
			}
			$this->deletedPads[] = $padId;
			if ($this->onDelete !== null) {
				($this->onDelete)();
			}
		});
		$config = $this->createMock(AppConfigService::class);
		$config->method('isDeletePadWithFileEnabled')->willReturnCallback(fn (): bool => (bool)$this->config['delete_pad_with_file']);
		// -1 for an app config that fails.
		$config->method('sweepWarnedAt')->willReturnCallback(function (): int {
			$this->warnedAtReads++;
			return ($this->config['sweep_warned_at'] ?? 0) === -1
				? throw new \RuntimeException('connection lost')
				: (int)($this->config['sweep_warned_at'] ?? 0);
		});
		$config->method('recordSweepWarnedAt')->willReturnCallback(function (int $time): void {
			$this->config['sweep_warned_at'] = $time;
		});
		$logger = $this->createMock(LoggerInterface::class);
		foreach (['debug', 'info', 'warning', 'error'] as $level) {
			$logger->method($level)->willReturnCallback(function (string $message, array $context) use ($level): void {
				$this->lines[] = [$level, $message, $context['fileId'] ?? null];
				$this->contexts[] = $context;
			});
		}
		$noCache = $this->createMock(ICacheFactory::class);
		$noCache->method('isAvailable')->willReturn(false);
		return new GoneFileSweep(
			$bindings ?? new BindingService($this->db, $this->clock),
			new ManagedPadLifecycle($etherpad, $this->createMock(LoggerInterface::class), new SnapshotHtmlSanitizer()),
			$config,
			$this->clock,
			$logger,
			new ApiErrorLog($noCache, $logger),
		);
	}

	/** @return list<int> the files that still have a row */
	private function fileIds(): array {
		return array_map(static fn (array $row): int => $row['file_id'], $this->db->rows);
	}

	/** @return array<int,string> state by file */
	private function states(): array {
		return array_column($this->db->rows, 'state', 'file_id');
	}

	/**
	 * A row: active, or - $seenAt given - one whose file was seen deleted
	 * for good then, last tried at $triedAt.
	 *
	 * @return array<string,mixed>
	 */
	private static function row(int $id, int $fileId, string $padId, ?int $seenAt = null, ?int $triedAt = null): array {
		$state = $seenAt === null ? BindingService::STATE_ACTIVE : BindingService::STATE_PENDING_DELETE;
		return ['id' => $id, 'file_id' => $fileId, 'pad_id' => $padId, 'access_mode' => BindingService::ACCESS_PUBLIC, 'state' => $state, 'deleted_at' => $seenAt, 'updated_at' => $triedAt ?? $seenAt ?? 100];
	}

	/** @return array<string,mixed> */
	private static function cached(int $fileId, string $path): array {
		return ['fileid' => $fileId, 'storage' => 1, 'path' => $path];
	}
}
