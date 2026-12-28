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
     * @param  list<string>  $usedCursors  including the cursor that this page was requested with
     */
    public function nextCursor(array $usedCursors): ?string
    {
        if (! $this->has_more) {
            return null;
        }

        if ($this->after_cursor === null || trim($this->after_cursor) === '') {
            throw new RuntimeException('Zendesk has more results but gave no cursor for them, so these are incomplete.');
        }

        if (in_array($this->after_cursor, $usedCursors, true)) {
            throw new RuntimeException('Zendesk has more results but repeated a cursor, so these are incomplete.');
        }

        return $this->after_cursor;
    }
}
