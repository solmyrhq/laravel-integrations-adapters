<?php

declare(strict_types=1);

namespace Integrations\Adapters\Zendesk\Data;

use RuntimeException;
use Spatie\LaravelData\Data;

class ZendeskPaginationMeta extends Data
{
    public function __construct(
        public readonly bool $has_more,
        public readonly ?string $after_cursor = null,
    ) {}

    /**
     * Returns the cursor for the next page, or null on the last page. Throws if
     * there is a next page but its cursor is missing, blank or the same as
     * `$currentCursor`.
     *
     * @param  string|null  $currentCursor  the cursor that this page was requested with, or null for the first page
     */
    public function nextCursor(?string $currentCursor): ?string
    {
        if (! $this->has_more) {
            return null;
        }

        if ($this->after_cursor === null || trim($this->after_cursor) === '') {
            throw new RuntimeException('Zendesk has more results but gave no cursor for them, so these are incomplete.');
        }

        if ($this->after_cursor === $currentCursor) {
            throw new RuntimeException('Zendesk has more results but gave the same cursor again, so these are incomplete.');
        }

        return $this->after_cursor;
    }
}
