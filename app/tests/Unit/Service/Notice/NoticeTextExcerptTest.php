<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Notice;

use OCA\Learning\Service\Notice\NoticeTextExcerpt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * WP5: the excerpt of a notice's explanatory text in the bell and the activity. Plain text only:
 * no HTML (script and style blocks go with their content), a link keeps its label but never its
 * address, Markdown markers go, whitespace collapses, at most 300 characters plus "…".
 */
final class NoticeTextExcerptTest extends TestCase {
    /** @return array<string, array{string|null, string|null}> */
    public static function cases(): array {
        return [
            'no text' => [null, null],
            'only whitespace' => [" \n\t ", null],
            'only markup' => ['<script>alert(1)</script><br>', null],
            'script with its content' => ['Vor <script type="text/javascript">steal(document.cookie)</script>nach', 'Vor nach'],
            'unclosed script' => ['Text <script>alert(1)', 'Text'],
            'style with its content' => ['<style>body{display:none}</style>Lesbar', 'Lesbar'],
            'html tags and comments' => ['<p onclick="x()">Hallo <b>Welt</b></p><!-- intern -->', 'Hallo Welt'],
            'entities decoded' => ['Fisch &amp; Brot &lt;3', 'Fisch & Brot <3'],
            'link keeps its label' => ['Siehe [den Plan](https://evil.example/x "Titel") jetzt', 'Siehe den Plan jetzt'],
            'image keeps its alt text' => ['![Lageplan](https://x.example/a.png) oben', 'Lageplan oben'],
            'reference link' => ["Siehe [Plan][1].\n\n[1]: https://x.example/plan", 'Siehe Plan.'],
            'autolink and bare address dropped' => ['Mehr: <https://x.example/a> und https://y.example/b?c=d sowie www.z.example', 'Mehr: und sowie'],
            'javascript link' => ['[Klick](javascript:alert(1))', 'Klick'],
            'markdown markers' => ["## Titel\n\n> Zitat\n\n- eins\n- zwei\n1. drei\n\n**fett** _kursiv_ __unter__ `code` ~~weg~~\n\n---", 'Titel Zitat eins zwei drei fett _kursiv_ unter code weg'],
            'code fence' => ["```bash\nrm -i datei\n```", 'rm -i datei'],
            'whitespace collapsed' => ["eins\n\n\n  zwei\t\tdrei\u{00A0}vier", 'eins zwei drei vier'],
            'arabic stays' => ['يرجى قراءة **التعليمات**', 'يرجى قراءة التعليمات'],
        ];
    }

    #[DataProvider('cases')]
    public function testExcerpt(?string $markdown, ?string $expected): void {
        $this->assertSame($expected, NoticeTextExcerpt::fromMarkdown($markdown));
    }

    public function testNothingOfAnAddressOrAScriptSurvives(): void {
        $excerpt = (string)NoticeTextExcerpt::fromMarkdown('[a](https://secret.example/token=1) <img src=x onerror=alert(1)> <a href="https://b.example">b</a> <script>c()</script>');
        foreach (['http', 'secret', 'onerror', '<', 'c()', 'b.example'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $excerpt);
        }
        $this->assertSame('a b', $excerpt);
    }

    public function testShortTextStaysWholeAndLongTextIsCutAtAWord(): void {
        $exact = str_repeat('a', 300);
        $this->assertSame($exact, NoticeTextExcerpt::fromMarkdown($exact));

        $long = str_repeat('Wort ', 100); // 500 characters
        $excerpt = (string)NoticeTextExcerpt::fromMarkdown($long);
        // the first 300 characters end in a space: cut there, no half word, then "…"
        $this->assertSame(rtrim(str_repeat('Wort ', 60)) . '…', $excerpt);
        $this->assertSame(300, mb_strlen($excerpt));
    }

    public function testTextWithoutSpacesIsCutAtExactlyThreeHundredCharactersAndStaysValidUtf8(): void {
        // Chinese has no spaces; the bytes of 道 (E9 81 93) end in a byte a byte-wise trim would cut
        $text = str_repeat('请阅读并确认本文件内容道', 40);
        $excerpt = (string)NoticeTextExcerpt::fromMarkdown($text);
        $this->assertTrue(mb_check_encoding($excerpt, 'UTF-8'));
        $this->assertSame(301, mb_strlen($excerpt));
        $this->assertSame(mb_substr($text, 0, 300) . '…', $excerpt);
    }

    public function testInvalidUtf8GivesNoExcerpt(): void {
        $this->assertNull(NoticeTextExcerpt::fromMarkdown("ab\xC3\x28"));
    }

    /**
     * The activity email shows the subject only, so the subject carries a shorter excerpt.
     * truncate() cuts plain text like fromMarkdown() does, at any length.
     */
    public function testTruncateKeepsShortTextAndCutsLongTextAtAWord(): void {
        $this->assertSame('Kurz und gut.', NoticeTextExcerpt::truncate('Kurz und gut.', 120));
        $exact = str_repeat('a', 120);
        $this->assertSame($exact, NoticeTextExcerpt::truncate($exact, 120));

        $cut = NoticeTextExcerpt::truncate(str_repeat('Wort ', 60), 120);
        $this->assertSame(rtrim(str_repeat('Wort ', 24)) . '…', $cut);
        $this->assertLessThanOrEqual(121, mb_strlen($cut));
        // a 300-character excerpt that already ends in "…" gets one ellipsis, not two
        $twice = NoticeTextExcerpt::truncate((string)NoticeTextExcerpt::fromMarkdown(str_repeat('Wort ', 100)), 120);
        $this->assertSame(1, substr_count($twice, '…'));
    }

    public function testTruncateCutsTextWithoutSpacesWhereItIsAndStaysValidUtf8(): void {
        $text = str_repeat('请阅读并确认本文件内容道', 20);
        $cut = NoticeTextExcerpt::truncate($text, 120);
        $this->assertTrue(mb_check_encoding($cut, 'UTF-8'));
        $this->assertSame(mb_substr($text, 0, 120) . '…', $cut);
    }

    public function testTruncateLeavesNoLineBreak(): void {
        $this->assertSame('a b c', NoticeTextExcerpt::truncate("a\nb\r\n\tc", 120));
    }
}
