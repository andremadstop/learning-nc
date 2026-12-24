<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Support;

use OCA\Learning\Db\Question;
use PHPUnit\Framework\MockObject\MockObject;

/** A mocked QuestionMapper that answers like the real one for a fixed set of questions. */
trait QuestionPoolStub {
    /**
     * Draw candidates carry only the columns the real query selects, so a test sees the difference
     * between them and the full rows. Reading a whole pool in full fails the test.
     *
     * @param list<Question> $questions in pool order
     */
    private function stubQuestions(MockObject $mapper, array $questions): void {
        $inPool = static fn (int $poolId): array => array_values(array_filter($questions, static fn (Question $q): bool => (int)$q->getPoolId() === $poolId));
        $byIds = static function (array $ids) use ($questions): array {
            $byId = [];
            foreach ($questions as $q) {
                $byId[(int)$q->getId()] = $q;
            }
            return array_values(array_filter(array_map(static fn (int $id): ?Question => $byId[$id] ?? null, $ids)));
        };
        $candidate = static function (Question $q): Question {
            $c = new Question();
            $c->setId($q->getId());
            $c->setPoolId($q->getPoolId());
            $c->setQuestionType($q->getQuestionType());
            $c->setDifficulty($q->getDifficulty());
            return $c;
        };
        $mapper->method('findDrawCandidatesByPoolId')->willReturnCallback(static fn (int $poolId): array => array_map($candidate, $inPool($poolId)));
        $mapper->method('findDrawCandidatesByIds')->willReturnCallback(static fn (array $ids): array => array_map($candidate, $byIds($ids)));
        $mapper->method('findByIds')->willReturnCallback($byIds);
        $mapper->method('findIdsInPoolOrder')->willReturnCallback(static fn (int $poolId): array => array_map(static fn (Question $q): int => (int)$q->getId(), $inPool($poolId)));
        $mapper->method('findByPoolId')->willThrowException(new \LogicException('The whole pool must not be read in full'));
    }
}
