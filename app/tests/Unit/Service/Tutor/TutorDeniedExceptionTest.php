<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Tutor;

use OCA\Learning\Service\Tutor\TutorDeniedException;
use PHPUnit\Framework\TestCase;

class TutorDeniedExceptionTest extends TestCase {
    public function testStableErrorAndHttpStatus(): void {
        $error = new TutorDeniedException('exam_active', 423);
        $this->assertSame('exam_active', $error->error);
        $this->assertSame('exam_active', $error->getMessage());
        $this->assertSame(423, $error->http);
        $this->assertSame(423, $error->getCode());
    }
}
