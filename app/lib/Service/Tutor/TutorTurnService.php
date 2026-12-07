<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Tutor;

use OCA\Learning\Db\TutorEventMapper;
use OCA\Learning\Db\TutorSession;
use OCA\Learning\Service\GeminiService;
use OCA\Learning\Service\ChunkSearchService;
use OCA\Learning\Service\RagImportService;
use OCA\Learning\Service\Llm\LlmSession;
use OCA\Learning\Service\LeitnerService;
use OCA\Learning\Service\Llm\LlmConsentException;
use OCA\Learning\Service\Llm\LlmProviderException;
use OCA\Learning\Service\Llm\LlmPurpose;
use OCA\Learning\Service\QuestionService;
use OCA\Learning\Service\RichFeedbackService;
use OCA\Learning\Service\TranslationService;
use OCP\IDBConnection;
use OCP\IL10N;

class TutorTurnService {
    public function __construct(
        private TutorSessionService $sessions,
        private TutorGuard $guard,
        private TutorToolService $tools,
        private AnswerMatcher $matcher,
        private TutorDirector $director,
        private TutorPromptBuilder $prompts,
        private GeminiService $ai,
        private QuestionService $questions,
        private TranslationService $translations,
        private RichFeedbackService $feedback,
        private TutorEventMapper $events,
        private LeitnerService $leitner,
        private IDBConnection $db,
        private IL10N $l10n,
        private ChunkSearchService $chunks,
        private LearnerProfileService $profile,
        private TutorStyleStats $styles,
    ) {
    }

    public function turn(string $uid, int $sessionId, string $callId, string $message, array $history): array {
        $s = $this->sessions->get($uid, $sessionId);
        $this->guard->assert($uid, $s, true);
        // Leave five characters for the internal tool call's idempotency key.
        if (preg_match('/^[A-Za-z0-9_-]{1,59}$/D', $callId) !== 1 || count($history) > 8 || !array_is_list($history)) {
            throw new TutorDeniedException('invalid_args', 400);
        }
        $message = $this->sanitizeInput($message, 1000);
        foreach ($history as &$entry) {
            if (!is_array($entry) || !in_array($entry['role'] ?? null, ['learner', 'tutor'], true)
                || !is_string($entry['text'] ?? null)) {
                throw new TutorDeniedException('invalid_args', 400);
            }
            $entry = ['role' => $entry['role'], 'text' => $this->sanitizeInput($entry['text'], 300)];
        }
        unset($entry);
        $hint = preg_match('/hint|tipp|hinweis|help me|hilf/i', $message) === 1;
        $routed = null;
        // Reuse a tool receipt before interpreting a changed phase (retry after a lost response).
        $receipt = $this->events->findBySessionAndCallId($sessionId, 'turn-' . $callId);
        if ($receipt !== null) {
            $name = $receipt->getType() === 'hint' ? 'give_hint' : 'check_answer';
            $routed = ['name' => $name, 'result' => $this->tools->dispatch($uid, $sessionId, 'turn-' . $callId, $name, [])];
        } elseif ($hint && in_array($s->getPhase(), ['recall', 'awaiting_answer'], true)) {
            $routed = $this->route($uid, $sessionId, $callId, 'give_hint', []);
        } elseif ($s->getPhase() === 'awaiting_answer') {
            $card = $this->card($uid, $s);
            $confidence = null;
            if (preg_match('/\b(unsicher|unsure|not\s+sure|glaube|sicher|sure)\b/iu', $message, $word) === 1) {
                $confidence = in_array(mb_strtolower($word[1]), ['sicher', 'sure'], true) ? 'sure' : 'unsure';
            }
            $answer = trim(preg_replace('/\b(unsicher|unsure|not\s+sure|glaube|sicher|sure)\b/iu', '', $message) ?? '', " \t\n\r,;.!-");
            $chosen = $this->matcher->match($answer, $card['options'] ?? [], ($card['type'] ?? '') === 'multi');
            if ($chosen !== null) {
                if ($confidence === null) {
                    return ['reply' => [
                        'text' => $this->l10n->t('How sure are you — sure or unsure?'), 'source' => 'template',
                    ], 'state' => $this->state($s), 'rag_sources' => []];
                }
                $routed = $this->route($uid, $sessionId, $callId, 'check_answer', ['answer' => $answer, 'confidence' => $confidence]);
            }
        } elseif ($s->getPhase() === 'recall' && count(preg_split('/\s+/u', $message) ?: []) >= 3) {
            $routed = $this->route($uid, $sessionId, $callId, 'check_answer', ['answer' => $message]);
        }
        $s = $this->sessions->get($uid, $sessionId);
        $this->guard->assert($uid, $s, true);
        $check = json_decode($s->getLastCheckJson() ?? 'null', true, 512, JSON_THROW_ON_ERROR);
        if ($check !== null) {
            $check['sure_correct'] = $s->getSureCorrect();
        }
        $move = $this->director->move($s->getPhase(), $check, $hint, str_contains($message, '?'));
        $unlocked = in_array($s->getPhase(), ['checked', 'needs_review'], true);
        $reply = ['text' => $this->template($move, $routed), 'source' => 'template'];
        $material = [];
        $style = null;
        $styleObjective = null;
        if ($s->getPhase() === 'checked' && ($check['correct'] ?? false) && ($check['confidence'] ?? null) === 'sure') {
            $rich = $this->feedback->forQuestion((int)$s->getCurrentQuestionId(), $this->ai->resolveResponseLanguage($uid));
            $reply['text'] = $this->l10n->t('Correct.') . ' ' . ($rich['key_takeaway'] ?? '');
        } elseif ($move === 'deliver_hint' && ($routed['name'] ?? '') === 'give_hint'
            && trim((string)($routed['result']['text'] ?? '')) !== '') {
            // The stored hint is the reply: while locked, the model's own knowledge must not replace or extend it.
        } else {
            try {
                // GeminiService::begin delegates to the gateway. Snapshot BEFORE prompt/material reads.
                $llm = $this->ai->begin($uid, LlmPurpose::Tutor);
                $lang = $this->ai->resolveResponseLanguage($uid);
                $card = $this->card($uid, $s);
                $hints = [];
                foreach ($this->events->findBySession($sessionId) as $event) {
                    if ($event->getQuestionId() === $s->getCurrentQuestionId() && $event->getType() === 'hint') {
                        $hints[] = json_decode($event->getResultJson() ?? '{}', true, 512, JSON_THROW_ON_ERROR);
                    }
                }
                if ($unlocked && in_array($move, ['explain_after_wrong', 'elaborate'], true) && $s->getCourseId() !== null) {
                    $material = $this->material($uid, $s->getCourseId(), $card['text'] ?? $message, $llm);
                }
                // Only applied values reach the prompt: a suggestion or a tombstone has no effect.
                $form = $this->profile->appliedFor($uid, $s->getCourseId());
                $appliedStyle = $form['explain_style'] ?? null;
                unset($form['explain_style']);
                if ($unlocked && in_array($move, ['explain_after_wrong', 'elaborate'], true)) {
                    $style = $this->chooseStyle($s, $appliedStyle);
                    $styleObjective = $card['objective'] ?? null;
                    $form['explain_style'] = $style['style'];
                }
                $prompt = $this->prompts->build($move, $card, $unlocked, $hints, $check, [], $material, $lang, $form);
                $this->guard->assert($uid, $this->sessions->get($uid, $sessionId), true);
                $model = $this->ai->tutorTurn($llm, $prompt, $message, $history, $lang);
                if ($model['fallback']) {
                    $reply['reason'] = $model['reason'] ?? 'api_error';
                } else {
                    $reply = ['text' => $model['text'], 'source' => 'model'];
                }
            } catch (LlmConsentException $e) {
                throw new TutorDeniedException('consent_required', 403);
            } catch (LlmProviderException $e) {
                if ($e->category === 'disabled') {
                    throw new TutorDeniedException('ai_unavailable', 503);
                }
                $reply['reason'] = in_array($e->category, ['rate_limit', 'bad_request'], true) ? $e->category : 'api_error';
            }
        }
        // Style fields only when the model wrote the reply: a template reply used no style.
        $styleEvent = $style !== null && $reply['source'] === 'model' ? $style : null;
        return $this->finish($s, $callId, $move, $reply, $routed, $material, $styleEvent, $styleObjective);
    }

    /**
     * Explanation style: the learner's applied preference, else the style that worked best for this
     * question across all learners, else a rotation so that every style produces data.
     *
     * @return array{style: string, src: string}
     */
    private function chooseStyle(TutorSession $s, ?string $applied): array {
        if (in_array($applied, TutorStyleStats::STYLES, true)) {
            return ['style' => $applied, 'src' => 'profile'];
        }
        $qid = (int)$s->getCurrentQuestionId();
        $crowd = $this->styles->bestStyle($qid);
        if ($crowd !== null) {
            return ['style' => $crowd, 'src' => 'crowd'];
        }
        return ['style' => TutorStyleStats::STYLES[crc32($s->getId() . ':' . $qid) % 3], 'src' => 'rotation'];
    }

    /** Same contribution rule as search_material, using THIS turn's recipient snapshot. */
    private function material(string $uid, int $courseId, string $query, LlmSession $llm): array {
        $material = [];
        $clean = static function (string $text): string {
            if (class_exists(\Normalizer::class)) {
                $text = \Normalizer::normalize($text, \Normalizer::NFKC) ?: $text;
            }
            $text = preg_replace('/[\p{Cc}\p{Cf}]/u', '', strip_tags($text)) ?? '';
            return mb_substr(GeminiService::stripInjectionPatterns($text), 0, 800);
        };
        foreach ($this->chunks->search($courseId, mb_substr($query, 0, 200), 4, true) as $chunk) {
            if (!$llm->recipient()->isLocal && $chunk->getSourceType() === RagImportService::SOURCE_TYPE_STUDENT
                && $chunk->getUserId() !== $uid) {
                continue;
            }
            $material[] = ['origin' => TutorMaterialService::chunkOrigin($chunk), 'text' => $clean($chunk->getText()),
                'source' => $clean($chunk->getSourceFile()), 'chapter' => $clean($chunk->getChapter() ?? '')];
        }
        return $material;
    }

    private function route(string $uid, int $id, string $callId, string $name, array $args): array {
        return ['name' => $name, 'result' => $this->tools->dispatch($uid, $id, 'turn-' . $callId, $name, $args)];
    }

    private function finish(TutorSession $s, string $callId, string $move, array $reply, ?array $routed, array $material, ?array $style = null, mixed $objective = null): array {
        $payload = ['move' => $move, 'source' => $reply['source']];
        if ($style !== null && is_string($objective) && preg_match('/^[a-zA-Z0-9_.:\-]{1,64}$/D', $objective) === 1) {
            $payload += ['style' => $style['style'], 'style_src' => $style['src'], 'obj' => $objective];
        }
        $this->sessions->appendEvent($s, 'turn', $s->getCurrentQuestionId(), 'msg-' . $callId, $payload, null);
        $result = ['reply' => $reply, 'state' => $this->state($s), 'rag_sources' => array_map(static fn(array $m): array =>
            ['source' => $m['source'], 'chapter' => $m['chapter'] ?? ''], $material)];
        if ($routed !== null) {
            $result['routed_tool'] = $routed;
        }
        return $result;
    }

    private function sanitizeInput(string $text, int $max): string {
        if (mb_strlen($text) > $max) {
            throw new TutorDeniedException('invalid_args', 400);
        }
        if (class_exists(\Normalizer::class)) {
            $text = \Normalizer::normalize($text, \Normalizer::NFKC) ?: $text;
        }
        $text = trim(GeminiService::stripInjectionPatterns(strip_tags($text)));
        $text = preg_replace('/[\p{Cc}\p{Cf}]/u', ' ', $text) ?? '';
        if (trim($text) === '' || mb_strlen($text) > $max) {
            throw new TutorDeniedException('invalid_args', 400);
        }
        return trim($text);
    }

    private function template(string $move, ?array $routed): string {
        if (($routed['name'] ?? '') === 'give_hint') {
            return (string)($routed['result']['text'] ?? '');
        }
        return match ($move) {
            'explain_after_wrong' => $this->l10n->t('Compare your choice with the correct answer. What is the key difference?'),
            'compare_with_model_answer' => $this->l10n->t('Compare your answer with the model answer, then assess what you recalled.'),
            'reinforce', 'elaborate' => $this->l10n->t('Explain the key idea in your own words.'),
            'ask_recall' => $this->l10n->t('What do you recall about this problem?'),
            'socratic_probe' => $this->l10n->t('Compare the options. Which one best addresses the question?'),
            default => $this->l10n->t('Continue with the next card when you are ready.'),
        };
    }

    public function state(TutorSession $s): array {
        $goal = json_decode($s->getGoalJson() ?? '{}', true, 512, JSON_THROW_ON_ERROR);
        return ['phase' => $s->getPhase(), 'format' => $s->getCurrentFormat(), 'hints_left' => max(0, 3 - $s->getHintsUsed()),
            'progress' => ['cards' => $s->getCardsDone(), 'first_try' => $s->getCardsFirstTry(), 'target_cards' => $goal['target_cards'] ?? 0]];
    }

    public function session(TutorSession $s): array {
        $goal = json_decode($s->getGoalJson() ?? '{}', true, 512, JSON_THROW_ON_ERROR);
        // Internal mastery and misconception IDs are never part of the learner's goal.
        $goal = array_intersect_key($goal, array_flip(['due', 'target_cards', 'minutes', 'weak_objectives', 'open_misconceptions']));
        return ['id' => $s->getId(), 'phase' => $s->getPhase(), 'goal' => $goal];
    }

    /** Access is guarded by callers; only explicit learner fields are returned. */
    public function card(string $uid, TutorSession $s): array {
        if ($s->getCurrentQuestionId() === null) {
            return [];
        }
        $lang = $this->ai->resolveResponseLanguage($uid);
        $q = $this->translations->translateQuestion($this->questions->findWithSolution($s->getCurrentQuestionId(), $uid), $lang);
        $card = ['questionId' => $s->getCurrentQuestionId(), 'type' => $q['question_type'] ?? 'single', 'text' => $q['text'],
            'question' => $q['text'], 'scenario' => $q['scenario'] ?? null, 'format' => $s->getCurrentFormat(),
            'objective' => ($q['chapter_key'] ?? '') ?: 'pool:' . $q['pool_id']];
        foreach ($this->events->findBySession($s->getId()) as $event) {
            if ($event->getQuestionId() === $s->getCurrentQuestionId() && $event->getType() === 'card_issued') {
                $issued = json_decode($event->getPayloadJson() ?? '{}', true, 512, JSON_THROW_ON_ERROR);
                $card['objective'] = $issued['obj'] ?? $card['objective'];
            }
        }
        $unlocked = in_array($s->getPhase(), ['checked', 'needs_review'], true);
        if ($s->getPhase() !== 'recall' && ($q['question_type'] ?? 'single') !== 'open') {
            $byId = array_column($q['answers'], null, 'id');
            $card['options'] = [];
            foreach (json_decode($s->getOptionOrder() ?? '[]', true, 512, JSON_THROW_ON_ERROR) as $i => $id) {
                if (!isset($byId[$id])) {
                    throw new TutorDeniedException('card_changed', 409);
                }
                $o = ['id' => (int)$id, 'key' => chr(65 + $i), 'text' => $byId[$id]['text']];
                if ($unlocked) {
                    $o['is_correct'] = filter_var($byId[$id]['is_correct'], FILTER_VALIDATE_BOOLEAN);
                }
                $card['options'][] = $o;
            }
        }
        if ($unlocked) {
            $rich = $this->feedback->forQuestion($s->getCurrentQuestionId(), $lang) ?? [];
            $card['explanation'] = $q['explanation'] ?? null;
            $card['key_takeaway'] = $rich['key_takeaway'] ?? null;
            $card['option_feedback'] = $rich['option_feedback'] ?? [];
            if (($q['question_type'] ?? 'single') === 'open') {
                $card['model_answer'] = $q['answers'][0]['text'] ?? '';
            }
        }
        return $card;
    }

    public function selfAssess(string $uid, int $id, string $verdict): array {
        $s = $this->sessions->get($uid, $id);
        $this->guard->assert($uid, $s, false);
        if ($s->getPhase() !== 'needs_review' || $s->getCurrentItemId() === null) {
            throw new TutorDeniedException('already_checked', 409);
        }
        if (!in_array($verdict, ['had_it', 'partly', 'missed'], true)) {
            throw new TutorDeniedException('invalid_args', 400);
        }
        $rating = TutorRating::forSelf($verdict, $s->getHintsUsed());
        $this->db->beginTransaction();
        try {
            if (!$this->sessions->casPhase($s, ['needs_review'], 'checked', ['attempts_on_item' => 1])) {
                throw new TutorDeniedException('already_checked', 409);
            }
            $this->guard->assert($uid, $s, false);
            $history = $this->events->findBySession($s->getId());
            $obj = TutorStyleStats::objectiveOf($history, (int)$s->getCurrentQuestionId());
            if ($obj !== null) {
                $this->styles->attribute($history, (int)$s->getCurrentQuestionId(), $obj, $rating >= 2);
            }
            $review = $this->leitner->recordSelfRatedReview($s->getCurrentItemId(), $uid, $rating, $this->ai->resolveResponseLanguage($uid));
            $result = ['rating' => $rating, 'next_review_days' => $review['interval_days'] ?? null];
            $check = ['correct' => $rating >= 2, 'rating' => $rating];
            if (!$this->sessions->casPhase($s, ['checked'], 'checked', [
                'cards_done' => $s->getCardsDone() + 1,
                'cards_first_try' => $s->getCardsFirstTry() + (int)($verdict === 'had_it'),
                'last_check_json' => json_encode($check, JSON_THROW_ON_ERROR),
            ])) {
                throw new TutorDeniedException('already_checked', 409);
            }
            $this->sessions->appendEvent($s, 'self_assessed', $s->getCurrentQuestionId(), null,
                ['verdict' => $verdict, 'rating' => $rating], null);
            $this->db->commit();
            return ['result' => $result, 'state' => $this->state($s)];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
