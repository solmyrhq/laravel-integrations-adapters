<?php

declare(strict_types=1);

namespace Integrations\Adapters\GitHub\Data;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\WithoutValidation;
use Spatie\LaravelData\Data;

class GitHubCommentData extends Data
{
    /**
     * @param  Collection<int, GitHubAttachmentData>  $attachments
     * @param  array<string, mixed>|null  $original
     */
    public function __construct(
        public readonly int $id,
        public readonly string $node_id,
        public readonly string $url,
        public readonly string $html_url,
        public readonly string $issue_url,
        #[WithoutValidation]
        public readonly string $body,
        public readonly GitHubUserData $user,
        public readonly Carbon $created_at,
        public readonly Carbon $updated_at,
        public readonly string $author_association = 'NONE',
        #[DataCollectionOf(GitHubAttachmentData::class)]
        public readonly Collection $attachments = new Collection,
        public readonly ?array $original = null,
    ) {}

    /**
     * @param  array<mixed>  $properties
     * @return array<mixed>
     */
    #[\Override]
    public static function prepareForPipeline(array $properties): array
    {
        $properties['original'] ??= $properties;

        $body = self::stringAt($properties, 'body') ?? '';
        $bodyHtml = self::stringAt($properties, 'body_html') ?? '';

        $properties['attachments'] = GitHubAttachmentData::extractFromContent($bodyHtml, $body)
            ->map(fn (GitHubAttachmentData $a) => $a->toArray())
            ->toArray();
        $properties['body'] = $body;

        return $properties;
    }

    /**
     * @param  array<mixed>  $properties
     */
    private static function stringAt(array $properties, string $key): ?string
    {
        $value = $properties[$key] ?? null;

        if (! is_string($value)) {
            return null;
        }

        return $value;
    }
}
