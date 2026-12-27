<?php

declare(strict_types=1);

namespace Integrations\Adapters\Tests\Unit\GitHub;

use Integrations\Adapters\GitHub\Data\GitHubAttachmentData;
use Integrations\Adapters\Tests\TestCase;

class GitHubAttachmentDataTest extends TestCase
{
    public function test_it_prefers_the_canonical_source_of_a_proxied_image(): void
    {
        $attachments = GitHubAttachmentData::extractFromContent(
            '<img src="https://camo.example/abc" data-canonical-src="https://files.example/a.png" alt="Diagram">',
            '',
        );

        $this->assertCount(1, $attachments);
        $this->assertSame('https://files.example/a.png', $attachments[0]?->plain_url);
        $this->assertSame('Diagram', $attachments[0]->alt_text);
    }

    public function test_it_uses_the_source_when_there_is_no_canonical_source(): void
    {
        $attachments = GitHubAttachmentData::extractFromContent(
            '<img src="https://files.example/a.png"><img src="https://files.example/b.png" data-canonical-src="" alt="">',
            '',
        );

        $this->assertSame(
            ['https://files.example/a.png', 'https://files.example/b.png'],
            $attachments->pluck('plain_url')->all(),
        );
        $this->assertSame([null, null], $attachments->pluck('alt_text')->all());
    }

    public function test_it_skips_an_image_without_a_source(): void
    {
        $this->assertCount(0, GitHubAttachmentData::extractFromContent('<img alt="Nothing"><img src="">', ''));
    }
}
