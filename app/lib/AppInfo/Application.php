<?php
declare(strict_types=1);
namespace OCA\Learning\AppInfo;

use OCA\Learning\Activity\CertificateSetting;
use OCA\Learning\Activity\CourseFeedSetting;
use OCA\Learning\Activity\EnrollmentSetting;
use OCA\Learning\Activity\ExamAttemptsSetting;
use OCA\Learning\Activity\MandatoryReminderSetting;
use OCA\Learning\Activity\NoticeSetting;
use OCA\Learning\Command\ArchiveCourseCommand;
use OCA\Learning\Command\AuditVerifyCommand;
use OCA\Learning\Command\ExportCourseCommand;
use OCA\Learning\Command\ExportPoolCommand;
use OCA\Learning\Command\ImportPoolJsonCommand;
use OCA\Learning\Command\ImportUsersCommand;
use OCA\Learning\Command\ImportVaultCommand;
use OCA\Learning\Command\InitIssuerCommand;
use OCA\Learning\Command\MergeCourseCommand;
use OCA\Learning\Service\Notice\NoticePdfRenderer;
use OCA\Learning\Service\Notice\TcLibNoticeRenderer;
use OCA\Learning\Service\CourseArchiveService;
use OCA\Learning\Service\CourseMergeService;
use OCA\Learning\Dashboard\LearningWidget;
use OCA\Learning\Db\RagChunkMapper;
use OCA\Learning\Service\DataMobilityService;
use OCA\Learning\Listener\InstructorUserDeletedListener;
use OCA\Learning\Listener\NoticeGroupMembershipListener;
use OCA\Learning\Listener\TicketRecipientUserDeletedListener;
use OCA\Learning\Listener\UserDeletedListener;
use OCA\Learning\Notification\Notifier;
use OCA\Learning\Search\PoolSearchProvider;
use OCA\Learning\Search\QuestionSearchProvider;
use OCA\Learning\Settings\LegalNoticeHelpSettings;
use OCA\Learning\Settings\PrivacyHelpSettings;
use OCP\Activity\IManager as ActivityManager;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\BackgroundJob\IJobList;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Settings\IManager as SettingsManager;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\Group\Events\UserAddedEvent;
use OCP\Group\Events\UserRemovedEvent;
use OCP\User\Events\UserDeletedEvent;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

class Application extends App implements IBootstrap {
    public const APP_ID = 'learning';

    /** GitHub #85: registered in boot(); the gamification setting comes from info.xml. */
    public const ACTIVITY_SETTINGS = [
        EnrollmentSetting::class,
        CertificateSetting::class,
        MandatoryReminderSetting::class,
        CourseFeedSetting::class,
        ExamAttemptsSetting::class,
        NoticeSetting::class,
    ];

    public function __construct() {
        parent::__construct(self::APP_ID);
    }

    public function register(IRegistrationContext $context): void {
        $context->registerDashboardWidget(LearningWidget::class);
        $context->registerNotifierService(Notifier::class);
        $context->registerEventListener(UserDeletedEvent::class, UserDeletedListener::class);
        $context->registerEventListener(UserDeletedEvent::class, InstructorUserDeletedListener::class);
        $context->registerEventListener(UserDeletedEvent::class, TicketRecipientUserDeletedListener::class);
        // Notices follow their linked groups (the sync job catches up whatever an event misses).
        $context->registerEventListener(UserAddedEvent::class, NoticeGroupMembershipListener::class);
        $context->registerEventListener(UserRemovedEvent::class, NoticeGroupMembershipListener::class);
        $context->registerEventListener(GroupDeletedEvent::class, NoticeGroupMembershipListener::class);
        // The notice report PDF: tc-lib-pdf from vendor-scoped/, loaded only when it is there.
        $context->registerServiceAlias(NoticePdfRenderer::class, TcLibNoticeRenderer::class);
        $context->registerSearchProvider(PoolSearchProvider::class);
        $context->registerSearchProvider(QuestionSearchProvider::class);
        $context->registerService(ImportVaultCommand::class, function (ContainerInterface $container): ImportVaultCommand {
            return new ImportVaultCommand(
                $container->get(RagChunkMapper::class),
                $container->get(LoggerInterface::class)
            );
        });
        $context->registerService(ExportPoolCommand::class, function (ContainerInterface $container): ExportPoolCommand {
            return new ExportPoolCommand(
                $container->get(DataMobilityService::class),
                $container->get(\OCA\Learning\Service\QuestionMediaService::class)
            );
        });
        $context->registerService(ImportPoolJsonCommand::class, function (ContainerInterface $container): ImportPoolJsonCommand {
            // English output, whatever the instance's default language is.
            return new ImportPoolJsonCommand(
                $container->get(\OCA\Learning\Service\PoolBulkImportService::class),
                $container->get(\OCP\L10N\IFactory::class)->get('learning', 'en')
            );
        });
        $context->registerService(ExportCourseCommand::class, function (ContainerInterface $container): ExportCourseCommand {
            return new ExportCourseCommand(
                $container->get(DataMobilityService::class)
            );
        });
        $context->registerService(ArchiveCourseCommand::class, function (ContainerInterface $container): ArchiveCourseCommand {
            return new ArchiveCourseCommand(
                $container->get(CourseArchiveService::class)
            );
        });
        $context->registerService(MergeCourseCommand::class, function (ContainerInterface $container): MergeCourseCommand {
            return new MergeCourseCommand(
                $container->get(CourseMergeService::class)
            );
        });
        $context->registerService(InitIssuerCommand::class, function (ContainerInterface $container): InitIssuerCommand {
            return new InitIssuerCommand(
                $container->get(\OCA\Learning\Service\KeyService::class)
            );
        });
        $context->registerService(ImportUsersCommand::class, function (ContainerInterface $container): ImportUsersCommand {
            return new ImportUsersCommand(
                $container->get(IUserManager::class),
                $container->get(IGroupManager::class),
                $container->get(\OCA\Learning\Service\AuditService::class),
                $container->get(IJobList::class),
            );
        });
        $context->registerService(AuditVerifyCommand::class, function (ContainerInterface $container): AuditVerifyCommand {
            return new AuditVerifyCommand(
                $container->get(\OCP\IDBConnection::class),
                $container->get(\OCA\Learning\Db\CertKeyMapper::class),
                $container->get(\OCP\Http\Client\IClientService::class),
            );
        });
    }

    /**
     * Runs on every request, so it stays free of database work (audit #206). Until 5.10 it also
     * checked eight background jobs (eight SELECTs on oc_jobs per request) and wrote the theming
     * legal links. The timed jobs are now declared in info.xml (<background-jobs>), which Nextcloud
     * registers on install and upgrade; the retired NotificationJob is removed by the repair step
     * RemoveRetiredJobs; the legal links follow the operator details when an admin saves them
     * (LegalOperatorController).
     */
    public function boot(IBootContext $context): void {
        $this->registerHelpSettings($context->getServerContainer());
        $this->registerActivitySettings($context->getServerContainer());
    }

    /**
     * GitHub #85: the activity settings beyond the one appinfo/info.xml names (gamification).
     * Registered here like the help settings, which is what Nextcloud does with the info.xml list
     * as well (IManager::registerSetting, resolved lazily). Without the activity app nobody reads
     * them, and registering costs nothing.
     */
    private function registerActivitySettings(ContainerInterface $container): void {
        try {
            $manager = $container->get(ActivityManager::class);
            foreach (self::ACTIVITY_SETTINGS as $setting) {
                $manager->registerSetting($setting);
            }
        } catch (\Throwable $e) {
            $container->get(LoggerInterface::class)->warning(
                'Learning: activity settings registration failed: ' . $e->getMessage(),
                ['app' => self::APP_ID]
            );
        }
    }

    private function registerHelpSettings(ContainerInterface $container): void {
        try {
            $manager = $container->get(SettingsManager::class);
            $manager->registerSetting(SettingsManager::SETTINGS_PERSONAL, PrivacyHelpSettings::class);
            $manager->registerSetting(SettingsManager::SETTINGS_PERSONAL, LegalNoticeHelpSettings::class);
        } catch (\Throwable $e) {
            $container->get(LoggerInterface::class)->warning(
                'Learning: help settings registration failed: ' . $e->getMessage(),
                ['app' => self::APP_ID]
            );
        }
    }
}
