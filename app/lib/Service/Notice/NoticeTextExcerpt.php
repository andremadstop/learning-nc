<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Notice;

/**
 * The start of a notice's explanatory text as plain text, for the bell and the activity stream
 * (pure). The text is the instructor's Markdown; what comes out has no markup left: HTML tags go
 * (script and style blocks with their content), a link or an image is reduced to its label, a
 * bare web address is dropped, Markdown markers (headings, quotes, list bullets, emphasis, code
 * fences) go, whitespace is collapsed to single spaces. At most MAX_LENGTH characters, cut at a
 * word where one is near, then "…".
 *
 * Plain text only: Nextcloud escapes a parsed message where it shows it. It must never become
 * part of a rich template (see Activity\Provider::setSubjects()).
 */
final class NoticeTextExcerpt {
    public const MAX_LENGTH = 300;
    public const ELLIPSIS = '…';

    /** @return string|null null for no text (or nothing left of it) */
    public static function fromMarkdown(?string $markdown): ?string {
        if ($markdown === null || !mb_check_encoding($markdown, 'UTF-8')) {
            return null;
        }
        $text = $markdown;
        // blocks whose content is never text
        $text = (string)preg_replace('~<(script|style|template|iframe|object|noscript)\b[^>]*>.*?</\1\s*>~isu', ' ', $text);
        $text = (string)preg_replace('~<(script|style|template|iframe|object|noscript)\b[^>]*>.*$~isu', ' ', $text);
        $text = (string)preg_replace('~<!--.*?(-->|$)~su', ' ', $text);
        // code fences: the markers go, the code stays as text
        $text = (string)preg_replace('#^\s*(```|~~~)[^\n]*$#mu', ' ', $text);
        // images and links keep their label: ![alt](url), [label](url "title"), [label][ref]
        // (an address may hold one level of parentheses: javascript:alert(1))
        $text = (string)preg_replace('~!\[([^\]]*)\]\((?:[^()]|\([^()]*\))*\)~u', '$1', $text);
        $text = (string)preg_replace('~\[([^\]]*)\]\((?:[^()]|\([^()]*\))*\)~u', '$1', $text);
        $text = (string)preg_replace('~\[([^\]]*)\]\[[^\]]*\]~u', '$1', $text);
        // reference definitions: [ref]: url
        $text = (string)preg_replace('~^\s{0,3}\[[^\]]+\]:\s*\S+.*$~mu', ' ', $text);
        // autolinks <https://…> and <mail@…>, then any tag left
        $text = (string)preg_replace('~<(?:[a-z][a-z0-9+.-]*:|mailto:)[^>\s]*>~iu', ' ', $text);
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // bare web addresses (a link without a label has none to keep)
        $text = (string)preg_replace('~\b(?:https?|ftp)://\S+~iu', ' ', $text);
        $text = (string)preg_replace('~\bwww\.\S+~iu', ' ', $text);
        // line markers: headings, quotes, list bullets, numbered lists, rules, table pipes
        $text = (string)preg_replace('~^\s{0,3}(?:#{1,6}\s+|>\s?|[-*+]\s+|\d{1,9}[.)]\s+)~mu', '', $text);
        $text = (string)preg_replace('~^\s*(?:[-*_]\s*){3,}$~mu', ' ', $text);
        $text = str_replace('|', ' ', $text);
        // emphasis and inline code markers
        $text = (string)preg_replace('#(\*{1,3}|_{2,3}|~~|`+)#u', '', $text);
        // whitespace (also non-breaking and control characters) to single spaces
        $text = (string)preg_replace('~[\s\x{00A0}\x{200B}\p{Cc}]+~u', ' ', $text);
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        return self::truncate($text, self::MAX_LENGTH);
    }

    /**
     * Plain text in one line, at most $maxLength characters, cut at a word where one is near,
     * then "…" (also the shorter excerpt in an activity's subject, which the activity email shows).
     */
    public static function truncate(string $text, int $maxLength): string {
        $text = trim((string)preg_replace('~[\s\x{00A0}\x{200B}\p{Cc}]+~u', ' ', $text));
        if (mb_strlen($text) <= $maxLength) {
            return $text;
        }
        $cut = mb_substr($text, 0, $maxLength);
        $space = mb_strrpos($cut, ' ');
        // cut at a word only when it costs little (scripts without spaces are cut where they are)
        if ($space !== false && $space >= $maxLength - min(40, intdiv($maxLength, 3))) {
            $cut = mb_substr($cut, 0, $space);
        }
        // not rtrim(): it works on bytes and would split a multibyte character
        return (string)preg_replace('~[\s,;:.\-–—…]+$~u', '', $cut) . self::ELLIPSIS;
    }
}
