<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Service\GroupAccessPolicy;
use OCP\IGroup;
use OCP\IUser;
use PHPUnit\Framework\TestCase;

/**
 * Reading a group's members without pulling a huge one into memory: page by page up to one above
 * the cap (enough to know it is too large), and never forever when a backend ignores the offset.
 * Without a page size it stays the single bounded call enrolment has always made.
 */
class GroupAccessPolicyTest extends TestCase {
    /** @var list<array{int, int}> limit, offset */
    private array $reads = [];

    /** @param list<string> $members */
    private function group(array $members, bool $ignoresOffset = false): IGroup {
        $group = $this->createStub(IGroup::class);
        $group->method('searchUsers')->willReturnCallback(function (string $search, ?int $limit = null, ?int $offset = null) use ($members, $ignoresOffset): array {
            $this->reads[] = [(int)$limit, (int)$offset];
            $slice = array_slice($members, $ignoresOffset ? 0 : (int)$offset, $limit);
            return array_map(function (string $uid): IUser {
                $user = $this->createStub(IUser::class);
                $user->method('getUID')->willReturn($uid);
                return $user;
            }, $slice);
        });
        return $group;
    }

    /** @return list<string> */
    private static function people(int $n): array {
        return array_map(static fn (int $i): string => 'u' . $i, range(1, $n));
    }

    public function testPagesAreReadUntilOneAboveTheCap(): void {
        $uids = GroupAccessPolicy::memberUids($this->group(self::people(3000)), 1200, 500);
        $this->assertSame([[500, 0], [500, 500], [500, 1000]], $this->reads, 'stops once the cap is passed');
        $this->assertCount(1500, $uids);
    }

    public function testASmallGroupIsReadCompletely(): void {
        $uids = GroupAccessPolicy::memberUids($this->group(self::people(1001)), 5000, 500);
        $this->assertSame([[500, 0], [500, 500], [500, 1000]], $this->reads);
        $this->assertSame(self::people(1001), $uids);
    }

    public function testABackendIgnoringTheOffsetEndsTheReading(): void {
        $uids = GroupAccessPolicy::memberUids($this->group(self::people(800), true), 5000, 500);
        $this->assertSame([[500, 0], [500, 500]], $this->reads, 'the second page brought nobody new');
        $this->assertCount(500, $uids);
    }

    public function testWithoutAPageSizeItIsOneBoundedCall(): void {
        GroupAccessPolicy::memberUids($this->group(self::people(10)), 1000);
        $this->assertSame([[1001, 0]], $this->reads);
    }
}
