<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Controller;

use OCA\Learning\Controller\KnowledgeFolderController;
use OCA\Learning\Service\ChunkingService;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\DocumentService;
use OCA\Learning\Service\KnowledgeFolderService;
use OCA\Learning\Tests\Support\InMemoryKnowledgeFolderMapper;
use OCA\Learning\Tests\Support\InMemoryRagChunkMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** Knowledge folder endpoints: who may call them, and that a folder is named by its file id alone. */
#[AllowMockObjectsWithoutExpectations]
final class KnowledgeFolderControllerTest extends TestCase {
    private const COURSE = 8;

    private InMemoryKnowledgeFolderMapper $folders;
    private InMemoryRagChunkMapper $chunks;
    private ?Node $resolved;
    private Folder&MockObject $home;
    private Folder&MockObject $folder;

    protected function setUp(): void {
        $this->folders = new InMemoryKnowledgeFolderMapper();
        $this->chunks = new InMemoryRagChunkMapper();
        $this->home = $this->createMock(Folder::class);
        $this->home->method('getPath')->willReturn('/lead/files');
        $this->home->method('isReadable')->willReturn(true);
        $this->folder = $this->createMock(Folder::class);
        $this->folder->method('getPath')->willReturn('/lead/files/Wiki');
        $this->folder->method('getName')->willReturn('Wiki');
        $this->folder->method('isReadable')->willReturn(true);
        $leadUser = $this->createMock(IUser::class);
        $leadUser->method('getUID')->willReturn('lead');
        $this->folder->method('getOwner')->willReturn($leadUser);
        $this->resolved = $this->folder;
        $this->home->method('getFirstNodeById')->willReturnCallback(fn() => $this->resolved);
    }

    private function controller(string $uid, bool $isLead = true, ?IRequest $request = null): KnowledgeFolderController {
        $courses = $this->createMock(CourseService::class);
        $courses->method('canManageCourse')->willReturnCallback(fn(int $courseId, string $u): bool => $isLead && $courseId === self::COURSE && $u === $uid);
        $root = $this->createMock(IRootFolder::class);
        $root->method('getUserFolder')->willReturn($this->home);
        $users = $this->createMock(IUserManager::class);
        $user = $this->createMock(IUser::class);
        $user->method('getDisplayName')->willReturn('Lea Lead');
        $users->method('get')->willReturn($user);
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(1_760_000_000);
        $logger = $this->createMock(LoggerInterface::class);
        $shares = $this->createMock(\OCP\Share\IManager::class);
        $shares->method('getSharesBy')->willReturn([]);
        $service = new KnowledgeFolderService($this->folders, $this->chunks, $courses, $root, $this->createMock(DocumentService::class),
            new ChunkingService($this->chunks, $logger), $this->createMock(IDBConnection::class), $users, $time, $logger, $shares);
        return new KnowledgeFolderController('learning', $request ?? $this->createMock(IRequest::class), $uid, $courses, $service, $logger);
    }

    private function writes(): int {
        return $this->folders->inserts + $this->folders->updates + $this->folders->deletes;
    }

    /** @return array<string, array{0: string}> */
    public static function nonLeads(): array {
        return ['enrolled learner' => ['learner'], 'outsider' => ['outsider']];
    }

    #[DataProvider('nonLeads')]
    public function testAnyoneWhoIsNoLeadGets403OnEveryMethodWithoutAWrite(string $uid): void {
        $existing = $this->folders->add(self::COURSE, 'lead', 5);
        $c = $this->controller($uid, false);

        $this->assertSame(403, $c->index(self::COURSE)->getStatus());
        $this->assertSame(403, $c->create(self::COURSE, 4711)->getStatus());
        $this->assertSame(403, $c->destroy(self::COURSE, (int)$existing->getId())->getStatus());
        $this->assertSame(403, $c->reindex(self::COURSE, (int)$existing->getId())->getStatus());

        $this->assertSame(0, $this->writes());
        $this->assertArrayHasKey((int)$existing->getId(), $this->folders->rows);
    }

    public function testALeadOfAnotherCourseIsNoLeadHere(): void {
        // canManageCourse is per course: the same uid manages course 8 only.
        $c = $this->controller('lead');
        $this->assertSame(403, $c->index(9)->getStatus());
    }

    public function testAFolderOfAnotherCourseIs404AndStaysUntouched(): void {
        $foreign = $this->folders->add(99, 'someone', 5, 'ok');
        $c = $this->controller('lead');

        $destroy = $c->destroy(self::COURSE, (int)$foreign->getId());
        $reindex = $c->reindex(self::COURSE, (int)$foreign->getId());

        $this->assertSame(404, $destroy->getStatus());
        $this->assertSame(['error' => 'folder_not_found'], $destroy->getData());
        $this->assertSame(404, $reindex->getStatus());
        $this->assertSame(0, $this->writes());
        $this->assertSame('ok', $foreign->getStatus());
        $this->assertSame(404, $c->destroy(self::COURSE, 424242)->getStatus(), 'a missing id answers the same');
    }

    /** @return array<string, array{0: int}> */
    public static function badFileIds(): array {
        return ['zero' => [0], 'negative' => [-1]];
    }

    #[DataProvider('badFileIds')]
    public function testCreateRejectsAFileIdThatIsNoPositiveInteger(int $fileId): void {
        $response = $this->controller('lead')->create(self::COURSE, $fileId);

        $this->assertSame(400, $response->getStatus());
        $this->assertSame(['error' => 'invalid_file_id'], $response->getData());
        $this->assertSame(0, $this->writes());
    }

    public function testAPathInTheRequestIsIgnoredOnlyTheResolvedFileIdIsStored(): void {
        $request = $this->createMock(IRequest::class);
        $request->method('getParam')->willReturnCallback(static fn(string $k) => $k === 'path' ? '/Documents/../../etc' : null);

        $response = $this->controller('lead', true, $request)->create(self::COURSE, 4711);

        $this->assertSame(201, $response->getStatus());
        $rows = array_values($this->folders->rows);
        $this->assertCount(1, $rows);
        $this->assertSame(4711, $rows[0]->getFileId());
        $this->assertSame('Wiki', $rows[0]->getFolderName());
        $this->assertStringNotContainsString('etc', json_encode($rows[0]->getFolderName(), JSON_THROW_ON_ERROR));
    }

    public function testEveryNodeThatCannotBeAssignedGivesTheSameBody(): void {
        $unreadable = $this->createMock(Folder::class);
        $unreadable->method('isReadable')->willReturn(false);
        $bodies = [];
        foreach (['missing' => null, 'file' => $this->createMock(File::class), 'unreadable' => $unreadable] as $label => $node) {
            $this->resolved = $node;
            $r = $this->controller('lead')->create(self::COURSE, 4711);
            $bodies[$label] = [$r->getStatus(), $r->getData()];
        }

        $this->assertSame([404, ['error' => 'folder_not_found']], $bodies['missing']);
        $this->assertSame($bodies['missing'], $bodies['file']);
        $this->assertSame($bodies['missing'], $bodies['unreadable']);
        $this->assertSame(0, $this->writes());
    }

    public function testTheHomeRootIs400(): void {
        $this->resolved = $this->home;

        $r = $this->controller('lead')->create(self::COURSE, 4711);

        $this->assertSame(400, $r->getStatus());
        $this->assertSame(['error' => 'home_folder'], $r->getData());
    }

    public function testADuplicateIs409AndTheEleventhFolderIs400(): void {
        $c = $this->controller('lead');
        $this->assertSame(201, $c->create(self::COURSE, 100)->getStatus());
        $duplicate = $c->create(self::COURSE, 100);
        $this->assertSame(409, $duplicate->getStatus());
        $this->assertSame(['error' => 'already_assigned'], $duplicate->getData());

        for ($i = 1; $i < 10; $i++) {
            $this->assertSame(201, $c->create(self::COURSE, 100 + $i)->getStatus());
        }
        $eleventh = $c->create(self::COURSE, 500);
        $this->assertSame(400, $eleventh->getStatus());
        $this->assertSame(['error' => 'limit_reached'], $eleventh->getData());
    }

    public function testTheProjectionCarriesNoPathFileIdOrChunkText(): void {
        $c = $this->controller('lead');
        $created = $c->create(self::COURSE, 4711)->getData();
        $listed = $c->index(self::COURSE)->getData()['folders'][0];

        $expected = ['id', 'folder_name', 'owner_display_name', 'owned_by_me', 'status', 'error_code', 'chunk_count', 'file_count',
            'skipped_count', 'last_indexed_at', 'created_at'];
        $this->assertSame($expected, array_keys($created));
        $this->assertSame($expected, array_keys($listed));
        $json = json_encode([$created, $listed], JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('4711', $json, 'the Nextcloud file id never leaves the server');
        $this->assertStringNotContainsString('/lead/files', $json);
    }

    public function testDestroyAndReindexAnswerWithTheDocumentedShapes(): void {
        $c = $this->controller('lead');
        $created = $c->create(self::COURSE, 4711)->getData();

        $reindex = $c->reindex(self::COURSE, $created['id']);
        $this->assertSame(202, $reindex->getStatus());
        $this->assertSame('queued', $reindex->getData()['status']);

        $destroy = $c->destroy(self::COURSE, $created['id']);
        $this->assertSame(200, $destroy->getStatus());
        $this->assertSame(['deleted_chunks' => 0], $destroy->getData());
        $this->assertSame([], $this->folders->rows);
    }

    public function testTheRoutesAreRegisteredWithTheirOwnPrefix(): void {
        $routes = require __DIR__ . '/../../../appinfo/routes.php';
        $found = [];
        foreach ($routes['routes'] as $r) {
            if (str_starts_with($r['name'], 'knowledge_folder#')) {
                $found[$r['name']] = [$r['verb'], $r['url']];
            }
        }
        $this->assertSame([
            'knowledge_folder#index' => ['GET', '/api/courses/{courseId}/knowledge-folders'],
            'knowledge_folder#create' => ['POST', '/api/courses/{courseId}/knowledge-folders'],
            'knowledge_folder#destroy' => ['DELETE', '/api/courses/{courseId}/knowledge-folders/{folderId}'],
            'knowledge_folder#reindex' => ['POST', '/api/courses/{courseId}/knowledge-folders/{folderId}/reindex'],
        ], $found);
    }
}
