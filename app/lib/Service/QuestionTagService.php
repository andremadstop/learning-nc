<?php
declare(strict_types=1);

namespace OCA\Learning\Service;

use OCA\Learning\Db\QuestionTag;
use OCA\Learning\Db\QuestionTagMapper;

/**
 * Service managing examination objectives and concepts per question (learning_question_tags).
 */
class QuestionTagService {
    public function __construct(
        private QuestionTagMapper $questionTagMapper,
    ) {
    }

    /**
     * Replace all tags for a question with the given tags.
     *
     * Accepts either a list of tag entries:
     *   [['kind' => 'objective', 'tag_key' => '...'], ['kind' => 'concept', 'tag_key' => '...']]
     * or a map:
     *   ['objective' => ?string, 'concepts' => list<string>]
     *
     * Normalizes keys, deduplicates, and limits to at most 1 objective and 12 concepts.
     * Deletes any previously stored tags for the question before inserting the new ones.
     *
     * @param int $questionId
     * @param array<mixed> $tags
     */
    public function replaceTags(int $questionId, array $tags): void {
        $this->questionTagMapper->deleteByQuestion($questionId);
        if ($tags === []) {
            return;
        }

        $normalized = [];
        $hasObjective = false;
        $conceptCount = 0;
        $seen = [];

        if (array_key_exists('objective', $tags) || array_key_exists('concepts', $tags)) {
            $parsedTags = PoolJsonFormat::tags($tags);
            foreach ($parsedTags as $t) {
                $normalized[] = $t;
            }
        } else {
            foreach ($tags as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $kind = isset($entry['kind']) && is_string($entry['kind']) ? strtolower(trim($entry['kind'])) : '';
                $rawKey = $entry['tag_key'] ?? $entry['key'] ?? null;
                $key = PoolJsonFormat::normalizeTagKey($rawKey);
                if ($key === null) {
                    continue;
                }
                if ($kind === 'objective') {
                    if (!$hasObjective && !isset($seen['obj:' . $key])) {
                        $hasObjective = true;
                        $seen['obj:' . $key] = true;
                        $normalized[] = ['kind' => 'objective', 'tag_key' => $key];
                    }
                } elseif ($kind === 'concept') {
                    if ($conceptCount < 12 && !isset($seen['con:' . $key])) {
                        $seen['con:' . $key] = true;
                        $normalized[] = ['kind' => 'concept', 'tag_key' => $key];
                        $conceptCount++;
                    }
                }
            }
        }

        foreach ($normalized as $t) {
            $entity = new QuestionTag();
            $entity->setQuestionId($questionId);
            $entity->setKind($t['kind']);
            $entity->setTagKey($t['tag_key']);
            $this->questionTagMapper->insert($entity);
        }
    }

    /**
     * Tags grouped by question id.
     *
     * @param list<int> $questionIds
     * @return array<int, array{objective: ?string, concepts: list<string>}>
     */
    public function tagsForQuestions(array $questionIds): array {
        if ($questionIds === []) {
            return [];
        }
        $result = [];
        foreach ($questionIds as $qid) {
            $result[(int)$qid] = [
                'objective' => null,
                'concepts' => [],
            ];
        }

        $entities = $this->questionTagMapper->findByQuestions($questionIds);
        foreach ($entities as $entity) {
            $qid = (int)$entity->getQuestionId();
            if (!isset($result[$qid])) {
                $result[$qid] = ['objective' => null, 'concepts' => []];
            }
            if ($entity->getKind() === 'objective') {
                if ($result[$qid]['objective'] === null) {
                    $result[$qid]['objective'] = $entity->getTagKey();
                }
            } elseif ($entity->getKind() === 'concept') {
                $result[$qid]['concepts'][] = $entity->getTagKey();
            }
        }

        return $result;
    }

    /**
     * Delete all tags for the given question IDs.
     *
     * @param list<int> $ids
     */
    public function deleteForQuestions(array $ids): void {
        if ($ids === []) {
            return;
        }
        $this->questionTagMapper->deleteByQuestions($ids);
    }
}
