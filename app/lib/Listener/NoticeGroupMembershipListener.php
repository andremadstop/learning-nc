<?php
declare(strict_types=1);

namespace OCA\Learning\Listener;

use OCA\Learning\Service\Notice\NoticeAssignmentService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\Group\Events\UserAddedEvent;
use OCP\Group\Events\UserRemovedEvent;
use Psr\Log\LoggerInterface;

/**
 * Notices follow their linked groups: someone added to or removed from a group is assigned to or
 * leaves every notice the group is linked to, and a deleted group's members leave
 * (NoticeAssignmentService). Best effort: whatever goes wrong is logged and never reaches the
 * group change itself; the notice sync job (every 15 minutes) catches up, also for user backends
 * that send no events at all.
 *
 * @implements IEventListener<Event>
 */
class NoticeGroupMembershipListener implements IEventListener {
    public function __construct(
        private NoticeAssignmentService $assignments,
        private LoggerInterface $logger,
    ) {
    }

    public function handle(Event $event): void {
        try {
            if ($event instanceof UserAddedEvent || $event instanceof UserRemovedEvent) {
                $this->assignments->onGroupMembershipChanged($event->getGroup()->getGID(), $event->getUser()->getUID());
            } elseif ($event instanceof GroupDeletedEvent) {
                $this->assignments->onGroupDeleted($event->getGroup()->getGID());
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Notice group listener failed, the sync job catches up: {msg}', ['app' => 'learning', 'msg' => $e->getMessage()]);
        }
    }
}
