<?php
declare(strict_types=1);

namespace OCA\Learning\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * GitHub #75: the append-only confirmations of required documents (learning_doc_confirms,
 * Version011100). Rows are never updated; a newer row supersedes an older one only in the
 * validity rule (RequiredDocumentService::evaluate()).
 *
 * A confirmation belongs to the document of the course (course_id, document_id), not to the
 * registry row it was given on (content_id): making a file optional deletes its row, ticking it
 * again adds a new one, and the earlier confirmations are found again (GitHub #75). Only a legacy path
 * row without a document id is looked up by content_id.
 */
class DocConfirmMapper {
    public const TABLE = 'learning_doc_confirms';

    public function __construct(private IDBConnection $db) {
    }

    /**
     * Append a confirmation. Throws \OCP\DB\Exception (unique violation) for a second row of the
     * same user, content and second. $noticeVersionNo: the notice version the confirmation is for
     * (course type "notice" only); a regular course passes null and never writes the column.
     *
     * @throws \InvalidArgumentException a confirmation of a document without its version: such a
     *         row would count like one taken over from before 5.14.0 (GitHub #75, review)
     */
    public function insert(string $userId, int $contentId, int $courseId, int $confirmedAt, ?string $docVersion, ?int $documentId = null, ?int $noticeVersionNo = null): void {
        if ($documentId !== null && ($docVersion === null || $docVersion === '')) {
            throw new \InvalidArgumentException('A confirmation of a document needs the version of its file');
        }
        $qb = $this->db->getQueryBuilder();
        $values = [
            'user_id' => $qb->createNamedParameter($userId),
            'content_id' => $qb->createNamedParameter($contentId, IQueryBuilder::PARAM_INT),
            'course_id' => $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT),
            'confirmed_at' => $qb->createNamedParameter($confirmedAt, IQueryBuilder::PARAM_INT),
            'doc_version' => $qb->createNamedParameter($docVersion, $docVersion === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR),
            'document_id' => $qb->createNamedParameter($documentId, $documentId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
        ];
        if ($noticeVersionNo !== null) {
            $values['notice_version_no'] = $qb->createNamedParameter($noticeVersionNo, IQueryBuilder::PARAM_INT);
        }
        $qb->insert(self::TABLE)->values($values)->executeStatement();
    }

    /**
     * Notice-only batch reader for one learner. As in latestByUsers(..., true), the highest
     * notice version wins, then its newest confirmation, including confirmations on old
     * registry rows. Documents without a registry row cannot contribute a confirmation.
     *
     * Read by course and user, then restrict to the requested documents in PHP: no unbounded
     * document IN list, even when a course contains more than 1000 documents.
     *
     * @param array<int, array<int, int>> $documentOfByCourse course id => content id => document id
     * @return array<int, array<int, array{confirmed_at: int, doc_version: string|null, notice_version_no: int|null}>> course id => content id => row
     */
    public function latestNoticeByCoursesForUser(string $uid, array $documentOfByCourse): array {
        $contentOf = [];
        foreach ($documentOfByCourse as $courseId => $documentOf) {
            foreach ($documentOf as $contentId => $documentId) {
                $contentOf[$courseId][$documentId] = (int)$contentId;
            }
        }
        $latest = [];
        foreach (array_chunk(array_keys($contentOf), 999) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('course_id', 'document_id', 'confirmed_at', 'doc_version', 'notice_version_no')
                ->from(self::TABLE)
                ->where($qb->expr()->in('course_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)));
            $result = $qb->executeQuery();
            while ($row = $result->fetch()) {
                $courseId = (int)$row['course_id'];
                // Notice documents always have ids; legacy path-only confirmations do not count.
                $cid = $row['document_id'] !== null ? ($contentOf[$courseId][(int)$row['document_id']] ?? null) : null;
                if ($cid === null) {
                    continue;
                }
                $at = (int)$row['confirmed_at'];
                $noticeVersionNo = isset($row['notice_version_no']) ? (int)$row['notice_version_no'] : null;
                $known = $latest[$courseId][$cid] ?? null;
                $knownNo = $known === null ? null : ($known['notice_version_no'] ?? 0);
                if ($known === null || ($noticeVersionNo ?? 0) > $knownNo
                    || (($noticeVersionNo ?? 0) === $knownNo && $at > $known['confirmed_at'])) {
                    $latest[$courseId][$cid] = [
                        'confirmed_at' => $at,
                        'doc_version' => $row['doc_version'] !== null ? (string)$row['doc_version'] : null,
                        'notice_version_no' => $noticeVersionNo,
                    ];
                }
            }
            $result->closeCursor();
        }
        return $latest;
    }

    /**
     * The newest confirmation per (user, registry row) of one course. A row with a document id
     * gets the newest confirmation of that document in the course, given on any registry row
     * (also on one that was removed since); a row without one gets those given on itself.
     *
     * @param list<string> $userIds
     * @param array<int, int|null> $documentOf registry row id (content id) => document id, null for a legacy path row
     * @param bool $withNoticeVersion course type "notice": read notice_version_no too (a regular
     *        course never reads the column, and its rows keep their shape)
     * @return array<string, array<int, array{confirmed_at: int, doc_version: string|null, notice_version_no?: int|null}>> user => content id => row
     */
    public function latestByUsers(int $courseId, array $userIds, array $documentOf, bool $withNoticeVersion = false): array {
        if ($userIds === [] || $documentOf === []) {
            return [];
        }
        $contentOfDocument = []; // document id => content id (a document is required once per course)
        $legacyContentIds = [];
        foreach ($documentOf as $contentId => $documentId) {
            if ($documentId !== null) {
                $contentOfDocument[(int)$documentId] = (int)$contentId;
            } else {
                $legacyContentIds[] = (int)$contentId;
            }
        }
        $latest = [];
        foreach (array_chunk(array_values(array_unique($userIds)), 999) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $or = [];
            if ($contentOfDocument !== []) {
                $or[] = $qb->expr()->in('document_id', $qb->createNamedParameter(array_keys($contentOfDocument), IQueryBuilder::PARAM_INT_ARRAY));
            }
            if ($legacyContentIds !== []) {
                $or[] = $qb->expr()->andX(
                    $qb->expr()->isNull('document_id'),
                    $qb->expr()->in('content_id', $qb->createNamedParameter($legacyContentIds, IQueryBuilder::PARAM_INT_ARRAY))
                );
            }
            $qb->select('user_id', 'content_id', 'document_id', 'confirmed_at', 'doc_version');
            if ($withNoticeVersion) {
                $qb->addSelect('notice_version_no');
            }
            $qb->from(self::TABLE)
                ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
                ->andWhere($qb->expr()->in('user_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)))
                ->andWhere($qb->expr()->orX(...$or));
            $result = $qb->executeQuery();
            while ($row = $result->fetch()) {
                $uid = (string)$row['user_id'];
                $cid = $row['document_id'] !== null
                    ? ($contentOfDocument[(int)$row['document_id']] ?? null)
                    : (int)$row['content_id'];
                if ($cid === null) {
                    continue;
                }
                $at = (int)$row['confirmed_at'];
                if (!$withNoticeVersion) {
                    if (!isset($latest[$uid][$cid]) || $at > $latest[$uid][$cid]['confirmed_at']) {
                        $latest[$uid][$cid] = [
                            'confirmed_at' => $at,
                            'doc_version' => $row['doc_version'] !== null ? (string)$row['doc_version'] : null,
                        ];
                    }
                    continue;
                }
                $noticeVersionNo = isset($row['notice_version_no']) ? (int)$row['notice_version_no'] : null;
                $known = $latest[$uid][$cid] ?? null;
                // the highest notice version, then the newest of it (Codex review: a delayed
                // confirmation of an older version, committed after one of the latest, must not
                // displace it; the version, not the time, says what was confirmed)
                $knownNo = $known === null ? null : ($known['notice_version_no'] ?? 0);
                if ($known === null || ($noticeVersionNo ?? 0) > $knownNo
                    || (($noticeVersionNo ?? 0) === $knownNo && $at > $known['confirmed_at'])) {
                    $latest[$uid][$cid] = [
                        'confirmed_at' => $at,
                        'doc_version' => $row['doc_version'] !== null ? (string)$row['doc_version'] : null,
                        'notice_version_no' => $noticeVersionNo,
                    ];
                }
            }
            $result->closeCursor();
        }
        return $latest;
    }
}
