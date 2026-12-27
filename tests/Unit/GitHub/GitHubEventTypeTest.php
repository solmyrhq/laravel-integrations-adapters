<?php

declare(strict_types=1);

namespace Integrations\Adapters\Tests\Unit\GitHub;

use Integrations\Adapters\GitHub\Enums\GitHubEventType;
use PHPUnit\Framework\TestCase;

class GitHubEventTypeTest extends TestCase
{
    public function test_an_issue_type_event_names_the_type(): void
    {
        $data = ['issue_type' => ['name' => 'Bug']];

        $this->assertSame('Added issue type: Bug', GitHubEventType::IssueTypeAdded->description($data));
        $this->assertSame('Removed issue type: Bug', GitHubEventType::IssueTypeRemoved->description($data));
    }

    public function test_an_issue_type_event_without_a_name_has_no_separator(): void
    {
        $this->assertSame('Added issue type', GitHubEventType::IssueTypeAdded->description());
        $this->assertSame('Removed issue type', GitHubEventType::IssueTypeRemoved->description(['issue_type' => ['name' => '']]));
    }
}
