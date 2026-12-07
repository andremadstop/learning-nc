<?php
declare(strict_types=1);

namespace OCA\Learning\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Knowledge folders for the voice tutor (S19 follow-up).
 *
 *  - learning_knowledge_folders: a Nextcloud folder a course lead assigned to the tutor. Chunks of
 *    its files live in learning_rag_chunks, tagged with knowledge_folder_id.
 *  - learning_rag_chunks.knowledge_folder_id: which folder a chunk came from (NULL for every other source).
 *
 * changeSchema() only: a fresh install runs nothing else, and the literals stay inline so the step
 * does not depend on classes of a later version.
 */
class Version011900Date20261207100000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $changed = false;

        if (!$schema->hasTable('learning_knowledge_folders')) {
            $table = $schema->createTable('learning_knowledge_folders');
            $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $table->addColumn('course_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
            $table->addColumn('owner_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
            $table->addColumn('file_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
            $table->addColumn('folder_name', Types::STRING, ['notnull' => true, 'length' => 255]);
            $table->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'queued']);
            $table->addColumn('error_code', Types::STRING, ['notnull' => false, 'length' => 32, 'default' => null]);
            $table->addColumn('chunk_count', Types::INTEGER, ['notnull' => true, 'default' => 0]);
            $table->addColumn('file_count', Types::INTEGER, ['notnull' => true, 'default' => 0]);
            $table->addColumn('skipped_count', Types::INTEGER, ['notnull' => true, 'default' => 0]);
            $table->addColumn('fingerprint', Types::STRING, ['notnull' => false, 'length' => 64, 'default' => null]);
            $table->addColumn('last_indexed_at', Types::BIGINT, ['notnull' => false, 'default' => null]);
            $table->addColumn('last_checked_at', Types::BIGINT, ['notnull' => false, 'default' => null]);
            $table->addColumn('claimed_at', Types::BIGINT, ['notnull' => false, 'default' => null]);
            $table->addColumn('requested_at', Types::BIGINT, ['notnull' => false, 'default' => null]);
            $table->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
            $table->addColumn('updated_at', Types::BIGINT, ['notnull' => true]);
            $table->setPrimaryKey(['id']);
            $table->addUniqueIndex(['course_id', 'file_id'], 'lrn_kfolder_course_file_uq');
            $table->addIndex(['status'], 'lrn_kfolder_status_idx');
            $table->addIndex(['owner_uid'], 'lrn_kfolder_owner_idx');
            $changed = true;
        }

        if ($schema->hasTable('learning_rag_chunks')) {
            $chunks = $schema->getTable('learning_rag_chunks');
            if (!$chunks->hasColumn('knowledge_folder_id')) {
                $chunks->addColumn('knowledge_folder_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true, 'default' => null]);
                $changed = true;
            }
            if (!$chunks->hasIndex('lrn_ragchunk_kfolder_idx')) {
                $chunks->addIndex(['knowledge_folder_id'], 'lrn_ragchunk_kfolder_idx');
                $changed = true;
            }
        }

        return $changed ? $schema : null;
    }
}
