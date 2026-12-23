<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Service\DisabledAccounts;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

class DisabledAccountsTest extends TestCase {
    private function user(string $uid): IUser {
        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturn($uid);
        return $user;
    }

    public function testOnlyTheAskedPeopleAndNoArrayKeys(): void {
        $users = $this->createMock(IUserManager::class);
        // the server renumbers the keys of account names made of digits only
        $users->expects($this->once())->method('getDisabledUsers')->willReturn([0 => $this->user('4711'), 'bob' => $this->user('bob')]);
        $this->assertSame(['4711'], array_map('strval', array_keys(DisabledAccounts::among($users, ['alice', '4711', '0']))));
    }

    public function testNobodyAskedForReadsNothing(): void {
        $users = $this->createMock(IUserManager::class);
        $users->expects($this->never())->method('getDisabledUsers');
        $this->assertSame([], DisabledAccounts::among($users, []));
    }
}
