<?php

declare(strict_types=1);

namespace Integrations\Adapters\Zendesk\Data;

use Illuminate\Support\Collection;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

class ZendeskTicketListResponse extends Data
{
    /**
     * @param  Collection<int, ZendeskTicketData>  $tickets
     * @param  Collection<int, ZendeskUserData>  $users
     */
    public function __construct(
        #[DataCollectionOf(ZendeskTicketData::class)]
        public readonly Collection $tickets,
        #[DataCollectionOf(ZendeskUserData::class)]
        public readonly Collection $users = new Collection,
    ) {}
}
