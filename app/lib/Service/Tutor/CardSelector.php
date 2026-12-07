<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Tutor;

/**
 * Picks the next tutor card (plan §1.1 format, §1.2 selection). Pure: no I/O, deterministic.
 *
 * Session state $s:
 *  - recent: rated cards of this session, oldest first; `new` says whether the card had no
 *    Leitner item when it was served (needed for "never two new cards in a row").
 *  - newInSession: new cards served so far; cardsDone: cards rated so far.
 *  - mode: walk|due|weak|topic; focus: comma-separated objectives (topic mode: the topic key).
 *  - requeue: wrong-but-sure cards; each may come back once cardsDone >= after. The caller
 *    keeps their candidates in $c; every other card already rated this session is excluded.
 */
final class CardSelector {
    public const MAX_NEW_PER_SESSION = 5;
    private const OBJECTIVE_PATTERN = '/which of the following|all of the above|none of the above/i';

    /**
     * @param Candidate[] $c
     * @param array{recent:list<array{qid:int,obj:string,correct:bool,sure:?bool,new?:bool}>, newInSession:int, cardsDone:int, mode:string, focus:?string, requeue:list<array{qid:int,after:int}>} $s
     * @param array<string,array{value:float,known:bool}> $mastery
     * @param array<string,float> $misc open misconception weight per objective or concept key (1.0 option feedback, 0.5 otherwise)
     * @return array{questionId:int, format:string}|null
     */
    public function pick(array $c, array $s, array $mastery, array $misc, int $sessionId): ?array {
        $recent = $s['recent'];
        $cardsDone = $s['cardsDone'];
        $byId = [];
        foreach ($c as $cand) {
            if ($cand->type !== 'pbq') { // PBQ never reach the tutor; drop defensively
                $byId[$cand->questionId] = $cand;
            }
        }

        // Requeue first: a wrong-but-sure card returns as recall after at least 3 other cards.
        foreach ($s['requeue'] as $rq) {
            if ($cardsDone >= $rq['after'] && isset($byId[$rq['qid']])) {
                $cand = $byId[$rq['qid']];
                return ['questionId' => $cand->questionId, 'format' => $cand->type === 'open' ? 'open_input' : 'recall'];
            }
        }

        $rated = [];
        foreach ($recent as $r) {
            $rated[$r['qid']] = true;
        }
        $pool = array_values(array_filter($byId, static fn (Candidate $x): bool => !isset($rated[$x->questionId])));

        $pool = $this->applyMode($pool, $s['mode'], $s['focus'], $mastery);
        if ($pool === []) {
            return null;
        }

        $last = $recent === [] ? null : $recent[count($recent) - 1];
        $newLeft = $s['newInSession'] < self::MAX_NEW_PER_SESSION;
        // Hard cap: at most 5 new cards per session.
        if (!$newLeft) {
            $pool = array_values(array_filter($pool, static fn (Candidate $x): bool => $x->itemId !== null));
        }
        // Never two new cards in a row, never a third card of the same objective in a row,
        // every 4th card outside the focus: each only when an alternative exists.
        if ($last !== null && ($last['new'] ?? false)) {
            $pool = self::preferIfAny($pool, static fn (Candidate $x): bool => $x->itemId !== null);
        }
        $n = count($recent);
        if ($n >= 2 && $recent[$n - 1]['obj'] === $recent[$n - 2]['obj']) {
            $repeated = $recent[$n - 1]['obj'];
            $pool = self::preferIfAny($pool, static fn (Candidate $x): bool => $x->objective !== $repeated);
        }
        $focus = $s['mode'] !== 'topic' ? self::focusSet($s['focus']) : [];
        if ($focus !== [] && ($cardsDone + 1) % 4 === 0) {
            $pool = self::preferIfAny($pool, static fn (Candidate $x): bool => !isset($focus[$x->objective]));
        }
        if ($pool === []) {
            return null;
        }

        $acc6 = self::acc6($recent);
        $newBonus = $acc6 < 0.65 ? 0.0 : ($acc6 > 0.85 ? 1.2 : 0.8);
        $weakFactor = $acc6 > 0.85 ? 1.95 : 1.5;
        $lastObj = $last['obj'] ?? null;
        $objInLast5 = [];
        foreach (array_slice($recent, -5) as $r) {
            $objInLast5[$r['obj']] = ($objInLast5[$r['obj']] ?? 0) + 1;
        }

        $best = null;
        $bestScore = -INF;
        foreach ($pool as $cand) {
            $obj = $cand->objective;
            $m = $mastery[$obj] ?? null;
            $weak = ($m !== null && $m['known']) ? 1.0 - $m['value'] : 0.3;
            $isNew = $cand->itemId === null;
            $r = $cand->retrievability ?? 0.0;

            $score = 3.0 * ($cand->due ? 1 : 0) * (1.0 - $r)
                + $weakFactor * $weak
                + 1.0 * $this->miscWeight($cand, $misc)
                + ($isNew && $newLeft ? $newBonus : 0.0)
                + self::jitter($sessionId, $cand->questionId) * 0.1;
            if ($obj === $lastObj) {
                $score -= 2.0;
            }
            if (($objInLast5[$obj] ?? 0) >= 2) {
                $score -= 1.0;
            }
            if (isset($focus[$obj])) {
                $score += 1.0;
            }
            if ($acc6 < 0.65 && (($cand->retrievability !== null && $cand->retrievability >= 0.7) || ($m !== null && $m['value'] >= 0.6))) {
                $score += 1.0;
            }

            if ($score > $bestScore || ($score === $bestScore && $best !== null && $cand->questionId < $best->questionId)) {
                $best = $cand;
                $bestScore = $score;
            }
        }
        if ($best === null) {
            return null;
        }

        return ['questionId' => $best->questionId, 'format' => $this->format($best, $this->miscWeight($best, $misc) > 0.0)];
    }

    /** §1.1: recall | awaiting_answer | open_input. */
    public function format(Candidate $c, bool $openMisconception): string {
        if ($c->type === 'open') {
            return 'open_input';
        }
        if (in_array($c->type, ['single', 'multi'], true)
            && ($c->itemId === null || ($c->retrievability !== null && $c->retrievability < 0.6) || $c->box <= 2 || $openMisconception)
            && !$c->optionsListStyle
            && $c->textLength >= 40) {
            return 'recall';
        }
        return 'awaiting_answer';
    }

    /** True when the question text only makes sense with its options visible. */
    public static function needsOptions(string $text): bool {
        return preg_match(self::OBJECTIVE_PATTERN, $text) === 1;
    }

    public static function jitter(int $sessionId, int $qid): float {
        return (crc32($sessionId . ':' . $qid) % 1000) / 1000;
    }

    /**
     * @param list<Candidate> $pool
     * @param array<string,array{value:float,known:bool}> $mastery
     * @return list<Candidate>
     */
    private function applyMode(array $pool, string $mode, ?string $focus, array $mastery): array {
        switch ($mode) {
            case 'due':
                $due = array_values(array_filter($pool, static fn (Candidate $x): bool => $x->due));
                return $due !== [] ? $due : $this->applyMode($pool, 'weak', $focus, $mastery);
            case 'weak':
                $known = [];
                foreach ($pool as $cand) {
                    $m = $mastery[$cand->objective] ?? null;
                    if ($m !== null && $m['known']) {
                        $known[$cand->objective] = $m['value'];
                    }
                }
                if ($known === []) {
                    return $pool;
                }
                asort($known);
                $weakest = array_flip(array_slice(array_keys($known), 0, 2));
                return array_values(array_filter($pool, static fn (Candidate $x): bool => isset($weakest[$x->objective])));
            case 'topic':
                $topic = trim((string)$focus);
                if ($topic === '') {
                    return [];
                }
                return array_values(array_filter($pool, static fn (Candidate $x): bool => $x->objective === $topic || in_array($topic, $x->concepts, true)));
            default:
                return $pool;
        }
    }

    /** @param array<string,float> $misc */
    private function miscWeight(Candidate $cand, array $misc): float {
        $w = $misc[$cand->objective] ?? 0.0;
        foreach ($cand->concepts as $concept) {
            $w = max($w, $misc[$concept] ?? 0.0);
        }
        return $w;
    }

    /** @param list<array{correct:bool}> $recent */
    private static function acc6(array $recent): float {
        $last6 = array_slice($recent, -6);
        if ($last6 === []) {
            return 0.8;
        }
        return count(array_filter($last6, static fn (array $r): bool => $r['correct'])) / count($last6);
    }

    /** @return array<string,true> */
    private static function focusSet(?string $focus): array {
        $set = [];
        foreach (explode(',', (string)$focus) as $f) {
            $f = trim($f);
            if ($f !== '') {
                $set[$f] = true;
            }
        }
        return $set;
    }

    /**
     * @param list<Candidate> $pool
     * @param callable(Candidate): bool $keep
     * @return list<Candidate>
     */
    private static function preferIfAny(array $pool, callable $keep): array {
        $kept = array_values(array_filter($pool, $keep));
        return $kept !== [] ? $kept : $pool;
    }
}
