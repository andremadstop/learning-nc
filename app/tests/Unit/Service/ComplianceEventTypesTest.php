<?php
declare(strict_types=1);
namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Service\ComplianceEventTypes;
use PHPUnit\Framework\TestCase;

class ComplianceEventTypesTest extends TestCase {
    public function testAllConstants(): void {
        $this->assertSame('course.passed',         ComplianceEventTypes::COURSE_PASSED);
        $this->assertSame('cert.issued',           ComplianceEventTypes::CERT_ISSUED);
        $this->assertSame('cert.revoked',          ComplianceEventTypes::CERT_REVOKED);
        $this->assertSame('course.video.completed', ComplianceEventTypes::VIDEO_COMPLETED);
        $this->assertSame('notice.published', ComplianceEventTypes::NOTICE_PUBLISHED);
        $this->assertSame('notice.version.published', ComplianceEventTypes::NOTICE_VERSION_PUBLISHED);
        $this->assertSame('notice.version.detected', ComplianceEventTypes::NOTICE_VERSION_DETECTED);
        $this->assertSame('notice.text.changed', ComplianceEventTypes::NOTICE_TEXT_CHANGED);
        $this->assertSame('notice.deadline.changed', ComplianceEventTypes::NOTICE_DEADLINE_CHANGED);
        $this->assertSame('notice.assigned', ComplianceEventTypes::NOTICE_ASSIGNED);
        $this->assertSame('notice.unassigned', ComplianceEventTypes::NOTICE_UNASSIGNED);
        $this->assertSame('notice.reminded', ComplianceEventTypes::NOTICE_REMINDED);
    }
}
