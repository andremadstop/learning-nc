<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Tutor;

use OCA\Learning\Db\TutorEvent;
use OCA\Learning\Db\TutorEventMapper;
use OCA\Learning\Db\TutorSession;
use OCA\Learning\Db\TutorSessionMapper;
use OCA\Learning\Service\Llm\ConsentService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

class TutorSessionService {
    /** Rough pace used to turn the card target into a minutes estimate. */
    private const MINUTES_PER_CARD = 2;
    private const PHASES = ['idle', 'recall', 'awaiting_answer', 'open_input', 'needs_review', 'checked', 'summary'];
    private const SETTERS = [
        'current_question_id' => 'setCurrentQuestionId', 'current_item_id' => 'setCurrentItemId',
        'current_format' => 'setCurrentFormat', 'option_order' => 'setOptionOrder',
        'item_issued_at' => 'setItemIssuedAt', 'attempts_on_item' => 'setAttemptsOnItem',
        'hints_used' => 'setHintsUsed', 'confidence' => 'setConfidence',
        'last_check_json' => 'setLastCheckJson', 'cards_done' => 'setCardsDone',
        'cards_first_try' => 'setCardsFirstTry', 'sure_total' => 'setSureTotal',
        'sure_correct' => 'setSureCorrect', 'new_in_session' => 'setNewInSession',
        'recent_json' => 'setRecentJson',
    ];
    private const EVENT_KEYS = [
        'session_started' => ['mode', 'target_cards'], 'card_issued' => ['format', 'new', 'due', 'obj'],
        'recall_given' => ['len'],
        // Option IDs of an answer that still lacks its confidence; superseded by any later event.
        'answer_pending' => ['chosen_ids'],
        'answer_checked' => ['correct', 'rating', 'confidence', 'chosen_ids'],
        'self_assessed' => ['verdict', 'rating'], 'hint' => ['level', 'kind'],
        'misconception' => ['concept', 'source', 'resolved', 'count'], 'practice_only' => ['correct'],
        'tool_denied' => ['name', 'code'], 'locked' => ['reason'], 'turn' => ['move', 'source', 'tokens', 'style', 'style_src', 'obj'],
        'session_ended' => ['cards', 'first_try'],
        'material_ref' => ['ref', 'kind', 'src', 'id'], 'material_listed' => ['count'],
        'material_shown' => ['kind'], 'navigated' => ['view'],
        // Key and outcome only: neither the value nor the evidence is ever stored in the event log.
        'preference_noted' => ['key', 'status'],
    ];

    public function __construct(
        private IDBConnection $db,
        private TutorSessionMapper $sessions,
        private TutorEventMapper $events,
        private TutorScope $scope,
        private TutorMasteryService $mastery,
        private ConsentService $consent,
        private TutorGuard $guard,
    ) {
    }

    public function start(string $uid, ?int $courseId, ?int $poolId, string $mode, ?string $focus): TutorSession {
        if (!in_array($mode, ['walk', 'focus'], true) || ($mode === 'focus' && $focus === null)
            || ($focus !== null && (strlen($focus) > 64 || preg_match('/^(?:pool:)?[a-z0-9][a-z0-9.\-]{0,63}$/D', $focus) !== 1))) {
            throw new TutorDeniedException('invalid_args', 400);
        }
        $now = time();
        $s = new TutorSession();
        $s->setUserId($uid);
        $s->setCourseId($courseId);
        $s->setPoolId($poolId);
        $s->setMode($mode);
        $s->setFocusKey($focus);
        $s->setChannel('text');
        $s->setStatus('open');
        $s->setPhase('idle');
        $s->setStartedAt($now);
        $s->setLastActivityAt($now);
        $s->setConsentEpoch($this->consent->epoch($uid));
        foreach (['AttemptsOnItem', 'HintsUsed', 'CardsDone', 'CardsFirstTry', 'SureTotal', 'SureCorrect', 'NewInSession'] as $name) {
            $s->{'set' . $name}(0);
        }
        $s->setRecentJson('[]');
        // Resolve access first so a foreign course/pool has the same 404 as get().
        // All denials precede writes and mastery reads.
        $scope = $this->scope->resolve($uid, $courseId, $poolId);
        $this->guard->assert($uid, $s, true);
        $snapshot = $this->mastery->snapshot($uid, $scope['poolIds'], $scope['questionFilter']);
        if ($focus !== null && !array_key_exists($focus, $snapshot['mastery'])) {
            throw new TutorDeniedException('no_cards_for_topic', 404);
        }
        $weak = array_filter($snapshot['mastery'], static fn(array $m): bool => $m['known']);
        uasort($weak, static fn(array $a, array $b): int => $a['value'] <=> $b['value']);
        // Never promise more new cards than the selector may serve or the scope still holds.
        $target = min(15, $snapshot['due'] + min(CardSelector::MAX_NEW_PER_SESSION, $snapshot['new_available']));
        if ($target === 0) {
            // Nothing due and nothing new: the selector still serves seen cards, so offer a short practice round.
            $target = min(CardSelector::MAX_NEW_PER_SESSION, count($snapshot['objectives']));
        }
        $minutes = $target === 0 ? 0
            : max(5, min(30, (int)(ceil($target * self::MINUTES_PER_CARD / 5) * 5)));
        $goal = ['due' => $snapshot['due'], 'target_cards' => $target, 'minutes' => $minutes,
            'weak_objectives' => array_slice(array_keys($weak), 0, 2),
            'open_misconceptions' => array_slice(array_map(static fn(array $m): array =>
                ['concept' => $m['concept'], 'objective' => $m['objective']], $snapshot['misconceptions']), 0, 5),
            'mastery_before' => $snapshot['mastery'],
            'misconceptions_before' => array_column($snapshot['all_misconceptions'], 'id')];
        $s->setGoalJson(json_encode($goal, JSON_THROW_ON_ERROR));
        $this->db->beginTransaction();
        try {
            $qb = $this->db->getQueryBuilder();
            $qb->update('learning_tutor_sessions')
                ->set('status', $qb->createNamedParameter('closed'))->set('phase', $qb->createNamedParameter('summary'))
                ->set('ended_at', $qb->createNamedParameter($now))
                ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
                ->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('open')));
            $qb->executeStatement();
            $s = $this->sessions->insert($s);
            $this->insertEvent($s, 'session_started', null, null,
                json_encode(['mode' => $mode, 'target_cards' => $goal['target_cards']], JSON_THROW_ON_ERROR), null);
            $this->db->commit();
            return $s;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function get(string $uid, int $id): TutorSession {
        $s = $this->sessions->findById($id);
        if ($s === null || $s->getUserId() !== $uid) {
            throw new TutorDeniedException('not_found', 404);
        }
        return $s;
    }

    public function end(string $uid, int $id): array {
        $s = $this->get($uid, $id);
        $refused = false;
        try {
            $this->guard->assert($uid, $s, false);
        } catch (TutorDeniedException $e) {
            // A session whose consent predates a revocation, or whose course closed the tutor, is refused
            // for good: ending it must still work, otherwise the learner can never leave it.
            if (!in_array($e->error, ['consent_required', 'course_closed'], true)) {
                throw $e;
            }
            $refused = true;
        }
        $scope = null;
        if (!$refused) {
            try {
                $scope = $this->scope->resolve($uid, $s->getCourseId(), $s->getPoolId());
            } catch (TutorDeniedException) {
                // The scope itself is gone (pool now locked behind required pools, course left):
                // the session must still end, with the counter-only summary.
            }
        }
        // Only what the session itself counted: no mastery read for a scope that may be gone.
        $after = $scope === null
            ? ['objectives' => [], 'mastery' => [], 'all_misconceptions' => [], 'due_tomorrow' => null]
            : $this->mastery->snapshot($uid, $scope['poolIds'], $scope['questionFilter']);
        $goal = json_decode($s->getGoalJson() ?? '{}', true, 512, JSON_THROW_ON_ERROR);
        $touched = [];
        foreach ($this->events->findBySession($id) as $event) {
            $obj = $after['objectives'][$event->getQuestionId()] ?? null;
            if ($obj !== null && in_array($event->getType(), ['answer_checked', 'self_assessed', 'practice_only'], true)) {
                $touched[$obj] = ['before' => $goal['mastery_before'][$obj] ?? null, 'after' => $after['mastery'][$obj] ?? null];
            }
        }
        $new = 0;
        $resolved = 0;
        foreach ($after['all_misconceptions'] as $m) {
            $new += (int)!in_array($m['id'], $goal['misconceptions_before'] ?? [], true);
            $resolved += (int)($m['resolved_at'] !== null && $m['resolved_at'] >= $s->getStartedAt());
        }
        $summary = ['cards' => $s->getCardsDone(), 'first_try' => $s->getCardsFirstTry(),
            'calibration' => $s->getSureTotal() > 0 ? $s->getSureCorrect() / $s->getSureTotal() : null,
            'sure_correct' => $s->getSureCorrect(), 'sure_total' => $s->getSureTotal(),
            'new_misconceptions' => $new, 'resolved_misconceptions' => $resolved,
            'mastery' => $touched, 'due_tomorrow' => $after['due_tomorrow']];
        $this->db->beginTransaction();
        try {
            $qb = $this->db->getQueryBuilder();
            $qb->update('learning_tutor_sessions')->set('status', $qb->createNamedParameter('closed'))
                ->set('phase', $qb->createNamedParameter('summary'))
                ->set('summary_json', $qb->createNamedParameter(json_encode($summary, JSON_THROW_ON_ERROR)))
                ->set('ended_at', $qb->createNamedParameter(time()))
                ->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
                ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
                ->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('open')));
            if ($qb->executeStatement() !== 1) {
                throw new TutorDeniedException('session_closed', 409);
            }
            $this->insertEvent($s, 'session_ended', null, null,
                json_encode(['cards' => $summary['cards'], 'first_try' => $summary['first_try']], JSON_THROW_ON_ERROR), null);
            $this->db->commit();
            return $summary;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function appendEvent(TutorSession $s, string $type, ?int $qid, ?string $callId, array $payload, ?array $result): int {
        if (!isset(self::EVENT_KEYS[$type]) || array_diff(array_keys($payload), self::EVENT_KEYS[$type]) !== []
            || ($callId !== null && preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $callId) !== 1)) {
            throw new \InvalidArgumentException('Invalid tutor event metadata');
        }
        // Metadata values cannot smuggle learner prose through an otherwise allowed key.
        foreach ($payload as $key => $value) {
            if (in_array($key, ['target_cards', 'len', 'rating', 'level', 'count', 'tokens', 'cards', 'first_try', 'id'], true)
                && (!is_int($value) || $value < 0)) {
                throw new \InvalidArgumentException('Event counter must be a nonnegative integer');
            }
            if (in_array($key, ['new', 'due', 'correct', 'resolved'], true) && !is_bool($value)) {
                throw new \InvalidArgumentException('Event flag must be boolean');
            }
            if (is_string($value) && preg_match('/^[a-zA-Z0-9_.:\-]{1,64}$/D', $value) !== 1) {
                throw new \InvalidArgumentException('Event payload must contain metadata only');
            }
            if (is_object($value) || (is_array($value) && ($key !== 'chosen_ids' || !array_is_list($value)
                || array_filter($value, static fn($v): bool => !is_int($v)) !== []))) {
                throw new \InvalidArgumentException('Event payload must contain metadata only');
            }
        }
        $payloadJson = json_encode($payload, JSON_THROW_ON_ERROR);
        if (strlen($payloadJson) > 2000) {
            throw new \InvalidArgumentException('Event payload too large');
        }
        $this->assertNoLearnerText($result ?? []);
        $resultJson = $result === null ? null : json_encode($result, JSON_THROW_ON_ERROR);
        for ($attempt = 0; ; $attempt++) {
            $this->db->beginTransaction();
            try {
                if ($callId !== null) {
                    $existing = $this->events->findBySessionAndCallId($s->getId(), $callId);
                    if ($existing !== null) {
                        $this->db->commit();
                        return $existing->getSeq();
                    }
                }
                $seq = $this->insertEvent($s, $type, $qid, $callId, $payloadJson, $resultJson);
                $this->db->commit();
                return $seq;
            } catch (\Throwable $e) {
                $this->db->rollBack();
                if ($attempt === 0 && $e instanceof \OCP\DB\Exception
                    && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                    continue;
                }
                throw $e;
            }
        }
    }

    /** Caller owns the transaction; no nested rollback can poison a PostgreSQL transaction. */
    private function insertEvent(TutorSession $s, string $type, ?int $qid, ?string $callId, string $payloadJson, ?string $resultJson): int {
        $event = new TutorEvent();
        $event->setSessionId($s->getId());
        $event->setUserId($s->getUserId());
        $event->setSeq($this->events->getNextSeq($s->getId()));
        $event->setType($type);
        $event->setQuestionId($qid);
        $event->setCallId($callId);
        $event->setPayloadJson($payloadJson);
        $event->setResultJson($resultJson);
        $event->setCreatedAt(time());
        $this->events->insert($event);
        return $event->getSeq();
    }

    private function assertNoLearnerText(array $data): void {
        foreach ($data as $key => $value) {
            if (in_array($key, ['answer', 'answer_text', 'answerText', 'learnerText', 'learner_text', 'message', 'history', 'prompt'], true)) {
                throw new \InvalidArgumentException('Learner text must not be persisted');
            }
            if (is_array($value)) {
                $this->assertNoLearnerText($value);
            }
        }
    }

    public function casPhase(TutorSession $s, array $expected, string $new, array $set): bool {
        if ($expected === [] || array_diff($expected, self::PHASES) !== [] || !in_array($new, self::PHASES, true)
            || array_diff(array_keys($set), array_keys(self::SETTERS)) !== []) {
            throw new \InvalidArgumentException('Invalid tutor phase update');
        }
        foreach (['last_check_json' => 2000, 'recent_json' => 1000, 'option_order' => 255] as $key => $max) {
            if (isset($set[$key])) {
                if (!is_string($set[$key]) || strlen($set[$key]) > $max) {
                    throw new \InvalidArgumentException('Tutor state exceeds storage limit');
                }
                $data = json_decode($set[$key], true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($data)) {
                    throw new \InvalidArgumentException('Tutor state must be structured');
                }
                $this->assertNoLearnerText($data);
                if ($key === 'last_check_json') {
                    $allowed = ['correct', 'chosen_ids', 'chosen', 'correct_keys', 'rating', 'confidence', 'sure_correct'];
                    if (array_diff(array_keys($data), $allowed) !== []) {
                        throw new \InvalidArgumentException('Last check must contain verdict metadata only');
                    }
                    foreach ($data as $field => $value) {
                        $valid = match ($field) {
                            'correct' => is_bool($value),
                            'rating' => is_int($value) && in_array($value, [1, 2, 3], true),
                            'sure_correct' => is_int($value) && $value >= 0,
                            'confidence' => in_array($value, ['sure', 'unsure', null], true),
                            'chosen_ids' => is_array($value) && array_is_list($value)
                                && array_filter($value, static fn($id): bool => !is_int($id) || $id <= 0) === [],
                            default => is_array($value) && array_is_list($value)
                                && array_filter($value, static fn($label): bool => !is_string($label) || preg_match('/^[A-Z]$/D', $label) !== 1) === [],
                        };
                        if (!$valid) {
                            throw new \InvalidArgumentException('Invalid verdict metadata');
                        }
                    }
                }
            }
        }
        $now = time();
        $qb = $this->db->getQueryBuilder();
        $qb->update('learning_tutor_sessions')->set('phase', $qb->createNamedParameter($new))
            ->set('last_activity_at', $qb->createNamedParameter($now))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($s->getId())))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($s->getUserId())))
            ->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('open')))
            ->andWhere($qb->expr()->in('phase', $qb->createNamedParameter($expected, IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($qb->expr()->eq('attempts_on_item', $qb->createNamedParameter($s->getAttemptsOnItem())));
        foreach ($set as $key => $value) {
            $type = $value === null ? IQueryBuilder::PARAM_NULL : (is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR);
            $qb->set($key, $qb->createNamedParameter($value, $type));
        }
        if ($qb->executeStatement() !== 1) {
            return false;
        }
        $s->setPhase($new);
        $s->setLastActivityAt($now);
        foreach ($set as $key => $value) {
            $s->{self::SETTERS[$key]}($value);
        }
        return true;
    }
}
