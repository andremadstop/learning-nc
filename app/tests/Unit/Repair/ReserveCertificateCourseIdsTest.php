<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Repair;

use OCA\Learning\Repair\ReserveCertificateCourseIds;
use PHPUnit\Framework\TestCase;

/**
 * The step must run on a (re)install, before the first course exists, and on an upgrade of an
 * instance that was reinstalled earlier. What it does to the counters needs a real database:
 * Integration/KeptCertificateCourseNumbersTest and scripts/lifecycle-probe.sh ("reinstall").
 */
class ReserveCertificateCourseIdsTest extends TestCase {
    public function testItIsRegisteredForInstallAndUpgrade(): void {
        $info = simplexml_load_file(dirname(__DIR__, 3) . '/appinfo/info.xml');
        $this->assertNotFalse($info);
        foreach (['install', 'post-migration'] as $phase) {
            $steps = array_map('strval', $info->xpath("repair-steps/{$phase}/step") ?: []);
            $this->assertContains(ReserveCertificateCourseIds::class, $steps, $phase);
        }
    }
}
