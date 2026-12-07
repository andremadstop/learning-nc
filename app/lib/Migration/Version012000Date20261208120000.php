<?php
declare(strict_types=1);

namespace OCA\Learning\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Learner profile of the voice tutor (S20).
 *
 *  - learning_tutor_prefs: teaching-form preferences of ONE learner (explain style, pace, brevity,
 *    register, goal hint). course_id 0 means "all courses" and is NOT NULL on purpose: PostgreSQL
 *    and MariaDB treat NULLs in a unique index as distinct. A row is a suggestion until the learner
 *    confirms it or it recurred in three sessions.
 *  - learning_q_style_stats: how often an explanation style was followed by a correct attempt on the
 *    same objective, per question. Anonymous by construction: no user, no timestamp, no text.
 *
 * changeSchema() only, literals inline, no app classes: a fresh install runs nothing else.
 */
class Version012000Date20261208120000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $changed = false;

        if (!$schema->hasTable('learning_tutor_prefs')) {
            $table = $schema->createTable('learning_tutor_prefs');
            $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
            $table->addColumn('course_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
            $table->addColumn('pref_key', Types::STRING, ['notnull' => true, 'length' => 16]);
            $table->addColumn('pref_value', Types::STRING, ['notnull' => true, 'length' => 120]);
            $table->addColumn('value_hash', Types::STRING, ['notnull' => true, 'length' => 40]);
            $table->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 12]);
            $table->addColumn('source', Types::STRING, ['notnull' => true, 'length' => 8]);
            $table->addColumn('evidence_json', Types::TEXT, ['notnull' => false, 'default' => null]);
            $table->addColumn('session_count', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
            $table->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
            $table->addColumn('updated_at', Types::BIGINT, ['notnull' => true]);
            $table->addColumn('applied_at', Types::BIGINT, ['notnull' => false, 'default' => null]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['user_id', 'course_id', 'pref_key', 'value_hash'], 'lrn_tpref_u_c_k_v');
            $table->addIndex(['user_id', 'status'], 'lrn_tpref_user_st');
            $changed = true;
        }

        if (!$schema->hasTable('learning_q_style_stats')) {
            $table = $schema->createTable('learning_q_style_stats');
            $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $table->addColumn('question_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
            $table->addColumn('style', Types::STRING, ['notnull' => true, 'length' => 16]);
            $table->addColumn('attempts', Types::INTEGER, ['notnull' => true, 'default' => 0]);
            $table->addColumn('hits', Types::INTEGER, ['notnull' => true, 'default' => 0]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['question_id', 'style'], 'lrn_qsty_q_s');
            $changed = true;
        }

        return $changed ? $schema : null;
    }
}
