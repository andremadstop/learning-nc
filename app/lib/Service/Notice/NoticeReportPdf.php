<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Notice;

use OCA\Learning\Service\CertIssuerName;
use OCA\Learning\Service\CsvExportL10n;
use OCA\Learning\Service\ReportPerson;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * The report of a notice as PDF: the same NoticeReportService::build() result as the table and
 * the CSV, laid out per document (version list, summary bar, one row per person) for
 * NoticePdfRenderer, in the caller's language and right to left for Arabic.
 *
 * The footer of every page names the sha256 of the CSV file of the same moment
 * (BOM + NoticeReportCsv::body() of the same report, in the same language) and the head of the audit
 * chain (learning_audit_chain_state, read only), so a printed report can be matched to its CSV and
 * to the audit log. Times are in the notice's timezone.
 */
class NoticeReportPdf {
    /** More lines (person × document) than this are refused with 413: filter the report first. */
    public const MAX_ROWS = 20000;

    private const RTL_LANGUAGES = ['ar', 'fa', 'he', 'ur'];

    public function __construct(
        private NoticePdfRenderer $renderer,
        private NoticeDocumentService $documents,
        private CertIssuerName $issuerName,
        private IDBConnection $db,
        private IUserManager $userManager,
        private LoggerInterface $logger,
        private ?IL10N $l10n = null,
    ) {
    }

    public function isAvailable(): bool {
        return $this->renderer->isAvailable();
    }

    /**
     * The PDF of a report the actor may see (build() checked that) and the number of its lines.
     *
     * @param array<string, mixed> $report NoticeReportService::build() for these filters
     * @return array{pdf: string, rows: int, csv_sha256: string}
     * @throws NoticeException too_many_rows (413) above MAX_ROWS lines
     * @throws \RuntimeException the library is missing or failed
     */
    public function export(int $courseId, string $actor, array $report, ?string $status, ?int $documentId, int $now): array {
        $csvL10n = new CsvExportL10n($this->l10n);
        $lines = (new NoticeReportCsv($csvL10n))->lines($report);
        $rows = count($lines) - 1;
        if ($rows > self::MAX_ROWS) {
            throw new NoticeException('too_many_rows', 413, ['max_rows' => self::MAX_ROWS, 'rows' => $rows]);
        }
        // The bytes NoticeController::reportCsv() sends, BOM included: sha256sum of the downloaded
        // file must give the number in the footer.
        $csvSha256 = hash('sha256', CsvExportL10n::BOM . implode("\n", $lines));
        $model = $this->model($courseId, $actor, $report, $status, $documentId, $now, $csvSha256, $csvL10n);
        return ['pdf' => $this->renderer->render($model), 'rows' => $rows, 'csv_sha256' => $csvSha256];
    }

    /**
     * The layout model of NoticePdfRenderer::render(): every text translated and formatted.
     *
     * @param array<string, mixed> $report
     * @return array{title: string, rtl: bool, meta: list<array{0: string, 1: string}>, sections: list<array{heading: string, lines: list<string>, bar: list<array{status: string, count: int}>, columns: list<array{label: string, width: float}>, rows: list<list<string>>, empty: string}>, footer: string, page_label: string, created_at: int}
     */
    public function model(int $courseId, string $actor, array $report, ?string $status, ?int $documentId, int $now, string $csvSha256, ?CsvExportL10n $csvL10n = null): array {
        $csvL10n ??= new CsvExportL10n($this->l10n);
        $course = $this->documents->managedNotice($courseId, $actor);
        $zone = new \DateTimeZone(NoticeDeadline::timezone((string)($report['timezone'] ?? '')));
        $all = $this->t('alle');
        $statuses = NoticeReportService::statuses($status);

        $documentTitles = [];
        foreach ((array)($report['documents'] ?? []) as $doc) {
            $documentTitles[(int)$doc['document_id']] = (string)$doc['title'];
        }
        $groupNames = [];
        foreach ((array)($report['groups'] ?? []) as $group) {
            $groupNames[(string)$group['group_id']] = (string)$group['display_name'];
        }
        $actorName = ReportPerson::safeDisplayName($this->userManager->get($actor)?->getDisplayName(), $actor);

        $meta = [
            [$this->t('Organisation'), $this->issuerName->fallback()],
            [$this->t('Zeitzone des Aushangs'), $zone->getName()],
            [$this->t('Erstellt am'), self::time($now, $zone)],
            [$this->t('Erstellt von'), $actorName],
            [$this->t('Filter'), $this->t('Status: %1$s · Dokument: %2$s', [
                $statuses !== null ? implode(', ', array_map($csvL10n->noticeStatus(...), $statuses)) : $all,
                $documentId !== null ? ($documentTitles[$documentId] ?? (string)$documentId) : $all,
            ])],
        ];
        if (($report['published'] ?? true) === false) {
            $meta[] = [$this->t('Status'), $csvL10n->noticeStatus(null)];
        }

        $header = $csvL10n->noticeHeader();
        $columns = [];
        foreach ([[0, 2.2], [1, 1.6], [2, 1.2], [8, 1.2], [9, 1.3], [10, 1.2], [11, 0.8], [12, 0.8], [13, 1.2], [3, 1.1], [4, 1.3]] as [$index, $width]) {
            $columns[] = ['label' => $header[$index], 'width' => $width];
        }

        $sections = [];
        foreach ((array)($report['documents'] ?? []) as $doc) {
            $docId = (int)$doc['document_id'];
            $lines = [];
            foreach ($this->versions($courseId, $docId, $actor) as $version) {
                $line = $this->t('Version %1$s vom %2$s · SHA256 %3$s', [
                    (string)$version['version_no'],
                    self::time((int)$version['published_at'], $zone),
                    substr((string)$version['content_sha256'], 0, 12),
                ]);
                $note = trim((string)($version['change_note'] ?? ''));
                $lines[] = $note !== '' ? $line . ' · ' . $note : $line;
            }
            if (($doc['unavailable'] ?? false) === true) {
                $lines[] = $this->t('Datei gerade nicht lesbar');
            }
            $counts = (array)($doc['counts'] ?? []);
            $bar = [];
            $numbers = ['{assigned}' => (string)(int)($counts['assigned'] ?? 0)];
            foreach ([NoticeStatus::ON_TIME, NoticeStatus::LATE, NoticeStatus::OPEN, NoticeStatus::OVERDUE, NoticeStatus::DISABLED, NoticeStatus::LEFT] as $state) {
                $bar[] = ['status' => $state, 'count' => (int)($counts[$state] ?? 0)];
                $numbers['{' . $state . '}'] = (string)(int)($counts[$state] ?? 0);
            }
            // the same sentence as the report on screen (NoticeReport.vue countsText)
            $summary = strtr($this->t('{assigned} zugewiesen: {on_time} rechtzeitig, {late} verspätet, {open} offen, {overdue} überfällig; {left} ausgeschieden'), $numbers);
            if ((int)($counts[NoticeStatus::DISABLED] ?? 0) > 0) {
                $summary .= ' · ' . strtr($this->t('{disabled} mit deaktiviertem Konto'), $numbers);
            }
            $lines[] = $summary;

            $rows = [];
            foreach ((array)($report['rows'] ?? []) as $row) {
                foreach ((array)($row['documents'] ?? []) as $cell) {
                    if ((int)$cell['document_id'] !== $docId) {
                        continue;
                    }
                    $via = $csvL10n->noticeVia(
                        ($row['via']['direct'] ?? false) === true,
                        array_map(static fn ($id): string => $groupNames[(string)$id] ?? (string)$id, array_values((array)($row['via']['groups'] ?? []))),
                    );
                    $leftAt = self::int($row['left_at'] ?? null);
                    $state = $csvL10n->noticeStatus(isset($cell['status']) ? (string)$cell['status'] : null);
                    if (($row['account_disabled'] ?? false) === true) {
                        $state .= ' · ' . $csvL10n->noticeStatus(NoticeStatus::DISABLED);
                    }
                    $rows[] = [
                        (string)$row['display_name'],
                        $via,
                        self::time(self::int($row['assigned_at'] ?? null), $zone),
                        self::time(self::int($cell['due_at'] ?? null), $zone),
                        $state,
                        self::time(self::int($cell['confirmed_at'] ?? null), $zone),
                        isset($cell['confirmed_version_no']) ? (string)(int)$cell['confirmed_version_no'] : '',
                        isset($cell['days_late']) ? (string)(int)$cell['days_late'] : '',
                        self::time(self::int($row['last_reminded_at'] ?? null), $zone),
                        self::time($leftAt, $zone),
                        $leftAt !== null ? $csvL10n->noticeLeftReason(isset($row['left_reason']) ? (string)$row['left_reason'] : null) : '',
                    ];
                }
            }
            $sections[] = [
                'heading' => (string)$doc['title'],
                'lines' => $lines,
                'bar' => $bar,
                'columns' => $columns,
                'rows' => $rows,
                'empty' => $this->t('Niemand in dieser Auswahl.'),
            ];
        }

        return [
            'title' => $this->t('Aushang: %s', [(string)$course->getTitle()]),
            'rtl' => $this->isRtl(),
            'meta' => $meta,
            'sections' => $sections,
            'footer' => $this->t('CSV (SHA-256): %1$s · Audit-Kette: %2$s', [$csvSha256, $this->chainHead()]),
            'page_label' => $this->t('Seite %1$s von %2$s', ['{page}', '{pages}']),
            'created_at' => $now,
        ];
    }

    /** learning-notice-<courseId>-<yyyymmdd>.pdf, the day in the notice's timezone (as the CSV). */
    public static function fileName(int $courseId, int $now, string $timezone): string {
        return substr(NoticeReportCsv::fileName($courseId, $now, $timezone), 0, -strlen('.csv')) . '.pdf';
    }

    /**
     * The version history of a document, newest first; empty (and logged) when it cannot be read,
     * the report is printed anyway.
     *
     * @return list<array<string, mixed>>
     */
    private function versions(int $courseId, int $documentId, string $actor): array {
        try {
            return $this->documents->listVersions($courseId, $documentId, $actor);
        } catch (\Throwable $e) {
            $this->logger->warning('Notice PDF: the versions of a document could not be read: {msg}', ['app' => 'learning', 'msg' => $e->getMessage(), 'course_id' => $courseId]);
            return [];
        }
    }

    /** "entry <seq> (<hash, 12 characters>)" of the audit chain head, or "–" when it cannot be read. */
    private function chainHead(): string {
        try {
            $qb = $this->db->getQueryBuilder();
            $result = $qb->select('last_seq', 'last_hash')
                ->from('learning_audit_chain_state')
                ->where($qb->expr()->eq('id', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
                ->setMaxResults(1)
                ->executeQuery();
            $state = $result->fetch();
            $result->closeCursor();
        } catch (\Throwable $e) {
            $this->logger->warning('Notice PDF: the audit chain head could not be read: {msg}', ['app' => 'learning', 'msg' => $e->getMessage()]);
            return '–';
        }
        if (!is_array($state)) {
            return '–';
        }
        return (string)(int)$state['last_seq'] . ' (' . substr((string)$state['last_hash'], 0, 12) . ')';
    }

    private function isRtl(): bool {
        $code = $this->l10n?->getLanguageCode() ?? '';
        return in_array(strtolower(explode('_', $code)[0]), self::RTL_LANGUAGES, true);
    }

    /** @param list<string> $params */
    private function t(string $text, array $params = []): string {
        if ($this->l10n !== null) {
            return $this->l10n->t($text, $params);
        }
        return $params === [] ? $text : vsprintf($text, $params);
    }

    private static function int(mixed $value): ?int {
        return $value === null || $value === '' ? null : (int)$value;
    }

    /** "2026-12-15 14:30" in the zone (never date(), which is UTC in Nextcloud); empty for none. */
    private static function time(?int $epoch, \DateTimeZone $zone): string {
        return $epoch === null ? '' : (new \DateTimeImmutable('@' . $epoch))->setTimezone($zone)->format('Y-m-d H:i');
    }
}
