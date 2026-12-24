<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\BackgroundJob;

use OCA\Learning\BackgroundJob\WeeklyLernplanJob;
use OCA\Learning\Service\LernprofilService;
use OCA\Learning\Service\Llm\ConnectionStore;
use OCA\Learning\Service\Llm\LlmBudgetExceededException;
use OCA\Learning\Service\Llm\LlmConsentException;
use OCA\Learning\Service\Llm\LlmProviderException;
use OCA\Learning\Service\Llm\LlmGateway;
use OCA\Learning\Service\Llm\LlmPurpose;
use OCA\Learning\Service\Llm\LlmSession;
use OCA\Learning\Service\NoteGeneratorService;
use OCA\Learning\Tests\Support\FakeAppConfigValues;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCA\Learning\Tests\Support\FakeQueryBuilder;
use OCA\Learning\Tests\Support\FakeResult;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The weekly note took at most 200 accounts per run and ran once in seven days, so with 500 active
 * learners each got a note every third week only. Now the job runs hourly, does a bounded share each
 * time and remembers per user which week's note is written.
 */
#[AllowMockObjectsWithoutExpectations]
final class WeeklyLernplanJobWeekTest extends TestCase {
    private const HOUR = 3600;
    private const DAY = 86400;

    private int $now;
    private FakeAppConfigValues $values;
    /** @var array<string, string> uid => stored week */
    private array $weeks = [];
    /** @var list<string> active learners, sorted */
    private array $active = [];
    /** @var list<string> uids a note was written for, in order */
    private array $notes = [];
    /** @var list<string> uids whose consent was asked for, in order */
    private array $asked = [];
    /** @var list<string> */
    private array $withoutConsent = [];
    /** @var list<string> */
    private array $failing = [];
    /** @var list<string> uids whose stored week cannot be written */
    private array $unwritable = [];
    /** @var list<string> disabled accounts */
    private array $disabled = [];
    /** @var list<string> learning data without an account */
    private array $deleted = [];
    /** What a failing user's note throws; null = provider down. */
    private ?\Throwable $failure = null;
    /** @var array<string, list<string>> uid => one entry per call of the note generator */
    private array $attempts = [];
    private int $secondsPerNote = 1;
    /** @var list<string|null> the stored cursor while a note is being written */
    private array $cursorDuringWork = [];

    protected function setUp(): void {
        $this->now = (int)gmmktime(0, 5, 0, 1, 5, 2026);   // a Monday
        $this->values = new FakeAppConfigValues();
    }

    /** Nothing of a disabled or missing account goes to the AI provider; enabled again, it gets its note. */
    public function testADisabledAccountGetsNoNoteUntilItIsEnabledAgain(): void {
        $this->active = ['anna', 'ben', 'cleo'];
        $this->disabled = ['ben'];
        $this->deleted = ['cleo'];
        $this->invokeRun($this->job());
        $this->assertSame(['anna'], $this->asked);
        $this->assertSame(['anna'], $this->notes);

        $this->disabled = [];
        $this->now += self::DAY;
        $this->invokeRun($this->job());
        $this->assertSame(['anna', 'ben'], $this->notes);
    }

    public function testFiveHundredLearnersGetExactlyOneNotePerWeek(): void {
        $this->active = self::users(500);

        $this->runHourly(7 * 24, function (int $notesInRun): void {
            $this->assertLessThanOrEqual(50, $notesInRun, 'bounded work per run');
        });
        $this->assertOneNoteEach($this->active);

        $this->notes = [];
        $this->runHourly(7 * 24);
        $this->assertOneNoteEach($this->active);
    }

    public function testTheJobIsDueEveryHour(): void {
        $this->assertSame(self::HOUR, $this->job()->getInterval());
    }

    public function testSkippedAndFailedUsersBlockNobody(): void {
        $this->active = self::users(300);
        $this->withoutConsent = array_slice($this->active, 0, 250);
        $this->failing = [$this->active[260]];

        $this->runHourly(1);
        $this->assertCount(49, $this->notes, 'the skipped ones take no slot from the others');
        $this->assertArrayNotHasKey($this->active[0], $this->weeks);

        // consent given: caught up in the same week; the failed one has had its attempt
        $granted = $this->active[0];
        array_shift($this->withoutConsent);
        $recovered = $this->active[260];
        $this->failing = [];
        $this->notes = [];
        $this->runHourly(2 * 24);
        $this->assertSame([$granted], $this->notes);

        $this->runHourly(7 * 24);
        $this->assertContains($recovered, $this->notes, 'tried again in the next week');
    }

    /** The consent text says once a week: a failed attempt may have sent the data already. */
    public function testAFailingUserIsTriedOnceAWeek(): void {
        $this->active = ['anna', 'ben'];
        $this->failing = ['anna'];

        $this->runHourly(7 * 24);

        $this->assertSame(['anna'], $this->attempts['anna']);
        $this->assertSame(['ben'], $this->notes);

        $this->runHourly(24);
        $this->assertSame(['anna', 'anna'], $this->attempts['anna'], 'one more in the next week');
    }

    /** Refused before anything was sent (daily limit, AI switched off, consent gone): the attempt is not used up. */
    public function testARefusalBeforeSendingLeavesTheAttemptOfTheWeek(): void {
        foreach ([new LlmBudgetExceededException(), new LlmProviderException('disabled'), new LlmConsentException()] as $refusal) {
            $this->setUp();
            $this->weeks = $this->notes = [];
            $this->active = ['anna'];
            $this->failing = ['anna'];
            $this->failure = $refusal;
            $this->runHourly(1);
            $this->assertSame([], $this->notes);

            $this->failing = [];
            $this->runHourly(2 * 24);
            $this->assertSame(['anna'], $this->notes, $refusal::class);
        }
    }

    /** The limit of the provider answers a request that was sent. */
    public function testARateLimitOfTheProviderUsesUpTheAttempt(): void {
        $this->active = ['anna'];
        $this->failing = ['anna'];
        $this->failure = new LlmProviderException('rate_limit');
        $this->runHourly(7 * 24);
        $this->assertSame(['anna'], $this->attempts['anna']);
    }

    /** The process may die on one user; the next run then goes on after them. */
    public function testTheCursorIsStoredBeforeTheWork(): void {
        $this->active = ['anna', 'ben'];
        $this->runHourly(1);
        $this->assertSame(['anna', 'ben'], $this->cursorDuringWork);

        $this->notes = [];
        $this->weeks = [];
        $this->values->set('learning', 'weekly_lernplan_cursor', 'anna');
        $this->runHourly(1);
        $this->assertSame(['ben'], $this->notes);
    }

    public function testASlowProviderEndsTheRunAndTheNextOneGoesOn(): void {
        $this->active = self::users(8);
        $this->secondsPerNote = 100;

        $this->runHourly(1);
        $this->assertCount(3, $this->notes);
        $this->runHourly(2);
        $this->assertSame($this->active, $this->notes);
    }

    /** More users than a week holds: the end of the list is served first, not left out every week. */
    public function testAPassGoesOnAfterTheWeekHasChanged(): void {
        $this->active = self::users(120);
        $this->now += 7 * self::DAY - self::HOUR;   // the last hour of the week

        $this->runHourly(1);
        $this->assertSame(array_slice($this->active, 0, 50), $this->notes);

        $this->notes = [];
        $this->runHourly(2);
        $this->assertSame(array_slice($this->active, 50), $this->notes);
        $this->notes = [];
        $this->runHourly(3);
        $this->assertSame(array_slice($this->active, 0, 50), $this->notes, 'one each in the new week');
    }

    public function testNothingIsSentWhenTheWeekCannotBeStored(): void {
        $this->active = ['anna', 'ben'];
        $this->unwritable = ['anna'];
        $logged = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(function (string|\Stringable $m, array $context = []) use (&$logged): void {
            $logged = $context;
        });

        $this->invokeRun($this->job($logger));

        $this->assertSame([1, 1], [$logged['processed'], $logged['errors']]);
        $this->assertSame(['ben'], array_keys($this->weeks));
        $this->assertSame(['ben'], array_keys($this->attempts));
    }

    /** @param list<string> $expected */
    private function assertOneNoteEach(array $expected): void {
        $got = $this->notes;
        sort($got);
        $this->assertSame($expected, $got);
    }

    /** @param (callable(int): void)|null $afterRun */
    private function runHourly(int $times, ?callable $afterRun = null): void {
        for ($i = 0; $i < $times; $i++) {
            $before = count($this->notes);
            $start = $this->now;
            $this->invokeRun($this->job());
            if ($afterRun !== null) {
                $afterRun(count($this->notes) - $before);
            }
            $this->now = $start + self::HOUR;
        }
    }

    private function invokeRun(WeeklyLernplanJob $job): void {
        (new \ReflectionMethod(WeeklyLernplanJob::class, 'run'))->invoke($job, null);
    }

    /** A new instance per run, as cron creates it. */
    private function job(?LoggerInterface $logger = null): WeeklyLernplanJob {
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturnCallback(fn (): int => $this->now);
        $appConfig = $this->createMock(IAppConfig::class);
        $this->values->wire($appConfig);
        $config = $this->createMock(IConfig::class);
        $config->method('getUserValueForUsers')->willReturnCallback(
            fn ($app, $key, $uids): array => array_intersect_key($this->weeks, array_flip($uids)));
        $config->method('setUserValue')->willReturnCallback(function (string $uid, string $app, string $key, string $value): void {
            if (in_array($uid, $this->unwritable, true)) {
                throw new \RuntimeException('database gone');
            }
            $this->weeks[$uid] = $value;
        });
        $config->method('deleteUserValue')->willReturnCallback(function (string $uid): void {
            unset($this->weeks[$uid]);
        });
        $gateway = $this->createMock(LlmGateway::class);
        $gateway->method('begin')->willReturnCallback(function (?string $uid): LlmSession {
            $this->asked[] = (string)$uid;
            if (in_array($uid, $this->withoutConsent, true)) {
                throw new LlmConsentException();
            }
            return new LlmSession(ConnectionStore::legacyGemini(true), (string)$uid, LlmPurpose::WeeklyNote, 0);
        });
        $profile = $this->createMock(LernprofilService::class);
        $profile->method('getWeakestTopics')->willReturn([['pool_id' => 12, 'error_rate' => 55.0]]);
        $notes = $this->createMock(NoteGeneratorService::class);
        $notes->method('generateSummary')->willReturnCallback(function (string $uid): array {
            $this->cursorDuringWork[] = $this->values->get('learning', 'weekly_lernplan_cursor');
            $this->now += $this->secondsPerNote;
            $this->attempts[$uid][] = $uid;
            if (in_array($uid, $this->failing, true)) {
                throw $this->failure ?? new \RuntimeException('provider down');
            }
            $this->notes[] = $uid;
            return [];
        });
        $users = $this->createMock(\OCP\IUserManager::class);
        $users->method('get')->willReturnCallback(function (string $uid): ?\OCP\IUser {
            if (in_array($uid, $this->deleted, true)) {
                return null;
            }
            $user = $this->createMock(WeekTestAccount::class);
            $user->method('isEnabled')->willReturn(!in_array($uid, $this->disabled, true));
            return $user;
        });

        return new WeeklyLernplanJob($time, $this->db(), $notes, $profile,
            $logger ?? $this->createMock(LoggerInterface::class), $gateway, $appConfig, $config, $users);
    }

    /** The batches the job reads from the stored cursor on; later runs get a new connection. */
    private function db(): FakeDbConnection {
        $cursor = (string)$this->values->get('learning', 'weekly_lernplan_cursor');
        $rest = array_values(array_filter($this->active, static fn (string $u): bool => strcmp($u, $cursor) > 0));
        $builders = array_map(
            static fn (array $uids): FakeQueryBuilder => new FakeQueryBuilder(FakeResult::fromFetchAll(array_map(static fn (string $u): array => ['user_id' => $u], $uids))),
            array_chunk($rest, 200)
        );
        $builders[] = new FakeQueryBuilder(FakeResult::fromFetchAll([]));
        return new FakeDbConnection($builders);
    }

    /** @return list<string> */
    private static function users(int $count): array {
        return array_map(static fn (int $i): string => sprintf('u%03d', $i), range(1, $count));
    }
}

/** The unit stub of IUser has no isEnabled(). */
interface WeekTestAccount extends \OCP\IUser {
    public function isEnabled();
}
