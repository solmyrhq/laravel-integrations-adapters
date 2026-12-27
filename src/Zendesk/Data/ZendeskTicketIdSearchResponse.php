<?php

declare(strict_types=1);

namespace Integrations\Adapters\Zendesk\Data;

use Illuminate\Support\Collection;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * One page of a ticket search. Reads only the IDs, so that an invalid value in
 * one ticket does not make the whole page fail.
 */
class ZendeskTicketIdSearchResponse extends Data
{
    /**
     * @param  Collection<int, ZendeskTicketIdData>  $results
     */
    public function __construct(
        #[DataCollectionOf(ZendeskTicketIdData::class)]
        public readonly Collection $results,
        public readonly ZendeskPaginationMeta $meta,
    ) {}
}
