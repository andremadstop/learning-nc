<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\Db\Pool;
use OCA\Learning\Db\PoolMapper;
use OCA\Learning\Service\QuestionService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Saving a question recreated all its answers: a running exam then sent ids that no longer existed,
 * and the answers' translations were gone, even when only the explanation had changed.
 */
final class QuestionUpdateKeepsAnswersTest extends TestCase {
    private const OWNER = 'keep-answers';

    private IDBConnection $db;
    private int $poolId = 0;

    protected function setUp(): void {
        $this->db = Server::get(IDBConnection::class);
        $pool = new Pool();
        $pool->setUserId(self::OWNER);
        $pool->setName('Keep answers');
        $pool->setCreatedAt(1);
        $pool->setUpdatedAt(1);
        $this->poolId = (int)Server::get(PoolMapper::class)->insert($pool)->getId();
    }

    protected function tearDown(): void {
        $qb = $this->db->getQueryBuilder();
        $qb->delete('learning_pools')->where($qb->expr()->eq('id', $qb->createNamedParameter($this->poolId, IQueryBuilder::PARAM_INT)))->executeStatement();
    }

    public function testUnchangedAnswersKeepTheirRowAndTranslation(): void {
        $service = Server::get(QuestionService::class);
        $created = $service->create($this->poolId, self::OWNER, 'Q?', null, null, [
            ['text' => 'A', 'is_correct' => true], ['text' => 'B', 'is_correct' => false], ['text' => 'C', 'is_correct' => false],
        ]);
        $ids = array_column($created['answers'], 'id', 'text');
        foreach ($ids as $text => $id) {
            $this->translate($id, $text . '-en');
        }

        // reordered, B's text corrected, the solution moved
        $saved = $service->update((int)$created['id'], self::OWNER, 'Q?', 'New explanation', null, [
            ['text' => 'C', 'is_correct' => true], ['text' => 'A', 'is_correct' => false], ['text' => 'B2', 'is_correct' => false],
        ]);

        $after = array_column($saved['answers'], 'id', 'text');
        $this->assertSame([$ids['C'], $ids['A']], [$after['C'], $after['A']]);
        $this->assertNotSame($ids['B'], $after['B2'], 'a changed text is a new answer');
        $this->assertSame(['A-en', 'C-en'], $this->translations([$after['A'], $after['C'], $after['B2']]), 'the corrected text does not take the old translation');
        $this->assertSame([['C', 0, true], ['A', 1, false], ['B2', 2, false]], $this->stored((int)$created['id']));
    }

    private function translate(int $answerId, string $text): void {
        $qb = $this->db->getQueryBuilder();
        $qb->insert('learning_ans_translations')->values([
            'answer_id' => $qb->createNamedParameter($answerId, IQueryBuilder::PARAM_INT),
            'lang' => $qb->createNamedParameter('en'),
            'text' => $qb->createNamedParameter($text),
        ])->executeStatement();
    }

    /**
     * @param list<int> $answerIds
     * @return list<string>
     */
    private function translations(array $answerIds): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('text')->from('learning_ans_translations')
            ->where($qb->expr()->in('answer_id', $qb->createNamedParameter($answerIds, IQueryBuilder::PARAM_INT_ARRAY)))
            ->orderBy('text');
        $result = $qb->executeQuery();
        $texts = array_column($result->fetchAll(), 'text');
        $result->closeCursor();
        return $texts;
    }

    /** @return list<array{string, int, bool}> */
    private function stored(int $questionId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('text', 'position', 'is_correct')->from('learning_answers')
            ->where($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId, IQueryBuilder::PARAM_INT)))
            ->orderBy('position');
        $result = $qb->executeQuery();
        $rows = array_map(static fn (array $r): array => [(string)$r['text'], (int)$r['position'], (bool)$r['is_correct']], $result->fetchAll());
        $result->closeCursor();
        return $rows;
    }
}
