<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * Copyright (c) 2026 Jacob Bühler
 */

namespace OCA\EtherpadNextcloud\Tests\Unit;

use OCA\EtherpadNextcloud\Service\PublicLinkOpener;
use OCA\EtherpadNextcloud\Service\PublicLinkVisitors;
use OCA\EtherpadNextcloud\Tests\Support\BuildsMemoryCaches;
use OCA\EtherpadNextcloud\Tests\Support\FixedClock;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IMemcache;
use OCP\ISession;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A visitor of a public link opens as an author of their own while their
 * Nextcloud session lives; past the link's count for the hour - each
 * visitor counted in every hour they open it - as the link itself.
 */
class PublicLinkVisitorsTest extends TestCase {
	use BuildsMemoryCaches;

	private const TOKEN = 'a-share-token';
	/**
	 * The uids of the links to TOKEN and to 'another-token': the first 32
	 * characters of the HMAC linkCache() makes of "author\n" and the token.
	 */
	private const LINK = 'public-share:95bf655cae9b7c61aead445338faeb65';
	private const ANOTHER_LINK = 'public-share:284b5e01427ee080d82c58438c527364';

	/** @var \ArrayObject<string, mixed> */
	private \ArrayObject $session;
	/** @var \ArrayObject<string, mixed> */
	private \ArrayObject $held;
	private FixedClock $clock;
	private int $ids = 0;

	protected function setUp(): void {
		$this->session = new \ArrayObject();
		$this->held = new \ArrayObject();
		$this->clock = new FixedClock();
	}

	/** The same visitor while their session lives; another link, another one. */
	public function testAVisitorKeepsTheirAuthorWhileTheirSessionLives(): void {
		$visitors = $this->visitors($this->memcache());

		$first = $visitors->openerFor(self::TOKEN)->uid();
		$again = $visitors->openerFor(self::TOKEN)->uid();
		$elsewhere = $visitors->openerFor('another-token')->uid();

		$this->assertMatchesRegularExpression('/^' . preg_quote(self::LINK, '/') . ':[0-9a-f]{32}$/', $first);
		$this->assertSame($first, $again);
		$this->assertStringStartsWith(self::ANOTHER_LINK . ':', $elsewhere);
		$this->assertNotSame(substr($first, -32), substr($elsewhere, -32));
	}

	/**
	 * A new visitor is cheap - a request without the session cookie is
	 * one - so a link takes 250 an hour. Any after them open as the link,
	 * the next hour counts anew, and a visitor already admitted is not
	 * counted again.
	 */
	public function testALinkTakesItsNewVisitorsForTheHourThenOpensAsItself(): void {
		$cache = $this->memcache();
		$admitted = [];
		for ($i = 0; $i < PublicLinkVisitors::PER_HOUR; $i++) {
			$this->session = new \ArrayObject();
			$admitted[] = $this->visitors($cache)->openerFor(self::TOKEN)->uid();
		}
		$returning = $this->session;

		$this->session = new \ArrayObject();
		$past = $this->visitors($cache)->openerFor(self::TOKEN)->uid();
		$this->session = $returning;
		$back = $this->visitors($cache)->openerFor(self::TOKEN)->uid();
		$this->clock->advance(3600);
		$this->session = new \ArrayObject();
		$nextHour = $this->visitors($cache)->openerFor(self::TOKEN)->uid();

		$this->assertCount(PublicLinkVisitors::PER_HOUR, array_unique($admitted));
		foreach ($admitted as $uid) {
			$this->assertStringStartsWith(self::LINK . ':', $uid);
		}
		$this->assertSame(self::LINK, $past);
		$this->assertSame($admitted[PublicLinkVisitors::PER_HOUR - 1], $back);
		$this->assertStringStartsWith(self::LINK . ':', $nextHour);
	}

	/**
	 * One who comes back keeps their id, and is counted again in every new
	 * hour: ids gathered over hours buy no more visitors of their own. In
	 * an hour that is full they open as the link, and as themselves again
	 * in the next.
	 */
	public function testAVisitorWhoComesBackIsCountedAgainInANewHour(): void {
		$cache = $this->memcache();
		$own = $this->visitors($cache)->openerFor(self::TOKEN)->uid();
		$returning = $this->session;

		$this->clock->advance(3600);
		for ($i = 0; $i < PublicLinkVisitors::PER_HOUR; $i++) {
			$this->session = new \ArrayObject();
			$this->visitors($cache)->openerFor(self::TOKEN)->uid();
		}
		$this->session = $returning;
		$fullHour = $this->visitors($cache)->openerFor(self::TOKEN)->uid();
		$this->clock->advance(3600);
		$nextHour = $this->visitors($cache)->openerFor(self::TOKEN)->uid();

		$this->assertSame(self::LINK, $fullHour);
		$this->assertSame($own, $nextHour);
	}

	/** Once an hour for the link, however many more open as it. */
	public function testALinkPastItsCountIsSaidOnceAnHour(): void {
		$cache = $this->memcache();
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning');
		for ($i = 0; $i < PublicLinkVisitors::PER_HOUR + 3; $i++) {
			$this->session = new \ArrayObject();
			$this->visitors($cache, $logger)->openerFor(self::TOKEN)->uid();
		}
	}

	/**
	 * Without a memory cache nothing could bound the authors a loop makes,
	 * so a new visitor opens as the link.
	 */
	public function testWithoutAMemoryCacheEveryVisitorOpensAsTheLink(): void {
		$this->assertSame(self::LINK, $this->visitors($this->noMemoryCache())->openerFor(self::TOKEN)->uid());
		$this->assertSame([], $this->session->getArrayCopy());
	}

	/**
	 * A cache that cannot count - not a memory cache, failing, or not
	 * counting - opens as the link. A failing one is said at debug.
	 */
	public function testACacheThatCannotCountOpensAsTheLink(): void {
		$quiet = $this->createMock(LoggerInterface::class);
		$quiet->expects($this->never())->method('debug');
		$this->assertSame(self::LINK, $this->visitors($this->cacheFactoryFor($this->createMock(ICache::class)), $quiet)->openerFor(self::TOKEN)->uid());

		$notCounting = $this->createMock(IMemcache::class);
		$notCounting->method('inc')->willReturn(false);
		$this->assertSame(self::LINK, $this->visitors($this->cacheFactoryFor($notCounting))->openerFor(self::TOKEN)->uid());

		$failing = $this->createMock(ICacheFactory::class);
		$failing->method('isAvailable')->willReturn(true);
		$failing->method('createDistributed')->willThrowException(new \RuntimeException('Redis server went away'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('warning');
		$logger->expects($this->once())->method('debug');
		$this->assertSame(self::LINK, $this->visitors($failing, $logger)->openerFor(self::TOKEN)->uid());
		$this->assertSame([], $this->session->getArrayCopy());
	}

	/**
	 * Counted in a later hour - by a web server whose clock is ahead - is
	 * counted for this one: no second count, no flapping between servers.
	 */
	public function testAVisitorCountedInALaterHourIsNotCountedAgain(): void {
		$this->clock->advance(3600);
		$own = $this->visitors($this->memcache())->openerFor(self::TOKEN)->uid();
		$this->clock->advance(-3600);
		$untouched = $this->createMock(ICacheFactory::class);
		$untouched->expects($this->never())->method('createDistributed');

		$this->assertSame($own, $this->visitors($untouched)->openerFor(self::TOKEN)->uid());
	}

	/** A visitor opens under no name, to set their own; the link under its own. */
	public function testAVisitorOpensUnderNoNameTheLinkUnderItsOwn(): void {
		$visitor = $this->visitors($this->memcache())->openerFor(self::TOKEN);
		$this->session = new \ArrayObject();
		$link = $this->visitors($this->noMemoryCache())->openerFor(self::TOKEN);

		$this->assertSame(['', ''], [$visitor->displayName, $visitor->authorId]);
		$this->assertSame([self::LINK, PublicLinkVisitors::LINK_AUTHOR_NAME, ''], [$link->uid(), $link->displayName, $link->authorId]);
	}

	/**
	 * The author a visitor opened as is kept beside their id, so the next
	 * open need not ask Etherpad for it - in a new hour too. Not for the
	 * link, and not for another visitor's opener.
	 */
	public function testAVisitorsAuthorIsKeptForTheirNextOpen(): void {
		$cache = $this->memcache();
		$opener = $this->visitors($cache)->openerFor(self::TOKEN);
		$this->visitors($cache)->rememberAuthor(self::TOKEN, $opener, 'a.visitor');
		$this->visitors($cache)->rememberAuthor(self::TOKEN, new PublicLinkOpener(self::LINK, PublicLinkVisitors::LINK_AUTHOR_NAME, ''), 'a.link');
		$this->visitors($cache)->rememberAuthor(self::TOKEN, new PublicLinkOpener(self::LINK . ':' . str_repeat('ab', 16), '', ''), 'a.other');
		$sameHour = $this->visitors($cache)->openerFor(self::TOKEN);
		$this->clock->advance(3600);
		$nextHour = $this->visitors($cache)->openerFor(self::TOKEN);

		$this->assertSame([$opener->uid(), 'a.visitor'], [$sameHour->uid(), $sameHour->authorId]);
		$this->assertSame([$opener->uid(), 'a.visitor'], [$nextHour->uid(), $nextHour->authorId]);
	}

	/** A visitor's uid is told from the link's and a user's by its form. */
	public function testTellsAVisitorByTheirUid(): void {
		self::assertTrue(PublicLinkVisitors::isVisitor('public-share:token:' . str_repeat('0f', 16)));
		self::assertFalse(PublicLinkVisitors::isVisitor('public-share:token'));
		self::assertFalse(PublicLinkVisitors::isVisitor('public-share:token:' . str_repeat('0f', 15)));
		self::assertFalse(PublicLinkVisitors::isVisitor('public-share:token:' . str_repeat('0F', 16)));
		self::assertFalse(PublicLinkVisitors::isVisitor('admin'));
	}

	/** Etherpad keeps the uid in a database key, which holds 100 characters on some databases. */
	public function testTheUidLeavesTheTokenOutAndFitsEtherpadsDatabase(): void {
		$uid = $this->visitors($this->memcache())->openerFor(self::TOKEN)->uid();

		$this->assertStringNotContainsString(self::TOKEN, $uid);
		$this->assertLessThanOrEqual(100, strlen('mapper2author:nc:' . $uid));
	}

	/** Neither the session nor the cache holds the token: their keys are HMACs. */
	public function testNoKeyCarriesTheToken(): void {
		$this->visitors($this->memcache())->openerFor(self::TOKEN)->uid();

		$this->assertNotEmpty($this->session->getArrayCopy());
		$this->assertNotEmpty($this->held->getArrayCopy());
		foreach ([...array_keys($this->session->getArrayCopy()), ...array_keys($this->held->getArrayCopy())] as $key) {
			$this->assertStringNotContainsString(self::TOKEN, (string)$key);
		}
		$this->assertStringNotContainsString(self::TOKEN, json_encode($this->session->getArrayCopy(), JSON_THROW_ON_ERROR));
	}

	/**
	 * Each link counts its own visitors and says its own overflow: one
	 * link full for the hour leaves another all of its own.
	 */
	public function testEachLinkCountsItsOwnVisitors(): void {
		$cache = $this->memcache();
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->exactly(2))->method('warning');
		$links = [self::TOKEN => self::LINK, 'another-token' => self::ANOTHER_LINK];
		$uids = [];
		foreach (array_keys($links) as $token) {
			for ($i = 0; $i <= PublicLinkVisitors::PER_HOUR; $i++) {
				$this->session = new \ArrayObject();
				$uids[$token][] = $this->visitors($cache, $logger)->openerFor($token)->uid();
			}
		}

		foreach ($links as $token => $link) {
			$this->assertStringStartsWith($link . ':', $uids[$token][PublicLinkVisitors::PER_HOUR - 1], 'the last visitor the hour has room for is one of its own');
			$this->assertSame($link, $uids[$token][PublicLinkVisitors::PER_HOUR], 'the one after opens as the link');
		}
	}

	/**
	 * The count is added with its expiry before it is counted: an inc() on
	 * a missing entry makes one that never expires (Redis INCRBY), and the
	 * add() after it would then find the entry there and set no expiry.
	 */
	public function testCountsInAnEntryThatExpiresWithTheHour(): void {
		$calls = [];
		$cache = $this->createMock(IMemcache::class);
		$cache->expects($this->once())->method('add')->with($this->anything(), 0, 3600)->willReturnCallback(
			static function (string $key) use (&$calls): bool {
				$calls[] = ['add', $key];
				return true;
			},
		);
		$cache->method('inc')->willReturnCallback(
			static function (string $key) use (&$calls): int {
				$calls[] = ['inc', $key];
				return 1;
			},
		);

		$this->assertStringStartsWith(self::LINK . ':', $this->visitors($this->cacheFactoryFor($cache))->openerFor(self::TOKEN)->uid());
		$this->assertSame(['add', 'inc'], array_column($calls, 0));
		$this->assertSame($calls[0][1], $calls[1][1], 'the entry counted is the one given the expiry');
	}

	/**
	 * A first visit past the hour's count opens as the link, and the
	 * session holds no visitor: an author alone belongs to no visitor, so
	 * nothing is written.
	 */
	public function testRemembersNoAuthorForAVisitorItDoesNotHold(): void {
		$this->visitors($this->memcache())->rememberAuthor(self::TOKEN, new PublicLinkOpener(self::LINK, PublicLinkVisitors::LINK_AUTHOR_NAME, ''), 'a.visitor');

		$this->assertSame([], $this->session->getArrayCopy());
	}

	/**
	 * A session value not of the form this class writes - an id in another
	 * form, an hour or author of another type - is no visitor's: the next
	 * open makes a new one rather than carrying it into a uid.
	 */
	#[DataProvider('storedValuesOfAnotherForm')]
	public function testTakesAStoredValueOfAnotherFormForNoVisitor(mixed $stored): void {
		$visitors = $this->visitors($this->memcache());
		$visitors->openerFor(self::TOKEN);
		$key = array_key_first($this->session->getArrayCopy());
		$this->session[$key] = $stored;

		$uid = $visitors->openerFor(self::TOKEN)->uid();

		$this->assertMatchesRegularExpression('/^' . preg_quote(self::LINK, '/') . ':[0-9a-f]{32}$/D', $uid);
		$this->assertSame(['id' => substr($uid, -32), 'hour' => intdiv(FixedClock::NOW, 3600), 'author' => ''], $this->session[$key]);
	}

	/** @return array<string, array{mixed}> */
	public static function storedValuesOfAnotherForm(): array {
		$hour = intdiv(FixedClock::NOW, 3600);
		return [
			'not an array' => ['visitor'],
			'an id in capitals' => [['id' => str_repeat('AB', 16), 'hour' => $hour, 'author' => '']],
			'an id too short' => [['id' => str_repeat('ab', 15), 'hour' => $hour, 'author' => '']],
			'an hour as text' => [['id' => str_repeat('ab', 16), 'hour' => (string)$hour, 'author' => '']],
			'an author of another type' => [['id' => str_repeat('ab', 16), 'hour' => $hour, 'author' => 5]],
		];
	}

	private function visitors(ICacheFactory $factory, ?LoggerInterface $logger = null): PublicLinkVisitors {
		$sessionValues = $this->session;
		$session = $this->createMock(ISession::class);
		$session->method('get')->willReturnCallback(static fn (string $key): mixed => $sessionValues[$key] ?? null);
		$session->method('set')->willReturnCallback(static function (string $key, mixed $value) use ($sessionValues): void {
			$sessionValues[$key] = $value;
		});
		$random = $this->createMock(ISecureRandom::class);
		$random->method('generate')->willReturnCallback(fn (int $length): string => str_pad(dechex(++$this->ids), $length, '0', STR_PAD_LEFT));
		return new PublicLinkVisitors($session, $this->linkCache($factory), $random, $this->clock, $logger ?? $this->createMock(LoggerInterface::class));
	}

	/** A memory cache that counts, as `add` and `inc` do. */
	private function memcache(): ICacheFactory {
		$held = $this->held;
		$cache = $this->createMock(IMemcache::class);
		$cache->method('add')->willReturnCallback(static function (string $key, mixed $value) use ($held): bool {
			if (isset($held[$key])) {
				return false;
			}
			$held[$key] = $value;
			return true;
		});
		$cache->method('inc')->willReturnCallback(static function (string $key, int $step = 1) use ($held): int {
			$held[$key] = (int)($held[$key] ?? 0) + $step;
			return $held[$key];
		});
		return $this->cacheFactoryFor($cache);
	}
}
