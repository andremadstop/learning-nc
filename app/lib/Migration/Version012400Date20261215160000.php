<?php
declare(strict_types=1);

namespace OCA\Learning\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Course type "notice": an open and a confirmation name the version of the document they were
 * for (learning_notice_versions.version_no). Judging a notice confirmation by time
 * (confirm_after) and by the file's version token was ambiguous: a confirmation in the second of
 * a new version, the same bytes under a new token on a storage without checksums, a file swapped
 * in Files and back. The number of the version whose evidence copy was served decides instead.
 *
 *   - learning_doc_opens.notice_version_no: the version the download served
 *   - learning_doc_confirms.notice_version_no: the version of the open the confirmation was given on
 *
 * Only notice courses write or read them; rows of regular courses keep NULL. Notices are not
 * released yet, so there is nothing to carry over. Same rules as Version012300: changeSchema()
 * only, string literals only (no app class is read), hasColumn() guards, both nullable.
 */
class Version012400Date20261215160000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $changed = false;

        foreach (['learning_doc_opens', 'learning_doc_confirms'] as $tableName) {
            if (!$schema->hasTable($tableName)) {
                continue;
            }
            $table = $schema->getTable($tableName);
            if (!$table->hasColumn('notice_version_no')) {
                $table->addColumn('notice_version_no', Types::INTEGER, ['notnull' => false]);
                $changed = true;
            }
        }

        return $changed ? $schema : null;
    }
}
