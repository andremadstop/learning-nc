<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Tutor;

use OCA\Learning\Db\TutorMisconceptionMapper;
use OCA\Learning\Db\TutorSessionMapper;

class TutorMasteryService {
    public function __construct(
        private TutorCandidateRepository $candidates,
        private MasteryCalculator $calculator,
        private TutorMisconceptionMapper $misconceptions,
        private TutorSessionMapper $sessions,
    ) {
    }

    /** @param list<int> $poolIds @param ?list<int> $questionFilter */
    public function learnerState(string $uid, array $poolIds, ?array $questionFilter = null): array {
        $snapshot = $this->snapshot($uid, $poolIds, $questionFilter);
        $weak = [];
        foreach ($snapshot['mastery'] as $key => $value) {
            if ($value['known']) {
                $weak[] = ['key' => (string)$key, 'title' => (string)$key, 'value' => $value['value'], 'known' => true];
            }
        }
        usort($weak, static fn(array $a, array $b): int => ($a['value'] <=> $b['value']) ?: strcmp($a['key'], $b['key']));
        $last = null;
        if ($poolIds !== []) {
            foreach ($this->sessions->findRecentByUser($uid) as $session) {
                if ($session->getStatus() === 'closed' && ($session->getPoolId() === null || in_array($session->getPoolId(), $poolIds, true))) {
                    // No stored text, unchecked JSON or answers escape through this summary.
                    $last = ['id' => $session->getId(), 'cards' => $session->getCardsDone(),
                        'first_try' => $session->getCardsFirstTry(), 'ended_at' => $session->getEndedAt()];
                    break;
                }
            }
        }
        return ['due' => $snapshot['due'], 'weak_objectives' => array_slice($weak, 0, 2),
            'open_misconceptions' => array_slice(array_map(static fn(array $m): array =>
                ['concept' => $m['concept'], 'objective' => $m['objective']], $snapshot['misconceptions']), 0, 5),
            'last_session' => $last];
    }

    /** Complete scoped facts for session goals/balances, never a stored estimate. */
    public function snapshot(string $uid, array $poolIds, ?array $questionFilter = null): array {
        $now = time();
        $tomorrowEnd = (new \DateTimeImmutable('tomorrow'))->setTime(23, 59, 59)->getTimestamp();
        $dueIds = [];
        $tomorrowIds = [];
        $newIds = [];
        $groups = [];
        $objectives = [];
        foreach ($this->candidates->rows($uid, $poolIds, $questionFilter) as $row) {
            $obj = TutorCandidateRepository::objective($row);
            $objectives[(int)$row['question_id']] = $obj;
            $groups[$obj] ??= ['correct' => 0, 'incorrect' => 0, 'r' => []];
            if (!isset($row['item_id'])) {
                $newIds[(int)$row['question_id']] = true; // distinct: a question may carry several objective tags
            }
            if (isset($row['item_id'], $row['next_review'])) {
                // distinct, like $newIds: a question may carry several objective tags
                if ((int)$row['next_review'] <= $now) {
                    $dueIds[(int)$row['question_id']] = true;
                }
                if ((int)$row['next_review'] <= $tomorrowEnd) {
                    $tomorrowIds[(int)$row['question_id']] = true;
                }
            }
            if (isset($row['last_reviewed'])) {
                $groups[$obj]['correct'] += (int)$row['correct_count'];
                $groups[$obj]['incorrect'] += (int)$row['incorrect_count'];
                $groups[$obj]['r'][] = $this->candidates->retrievability($row, $now) ?? 0.0;
            }
        }
        $mastery = [];
        foreach ($groups as $obj => $g) {
            $mastery[$obj] = $this->calculator->forObjective($g['correct'], $g['incorrect'], $g['r']);
        }
        $misc = [];
        if ($objectives !== []) {
            foreach ($this->misconceptions->findByUser($uid) as $m) {
                if (isset($objectives[$m->getQuestionId()])) {
                    $misc[] = ['id' => $m->getId(), 'concept' => $m->getConceptKey(),
                        'objective' => $objectives[$m->getQuestionId()], 'first_seen' => $m->getFirstSeen(),
                        'resolved_at' => $m->getResolvedAt(), 'seen_count' => $m->getSeenCount()];
                }
            }
        }
        usort($misc, static fn(array $a, array $b): int => $b['seen_count'] <=> $a['seen_count']);
        return ['due' => count($dueIds), 'due_tomorrow' => count($tomorrowIds), 'new_available' => count($newIds), 'mastery' => $mastery,
            'misconceptions' => array_values(array_filter($misc, static fn(array $m): bool => $m['resolved_at'] === null)),
            'all_misconceptions' => $misc, 'objectives' => $objectives];
    }
}
