<?php
declare(strict_types=1);

namespace OCA\Learning\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Course type "notice": documents to read and confirm, with a deadline per person and round.
 *
 * learning_courses.course_type: 'course' (every existing row, by the default) or 'notice'. Set
 * once when the course is created, never changed afterwards.
 *
 * Six new tables (two columns followed in Version012300: a waiting unlink, and the file version a
 * document was last seen with):
 *   - learning_notices           1:1 settings of a notice course (text, deadline, timezone snapshot)
 *   - learning_notice_versions   insert-only history of each document's published versions
 *   - learning_notice_groups     groups assigned to a notice (continuous membership)
 *   - learning_notice_assign     one ledger row per person and notice (assignment periods)
 *   - learning_notice_dues       frozen deadline per person, document, version and period
 *   - learning_notice_reminders  reminder outbox, one row per due and slot
 *
 * Rules kept here: changeSchema() only (no seeds, so a fresh install and an upgrade end in the
 * same state), string literals only (no app class is read: an update can run this step in a
 * process holding the previous version's classes), hasTable()/hasColumn() guards so a second
 * run changes nothing, every id and time BIGINT (epoch seconds, UTC), no NOT NULL boolean (the
 * one flag is nullable), index names at most 27 characters and new across the app.
 */
class Version012200Date20261215090000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $changed = false;

        if ($schema->hasTable('learning_courses')) {
            $table = $schema->getTable('learning_courses');
            if (!$table->hasColumn('course_type')) {
                $table->addColumn('course_type', Types::STRING, [
                    'notnull' => true,
                    'length' => 16,
                    'default' => 'course',
                ]);
                $changed = true;
            }
            if (!$table->hasIndex('learn_crs_type_idx')) {
                $table->addIndex(['course_type'], 'learn_crs_type_idx');
                $changed = true;
            }
        }

        if (!$schema->hasTable('learning_notices')) {
            $t = $schema->createTable('learning_notices');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('course_id', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('body_md', Types::TEXT, ['notnull' => false]);
            $t->addColumn('body_sha256', Types::STRING, ['notnull' => false, 'length' => 64]);
            $t->addColumn('deadline_days', Types::INTEGER, ['notnull' => true, 'default' => 10]);
            $t->addColumn('timezone', Types::STRING, ['notnull' => true, 'length' => 64, 'default' => 'UTC']);
            $t->addColumn('reminder_offsets', Types::STRING, ['notnull' => false, 'length' => 32]);
            $t->addColumn('published_at', Types::BIGINT, ['notnull' => false]);
            $t->addColumn('published_by', Types::STRING, ['notnull' => false, 'length' => 64]);
            $t->addColumn('last_manual_remind_at', Types::BIGINT, ['notnull' => false]);
            $t->addColumn('sync_error', Types::STRING, ['notnull' => false, 'length' => 32]);
            $t->addColumn('sync_error_at', Types::BIGINT, ['notnull' => false]);
            $t->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('updated_at', Types::BIGINT, ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['course_id'], 'learn_ntc_course_uq');
            $changed = true;
        }

        if (!$schema->hasTable('learning_notice_versions')) {
            $t = $schema->createTable('learning_notice_versions');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('course_id', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('document_id', Types::BIGINT, ['notnull' => true]); // learning_course_documents.id
            $t->addColumn('version_no', Types::INTEGER, ['notnull' => true]);
            $t->addColumn('reason', Types::STRING, ['notnull' => true, 'length' => 16]);
            $t->addColumn('doc_version', Types::STRING, ['notnull' => false, 'length' => 64]);
            $t->addColumn('content_sha256', Types::STRING, ['notnull' => true, 'length' => 64]);
            $t->addColumn('file_size', Types::BIGINT, ['notnull' => false]);
            $t->addColumn('file_name', Types::STRING, ['notnull' => false, 'length' => 255]);
            $t->addColumn('blob_ref', Types::STRING, ['notnull' => false, 'length' => 80]);
            $t->addColumn('change_note', Types::TEXT, ['notnull' => false]);
            $t->addColumn('published_at', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('published_by', Types::STRING, ['notnull' => false, 'length' => 64]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['document_id', 'version_no'], 'learn_ntcv_doc_no_uq');
            $t->addIndex(['course_id'], 'learn_ntcv_course_idx');
            $changed = true;
        }

        if (!$schema->hasTable('learning_notice_groups')) {
            $t = $schema->createTable('learning_notice_groups');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('course_id', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('group_id', Types::STRING, ['notnull' => true, 'length' => 64]);
            $t->addColumn('linked_by', Types::STRING, ['notnull' => false, 'length' => 64]);
            $t->addColumn('linked_at', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('missing_since', Types::BIGINT, ['notnull' => false]);
            $t->addColumn('missing_runs', Types::INTEGER, ['notnull' => true, 'default' => 0]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['course_id', 'group_id'], 'learn_ntcg_crs_gid_uq');
            $t->addIndex(['group_id'], 'learn_ntcg_gid_idx');
            $changed = true;
        }

        if (!$schema->hasTable('learning_notice_assign')) {
            $t = $schema->createTable('learning_notice_assign');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('course_id', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
            $t->addColumn('direct', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
            $t->addColumn('display_name', Types::STRING, ['notnull' => false, 'length' => 255]);
            $t->addColumn('first_assigned_at', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('assigned_at', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('left_at', Types::BIGINT, ['notnull' => false]);
            $t->addColumn('left_reason', Types::STRING, ['notnull' => false, 'length' => 16]);
            $t->addColumn('detected_by', Types::STRING, ['notnull' => false, 'length' => 8]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['course_id', 'user_id'], 'learn_ntca_crs_usr_uq');
            $t->addIndex(['user_id'], 'learn_ntca_user_idx');
            $changed = true;
        }

        if (!$schema->hasTable('learning_notice_dues')) {
            $t = $schema->createTable('learning_notice_dues');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('course_id', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
            $t->addColumn('document_id', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('version_no', Types::INTEGER, ['notnull' => true]);
            $t->addColumn('period_start', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('starts_at', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('due_at', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('deadline_days', Types::INTEGER, ['notnull' => true]);
            $t->addColumn('timezone', Types::STRING, ['notnull' => true, 'length' => 64, 'default' => 'UTC']);
            $t->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['course_id', 'user_id', 'document_id', 'version_no', 'period_start'], 'learn_ntcd_round_uq');
            $t->addIndex(['due_at'], 'learn_ntcd_due_idx');
            $t->addIndex(['course_id', 'user_id'], 'learn_ntcd_crs_usr_idx');
            $changed = true;
        }

        if (!$schema->hasTable('learning_notice_reminders')) {
            $t = $schema->createTable('learning_notice_reminders');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('due_id', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('course_id', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
            $t->addColumn('slot', Types::STRING, ['notnull' => true, 'length' => 24]);
            $t->addColumn('sent_at', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('delivered_at', Types::BIGINT, ['notnull' => false]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['due_id', 'slot'], 'learn_ntcr_due_slot_uq');
            $t->addIndex(['course_id'], 'learn_ntcr_course_idx');
            $changed = true;
        }

        return $changed ? $schema : null;
    }
}
