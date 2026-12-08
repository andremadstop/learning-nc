<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Support;

use OCA\Learning\Db\TutorMisconception;
use OCA\Learning\Db\TutorMisconceptionMapper;

/** learning_tutor_miscon in memory: only what the learner profile calls. */
final class InMemoryTutorMisconceptionMapper extends TutorMisconceptionMapper {
    /** @var array<int, TutorMisconception> */
    public array $rows = [];
    private int $nextId = 1;
    /** @var list<array{string, ?string, ?int}> scrubCopies() calls: user, concept, row id */
    public array $scrubbed = [];

    public function __construct() {
    }

    public function add(string $userId, string $concept, int $questionId = 1): TutorMisconception {
        $m = new TutorMisconception();
        $m->setId($this->nextId++);
        $m->setUserId($userId);
        $m->setConceptKey($concept);
        $m->setConceptHash(sha1($concept));
        $m->setQuestionId($questionId);
        $m->setSource('model');
        $m->setNote('note ' . $concept);
        $m->setSeenCount(2);
        $m->setFirstSeen(1_000);
        $m->setLastSeen(2_000);
        $m->setCorrectStreak(0);
        $this->rows[$m->getId()] = $m;
        return $m;
    }

    public function findByUser(string $userId): array {
        return array_values(array_filter($this->rows, static fn(TutorMisconception $m): bool => $m->getUserId() === $userId));
    }

    public function findOwned(string $userId, int $id): ?TutorMisconception {
        $m = $this->rows[$id] ?? null;
        return $m !== null && $m->getUserId() === $userId ? $m : null;
    }

    public function delete($entity) {
        unset($this->rows[$entity->getId()]);
        return $entity;
    }

    public function scrubCopies(string $userId, ?string $concept = null, ?int $id = null): void {
        $this->scrubbed[] = [$userId, $concept, $id];
    }

    public function deleteByUser(string $userId): int {
        $n = 0;
        foreach ($this->rows as $id => $m) {
            if ($m->getUserId() === $userId) {
                unset($this->rows[$id]);
                $n++;
            }
        }
        return $n;
    }
}
