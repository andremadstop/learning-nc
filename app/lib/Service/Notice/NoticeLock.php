<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Notice;

use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/**
 * The exclusive lock of one notice course (ILockingProvider key learning/notice/<courseId>).
 *
 * Every change of a notice's documents runs under it: the name check and the new file of an
 * upload, the read of the latest version, the file write and the rows of a new version, and the
 * evidence copy written for either. The evidence sweep takes it too, so a copy can never be
 * removed between its write and the commit of the row that names it.
 *
 * Nextcloud's lock does not wait: run() asks again every 50 ms until waitMs(), then gives up with
 * 409 'busy'. Take it before beginTransaction(): without a memory cache the lock is a row in
 * oc_file_locks on the same connection, which other requests would not see until the commit.
 * Without file locking (filelocking.enabled = false) the provider locks nothing.
 *
 * Once the lock is released, the notifications the action noted are sent
 * (NoticeNotificationQueue::flush()): never while the notice is locked, never inside the action's
 * transactions, also when the action failed half-way (what it committed is read back first).
 */
class NoticeLock {
    public const WAIT_MS = 15000;

    public function __construct(
        private ILockingProvider $lockingProvider,
        private ?NoticeNotificationQueue $notifications = null,
    ) {
    }

    /** At most 64 characters (oc_file_locks.key). */
    public static function key(int $courseId): string {
        return 'learning/notice/' . $courseId;
    }

    /**
     * Runs $action under the course's lock, waiting for it up to waitMs().
     *
     * @template T
     * @param callable(): T $action
     * @return T
     * @throws NoticeException 409 'busy' the lock stayed taken
     */
    public function run(int $courseId, callable $action): mixed {
        $key = self::key($courseId);
        $deadline = microtime(true) + $this->waitMs() / 1000;
        while (true) {
            try {
                $this->lockingProvider->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
                break;
            } catch (LockedException $e) {
                if (microtime(true) >= $deadline) {
                    throw new NoticeException('busy', 409);
                }
                usleep(50_000);
            }
        }
        try {
            return $action();
        } finally {
            $this->lockingProvider->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
            $this->sendNoted();
        }
    }

    /**
     * Runs $action under the course's lock if it is free now; returns false without running it
     * when somebody holds it (the job comes back on its next run).
     *
     * @param callable(): void $action
     */
    public function tryRun(int $courseId, callable $action): bool {
        $key = self::key($courseId);
        try {
            $this->lockingProvider->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
        } catch (LockedException $e) {
            return false;
        }
        try {
            $action();
        } finally {
            $this->lockingProvider->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
            $this->sendNoted();
        }
        return true;
    }

    /** After the release: the notifications the action noted. flush() never throws. */
    private function sendNoted(): void {
        if ($this->notifications !== null && $this->notifications->hasPending()) {
            $this->notifications->flush();
        }
    }

    protected function waitMs(): int {
        return self::WAIT_MS;
    }
}
