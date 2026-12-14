<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Notice;

use OCA\Learning\Activity\ActivityPublisher;
use OCA\Learning\Controller\CourseController;
use OCA\Learning\Controller\CourseMemberController;
use OCA\Learning\Controller\CourseVideoController;
use OCA\Learning\Controller\DocumentController;
use OCA\Learning\Db\Course;
use OCA\Learning\Db\CourseDocumentMapper;
use OCA\Learning\Db\CourseMapper;
use OCA\Learning\Db\CourseMember;
use OCA\Learning\Db\CourseMemberMapper;
use OCA\Learning\Db\CoursePoolMapper;
use OCA\Learning\Db\CourseVideo;
use OCA\Learning\Db\CourseVideoMapper;
use OCA\Learning\Db\CurriculumScopeMapper;
use OCA\Learning\Db\PoolMapper;
use OCA\Learning\Service\BadgeService;
use OCA\Learning\Service\CourseArchiveService;
use OCA\Learning\Service\CourseEnrollmentService;
use OCA\Learning\Service\CourseMergeService;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\DocumentService;
use OCA\Learning\Service\ExamAttemptPolicy;
use OCA\Learning\Service\FeedService;
use OCA\Learning\Service\Notice\CourseTypeException;
use OCA\Learning\Service\Notice\NoticePolicy;
use OCA\Learning\Service\PassCriteriaService;
use OCA\Learning\Service\RequiredDocumentService;
use OCA\Learning\Service\RoleService;
use OCA\Learning\Service\ScheduleService;
use OCA\Learning\Service\StreakService;
use OCA\Learning\Service\VideoProgressService;
use OCA\Learning\Service\XpService;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Collaboration\Collaborators\ISearch;
use OCP\Files\IRootFolder;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\Notification\IManager as INotificationManager;
use OCP\Share\IManager as IShareManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Course type "notice": every action a notice course does not offer answers 409
 * {error: 'not_for_notice'} (or throws CourseTypeException below the controllers), and the same
 * action on a normal course behaves exactly as before. Each case runs both ways.
 *
 * The guards sit after the course is loaded and the caller is checked, so they are exercised
 * here as the course owner.
 */
#[AllowMockObjectsWithoutExpectations]
class NoticePolicyTest extends TestCase {
    private const OWNER = 'owner';
    private const COURSE_ID = 5;

    private function course(string $type): Course {
        $course = new Course();
        $course->setId(self::COURSE_ID);
        $course->setInstructorId(self::OWNER);
        $course->setTitle('T');
        $course->setStatus('active');
        $course->setCourseType($type);
        $course->setMaterialFolder('/Kurs');
        return $course;
    }

    // ---- NoticePolicy itself ---------------------------------------------------------------

    public function testPolicyTellsTheTypesApart(): void {
        $this->assertTrue(NoticePolicy::isNotice($this->course('notice')));
        $this->assertFalse(NoticePolicy::isNotice($this->course('course')));
        // a row loaded before the column was read has no type: a normal course
        $this->assertFalse(NoticePolicy::isNotice(new Course()));

        NoticePolicy::assertNotNotice($this->course('course'));
        $this->expectException(CourseTypeException::class);
        NoticePolicy::assertNotNotice($this->course('notice'));
    }

    // ---- CourseService (pools, self-enrolment, required-content switches, modes) -----------

    /** @return array<string, array{\Closure(CourseService): mixed}> */
    public static function courseServiceGuards(): array {
        return [
            'attach a pool' => [static fn (CourseService $s) => $s->addPool(self::COURSE_ID, 1, 0, true, self::OWNER)],
            'self-enrolment' => [static fn (CourseService $s) => $s->enroll(self::COURSE_ID, 'lea')],
            'open before confirm off' => [static fn (CourseService $s) => $s->setRequiredContentOptions(self::COURSE_ID, self::OWNER, null, null, false)],
            'exam gate on' => [static fn (CourseService $s) => $s->setRequiredContentOptions(self::COURSE_ID, self::OWNER, true, null, null)],
            'learning modes' => [static fn (CourseService $s) => $s->updateModeConfig(self::COURSE_ID, self::OWNER, ['training' => true])],
        ];
    }

    private function courseService(Course $course, FakeDbConnection $db, ?CourseMapper &$mapper = null, ?CourseMemberMapper &$members = null): CourseService {
        $mapper = $this->createMock(CourseMapper::class);
        $mapper->method('findById')->willReturn($course);
        $mapper->method('update')->willReturnArgument(0);
        $members = $this->createMock(CourseMemberMapper::class);
        $members->method('findByCourseAndUser')->willThrowException(new DoesNotExistException('none'));
        $members->method('insert')->willReturnArgument(0);
        return new CourseService(
            $mapper,
            $this->createMock(CoursePoolMapper::class),
            $members,
            $this->createMock(RoleService::class),
            $db,
            $this->createMock(IGroupManager::class),
            $this->createMock(IUserManager::class),
            $this->createMock(XpService::class),
            $this->createMock(BadgeService::class),
            $this->createMock(StreakService::class),
            $this->createMock(CurriculumScopeMapper::class),
            $this->createMock(FeedService::class),
        );
    }

    #[DataProvider('courseServiceGuards')]
    public function testCourseServiceRefusesOnANoticeAndWritesNothing(\Closure $action): void {
        $db = new FakeDbConnection();
        $service = $this->courseService($this->course('notice'), $db, $mapper, $members);
        $mapper->expects($this->never())->method('update');
        $members->expects($this->never())->method('insert');

        try {
            $action($service);
            $this->fail('a notice course must refuse this');
        } catch (CourseTypeException $e) {
            $this->assertSame(CourseTypeException::CODE, 'not_for_notice');
        }
        $this->assertSame([], $db->issuedBuilders, 'no query may run after the refusal');
        $this->assertSame(0, $db->beginTransactionCalls);
    }

    #[DataProvider('courseServiceGuards')]
    public function testCourseServiceDoesNotRefuseANormalCourse(\Closure $action): void {
        $service = $this->courseService($this->course('course'), new FakeDbConnection());
        try {
            $action($service);
        } catch (\Throwable $e) {
            // The mocks end some paths early (a pool the fakes do not know); never with the type guard.
            $this->assertNotInstanceOf(CourseTypeException::class, $e);
        }
        $this->addToAssertionCount(1);
    }

    public function testNormalCourseKeepsItsBehaviour(): void {
        // The three that complete on the fakes, checked for their real result.
        $db = new FakeDbConnection();
        $service = $this->courseService($this->course('course'), $db);
        $this->assertSame('lea', $service->enroll(self::COURSE_ID, 'lea')->getUserId());
        $this->assertTrue($service->updateModeConfig(self::COURSE_ID, self::OWNER, ['training' => true])['training']);
        $service->setRequiredContentOptions(self::COURSE_ID, self::OWNER, null, null, false);
        // switching open-before-confirm off still deletes the opens of a normal course
        $this->assertSame('learning_doc_opens', $db->issuedBuilders[0]->table ?? null);
    }

    // ---- CourseEnrollmentService (members: learners refused, co-instructors allowed) -------

    private function enrollment(Course $course, ?CourseMemberMapper &$members = null): CourseEnrollmentService {
        $courseService = $this->createMock(CourseService::class);
        $courseService->method('assertInstructorOfCourse')->willReturn($course);
        $members = $this->createMock(CourseMemberMapper::class);
        $members->method('findByCourseAndUser')->willThrowException(new DoesNotExistException('none'));
        $members->method('findByCourse')->willReturn([]);
        return new CourseEnrollmentService(
            $courseService,
            $members,
            $this->createMock(IUserManager::class),
            $this->createMock(IGroupManager::class),
            $this->createMock(IShareManager::class),
            $this->createMock(ISearch::class),
            $this->createMock(INotificationManager::class),
            $this->createMock(ITimeFactory::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(ActivityPublisher::class),
        );
    }

    /** @return array<string, array{\Closure(CourseEnrollmentService): mixed}> */
    public static function learnerEnrolments(): array {
        return [
            'add one learner' => [static fn (CourseEnrollmentService $s) => $s->addMember(self::COURSE_ID, 'lea', 'student', self::OWNER)],
            'an unknown role counts as learner' => [static fn (CourseEnrollmentService $s) => $s->addMember(self::COURSE_ID, 'lea', 'guest', self::OWNER)],
            'bulk learners' => [static fn (CourseEnrollmentService $s) => $s->bulkAdd(self::COURSE_ID, ['lea'], [], 'student', self::OWNER)],
            'group snapshot' => [static fn (CourseEnrollmentService $s) => $s->enrolGroupSnapshot(
                (static function (): Course {
                    $c = new Course();
                    $c->setId(self::COURSE_ID);
                    $c->setCourseType('notice');
                    return $c;
                })(),
                'staff',
                self::OWNER,
            )],
        ];
    }

    #[DataProvider('learnerEnrolments')]
    public function testLearnersAreNotEnrolledIntoANotice(\Closure $action): void {
        $service = $this->enrollment($this->course('notice'), $members);
        $members->expects($this->never())->method('insert');
        $this->expectException(CourseTypeException::class);
        $action($service);
    }

    public function testCoInstructorsCanStillBeAddedToANotice(): void {
        $service = $this->enrollment($this->course('notice'));
        try {
            $service->addMember(self::COURSE_ID, 'colleague', 'instructor', self::OWNER);
        } catch (\Throwable $e) {
            // the fake user manager knows nobody; the type guard must not be what stops it
            $this->assertNotInstanceOf(CourseTypeException::class, $e);
        }
        try {
            $service->bulkAdd(self::COURSE_ID, [], [], 'instructor', self::OWNER);
            $this->fail('nothing selected must still be refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('nothing_selected', $e->getMessage());
        }
    }

    public function testLearnersAreStillEnrolledIntoANormalCourse(): void {
        $service = $this->enrollment($this->course('course'));
        try {
            $service->bulkAdd(self::COURSE_ID, [], [], 'student', self::OWNER);
            $this->fail('nothing selected must be refused');
        } catch (\InvalidArgumentException $e) {
            // reached the old validation: the type guard did not fire
            $this->assertSame('nothing_selected', $e->getMessage());
        }
    }

    public function testMemberControllerAnswers409WithItsCode(): void {
        $enrollment = $this->createMock(CourseEnrollmentService::class);
        $enrollment->method('addMember')->willThrowException(new CourseTypeException());
        $enrollment->method('bulkAdd')->willThrowException(new CourseTypeException());
        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnArgument(0);
        $controller = new CourseMemberController('learning', $this->createMock(IRequest::class), $enrollment, $l10n, $this->createMock(LoggerInterface::class), self::OWNER);

        foreach ([$controller->add(self::COURSE_ID, 'lea'), $controller->bulk(self::COURSE_ID, ['lea'], [])] as $response) {
            $this->assertSame(409, $response->getStatus());
            $this->assertSame('not_for_notice', $response->getData()['code']);
        }
    }

    // ---- CourseController -------------------------------------------------------------------

    private function courseController(Course $course, ?CourseService &$service = null, ?CourseMapper &$mapper = null, ?CourseEnrollmentService &$enrollment = null): CourseController {
        $mapper = $this->createMock(CourseMapper::class);
        $mapper->method('findById')->willReturn($course);
        $mapper->method('update')->willReturnArgument(0);
        $members = $this->createMock(CourseMemberMapper::class);
        $members->method('findByCourseAndUser')->willThrowException(new DoesNotExistException('none'));
        $service = $this->createMock(CourseService::class);
        $service->method('assertInstructorOfCourse')->willReturn($course);
        $enrollment = $this->createMock(CourseEnrollmentService::class);
        return new CourseController(
            'learning',
            $this->createMock(IRequest::class),
            $mapper,
            $members,
            $this->createMock(CourseArchiveService::class),
            $service,
            $this->createMock(RoleService::class),
            $this->createMock(ScheduleService::class),
            $this->createMock(PassCriteriaService::class),
            $this->createMock(ExamAttemptPolicy::class),
            $enrollment,
            $this->createMock(LoggerInterface::class),
            self::OWNER,
        );
    }

    /** @return array<string, array{\Closure(CourseController): DataResponse}> */
    public static function courseControllerSettings(): array {
        return [
            'exam date' => [static fn (CourseController $c) => $c->updateExamDate(self::COURSE_ID, null)],
            'certificate' => [static fn (CourseController $c) => $c->updateCertConfig(self::COURSE_ID, true)],
            'practice exam' => [static fn (CourseController $c) => $c->updatePracticeConfig(self::COURSE_ID, true)],
        ];
    }

    #[DataProvider('courseControllerSettings')]
    public function testCourseSettingsAre409OnANotice(\Closure $action): void {
        $controller = $this->courseController($this->course('notice'), $service, $mapper);
        $mapper->expects($this->never())->method('update');
        $response = $action($controller);
        $this->assertSame(409, $response->getStatus());
        $this->assertSame('not_for_notice', $response->getData()['error']);
    }

    #[DataProvider('courseControllerSettings')]
    public function testCourseSettingsStillSaveOnANormalCourse(\Closure $action): void {
        $controller = $this->courseController($this->course('course'), $service, $mapper);
        $mapper->expects($this->once())->method('update');
        $this->assertSame(200, $action($controller)->getStatus());
    }

    /**
     * The service-level refusals reach the client as 409, not as the 400/500 of the generic
     * catch below them.
     *
     * @return array<string, array{string, \Closure(CourseController): DataResponse, mixed, int}>
     */
    public static function courseControllerCatches(): array {
        return [
            'required-content switches' => ['setRequiredContentOptions', static fn (CourseController $c) => $c->setVideoGate(self::COURSE_ID, null, null, false), 'course', 200],
            'attach a pool' => ['addPool', static fn (CourseController $c) => $c->addPool(self::COURSE_ID, 3), 'pool', 201],
            'self-enrolment' => ['enroll', static fn (CourseController $c) => $c->enroll(self::COURSE_ID), 'member', 201],
            'learning modes' => ['updateModeConfig', static fn (CourseController $c) => $c->updateModeConfig(self::COURSE_ID, ['training' => true]), 'config', 200],
        ];
    }

    #[DataProvider('courseControllerCatches')]
    public function testServiceRefusalBecomes409(string $method, \Closure $action, string $ok, int $okStatus): void {
        $controller = $this->courseController($this->course('notice'), $service);
        $service->method($method)->willThrowException(new CourseTypeException());
        $response = $action($controller);
        $this->assertSame(409, $response->getStatus());
        $this->assertSame('not_for_notice', $response->getData()['error']);
    }

    #[DataProvider('courseControllerCatches')]
    public function testServiceSuccessIsUnchanged(string $method, \Closure $action, string $ok, int $okStatus): void {
        $controller = $this->courseController($this->course('course'), $service);
        $result = match ($ok) {
            'course' => $this->course('course'),
            'pool' => new \OCA\Learning\Db\CoursePool(),
            'member' => new CourseMember(),
            default => ['training' => true],
        };
        $service->method($method)->willReturn($result);
        $this->assertSame($okStatus, $action($controller)->getStatus());
    }

    public function testCreateRefusesAGroupForANoticeBeforeSaving(): void {
        $controller = $this->courseController($this->course('notice'), $service);
        $service->expects($this->never())->method('create');
        $response = $controller->create('Hausordnung', null, 'staff', 'notice');
        $this->assertSame(409, $response->getStatus());
        $this->assertSame('not_for_notice', $response->getData()['code']);
    }

    public function testCreateChecksTheDeadline(): void {
        $controller = $this->courseController($this->course('notice'), $service);
        $service->expects($this->never())->method('create');
        foreach ([0, 366, -1] as $days) {
            $response = $controller->create('Hausordnung', null, null, 'notice', $days);
            $this->assertSame(400, $response->getStatus(), (string)$days);
            $this->assertSame('invalid_deadline', $response->getData()['code']);
        }
    }

    public function testCreateHandsTheNoticeAndItsDeadlineToTheService(): void {
        $controller = $this->courseController($this->course('notice'), $service);
        $service->expects($this->exactly(2))->method('create')
            ->willReturnCallback(function (string $title, ?string $d, ?string $g, string $uid, ?string $profile, ?int $days): Course {
                static $calls = 0;
                $calls++;
                $this->assertSame('notice', $profile);
                $this->assertSame($calls === 1 ? 10 : 365, $days, 'null becomes the default 10');
                $this->assertNull($g);
                return $this->course('notice');
            });
        $this->assertSame(201, $controller->create('Hausordnung', null, null, 'notice')->getStatus());
        $this->assertSame(201, $controller->create('Hausordnung', null, '  ', 'notice', 365)->getStatus());
    }

    public function testCreateOfANormalCourseIgnoresADeadline(): void {
        $controller = $this->courseController($this->course('course'), $service);
        $service->expects($this->once())->method('create')
            ->with('Netz', null, null, self::OWNER, 'mandatory', null)
            ->willReturn($this->course('course'));
        $this->assertSame(201, $controller->create('Netz', null, null, 'mandatory', 0)->getStatus());
    }

    public function testUpdateRefusesAGroupOnANotice(): void {
        $controller = $this->courseController($this->course('notice'), $service, $mapper, $enrollment);
        $service->expects($this->never())->method('update');
        $enrollment->expects($this->never())->method('enrolGroupSnapshot');
        $response = $controller->update(self::COURSE_ID, 'Neu', null, null, 'staff');
        $this->assertSame(409, $response->getStatus());
    }

    public function testUpdateOfANoticeWithoutAGroupStillSaves(): void {
        $controller = $this->courseController($this->course('notice'), $service);
        $service->expects($this->once())->method('update')->willReturn($this->course('notice'));
        // the edit form always sends the (empty) group
        $this->assertSame(200, $controller->update(self::COURSE_ID, 'Neu', '', null, '')->getStatus());
    }

    public function testUpdateOfANormalCourseStillEnrolsTheGroup(): void {
        $controller = $this->courseController($this->course('course'), $service, $mapper, $enrollment);
        $enrollment->method('assertGroupEnrollable')->willReturn('staff');
        $enrollment->expects($this->once())->method('enrolGroupSnapshot')
            ->willReturn(['added' => [], 'already' => [], 'roleUnchanged' => [], 'notFound' => [], 'groupsUnavailable' => [], 'failed' => []]);
        $service->method('update')->willReturn($this->course('course'));
        $this->assertSame(200, $controller->update(self::COURSE_ID, null, null, null, 'staff')->getStatus());
    }

    // ---- DocumentController (folder, scan, extract all, remove) ---------------------------

    private function documentController(Course $course, ?DocumentService &$documents = null): DocumentController {
        $request = $this->createMock(IRequest::class);
        $request->method('getParam')->willReturnMap([['folder', null, '/Kurs']]);
        $documents = $this->createMock(DocumentService::class);
        $documents->method('setMaterialFolder')->willReturn('/Kurs');
        $documents->method('scanFolder')->willReturn([]);
        $documents->method('projectDocuments')->willReturn([]);
        $documents->method('listDocuments')->willReturn([]);
        $courseService = $this->createMock(CourseService::class);
        $courseService->method('assertInstructorOfCourse')->willReturn($course);
        $roles = $this->createMock(RoleService::class);
        $roles->method('isInstructor')->willReturn(true);
        return new DocumentController('learning', $request, $documents, $courseService, $roles, $this->createMock(LoggerInterface::class), self::OWNER);
    }

    /** @return array<string, array{string, \Closure(DocumentController): DataResponse}> */
    public static function documentActions(): array {
        return [
            'set the material folder' => ['setMaterialFolder', static fn (DocumentController $c) => $c->setFolder(self::COURSE_ID)],
            'scan the folder' => ['scanFolder', static fn (DocumentController $c) => $c->scan(self::COURSE_ID)],
            // extractAll() scans first: a scan would take a notice document out of the list
            'extract all (scans first)' => ['extractAll', static fn (DocumentController $c) => $c->extractAll(self::COURSE_ID)],
            'remove an entry' => ['removeEntry', static fn (DocumentController $c) => $c->remove(self::COURSE_ID, 31)],
        ];
    }

    #[DataProvider('documentActions')]
    public function testDocumentActionsAre409OnANotice(string $serviceMethod, \Closure $action): void {
        $controller = $this->documentController($this->course('notice'), $documents);
        $documents->expects($this->never())->method($serviceMethod);
        $response = $action($controller);
        $this->assertSame(409, $response->getStatus());
        $this->assertSame('not_for_notice', $response->getData()['error']);
    }

    #[DataProvider('documentActions')]
    public function testDocumentActionsRunOnANormalCourse(string $serviceMethod, \Closure $action): void {
        $controller = $this->documentController($this->course('course'), $documents);
        $documents->expects($this->once())->method($serviceMethod);
        $this->assertSame(200, $action($controller)->getStatus());
    }

    // ---- CourseVideoController (required documents, ask again) -----------------------------

    private function videoController(Course $course, ?RequiredDocumentService &$required = null, ?CourseVideoMapper &$videos = null): CourseVideoController {
        $videos = $this->createMock(CourseVideoMapper::class);
        $videos->method('findDocumentRowsByCourse')->willReturn([]);
        $videos->method('findByCourse')->willReturn([]);
        $row = new CourseVideo();
        $row->setId(70);
        $row->setCourseId(self::COURSE_ID);
        $row->setSourceType('document');
        $videos->method('findById')->willReturn($row);
        $courseService = $this->createMock(CourseService::class);
        $courseService->method('assertInstructorOfCourse')->willReturn($course);
        $required = $this->createMock(RequiredDocumentService::class);
        $required->method('changeRequired')->willReturn([]);
        $required->method('requestReconfirm')->willReturn([]);
        $progress = $this->createMock(VideoProgressService::class);
        $progress->method('isDurationValidForGate')->willReturn(true);
        return new CourseVideoController(
            'learning',
            $this->createMock(IRequest::class),
            $videos,
            $courseService,
            $progress,
            $this->createMock(IRootFolder::class),
            $this->createMock(LoggerInterface::class),
            self::OWNER,
            $this->createMock(CourseDocumentMapper::class),
            $required,
        );
    }

    /** @return array<string, array{string, \Closure(CourseVideoController): DataResponse}> */
    public static function requiredDocumentActions(): array {
        return [
            'mark documents required' => ['changeRequired', static fn (CourseVideoController $c) => $c->setDocumentsRequired(self::COURSE_ID, [], false)],
            'ask everyone again' => ['requestReconfirm', static fn (CourseVideoController $c) => $c->requestReconfirm(70)],
        ];
    }

    #[DataProvider('requiredDocumentActions')]
    public function testRequiredDocumentActionsAre409OnANotice(string $serviceMethod, \Closure $action): void {
        $controller = $this->videoController($this->course('notice'), $required);
        $required->expects($this->never())->method($serviceMethod);
        $response = $action($controller);
        $this->assertSame(409, $response->getStatus());
        $this->assertSame('not_for_notice', $response->getData()['error']);
    }

    #[DataProvider('requiredDocumentActions')]
    public function testRequiredDocumentActionsRunOnANormalCourse(string $serviceMethod, \Closure $action): void {
        $controller = $this->videoController($this->course('course'), $required);
        $required->expects($this->once())->method($serviceMethod);
        $this->assertSame(200, $action($controller)->getStatus());
    }

    /**
     * The per-row routes of the registry: through them a notice document could be made optional
     * (DELETE), pointed elsewhere (PUT) or a video added (POST) past the guard of the Required
     * column. On a notice none of them reaches the mapper or the required-document service.
     *
     * @return array<string, array{\Closure(CourseVideoController): DataResponse, string, int}>
     */
    public static function registryRowActions(): array {
        return [
            'add a video row' => [static fn (CourseVideoController $c) => $c->create(self::COURSE_ID, 'youtube-nocookie', 'dQw4w9WgXcQ', 'V', 60), 'insert', 201],
            'add a document row' => [static fn (CourseVideoController $c) => $c->create(self::COURSE_ID, 'document', '9'), 'insert', 0],
            'change a row' => [static fn (CourseVideoController $c) => $c->update(70, null, null, 'New title'), 'update', 200],
            'remove a document row' => [static fn (CourseVideoController $c) => $c->destroy(70), 'delete', 204],
        ];
    }

    #[DataProvider('registryRowActions')]
    public function testRegistryRowActionsAre409OnANotice(\Closure $action, string $mapperMethod, int $normalStatus): void {
        $controller = $this->videoController($this->course('notice'), $required, $videos);
        $required->expects($this->never())->method('changeRequired');
        $videos->expects($this->never())->method('insert');
        $videos->expects($this->never())->method('update');
        $videos->expects($this->never())->method('delete');
        $response = $action($controller);
        $this->assertSame(409, $response->getStatus());
        $this->assertSame('not_for_notice', $response->getData()['error']);
    }

    #[DataProvider('registryRowActions')]
    public function testRegistryRowActionsRunOnANormalCourse(\Closure $action, string $mapperMethod, int $normalStatus): void {
        $controller = $this->videoController($this->course('course'), $required, $videos);
        $videos->method($mapperMethod)->willReturnArgument(0);
        $response = $action($controller);
        $data = $response->getData();
        $this->assertNotSame('not_for_notice', is_array($data) ? ($data['error'] ?? null) : null);
        if ($normalStatus !== 0) {
            $this->assertSame($normalStatus, $response->getStatus());
        }
    }

    // ---- Course merge (occ) -----------------------------------------------------------------

    /** @return array<string, array{string, string}> */
    public static function mergePairs(): array {
        return [
            'from a notice' => ['notice', 'course'],
            'into a notice' => ['course', 'notice'],
        ];
    }

    #[DataProvider('mergePairs')]
    public function testANoticeIsNeverMerged(string $sourceType, string $targetType): void {
        $this->expectException(CourseTypeException::class);
        $this->mergeService($sourceType, $targetType)->mergeCourseAsSystem(5, 6, true);
    }

    public function testTwoNormalCoursesStillMerge(): void {
        try {
            $this->mergeService('course', 'course')->mergeCourseAsSystem(5, 6, true);
        } catch (\Throwable $e) {
            $this->assertNotInstanceOf(CourseTypeException::class, $e);
        }
        $this->addToAssertionCount(1);
    }

    private function mergeService(string $sourceType, string $targetType): CourseMergeService {
        $source = $this->course($sourceType);
        $target = $this->course($targetType);
        $target->setId(6);
        $mapper = $this->createMock(CourseMapper::class);
        $mapper->method('findById')->willReturnMap([[5, $source], [6, $target]]);
        $members = $this->createMock(CourseMemberMapper::class);
        $members->method('findByCourse')->willReturn([]);
        $pools = $this->createMock(CoursePoolMapper::class);
        $pools->method('findByCourse')->willReturn([]);
        return new CourseMergeService(
            $mapper,
            $members,
            $pools,
            $this->createMock(PoolMapper::class),
            $this->createMock(CourseArchiveService::class),
            $this->createMock(RoleService::class),
            new FakeDbConnection(),
            $this->createMock(LoggerInterface::class),
        );
    }
}
