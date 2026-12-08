<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Tutor;

use OCA\Learning\Db\TutorMisconceptionMapper;
use OCA\Learning\Db\TutorPreference;
use OCA\Learning\Db\TutorPreferenceMapper;
use OCA\Learning\Db\TutorSession;
use OCA\Learning\Service\CourseService;
use OCP\ICacheFactory;
use OCP\IDBConnection;

/**
 * Learner profile of the voice tutor (S20): teaching-form preferences, never mastery and never
 * traits. A preference the tutor notices is only a SUGGESTION. It applies after the learner
 * confirms it, or when it recurred in three distinct sessions within 90 days (and the key is not
 * goal_hint). A model note never overrides a value the learner set, and a rejection stays as a
 * tombstone so the same value is not proposed again.
 *
 * Nothing here returns a value or an evidence quote to the tool path: the tutor event log keeps
 * results for replay, and a copy there would survive "delete one" and "delete all".
 */
class LearnerProfileService {
    public const AUTO_APPLY_SESSIONS = 3;
    public const EVIDENCE_WINDOW = 90 * 86400;
    public const MAX_EVIDENCE = 3;
    public const MAX_ROWS = 40;
    public const MAX_NOTES_PER_SESSION = 5;

    public function __construct(
        private TutorPreferenceMapper $prefs,
        private TutorMisconceptionMapper $misconceptions,
        private CourseService $courses,
        private IDBConnection $db,
        private ?ICacheFactory $cacheFactory = null,
    ) {
    }

    /**
     * Tool path (dispatch, already inside its transaction). Course scope is always "all courses".
     *
     * @param array<\OCA\Learning\Db\TutorEvent> $history events of this session
     * @return array{noted: bool, key: string, status: string}
     */
    public function noteFromTutor(string $uid, TutorSession $s, string $key, string $value, string $evidence, array $history = []): array {
        $canonical = LearnerPreferencePolicy::normalize($key, $value);
        // One answer for every rejection: the filter must not become an oracle.
        if ($canonical === null || !LearnerPreferencePolicy::evidenceAllowed($evidence)) {
            throw new TutorDeniedException('invalid_args', 400);
        }
        $noted = count(array_filter($history, static fn($e): bool => $e->getType() === 'preference_noted'));
        if ($noted >= self::MAX_NOTES_PER_SESSION) {
            throw new TutorDeniedException('rate_limited', 429);
        }
        $now = time();
        $hash = LearnerPreferencePolicy::hash($canonical);
        $row = $this->prefs->findByValue($uid, 0, $key, $hash);
        if ($row !== null && $row->getStatus() === 'rejected') {
            return ['noted' => false, 'key' => $key, 'status' => 'declined_before'];
        }
        if ($row !== null && $row->getStatus() === 'applied') {
            return ['noted' => false, 'key' => $key, 'status' => 'already_applied'];
        }
        if ($row === null) {
            if ($this->prefs->countByUser($uid) >= self::MAX_ROWS) {
                $oldest = $this->prefs->findOldestSuggested($uid);
                if ($oldest === null) {
                    throw new TutorDeniedException('rate_limited', 429);
                }
                $this->prefs->remove($oldest);
            }
            $row = $this->prefs->create($this->newRow($uid, 0, $key, $canonical, $hash, 'suggested', 'tutor', $now));
        }
        $entries = $this->evidence($row);
        $entries = array_values(array_filter($entries, static fn(array $e): bool => $e['session'] !== $s->getId()));
        array_unshift($entries, ['session' => $s->getId(), 'text' => LearnerPreferencePolicy::evidenceText($evidence), 'at' => $now]);
        usort($entries, static fn(array $a, array $b): int => $b['at'] <=> $a['at']);
        $entries = array_slice($entries, 0, self::MAX_EVIDENCE);
        $recent = array_unique(array_column(array_filter($entries, static fn(array $e): bool => $e['at'] >= $now - self::EVIDENCE_WINDOW), 'session'));
        $row->setEvidenceJson(json_encode($entries, JSON_THROW_ON_ERROR));
        $row->setSessionCount(count($recent));
        $row->setUpdatedAt($now);
        if ($key !== 'goal_hint' && count($recent) >= self::AUTO_APPLY_SESSIONS && !$this->learnerHasApplied($uid, 0, $key)) {
            $this->applyReplacing($row, 'tutor', $now);
        }
        $this->prefs->save($row);
        return ['noted' => true, 'key' => $key, 'status' => $row->getStatus()];
    }

    /**
     * Applied values for the prompt: only 'applied' rows; a course row wins over the global one.
     *
     * @return array<string, string>
     */
    public function appliedFor(string $uid, ?int $courseId): array {
        $out = [];
        $scoped = [];
        foreach ($this->prefs->findApplied($uid, $courseId) as $row) {
            if ($row->getCourseId() !== 0) {
                $scoped[$row->getPrefKey()] = $row->getPrefValue();
            } else {
                $out[$row->getPrefKey()] = $row->getPrefValue();
            }
        }
        return $scoped + $out;
    }

    /** @return array<string, mixed> */
    public function profile(string $uid): array {
        $names = $this->courseNames($uid);
        $preferences = array_map(fn(TutorPreference $p): array => $this->present($p, $names), $this->prefs->findByUser($uid));
        $misconceptions = array_map(static fn($m): array => [
            'id' => $m->getId(), 'concept' => $m->getConceptKey(), 'seen_count' => $m->getSeenCount(),
            'last_seen' => $m->getLastSeen(), 'resolved_at' => $m->getResolvedAt(), 'note' => $m->getNote(),
        ], $this->misconceptions->findByUser($uid));
        return ['preferences' => $preferences, 'misconceptions' => $misconceptions, 'values' => LearnerPreferencePolicy::VALUES];
    }

    /** @return array<string, mixed> */
    public function setByLearner(string $uid, string $key, string $value, int $courseId = 0): array {
        if (!array_key_exists($key, LearnerPreferencePolicy::VALUES)) {
            throw new TutorDeniedException('invalid_key', 400);
        }
        $names = $this->courseNames($uid);
        if ($courseId !== 0 && !isset($names[$courseId])) {
            throw new TutorDeniedException('not_found', 404);
        }
        $canonical = LearnerPreferencePolicy::normalize($key, $value);
        if ($canonical === null) {
            throw new TutorDeniedException('value_not_allowed', 422);
        }
        $hash = LearnerPreferencePolicy::hash($canonical);
        $now = time();
        $this->db->beginTransaction();
        try {
            $target = null;
            foreach ($this->prefs->findByScopeKey($uid, $courseId, $key) as $row) {
                if ($row->getValueHash() === $hash) {
                    if ($row->getStatus() === 'rejected') {
                        $this->prefs->remove($row);
                    } else {
                        $target = $row;
                    }
                } elseif ($row->getStatus() !== 'rejected') {
                    $this->prefs->remove($row);
                }
            }
            if ($target === null) {
                $target = $this->prefs->create($this->newRow($uid, $courseId, $key, $canonical, $hash, 'applied', 'learner', $now));
            }
            $target->setStatus('applied');
            $target->setSource('learner');
            $target->setEvidenceJson(null);
            $target->setSessionCount(0);
            $target->setAppliedAt($now);
            $target->setUpdatedAt($now);
            $this->prefs->save($target);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->present($target, $names);
    }

    /** @return array<string, mixed> */
    public function confirm(string $uid, int $id): array {
        $row = $this->owned($uid, $id);
        if ($row->getStatus() !== 'suggested') {
            throw new TutorDeniedException('not_suggested', 409);
        }
        $now = time();
        $this->db->beginTransaction();
        try {
            $this->applyReplacing($row, 'learner', $now);
            $this->prefs->save($row);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->present($row, $this->courseNames($uid));
    }

    /** @return array<string, mixed> */
    public function reject(string $uid, int $id): array {
        $row = $this->owned($uid, $id);
        if (!($row->getStatus() === 'suggested' || ($row->getStatus() === 'applied' && $row->getSource() === 'tutor'))) {
            throw new TutorDeniedException('not_rejectable', 409);
        }
        $row->setStatus('rejected');
        $row->setEvidenceJson(null);
        $row->setSessionCount(0);
        $row->setAppliedAt(null);
        $row->setUpdatedAt(time());
        $this->prefs->save($row);
        return $this->present($row, $this->courseNames($uid));
    }

    /** Removes the row completely; deleting a tombstone means "may be suggested again". */
    public function delete(string $uid, int $id): void {
        $this->prefs->remove($this->owned($uid, $id));
    }

    public function deleteMisconception(string $uid, int $id): void {
        $row = $this->misconceptions->findOwned($uid, $id);
        if ($row === null) {
            throw new TutorDeniedException('not_found', 404);
        }
        $this->db->beginTransaction();
        try {
            $this->misconceptions->delete($row);
            $this->misconceptions->scrubCopies($uid, $row->getConceptKey(), $row->getId());
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        $this->forgetCourseHints([$row->getCourseId()]);
    }

    /**
     * Preferences (tombstones included) and observed misconceptions of this user, including the copies
     * of the concept keys in misconception events and in the goal of the sessions. The sessions and the
     * other events stay: they are learning history, covered by the data export and account deletion.
     *
     * @return array{preferences: int, misconceptions: int}
     */
    public function deleteAll(string $uid): array {
        $courseIds = array_map(static fn($m): ?int => $m->getCourseId(), $this->misconceptions->findByUser($uid));
        $this->db->beginTransaction();
        try {
            $result = ['preferences' => $this->prefs->deleteByUser($uid), 'misconceptions' => $this->misconceptions->deleteByUser($uid)];
            $this->misconceptions->scrubCopies($uid);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        $this->forgetCourseHints($courseIds);
        return $result;
    }

    /** The course lead's hints are cached for minutes: drop the entries this learner's rows fed. */
    private function forgetCourseHints(array $courseIds): void {
        if ($this->cacheFactory === null) {
            return;
        }
        $cache = $this->cacheFactory->createDistributed('learning');
        foreach (array_unique(array_filter($courseIds, static fn($id): bool => $id !== null)) as $courseId) {
            $cache->remove('qhints_' . $courseId);
        }
    }

    private function owned(string $uid, int $id): TutorPreference {
        $row = $this->prefs->findOwned($uid, $id);
        if ($row === null) {
            throw new TutorDeniedException('not_found', 404);
        }
        return $row;
    }

    private function newRow(string $uid, int $courseId, string $key, string $value, string $hash, string $status, string $source, int $now): TutorPreference {
        $row = new TutorPreference();
        $row->setUserId($uid);
        $row->setCourseId($courseId);
        $row->setPrefKey($key);
        $row->setPrefValue($value);
        $row->setValueHash($hash);
        $row->setStatus($status);
        $row->setSource($source);
        $row->setEvidenceJson(null);
        $row->setSessionCount(0);
        $row->setCreatedAt($now);
        $row->setUpdatedAt($now);
        $row->setAppliedAt($status === 'applied' ? $now : null);
        return $row;
    }

    /** Make $row the applied value of its scope and key; any other applied row of it goes. */
    private function applyReplacing(TutorPreference $row, string $source, int $now): void {
        foreach ($this->prefs->findByScopeKey($row->getUserId(), $row->getCourseId(), $row->getPrefKey()) as $other) {
            if ($other->getId() !== $row->getId() && $other->getStatus() === 'applied') {
                $this->prefs->remove($other);
            }
        }
        $row->setStatus('applied');
        $row->setSource($source);
        $row->setAppliedAt($now);
        $row->setUpdatedAt($now);
    }

    private function learnerHasApplied(string $uid, int $courseId, string $key): bool {
        foreach ($this->prefs->findByScopeKey($uid, $courseId, $key) as $row) {
            if ($row->getStatus() === 'applied' && $row->getSource() === 'learner') {
                return true;
            }
        }
        return false;
    }

    /** @return list<array{session: int, text: string, at: int}> */
    private function evidence(TutorPreference $row): array {
        $data = json_decode($row->getEvidenceJson() ?? '[]', true);
        $out = [];
        foreach (is_array($data) ? $data : [] as $e) {
            if (is_array($e) && is_int($e['session'] ?? null) && is_string($e['text'] ?? null) && is_int($e['at'] ?? null)) {
                $out[] = ['session' => $e['session'], 'text' => $e['text'], 'at' => $e['at']];
            }
        }
        return $out;
    }

    /** @return array<int, string> course id => title, own and enrolled */
    private function courseNames(string $uid): array {
        $names = [];
        $all = $this->courses->findAll($uid);
        foreach (array_merge($all['own'] ?? [], $all['enrolled'] ?? []) as $course) {
            $names[(int)$course['id']] = (string)($course['title'] ?? '');
        }
        return $names;
    }

    /**
     * @param array<int, string> $names
     * @return array<string, mixed>
     */
    private function present(TutorPreference $p, array $names): array {
        return [
            'id' => $p->getId(),
            'course_id' => $p->getCourseId(),
            'course_name' => $p->getCourseId() === 0 ? null : ($names[$p->getCourseId()] ?? null),
            'key' => $p->getPrefKey(),
            'value' => $p->getPrefValue(),
            'status' => $p->getStatus(),
            'source' => $p->getSource(),
            // The session id stays server-side.
            'evidence' => array_map(static fn(array $e): array => ['text' => $e['text'], 'at' => $e['at']], $this->evidence($p)),
            'session_count' => $p->getSessionCount(),
            'created_at' => $p->getCreatedAt(),
            'updated_at' => $p->getUpdatedAt(),
            'applied_at' => $p->getAppliedAt(),
        ];
    }
}
