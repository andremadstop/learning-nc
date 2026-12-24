<?php
declare(strict_types=1);

namespace OCA\Learning\Repair;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * No course may get the number of a course that an existing certificate was issued for.
 *
 * `occ learning:uninstall --execute --keep-certificates` leaves the certificates and removes the
 * course table with its number counter. After a reinstall the counter starts at 1 again: the first
 * new courses got the numbers the kept certificates name, and an old certificate of a person
 * enrolled there counted as this course's certificate (reports, renewal) and held the slot a new
 * certificate needs (active_idem_key "<user>:<course>").
 *
 * This step moves the counter past the highest course number any certificate names. The kept
 * certificates themselves stay as they are, they belong to a course that no longer exists, like
 * those of a deleted course, and go on verifying.
 *
 * It only ever raises the counter. Lowering it would hand out numbers in use or of deleted courses.
 *
 * Registered under <install> (the reinstall; runs before the first course can be created) and
 * <post-migration> (installs that were reinstalled before this step existed).
 */
class ReserveCertificateCourseIds implements IRepairStep {
    public function __construct(
        private IDBConnection $db,
    ) {
    }

    public function getName(): string {
        return 'Keep the course numbers of issued certificates reserved';
    }

    public function run(IOutput $output): void {
        $highest = $this->highestId('learning_certificates', 'course_id');
        if ($highest <= $this->highestId('learning_courses', 'id')) {
            return; // the counter is past this course, so it is past the certificates too
        }
        if ($this->db->getDatabaseProvider() === IDBConnection::PLATFORM_POSTGRES) {
            $this->raiseSequence($highest);
        } else {
            $this->raiseAutoIncrement($highest);
        }
    }

    private function highestId(string $table, string $column): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->max($column))->from($table);
        $result = $qb->executeQuery();
        $max = (int)$result->fetchOne();
        $result->closeCursor();
        return $max;
    }

    /** PostgreSQL: a row with an explicit id does not move the sequence, so it is set directly. */
    private function raiseSequence(int $highest): void {
        $result = $this->db->executeQuery("SELECT pg_get_serial_sequence('\"*PREFIX*learning_courses\"', 'id')");
        $sequence = $result->fetchOne();
        $result->closeCursor();
        if (!is_string($sequence) || $sequence === '') {
            throw new \RuntimeException('learning_courses.id has no sequence');
        }
        // The name comes from PostgreSQL, already quoted. A sequence nobody has used yet says
        // last_value = 1 with is_called = false: its next value is 1, not 2.
        $this->db->executeQuery(
            sprintf('SELECT setval(CAST(? AS regclass), %1$d) FROM %2$s WHERE last_value < %1$d OR (last_value = %1$d AND NOT is_called)', $highest, $sequence),
            [$sequence]
        )->closeCursor();
    }

    /**
     * MySQL, MariaDB and SQLite: a row with an explicit id moves the counter past it, never back,
     * and the counter stays when the row goes. Nobody sees the row: both writes are one transaction.
     */
    private function raiseAutoIncrement(int $highest): void {
        $this->db->beginTransaction();
        try {
            $insert = $this->db->getQueryBuilder();
            $insert->insert('learning_courses')->values([
                'id' => $insert->createNamedParameter($highest, IQueryBuilder::PARAM_INT),
                'title' => $insert->createNamedParameter('reserved'),
                'instructor_id' => $insert->createNamedParameter(''),
                'created_at' => $insert->createNamedParameter(0, IQueryBuilder::PARAM_INT),
                'updated_at' => $insert->createNamedParameter(0, IQueryBuilder::PARAM_INT),
            ])->executeStatement();
            $delete = $this->db->getQueryBuilder();
            $delete->delete('learning_courses')
                ->where($delete->expr()->eq('id', $delete->createNamedParameter($highest, IQueryBuilder::PARAM_INT)))
                ->executeStatement();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
