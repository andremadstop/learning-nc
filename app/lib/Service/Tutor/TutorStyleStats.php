<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Tutor;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Anonymous learning from all learners (S20): which explanation style was followed by a correct
 * attempt on the same objective. learning_q_style_stats holds (question, style, attempts, hits) and
 * nothing else: no user, no time, no text, so an increment cannot be tied to a session.
 *
 * Attribution window: the next graded attempt on the SAME objective within the SAME session,
 * counted once per styled explanation. CardSelector interleaves objectives on purpose, so "the very
 * next card" would almost never qualify. The history dispatch already loads is enough.
 */
class TutorStyleStats {
    public const STYLES = ['analogy', 'example', 'steps'];
    public const MIN_ATTEMPTS = 5;
    /** Attempts over the compared styles before the crowd style is used. Attempts, not learners: no k-anonymity bound, it only picks a prompt style. */
    public const MIN_TOTAL = 15;
    private const GRADED = ['answer_checked', 'practice_only', 'self_assessed'];

    public function __construct(private IDBConnection $db) {
    }

    /** Objective key a card was issued with, from the session's own events. */
    public static function objectiveOf(array $history, int $questionId): ?string {
        $obj = null;
        foreach ($history as $e) {
            if ($e->getType() === 'card_issued' && $e->getQuestionId() === $questionId) {
                $p = json_decode($e->getPayloadJson() ?? '{}', true);
                $obj = is_array($p) && is_string($p['obj'] ?? null) ? $p['obj'] : $obj;
            }
        }
        return $obj;
    }

    /**
     * Call BEFORE the current attempt's event is appended.
     *
     * @param array<\OCA\Learning\Db\TutorEvent> $history
     */
    public function attribute(array $history, int $currentQid, string $currentObj, bool $correct): void {
        $objOf = [];
        foreach ($history as $e) {
            if ($e->getType() === 'card_issued' && $e->getQuestionId() !== null) {
                $p = json_decode($e->getPayloadJson() ?? '{}', true);
                $objOf[$e->getQuestionId()] = is_array($p) ? ($p['obj'] ?? null) : null;
            }
        }
        for ($i = count($history) - 1; $i >= 0; $i--) {
            $e = $history[$i];
            if (in_array($e->getType(), self::GRADED, true)) {
                if (($objOf[$e->getQuestionId()] ?? null) === $currentObj) {
                    return; // the styled explanation, if any, was already consumed by a later attempt
                }
                continue;
            }
            // A styled turn on the card being answered now ran after its solution was shown: not an earlier explanation.
            if ($e->getType() !== 'turn' || $e->getQuestionId() === null || $e->getQuestionId() === $currentQid) {
                continue;
            }
            $p = json_decode($e->getPayloadJson() ?? '{}', true);
            if (is_array($p) && in_array($p['style'] ?? null, self::STYLES, true) && ($p['obj'] ?? null) === $currentObj) {
                $this->increment($e->getQuestionId(), $p['style'], $correct);
                return;
            }
        }
    }

    /** Best style of a question by the smoothed hit rate; null without a comparison of two styles. */
    public function bestStyle(int $questionId): ?string {
        $qb = $this->db->getQueryBuilder();
        $qb->select('style', 'attempts', 'hits')->from('learning_q_style_stats')
            ->where($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->gte('attempts', $qb->createNamedParameter(self::MIN_ATTEMPTS, IQueryBuilder::PARAM_INT)));
        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();
        return self::pick($rows);
    }

    /**
     * @param list<array{style: string, attempts: int|string, hits: int|string}> $rows
     */
    public static function pick(array $rows): ?string {
        $scores = [];
        foreach ($rows as $row) {
            if (in_array($row['style'], self::STYLES, true) && (int)$row['attempts'] >= self::MIN_ATTEMPTS) {
                $scores[$row['style']] = ((int)$row['hits'] + 1) / ((int)$row['attempts'] + 2);
            }
        }
        $total = 0;
        foreach ($rows as $row) {
            if (isset($scores[$row['style']])) {
                $total += (int)$row['attempts'];
            }
        }
        if (count($scores) < 2 || $total < self::MIN_TOTAL) {
            return null;
        }
        $best = null;
        foreach (self::STYLES as $style) { // tie order: analogy, example, steps
            if (isset($scores[$style]) && ($best === null || $scores[$style] > $scores[$best])) {
                $best = $style;
            }
        }
        return $best;
    }

    private function increment(int $questionId, string $style, bool $hit): void {
        $this->db->insertIgnoreConflict('learning_q_style_stats', [
            'question_id' => $questionId, 'style' => $style, 'attempts' => 0, 'hits' => 0,
        ]);
        $qb = $this->db->getQueryBuilder();
        $qb->update('learning_q_style_stats')
            ->set('attempts', $qb->createFunction('attempts + 1'))
            ->set('hits', $qb->createFunction('hits + ' . ($hit ? 1 : 0)))
            ->where($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('style', $qb->createNamedParameter($style)));
        $qb->executeStatement();
    }
}
