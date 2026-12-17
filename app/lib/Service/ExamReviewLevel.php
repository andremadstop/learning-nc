<?php
declare(strict_types=1);

namespace OCA\Learning\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * How much a learner sees after a graded exam (course setting learning_courses.exam_review).
 *
 * FULL   every answered question with the learner's and the correct answers (the default).
 * WRONG  which questions were right or wrong, without the correct answers.
 * SCORE  the score only, no questions.
 *
 * The level is enforced where the review is built (TrainingService::withExamReview()): the correct
 * answers of a level below FULL never leave the server. Practice exams keep their full review.
 */
final class ExamReviewLevel {
    public const FULL = 'full';
    public const WRONG = 'wrong';
    public const SCORE = 'score';

    public const ALL = [self::FULL, self::WRONG, self::SCORE];

    /** Any stored or requested value to a known level; unknown and NULL fall back to FULL. */
    public static function normalize(?string $value): string {
        return in_array($value, self::ALL, true) ? $value : self::FULL;
    }

    /** The stricter of two levels (SCORE > WRONG > FULL). */
    public static function stricter(string $a, string $b): string {
        $rank = [self::FULL => 0, self::WRONG => 1, self::SCORE => 2];
        return ($rank[self::normalize($a)] >= $rank[self::normalize($b)]) ? self::normalize($a) : self::normalize($b);
    }

    /**
     * The level of a graded exam: the setting of its course, or without one (course id 0) the
     * strictest level of every course that contains the pool; FULL when there is no course.
     * One place for TrainingService (review) and DataExportService (own-data export).
     */
    public static function ofGradedExam(IDBConnection $db, int $courseId, int $poolId): string {
        $qb = $db->getQueryBuilder();
        if ($courseId > 0) {
            $qb->select('c.exam_review')
               ->from('learning_courses', 'c')
               ->where($qb->expr()->eq('c.id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)));
        } else {
            $qb->select('c.exam_review')
               ->from('learning_course_pools', 'cp')
               ->innerJoin('cp', 'learning_courses', 'c', $qb->expr()->eq('cp.course_id', 'c.id'))
               ->where($qb->expr()->eq('cp.pool_id', $qb->createNamedParameter($poolId, IQueryBuilder::PARAM_INT)));
        }
        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();
        $level = self::FULL;
        foreach ($rows as $row) {
            $value = $row['exam_review'] ?? null;
            $level = self::stricter($level, is_string($value) ? $value : self::FULL);
        }
        return $level;
    }

    public static function isValid(?string $value): bool {
        return in_array($value, self::ALL, true);
    }

    /**
     * Reduces one review entry (TrainingService::getSessionReview()) to what the level allows.
     * WRONG keeps the question and whether it was right, plus the learner's own selection; every
     * field that tells or hints at the correct answer goes, the PBQ points included.
     *
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    public static function reduceEntry(array $entry, string $level): array {
        if ($level !== self::WRONG) {
            return $entry;
        }
        $reduced = [
            'questionId' => $entry['questionId'] ?? null,
            'questionText' => $entry['questionText'] ?? '',
            'scenario' => $entry['scenario'] ?? null,
            'questionType' => $entry['questionType'] ?? 'single',
            'is_correct' => (bool)($entry['is_correct'] ?? false),
            'user_answer_ids' => $entry['user_answer_ids'] ?? [],
            // The options without their correctness, so the learner sees what they picked. Only
            // choice questions have options: the one answer row of an open question IS its model
            // answer, and other types carry no rows the learner chose from.
            'answers' => in_array($entry['questionType'] ?? 'single', ['single', 'multi'], true)
                ? array_map(static fn(array $a): array => [
                    'id' => $a['id'] ?? null,
                    'text' => $a['text'] ?? '',
                    'was_selected' => (bool)($a['was_selected'] ?? false),
                ], is_array($entry['answers'] ?? null) ? $entry['answers'] : [])
                : [],
            'answers_withheld' => true,
        ];
        if (!empty($entry['is_pbq'])) {
            $reduced['is_pbq'] = true;
        }
        return $reduced;
    }
}
