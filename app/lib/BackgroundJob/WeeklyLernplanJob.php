<?php
declare(strict_types=1);
namespace OCA\Learning\BackgroundJob;

use OCA\Learning\Service\NoteGeneratorService;
use OCA\Learning\Service\LernprofilService;
use OCA\Learning\Service\Llm\LlmBudgetExceededException;
use OCA\Learning\Service\Llm\LlmConsentException;
use OCA\Learning\Service\Llm\LlmGateway;
use OCA\Learning\Service\Llm\LlmProviderException;
use OCA\Learning\Service\Llm\LlmPurpose;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * WeeklyLernplanJob — Phase 27: Auto-Trigger (TRIG-03)
 *
 * Writes every active learner with AI consent and a weak pool one refreshed note in
 * /Learning/Zusammenfassungen/ per calendar week (Monday to Sunday, UTC).
 *
 * The job runs hourly and does a bounded share of the work each time. A pass goes through all
 * active users once; the app value weekly_lernplan_cursor holds the last user it took up, '' between
 * passes. The week is stored in the user value weekly_note_week before the note is sent, and the user is
 * left out for the rest of it, also when the attempt failed: the consent text promises that data goes to
 * the AI provider once a week. Users for whom nothing was sent (skipped, refused by our own limit) carry
 * nothing: the next pass, at the earliest a day after the previous one began or in a new week, tries
 * them again. A pass that is still running when the
 * week changes goes on to the end of the list first, so nobody at the end is left out for good.
 */
class WeeklyLernplanJob extends TimedJob {
    private IDBConnection $db;
    private NoteGeneratorService $noteGeneratorService;
    private LernprofilService $lernprofilService;
    private LoggerInterface $logger;
    private LlmGateway $gateway;
    private IAppConfig $appConfig;
    private IConfig $config;
    private ITimeFactory $clock;

    /** App value: the last user id the running pass took up ('' = no pass is running). */
    public const CURSOR_KEY = 'weekly_lernplan_cursor';

    /** App value: when the current or latest pass began (Unix time). */
    public const PASS_STARTED_KEY = 'weekly_lernplan_pass_started';

    /** User value: the week of the latest attempt to send a weekly note, e.g. 2026-W52. */
    public const USER_WEEK_KEY = 'weekly_note_week';

    private const INTERVAL = 3600;

    /** Earliest start of another pass in the same week, for those skipped. */
    private const PASS_INTERVAL = 86400;

    /** Users read per query. */
    private const BATCH_SIZE = 200;

    /** Limits of one run: notes tried, users looked at, seconds (checked between two users). */
    private const MAX_NOTES_PER_RUN = 50;
    private const MAX_USERS_PER_RUN = 1000;
    private const MAX_SECONDS_PER_RUN = 300;

    /** Minimum error-rate to be considered "weak enough" to generate a note. */
    private const MIN_ERROR_RATE = 20.0;

    public function __construct(
        ITimeFactory $time,
        IDBConnection $db,
        NoteGeneratorService $noteGeneratorService,
        LernprofilService $lernprofilService,
        LoggerInterface $logger,
        LlmGateway $gateway,
        IAppConfig $appConfig,
        IConfig $config,
        private IUserManager $userManager
    ) {
        parent::__construct($time);
        $this->setInterval(self::INTERVAL);
        // two runs side by side could both write the same user's note
        $this->setAllowParallelRuns(false);
        $this->db = $db;
        $this->noteGeneratorService = $noteGeneratorService;
        $this->lernprofilService = $lernprofilService;
        $this->logger = $logger;
        $this->gateway = $gateway;
        $this->appConfig = $appConfig;
        $this->config = $config;
        $this->clock = $time;
    }

    protected function run($argument): void {
        $started = $this->clock->getTime();
        $cursor = $this->appConfig->getValueString('learning', self::CURSOR_KEY, '');
        if ($cursor === '') {
            if (!$this->isPassDue($started)) {
                return;
            }
            $this->appConfig->setValueString('learning', self::PASS_STARTED_KEY, (string)$started);
        }

        $cutoff = $started - (60 * 86400);
        $counts = ['generated' => 0, 'skipped' => 0, 'skipped_consent' => 0, 'error' => 0];
        $seen = 0;

        do {
            $users = $this->fetchActiveUserBatch($cutoff, $cursor);
            $weeks = $users === [] ? [] : $this->config->getUserValueForUsers('learning', self::USER_WEEK_KEY, $users);
            foreach ($users as $userId) {
                if ($seen >= self::MAX_USERS_PER_RUN
                    || $counts['generated'] + $counts['error'] >= self::MAX_NOTES_PER_RUN
                    || $this->clock->getTime() - $started >= self::MAX_SECONDS_PER_RUN) {
                    $this->appConfig->setValueString('learning', self::CURSOR_KEY, $cursor);
                    $this->logCounts($counts);
                    return;
                }
                $seen++;
                $cursor = $userId;
                // Read per user: a run may go on past the end of the week.
                $week = self::weekOf($this->clock->getTime());
                if (($weeks[$userId] ?? '') === $week) {
                    continue;
                }
                // Before the work: a user who brings the whole process down must not be the first
                // of every following run.
                $this->appConfig->setValueString('learning', self::CURSOR_KEY, $cursor);
                $counts[$this->tryUser($userId)]++;
            }
        } while (count($users) >= self::BATCH_SIZE);

        $this->appConfig->setValueString('learning', self::CURSOR_KEY, '');
        $this->logCounts($counts);
    }

    /** @return 'generated'|'skipped'|'skipped_consent'|'error' */
    private function tryUser(string $userId): string {
        try {
            return $this->processUser($userId);
        } catch (\Throwable $e) {
            $this->logger->warning('WeeklyLernplanJob: failed for user {user}: {error}', [
                'user' => $userId,
                'error' => $e->getMessage(),
                'app' => 'learning',
            ]);
            return 'error';
        }
    }

    private function isPassDue(int $now): bool {
        $last = (int)$this->appConfig->getValueString('learning', self::PASS_STARTED_KEY, '0');
        return $now - $last >= self::PASS_INTERVAL || self::weekOf($last) !== self::weekOf($now);
    }

    /** ISO week with its year, e.g. 2026-W52. */
    private static function weekOf(int $time): string {
        return gmdate('o-\\WW', $time);
    }

    /** @param array{generated: int, skipped: int, skipped_consent: int, error: int} $counts */
    private function logCounts(array $counts): void {
        $this->logger->info(
            'WeeklyLernplanJob: processed={processed} skipped={skipped} skipped_consent={skippedConsent} errors={errors}',
            ['processed' => $counts['generated'], 'skipped' => $counts['skipped'], 'skippedConsent' => $counts['skipped_consent'], 'errors' => $counts['error'], 'app' => 'learning']
        );
    }

    /**
     * Generate a summary note for the user's weakest pool, if any.
     *
     * 5.5.2: users without valid AI consent are skipped before any learning data is read — the
     * note sends the weakest topic and wrongly answered questions to the AI provider.
     * 5.7.0: the weekly_note session is begun here, before that data is read, and the note is
     * sent with it — snapshot and consent epoch are those of the moment the assembly started.
     *
     * @return 'generated'|'skipped'|'skipped_consent' skipped: account disabled, no weak pool, no data or AI off
     */
    private function processUser(string $userId): string {
        if ($this->userManager->get($userId)?->isEnabled() !== true) {
            return 'skipped';
        }
        try {
            $session = $this->gateway->begin($userId, LlmPurpose::WeeklyNote);
        } catch (LlmConsentException $e) {
            return 'skipped_consent';
        } catch (LlmProviderException $e) {
            if ($e->category === 'disabled') {
                // AI switched off by the admin: nothing to send, no error of this job
                return 'skipped';
            }
            throw $e;
        }

        $weakTopics = $this->lernprofilService->getWeakestTopics($userId, null, 1);

        if (empty($weakTopics)) {
            return 'skipped';
        }

        $weakest = $weakTopics[0];

        // Skip if error rate is too low — no meaningful weak point to summarise
        if ((float)$weakest['error_rate'] < self::MIN_ERROR_RATE) {
            return 'skipped';
        }

        $poolId = (int)$weakest['pool_id'];

        // NoteGeneratorService.generateSummary() writes to /Learning/Zusammenfassungen/ under the
        // topic's name; a note the learner changed is kept under a dated name.
        // 5.7.0 (spec 2.4): sent as weekly_note. Consent revoked (or the recipient changed) after the
        // check above: the gateway sent nothing — a consent skip, not an error.
        // The week is stored first: should the attempt fail or the process die, nothing goes out twice.
        $this->config->setUserValue($userId, 'learning', self::USER_WEEK_KEY, self::weekOf($this->clock->getTime()));
        try {
            $this->noteGeneratorService->generateSummary($userId, $poolId, null, LlmPurpose::WeeklyNote, $session);
        } catch (LlmConsentException $e) {
            $this->forgetAttempt($userId);
            return 'skipped_consent';
        } catch (LlmProviderException $e) {
            if ($e instanceof LlmBudgetExceededException || $e->category === 'disabled') {
                $this->forgetAttempt($userId);
            }
            throw $e;
        }

        $this->logger->debug('WeeklyLernplanJob: generated note for user {user} pool {pool}', [
            'user' => $userId,
            'pool' => $poolId,
            'app' => 'learning',
        ]);

        return 'generated';
    }

    /** Refused before anything was sent: the user may be tried again this week. */
    private function forgetAttempt(string $userId): void {
        $this->config->deleteUserValue($userId, 'learning', self::USER_WEEK_KEY);
    }

    /**
     * Users after $after with at least one session completed since $cutoff: no notes for dormant
     * accounts.
     *
     * @return list<string>
     */
    private function fetchActiveUserBatch(int $cutoff, string $after): array {
        $qb = $this->db->getQueryBuilder();
        $qb->selectDistinct('user_id')
           ->from('learning_sessions')
           ->where($qb->expr()->isNotNull('completed_at'))
           ->andWhere($qb->expr()->gte('completed_at', $qb->createNamedParameter($cutoff)));
        if ($after !== '') {
            $qb->andWhere($qb->expr()->gt('user_id', $qb->createNamedParameter($after)));
        }
        $qb->orderBy('user_id', 'ASC')
           ->setMaxResults(self::BATCH_SIZE);

        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();

        return array_values(array_map('strval', array_column($rows, 'user_id')));
    }
}
