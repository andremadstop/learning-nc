<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\Service\DataExportService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Review of the voice tutor (2026-12-17): the personal export handed out the tutor's stored
 * solutions (correct keys, explanation, the misconception note) for a pool with a running graded
 * exam. The fix joins learning_questions for the pool of each event and misconception; those joins
 * sit inside the export's catch-all, so a join that fails on one engine would silently empty the
 * tutor sections. Against the real schema (pgsql and mysql): without an exam everything is
 * exported, with a running exam on the pool the solutions are withheld and the rows stay.
 */
final class TutorExportExamLockTest extends TestCase {
    private const USER = 'i_tutor_export';
    private const MARK = 'i_tutor_export_mark';

    private IDBConnection $db;
    private int $poolId;
    private int $questionId;
    private int $sessionId;

    protected function setUp(): void {
        $this->db = Server::get(IDBConnection::class);
        $this->cleanUp();
        $now = time();
        $this->poolId = $this->insert('learning_pools', ['user_id' => self::USER, 'name' => self::MARK, 'review_status' => 'published', 'created_at' => $now, 'updated_at' => $now]);
        $this->questionId = $this->insert('learning_questions', ['pool_id' => $this->poolId, 'user_id' => self::USER, 'text' => self::MARK . ' question',
            'review_status' => 'published', 'created_at' => $now, 'updated_at' => $now]);
        $this->sessionId = $this->insert('learning_tutor_sessions', [
            'user_id' => self::USER, 'pool_id' => $this->poolId, 'mode' => 'walk', 'channel' => 'text', 'status' => 'closed',
            'phase' => 'idle', 'attempts_on_item' => 0, 'hints_used' => 0, 'cards_done' => 1, 'cards_first_try' => 1,
            'sure_total' => 1, 'sure_correct' => 1, 'new_in_session' => 0, 'recent_json' => '[{"qid":' . $this->questionId . ',"correct":true}]',
            'consent_epoch' => 1, 'summary_json' => '{"first_try":1}', 'started_at' => $now - 600, 'last_activity_at' => $now - 300, 'ended_at' => $now - 300,
        ]);
        $this->insert('learning_tutor_events', [
            'session_id' => $this->sessionId, 'user_id' => self::USER, 'seq' => 1, 'type' => 'answer_checked', 'question_id' => $this->questionId,
            'call_id' => 'c1', 'payload_json' => '{"correct":true,"rating":3,"confidence":"sure","chosen_ids":[5]}',
            'result_json' => '{"correct":true,"correct_keys":["B"],"feedback":{"explanation":"Port 443 is HTTPS."}}', 'created_at' => $now - 400,
        ]);
        $this->insert('learning_tutor_miscon', [
            'user_id' => self::USER, 'concept_key' => 'https_port', 'concept_hash' => sha1('https_port'), 'question_id' => $this->questionId,
            'option_position' => 2, 'source' => 'option_feedback', 'note' => 'HTTPS is 443, not 445', 'seen_count' => 1,
            'first_seen' => $now - 400, 'last_seen' => $now - 400, 'correct_streak' => 1,
        ]);
    }

    protected function tearDown(): void {
        $this->cleanUp();
    }

    public function testWithoutAnExamTheTutorSectionsCarryTheirSolutions(): void {
        $export = Server::get(DataExportService::class)->exportForUser(self::USER);

        $this->assertCount(1, $export['tutor_sessions'], 'the join on the sessions export runs on this engine');
        $this->assertSame(1, $export['tutor_sessions'][0]['cards_first_try']);
        $this->assertCount(1, $export['tutor_events'], 'the join on the events export runs on this engine');
        $this->assertSame(['B'], $export['tutor_events'][0]['result']['correct_keys']);
        $this->assertSame([5], $export['tutor_events'][0]['payload']['chosen_ids']);
        $this->assertCount(1, $export['tutor_misconceptions'], 'the join on the misconceptions export runs on this engine');
        $this->assertSame('HTTPS is 443, not 445', $export['tutor_misconceptions'][0]['note']);
    }

    public function testARunningExamOnThePoolWithholdsTheSolutionsButKeepsTheRows(): void {
        $this->insert('learning_sessions', [
            'pool_id' => $this->poolId, 'user_id' => self::USER, 'mode' => 'exam',
            'started_at' => time(), 'total_questions' => 1, 'correct_answers' => 0,
        ]);

        $export = Server::get(DataExportService::class)->exportForUser(self::USER);

        $this->assertCount(1, $export['tutor_sessions']);
        $this->assertNull($export['tutor_sessions'][0]['cards_first_try']);
        $this->assertNull($export['tutor_sessions'][0]['recent_json']);
        $this->assertCount(1, $export['tutor_events']);
        $this->assertNull($export['tutor_events'][0]['result']);
        $this->assertSame(['confidence' => 'sure'], $export['tutor_events'][0]['payload']);
        $this->assertCount(1, $export['tutor_misconceptions']);
        $this->assertNull($export['tutor_misconceptions'][0]['note']);
        $this->assertSame('https_port', $export['tutor_misconceptions'][0]['concept_key']);
        $this->assertStringNotContainsString('443', (string)json_encode([$export['tutor_events'], $export['tutor_misconceptions']]));
    }

    private function insert(string $table, array $values): int {
        $qb = $this->db->getQueryBuilder();
        $params = [];
        foreach ($values as $column => $value) {
            $type = is_bool($value) ? IQueryBuilder::PARAM_BOOL : (is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR);
            $params[$column] = $qb->createNamedParameter($value, $type);
        }
        $qb->insert($table)->values($params)->executeStatement();
        return $qb->getLastInsertId();
    }

    private function cleanUp(): void {
        foreach (['learning_tutor_events', 'learning_tutor_sessions', 'learning_tutor_miscon', 'learning_sessions'] as $table) {
            $qb = $this->db->getQueryBuilder();
            $qb->delete($table)->where($qb->expr()->eq('user_id', $qb->createNamedParameter(self::USER)))->executeStatement();
        }
        $pools = $this->db->getQueryBuilder();
        $pools->select('id')->from('learning_pools')->where($pools->expr()->eq('name', $pools->createNamedParameter(self::MARK)));
        $poolIds = array_map('intval', $pools->executeQuery()->fetchAll(\PDO::FETCH_COLUMN));
        if ($poolIds !== []) {
            foreach (['learning_questions' => 'pool_id', 'learning_pools' => 'id'] as $table => $column) {
                $qb = $this->db->getQueryBuilder();
                $qb->delete($table)->where($qb->expr()->in($column, $qb->createNamedParameter($poolIds, IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
            }
        }
    }
}
