<?php

declare(strict_types=1);

namespace Integrations\Adapters\Tests\Unit\GitHub;

use Integrations\Adapters\GitHub\Data\GitHubEventData;
use Integrations\Adapters\Tests\TestCase;

class GitHubEventDataTest extends TestCase
{
    private const string CREATED_AT = '2026-01-01T00:00:00Z';

    private const int CREATED_AT_TIMESTAMP = 1767225600;

    public function test_a_cross_reference_takes_its_identity_from_the_source_issue(): void
    {
        $prepared = GitHubEventData::prepareForPipeline([
            'event' => 'cross-referenced',
            'url' => 'https://api.github.com/events/1',
            'node_id' => 'EVENT',
            'created_at' => self::CREATED_AT,
            'source' => [
                'type' => 'issue',
                'issue' => [
                    'number' => 7,
                    'url' => 'https://api.github.com/repos/acme/widgets/issues/7',
                    'node_id' => 'ISSUE',
                ],
            ],
        ]);

        $this->assertSame('xref-7-'.self::CREATED_AT_TIMESTAMP, $prepared['id']);
        $this->assertSame('https://api.github.com/repos/acme/widgets/issues/7', $prepared['url']);
        $this->assertSame('ISSUE', $prepared['node_id']);
        $this->assertSame('issue', $prepared['source_type']);
        $this->assertSame(7, $prepared['source_number']);
    }

    public function test_a_cross_reference_falls_back_to_the_event_when_the_source_issue_is_incomplete(): void
    {
        $prepared = GitHubEventData::prepareForPipeline([
            'event' => 'cross-referenced',
            'url' => 'https://api.github.com/events/1',
            'node_id' => 'EVENT',
            'created_at' => self::CREATED_AT,
            'source' => ['type' => 1, 'issue' => ['number' => '7', 'url' => null]],
        ]);

        $this->assertSame('xref-0-'.self::CREATED_AT_TIMESTAMP, $prepared['id']);
        $this->assertSame('https://api.github.com/events/1', $prepared['url']);
        $this->assertSame('EVENT', $prepared['node_id']);
        $this->assertNull($prepared['source_type']);
        $this->assertSame(0, $prepared['source_number']);
    }

    public function test_a_cross_reference_without_a_source_issue_or_an_event_url_has_empty_fields(): void
    {
        $prepared = GitHubEventData::prepareForPipeline([
            'event' => 'cross-referenced',
            'created_at' => self::CREATED_AT,
            'source' => ['issue' => 'not an issue'],
        ]);

        $this->assertSame('xref-0-'.self::CREATED_AT_TIMESTAMP, $prepared['id']);
        $this->assertSame('', $prepared['url']);
        $this->assertSame('', $prepared['node_id']);
        $this->assertNull($prepared['source_type']);
        $this->assertSame(0, $prepared['source_number']);
    }

    public function test_an_event_with_an_integer_id_gets_it_as_a_string(): void
    {
        $prepared = GitHubEventData::prepareForPipeline(['event' => 'closed', 'id' => 5, 'created_at' => self::CREATED_AT]);

        $this->assertSame('5', $prepared['id']);
    }
}
