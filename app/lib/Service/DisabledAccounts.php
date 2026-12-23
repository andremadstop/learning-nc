<?php
declare(strict_types=1);

namespace OCA\Learning\Service;

use OCP\IUserManager;
use OCP\Server;
use Psr\Log\LoggerInterface;

/**
 * Which people have a disabled Nextcloud account. They stay in their courses, but can neither learn
 * nor pass, so the course figures count them apart, as the report of a notice does
 * (NoticeReportService::disabledAccounts()).
 *
 * One call for a whole page (a course list can cover every member of every course). An account that
 * cannot be found is not disabled, and when a directory does not answer nobody is: the figures then
 * count everybody.
 */
final class DisabledAccounts {
    /**
     * @param array<array-key, string> $userIds
     * @return array<array-key, true> keyed by user id
     */
    public static function among(IUserManager $userManager, array $userIds): array {
        return $userIds === [] ? [] : array_intersect_key(self::all($userManager), array_flip($userIds));
    }

    /** @return array<array-key, true> keyed by user id */
    public static function all(IUserManager $userManager): array {
        try {
            $disabled = [];
            foreach ($userManager->getDisabledUsers() as $user) {
                // not the array key: it is renumbered for account names of digits only
                $disabled[$user->getUID()] = true;
            }
            return $disabled;
        } catch (\Throwable $e) {
            Server::get(LoggerInterface::class)->warning('Which accounts are disabled could not be read: {msg}', ['app' => 'learning', 'msg' => $e->getMessage()]);
            return [];
        }
    }
}
