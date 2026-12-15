<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Listener;

use OCA\Learning\Listener\NoticeGroupMembershipListener;
use OCA\Learning\Service\Notice\NoticeAssignmentService;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\Group\Events\UserAddedEvent;
use OCP\Group\Events\UserRemovedEvent;
use OCP\IGroup;
use OCP\IUser;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The group events reach the notices (NoticeAssignmentService) with the group id and the uid,
 * and whatever fails there is logged and never reaches the group change itself.
 */
class NoticeGroupMembershipListenerTest extends TestCase {
    private function group(): IGroup {
        $group = $this->createStub(IGroup::class);
        $group->method('getGID')->willReturn('staff');
        return $group;
    }

    private function user(): IUser {
        $user = $this->createStub(IUser::class);
        $user->method('getUID')->willReturn('lea');
        return $user;
    }

    public function testJoiningAndLeavingAndDeletingReachTheNotices(): void {
        $assignments = $this->createMock(NoticeAssignmentService::class);
        $assignments->expects($this->exactly(2))->method('onGroupMembershipChanged')->with('staff', 'lea');
        $assignments->expects($this->once())->method('onGroupDeleted')->with('staff');
        $listener = new NoticeGroupMembershipListener($assignments, $this->createStub(LoggerInterface::class));

        $listener->handle(new UserAddedEvent($this->group(), $this->user()));
        $listener->handle(new UserRemovedEvent($this->group(), $this->user()));
        $listener->handle(new GroupDeletedEvent($this->group()));
    }

    public function testAFailureIsLoggedAndSwallowed(): void {
        $assignments = $this->createMock(NoticeAssignmentService::class);
        $assignments->method('onGroupMembershipChanged')->willThrowException(new \RuntimeException('database gone'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');
        $listener = new NoticeGroupMembershipListener($assignments, $logger);

        $listener->handle(new UserAddedEvent($this->group(), $this->user()));
    }
}
