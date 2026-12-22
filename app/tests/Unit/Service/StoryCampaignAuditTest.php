<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Db\CampaignState;
use OCA\Learning\Db\CampaignStateMapper;
use OCA\Learning\Db\StoryProgressMapper;
use OCA\Learning\Service\CampaignGraphService;
use OCA\Learning\Service\DauBotService;
use OCA\Learning\Service\GeminiService;
use OCA\Learning\Service\QuestionService;
use OCA\Learning\Service\StoryEngineService;
use OCA\Learning\Service\TelosService;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Audit 2026-11, package p03-campaign: the campaign loader, the progress list, the SQL random
 * function and the per-request pool cache of the story engine.
 */
#[AllowMockObjectsWithoutExpectations]
final class StoryCampaignAuditTest extends TestCase {
    private ?string $tmpDir = null;

    protected function tearDown(): void {
        if ($this->tmpDir !== null) {
            foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->tmpDir);
        }
    }

    private function makeService(
        ?IDBConnection $db = null,
        ?CampaignGraphService $graph = null,
        ?LoggerInterface $logger = null,
        ?StoryProgressMapper $progressMapper = null
    ): StoryEngineService {
        return new StoryEngineService(
            $progressMapper ?? $this->createMock(StoryProgressMapper::class),
            $db ?? $this->createMock(IDBConnection::class),
            $logger ?? $this->createMock(LoggerInterface::class),
            $this->createMock(GeminiService::class),
            $this->createMock(IConfig::class),
            $this->createMock(ICacheFactory::class),
            $graph ?? $this->createMock(CampaignGraphService::class),
            $this->createMock(TelosService::class),
            $this->createMock(QuestionService::class)
        );
    }

    private function callPrivate(object $object, string $method, array $args = []): mixed {
        $ref = new \ReflectionMethod($object, $method);
        $ref->setAccessible(true);
        return $ref->invokeArgs($object, $args);
    }

    /**
     * A connection that counts query builders and answers every query with no rows; the
     * builder accepts any call chain.
     */
    private function countingDb(string $provider = IDBConnection::PLATFORM_POSTGRES): IDBConnection {
        return new class($provider) implements IDBConnection {
            public int $builders = 0;

            public function __construct(private string $provider) {
            }

            public function getQueryBuilder() {
                $this->builders++;
                return new class {
                    public function __call(string $name, array $args): mixed {
                        if ($name === 'executeQuery') {
                            return new class {
                                public function fetchOne(): mixed {
                                    return false;
                                }

                                public function closeCursor(): bool {
                                    return true;
                                }
                            };
                        }
                        return $this;
                    }
                };
            }

            public function getDatabaseProvider(): string {
                return $this->provider;
            }

            public function executeQuery(string $sql, array $params = []) {
                return null;
            }

            public function escapeLikeParameter(string $input): string {
                return $input;
            }

            public function beginTransaction(): void {
            }

            public function commit(): void {
            }

            public function rollBack(): void {
            }

            public function inTransaction(): bool {
                return false;
            }

            public function insertIgnoreConflict(string $table, array $values): int {
                return 1;
            }
        };
    }

    // ─── #4 / #32: campaign_id must name the file the loader opens ───────────────

    public function testShippedCampaignIdsAreUniqueAndEqualTheFileName(): void {
        $ids = [];
        foreach ($this->makeService()->listCampaigns() as $campaign) {
            $ids[] = $campaign['campaign_id'];
        }
        $this->assertNotEmpty($ids);
        $this->assertSame(count($ids), count(array_unique($ids)), 'duplicate campaign_id in data/campaigns');
        foreach (glob(dirname(__DIR__, 3) . '/data/campaigns/*.json') ?: [] as $file) {
            if (basename($file) === 'campaign-schema.json') {
                continue;
            }
            $data = json_decode((string)file_get_contents($file), true);
            $this->assertSame(basename($file, '.json'), $data['campaign_id'] ?? null, basename($file));
        }
        // listCampaigns() drops a file that fails validation without a word: the graph Phishing
        // Friday did, over the simulator type 'portscanner', so the featured campaign never showed.
        // testEveryShippedCampaignIsListed() guards all files against that.
        $this->assertContains('phishing_friday', $ids);
        // The featured graph campaign starts as a graph campaign
        $this->assertTrue((new CampaignGraphService(
            $this->createMock(CampaignStateMapper::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(DauBotService::class)
        ))->isGraphCampaign($this->makeService()->loadCampaign('phishing_friday')));
    }

    /**
     * Every shipped campaign file must survive listCampaigns(): a file that fails validation is
     * only logged and never reaches a learner. The featured zero_day_rechenzentrum was dropped
     * this way over the condition 'requires_not_flag', which the schema did not know.
     */
    public function testEveryShippedCampaignIsListed(): void {
        $warnings = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(
            static function (string $message, array $context = []) use (&$warnings): void {
                $warnings[] = ($context['file'] ?? '?') . ': ' . ($context['err'] ?? $message);
            }
        );
        $listed = array_column($this->makeService(null, null, $logger)->listCampaigns(), 'campaign_id');

        $shipped = [];
        foreach (glob(dirname(__DIR__, 3) . '/data/campaigns/*.json') ?: [] as $file) {
            if (basename($file) !== 'campaign-schema.json') {
                $shipped[] = basename($file, '.json');
            }
        }
        $this->assertNotEmpty($shipped);
        $this->assertSame(
            [],
            array_values(array_diff($shipped, $listed)),
            "shipped campaigns that listCampaigns() drops:\n" . implode("\n", $warnings)
        );
        $this->assertCount(count($shipped), $listed);
        $this->assertContains('zero_day_rechenzentrum', $listed);
    }

    /**
     * #4: the course admin list shows only titles; two campaigns with one title cannot be told apart.
     */
    public function testShippedCampaignTitlesAreUnique(): void {
        $titles = array_column($this->makeService()->listCampaigns(), 'title', 'campaign_id');
        $counts = array_count_values($titles);
        $duplicates = array_filter($titles, static fn(string $title): bool => $counts[$title] > 1);
        $this->assertSame([], $duplicates, 'campaigns sharing a title');
    }

    public function testRequiresNotFlagClosesTheEdgeOnceTheFlagIsSet(): void {
        $graph = new CampaignGraphService(
            $this->createMock(CampaignStateMapper::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(DauBotService::class)
        );
        $conditions = ['requires_not_flag' => 'waf_configured'];
        $this->assertTrue($graph->evaluateConditions($conditions, ['flags' => [], 'items' => [], 'reputation' => []]));
        $this->assertTrue($graph->evaluateConditions($conditions, ['flags' => ['waf_configured' => false], 'items' => [], 'reputation' => []]));
        $this->assertFalse($graph->evaluateConditions($conditions, ['flags' => ['waf_configured' => true], 'items' => [], 'reputation' => []]));
    }

    public function testInternalGraphTestCampaignIsNotShipped(): void {
        $ids = array_column($this->makeService()->listCampaigns(), 'campaign_id');
        $this->assertNotContains('test_graph_campaign', $ids);
    }

    public function testListCampaignsSkipsAFileWhoseIdDiffersFromItsName(): void {
        $source = dirname(__DIR__, 3) . '/data/campaigns';
        $this->tmpDir = sys_get_temp_dir() . '/learning-campaigns-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir);
        copy($source . '/campaign-schema.json', $this->tmpDir . '/campaign-schema.json');
        copy($source . '/ghostline_quest.json', $this->tmpDir . '/ghostline_quest.json');
        // Same content under another name: it would be listed, but every start would open
        // ghostline_quest.json
        copy($source . '/ghostline_quest.json', $this->tmpDir . '/ghostline_quest_copy.json');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')
            ->with($this->stringContains('does not match the file name'));
        $service = $this->makeService(null, null, $logger);
        $dir = new \ReflectionProperty($service, 'campaignDir');
        $dir->setAccessible(true);
        $dir->setValue($service, $this->tmpDir);

        $this->assertSame(['ghostline_quest'], array_column($service->listCampaigns(), 'campaign_id'));
    }

    // ─── #82: Oracle knows neither RANDOM() nor RAND() ───────────────────────────

    public function testRandomFunctionPerDatabase(): void {
        $this->assertSame('RAND()', $this->callPrivate($this->makeService($this->countingDb(IDBConnection::PLATFORM_MYSQL)), 'randomOrderFunction'));
        $this->assertSame('DBMS_RANDOM.VALUE', $this->callPrivate($this->makeService($this->countingDb(IDBConnection::PLATFORM_ORACLE)), 'randomOrderFunction'));
        $this->assertSame('RANDOM()', $this->callPrivate($this->makeService($this->countingDb(IDBConnection::PLATFORM_POSTGRES)), 'randomOrderFunction'));
        $this->assertSame('RANDOM()', $this->callPrivate($this->makeService($this->countingDb(IDBConnection::PLATFORM_SQLITE)), 'randomOrderFunction'));
    }

    // ─── #209: the readable pools are looked up once per user and request ────────

    public function testASceneLooksUpTheReadablePoolsOnceForAllSkillChoices(): void {
        $db = $this->countingDb();
        $service = $this->makeService($db);
        $scene = [
            'id' => 's1',
            'title' => 'S',
            'narrative' => 'n',
            'choices' => [
                ['id' => 'c1', 'text' => 'A', 'skill_check' => ['pool_filter' => 'security', 'question_count' => 2]],
                ['id' => 'c2', 'text' => 'B', 'skill_check' => ['pool_filter' => 'network', 'question_count' => 2]],
                ['id' => 'c3', 'text' => 'C', 'skill_check' => ['pool_filter' => 'linux', 'question_count' => 2]],
            ],
        ];
        $campaign = ['campaign_id' => 'x', 'title' => 'X', 'scenes' => [$scene]];

        // Without pools the draw stops after the lookup, so every builder is a lookup query
        $this->callPrivate($service, 'readablePoolIds', ['alice']);
        $perLookup = $db->builders;
        $this->assertGreaterThan(0, $perLookup);

        $db->builders = 0;
        $this->callPrivate($service, 'buildSceneResponse', [$scene, $campaign, 'security', 'alice']);
        $this->assertSame($perLookup, $db->builders, 'three skill choices looked the pools up three times');

        // The remembered list lives only while one scene is built: the next one asks again
        $db->builders = 0;
        $this->callPrivate($service, 'buildSceneResponse', [$scene, $campaign, 'security', 'alice']);
        $this->assertSame($perLookup, $db->builders);
        $db->builders = 0;
        $this->callPrivate($service, 'readablePoolIds', ['alice']);
        $this->assertSame($perLookup, $db->builders, 'outside a scene build nothing is cached');
    }

    // ─── #88: the progress list carries the graph campaigns ──────────────────────

    public function testListUserProgressIncludesGraphStates(): void {
        $graph = $this->createMock(CampaignGraphService::class);
        $graph->method('listUserStates')->with('alice')->willReturn([
            ['campaign_id' => 'ghostline_quest', 'status' => 'completed', 'completed_before' => true, 'act_number' => 3, 'updated_at' => 100],
        ]);
        $progress = $this->createMock(StoryProgressMapper::class);
        $progress->method('findAllByUser')->willReturn([]);

        $rows = $this->makeService(null, $graph, null, $progress)->listUserProgress('alice');

        $this->assertCount(1, $rows);
        $this->assertSame('ghostline_quest', $rows[0]['campaign_id']);
        $this->assertSame('completed', $rows[0]['status']);
        $this->assertTrue($rows[0]['is_graph']);
        $this->assertTrue($rows[0]['completed_before']);
        $this->assertSame('Ghostlines Schatten', $rows[0]['campaign_title']);
    }

    public function testReachingAnEndingNodeCompletesTheGraphState(): void {
        $state = new CampaignState();
        $state->setUserId('alice');
        $state->setCampaignId('g');
        $state->setGraphPosition('n1');
        $state->setStateBagFromArray(['flags' => [], 'items' => [], 'reputation' => []]);
        $state->setActNumber(1);
        $state->setStatus('in_progress');
        $state->setCharacterClass('security');
        $state->setScore(0);

        $mapper = $this->createMock(CampaignStateMapper::class);
        $mapper->method('findByUserAndCampaign')->willReturn($state);
        $mapper->method('findAllByUser')->willReturn([$state]);
        $updated = [];
        $mapper->method('update')->willReturnCallback(function (CampaignState $s) use (&$updated) {
            $updated[] = $s->getStatus();
            return $s;
        });

        $service = new CampaignGraphService(
            $mapper,
            $this->createMock(LoggerInterface::class),
            $this->createMock(DauBotService::class)
        );
        $graph = [
            'nodes' => [
                ['id' => 'n1', 'type' => 'dialog', 'act' => 1, 'start' => true],
                ['id' => 'n2', 'type' => 'dialog', 'act' => 1],
                ['id' => 'end', 'type' => 'ending', 'act' => 1, 'is_ending' => true],
            ],
            'edges' => [
                ['id' => 'e1', 'from' => 'n1', 'to' => 'n2'],
                ['id' => 'e2', 'from' => 'n2', 'to' => 'end'],
            ],
        ];

        $service->traverseEdge('alice', 'g', 'e1', $graph, []);
        $this->assertSame('in_progress', $state->getStatus(), 'a middle node does not finish the campaign');
        $service->traverseEdge('alice', 'g', 'e2', $graph, []);
        $this->assertSame('completed', $state->getStatus());
        $this->assertSame(['in_progress', 'completed'], $updated);

        $this->assertSame(
            [['campaign_id' => 'g', 'status' => 'completed', 'completed_before' => true, 'act_number' => 1, 'updated_at' => (int)$state->getUpdatedAt()]],
            $service->listUserStates('alice')
        );
    }

    // ─── Tester finding 210: resuming and restarting a graph campaign ────────────

    private const TIMED_GRAPH = [
        'nodes' => [
            ['id' => 'n1', 'type' => 'story', 'act' => 1, 'start' => true, 'timer_seconds' => 120],
            ['id' => 'n2', 'type' => 'story', 'act' => 1],
        ],
        'edges' => [['id' => 'e1', 'from' => 'n1', 'to' => 'n2']],
    ];

    /** @param array<string, mixed> $bag */
    private function graphState(string $status, array $bag = []): CampaignState {
        $state = new CampaignState();
        $state->setUserId('alice');
        $state->setCampaignId('g');
        $state->setGraphPosition('n1');
        $state->setStateBagFromArray($bag + ['flags' => [], 'items' => [], 'reputation' => []]);
        $state->setActNumber(1);
        $state->setStatus($status);
        $state->setCharacterClass('security');
        $state->setScore(0);
        return $state;
    }

    private function graphService(?CampaignState &$state): CampaignGraphService {
        $mapper = $this->createMock(CampaignStateMapper::class);
        $mapper->method('findByUserAndCampaign')->willReturnCallback(static function () use (&$state) {
            return $state;
        });
        $mapper->method('findAllByUser')->willReturnCallback(static function () use (&$state) {
            return $state === null ? [] : [$state];
        });
        $mapper->method('delete')->willReturnCallback(static function (CampaignState $s) use (&$state) {
            $state = null;
            return $s;
        });
        $store = static function (CampaignState $s) use (&$state) {
            $state = $s;
            return $s;
        };
        $mapper->method('insert')->willReturnCallback($store);
        $mapper->method('update')->willReturnCallback($store);
        return new CampaignGraphService(
            $mapper,
            $this->createMock(LoggerInterface::class),
            $this->createMock(DauBotService::class)
        );
    }

    /** @return array<string, mixed> */
    private function timerBag(int $deadlineAt, bool $renewed = false): array {
        $timer = ['started_at' => $deadlineAt - 120, 'duration_seconds' => 120, 'deadline_at' => $deadlineAt];
        return ['timers' => ['n1' => $renewed ? $timer + ['renewed' => true] : $timer]];
    }

    public function testAFinishedCampaignStaysKnownAsFinishedWhilePlayedAgain(): void {
        $state = $this->graphState('completed');
        $service = $this->graphService($state);

        $service->initGraphSession('alice', 'g', 'security', self::TIMED_GRAPH);
        $row = $service->listUserStates('alice')[0];
        $this->assertSame('in_progress', $row['status']);
        $this->assertTrue($row['completed_before']);

        $service->initGraphSession('alice', 'g', 'security', self::TIMED_GRAPH);
        $this->assertTrue($service->listUserStates('alice')[0]['completed_before'], 'a second restart keeps it');
    }

    public function testACampaignNeverFinishedIsNotMarkedAsFinishedByARestart(): void {
        $state = $this->graphState('in_progress');
        $service = $this->graphService($state);
        $service->initGraphSession('alice', 'g', 'security', self::TIMED_GRAPH);
        $this->assertFalse($service->listUserStates('alice')[0]['completed_before']);
    }

    public function testAStartThatIsRefusedKeepsTheSavedState(): void {
        $saved = $this->graphState('in_progress');
        $state = $saved;
        $graph = self::TIMED_GRAPH;
        $graph['nodes'][0]['role_filter'] = ['architect'];
        try {
            $this->graphService($state)->initGraphSession('alice', 'g', 'security', $graph);
            $this->fail('the start node is closed to this class');
        } catch (\RuntimeException $e) {
            $this->assertSame($saved, $state);
        }
    }

    public function testResumingAfterABreakRenewsAnExpiredLimitOnce(): void {
        $state = $this->graphState('in_progress', $this->timerBag(time() - 3600));
        $service = $this->graphService($state);

        $timer = $service->getGraphScene('alice', 'g', self::TIMED_GRAPH)['timer'];
        $this->assertFalse($timer['expired']);
        $this->assertGreaterThan(115, $timer['remaining_seconds']);

        $state = $this->graphState('in_progress', $this->timerBag(time() - 3600, true));
        $this->assertTrue($service->getGraphScene('alice', 'g', self::TIMED_GRAPH)['timer']['expired'], 'only once per node');
    }

    public function testAReloadGainsNoTime(): void {
        $deadline = time() + 40;
        $state = $this->graphState('in_progress', $this->timerBag($deadline));
        $service = $this->graphService($state);
        $this->assertSame($deadline, $service->getGraphScene('alice', 'g', self::TIMED_GRAPH)['timer']['deadline_at']);

        $state = $this->graphState('in_progress', $this->timerBag(time() - 5));
        $this->assertTrue($service->getGraphScene('alice', 'g', self::TIMED_GRAPH)['timer']['expired']);
    }

    public function testTheCoopPollDoesNotRenewTheLimit(): void {
        $state = $this->graphState('in_progress', $this->timerBag(time() - 3600));
        $service = $this->graphService($state);
        $this->assertTrue($service->getGraphScene('coop:ABCD', 'g', self::TIMED_GRAPH, false)['timer']['expired']);
    }
}
