<?php
declare(strict_types=1);

namespace OCA\Learning\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\ICacheFactory;
use OCP\IDBConnection;

/**
 * Review hints for course leads (S20): a wrong option that at least half of a question's answers
 * chose, and the concepts learners keep showing. Computed from existing data, no new counters.
 *
 * Source: learning_user_answers (training and exam), single-choice only. Multi-choice answer_ids is
 * TEXT JSON whose operators differ between PostgreSQL and MariaDB. Tutor and Leitner answers never
 * reach that table, so a course that learns only with the tutor gets no hint (acceptable: with no
 * data, show nothing). Scope: the course's students only, the rule of CourseService's figures.
 *
 * Output is aggregates above fixed group thresholds. No user id, no per-learner row, no note.
 */
class QuestionHintService {
    public const MIN_ANSWERS = 20;
    public const MIN_SHARE = 50;
    public const MIN_GROUP = 5;
    public const CACHE_TTL = 600;
    /** Bucket sizes of the emitted figures: one student joining or leaving must not show in them. */
    private const ANSWERS_BUCKET = 10;
    private const SHARE_BUCKET = 10;
    /** Not in the contract: a cap so a course lead sees the worst 20 questions, not a wall. */
    private const MAX_HINTS = 20;
    private const CHUNK = 999;

    public function __construct(
        private IDBConnection $db,
        private CourseService $courses,
        private QuestionTagService $tags,
        private ICacheFactory $cacheFactory,
    ) {
    }

    /**
     * @return array<string, mixed> {hints: list of aggregates, thresholds: min_answers, min_share, min_group}
     * @throws ForbiddenException not an instructor of this course
     * @throws \OCP\AppFramework\Db\DoesNotExistException unknown course
     */
    public function forCourse(int $courseId, string $userId): array {
        $this->courses->assertInstructorOfCourse($courseId, $userId);
        $cache = $this->cacheFactory->createDistributed('learning');
        $key = 'qhints_' . $courseId;
        $cached = $cache->get($key);
        if (is_string($cached)) {
            $data = json_decode($cached, true);
            if (is_array($data) && isset($data['hints'])) {
                return $data;
            }
        }
        $data = [
            'hints' => $this->compute($courseId),
            'thresholds' => ['min_answers' => self::MIN_ANSWERS, 'min_share' => self::MIN_SHARE, 'min_group' => self::MIN_GROUP],
        ];
        $cache->set($key, json_encode($data, JSON_THROW_ON_ERROR), self::CACHE_TTL);
        return $data;
    }

    /** @return list<array<string, mixed>> */
    private function compute(int $courseId): array {
        // Step 1: questions with enough answers from enough learners.
        $qb = $this->db->getQueryBuilder();
        $qb->select('ua.question_id')
            ->selectAlias($qb->createFunction('COUNT(ua.id)'), 'answers')
            ->selectAlias($qb->createFunction('COUNT(DISTINCT s.user_id)'), 'learners')
            ->from('learning_user_answers', 'ua');
        $this->scope($qb, $courseId);
        $qb->andWhere($qb->expr()->isNotNull('ua.answer_id'))
            ->groupBy('ua.question_id')
            ->having($qb->createFunction('COUNT(ua.id) >= ' . self::MIN_ANSWERS . ' AND COUNT(DISTINCT s.user_id) >= ' . (self::MIN_GROUP + 1)));
        $answers = [];
        $learners = [];
        foreach ($this->rows($qb) as $row) {
            $answers[(int)$row['question_id']] = (int)$row['answers'];
            $learners[(int)$row['question_id']] = (int)$row['learners'];
        }
        if ($answers === []) {
            return [];
        }

        // Step 2: the most chosen WRONG option of each candidate, by the current answer key.
        $top = [];
        foreach (array_chunk(array_keys($answers), self::CHUNK) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('ua.question_id', 'ua.answer_id')
                ->selectAlias($qb->createFunction('COUNT(ua.id)'), 'picks')
                ->selectAlias($qb->createFunction('COUNT(DISTINCT s.user_id)'), 'pickers')
                ->from('learning_user_answers', 'ua');
            $this->scope($qb, $courseId);
            $qb->innerJoin('ua', 'learning_answers', 'a', $qb->expr()->andX(
                $qb->expr()->eq('a.id', 'ua.answer_id'),
                $qb->expr()->eq('a.question_id', 'ua.question_id')
            ))
                ->andWhere($qb->expr()->in('ua.question_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                ->andWhere($qb->expr()->isNotNull('ua.answer_id'))
                ->andWhere($qb->expr()->eq('a.is_correct', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)))
                ->groupBy('ua.question_id', 'ua.answer_id')
                ->having($qb->createFunction('COUNT(DISTINCT s.user_id) >= ' . self::MIN_GROUP));
            foreach ($this->rows($qb) as $row) {
                $qid = (int)$row['question_id'];
                $picks = (int)$row['picks'];
                $aid = (int)$row['answer_id'];
                if ((int)$row['pickers'] >= ($learners[$qid] ?? 0)) {
                    continue; // every learner chose it: the hint would say something about each one
                }
                if (!isset($top[$qid]) || $picks > $top[$qid]['picks'] || ($picks === $top[$qid]['picks'] && $aid < $top[$qid]['answer_id'])) {
                    $top[$qid] = ['answer_id' => $aid, 'picks' => $picks];
                }
            }
        }
        $flagged = [];
        foreach ($top as $qid => $t) {
            if ($t['picks'] * 100 >= $answers[$qid] * self::MIN_SHARE) {
                $flagged[$qid] = $t + ['answers' => $answers[$qid]];
            }
        }
        if ($flagged === []) {
            return [];
        }
        uasort($flagged, static fn(array $a, array $b): int => ($b['picks'] / $b['answers']) <=> ($a['picks'] / $a['answers']));
        $flagged = array_slice($flagged, 0, self::MAX_HINTS, true);

        $texts = $this->texts(array_keys($flagged), array_column($flagged, 'answer_id'));
        $concepts = $this->concepts($courseId, array_keys($flagged));
        $hints = [];
        foreach ($flagged as $qid => $t) {
            if (!isset($texts['q'][$qid], $texts['a'][$t['answer_id']])) {
                continue;
            }
            $hints[] = [
                'question_id' => $qid,
                'pool_id' => $texts['q'][$qid]['pool_id'],
                'question_text' => CourseService::shortQuestionText($texts['q'][$qid]['text'], 120),
                'option_text' => CourseService::shortQuestionText($texts['a'][$t['answer_id']], 80),
                'option_share' => intdiv((int)floor($t['picks'] * 100 / $t['answers']), self::SHARE_BUCKET) * self::SHARE_BUCKET,
                'answers' => intdiv($t['answers'], self::ANSWERS_BUCKET) * self::ANSWERS_BUCKET,
                'concepts' => $concepts[$qid] ?? [],
            ];
        }
        return $hints;
    }

    /**
     * Course pools, the course's students only (instructors and other courses' learners do not count).
     *
     * @param IQueryBuilder $qb
     */
    private function scope($qb, int $courseId): void {
        $course = $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT);
        $qb->innerJoin('ua', 'learning_questions', 'q', $qb->expr()->eq('q.id', 'ua.question_id'))
            ->innerJoin('q', 'learning_course_pools', 'cp', $qb->expr()->andX(
                $qb->expr()->eq('cp.pool_id', 'q.pool_id'),
                $qb->expr()->eq('cp.course_id', $course)
            ))
            ->innerJoin('ua', 'learning_sessions', 's', $qb->expr()->eq('s.id', 'ua.session_id'))
            ->innerJoin('s', 'learning_course_members', 'cm', $qb->expr()->andX(
                $qb->expr()->eq('cm.user_id', 's.user_id'),
                $qb->expr()->eq('cm.course_id', $course),
                $qb->expr()->eq('cm.role', $qb->createNamedParameter('student'))
            ))
            ->where($qb->expr()->eq('q.question_type', $qb->createNamedParameter('single')));
    }

    /**
     * Step 3: concepts at least MIN_GROUP distinct learners were observed on, per flagged question.
     * Only keys that are tags of the question; never the free-text note.
     *
     * @param list<int> $questionIds
     * @return array<int, list<string>>
     */
    private function concepts(int $courseId, array $questionIds): array {
        $found = [];
        foreach (array_chunk($questionIds, self::CHUNK) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('m.question_id', 'm.concept_key')
                ->selectAlias($qb->createFunction('COUNT(DISTINCT m.user_id)'), 'learners')
                ->from('learning_tutor_miscon', 'm')
                ->innerJoin('m', 'learning_course_members', 'cm', $qb->expr()->andX(
                    $qb->expr()->eq('cm.user_id', 'm.user_id'),
                    $qb->expr()->eq('cm.course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)),
                    $qb->expr()->eq('cm.role', $qb->createNamedParameter('student'))
                ))
                ->where($qb->expr()->in('m.question_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                // Observations of THIS course only, and only the open ones: a pool shared with another
                // course, or a misconception the learner has since resolved, must not feed this lead's hint.
                ->andWhere($qb->expr()->eq('m.course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
                ->andWhere($qb->expr()->isNull('m.resolved_at'))
                ->groupBy('m.question_id', 'm.concept_key')
                ->having($qb->createFunction('COUNT(DISTINCT m.user_id) >= ' . self::MIN_GROUP));
            foreach ($this->rows($qb) as $row) {
                $found[(int)$row['question_id']][(string)$row['concept_key']] = (int)$row['learners'];
            }
        }
        $out = [];
        if ($found === []) {
            return $out;
        }
        $tagged = $this->tags->tagsForQuestions(array_keys($found));
        foreach ($found as $qid => $byConcept) {
            $valid = array_merge([$tagged[$qid]['objective'] ?? null], $tagged[$qid]['concepts'] ?? []);
            $byConcept = array_filter($byConcept, static fn($n, $key): bool => in_array((string)$key, $valid, true), ARRAY_FILTER_USE_BOTH);
            arsort($byConcept);
            $keys = array_slice(array_map('strval', array_keys($byConcept)), 0, 3);
            if ($keys !== []) {
                $out[$qid] = $keys;
            }
        }
        return $out;
    }

    /**
     * @param list<int> $questionIds
     * @param list<int> $answerIds
     * @return array{q: array<int, array{pool_id: int, text: string}>, a: array<int, string>}
     */
    private function texts(array $questionIds, array $answerIds): array {
        $out = ['q' => [], 'a' => []];
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'pool_id', 'text')->from('learning_questions')
            ->where($qb->expr()->in('id', $qb->createNamedParameter($questionIds, IQueryBuilder::PARAM_INT_ARRAY)));
        foreach ($this->rows($qb) as $row) {
            $out['q'][(int)$row['id']] = ['pool_id' => (int)$row['pool_id'], 'text' => (string)$row['text']];
        }
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'text')->from('learning_answers')
            ->where($qb->expr()->in('id', $qb->createNamedParameter($answerIds, IQueryBuilder::PARAM_INT_ARRAY)));
        foreach ($this->rows($qb) as $row) {
            $out['a'][(int)$row['id']] = (string)$row['text'];
        }
        return $out;
    }

    /**
     * @param IQueryBuilder $qb
     * @return list<array<string, mixed>>
     */
    private function rows($qb): array {
        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();
        return $rows;
    }
}
