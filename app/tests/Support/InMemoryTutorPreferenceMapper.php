<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Support;

use OCA\Learning\Db\TutorPreference;
use OCA\Learning\Db\TutorPreferenceMapper;

/**
 * learning_tutor_prefs in memory, with the unique index (user, course, key, value hash) and the
 * column lengths of the migration, so a test cannot store what the real table would refuse.
 */
final class InMemoryTutorPreferenceMapper extends TutorPreferenceMapper {
    /** @var array<int, TutorPreference> */
    public array $rows = [];
    private int $nextId = 1;

    public function __construct() {
    }

    private function check(TutorPreference $r): void {
        if (mb_strlen($r->getPrefKey()) > 16 || mb_strlen($r->getPrefValue()) > 120 || strlen($r->getValueHash()) > 40
            || strlen($r->getStatus()) > 12 || strlen($r->getSource()) > 8 || mb_strlen($r->getUserId()) > 64) {
            throw new \RuntimeException('Value exceeds the column of learning_tutor_prefs');
        }
    }

    public function findByUser(string $userId): array {
        $rows = array_values(array_filter($this->rows, static fn(TutorPreference $r): bool => $r->getUserId() === $userId));
        usort($rows, static fn(TutorPreference $a, TutorPreference $b): int => [$b->getUpdatedAt(), $b->getId()] <=> [$a->getUpdatedAt(), $a->getId()]);
        return $rows;
    }

    public function findOwned(string $userId, int $id): ?TutorPreference {
        $r = $this->rows[$id] ?? null;
        return $r !== null && $r->getUserId() === $userId ? $r : null;
    }

    public function findByScopeKey(string $userId, int $courseId, string $key): array {
        return array_values(array_filter($this->rows, static fn(TutorPreference $r): bool =>
            $r->getUserId() === $userId && $r->getCourseId() === $courseId && $r->getPrefKey() === $key));
    }

    public function findByValue(string $userId, int $courseId, string $key, string $hash): ?TutorPreference {
        foreach ($this->findByScopeKey($userId, $courseId, $key) as $r) {
            if ($r->getValueHash() === $hash) {
                return $r;
            }
        }
        return null;
    }

    public function findApplied(string $userId, ?int $courseId): array {
        $scopes = $courseId === null || $courseId === 0 ? [0] : [0, $courseId];
        return array_values(array_filter($this->rows, static fn(TutorPreference $r): bool =>
            $r->getUserId() === $userId && $r->getStatus() === 'applied' && in_array($r->getCourseId(), $scopes, true)));
    }

    public function countByUser(string $userId): int {
        return count($this->findByUser($userId));
    }

    public function findOldestSuggested(string $userId): ?TutorPreference {
        $rows = array_filter($this->findByUser($userId), static fn(TutorPreference $r): bool => $r->getStatus() === 'suggested');
        usort($rows, static fn(TutorPreference $a, TutorPreference $b): int => [$a->getUpdatedAt(), $a->getId()] <=> [$b->getUpdatedAt(), $b->getId()]);
        return $rows[0] ?? null;
    }

    public function create(TutorPreference $row): TutorPreference {
        $this->check($row);
        $existing = $this->findByValue($row->getUserId(), $row->getCourseId(), $row->getPrefKey(), $row->getValueHash());
        if ($existing !== null) {
            return $existing; // insertIgnoreConflict: the unique index keeps the first row
        }
        $row->setId($this->nextId++);
        $this->rows[$row->getId()] = $row;
        return $row;
    }

    public function save(TutorPreference $row): TutorPreference {
        $this->check($row);
        $this->rows[$row->getId()] = $row;
        return $row;
    }

    public function remove(TutorPreference $row): void {
        unset($this->rows[$row->getId()]);
    }

    public function deleteByUser(string $userId): int {
        $n = 0;
        foreach ($this->rows as $id => $r) {
            if ($r->getUserId() === $userId) {
                unset($this->rows[$id]);
                $n++;
            }
        }
        return $n;
    }
}
