<?php

declare(strict_types=1);

namespace Integrations\Adapters\Zendesk\Data;

use Illuminate\Support\Collection;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

class ZendeskTicketIdListResponse extends Data
{
    /**
     * @param  Collection<int, ZendeskTicketIdData>  $tickets
     */
    public function __construct(
        #[DataCollectionOf(ZendeskTicketIdData::class)]
        public readonly Collection $tickets,
    ) {}
}
