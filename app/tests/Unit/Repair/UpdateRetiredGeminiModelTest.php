<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Repair;

use OCA\Learning\Repair\UpdateRetiredGeminiModel;
use OCA\Learning\Service\Llm\ConnectionStore;
use OCA\Learning\Service\Llm\LlmConnection;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class UpdateRetiredGeminiModelTest extends TestCase {
    /** @var array<string, string> */
    private array $values = [];
    /** @var list<string> */
    private array $writes = [];
    /** @var list<string> */
    private array $messages = [];

    private function step(): UpdateRetiredGeminiModel {
        $config = $this->createMock(IAppConfig::class);
        $config->method('getKeys')->with('learning')->willReturnCallback(fn (): array => array_keys($this->values));
        $config->method('getValueString')->willReturnCallback(function (string $app, string $key, string $default, bool $lazy): string {
            self::assertSame('learning', $app);
            self::assertTrue($key === 'ai_connection' || str_starts_with($key, 'ai_connection_saved_gemini'));
            self::assertTrue($lazy, 'Include lazily stored snapshots');
            return $this->values[$key] ?? $default;
        });
        $config->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value): bool {
            self::assertSame('learning', $app);
            $this->writes[] = $key;
            $this->values[$key] = $value;
            return true;
        });
        return new UpdateRetiredGeminiModel($config);
    }

    private function repairOutput(): IOutput {
        $output = $this->createMock(IOutput::class);
        $output->method('info')->willReturnCallback(function (string $message): void {
            $this->messages[] = $message;
        });
        return $output;
    }

    private static function snapshot(string $model = 'gemini-2.5-flash', string $provider = 'gemini'): string {
        return json_encode([
            'rev' => 7,
            'enabled' => false,
            'provider' => $provider,
            'preset' => '',
            'baseUrl' => 'https://generativelanguage.googleapis.com/v1beta',
            'model' => $model,
            'processingLocal' => false,
            'allowInternalNetwork' => false,
            'openRouterRouting' => null,
            'adminAck' => ['note' => 'PRIVATE-ACK-MARKER'],
            'extension' => (object)['empty' => new \stdClass(), 'list' => []],
        ], JSON_THROW_ON_ERROR);
    }

    /** @return iterable<string, array{string, string}> */
    public static function retiredSnapshots(): iterable {
        foreach (['gemini-2.5-flash', 'gemini-2.0-flash', 'gemini-1.5-flash', 'gemini-1.5-pro'] as $model) {
            foreach (['ai_connection', 'ai_connection_saved_gemini_', 'ai_connection_saved_gemini_custom'] as $key) {
                yield "$model/$key" => [$model, $key];
            }
        }
    }

    #[DataProvider('retiredSnapshots')]
    public function testReplacesOnlyTheModelAndKeepsBothFingerprints(string $model, string $key): void {
        $raw = self::snapshot($model);
        $before = LlmConnection::fromArray(json_decode($raw, true, 512, JSON_THROW_ON_ERROR));
        $this->values[$key] = $raw;

        $this->step()->run($this->repairOutput());

        self::assertSame([$key], $this->writes);
        $expected = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        $expected->model = 'gemini-3.8-flash';
        self::assertEquals($expected, json_decode($this->values[$key], false, 512, JSON_THROW_ON_ERROR));
        $after = LlmConnection::fromArray(json_decode($this->values[$key], true, 512, JSON_THROW_ON_ERROR));
        self::assertSame($before->recipientFingerprint(), $after->recipientFingerprint());
        self::assertSame($before->connectionFingerprint(), $after->connectionFingerprint());
        self::assertSame(["ai_model_retired: from=$model to=gemini-3.8-flash key=$key"], $this->messages);
    }

    public function testUpdatesAllMatchingSnapshotsAndIsIdempotent(): void {
        foreach (['ai_connection', 'ai_connection_saved_gemini_', 'ai_connection_saved_gemini_custom'] as $key) {
            $this->values[$key] = self::snapshot();
        }
        $step = $this->step();
        $output = $this->repairOutput();
        $step->run($output);
        self::assertSame(array_keys($this->values), $this->writes);
        $afterFirstRun = $this->values;
        $step->run($output);
        self::assertSame($afterFirstRun, $this->values);
        self::assertCount(3, $this->writes);
        self::assertCount(3, $this->messages);
    }

    /** @return iterable<string, array{string}> */
    public static function untouchedSnapshots(): iterable {
        yield 'admin model' => [self::snapshot('gemini-3.9-flash')];
        yield 'previous default' => [self::snapshot('gemini-3.5-flash-lite')];
        yield 'replacement' => [self::snapshot('gemini-3.8-flash')];
        yield 'ollama retired model' => [self::snapshot('gemini-2.5-flash', 'ollama')];
        yield 'ollama custom model' => [self::snapshot('llama3', 'ollama')];
        yield 'other provider' => [self::snapshot('gemini-2.5-flash', 'openai_compatible')];
        yield 'missing provider' => ['{"model":"gemini-2.5-flash"}'];
        yield 'missing model' => ['{"provider":"gemini"}'];
        yield 'invalid model type' => ['{"provider":"gemini","model":["gemini-2.5-flash"]}'];
        yield 'empty' => [''];
        yield 'broken JSON' => ['{"provider":"gemini",'];
        yield 'null' => ['null'];
        yield 'scalar' => ['42'];
        yield 'list' => ['["gemini","gemini-2.5-flash"]'];
    }

    #[DataProvider('untouchedSnapshots')]
    public function testLeavesOtherAndUnreadableSnapshotsUnchanged(string $raw): void {
        $this->values = ['ai_connection' => $raw, 'ai_connection_saved_gemini_' => $raw];
        $before = $this->values;
        $this->step()->run($this->repairOutput());
        self::assertSame($before, $this->values);
        self::assertSame([], $this->writes);
        self::assertSame([], $this->messages);
    }

    public function testDoesNotReadOrWriteOtherConfigKeys(): void {
        $this->values = [
            'ai_connection_saved_ollama_' => self::snapshot(),
            'ai_connection_saved_openai_compatible_custom' => self::snapshot(),
            'unrelated' => self::snapshot(),
        ];
        $before = $this->values;
        $this->step()->run($this->repairOutput());
        self::assertSame($before, $this->values);
        self::assertSame([], $this->writes);
        self::assertSame([], $this->messages);
    }

    public function testMissingSnapshotsAreNotCreated(): void {
        $this->step()->run($this->repairOutput());
        self::assertSame([], $this->values);
        self::assertSame([], $this->writes);
        self::assertSame([], $this->messages);
    }

    public function testRepairReplacementMatchesTheRuntimeDefault(): void {
        self::assertSame('gemini-3.8-flash', ConnectionStore::GEMINI_MODEL);
        self::assertSame(ConnectionStore::GEMINI_MODEL, UpdateRetiredGeminiModel::REPLACEMENT);
    }

    public function testTheDefaultItWritesIsNeverItselfRetired(): void {
        self::assertNotContains(ConnectionStore::GEMINI_MODEL, UpdateRetiredGeminiModel::RETIRED);
    }

    public function testRegisteredForUpgradesOnly(): void {
        $xml = simplexml_load_file(dirname(__DIR__, 3) . '/appinfo/info.xml');
        self::assertNotFalse($xml);
        self::assertContains(UpdateRetiredGeminiModel::class,
            array_map('strval', $xml->xpath('/info/repair-steps/post-migration/step') ?: []));
        self::assertNotContains(UpdateRetiredGeminiModel::class,
            array_map('strval', $xml->xpath('/info/repair-steps/install/step') ?: []));
    }
}
