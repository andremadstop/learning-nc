<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Service\PoolJsonFormat;
use PHPUnit\Framework\TestCase;

class PoolJsonFormatTagsTest extends TestCase {

    public function testNormalizeTagKeyValidCases(): void {
        $this->assertSame('2.4', PoolJsonFormat::normalizeTagKey('2.4'));
        $this->assertSame('2.4', PoolJsonFormat::normalizeTagKey(2.4));
        $this->assertSame('wi-fi', PoolJsonFormat::normalizeTagKey('Wi-Fi'));
        $this->assertSame('dns.record-type', PoolJsonFormat::normalizeTagKey('DNS.Record-Type'));
        $this->assertSame('2.4-network-security', PoolJsonFormat::normalizeTagKey('2.4 Network Security'));
        $this->assertSame('multi-word-concept', PoolJsonFormat::normalizeTagKey("multi   word \t concept"));
        $this->assertSame('a', PoolJsonFormat::normalizeTagKey('a'));
        $this->assertSame('0', PoolJsonFormat::normalizeTagKey('0'));

        $exact64 = 'a' . str_repeat('b', 63);
        $this->assertSame($exact64, PoolJsonFormat::normalizeTagKey($exact64));
    }

    public function testNormalizeTagKeyInvalidCases(): void {
        $this->assertNull(PoolJsonFormat::normalizeTagKey(''));
        $this->assertNull(PoolJsonFormat::normalizeTagKey('   '));
        $this->assertNull(PoolJsonFormat::normalizeTagKey(null));
        $this->assertNull(PoolJsonFormat::normalizeTagKey(['array']));
        $this->assertNull(PoolJsonFormat::normalizeTagKey('-starts-with-hyphen'));
        $this->assertNull(PoolJsonFormat::normalizeTagKey('.starts-with-dot'));
        $this->assertNull(PoolJsonFormat::normalizeTagKey('contains_underscore'));
        $this->assertNull(PoolJsonFormat::normalizeTagKey('contains@symbol'));
        $this->assertNull(PoolJsonFormat::normalizeTagKey('contains:colon'));
        $this->assertNull(PoolJsonFormat::normalizeTagKey('contains/slash'));

        $tooLong65 = 'a' . str_repeat('b', 64);
        $this->assertNull(PoolJsonFormat::normalizeTagKey($tooLong65));
    }

    public function testTagsFromTopLevelFields(): void {
        $item = [
            'text' => 'What is OSPF?',
            'objective' => '2.4',
            'concepts' => ['Routing Protocols', 'wi-fi', 'ospf'],
        ];

        $rejected = 0;
        $tags = PoolJsonFormat::tags($item, $rejected);

        $this->assertSame(0, $rejected);
        $this->assertSame([
            ['kind' => 'objective', 'tag_key' => '2.4'],
            ['kind' => 'concept', 'tag_key' => 'routing-protocols'],
            ['kind' => 'concept', 'tag_key' => 'wi-fi'],
            ['kind' => 'concept', 'tag_key' => 'ospf'],
        ], $tags);
    }

    public function testTagsFromEnrichedFields(): void {
        $item = [
            'text' => 'What is DHCP?',
            'enriched' => [
                'objective' => '1.3',
                'concepts' => ['dhcp', 'ip-addressing'],
            ],
        ];

        $rejected = 0;
        $tags = PoolJsonFormat::tags($item, $rejected);

        $this->assertSame(0, $rejected);
        $this->assertSame([
            ['kind' => 'objective', 'tag_key' => '1.3'],
            ['kind' => 'concept', 'tag_key' => 'dhcp'],
            ['kind' => 'concept', 'tag_key' => 'ip-addressing'],
        ], $tags);
    }

    public function testTopLevelObjectiveOverridesEnriched(): void {
        $item = [
            'text' => 'Question',
            'objective' => '3.1',
            'enriched' => [
                'objective' => '1.1',
                'concepts' => ['networking'],
            ],
        ];

        $tags = PoolJsonFormat::tags($item);
        $this->assertSame([
            ['kind' => 'objective', 'tag_key' => '3.1'],
            ['kind' => 'concept', 'tag_key' => 'networking'],
        ], $tags);
    }

    public function testInvalidTagsAreDiscardedAndCounted(): void {
        $item = [
            'text' => 'Question with bad tags',
            'objective' => 'invalid_objective!',
            'concepts' => ['valid-one', '-bad-start', 'good-two', 'bad_underscore'],
        ];

        $rejected = 0;
        $tags = PoolJsonFormat::tags($item, $rejected);

        // 1 invalid objective + 2 invalid concepts = 3 rejected
        $this->assertSame(3, $rejected);
        $this->assertSame([
            ['kind' => 'concept', 'tag_key' => 'valid-one'],
            ['kind' => 'concept', 'tag_key' => 'good-two'],
        ], $tags);
    }

    public function testMaxTwelveConceptsAndDeduplication(): void {
        $concepts = [
            'c01', 'c02', 'c03', 'c04', 'c05', 'c06',
            'c07', 'c08', 'c09', 'c10', 'c11', 'c12',
            'c13', 'c14', // excess
            'c01', // duplicate
        ];

        $item = [
            'text' => 'Question',
            'objective' => '1.1',
            'concepts' => $concepts,
        ];

        $rejected = 0;
        $tags = PoolJsonFormat::tags($item, $rejected);

        // c13, c14 exceed max 12 -> 2 rejected
        $this->assertSame(2, $rejected);

        $conceptTags = array_filter($tags, static fn ($t) => $t['kind'] === 'concept');
        $this->assertCount(12, $conceptTags);
        $this->assertSame('c12', end($conceptTags)['tag_key']);
    }

    public function testTagsFromPredefinedTagsList(): void {
        $item = [
            'text' => 'Question',
            'tags' => [
                ['kind' => 'objective', 'tag_key' => '2.4'],
                ['kind' => 'concept', 'tag_key' => 'firewall'],
            ],
        ];

        $tags = PoolJsonFormat::tags($item);
        $this->assertSame([
            ['kind' => 'objective', 'tag_key' => '2.4'],
            ['kind' => 'concept', 'tag_key' => 'firewall'],
        ], $tags);
    }
}
