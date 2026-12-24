<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Service\LernbotFileService;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** A generated note replaces the app's own last version, never one the learner changed. */
#[AllowMockObjectsWithoutExpectations]
final class LernbotFileServiceKeepEditedTest extends TestCase {
    /** @var array<string, string> file name => content, in /Learning/Zusammenfassungen */
    private array $files = [];
    private bool $putContentFails = false;

    public function testAnUnchangedNoteIsReplaced(): void {
        $this->write('first');
        $this->write('second');

        $this->assertSame(['vlan-5.md'], array_keys($this->files));
        $this->assertStringEndsWith('second', $this->files['vlan-5.md']);
    }

    public function testANoteTheLearnerAddedToIsKept(): void {
        $this->write('first');
        $this->files['vlan-5.md'] .= "\nmy own remark";
        $this->write('second');

        $kept = 'vlan-5-bearbeitet-' . date('Y-m-d') . '.md';
        $this->assertStringEndsWith("first\nmy own remark", $this->files[$kept]);
        $this->assertStringEndsWith('second', $this->files['vlan-5.md']);
    }

    public function testASecondEditOnTheSameDayOverwritesNothing(): void {
        foreach (['one', 'two'] as $remark) {
            $this->write('text');
            $this->files['vlan-5.md'] .= $remark;
        }
        $this->write('last');

        $this->assertCount(3, $this->files);
        $all = implode('|', $this->files);
        $this->assertStringContainsString('textone', $all);
        $this->assertStringContainsString('texttwo', $all);
    }

    public function testAChangedHeaderCountsAsAnEditToo(): void {
        $this->write('first');
        $this->files['vlan-5.md'] = str_replace('topic: VLAN', 'topic: Mein VLAN', $this->files['vlan-5.md']);
        $this->write('second');

        $this->assertCount(2, $this->files);
    }

    /** Notes from before the fingerprint: whether they were edited cannot be told. */
    public function testANoteWithoutAFingerprintIsKept(): void {
        $this->files['vlan-5.md'] = "---\ntopic: VLAN\n---\nold";
        $this->write('new');

        $this->assertCount(2, $this->files);
        $this->assertContains("---\ntopic: VLAN\n---\nold", $this->files);
    }

    /** An empty file is what a failed write left behind (full quota), not an edit. */
    public function testAnEmptyNoteIsNothingToKeep(): void {
        $this->files['vlan-5.md'] = '';
        $this->write('new');

        $this->assertSame(['vlan-5.md'], array_keys($this->files));
        $this->assertStringEndsWith('new', $this->files['vlan-5.md']);
    }

    public function testANewNoteIsCreatedTogetherWithItsContent(): void {
        $this->putContentFails = true;
        $this->write('first');

        $this->assertStringEndsWith('first', $this->files['vlan-5.md']);
    }

    private function write(string $body): void {
        $sub = $this->createMock(Folder::class);
        $sub->method('getPath')->willReturn('/anna/files/Learning/Zusammenfassungen');
        $sub->method('nodeExists')->willReturnCallback(fn (string $n): bool => isset($this->files[$n]));
        $sub->method('get')->willReturnCallback(fn (string $n): File => $this->file($n));
        $sub->method('newFile')->willReturnCallback(function (string $n, ?string $content = null): File {
            $this->files[$n] = (string)$content;
            return $this->file($n);
        });
        $learning = $this->createMock(Folder::class);
        $learning->method('nodeExists')->willReturn(true);
        $learning->method('get')->willReturn($sub);
        $home = $this->createMock(Folder::class);
        $home->method('nodeExists')->willReturn(true);
        $home->method('get')->willReturn($learning);
        $root = $this->createMock(IRootFolder::class);
        $root->method('getUserFolder')->willReturn($home);

        (new LernbotFileService($root, $this->createMock(LoggerInterface::class)))
            ->writeNote('anna', 'Zusammenfassungen', 'vlan-5.md', $body, ['topic' => 'VLAN'], true);
    }

    private function file(string $name): File {
        $file = $this->createMock(File::class);
        $file->method('getContent')->willReturnCallback(fn (): string => $this->files[$name]);
        $file->method('putContent')->willReturnCallback(function (string $c) use ($name): void {
            if ($this->putContentFails) {
                throw new \OCP\Files\NotPermittedException('quota');
            }
            $this->files[$name] = $c;
        });
        $file->method('move')->willReturnCallback(function (string $target) use ($name, $file): File {
            $this->files[basename($target)] = $this->files[$name];
            unset($this->files[$name]);
            return $file;
        });
        return $file;
    }
}
