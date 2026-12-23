<?php
declare(strict_types=1);

namespace OCA\Learning\Service;

/**
 * The percentage of an exam attempt, as it is compared with a pass mark and shown next to it.
 *
 * Rounded DOWN: for a whole-number pass mark, floor(correct * 100 / total) >= mark holds exactly
 * when correct * 100 >= mark * total. Rounding to the nearest let 39 of 49 (79.59 %) pass at 80 %
 * and 199 of 200 at 100 %. One value for verdict and display, so no screen can show "80 %, not
 * passed" at a pass mark of 80 %.
 */
final class ExamScore {
    public static function percent(int $correct, int $total): int {
        return $total > 0 ? intdiv($correct * 100, $total) : 0;
    }
}
