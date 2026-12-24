<?php
declare(strict_types=1);
namespace OCA\Learning\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IConfig;

class StreakService {
    /** Days with a completed session a streak looks back at most. */
    private const MAX_DAYS = 365;

    private IDBConnection $db;
    private IConfig $config;

    public function __construct(IDBConnection $db, IConfig $config) {
        $this->db = $db;
        $this->config = $config;
    }

    private function isGamificationEnabled(): bool {
        return $this->config->getAppValue('learning', 'gamification_enabled', 'yes') === 'yes';
    }

    private function currentWeekKey(): string {
        return gmdate('o-\WW');
    }

    private function getFreezeState(string $userId): array {
        $fallback = ['tokens' => 1, 'week' => $this->currentWeekKey(), 'row_exists' => false];
        try {
            $qb = $this->db->getQueryBuilder();
            $qb->select('streak_freeze_tokens', 'last_freeze_reset_week')
               ->from('learning_user_stats')
               ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
               ->setMaxResults(1);
            $result = $qb->executeQuery();
            $row = $result->fetch();
            $result->closeCursor();
        } catch (\Throwable $e) {
            return $fallback;
        }

        if (!$row) {
            return $fallback;
        }

        $week = $this->currentWeekKey();
        $storedWeek = (string)($row['last_freeze_reset_week'] ?? '');
        $tokens = max(0, (int)($row['streak_freeze_tokens'] ?? 1));
        if ($storedWeek !== $week) {
            $tokens = 1;
            $qb = $this->db->getQueryBuilder();
            $qb->update('learning_user_stats')
               ->set('streak_freeze_tokens', $qb->createNamedParameter($tokens))
               ->set('last_freeze_reset_week', $qb->createNamedParameter($week))
               ->set('updated_at', $qb->createNamedParameter(time()))
               ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
               ->andWhere($qb->expr()->orX(
                   $qb->expr()->isNull('last_freeze_reset_week'),
                   $qb->expr()->neq('last_freeze_reset_week', $qb->createNamedParameter($week))
               ));
            $qb->executeStatement();
        }

        return ['tokens' => $tokens, 'week' => $week, 'row_exists' => true];
    }

    /**
     * The UTC days with a completed session, newest first, at most 365.
     *
     * The day is formed here, not in SQL: TO_CHAR(TO_TIMESTAMP()) and FROM_UNIXTIME render in the
     * session time zone of the database connection (PostgreSQL TimeZone, MySQL time_zone), which
     * a distro database sets to the system zone. A session at 23:30 UTC then became the next day
     * while today and yesterday below are UTC, and the streak broke every evening (audit #30).
     *
     * @return list<string> Y-m-d
     */
    private function activityDates(string $userId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('completed_at')
           ->from('learning_sessions')
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
           ->andWhere($qb->expr()->isNotNull('completed_at'))
           ->orderBy('completed_at', 'DESC');

        $dates = [];
        $result = $qb->executeQuery();
        try {
            while (($row = $result->fetch()) !== false) {
                $day = gmdate('Y-m-d', (int)$row['completed_at']);
                if (!isset($dates[$day])) {
                    $dates[$day] = true;
                    if (count($dates) >= self::MAX_DAYS) {
                        break;
                    }
                }
            }
        } finally {
            $result->closeCursor();
        }
        return array_keys($dates);
    }

    /**
     * The UTC day (Y-m-d) of the user's latest completed session, or null without one.
     *
     * Not gated on gamification: learning_user_stats.last_activity_date feeds the at-risk
     * signals, the "Last active" column and the classbook online dot, which are no gamification.
     * getStreak() returns null for it with gamification off, and the nightly reconciliation
     * wrote that null into the stats row, so every learner read as never active (GitHub #36).
     * Same day as getStreak()'s last_activity_date with gamification on.
     */
    public function lastActivityDate(string $userId): ?string {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->createFunction('MAX(completed_at) AS last_completed'))
           ->from('learning_sessions')
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
           ->andWhere($qb->expr()->isNotNull('completed_at'));
        $result = $qb->executeQuery();
        $value = $result->fetchOne();
        $result->closeCursor();
        if ($value === null || $value === false || (int)$value <= 0) {
            return null;
        }
        return gmdate('Y-m-d', (int)$value);
    }

    /**
     * The current streak from the stored sessions whatever the gamification switch says, for the
     * person's own data export. Not learning_user_stats.current_streak: the nightly job writes 0
     * there while the switch is off. Read-only, and unlike getStreak() a failed read of the freeze
     * tokens is an error, not a guess.
     */
    public function storedStreak(string $userId): int {
        $dates = $this->activityDates($userId);
        $qb = $this->db->getQueryBuilder();
        $qb->select('streak_freeze_tokens', 'last_freeze_reset_week')
           ->from('learning_user_stats')
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
           ->setMaxResults(1);
        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        // a new week brings a new token, as in getFreezeState()
        $hasToken = !$row || (string)($row['last_freeze_reset_week'] ?? '') !== $this->currentWeekKey()
            || (int)($row['streak_freeze_tokens'] ?? 1) > 0;
        return self::currentStreakFromDates($dates, gmdate('Y-m-d'), $hasToken)[0];
    }

    /**
     * Calculate daily learning streak from completed sessions.
     *
     * @return array{current_streak: int, longest_streak: int, last_activity_date: ?string, is_active_today: bool}
     */
    public function getStreak(string $userId, bool $consumeFreeze = false): array {
        if (!$this->isGamificationEnabled()) {
            return [
                'current_streak' => 0,
                'longest_streak' => 0,
                'last_activity_date' => null,
                'is_active_today' => false,
                'freeze_tokens' => 0,
                'freeze_used' => false,
            ];
        }

        $dates = $this->activityDates($userId);
        if ($dates === []) {
            $freezeState = $this->getFreezeState($userId);
            return [
                'current_streak' => 0,
                'longest_streak' => 0,
                'last_activity_date' => null,
                'is_active_today' => false,
                'freeze_tokens' => (int)$freezeState['tokens'],
                'freeze_used' => false,
            ];
        }

        $today = gmdate('Y-m-d');
        $freezeState = $this->getFreezeState($userId);
        $freezeTokens = (int)$freezeState['tokens'];
        $canUseFreeze = $freezeTokens > 0;

        [$currentStreak, $freezeUsed] = self::currentStreakFromDates($dates, $today, $canUseFreeze);

        // Calculate longest streak
        $longestStreak = 0;
        $tempStreak = 1;
        for ($i = 1; $i < count($dates); $i++) {
            $expectedPrev = gmdate('Y-m-d', strtotime('-1 day', strtotime($dates[$i - 1])));
            if ($dates[$i] === $expectedPrev) {
                $tempStreak++;
            } else {
                $longestStreak = max($longestStreak, $tempStreak);
                $tempStreak = 1;
            }
        }
        $longestStreak = max($longestStreak, $tempStreak, $currentStreak);

        if ($consumeFreeze && $freezeUsed && $freezeTokens > 0 && $freezeState['row_exists']) {
            $qb = $this->db->getQueryBuilder();
            $qb->update('learning_user_stats')
               ->set('streak_freeze_tokens', $qb->createFunction('streak_freeze_tokens - 1'))
               ->set('last_freeze_reset_week', $qb->createNamedParameter($freezeState['week']))
               ->set('updated_at', $qb->createNamedParameter(time()))
               ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
               ->andWhere($qb->expr()->gt('streak_freeze_tokens', $qb->createNamedParameter(0)));
            $updated = $qb->executeStatement();
            if ($updated > 0) {
                $freezeTokens--;
            } else {
                $freezeUsed = false;
            }
        }

        return [
            'current_streak' => $currentStreak,
            'longest_streak' => $longestStreak,
            'last_activity_date' => $dates[0],
            'is_active_today' => $dates[0] === $today,
            'freeze_tokens' => max(0, $freezeTokens),
            'freeze_used' => $freezeUsed,
        ];
    }

    /**
     * getStreak()'s current_streak of several people, in two queries. Only reads: a freeze token
     * of an earlier week counts as renewed here, the row is renewed by the next getStreak().
     *
     * @param list<string> $userIds at most 1000 (one IN list)
     * @return array<array-key, int> by user id; without a completed session absent
     */
    public function getCurrentStreaks(array $userIds): array {
        if (!$this->isGamificationEnabled()) {
            return [];
        }
        $qb = $this->db->getQueryBuilder();
        $qb->select('user_id', 'streak_freeze_tokens', 'last_freeze_reset_week')
           ->from('learning_user_stats')
           ->where($qb->expr()->in('user_id', $qb->createNamedParameter($userIds, IQueryBuilder::PARAM_STR_ARRAY)));
        $result = $qb->executeQuery();
        $noToken = [];
        $week = $this->currentWeekKey();
        while ($row = $result->fetch()) {
            if ((string)($row['last_freeze_reset_week'] ?? '') === $week && (int)($row['streak_freeze_tokens'] ?? 1) <= 0) {
                $noToken[$row['user_id']] = true;
            }
        }
        $result->closeCursor();

        // One row per person and UTC day (see activityDates() for why not a date function).
        $qb = $this->db->getQueryBuilder();
        $day = 'completed_at - completed_at % 86400';
        $qb->select('user_id', $qb->createFunction($day . ' AS day_start'))
           ->from('learning_sessions')
           ->where($qb->expr()->in('user_id', $qb->createNamedParameter($userIds, IQueryBuilder::PARAM_STR_ARRAY)))
           ->andWhere($qb->expr()->isNotNull('completed_at'))
           ->groupBy('user_id', $qb->createFunction($day))
           ->orderBy('day_start', 'DESC');
        $result = $qb->executeQuery();
        $dates = [];
        while ($row = $result->fetch()) {
            if (count($dates[$row['user_id']] ?? []) < self::MAX_DAYS) {
                $dates[$row['user_id']][] = gmdate('Y-m-d', (int)$row['day_start']);
            }
        }
        $result->closeCursor();

        $today = gmdate('Y-m-d');
        $streaks = [];
        foreach ($dates as $uid => $days) {
            $streaks[$uid] = self::currentStreakFromDates($days, $today, !isset($noToken[$uid]))[0];
        }
        return $streaks;
    }

    /**
     * Current streak over activity dates (Y-m-d, newest first). One freeze token bridges one
     * missed day; the bridged day itself is not counted.
     *
     * A streak whose newest day is two days ago survives only because yesterday is bridged, so
     * the token is spoken for and cannot bridge a second, older gap (audit #83: one token used to
     * cover two gaps). It is NOT reported as used here: getStreak(consume: true) also runs per
     * answered question, before today's session is completed, and charging then would leave no
     * token for the bridge once the session completes (dates [today, today-2, …] bridge yesterday
     * in the loop and charge exactly once).
     *
     * @param list<string> $dates
     * @return array{0: int, 1: bool} [current streak, freeze used]
     */
    private static function currentStreakFromDates(array $dates, string $today, bool $canUseFreeze): array {
        if ($dates === []) {
            return [0, false];
        }
        $yesterday = gmdate('Y-m-d', strtotime('-1 day', strtotime($today)));
        $twoDaysAgo = gmdate('Y-m-d', strtotime('-2 day', strtotime($today)));

        $bridgeReserved = $dates[0] === $twoDaysAgo && $canUseFreeze;
        if (!$bridgeReserved && $dates[0] !== $today && $dates[0] !== $yesterday) {
            return [0, false];
        }

        $currentStreak = 0;
        $freezeUsed = false;
        $expected = $dates[0];
        foreach ($dates as $date) {
            if ($date === $expected) {
                $currentStreak++;
                $expected = gmdate('Y-m-d', strtotime('-1 day', strtotime($expected)));
                continue;
            }

            if ($canUseFreeze && !$freezeUsed && !$bridgeReserved) {
                $skipDay = gmdate('Y-m-d', strtotime('-1 day', strtotime($expected)));
                if ($date === $skipDay) {
                    $freezeUsed = true;
                    $expected = gmdate('Y-m-d', strtotime('-1 day', strtotime($skipDay)));
                    $currentStreak++;
                    continue;
                }
            }
            break;
        }

        return [$currentStreak, $freezeUsed];
    }
}
