<?php
declare(strict_types=1);

namespace OCA\Learning\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Course type "notice", the group sync and the check of the documents in Files need two columns
 * the first notice step (Version012200) did not have:
 *
 *   - learning_notice_groups.unlink_requested_at: an unlink that has to wait. The reason
 *     'group_unlinked' exists only while the link does; when another linked group does not answer
 *     or is too large nobody can leave, so the link stays, marked, and the first run that can close
 *     people removes it and gives them that reason.
 *   - learning_course_documents.notice_seen_version: a sha256 over the latest version's content
 *     hash and the file version a notice document was last seen with while its bytes equalled
 *     that version. The versions are insert only, so this is kept on the document; the sync job
 *     then skips such a file without reading it again.
 *
 * Same rules as Version012200: changeSchema() only, string literals only (no app class is read),
 * hasColumn() guards so a second run changes nothing, times BIGINT epoch seconds, both nullable.
 */
class Version012300Date20261215120000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $changed = false;

        if ($schema->hasTable('learning_notice_groups')) {
            $table = $schema->getTable('learning_notice_groups');
            if (!$table->hasColumn('unlink_requested_at')) {
                $table->addColumn('unlink_requested_at', Types::BIGINT, ['notnull' => false]);
                $changed = true;
            }
        }

        if ($schema->hasTable('learning_course_documents')) {
            $table = $schema->getTable('learning_course_documents');
            if (!$table->hasColumn('notice_seen_version')) {
                $table->addColumn('notice_seen_version', Types::STRING, ['notnull' => false, 'length' => 64]);
                $changed = true;
            }
        }

        return $changed ? $schema : null;
    }
}
