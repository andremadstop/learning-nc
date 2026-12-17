<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Tutor;

final class AnswerMatcher {
    /**
     * Letters refer to the displayed order, never to answer IDs or the stored order.
     *
     * @param list<array{id:int,text:string}> $optionsInOrder
     * @return list<int>|null
     */
    public function match(string $input, array $optionsInOrder, bool $multi): ?array {
        $input = trim(mb_strtolower($input, 'UTF-8'));
        $letter = '(?:(?:antwort|answer|option)\s+)?([a-z])\.?';
        $separator = '\s*(?:,|\bund\b|\band\b)\s*';
        if (preg_match('/^' . $letter . '(?:' . $separator . $letter . ')*$/uD', $input) === 1) {
            $parts = preg_split('/' . $separator . '/u', $input);
            if ($parts === false || (!$multi && count($parts) !== 1)) {
                return null;
            }
            $indices = [];
            foreach ($parts as $part) {
                preg_match('/^' . $letter . '$/uD', $part, $match);
                $index = ord($match[1]) - ord('a');
                if (!isset($optionsInOrder[$index])) {
                    return null;
                }
                $indices[$index] = true;
            }
            ksort($indices);
            return array_map(static fn (int $index): int => $optionsInOrder[$index]['id'], array_keys($indices));
        }

        $normalized = $this->normalize($input);
        if ($normalized === '') {
            return null;
        }
        // Free text is graded only when it is exactly one option's text (case, punctuation and
        // spacing aside). Every edit-distance tolerance tried here graded a different option:
        // "port 445"/"port 443", "enable"/"disable", "asymmetric"/"symmetric", "TCP"/"UDP",
        // "inbound"/"outbound". Anything else returns null and the tutor asks for the letter.
        $matches = [];
        foreach ($optionsInOrder as $option) {
            if ($normalized === $this->normalize($option['text'])) {
                $matches[] = $option['id'];
            }
        }

        return count($matches) === 1 ? $matches : null;
    }

    private function normalize(string $text): string {
        $text = mb_strtolower($text, 'UTF-8');
        $text = preg_replace('/[\p{P}\p{S}]+/u', '', $text) ?? '';
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }
}
