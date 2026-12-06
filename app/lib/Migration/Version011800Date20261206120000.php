<?php
declare(strict_types=1);

namespace OCA\Learning\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * AI Tutor & Question Tags (Step S4).
 *
 * Tables:
 *  - learning_tutor_sessions: state and telemetry for AI tutor learning sessions
 *  - learning_tutor_events: append-only log of session turns, card checks, hints and tools
 *  - learning_tutor_miscon: tracked misconceptions per learner, question and concept
 *  - learning_question_tags: examination objectives and concepts per question
 */
class Version011800Date20261206120000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $changed = false;

        if (!$schema->hasTable('learning_tutor_sessions')) {
            $table = $schema->createTable('learning_tutor_sessions');
            $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
            $table->addColumn('course_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true, 'default' => null]);
            $table->addColumn('pool_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true, 'default' => null]);
            $table->addColumn('mode', Types::STRING, ['notnull' => true, 'length' => 16]);
            $table->addColumn('focus_key', Types::STRING, ['notnull' => false, 'length' => 64, 'default' => null]);
            $table->addColumn('channel', Types::STRING, ['notnull' => true, 'length' => 16]);
            $table->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16]);
            $table->addColumn('phase', Types::STRING, ['notnull' => true, 'length' => 20]);
            $table->addColumn('current_question_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true, 'default' => null]);
            $table->addColumn('current_item_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true, 'default' => null]);
            $table->addColumn('current_format', Types::STRING, ['notnull' => false, 'length' => 16, 'default' => null]);
            $table->addColumn('option_order', Types::STRING, ['notnull' => false, 'length' => 255, 'default' => null]);
            $table->addColumn('item_issued_at', Types::BIGINT, ['notnull' => false, 'unsigned' => true, 'default' => null]);
            $table->addColumn('attempts_on_item', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
            $table->addColumn('hints_used', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
            $table->addColumn('confidence', Types::STRING, ['notnull' => false, 'length' => 8, 'default' => null]);
            $table->addColumn('last_check_json', Types::TEXT, ['notnull' => false, 'default' => null]);
            $table->addColumn('cards_done', Types::INTEGER, ['notnull' => true, 'default' => 0]);
            $table->addColumn('cards_first_try', Types::INTEGER, ['notnull' => true, 'default' => 0]);
            $table->addColumn('sure_total', Types::INTEGER, ['notnull' => true, 'default' => 0]);
            $table->addColumn('sure_correct', Types::INTEGER, ['notnull' => true, 'default' => 0]);
            $table->addColumn('new_in_session', Types::INTEGER, ['notnull' => true, 'default' => 0]);
            $table->addColumn('recent_json', Types::STRING, ['notnull' => true, 'length' => 1000, 'default' => '[]']);
            $table->addColumn('consent_epoch', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $table->addColumn('goal_json', Types::TEXT, ['notnull' => false, 'default' => null]);
            $table->addColumn('summary_json', Types::TEXT, ['notnull' => false, 'default' => null]);
            $table->addColumn('locked_reason', Types::STRING, ['notnull' => false, 'length' => 32, 'default' => null]);
            $table->addColumn('started_at', Types::BIGINT, ['notnull' => true]);
            $table->addColumn('last_activity_at', Types::BIGINT, ['notnull' => true]);
            $table->addColumn('ended_at', Types::BIGINT, ['notnull' => false, 'default' => null]);
            $table->setPrimaryKey(['id']);
            $table->addIndex(['user_id', 'status'], 'lrn_tses_user_status');
            $table->addIndex(['course_id'], 'lrn_tses_course');
            $changed = true;
        }

        if (!$schema->hasTable('learning_tutor_events')) {
            $table = $schema->createTable('learning_tutor_events');
            $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $table->addColumn('session_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
            $table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
            $table->addColumn('seq', Types::INTEGER, ['notnull' => true]);
            $table->addColumn('type', Types::STRING, ['notnull' => true, 'length' => 24]);
            $table->addColumn('question_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true, 'default' => null]);
            $table->addColumn('call_id', Types::STRING, ['notnull' => false, 'length' => 64, 'default' => null]);
            $table->addColumn('payload_json', Types::STRING, ['notnull' => false, 'length' => 2000, 'default' => null]);
            $table->addColumn('result_json', Types::TEXT, ['notnull' => false, 'default' => null]);
            $table->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['session_id', 'seq'], 'lrn_tevt_sess_seq');
            $table->addUniqueIndex(['session_id', 'call_id'], 'lrn_tevt_sess_call');
            $table->addIndex(['user_id'], 'lrn_tevt_user');
            $changed = true;
        }

        if (!$schema->hasTable('learning_tutor_miscon')) {
            $table = $schema->createTable('learning_tutor_miscon');
            $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
            $table->addColumn('course_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true, 'default' => null]);
            $table->addColumn('concept_key', Types::STRING, ['notnull' => true, 'length' => 64]);
            $table->addColumn('concept_hash', Types::STRING, ['notnull' => true, 'length' => 40]);
            $table->addColumn('question_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
            $table->addColumn('option_position', Types::SMALLINT, ['notnull' => false, 'default' => null]);
            $table->addColumn('source', Types::STRING, ['notnull' => true, 'length' => 16]);
            $table->addColumn('note', Types::STRING, ['notnull' => false, 'length' => 200, 'default' => null]);
            $table->addColumn('seen_count', Types::INTEGER, ['notnull' => true, 'default' => 1]);
            $table->addColumn('first_seen', Types::BIGINT, ['notnull' => true]);
            $table->addColumn('last_seen', Types::BIGINT, ['notnull' => true]);
            $table->addColumn('resolved_at', Types::BIGINT, ['notnull' => false, 'default' => null]);
            $table->addColumn('correct_streak', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['user_id', 'question_id', 'concept_hash'], 'lrn_tmis_u_q_c');
            $table->addIndex(['user_id', 'concept_key'], 'lrn_tmis_user_con');
            $changed = true;
        }

        if (!$schema->hasTable('learning_question_tags')) {
            $table = $schema->createTable('learning_question_tags');
            $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $table->addColumn('question_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
            $table->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 16]);
            $table->addColumn('tag_key', Types::STRING, ['notnull' => true, 'length' => 64]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['question_id', 'kind', 'tag_key'], 'lrn_qtag_q_k_key');
            $table->addIndex(['tag_key'], 'lrn_qtag_key');
            $changed = true;
        }

        return $changed ? $schema : null;
    }
}
