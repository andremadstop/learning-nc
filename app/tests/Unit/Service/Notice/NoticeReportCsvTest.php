<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Notice;

use OCA\Learning\Service\CsvExportL10n;
use OCA\Learning\Service\Notice\NoticeReportCsv;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * The report of a notice as CSV:
 *  - the headers, states and reasons in the exporter's language, from the real catalogues;
 *  - one line per person and document, people who left with the day and the reason;
 *  - a name, a document title or a group name that starts like a formula is text, not a formula;
 *  - times in ISO 8601 with the offset of the notice's timezone, the same times as Unix seconds;
 *  - the file name carries the day in the notice's timezone.
 * That the numbers equal NoticeReportService::build() is shown in NoticeReportServiceTest with
 * the real service.
 */
class NoticeReportCsvTest extends TestCase {
    private const HEADER_COLUMNS = 20;

    private function catalogue(string $lang): IL10N {
        $file = __DIR__ . '/../../../../l10n/' . $lang . '.json';
        $translations = json_decode((string)file_get_contents($file), true)['translations'];
        $l = $this->createMock(IL10N::class);
        $l->method('t')->willReturnCallback(
            static fn (string $text, $params = []): string => vsprintf($translations[$text] ?? $text, (array)$params)
        );
        return $l;
    }

    private function csv(string $lang = 'de'): NoticeReportCsv {
        return new NoticeReportCsv(new CsvExportL10n($this->catalogue($lang)));
    }

    /** @return list<list<string>> */
    private static function parse(string $body): array {
        return array_map(static fn (string $line): array => str_getcsv($line, ',', '"', ''), explode("\n", $body));
    }

    /** Two documents, three people: Lea (direct + group), Tom (group only), Ina (left). */
    private static function report(): array {
        $cell = static fn (int $doc, ?string $status, ?int $due, ?int $confirmed = null, ?int $version = null, ?int $late = null): array => [
            'document_id' => $doc, 'status' => $status, 'due_at' => $due, 'confirmed_at' => $confirmed,
            'confirmed_version_no' => $version, 'last_confirmed_version_no' => $version, 'days_late' => $late, 'unavailable' => false,
        ];
        return [
            'documents' => [
                ['document_id' => 7, 'content_id' => 70, 'title' => 'Hausordnung', 'version_no' => 2, 'version_published_at' => 1_772_000_000, 'content_sha256_short' => 'bbbbbbbbbbbb', 'unavailable' => false, 'counts' => []],
                ['document_id' => 8, 'content_id' => 80, 'title' => 'Brandschutz', 'version_no' => 1, 'version_published_at' => 1_772_000_000, 'content_sha256_short' => 'cccccccccccc', 'unavailable' => false, 'counts' => []],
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
        ];
    }

    public function testTheHeadersAreInTheExportersLanguage(): void {
        $this->assertSame([
            'Name', 'Assigned via', 'Assigned since', 'Left on', 'Reason for leaving', 'Document', 'Current version',
            'SHA256 (short)', 'Due date', 'Status', 'Confirmed on', 'Confirmed version', 'Days late', 'Last reminder',
            'Assigned since (Unix)', 'Left on (Unix)', 'Due date (Unix)', 'Confirmed on (Unix)', 'Last reminder (Unix)',
            'Account status',
        ], self::parse($this->csv('en')->body(['rows' => []]))[0]);
    }

    /** @return array<string, array{string}> */
    public static function languages(): array {
        return ['en' => ['en'], 'fr' => ['fr'], 'ru' => ['ru'], 'ar' => ['ar'], 'uk' => ['uk'], 'zh_CN' => ['zh_CN']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('languages')]
    public function testNoHeaderStaysGermanInAnotherLanguage(string $lang): void {
        $german = self::parse($this->csv('de')->body(['rows' => []]))[0];
        $translated = self::parse($this->csv($lang)->body(['rows' => []]))[0];
        $this->assertCount(self::HEADER_COLUMNS, $translated);
        foreach ($german as $i => $header) {
            if ($lang === 'en' && in_array($header, ['Name', 'Status'], true)) {
                continue; // the same word in German and English
            }
            $this->assertNotSame($header, $translated[$i], "$lang: column $i is still German");
        }
    }

    public function testOneLinePerPersonAndDocumentWithTheirStateInTheLanguage(): void {
        $lines = self::parse($this->csv('en')->body(self::report()));
        $this->assertCount(1 + 3 * 2, $lines, 'the header and persons × documents');

        [$leaHouse, $leaFire] = [$lines[1], $lines[2]];
        $this->assertSame(['Lea Muster', 'directly and via group Team Nord'], array_slice($leaHouse, 0, 2));
        $this->assertSame(['Hausordnung', '2', 'bbbbbbbbbbbb', '2026-03-07T17:13:20+01:00', 'Confirmed on time', '2026-02-26T11:00:00+01:00', '2', ''], array_slice($leaHouse, 5, 8));
        $this->assertSame(['Brandschutz', '1', 'cccccccccccc'], array_slice($leaFire, 5, 3));
        $this->assertSame(['Confirmed late', '2'], [$leaFire[9], $leaFire[12]], 'late with the days');
        $this->assertSame('2026-07-25T19:20:00+02:00', $leaHouse[13], 'the last reminder in summer time');
        $this->assertSame(['1772000000', '', '1772900000', '1772100000', '1785000000'], array_slice($leaHouse, 14, 5), 'the same times as Unix seconds');

        $this->assertSame(['Tom Muster', 'via group Team Nord', '2026-02-25T07:13:20+01:00', '', ''], array_slice($lines[3], 0, 5));
        $this->assertSame(['Overdue', 'Open'], [$lines[3][9], $lines[4][9]]);
        $this->assertSame(['', ''], [$lines[3][10], $lines[3][13]], 'not confirmed, never reminded');
    }

    public function testSomeoneWhoLeftIsInItWithTheDayAndTheReason(): void {
        $lines = self::parse($this->csv('en')->body(self::report()));
        foreach ([$lines[5], $lines[6]] as $line) {
            $this->assertSame(['Ina Muster', 'assigned directly', '2026-02-25T07:13:20+01:00', '2026-07-25T19:20:00+02:00', 'group deleted'], array_slice($line, 0, 5));
            $this->assertSame('1785000000', $line[15]);
        }
        $this->assertSame(['Overdue', 'Confirmed on time'], [$lines[5][9], $lines[6][9]], 'their state when they left');

        $ru = self::parse($this->csv('ru')->body(self::report()));
        $this->assertSame('группа удалена', $ru[5][4]);
    }

    public function testADisabledAccountIsNotedInTheLastColumnAndKeepsItsState(): void {
        $report = self::report();
        $report['rows'][1]['account_disabled'] = true;
        $lines = self::parse($this->csv('en')->body($report));
        $this->assertSame(['Overdue', 'Account disabled'], [$lines[3][9], $lines[3][19]]);
        $this->assertSame('', $lines[1][19], 'an enabled account has no note');
    }

    public function testADraftHasNoStateButSaysSo(): void {
        $report = self::report();
        $report['rows'][0]['documents'][0]['status'] = null;
        $lines = self::parse($this->csv('en')->body($report));
        $this->assertSame('Not published yet', $lines[1][9]);
    }

    public function testAFormulaInANameADocumentOrAGroupIsText(): void {
        $report = self::report();
        $report['rows'][0]['display_name'] = '=HYPERLINK("http://evil.example","Lea")';
        $report['documents'][0]['title'] = '=HYPERLINK("http://evil.example","Hausordnung")';
        $report['groups'][0]['display_name'] = '+cmd|calc';
        $report['rows'][2]['via'] = ['direct' => false, 'groups' => ['@x']]; // an unknown group: its id is shown
        $lines = self::parse($this->csv('de')->body($report));

        $this->assertSame("\t" . '=HYPERLINK("http://evil.example","Lea")', $lines[1][0]);
        $this->assertSame("\t" . '=HYPERLINK("http://evil.example","Hausordnung")', $lines[1][5]);
        $this->assertSame("\t" . '=HYPERLINK("http://evil.example","Hausordnung")', $lines[3][5]);
        $this->assertSame('direkt und über Gruppe +cmd|calc', $lines[1][1], 'inside a sentence a group name starts no formula');
        foreach ($lines as $line) {
            foreach ($line as $value) {
                $this->assertDoesNotMatchRegularExpression('/^[=+\-@]/', $value, 'no cell starts like a formula');
            }
        }
    }

    public function testATimezoneThatIsNoZoneIsUtc(): void {
        $report = self::report();
        $report['timezone'] = 'Mars/Olympus';
        $lines = self::parse($this->csv('en')->body($report));
        $this->assertSame('2026-02-25T06:13:20+00:00', $lines[1][2]);
    }

    public function testTheFileNameCarriesTheDayInTheNoticesTimezone(): void {
        $this->assertSame('learning-notice-42-20270101.csv', NoticeReportCsv::fileName(42, 1_798_759_800, 'Europe/Berlin'));
        $this->assertSame('learning-notice-42-20261231.csv', NoticeReportCsv::fileName(42, 1_798_759_800, 'UTC'));
        $this->assertSame('learning-notice-42-20261231.csv', NoticeReportCsv::fileName(42, 1_798_759_800, 'Mars/Olympus'));
    }
}
