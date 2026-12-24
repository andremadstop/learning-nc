<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Listener;

use OCA\Learning\Listener\UserDeletedListener;
use OCA\Learning\Tests\Support\FakeResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\User\Events\UserDeletedEvent;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Decision E1 (a): when an account is deleted, its notice rows go with it, like its document
 * confirmations: reminders, deadline rows and the assignment ledger, each by user_id. The notice
 * itself and its versions are course data and stay.
 */
#[AllowMockObjectsWithoutExpectations]
class UserDeletedListenerNoticeTest extends TestCase {
    /**
     * Runs the listener against query builder doubles (it type-hints IQueryBuilder) and returns,
     * per deleted table, the where conditions and named parameters of each delete.
     *
     * @return array<string, list<array{where: list<mixed>, params: list<mixed>}>>
     */
    private function deletesFor(string $uid): array {
        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturn($uid);
        $deletes = [];
        $expr = $this->createMock(IExpressionBuilder::class);
        foreach (['eq', 'neq', 'lt', 'lte', 'gte', 'gt', 'in', 'like', 'iLike'] as $op) {
            $expr->method($op)->willReturnCallback(static fn ($l, $r) => ['type' => $op, 'left' => $l, 'right' => $r]);
        }
        $expr->method('isNull')->willReturnCallback(static fn ($f) => ['type' => 'isNull', 'field' => $f]);
        $expr->method('isNotNull')->willReturnCallback(static fn ($f) => ['type' => 'isNotNull', 'field' => $f]);
        $expr->method('andX')->willReturnCallback(static fn (...$c) => ['type' => 'andX', 'parts' => $c]);
        $expr->method('orX')->willReturnCallback(static fn (...$c) => ['type' => 'orX', 'parts' => $c]);

        $db = $this->createMock(IDBConnection::class);
        $db->method('getQueryBuilder')->willReturnCallback(function () use ($expr, &$deletes) {
            $state = ['table' => null, 'where' => [], 'params' => []];
            $qb = $this->createMock(IQueryBuilder::class);
            foreach (['insert', 'update', 'select', 'addSelect', 'from', 'values', 'set', 'orWhere', 'orderBy', 'addOrderBy', 'setMaxResults', 'setFirstResult'] as $fluent) {
                $qb->method($fluent)->willReturnSelf();
            }
            $qb->method('expr')->willReturn($expr);
            $qb->method('delete')->willReturnCallback(function (string $table) use ($qb, &$state) {
                $state['table'] = $table;
                return $qb;
            });
            $qb->method('where')->willReturnCallback(function ($c) use ($qb, &$state) {
                $state['where'][] = $c;
                return $qb;
            });
            $qb->method('andWhere')->willReturnCallback(function ($c) use ($qb, &$state) {
                $state['where'][] = $c;
                return $qb;
            });
            $qb->method('createNamedParameter')->willReturnCallback(function ($v, $t = null) use (&$state) {
                $state['params'][] = $v;
                return ['value' => $v];
            });
            $qb->method('executeQuery')->willReturn(new FakeResult());
            $qb->method('executeStatement')->willReturnCallback(function () use (&$state, &$deletes): int {
                if ($state['table'] !== null) {
                    $deletes[$state['table']][] = ['where' => $state['where'], 'params' => $state['params']];
                }
                return 0;
            });
            return $qb;
        });

        (new UserDeletedListener($db))->handle(new UserDeletedEvent($user));
        return $deletes;
    }

    public function testDeletesTheNoticeRowsOfThePerson(): void {
        $deletes = $this->deletesFor('gone');

        foreach (['learning_notice_reminders', 'learning_notice_dues', 'learning_notice_periods', 'learning_notice_assign'] as $table) {
            $this->assertArrayHasKey($table, $deletes, $table);
            $this->assertCount(1, $deletes[$table]);
            $this->assertSame(['gone'], $deletes[$table][0]['params'], $table . ' is deleted by the person only');
            $this->assertSame([['type' => 'eq', 'left' => 'user_id', 'right' => ['value' => 'gone']]], $deletes[$table][0]['where'], $table);
        }
    }

    public function testKeepsTheNoticeAndItsVersions(): void {
        $deletes = $this->deletesFor('gone');
        foreach (['learning_notices', 'learning_notice_versions', 'learning_notice_groups'] as $table) {
            $this->assertArrayNotHasKey($table, $deletes, $table);
        }
        // and the document opens keep being deleted as before
        $this->assertArrayHasKey('learning_doc_opens', $deletes);
    }

    public function testAnEmptyUidDeletesNothing(): void {
        $this->assertSame([], $this->deletesFor(''));
    }
}
