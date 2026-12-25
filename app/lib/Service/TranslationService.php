<?php
declare(strict_types=1);
namespace OCA\Learning\Service;

use OCA\Learning\Db\QuestionTranslation;
use OCA\Learning\Db\QuestionTranslationMapper;
use OCA\Learning\Db\AnswerTranslation;
use OCA\Learning\Db\AnswerTranslationMapper;
use OCA\Learning\Db\PoolMapper;
use OCA\Learning\Db\PoolShareMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IDBConnection;

class TranslationService {
    private QuestionTranslationMapper $questionTransMapper;
    private AnswerTranslationMapper $answerTransMapper;
    private PoolMapper $poolMapper;
    private PoolShareMapper $shareMapper;
    private IDBConnection $db;

    /**
     * Languages a question or answer translation may have — the app's seven interface languages.
     * The one list for every place that accepts a content language (translation endpoints, the
     * pool imports, the personal content-language setting, the languages a pool is offered in);
     * the frontend's copy is src/utils/contentLanguages.js (a test compares the two). fr and uk
     * were missing until 5.18.0, together with the CHECK constraint on the translation tables of
     * PostgreSQL instances upgraded through 3.2 (widened by Version011600Date20261121140000).
     */
    public const ALLOWED_LANGS = ['de', 'en', 'fr', 'ru', 'ar', 'uk', 'zh'];

    public function __construct(
        QuestionTranslationMapper $questionTransMapper,
        AnswerTranslationMapper $answerTransMapper,
        PoolMapper $poolMapper,
        PoolShareMapper $shareMapper,
        IDBConnection $db
    ) {
        $this->questionTransMapper = $questionTransMapper;
        $this->answerTransMapper = $answerTransMapper;
        $this->poolMapper = $poolMapper;
        $this->shareMapper = $shareMapper;
        $this->db = $db;
    }

    private function hasPoolAccess(int $poolId, string $userId): bool {
        try {
            $this->poolMapper->find($poolId, $userId);
            return true;
        } catch (DoesNotExistException $e) {
            $share = $this->shareMapper->findByPoolAndUser($poolId, $userId);
            if ($share !== null) {
                return true;
            }
            return $this->hasCoursePoolAccess($poolId, $userId);
        }
    }

    private function hasCoursePoolAccess(int $poolId, string $userId): bool {
        $qb = $this->db->getQueryBuilder();
        $expr = $qb->expr();
        $qb->select('cp.id')
           ->from('learning_course_pools', 'cp')
           ->innerJoin('cp', 'learning_courses', 'c', $expr->eq('cp.course_id', 'c.id'))
           ->leftJoin('c', 'learning_course_members', 'cm', $expr->andX(
               $expr->eq('cm.course_id', 'c.id'),
               $expr->eq('cm.user_id', $qb->createNamedParameter($userId))
           ))
           ->where($expr->eq('cp.pool_id', $qb->createNamedParameter($poolId)))
           ->andWhere($expr->orX(
               $expr->eq('c.instructor_id', $qb->createNamedParameter($userId)),
               $expr->isNotNull('cm.id')
           ))
           ->setMaxResults(1);

        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();

        return $row !== false;
    }

    private function canEditPool(int $poolId, string $userId): bool {
        try {
            $this->poolMapper->find($poolId, $userId);
            return true; // Owner always has edit access
        } catch (DoesNotExistException $e) {
            $share = $this->shareMapper->findByPoolAndUser($poolId, $userId);
            return $share !== null && $share->getPermission() === 'edit';
        }
    }

    /**
     * SEC-MED-2: Verify user has edit access to the pool containing this answer
     */
    public function verifyAnswerEditAccess(int $answerId, string $userId): void {
        $qb = $this->db->getQueryBuilder();
        $qb->select('a.question_id', 'q.pool_id')
           ->from('learning_answers', 'a')
           ->innerJoin('a', 'learning_questions', 'q', 'a.question_id = q.id')
           ->where($qb->expr()->eq('a.id', $qb->createNamedParameter($answerId)));
        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();

        if (!$row) {
            throw new \Exception('Answer not found');
        }

        if (!$this->canEditPool((int)$row['pool_id'], $userId)) {
            throw new \Exception('No edit access to this answer');
        }
    }

    /** @return int the ID of the answer's question */
    public function verifyAnswerAccess(int $answerId, string $userId): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select('a.question_id', 'q.pool_id')
           ->from('learning_answers', 'a')
           ->innerJoin('a', 'learning_questions', 'q', 'a.question_id = q.id')
           ->where($qb->expr()->eq('a.id', $qb->createNamedParameter($answerId)));
        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();

        if (!$row) {
            throw new \Exception('Answer not found');
        }

        if (!$this->hasPoolAccess((int)$row['pool_id'], $userId)) {
            throw new \Exception('No access to this answer');
        }
        return (int)$row['question_id'];
    }

    /**
     * @param bool $suppressExplanation AUDIT MED-06: withhold translated explanations during an
     *   active exam (the base find() strips the source explanation; the translation table must
     *   not re-leak it). The caller passes QuestionService::isExamActiveForQuestion().
     */
    public function getQuestionTranslations(int $questionId, bool $suppressExplanation = false): array {
        $rows = $this->questionTransMapper->findByQuestion($questionId);
        if (!$suppressExplanation) {
            return $rows;
        }
        return array_map(static function ($t): array {
            $data = $t->jsonSerialize();
            // GitHub #66: the rich feedback is solution material as well (the per-option feedback
            // names the right answer); the hint is withheld with it, as in an exam attempt.
            unset($data['explanation'], $data['hint'], $data['background_fact'], $data['key_takeaway'], $data['option_feedback']);
            return $data;
        }, $rows);
    }

    /**
     * @param string|null $scenario null keeps a stored scenario translation (callers that predate
     *   the field), '' clears it.
     */
    /**
     * @param array<string, mixed>|null $richFeedback GitHub #66: hint, background_fact, key_takeaway,
     *   option_feedback ([{position, why, misconception}]) of this language; only the keys present
     *   are written (null or an absent key keeps the stored translation), checked by
     *   RichFeedbackFormat::normalize()
     */
    public function setQuestionTranslation(int $questionId, string $lang, string $text, ?string $explanation = null, ?string $scenario = null, ?array $richFeedback = null): QuestionTranslation {
        $this->validateLang($lang);
        $richFeedback = RichFeedbackFormat::normalize($richFeedback ?? []);
        if ($scenario !== null && mb_strlen($scenario) > QuestionService::SCENARIO_MAX_LENGTH) {
            throw new \InvalidArgumentException('Scenario must be max ' . QuestionService::SCENARIO_MAX_LENGTH . ' characters');
        }
        $scenario = $scenario === null ? null : (trim($scenario) === '' ? '' : $scenario);

        $existing = $this->questionTransMapper->findByQuestionAndLang($questionId, $lang);
        if ($existing !== null) {
            $existing->setText($text);
            $existing->setExplanation($explanation);
            if ($scenario !== null) {
                $existing->setScenario($scenario === '' ? null : $scenario);
            }
            self::applyRichFeedback($existing, $richFeedback);
            return $this->questionTransMapper->update($existing);
        }

        $trans = new QuestionTranslation();
        $trans->setQuestionId($questionId);
        $trans->setLang($lang);
        $trans->setText($text);
        $trans->setExplanation($explanation);
        $trans->setScenario($scenario === '' ? null : $scenario);
        self::applyRichFeedback($trans, $richFeedback);
        $trans->setCreatedAt(time());
        return $this->questionTransMapper->insert($trans);
    }

    /** @param array<string, mixed> $rich from RichFeedbackFormat::normalize() */
    private static function applyRichFeedback(QuestionTranslation $trans, array $rich): void {
        if (array_key_exists('hint', $rich)) {
            $trans->setHint($rich['hint']);
        }
        if (array_key_exists('background_fact', $rich)) {
            $trans->setBackgroundFact($rich['background_fact']);
        }
        if (array_key_exists('key_takeaway', $rich)) {
            $trans->setKeyTakeaway($rich['key_takeaway']);
        }
        if (array_key_exists('option_feedback', $rich)) {
            $trans->setOptionFeedback(RichFeedbackFormat::encodeOptions($rich['option_feedback']));
        }
    }

    /**
     * GitHub #66: the post-answer rich feedback (RichFeedbackService) in $lang. A translated field
     * replaces the original only where the original has one — a translation never brings back
     * feedback the author removed — and per option only for an option the original has feedback for.
     *
     * @param array<int, array{background_fact: ?string, key_takeaway: ?string, option_feedback: list<array{position: int, why: ?string, misconception: ?string}>}> $byQuestion
     * @return array<int, array{background_fact: ?string, key_takeaway: ?string, option_feedback: list<array{position: int, why: ?string, misconception: ?string}>}>
     */
    public function translateRichFeedback(array $byQuestion, ?string $lang): array {
        $lang = $this->normalizeLang($lang);
        if ($lang === null || $byQuestion === []) {
            return $byQuestion;
        }
        $translations = $this->getQuestionTranslationMap(array_keys($byQuestion), $lang);
        foreach ($byQuestion as $questionId => &$row) {
            $translation = $translations[$questionId] ?? null;
            if ($translation === null) {
                continue;
            }
            foreach (['background_fact', 'key_takeaway'] as $field) {
                if ($row[$field] !== null && trim((string)($translation[$field] ?? '')) !== '') {
                    $row[$field] = $translation[$field];
                }
            }
            $translatedOptions = [];
            foreach (RichFeedbackFormat::decodeOptions($translation['option_feedback'] ?? null) as $entry) {
                $translatedOptions[$entry['position']] = $entry;
            }
            foreach ($row['option_feedback'] as &$entry) {
                $t = $translatedOptions[$entry['position']] ?? null;
                if ($t === null) {
                    continue;
                }
                if ($entry['why'] !== null && $t['why'] !== null) {
                    $entry['why'] = $t['why'];
                }
                if ($entry['misconception'] !== null && $t['misconception'] !== null) {
                    $entry['misconception'] = $t['misconception'];
                }
            }
            unset($entry);
        }
        unset($row);
        return $byQuestion;
    }

    /**
     * GitHub #66: the answers of a question were saved anew (QuestionService::update) and moved
     * along $map (RichFeedbackFormat::positionMap). The translated option feedback is keyed by
     * position too, so it moves with them; feedback of an answer that is gone is removed, never
     * left behind for whichever answer now holds its position.
     *
     * @param array<int, int> $map old position → new position
     */
    public function remapOptionFeedback(int $questionId, array $map): void {
        foreach ($this->questionTransMapper->findByQuestion($questionId) as $translation) {
            $stored = $translation->getOptionFeedback();
            if ($stored === null || $stored === '') {
                continue;
            }
            $remapped = RichFeedbackFormat::encodeOptions(
                RichFeedbackFormat::remapOptions(RichFeedbackFormat::decodeOptions($stored), $map)
            );
            if ($remapped === $stored) {
                continue;
            }
            $translation->setOptionFeedback($remapped);
            $this->questionTransMapper->update($translation);
        }
    }

    public function deleteQuestionTranslation(int $questionId, string $lang): void {
        $existing = $this->questionTransMapper->findByQuestionAndLang($questionId, $lang);
        if ($existing !== null) {
            $this->questionTransMapper->delete($existing);
        }
    }

    public function getAnswerTranslations(int $answerId): array {
        return $this->answerTransMapper->findByAnswer($answerId);
    }

    public function setAnswerTranslation(int $answerId, string $lang, string $text): AnswerTranslation {
        $this->validateLang($lang);

        $existing = $this->answerTransMapper->findByAnswerAndLang($answerId, $lang);
        if ($existing !== null) {
            $existing->setText($text);
            return $this->answerTransMapper->update($existing);
        }

        $trans = new AnswerTranslation();
        $trans->setAnswerId($answerId);
        $trans->setLang($lang);
        $trans->setText($text);
        $trans->setCreatedAt(time());
        return $this->answerTransMapper->insert($trans);
    }

    public function deleteAnswerTranslation(int $answerId, string $lang): void {
        $existing = $this->answerTransMapper->findByAnswerAndLang($answerId, $lang);
        if ($existing !== null) {
            $this->answerTransMapper->delete($existing);
        }
    }

    public function normalizeLang(?string $lang): ?string {
        $lang = trim((string)$lang);
        if ($lang === '') {
            return null;
        }
        return in_array($lang, self::ALLOWED_LANGS, true) ? $lang : null;
    }

    public function translateQuestion(array $questionData, string $lang): array {
        $translated = $this->translateQuestions([$questionData], $lang);
        return $translated[0] ?? $questionData;
    }

    public function translateQuestions(array $questions, ?string $lang): array {
        $lang = $this->normalizeLang($lang);
        if ($lang === null || empty($questions)) {
            return $questions;
        }

        $questionIds = [];
        $answerIds = [];
        foreach ($questions as $questionData) {
            if (!$this->isTranslatableQuestion($questionData)) {
                continue;
            }
            $questionId = $this->extractQuestionId($questionData);
            if ($questionId > 0) {
                $questionIds[] = $questionId;
            }
            foreach ($questionData['answers'] ?? [] as $answerData) {
                $answerId = (int)($answerData['id'] ?? 0);
                if ($answerId > 0) {
                    $answerIds[] = $answerId;
                }
            }
        }

        $questionTranslations = $this->getQuestionTranslationMap(array_values(array_unique($questionIds)), $lang);
        $answerTranslations = $this->getAnswerTranslationMap(array_values(array_unique($answerIds)), $lang);

        return array_map(function (array $questionData) use ($questionTranslations, $answerTranslations) {
            return $this->applyTranslationsToQuestion($questionData, $questionTranslations, $answerTranslations);
        }, $questions);
    }

    public function translateAnswerRows(array $answerRows, ?string $lang): array {
        $lang = $this->normalizeLang($lang);
        if ($lang === null || empty($answerRows)) {
            return $answerRows;
        }

        $answerIds = [];
        foreach ($answerRows as $answerRow) {
            $answerId = (int)($answerRow['id'] ?? 0);
            if ($answerId > 0) {
                $answerIds[] = $answerId;
            }
        }

        $answerTranslations = $this->getAnswerTranslationMap(array_values(array_unique($answerIds)), $lang);

        return array_map(function (array $answerRow) use ($answerTranslations) {
            $answerId = (int)($answerRow['id'] ?? 0);
            if ($answerId > 0 && isset($answerTranslations[$answerId]) && $answerTranslations[$answerId] !== '') {
                $answerRow['text'] = $answerTranslations[$answerId];
            }
            return $answerRow;
        }, $answerRows);
    }

    public function translateReviewEntries(array $reviewEntries, ?string $lang): array {
        $lang = $this->normalizeLang($lang);
        if ($lang === null || empty($reviewEntries)) {
            return $reviewEntries;
        }

        $questionIds = [];
        $answerIds = [];
        foreach ($reviewEntries as $entry) {
            $questionId = (int)($entry['questionId'] ?? 0);
            if ($questionId > 0 && (($entry['questionType'] ?? '') !== 'pbq')) {
                $questionIds[] = $questionId;
            }
            foreach (($entry['correct_answer_ids'] ?? []) as $answerId) {
                $answerId = (int)$answerId;
                if ($answerId > 0) {
                    $answerIds[] = $answerId;
                }
            }
            foreach (($entry['answers'] ?? []) as $answerRow) {
                $answerId = (int)($answerRow['id'] ?? 0);
                if ($answerId > 0) {
                    $answerIds[] = $answerId;
                }
            }
        }

        $questionTranslations = $this->getQuestionTranslationMap(array_values(array_unique($questionIds)), $lang);
        $answerTranslations = $this->getAnswerTranslationMap(array_values(array_unique($answerIds)), $lang);

        return array_map(function (array $entry) use ($questionTranslations, $answerTranslations) {
            $questionId = (int)($entry['questionId'] ?? 0);
            $isPbq = ($entry['questionType'] ?? '') === 'pbq';

            if (!$isPbq && $questionId > 0 && isset($questionTranslations[$questionId])) {
                $translation = $questionTranslations[$questionId];
                if (($translation['text'] ?? '') !== '') {
                    $entry['questionText'] = $translation['text'];
                }
                // Only entries that carry an explanation at all (practice-exam reviews) get one.
                if (array_key_exists('explanation', $entry) && trim((string)($translation['explanation'] ?? '')) !== '') {
                    $entry['explanation'] = $translation['explanation'];
                }
                if (trim((string)($entry['scenario'] ?? '')) !== '' && trim((string)($translation['scenario'] ?? '')) !== '') {
                    $entry['scenario'] = $translation['scenario'];
                }
            }

            if (!empty($entry['answers']) && is_array($entry['answers'])) {
                $entry['answers'] = array_map(function (array $answerRow) use ($answerTranslations) {
                    $answerId = (int)($answerRow['id'] ?? 0);
                    if ($answerId > 0 && isset($answerTranslations[$answerId]) && $answerTranslations[$answerId] !== '') {
                        $answerRow['text'] = $answerTranslations[$answerId];
                    }
                    return $answerRow;
                }, $entry['answers']);
            }

            if (!empty($entry['correct_answer_ids']) && is_array($entry['correct_answer_ids'])) {
                $translatedTexts = [];
                foreach ($entry['correct_answer_ids'] as $index => $answerId) {
                    $answerId = (int)$answerId;
                    if ($answerId > 0 && isset($answerTranslations[$answerId]) && $answerTranslations[$answerId] !== '') {
                        $translatedTexts[] = $answerTranslations[$answerId];
                    } elseif (isset($entry['correct_answer_texts'][$index])) {
                        $translatedTexts[] = $entry['correct_answer_texts'][$index];
                    }
                }
                if (!empty($translatedTexts)) {
                    $entry['correct_answer_texts'] = $translatedTexts;
                }
            }

            return $entry;
        }, $reviewEntries);
    }

    private function validateLang(string $lang): void {
        if (!in_array($lang, self::ALLOWED_LANGS)) {
            throw new \InvalidArgumentException('Language must be one of: ' . implode(', ', self::ALLOWED_LANGS));
        }
    }

    private function extractQuestionId(array $questionData): int {
        return (int)($questionData['question_id'] ?? $questionData['id'] ?? 0);
    }

    private function isTranslatableQuestion(array $questionData): bool {
        if (($questionData['question_type'] ?? '') === 'pbq') {
            return false;
        }

        $pbqSubtype = $questionData['pbq_subtype'] ?? null;
        return $pbqSubtype === null || $pbqSubtype === '';
    }

    private function getQuestionTranslationMap(array $questionIds, string $lang): array {
        $translations = $this->questionTransMapper->findByQuestionsAndLang($questionIds, $lang);
        $map = [];
        foreach ($translations as $translation) {
            $map[(int)$translation->getQuestionId()] = [
                'text' => (string)$translation->getText(),
                'explanation' => $translation->getExplanation(),
                'scenario' => $translation->getScenario(),
                'hint' => $translation->getHint(),
                'background_fact' => $translation->getBackgroundFact(),
                'key_takeaway' => $translation->getKeyTakeaway(),
                'option_feedback' => $translation->getOptionFeedback(),
            ];
        }
        return $map;
    }

    private function getAnswerTranslationMap(array $answerIds, string $lang): array {
        $translations = $this->answerTransMapper->findByAnswersAndLang($answerIds, $lang);
        $map = [];
        foreach ($translations as $translation) {
            $map[(int)$translation->getAnswerId()] = (string)$translation->getText();
        }
        return $map;
    }

    private function applyTranslationsToQuestion(array $questionData, array $questionTranslations, array $answerTranslations): array {
        if (!$this->isTranslatableQuestion($questionData)) {
            return $questionData;
        }

        $questionId = $this->extractQuestionId($questionData);
        if ($questionId > 0 && isset($questionTranslations[$questionId])) {
            $translation = $questionTranslations[$questionId];
            if (($translation['text'] ?? '') !== '') {
                $questionData['text'] = $translation['text'];
            }
            // Only where the payload carries one: a question sent before the answer has none.
            if (array_key_exists('explanation', $questionData) && ($translation['explanation'] ?? null) !== null && $translation['explanation'] !== '') {
                $questionData['explanation'] = $translation['explanation'];
            }
            // An untranslated scenario keeps the original rather than vanishing.
            if (trim((string)($translation['scenario'] ?? '')) !== '' && trim((string)($questionData['scenario'] ?? '')) !== '') {
                $questionData['scenario'] = $translation['scenario'];
            }
            // GitHub #66: the hint, where the payload carries one (never in an exam attempt).
            if (trim((string)($translation['hint'] ?? '')) !== '' && trim((string)($questionData['hint'] ?? '')) !== '') {
                $questionData['hint'] = $translation['hint'];
            }
        }

        if (!empty($questionData['answers']) && is_array($questionData['answers'])) {
            $questionData['answers'] = array_map(function (array $answerData) use ($answerTranslations) {
                $answerId = (int)($answerData['id'] ?? 0);
                if ($answerId > 0 && isset($answerTranslations[$answerId]) && $answerTranslations[$answerId] !== '') {
                    $answerData['text'] = $answerTranslations[$answerId];
                }
                return $answerData;
            }, $questionData['answers']);
        }

        return $questionData;
    }
}
