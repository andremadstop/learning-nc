<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Notification;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The notice bells and activities name the same deadline as the course list ("Bitte bis {date}
 * bestätigen."): the deadline ends at the end of the due day, so the date is included. Every
 * language says it with the same words in both places; "before the date" in the bell next to
 * "by the date" in the course list would make the due day look already too late.
 */
final class NoticeDeadlineWordingTest extends TestCase {
    private const UI = 'Bitte bis {date} bestätigen.';
    private const BELLS = [
        '%1$s: Bitte bis %2$s lesen und bestätigen',
        '%1$s: Neue Version, bitte bis %2$s lesen und bestätigen',
        'Erinnerung – %1$s: Bitte bis %2$s lesen und bestätigen',
    ];

    /** @return array<string, array{string}> */
    public static function languages(): array {
        $out = [];
        foreach (['de', 'en', 'fr', 'ru', 'ar', 'uk', 'zh_CN'] as $lang) {
            $out[$lang] = [$lang];
        }
        return $out;
    }

    /** The (at most) two words right before the date, lower case. */
    private static function before(string $text, string $placeholder): string {
        $at = mb_strpos($text, $placeholder);
        self::assertNotFalse($at, $placeholder . ' missing in: ' . $text);
        $words = preg_split('/\s+/u', trim(mb_substr($text, 0, $at)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return mb_strtolower(implode(' ', array_slice($words, -2)));
    }

    #[DataProvider('languages')]
    public function testTheBellsNameTheDeadlineWithTheCourseListsWords(string $lang): void {
        $file = dirname(__DIR__, 3) . '/l10n/' . $lang . '.json';
        $translations = json_decode((string)file_get_contents($file), true)['translations'];
        $ui = self::before($translations[self::UI], '{date}');
        $this->assertNotSame('', $ui);
        foreach (self::BELLS as $key) {
            $bell = self::before($translations[$key], '%2$s');
            $this->assertStringEndsWith($ui, $bell, $lang . ': "' . $translations[$key] . '" vs "' . $translations[self::UI] . '"');
        }
    }
}
