<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Copyright (c) 2026 Jacob Bühler
 */

namespace OCA\EtherpadNextcloud\Service;

use OCA\EtherpadNextcloud\AppInfo\Application;
use OCA\EtherpadNextcloud\Exception\PadFileLockRetryExhaustedException;
use OCA\EtherpadNextcloud\Util\SafeError;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * Serializes syncs and restores onto new pads for the same file.
 * Nextcloud's file locks cover individual reads and writes, so they cannot
 * stop a slower sync from overwriting a newer snapshot. This lock has no
 * effect when `filelocking.enabled` is false.
 */
class PadSyncLock {
	/**
	 * In microseconds: asked again after 75 to 125 ms each time, the jitter
	 * keeping waiters out of step, until the waits together would pass
	 * three seconds - a sync usually takes less.
	 */
	private const POLL_US = 75000;
	private const JITTER_US = 50000;
	private const WAIT_US = 3000000;

	/** @var \Closure(int): void */
	private \Closure $sleeper;

	/** @param (\Closure(int): void)|null $sleeper */
	public function __construct(
		private ILockingProvider $lockingProvider,
		private LoggerInterface $logger,
		?\Closure $sleeper = null,
	) {
		$this->sleeper = $sleeper ?? static function (int $delay): void {
			\usleep($delay);
		};
	}

	/**
	 * @template T
	 * @param \Closure(): T $work
	 * @return T
	 * @throws PadFileLockRetryExhaustedException when the sync lock cannot be acquired within the retry budget
	 */
	public function hold(int $fileId, \Closure $work): mixed {
		$key = Application::APP_ID . ':sync:' . $fileId;
		$this->acquire($key);
		try {
			return $work();
		} finally {
			$this->release($key);
		}
	}

	private function acquire(string $key): void {
		$waits = 0;
		$waited = 0;
		while (true) {
			try {
				$this->lockingProvider->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
				return;
			} catch (LockedException $e) {
				$delay = self::POLL_US + random_int(0, self::JITTER_US);
				if ($waited + $delay > self::WAIT_US) {
					throw new PadFileLockRetryExhaustedException($waits, $e);
				}
				($this->sleeper)($delay);
				$waited += $delay;
				$waits++;
			}
		}
	}

	/**
	 * A lock that cannot be let go hides neither what ran under it threw
	 * nor that it went through. It may then stay until the locking provider
	 * drops it.
	 */
	private function release(string $key): void {
		try {
			$this->lockingProvider->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (\Throwable $e) {
			$this->logger->warning('The sync lock of a .pad file could not be let go', [
				'app' => Application::APP_ID,
				'lock' => $key,
				...SafeError::context($e),
			]);
		}
	}
}
