<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Command;

use OCA\Learning\Command\NoticeVerifyCommand;
use OCA\Learning\Service\Notice\NoticeException;
use OCA\Learning\Service\Notice\NoticeVerifier;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * occ learning:notices:verify: exit 0 when the verifier finds nothing (warnings allowed), 1 on
 * any mismatch, 2 for an id that is no notice or no number; --json carries the same result.
 */
class NoticeVerifyCommandTest extends TestCase {
    private const COUNTS = ['periods' => 2, 'rounds' => 2, 'confirmations' => 1, 'versions' => 1, 'events' => 6];

    /** @param array{failures: list<string>, warnings: list<string>, counts: array<string, int>}|\Throwable $result */
    private function tester($result, ?int $expectedCourse = 42): CommandTester {
        $verifier = $this->createMock(NoticeVerifier::class);
        if ($expectedCourse === null) {
            $verifier->expects($this->never())->method('verify');
        } elseif ($result instanceof \Throwable) {
            $verifier->expects($this->once())->method('verify')->with($expectedCourse)->willThrowException($result);
        } else {
            $verifier->expects($this->once())->method('verify')->with($expectedCourse)->willReturn($result);
        }
        return new CommandTester(new NoticeVerifyCommand($verifier));
    }

    public function testConsistentWithWarningsExitsZero(): void {
        $tester = $this->tester(['failures' => [], 'warnings' => ['Document 1 version 2: changed in Files'], 'counts' => self::COUNTS]);
        $this->assertSame(Command::SUCCESS, $tester->execute(['courseId' => '42']));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Notice 42 is consistent', $display);
        $this->assertStringContainsString('changed in Files', $display);
    }

    public function testAMismatchExitsOneAndListsIt(): void {
        $tester = $this->tester(['failures' => ['Round 3: due at 1, recomputed 2'], 'warnings' => [], 'counts' => self::COUNTS]);
        $this->assertSame(Command::FAILURE, $tester->execute(['courseId' => '42']));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Round 3: due at 1, recomputed 2', $display);
        $this->assertStringContainsString('1 mismatch(es)', $display);
        $this->assertStringNotContainsString('is consistent', $display);
    }

    public function testJsonCarriesTheResultAndTheExitCode(): void {
        $tester = $this->tester(['failures' => ['x'], 'warnings' => ['y'], 'counts' => self::COUNTS]);
        $this->assertSame(Command::FAILURE, $tester->execute(['courseId' => '42', '--json' => true]));
        $json = json_decode($tester->getDisplay(), true);
        $this->assertSame(['ok' => false, 'course_id' => 42, 'counts' => self::COUNTS, 'failures' => ['x'], 'warnings' => ['y']], $json);
    }

    public function testNoNoticeIsInvalid(): void {
        $tester = $this->tester(new NoticeException('not_a_notice', 400));
        $this->assertSame(Command::INVALID, $tester->execute(['courseId' => '42']));
        $this->assertStringContainsString('Course 42 is no notice', $tester->getDisplay());
    }

    public function testAnUnknownCourseIsInvalid(): void {
        $tester = $this->tester(new NoticeException('not_found', 404));
        $this->assertSame(Command::INVALID, $tester->execute(['courseId' => '42']));
        $this->assertStringContainsString('does not exist', $tester->getDisplay());
    }

    public function testNoNumberIsInvalidWithoutReading(): void {
        foreach (['abc', '0', '-3', '4.5'] as $raw) {
            $tester = $this->tester(['failures' => [], 'warnings' => [], 'counts' => self::COUNTS], null);
            $this->assertSame(Command::INVALID, $tester->execute(['courseId' => $raw]), $raw);
        }
    }
}
