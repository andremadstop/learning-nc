<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Tutor;

final class MasteryCalculator {
    /**
     * The caller supplies R only for items with last_reviewed set, one value per item.
     *
     * @param list<float> $retrievabilities
     * @return array{value:float,known:bool,n:int}
     */
    public function forObjective(int $correct, int $incorrect, array $retrievabilities): array {
        $n = count($retrievabilities);
        $accuracy = ($correct + 1) / ($correct + $incorrect + 2);
        $meanR = $n === 0 ? 0.0 : array_sum($retrievabilities) / $n;

        return [
            'value' => 0.5 * $accuracy + 0.5 * $meanR,
            'known' => $correct + $incorrect >= 3,
            'n' => $n,
        ];
    }
}
