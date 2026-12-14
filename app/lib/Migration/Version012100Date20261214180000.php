<?php
declare(strict_types=1);

namespace OCA\Learning\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * How much a learner sees after a graded exam of a course.
 *
 * learning_courses.exam_review — 'full' (every question with the correct answers, as before),
 *   'wrong' (which questions were wrong, without the correct answers) or 'score' (the score only).
 *   NULL = 'full', so every existing course keeps today's review. Practice exams are not affected.
 *   Read by TrainingService through ExamReviewLevel; the values are literals here on purpose,
 *   a migration must not load app classes (app:update runs it before the new code is in place).
 *
 * A nullable column without data to fill: changeSchema() alone covers fresh installs and upgrades.
 * Numbered after the voice-tutor migrations (011800–012000) so both branches merge in any order.
 */
class Version012100Date20261214180000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();

        if ($schema->hasTable('learning_courses')) {
            $table = $schema->getTable('learning_courses');
            if (!$table->hasColumn('exam_review')) {
                $table->addColumn('exam_review', Types::STRING, ['notnull' => false, 'default' => null, 'length' => 16]);
                return $schema;
            }
        }

        return null;
    }
}
