<?php
declare(strict_types=1);

namespace OCA\Learning\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Earlier assignment periods of a notice. learning_notice_assign has one row per person and
 * notice; a rejoin overwrote the end and the reason of the period before it. The audit events
 * cannot stand in for that: the retention job takes the user id off an event by the event's age,
 * so a period that began before the cutoff and ended after it loses its start while it still has
 * to be shown.
 *
 * learning_notice_periods is append-only: NoticeAssignmentMapper::keepEndedPeriod() copies the
 * ended period when the row is reopened.
 *   - left_at / left_reason: NULL = not known (only rows taken over here)
 *   - next_start_at: start of the period after it, i.e. the latest moment it can have ended
 *
 * The index is not unique on purpose: two periods may begin in the same second.
 *
 * The table is made in changeSchema(). postSchemaChange() only takes over data an older version
 * overwrote; a fresh install has none. String literals only, no app class.
 */
class Version012500Date20261224090000 extends SimpleMigrationStep {
    /** An audit event is written this many seconds after its ledger row at the most. */
    private const EVENT_SLACK = 5;

    public function __construct(private IDBConnection $db) {
    }

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if ($schema->hasTable('learning_notice_periods')) {
            return null;
        }
        $t = $schema->createTable('learning_notice_periods');
        $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
        $t->addColumn('course_id', Types::BIGINT, ['notnull' => true]);
        $t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
        $t->addColumn('started_at', Types::BIGINT, ['notnull' => true]);
        $t->addColumn('left_at', Types::BIGINT, ['notnull' => false]);
        $t->addColumn('left_reason', Types::STRING, ['notnull' => false, 'length' => 16]);
        $t->addColumn('next_start_at', Types::BIGINT, ['notnull' => true]);
        $t->setPrimaryKey(['id']);
        $t->addIndex(['course_id', 'user_id'], 'learn_ntcp_crs_usr_idx');
        $t->addIndex(['user_id'], 'learn_ntcp_user_idx');
        return $schema;
    }

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        $count = self::takeOverEarlierPeriods($this->db);
        if ($count > 0) {
            $output->info("Took over {$count} earlier assignment period(s) of notices");
        }
    }

    /**
     * Fills the empty table from what is stored about people who came back to a notice: the
     * starts from the ledger (first_assigned_at) and the rounds (period_start), the ends and
     * reasons from the audit events. An end is taken only from the event right after the
     * period's own start event; without that pair it stays unknown.
     *
     * @return int periods written, 0 when the table already has rows
     */
    public static function takeOverEarlierPeriods(IDBConnection $db): int {
        $qb = $db->getQueryBuilder();
        $qb->select('id')->from('learning_notice_periods')->setMaxResults(1);
        if (self::rows($qb) !== []) {
            return 0;
        }

        $qb = $db->getQueryBuilder();
        $qb->select('course_id', 'user_id', 'first_assigned_at', 'assigned_at')
            ->from('learning_notice_assign')
            ->where($qb->expr()->lt('first_assigned_at', 'assigned_at'))
            ->orderBy('id', 'ASC');
        $ledger = self::rows($qb);

        $count = 0;
        $db->beginTransaction();
        try {
            foreach ($ledger as $row) {
                $courseId = (int)$row['course_id'];
                $userId = (string)$row['user_id'];
                $current = (int)$row['assigned_at'];
                $periods = self::periodsBefore($current, self::knownStarts($db, $courseId, $userId, (int)$row['first_assigned_at'], $current), self::events($db, $courseId, $userId));
                foreach ($periods as $i => [$start, $end, $reason]) {
                    $qb = $db->getQueryBuilder();
                    $qb->insert('learning_notice_periods')->values([
                        'course_id' => $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT),
                        'user_id' => $qb->createNamedParameter($userId),
                        'started_at' => $qb->createNamedParameter($start, IQueryBuilder::PARAM_INT),
                        'left_at' => $qb->createNamedParameter($end, $end === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
                        'left_reason' => $qb->createNamedParameter($reason, $reason === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR),
                        'next_start_at' => $qb->createNamedParameter($periods[$i + 1][0] ?? $current, IQueryBuilder::PARAM_INT),
                    ])->executeStatement();
                    $count++;
                }
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        return $count;
    }

    /**
     * @param list<int> $starts exact starts of earlier periods
     * @param list<array{assigned: bool, at: int, reason: ?string}> $events oldest first
     * @return list<array{int, ?int, ?string}> start, end, reason; oldest first
     */
    private static function periodsBefore(int $current, array $starts, array $events): array {
        $periods = [];
        foreach ($starts as $start) {
            $periods[$start] = [$start, null, null];
        }
        foreach ($events as $i => $event) {
            if (!$event['assigned'] || $event['at'] >= $current) {
                continue;
            }
            $start = $event['at'];
            foreach ($starts as $known) {
                if ($known <= $event['at'] && $event['at'] - $known <= self::EVENT_SLACK) {
                    $start = $known;
                }
            }
            $next = $events[$i + 1] ?? null;
            $ended = $next !== null && !$next['assigned'];
            $periods[$start] = [$start, $ended ? $next['at'] : null, $ended ? $next['reason'] : null];
        }
        ksort($periods);
        return array_values($periods);
    }

    /** @return list<int> */
    private static function knownStarts(IDBConnection $db, int $courseId, string $userId, int $first, int $current): array {
        $qb = $db->getQueryBuilder();
        $qb->selectDistinct('period_start')->from('learning_notice_dues')
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->lt('period_start', $qb->createNamedParameter($current, IQueryBuilder::PARAM_INT)));
        $starts = [$first => true];
        foreach (self::rows($qb) as $row) {
            $starts[(int)$row['period_start']] = true;
        }
        ksort($starts);
        return array_keys($starts);
    }

    /** @return list<array{assigned: bool, at: int, reason: ?string}> */
    private static function events(IDBConnection $db, int $courseId, string $userId): array {
        $qb = $db->getQueryBuilder();
        $qb->select('event_key', 'context_json', 'created_at')->from('learning_audit_events')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->in('event_key', $qb->createNamedParameter(['notice.assigned', 'notice.unassigned'], IQueryBuilder::PARAM_STR_ARRAY)))
            ->orderBy('seq_num', 'ASC');
        $events = [];
        foreach (self::rows($qb) as $row) {
            $context = json_decode((string)$row['context_json'], true);
            if (!is_array($context) || (int)($context['course_id'] ?? 0) !== $courseId) {
                continue;
            }
            $events[] = [
                'assigned' => $row['event_key'] === 'notice.assigned',
                'at' => (int)$row['created_at'],
                'reason' => isset($context['reason']) ? (string)$context['reason'] : null,
            ];
        }
        return $events;
    }

    /** @return list<array<string, mixed>> */
    private static function rows(IQueryBuilder $qb): array {
        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();
        return $rows;
    }
}
