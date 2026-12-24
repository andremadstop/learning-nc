<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Notice;

use OCA\Learning\Db\Course;
use OCA\Learning\Service\CertIssuerName;
use OCA\Learning\Service\CsvExportL10n;
use OCA\Learning\Service\Notice\NoticeDocumentService;
use OCA\Learning\Service\Notice\NoticeException;
use OCA\Learning\Service\Notice\NoticePdfRenderer;
use OCA\Learning\Service\Notice\NoticeReportCsv;
use OCA\Learning\Service\Notice\NoticeReportPdf;
use OCA\Learning\Service\Notice\NoticeReportService;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCA\Learning\Tests\Support\FakeQueryBuilder;
use OCA\Learning\Tests\Support\FakeResult;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The report of a notice as a PDF layout (NoticeReportPdf), with a renderer that only records:
 *  - the footer names the sha256 of the CSV of the same report in the same language, and the
 *    head of the audit chain;
 *  - one section per document with its versions, the summary and one line per person;
 *  - more than MAX_ROWS lines are refused with 413 before anything is drawn;
 *  - Arabic is laid out right to left.
 * That the real library draws it is TcLibNoticeRendererTest.
 */
#[AllowMockObjectsWithoutExpectations]
class NoticeReportPdfTest extends TestCase {
    /** @var list<array<string, mixed>> */
    private array $drawn = [];

    public static function catalogue(string $lang, TestCase $test): IL10N {
        $file = __DIR__ . '/../../../../l10n/' . $lang . '.json';
        $translations = json_decode((string)file_get_contents($file), true)['translations'];
        $l = (new \ReflectionMethod($test, 'createMock'))->invoke($test, IL10N::class);
        $l->method('t')->willReturnCallback(
            static fn (string $text, $params = []): string => vsprintf($translations[$text] ?? $text, (array)$params)
        );
        $l->method('getLanguageCode')->willReturn($lang);
        return $l;
    }

    /** Two documents, three people: Lea (direct + group), Tom (group only), Ina (left). */
    public static function report(): array {
        $cell = static fn (int $doc, ?string $status, ?int $due, ?int $confirmed = null, ?int $version = null, ?int $late = null): array => [
            'document_id' => $doc, 'status' => $status, 'due_at' => $due, 'confirmed_at' => $confirmed,
            'confirmed_version_no' => $version, 'last_confirmed_version_no' => $version, 'days_late' => $late, 'unavailable' => false,
        ];
        return [
            'documents' => [
                ['document_id' => 7, 'content_id' => 70, 'title' => 'Hausordnung', 'version_no' => 2, 'version_published_at' => 1_772_000_000, 'content_sha256_short' => 'bbbbbbbbbbbb', 'unavailable' => false,
                    'counts' => ['assigned' => 3, 'on_time' => 1, 'late' => 0, 'open' => 0, 'overdue' => 1, 'left' => 1]],
                ['document_id' => 8, 'content_id' => 80, 'title' => 'Datenschutz', 'version_no' => 1, 'version_published_at' => 1_772_000_000, 'content_sha256_short' => 'cccccccccccc', 'unavailable' => true,
                    'counts' => ['assigned' => 3, 'on_time' => 1, 'late' => 1, 'open' => 1, 'overdue' => 0, 'left' => 1]],
            ],
            'rows' => [
                ['member_ref' => 'r1', 'display_name' => 'Lea Muster', 'via' => ['direct' => true, 'groups' => ['staff']],
                    'first_assigned_at' => 1_772_000_000, 'assigned_at' => 1_772_000_000, 'left_at' => null, 'left_reason' => null,
                    'overall' => 'late', 'last_reminded_at' => 1_785_000_000,
                    'documents' => [$cell(7, 'on_time', 1_772_900_000, 1_772_100_000, 2), $cell(8, 'late', 1_772_900_000, 1_773_000_000, 1, 2)]],
                ['member_ref' => 'r2', 'display_name' => 'Tom Muster', 'via' => ['direct' => false, 'groups' => ['staff']],
                    'first_assigned_at' => 1_772_000_000, 'assigned_at' => 1_772_000_000, 'left_at' => null, 'left_reason' => null,
                    'overall' => 'overdue', 'last_reminded_at' => null,
                    'documents' => [$cell(7, 'overdue', 1_772_900_000), $cell(8, 'open', 1_799_000_000)]],
                ['member_ref' => 'r3', 'display_name' => 'Ina Muster', 'via' => ['direct' => true, 'groups' => []],
                    'first_assigned_at' => 1_772_000_000, 'assigned_at' => 1_772_000_000, 'left_at' => 1_785_000_000, 'left_reason' => 'group_deleted',
                    'overall' => 'overdue', 'last_reminded_at' => null,
                    'documents' => [$cell(7, 'overdue', 1_772_900_000), $cell(8, 'on_time', 1_772_900_000, 1_772_100_000, 1)]],
            ],
            'groups' => [['group_id' => 'staff', 'display_name' => 'Team Nord']],
            'sync_error' => null,
            'timezone' => 'Europe/Berlin',
            'published' => true,
        ];
    }

    /**
     * The service with test doubles around it; $renderer null = one that records the layout.
     */
    public static function service(TestCase $test, ?IL10N $l10n, ?NoticePdfRenderer $renderer = null, ?array &$drawn = null, ?FakeDbConnection $db = null): NoticeReportPdf {
        $mock = static fn (string $class) => (new \ReflectionMethod($test, 'createMock'))->invoke($test, $class);
        $course = new Course();
        $course->setTitle('Hausordnung 2027');
        $documents = $mock(NoticeDocumentService::class);
        $documents->method('managedNotice')->willReturn($course);
        $documents->method('listVersions')->willReturnCallback(static fn (int $c, int $doc): array => $doc === 7
            ? [
                ['version_no' => 2, 'published_at' => 1_772_000_000, 'content_sha256' => str_repeat('b', 64), 'change_note' => 'Absatz 3 neu'],
                ['version_no' => 1, 'published_at' => 1_771_000_000, 'content_sha256' => str_repeat('a', 64), 'change_note' => null],
            ]
            : [['version_no' => 1, 'published_at' => 1_772_000_000, 'content_sha256' => str_repeat('c', 64), 'change_note' => null]]);
        $issuer = $mock(CertIssuerName::class);
        $issuer->method('fallback')->willReturn('Beispiel e. V.');
        $user = $mock(IUser::class);
        $user->method('getDisplayName')->willReturn('Olga Owner');
        $users = $mock(IUserManager::class);
        $users->method('get')->willReturn($user);
        $db ??= new FakeDbConnection([new FakeQueryBuilder(FakeResult::fromFetch(['last_seq' => 17, 'last_hash' => 'abcdef0123456789' . str_repeat('0', 48)]))]);
        if ($renderer === null) {
            $drawn = [];
            $renderer = new class($drawn) implements NoticePdfRenderer {
                /** @var list<array<string, mixed>> */
                private array $sink;
                public function __construct(array &$drawn) {
                    $this->sink = &$drawn;
                }
                public function isAvailable(): bool {
                    return true;
                }
                public function render(array $document): string {
                    $this->sink[] = $document;
                    return "%PDF-1.7\n%%EOF";
                }
            };
        }
        return new NoticeReportPdf($renderer, $documents, $issuer, $db, $users, $mock(LoggerInterface::class), $l10n);
    }

    public function testTheFooterNamesTheHashOfTheCsvOfTheSameMomentAndTheChainHead(): void {
        $l10n = self::catalogue('en', $this);
        $export = self::service($this, $l10n, null, $this->drawn)->export(42, 'owner', self::report(), null, null, 1_798_759_800);

        $csvBody = (new NoticeReportCsv(new CsvExportL10n($l10n)))->body(self::report());
        $this->assertSame(hash('sha256', CsvExportL10n::BOM . $csvBody), $export['csv_sha256']);
        $this->assertSame(6, $export['rows'], 'persons × documents, as the CSV');
        $this->assertCount(1, $this->drawn);
        $this->assertStringContainsString(hash('sha256', CsvExportL10n::BOM . $csvBody), $this->drawn[0]['footer']);
        $this->assertStringContainsString('17 (abcdef012345)', $this->drawn[0]['footer'], 'the audit chain head');
        $this->assertSame('%PDF-1.7' . "\n" . '%%EOF', $export['pdf']);
    }

    public function testTheHashFollowsTheLanguageOfTheCsv(): void {
        $de = self::service($this, self::catalogue('de', $this), null, $this->drawn)->export(42, 'owner', self::report(), null, null, 1);
        $fr = self::service($this, self::catalogue('fr', $this), null, $this->drawn)->export(42, 'owner', self::report(), null, null, 1);
        $this->assertNotSame($de['csv_sha256'], $fr['csv_sha256'], 'the CSV has its headers in the caller\'s language');
        $this->assertSame(hash('sha256', CsvExportL10n::BOM . (new NoticeReportCsv(new CsvExportL10n(self::catalogue('fr', $this))))->body(self::report())), $fr['csv_sha256']);
    }

    public function testOneSectionPerDocumentWithItsVersionsSummaryAndPeople(): void {
        self::service($this, self::catalogue('en', $this), null, $this->drawn)->export(42, 'owner', self::report(), 'overdue', 7, 1_798_759_800);
        $model = $this->drawn[0];

        $this->assertFalse($model['rtl']);
        $this->assertSame(1_798_759_800, $model['created_at']);
        $meta = array_column($model['meta'], 1);
        $this->assertContains('Beispiel e. V.', $meta, 'the organisation');
        $this->assertContains('Europe/Berlin', $meta, 'the notice timezone');
        $this->assertContains('2027-01-01 00:30', $meta, 'generated at, in the notice timezone');
        $this->assertContains('Olga Owner', $meta, 'generated by');
        $this->assertStringContainsString('Overdue', end($meta), 'the status filter');
        $this->assertStringContainsString('Hausordnung', end($meta), 'the document filter');

        $this->assertCount(2, $model['sections']);
        [$house, $privacy] = $model['sections'];
        $this->assertSame('Hausordnung', $house['heading']);
        $this->assertStringContainsString('SHA256 bbbbbbbbbbbb', $house['lines'][0]);
        $this->assertStringContainsString('Absatz 3 neu', $house['lines'][0], 'the change note of the version');
        $this->assertStringContainsString('SHA256 aaaaaaaaaaaa', $house['lines'][1], 'every version, newest first');
        $this->assertSame([['status' => 'on_time', 'count' => 1], ['status' => 'late', 'count' => 0], ['status' => 'open', 'count' => 0], ['status' => 'overdue', 'count' => 1], ['status' => 'disabled', 'count' => 0], ['status' => 'left', 'count' => 1]], $house['bar']);
        $this->assertCount(11, $house['columns']);
        $this->assertSame('Name', $house['columns'][0]['label']);

        $this->assertSame(['Lea Muster', 'Tom Muster', 'Ina Muster'], array_column($house['rows'], 0), 'one line per person');
        $this->assertSame(['Lea Muster', 'directly and via group Team Nord', '2026-02-25 07:13', '2026-03-07 17:13', 'Confirmed on time', '2026-02-26 11:00', '2', '', '2026-07-25 19:20', '', ''], $house['rows'][0]);
        $this->assertSame(['Confirmed late', '2'], [$privacy['rows'][0][4], $privacy['rows'][0][7]], 'late with the days');
        $this->assertSame(['2026-07-25 19:20', 'group deleted'], array_slice($house['rows'][2], 9), 'who left: the day and the reason');
        $this->assertContains('File cannot be read right now', $privacy['lines'], 'an unreadable file is named');
    }

    public function testTheHeadNamesEveryStateOfTheFilter(): void {
        $filter = function (?string $status): string {
            self::service($this, self::catalogue('en', $this), null, $this->drawn)->export(42, 'owner', self::report(), $status, null, 1);
            $meta = array_column(end($this->drawn)['meta'], 1);
            return (string)end($meta);
        };
        $this->assertStringContainsString('Open, Overdue', $filter('overdue,open'));
        $this->assertSame($filter(null), $filter(implode(',', NoticeReportService::FILTERS)), 'every state = all');
    }

    public function testDisabledAccountsAreNamedInTheSummaryAndTheRow(): void {
        $report = self::report();
        $report['documents'][0]['counts'] = ['assigned' => 1, 'on_time' => 1, 'late' => 0, 'open' => 0, 'overdue' => 0, 'disabled' => 1, 'left' => 1];
        $report['rows'][1]['account_disabled'] = true;
        self::service($this, self::catalogue('en', $this), null, $this->drawn)->export(42, 'owner', $report, 'disabled', null, 1);
        [$house, $privacy] = $this->drawn[0]['sections'];
        $this->assertContains('1 assigned: 1 on time, 0 late, 0 open, 0 overdue; 1 left · 1 with a disabled account', $house['lines']);
        $this->assertContains(['status' => 'disabled', 'count' => 1], $house['bar']);
        $this->assertSame('Overdue · Account disabled', $house['rows'][1][4]);
        $this->assertSame('Confirmed on time', $house['rows'][0][4]);
        $this->assertStringNotContainsString('disabled', implode("\n", $privacy['lines']), 'nobody disabled: the summary does not mention it');
        $meta = array_column($this->drawn[0]['meta'], 1);
        $this->assertStringContainsString('Account disabled', end($meta), 'the filter');
    }

    public function testTooManyLinesAreRefusedBeforeAnythingIsDrawn(): void {
        $report = self::report();
        $row = $report['rows'][0];
        $row['documents'] = [$row['documents'][0]];
        $report['documents'] = [$report['documents'][0]];
        $report['rows'] = array_fill(0, NoticeReportPdf::MAX_ROWS + 1, $row);
        try {
            self::service($this, null, null, $this->drawn)->export(42, 'owner', $report, null, null, 1);
            $this->fail('more than MAX_ROWS lines must be refused');
        } catch (NoticeException $e) {
            $this->assertSame(['too_many_rows', 413], [$e->errorCode(), $e->status()]);
            $this->assertSame(['max_rows' => NoticeReportPdf::MAX_ROWS, 'rows' => NoticeReportPdf::MAX_ROWS + 1], $e->details());
        }
        $this->assertSame([], $this->drawn);

        $report['rows'] = array_fill(0, NoticeReportPdf::MAX_ROWS, $row);
        $this->assertSame(NoticeReportPdf::MAX_ROWS, self::service($this, null, null, $this->drawn)->export(42, 'owner', $report, null, null, 1)['rows'], 'exactly the limit is drawn');
    }

    public function testArabicIsRightToLeftAndGermanIsNot(): void {
        self::service($this, self::catalogue('ar', $this), null, $this->drawn)->export(42, 'owner', self::report(), null, null, 1);
        $this->assertTrue($this->drawn[0]['rtl']);
        self::service($this, self::catalogue('de', $this), null, $this->drawn)->export(42, 'owner', self::report(), null, null, 1);
        $this->assertFalse($this->drawn[0]['rtl']);
    }

    public function testAnUnreadableChainHeadIsADashNotAFailure(): void {
        $db = new FakeDbConnection([new FakeQueryBuilder(FakeResult::fromFetch(false))]);
        self::service($this, null, null, $this->drawn, $db)->export(42, 'owner', self::report(), null, null, 1);
        $this->assertStringEndsWith('Audit-Kette: –', $this->drawn[0]['footer']);
    }

    public function testThePageLabelKeepsItsPlaceholdersForTheRenderer(): void {
        self::service($this, self::catalogue('en', $this), null, $this->drawn)->export(42, 'owner', self::report(), null, null, 1);
        $this->assertStringContainsString('{page}', $this->drawn[0]['page_label']);
        $this->assertStringContainsString('{pages}', $this->drawn[0]['page_label']);
    }

    public function testTheFileNameCarriesTheDayInTheNoticeTimezone(): void {
        $this->assertSame('learning-notice-42-20270101.pdf', NoticeReportPdf::fileName(42, 1_798_759_800, 'Europe/Berlin'));
        $this->assertSame('learning-notice-42-20261231.pdf', NoticeReportPdf::fileName(42, 1_798_759_800, 'UTC'));
    }
}
