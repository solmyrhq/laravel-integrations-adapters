<?php

declare(strict_types=1);

namespace Integrations\Adapters\Zendesk\Data;

use Illuminate\Support\Collection;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * Reads only the IDs, so that an invalid value in one ticket does not make the
 * whole search fail.
 */
class ZendeskTicketIdSearchResponse extends Data
{
    /**
     * @param  Collection<int, ZendeskTicketIdData>  $results
     */
    public function __construct(
        #[DataCollectionOf(ZendeskTicketIdData::class)]
        public readonly Collection $results,
    ) {}
}
