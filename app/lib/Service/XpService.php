<?php
declare(strict_types=1);
namespace OCA\Learning\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IConfig;

class XpService {
    // Public for BadgeService (GitHub #101): a badge can come without XP and must clear the same keys.
    public const CACHE_NAMESPACE = 'learning';
    public const USER_STATE_CACHE_PREFIX = 'user_state_';
    public const PROFILE_CACHE_PREFIX = 'profile_';
    public const LEGACY_PROFILE_CACHE_PREFIX = 'lernprofil_';

    private IDBConnection $db;
    private IConfig $config;
    private ICacheFactory $cacheFactory;

    public function __construct(IDBConnection $db, IConfig $config, ICacheFactory $cacheFactory) {
        $this->db = $db;
        $this->config = $config;
        $this->cacheFactory = $cacheFactory;
    }

    public function isGamificationEnabled(): bool {
        return $this->config->getAppValue('learning', 'gamification_enabled', 'yes') === 'yes';
    }

    /**
     * Get XP and level data for a user.
     * Reads from learning_user_stats first (O(1)), falls back to full SQL aggregate.
     */
    public function calculateXp(string $userId): array {
        if (!$this->isGamificationEnabled()) {
            return $this->getLevelFromXp(0);
        }

        $xp = $this->storedXp($userId);
        unset($xp['stored_at']);
        return $xp;
    }

    /**
     * calculateXp() whatever the gamification switch says, for the person's own data export:
     * switching the display off deletes nothing.
     *
     * @return array<string, int|null> as getLevelFromXp(), and stored_at: the last update of the
     *         stats row the total comes from, null when that is not known or the total was added up
     *         from the sessions just now
     */
    public function storedXp(string $userId): array {
        // Try stats table first
        $qb = $this->db->getQueryBuilder();
        $qb->select('total_xp', 'current_level', 'updated_at')
           ->from('learning_user_stats')
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        $result = $qb->executeQuery();
        $statsRow = $result->fetch();
        $result->closeCursor();

        if ($statsRow && (int)$statsRow['total_xp'] > 0) {
            return $this->getLevelFromXp((int)$statsRow['total_xp']) + ['stored_at' => (int)($statsRow['updated_at'] ?? 0) ?: null];
        }

        // Fallback: full SQL aggregate
        return $this->calculateXpFromDb($userId) + ['stored_at' => null];
    }

    /**
     * Full XP recalculation from database (expensive, use sparingly).
     */
    private function calculateXpFromDb(string $userId): array {
        // Session XP. A skipped question leaves no answer row, so a training round without any
        // row brings nothing, as in calculateSessionXp().
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->createFunction(
            'COALESCE(SUM(' .
                'CASE WHEN total_questions <= 0 THEN 0' .
                    ' WHEN COALESCE(mode, \'training\') <> \'exam\' AND correct_answers = 0' .
                        ' AND NOT EXISTS (SELECT 1 FROM *PREFIX*learning_user_answers ua WHERE ua.session_id = s.id) THEN 0' .
                    ' ELSE ' .
                    'ROUND((CASE WHEN mode = \'exam\' THEN 20 + (correct_answers * 10) ELSE 10 + (correct_answers * 5) END)' .
                    ' * CASE' .
                        ' WHEN (correct_answers * 1.0) / total_questions >= 1.0 THEN 1.5' .
                        ' WHEN (correct_answers * 1.0) / total_questions >= 0.8 THEN 1.2' .
                        ' ELSE 1.0 END)' .
                ' END' .
            '), 0) as session_xp'
        ))
           ->from('learning_sessions', 's')
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
           ->andWhere($qb->expr()->isNotNull('completed_at'));
        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();

        $totalXp = (int)round((float)($row['session_xp'] ?? 0));

        // Leitner XP
        $qb = $this->db->getQueryBuilder();
        $qb->select(
            $qb->createFunction('COALESCE(SUM(correct_count), 0) as total_correct'),
            $qb->createFunction('SUM(CASE WHEN box = 5 THEN 1 ELSE 0 END) as box5_count')
        )
           ->from('learning_leitner_items')
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        $result = $qb->executeQuery();
        $leitnerRow = $result->fetch();
        $result->closeCursor();

        $totalXp += (int)($leitnerRow['total_correct'] ?? 0) * 5;
        $totalXp += (int)($leitnerRow['box5_count'] ?? 0) * 25;

        return $this->getLevelFromXp($totalXp);
    }

    /**
     * Get streak-based XP multiplier (tier system).
     */
    public function getStreakMultiplier(int $streakDays): float {
        if ($streakDays >= 30) return 3.0;
        if ($streakDays >= 7) return 2.0;
        if ($streakDays >= 3) return 1.5;
        return 1.0;
    }

    /**
     * Apply streak multiplier to base XP.
     */
    public function applyMultiplier(int $baseXp, int $streakDays): int {
        if (!$this->isGamificationEnabled()) {
            return 0;
        }

        return (int)round($baseXp * $this->getStreakMultiplier($streakDays));
    }

    /**
     * Calculate session XP for a single completed session.
     *
     * 'answered_questions' is optional: when the caller passes 0 for a session other than an exam,
     * every question was skipped and the round brings nothing. All answers wrong still brings the
     * base amount.
     */
    public function calculateSessionXp(array $sessionData, int $streakDays = 0): int {
        if (!$this->isGamificationEnabled()) {
            return 0;
        }

        $totalQ = (int)($sessionData['total_questions'] ?? 0);
        if ($totalQ <= 0) {
            return 0;
        }

        $mode = $sessionData['mode'] ?? 'training';
        $correct = (int)($sessionData['correct_answers'] ?? 0);
        $accuracy = $correct / $totalQ;

        if ($mode !== 'exam' && ($sessionData['answered_questions'] ?? null) === 0) {
            return 0;
        }

        if ($mode === 'exam') {
            $base = 20 + ($correct * 10);
        } else {
            $base = 10 + ($correct * 5);
        }

        if ($accuracy >= 1.0) {
            $base = (int)round($base * 1.5);
        } elseif ($accuracy >= 0.8) {
            $base = (int)round($base * 1.2);
        }

        $multiplier = $this->getStreakMultiplier($streakDays);
        return (int)round($base * $multiplier);
    }

    /**
     * Increment session XP in user stats table after completing a session.
     * Level is synced AFTER the atomic XP increment to avoid stale-read races.
     */
    public function incrementSessionXp(string $userId, int $sessionXp, int $currentStreak): void {
        $today = gmdate('Y-m-d');

        if (!$this->isGamificationEnabled()) {
            // GitHub #36: no XP and no streak, but the session still happened. The session count
            // and the last activity are no gamification (at-risk signals, "Last active", online
            // dot); before, they stayed frozen until the nightly reconciliation.
            if ($this->touchSessionActivity($userId, $today) === 0) {
                $this->insertActivityOnlyStats($userId, $today);
            }
            $this->invalidateUserCaches($userId);
            return;
        }

        // Atomic UPDATE first (no pre-read of total_xp)
        $qb = $this->db->getQueryBuilder();
        $qb->update('learning_user_stats')
           ->set('total_xp', $qb->createFunction('total_xp + ' . $qb->createNamedParameter($sessionXp)))
           ->set('total_sessions', $qb->createFunction('total_sessions + 1'))
           ->set('current_streak', $qb->createNamedParameter($currentStreak))
           ->set('longest_streak', $qb->createFunction(
               'CASE WHEN ' . $qb->createNamedParameter($currentStreak) . ' > longest_streak THEN ' . $qb->createNamedParameter($currentStreak) . ' ELSE longest_streak END'
           ))
           ->set('last_activity_date', $qb->createNamedParameter($today))
           ->set('updated_at', $qb->createNamedParameter(time()))
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        $affected = $qb->executeStatement();

        // If no row existed, full recalc from source of truth (preserves historical XP)
        if ($affected === 0) {
            $this->updateUserStats($userId);
            // updateUserStats doesn't set streak — apply it separately
            $qb = $this->db->getQueryBuilder();
            $qb->update('learning_user_stats')
               ->set('current_streak', $qb->createNamedParameter($currentStreak))
               ->set('longest_streak', $qb->createFunction(
                   'CASE WHEN ' . $qb->createNamedParameter($currentStreak) . ' > longest_streak THEN ' . $qb->createNamedParameter($currentStreak) . ' ELSE longest_streak END'
               ))
               ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
            $qb->executeStatement();
            $this->invalidateUserCaches($userId);
            return;
        }

        // Re-read total_xp after atomic increment and sync level
        $this->syncLevel($userId);
    }

    /** GitHub #36: count the session and set the last activity, nothing else. */
    private function touchSessionActivity(string $userId, string $today): int {
        $qb = $this->db->getQueryBuilder();
        $qb->update('learning_user_stats')
           ->set('total_sessions', $qb->createFunction('total_sessions + 1'))
           ->set('last_activity_date', $qb->createNamedParameter($today))
           ->set('updated_at', $qb->createNamedParameter(time()))
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        return $qb->executeStatement();
    }

    /**
     * GitHub #36: a learner on an instance without gamification had no stats row at all (the row
     * came with the first XP), so the at-risk signals, "Last active" and the online dot read them
     * as never active, and the nightly reconciliation never saw them. The row starts without XP
     * so the session path awards none. It does not stay that way: the nightly
     * ConsistencyCheckJob runs updateUserStats() on every row, also with gamification off, and
     * fills in the XP and level recalculated from the sessions, exactly as for rows that existed
     * before. No view shows them while gamification is off (learners, leaderboard, instructor
     * tables); they are there when it is switched on again.
     */
    private function insertActivityOnlyStats(string $userId, string $today): void {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->createFunction('COUNT(*) as cnt'))
           ->from('learning_sessions')
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
           ->andWhere($qb->expr()->isNotNull('completed_at'));
        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        $totalSessions = max(1, (int)(is_array($row) ? ($row['cnt'] ?? 0) : 0));

        try {
            $qb = $this->db->getQueryBuilder();
            $qb->insert('learning_user_stats')
               ->values([
                   'user_id' => $qb->createNamedParameter($userId),
                   'total_xp' => $qb->createNamedParameter(0),
                   'current_level' => $qb->createNamedParameter(1),
                   'current_streak' => $qb->createNamedParameter(0),
                   'longest_streak' => $qb->createNamedParameter(0),
                   'last_activity_date' => $qb->createNamedParameter($today),
                   'total_sessions' => $qb->createNamedParameter($totalSessions),
                   'total_mastered' => $qb->createNamedParameter(0),
                   'updated_at' => $qb->createNamedParameter(time()),
               ]);
            $qb->executeStatement();
        } catch (\OCP\DB\Exception $e) {
            if ($e->getReason() !== \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw $e;
            }
            // Created in parallel: count this session on that row.
            $this->touchSessionActivity($userId, $today);
        }
    }

    /**
     * Pure function: calculate level from total XP.
     * Level threshold formula: round(50 * n^1.5)
     */
    public function getLevelFromXp(int $totalXp): array {
        $level = 1;
        while ($level < 999) {
            $nextLevel = $level + 1;
            $threshold = (int)round(50 * pow($nextLevel, 1.5));
            if ($totalXp < $threshold) {
                $prevThreshold = $level <= 1 ? 0 : (int)round(50 * pow($level, 1.5));
                $xpInLevel = $totalXp - $prevThreshold;
                $xpToNext = $threshold - $prevThreshold;
                $levelPct = $xpToNext > 0 ? min(100, (int)round($xpInLevel / $xpToNext * 100)) : 0;
                return [
                    'total_xp' => $totalXp,
                    'level' => $level,
                    'xp_in_level' => max(0, $xpInLevel),
                    'xp_to_next_level' => $xpToNext,
                    'level_progress_pct' => $levelPct,
                ];
            }
            $level++;
        }

        return [
            'total_xp' => $totalXp,
            'level' => $level,
            'xp_in_level' => 0,
            'xp_to_next_level' => 0,
            'level_progress_pct' => 100,
        ];
    }

    /**
     * Update full user stats (recalculate everything; XP and level are never lowered).
     */
    public function updateUserStats(string $userId): void {
        $xpData = $this->calculateXpFromDb($userId);

        // Get session count
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->createFunction('COUNT(*) as cnt'))
           ->from('learning_sessions')
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
           ->andWhere($qb->expr()->isNotNull('completed_at'));
        $result = $qb->executeQuery();
        $totalSessions = (int)$result->fetch()['cnt'];
        $result->closeCursor();

        // Get mastered count
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->createFunction('COUNT(*) as cnt'))
           ->from('learning_leitner_items')
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
           ->andWhere($qb->expr()->eq('box', $qb->createNamedParameter(5)));
        $result = $qb->executeQuery();
        $totalMastered = (int)$result->fetch()['cnt'];
        $result->closeCursor();

        $today = gmdate('Y-m-d');

        // UPSERT: try UPDATE first
        $affected = $this->updateRecalculatedStats($userId, $xpData, $totalSessions, $totalMastered);

        if ($affected === 0) {
            // A parallel request may create the row first. That must not be a failing INSERT:
            // this runs inside the write transactions of LeitnerService::answerQuestion and
            // MissionService::claimMission, and on PostgreSQL a failed statement aborts them
            // (25P02), the retry UPDATE included. 0 = the row exists now: update it instead.
            $inserted = $this->db->insertIgnoreConflict('learning_user_stats', [
                'user_id' => $userId,
                'total_xp' => $xpData['total_xp'],
                'current_level' => $xpData['level'],
                'current_streak' => 0,
                'longest_streak' => 0,
                'last_activity_date' => $today,
                'total_sessions' => $totalSessions,
                'total_mastered' => $totalMastered,
                'updated_at' => time(),
            ]);
            if ($inserted === 0) {
                $this->updateRecalculatedStats($userId, $xpData, $totalSessions, $totalMastered);
            }
        }

        $this->invalidateUserCaches($userId);
    }

    /**
     * Write a recalculation onto an existing stats row.
     *
     * calculateXpFromDb() only knows completed sessions and Leitner counters, not per-question
     * training XP, streak multipliers, rating-based Leitner XP, missions, goals or gameshow XP.
     * Its total may therefore raise total_xp and current_level, but never lower them: a learner
     * keeps the XP and level the award paths gave them. Session and mastered counts are taken
     * from the recalculation.
     *
     * @param array{total_xp:int,level:int} $xpData
     * @return int affected rows (0 = no stats row yet)
     */
    private function updateRecalculatedStats(string $userId, array $xpData, int $totalSessions, int $totalMastered): int {
        $qb = $this->db->getQueryBuilder();
        $xp = $qb->createNamedParameter($xpData['total_xp'], IQueryBuilder::PARAM_INT);
        $level = $qb->createNamedParameter($xpData['level'], IQueryBuilder::PARAM_INT);
        $qb->update('learning_user_stats')
           ->set('total_xp', $qb->createFunction('CASE WHEN ' . $xp . ' > total_xp THEN ' . $xp . ' ELSE total_xp END'))
           ->set('current_level', $qb->createFunction('CASE WHEN ' . $level . ' > current_level THEN ' . $level . ' ELSE current_level END'))
           ->set('total_sessions', $qb->createNamedParameter($totalSessions))
           ->set('total_mastered', $qb->createNamedParameter($totalMastered))
           ->set('updated_at', $qb->createNamedParameter(time()))
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        return $qb->executeStatement();
    }

    /**
     * Increment Leitner XP in user stats table (correct answer or Box-5 mastery).
     * Level is synced AFTER the atomic XP increment to avoid stale-read races.
     *
     * @param bool $skipSync When true, skip syncLevel() — caller must call syncLevel() after commit
     * @param bool $knownToRecalc False for XP that calculateXpFromDb() cannot see (per-question
     *                            training XP): without a stats row it is added after the recalculation
     */
    public function incrementLeitnerXp(string $userId, int $xp, bool $skipSync = false, bool $knownToRecalc = true): void {
        if (!$this->isGamificationEnabled()) {
            return;
        }

        if ($xp <= 0) {
            return;
        }

        // Atomic UPDATE first (no pre-read of total_xp)
        $qb = $this->db->getQueryBuilder();
        $qb->update('learning_user_stats')
           ->set('total_xp', $qb->createFunction('total_xp + ' . $qb->createNamedParameter($xp)))
           ->set('updated_at', $qb->createNamedParameter(time()))
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        $affected = $qb->executeStatement();

        // If no row existed, full recalc from source of truth (preserves historical XP + mastered)
        if ($affected === 0) {
            $this->updateUserStats($userId);
            if (!$knownToRecalc) {
                $this->incrementLeitnerXp($userId, $xp, $skipSync);
            }
            return;
        }

        if (!$skipSync) {
            $this->syncLevel($userId);
        }
    }

    /**
     * Re-read total_xp from stats and sync current_level.
     * Called after atomic total_xp increments to avoid stale-level races.
     * Monotonic: only increases level, never decreases — safe under concurrency.
     */
    public function syncLevel(string $userId): void {
        $qb = $this->db->getQueryBuilder();
        $qb->select('total_xp')
           ->from('learning_user_stats')
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();

        if (!$row) {
            return;
        }

        $levelData = $this->getLevelFromXp((int)$row['total_xp']);
        $qb = $this->db->getQueryBuilder();
        $qb->update('learning_user_stats')
           ->set('current_level', $qb->createNamedParameter($levelData['level']))
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
           ->andWhere($qb->expr()->lt('current_level', $qb->createNamedParameter($levelData['level'])));
        $qb->executeStatement();
        $this->invalidateUserCaches($userId);
    }

    private function invalidateUserCaches(string $userId): void {
        $cache = $this->cacheFactory->createDistributed(self::CACHE_NAMESPACE);
        $cache->remove(self::USER_STATE_CACHE_PREFIX . $userId);
        $cache->remove(self::PROFILE_CACHE_PREFIX . $userId . '_all');
        $cache->remove(self::LEGACY_PROFILE_CACHE_PREFIX . $userId . '_all');
    }
}
