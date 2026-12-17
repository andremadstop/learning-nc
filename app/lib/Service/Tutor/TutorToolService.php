<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Tutor;

use OCA\Learning\Db\TutorEventMapper;
use OCA\Learning\Db\TutorMisconception;
use OCA\Learning\Db\TutorMisconceptionMapper;
use OCA\Learning\Db\TutorSession;
use OCA\Learning\Service\GeminiService;
use OCA\Learning\Service\LeitnerService;
use OCA\Learning\Service\QuestionService;
use OCA\Learning\Service\QuestionTagService;
use OCA\Learning\Service\RichFeedbackService;
use OCA\Learning\Service\TranslationService;
use OCA\Learning\Service\XpService;
use OCP\IDBConnection;
use OCP\IL10N;

/** Deterministic tools. IDs, grades and scope are always server-owned. */
class TutorToolService {
    public function __construct(
        private IDBConnection $db,
        private TutorSessionService $sessions,
        private TutorGuard $guard,
        private TutorEventMapper $events,
        private TutorScope $scope,
        private TutorCandidateRepository $candidates,
        private TutorMasteryService $mastery,
        private CardSelector $selector,
        private AnswerMatcher $matcher,
        private QuestionSanitizer $sanitizer,
        private QuestionService $questions,
        private QuestionTagService $tags,
        private TranslationService $translations,
        private LeitnerService $leitner,
        private RichFeedbackService $feedback,
        private TutorMisconceptionMapper $misconceptions,
        private GeminiService $ai,
        private XpService $xp,
        private IL10N $l10n,
        private TutorMaterialService $material,
        private TutorNavigator $navigator,
        private LearnerProfileService $profile,
        private TutorStyleStats $styles,
    ) {
    }

    public function dispatch(string $uid, int $sessionId, string $callId, string $name, array $args): array {
        $s = $this->sessions->get($uid, $sessionId);
        $this->guard->assert($uid, $s, true);
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $callId) !== 1) {
            throw new TutorDeniedException('invalid_args', 400);
        }
        $existing = $this->events->findBySessionAndCallId($sessionId, $callId);
        if ($existing !== null) {
            return $this->cachedResult($existing->getResultJson());
        }
        $this->validate($name, $args);
        // Serialize tools on one session, including read-result caching. The transaction also
        // couples a review, its counters and the replay event: a failure cannot lose the receipt.
        $this->db->beginTransaction();
        try {
            $qb = $this->db->getQueryBuilder();
            $qb->update('learning_tutor_sessions')->set('last_activity_at', $qb->createNamedParameter(time()))
                ->where($qb->expr()->eq('id', $qb->createNamedParameter($sessionId)))
                ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)));
            $qb->executeStatement();
            $s = $this->sessions->get($uid, $sessionId);
            $this->guard->assert($uid, $s, true);
            $existing = $this->events->findBySessionAndCallId($sessionId, $callId);
            if ($existing !== null) {
                $result = $this->cachedResult($existing->getResultJson());
            } else {
                $history = $this->events->findBySession($sessionId);
                if ($name === 'check_answer' && count(array_filter($history, static fn($e): bool =>
                    $e->getType() === 'answer_checked' && $e->getCreatedAt() >= time() - 60)) > 12) {
                    throw new TutorDeniedException('rate_limited', 429);
                }
                if (in_array($name, ['search_material', 'suggest_material', 'show_material'], true)
                    && count(array_filter($history, static fn($e): bool => in_array($e->getType(), ['material_listed', 'material_shown'], true)
                        && $e->getCreatedAt() >= time() - 60)) >= 20) {
                    throw new TutorDeniedException('rate_limited', 429);
                }
                $lang = $this->ai->resolveResponseLanguage($uid);
                [$result, $type, $payload] = match ($name) {
                    'get_learner_state' => [$this->learnerState($uid, $s), 'turn', []],
                    'next_card' => $this->nextCard($uid, $s, $args, $history, $lang),
                    'check_answer' => $this->checkAnswer($uid, $s, $args, $history, $lang),
                    'give_hint' => $this->giveHint($uid, $s, $lang),
                    'search_material' => $this->material->search($uid, $s, $args['query'], $lang),
                    'suggest_material' => $this->material->suggest($uid, $s, $lang),
                    'show_material' => $this->material->show($uid, $s, $args['ref'], $lang),
                    'navigate' => $this->navigator->navigate($uid, $s, $args['view']),
                    'log_misconception' => $this->logMisconception($uid, $s, $args, $history),
                    'note_learner_preference' => $this->notePreference($uid, $s, $args, $history),
                    'end_session' => [['summary' => $this->sessions->end($uid, $sessionId)], 'turn', []],
                    default => throw new TutorDeniedException('unknown_tool', 400),
                };
                $this->sessions->appendEvent($s, $type, $s->getCurrentQuestionId(), $callId, $payload, $result);
            }
            $this->db->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            // The guard closes a session inside this transaction; the rollback undid that, so redo it outside.
            if ($e instanceof TutorCardGoneException) {
                $this->releaseCard($uid, $sessionId);
            } elseif ($e instanceof TutorDeniedException && in_array($e->error, ['exam_active', 'session_closed'], true)) {
                try {
                    $this->guard->assert($uid, $this->sessions->get($uid, $sessionId), true);
                } catch (TutorDeniedException) {
                    // Closed (or already closed): the original error is the answer.
                }
            }
            throw $e;
        }
    }

    /** Back to idle without a card, so next_card works again after the question disappeared. */
    private function releaseCard(string $uid, int $sessionId): void {
        $s = $this->sessions->get($uid, $sessionId);
        $this->sessions->casPhase($s, ['recall', 'awaiting_answer', 'open_input', 'needs_review', 'checked'], 'idle', [
            'current_question_id' => null, 'current_item_id' => null, 'current_format' => null, 'option_order' => null,
            'confidence' => null, 'last_check_json' => null,
        ]);
    }

    private function cachedResult(?string $json): array {
        $result = json_decode($json ?? 'null', true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($result)) {
            throw new \RuntimeException('Tutor event has no replay result');
        }
        return $result;
    }

    private function validate(string $name, array $args): void {
        $catalog = array_column(TutorToolCatalog::all(), null, 'name');
        if (!isset($catalog[$name])) {
            throw new TutorDeniedException('unknown_tool', 400);
        }
        $schema = $catalog[$name]['parameters'];
        $properties = (array)$schema['properties'];
        if (array_diff(array_keys($args), array_keys($properties)) !== [] || array_diff($schema['required'], array_keys($args)) !== []) {
            throw new TutorDeniedException('invalid_args', 400);
        }
        foreach ($args as $key => $value) {
            $p = $properties[$key];
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')
                || (isset($p['maxLength']) && mb_strlen($value) > $p['maxLength'])
                || (isset($p['enum']) && !in_array($value, $p['enum'], true))) {
                throw new TutorDeniedException('invalid_args', 400);
            }
        }
    }

    private function learnerState(string $uid, TutorSession $s): array {
        $scope = $this->scope->resolve($uid, $s->getCourseId(), $s->getPoolId());
        $state = $this->mastery->learnerState($uid, $scope['poolIds'], $scope['questionFilter']);
        $goal = json_decode($s->getGoalJson() ?? '{}', true, 512, JSON_THROW_ON_ERROR);
        unset($goal['mastery_before'], $goal['misconceptions_before']);
        return $state + ['goal' => $goal, 'progress' => ['cards' => $s->getCardsDone(), 'first_try' => $s->getCardsFirstTry()]];
    }

    private function nextCard(string $uid, TutorSession $s, array $args, array $history, string $lang): array {
        if (!in_array($s->getPhase(), ['idle', 'checked'], true)) {
            throw new TutorDeniedException('card_open', 409);
        }
        $scope = $this->scope->resolve($uid, $s->getCourseId(), $s->getPoolId());
        [$recent, $requeue, $rated] = $this->selectionHistory($history);
        $exclude = array_values(array_diff($rated, array_column($requeue, 'qid')));
        $candidates = $this->candidates->load($uid, $scope['poolIds'], $scope['questionFilter'], $exclude);
        $mode = $args['mode'] ?? 'walk';
        $focus = $s->getMode() === 'focus' ? $s->getFocusKey() : null;
        if ($mode === 'topic') {
            $focus = $args['topic'] ?? '';
            // Resolve only actual tags, never arbitrary chapter/pool fallback keys.
            $tags = $this->tags->tagsForQuestions(array_map(static fn(Candidate $c): int => $c->questionId, $candidates));
            $topicIds = array_keys(array_filter($tags, static fn(array $t): bool =>
                $t['objective'] === $focus || in_array($focus, $t['concepts'], true)));
            $candidates = array_values(array_filter($candidates, static fn(Candidate $c): bool => in_array($c->questionId, $topicIds, true)));
            if ($focus === '' || $candidates === []) {
                throw new TutorDeniedException('no_cards_for_topic', 404);
            }
        }
        $snapshot = $this->mastery->snapshot($uid, $scope['poolIds'], $scope['questionFilter']);
        $misc = [];
        foreach ($this->misconceptions->findActiveByUser($uid) as $m) {
            if (isset($snapshot['objectives'][$m->getQuestionId()])) {
                $weight = $m->getSource() === 'option_feedback' ? 1.0 : 0.5;
                foreach ([$m->getConceptKey(), $snapshot['objectives'][$m->getQuestionId()]] as $key) {
                    $misc[$key] = max($misc[$key] ?? 0.0, $weight);
                }
            }
        }
        $pick = $this->selector->pick($candidates, ['recent' => $recent, 'requeue' => $requeue,
            'cardsDone' => $s->getCardsDone(), 'newInSession' => $s->getNewInSession(), 'mode' => $mode, 'focus' => $focus],
            $snapshot['mastery'], $misc, $s->getId());
        if ($pick === null) {
            return [['card' => null, 'reason' => 'nothing_due'], 'turn', []];
        }
        $candidate = array_values(array_filter($candidates, static fn(Candidate $c): bool => $c->questionId === $pick['questionId']))[0];
        $q = $this->question($uid, $candidate->questionId, $lang);
        $order = array_map(static fn(array $a): int => (int)$a['id'], $q['answers']);
        shuffle($order);
        $item = $this->leitner->ensureItem($uid, $candidate->poolId, $candidate->questionId);
        $isNew = $candidate->itemId === null;
        $this->cas($s, ['idle', 'checked'], $pick['format'], [
            'current_question_id' => $candidate->questionId, 'current_item_id' => $item,
            'current_format' => $pick['format'], 'option_order' => json_encode($order, JSON_THROW_ON_ERROR),
            'item_issued_at' => time(), 'attempts_on_item' => 0, 'hints_used' => 0, 'confidence' => null,
            'last_check_json' => null, 'new_in_session' => $s->getNewInSession() + (int)$isNew,
        ], 'card_open');
        $card = ['questionId' => $candidate->questionId, 'type' => $q['question_type'] ?? 'single', 'question' => $q['text'],
            'objective' => ['key' => $candidate->objective, 'title' => $candidate->objective],
            'format' => $pick['format'], 'new' => $isNew];
        if (!empty($q['scenario'])) {
            $card['scenario'] = $q['scenario'];
        }
        if ($pick['format'] === 'awaiting_answer') {
            $card['options'] = $this->publicOptions($this->orderedOptions($s, $q));
        }
        return [['card' => $this->sanitizer->forLearner($card)], 'card_issued',
            ['format' => $pick['format'], 'new' => $isNew, 'due' => $isNew || $candidate->due, 'obj' => $candidate->objective]];
    }

    /** All rated IDs live in events, not in the bounded recent_json column. */
    private function selectionHistory(array $history): array {
        $recent = [];
        $requeue = [];
        $issued = [];
        $rated = [];
        $done = 0;
        foreach ($history as $e) {
            $qid = $e->getQuestionId();
            $p = json_decode($e->getPayloadJson() ?? '{}', true, 512, JSON_THROW_ON_ERROR);
            if ($e->getType() === 'card_issued') {
                $issued[$qid] = $p;
            } elseif (in_array($e->getType(), ['answer_checked', 'self_assessed', 'practice_only'], true)) {
                $done++;
                $correct = $p['correct'] ?? (($p['rating'] ?? 1) >= 2);
                $recent[] = ['qid' => $qid, 'obj' => $issued[$qid]['obj'] ?? '', 'new' => $issued[$qid]['new'] ?? false,
                    'correct' => $correct, 'sure' => ($p['confidence'] ?? null) === 'sure'];
                $rated[] = $qid;
                if ($e->getType() === 'practice_only') {
                    unset($requeue[$qid]);
                } elseif (!$correct && ($p['confidence'] ?? null) === 'sure') {
                    $requeue[$qid] = ['qid' => $qid, 'after' => $done + 3];
                }
            }
        }
        return [$recent, array_values($requeue), array_values(array_unique($rated))];
    }

    private function checkAnswer(string $uid, TutorSession $s, array $args, array $history, string $lang): array {
        $phase = $s->getPhase();
        if (in_array($phase, ['checked', 'needs_review'], true)) {
            throw new TutorDeniedException('already_checked', 409);
        }
        if (!in_array($phase, ['recall', 'awaiting_answer', 'open_input'], true)) {
            throw new TutorDeniedException('card_open', 409);
        }
        $itemId = $s->getCurrentItemId();
        if ($itemId === null) {
            throw new TutorDeniedException('card_open', 409);
        }
        $q = $this->question($uid, $this->currentId($s), $lang);
        $this->assertCardInScope($uid, $s, $q);
        $options = $this->orderedOptions($s, $q);
        if ($phase === 'recall') {
            $this->cas($s, ['recall'], 'awaiting_answer', [], 'already_checked');
            return [['stage' => 'recall_noted', 'options' => $this->publicOptions($options)], 'recall_given', ['len' => mb_strlen($args['answer'])]];
        }
        if ($phase === 'open_input') {
            if (trim($args['answer']) === '') {
                throw new TutorDeniedException('invalid_args', 400);
            }
            $this->cas($s, ['open_input'], 'needs_review', [], 'already_checked');
            try {
                $preview = $this->leitner->answerQuestion($itemId, null, $uid, null, $args['answer'], null, null, true, $lang);
            } catch (\Throwable $e) {
                $this->sessions->casPhase($s, ['needs_review'], 'open_input', ['attempts_on_item' => 0]);
                throw $e;
            }
            return [['needs_review' => true, 'model_answer' => $preview['correct_answer_text'] ?? '',
                'explanation' => $q['explanation'] ?? null], 'turn', []];
        }
        if (!isset($args['confidence'])) {
            throw new TutorDeniedException('confidence_required', 400);
        }
        $multi = ($q['question_type'] ?? 'single') === 'multi';
        $chosen = $this->matcher->match($args['answer'], $options, $multi);
        $order = array_column($options, 'id');
        if ($chosen === null || array_diff($chosen, $order) !== []) {
            throw new TutorDeniedException('answer_unclear', 422);
        }
        if ($s->getAttemptsOnItem() !== 0) {
            throw new TutorDeniedException('already_checked', 409);
        }
        $this->cas($s, ['awaiting_answer'], 'checked', ['attempts_on_item' => 1, 'confidence' => $args['confidence']], 'already_checked');
        // Practice (rated before, or served although not due) schedules no review and awards no XP.
        $practice = TutorPractice::isPractice($history, (int)$s->getCurrentQuestionId());
        $rating = TutorRating::forChoice(true, $s->getHintsUsed(), $args['confidence']);
        try {
            // Preview requeues through the SAME scorer; they never schedule a second review.
            $review = $this->leitner->answerQuestion($itemId, $multi ? null : $chosen[0], $uid,
                $multi ? $chosen : null, null, null, $rating, $practice, $lang);
        } catch (\Throwable $e) {
            $this->sessions->casPhase($s, ['checked'], 'awaiting_answer', ['attempts_on_item' => 0, 'confidence' => null]);
            throw $e;
        }
        $correct = (bool)$review['correct'];
        // Before this attempt's own event exists: it consumes the last styled explanation of its objective.
        $issuedObj = TutorStyleStats::objectiveOf($history, $this->currentId($s));
        if ($issuedObj !== null) {
            $this->styles->attribute($history, $this->currentId($s), $issuedObj, $correct);
        }
        $rich = $this->feedback->forQuestion($this->currentId($s), $lang) ?? [];
        $correctIds = array_map('intval', $review['correct_answer_ids'] ?? []);
        $labels = static fn(array $ids): array => array_values(array_map(static fn(int $i): string => chr(65 + $i),
            array_keys(array_filter($order, static fn(int $id): bool => in_array($id, $ids, true)))));
        $verdict = ['correct' => $correct, 'chosen' => $labels($chosen), 'correct_keys' => $labels($correctIds),
            'rating' => TutorRating::forChoice($correct, $s->getHintsUsed(), $args['confidence'])];
        $result = $verdict + ['next_review_days' => $review['interval_days'] ?? null, 'feedback' => [
            'why_chosen' => array_values(array_column(array_filter($rich['option_feedback'] ?? [], static fn(array $f): bool => in_array($f['answer_id'], $chosen, true)), 'why')),
            'why_correct' => array_values(array_column(array_filter($rich['option_feedback'] ?? [], static fn(array $f): bool => $f['is_correct']), 'why')),
            'key_takeaway' => $rich['key_takeaway'] ?? null, 'explanation' => $q['explanation'] ?? null,
        ]];
        if ($practice) {
            $result['practice_only'] = true;
        } else {
            $this->updateMisconceptions($uid, $s, $q, $chosen, $correct, $rich);
            // LeitnerService awards the XP with the same rules as training and reports the amount.
            if ($this->xp->isGamificationEnabled()) {
                $result['xp'] = (int)($review['xp_gained'] ?? 0);
            }
        }
        [$recent] = $this->selectionHistory($history);
        $obj = $this->concepts($q)['objective'];
        $new = false;
        foreach ($history as $e) {
            if ($e->getType() === 'card_issued' && $e->getQuestionId() === $s->getCurrentQuestionId()) {
                $new = (bool)(json_decode($e->getPayloadJson() ?? '{}', true, 512, JSON_THROW_ON_ERROR)['new'] ?? false);
            }
        }
        $recent[] = ['qid' => $s->getCurrentQuestionId(), 'obj' => $obj, 'correct' => $correct,
            'sure' => $args['confidence'] === 'sure', 'new' => $new];
        $recent = array_slice($recent, -6);
        while (strlen(json_encode($recent, JSON_THROW_ON_ERROR)) > 1000) {
            array_shift($recent);
        }
        $sure = !$practice && $args['confidence'] === 'sure';
        $this->cas($s, ['checked'], 'checked', [
            'cards_done' => $s->getCardsDone() + 1,
            'cards_first_try' => $s->getCardsFirstTry() + (int)($correct && !$practice),
            'sure_total' => $s->getSureTotal() + (int)$sure, 'sure_correct' => $s->getSureCorrect() + (int)($sure && $correct),
            'recent_json' => json_encode($recent, JSON_THROW_ON_ERROR),
            'last_check_json' => json_encode($verdict + ['chosen_ids' => $chosen, 'confidence' => $args['confidence']], JSON_THROW_ON_ERROR),
        ], 'already_checked');
        return [$result, $practice ? 'practice_only' : 'answer_checked', $practice ? ['correct' => $correct] : [
            'correct' => $correct, 'rating' => $verdict['rating'], 'confidence' => $args['confidence'], 'chosen_ids' => $chosen,
        ]];
    }

    private function giveHint(string $uid, TutorSession $s, string $lang): array {
        if (!in_array($s->getPhase(), ['recall', 'awaiting_answer'], true) || $s->getHintsUsed() >= 3) {
            throw new TutorDeniedException('hint_unavailable', 409);
        }
        $raw = $this->solution($uid, $this->currentId($s));
        $this->assertCardInScope($uid, $s, $raw);
        $q = $this->translations->translateQuestion($raw, $lang);
        $level = $s->getHintsUsed() + 1;
        if ($level === 1) {
            $text = $this->l10n->t('What is the core problem in the scenario?');
            if (preg_match('/\b(FIRST|NEXT|MOST|BEST|LEAST|NOT)\b/i', $raw['text'], $m) === 1) {
                $text = $this->l10n->t('Focus on the word %s. What does it ask you to prioritize or exclude?', [strtoupper($m[1])]);
            }
            $result = ['level' => 1, 'kind' => 'strategy', 'text' => $text];
        } elseif ($level === 2 && trim((string)($q['hint'] ?? '')) !== '') {
            $result = ['level' => 2, 'kind' => 'hint', 'text' => $q['hint']];
        } else {
            $level = 3;
            $options = $this->orderedOptions($s, $q);
            $wrong = array_filter($options, static fn(array $a): bool => !filter_var($a['is_correct'], FILTER_VALIDATE_BOOLEAN));
            uasort($wrong, static fn(array $a, array $b): int => (int)$a['position'] <=> (int)$b['position']);
            // Ruling out one of two options is the solution; keep at least two choices after eliminating.
            if ($wrong === [] || count($options) < 3) {
                throw new TutorDeniedException('hint_unavailable', 409);
            }
            $index = array_key_first($wrong);
            $rich = $this->feedback->forQuestion($this->currentId($s), $lang) ?? [];
            $why = null;
            foreach ($rich['option_feedback'] ?? [] as $f) {
                if ($f['answer_id'] === $wrong[$index]['id'] && !$f['is_correct']) {
                    $why = $f['why'];
                }
            }
            $result = ['level' => 3, 'kind' => 'eliminate', 'eliminated' => chr(65 + $index),
                'text' => $why ?? $this->l10n->t('Rule out this option and compare the remaining choices.')];
        }
        $this->cas($s, [$s->getPhase()], $s->getPhase(), ['hints_used' => $level], 'hint_unavailable');
        $result['hints_left'] = 3 - $level;
        return [$result, 'hint', ['level' => $level, 'kind' => $result['kind']]];
    }

    private function logMisconception(string $uid, TutorSession $s, array $args, array $history): array {
        $concept = $args['concept'];
        $note = $args['note'] ?? '';
        // The note is model-written prose about the learner: same filter as preference evidence (S20).
        // A note that fails it is dropped, not stored; the misconception itself is still logged.
        $noteAllowed = $note !== '' && LearnerPreferencePolicy::evidenceAllowed($note);
        foreach ([$concept, $note] as $text) {
            $normalized = \Normalizer::normalize($text, \Normalizer::FORM_KC);
            if ($normalized === false || GeminiService::containsInjectionPattern($normalized)
                || preg_match('/[\p{Cc}\p{Cf}]/u', $normalized) === 1) {
                throw new TutorDeniedException('invalid_args', 400);
            }
        }
        $count = count(array_filter($history, static function ($e): bool {
            $p = json_decode($e->getPayloadJson() ?? '{}', true, 512, JSON_THROW_ON_ERROR);
            return $e->getType() === 'misconception' && ($p['source'] ?? '') === 'model';
        }));
        if ($count >= 20) {
            throw new TutorDeniedException('rate_limited', 429);
        }
        $q = $this->solution($uid, $this->currentId($s));
        $tags = $this->concepts($q);
        if (!in_array($concept, array_merge([$tags['objective']], $tags['concepts']), true)) {
            throw new TutorDeniedException('invalid_args', 400);
        }
        $m = $this->upsertMisconception($uid, $s, $concept, 'model', null, $noteAllowed ? LearnerPreferencePolicy::evidenceText($note) : null);
        return [['logged' => true, 'count' => $m->getSeenCount()], 'misconception',
            ['concept' => $concept, 'source' => 'model', 'count' => $m->getSeenCount()]];
    }

    /** The result and the event carry key and status only, never the value or the evidence quote. */
    private function notePreference(string $uid, TutorSession $s, array $args, array $history): array {
        $r = $this->profile->noteFromTutor($uid, $s, $args['key'], $args['value'], $args['evidence'], $history);
        return [$r, 'preference_noted', ['key' => $args['key'], 'status' => $r['status']]];
    }

    private function updateMisconceptions(string $uid, TutorSession $s, array $q, array $chosen, bool $correct, array $rich): void {
        $tags = $this->concepts($q);
        $concept = $tags['concepts'][0] ?? $tags['objective'];
        foreach ($this->misconceptions->findActiveByUser($uid) as $m) {
            if (!in_array($m->getConceptKey(), array_merge([$tags['objective']], $tags['concepts']), true)) {
                continue;
            }
            $m->setCorrectStreak($correct ? $m->getCorrectStreak() + 1 : 0);
            if ($m->getCorrectStreak() >= 2) {
                $m->setResolvedAt(time());
            }
            $this->misconceptions->update($m);
        }
        if (!$correct) {
            foreach ($rich['option_feedback'] ?? [] as $f) {
                if (!$f['is_correct'] && in_array($f['answer_id'], $chosen, true) && trim((string)($f['misconception'] ?? '')) !== '') {
                    $this->upsertMisconception($uid, $s, $concept, 'option_feedback', $f['position']);
                    break; // One observation per card/concept, even with multiple wrong options.
                }
            }
        }
    }

    private function upsertMisconception(string $uid, TutorSession $s, string $concept, string $source, ?int $position, ?string $note = null): TutorMisconception {
        $hash = hash('sha1', $concept);
        $m = $this->misconceptions->findByUserQuestionAndConcept($uid, $this->currentId($s), $hash);
        $new = $m === null;
        if ($m === null) {
            $m = new TutorMisconception();
            $m->setUserId($uid);
            $m->setCourseId($s->getCourseId());
            $m->setQuestionId($this->currentId($s));
            $m->setConceptKey($concept);
            $m->setConceptHash($hash);
            $m->setFirstSeen(time());
            $m->setSeenCount(0);
        }
        // A model observation must not downgrade stronger option-feedback evidence.
        if ($new || $source === 'option_feedback' || $m->getSource() !== 'option_feedback') {
            $m->setSource($source);
            $m->setOptionPosition($position);
            $m->setNote($note);
        }
        $m->setSeenCount($m->getSeenCount() + 1);
        $m->setLastSeen(time());
        $m->setCorrectStreak(0);
        $m->setResolvedAt(null);
        if ($new) {
            $this->misconceptions->insert($m);
        } else {
            $this->misconceptions->update($m);
        }
        return $m;
    }

    private function concepts(array $q): array {
        $tags = $this->tags->tagsForQuestions([(int)$q['id']])[(int)$q['id']] ?? ['objective' => null, 'concepts' => []];
        $tags['objective'] ??= TutorCandidateRepository::fallbackObjective($q['chapter_key'] ?? null, (int)$q['pool_id']);
        return $tags;
    }

    private function question(string $uid, int $qid, string $lang): array {
        return $this->translations->translateQuestion($this->solution($uid, $qid), $lang);
    }

    /** QuestionService throws a bare \Exception for a deleted question or a lost pool access. */
    private function solution(string $uid, int $qid): array {
        try {
            return $this->questions->findWithSolution($qid, $uid);
        } catch (\Exception $e) {
            if ($e::class !== \Exception::class) {
                throw $e;
            }
            throw new TutorCardGoneException();
        }
    }

    /**
     * A card issued before its pool left the scope (mode closed, access withdrawn, or locked
     * behind outstanding required pools) gives no hints, options or grading: hint levels 2/3
     * reveal the solution. Released like a deleted question, so next_card works again.
     */
    private function assertCardInScope(string $uid, TutorSession $s, array $q): void {
        try {
            $poolIds = $this->scope->resolve($uid, $s->getCourseId(), $s->getPoolId())['poolIds'];
        } catch (TutorDeniedException) {
            // The session's course or pool itself is no longer reachable (or now locked).
            $poolIds = [];
        }
        if (!in_array((int)$q['pool_id'], $poolIds, true)) {
            throw new TutorCardGoneException();
        }
    }

    private function currentId(TutorSession $s): int {
        if ($s->getCurrentQuestionId() === null) {
            throw new TutorDeniedException('card_open', 409);
        }
        return $s->getCurrentQuestionId();
    }

    private function orderedOptions(TutorSession $s, array $q): array {
        $byId = array_column($q['answers'], null, 'id');
        $options = [];
        foreach (json_decode($s->getOptionOrder() ?? '[]', true, 512, JSON_THROW_ON_ERROR) as $id) {
            if (!isset($byId[$id])) {
                throw new TutorDeniedException('card_changed', 409);
            }
            $option = $byId[$id];
            $option['id'] = (int)$id;
            $options[] = $option;
        }
        return $options;
    }

    private function publicOptions(array $options): array {
        return array_map(static fn(array $o, int $i): array => ['key' => chr(65 + $i), 'text' => $o['text']], $options, array_keys($options));
    }

    private function cas(TutorSession $s, array $from, string $to, array $set, string $error): void {
        if (!$this->sessions->casPhase($s, $from, $to, $set)) {
            throw new TutorDeniedException($error, 409);
        }
    }
}
