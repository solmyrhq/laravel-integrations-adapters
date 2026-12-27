<?php

declare(strict_types=1);

namespace Integrations\Adapters\Tests\Unit\Zendesk;

use Illuminate\Support\Collection;
use Integrations\Adapters\Zendesk\Data\ZendeskIncrementalTicketResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ZendeskIncrementalTicketResponseTest extends TestCase
{
    /**
     * @return array<string, array{?string, ?int}>
     */
    public static function nextPages(): array
    {
        return [
            'no next page' => [null, null],
            'start time' => ['https://acme.zendesk.com/api/v2/incremental/tickets.json?include=users&start_time=1767225600', 1767225600],
            'zero' => ['https://acme.zendesk.com/api/v2/incremental/tickets.json?start_time=0', 0],
            'no query string' => ['https://acme.zendesk.com/api/v2/incremental/tickets.json', null],
            'no start time' => ['https://acme.zendesk.com/api/v2/incremental/tickets.json?include=users', null],
            'empty start time' => ['https://acme.zendesk.com/api/v2/incremental/tickets.json?start_time=', null],
            'start time that is not a number' => ['https://acme.zendesk.com/api/v2/incremental/tickets.json?start_time=soon', null],
            'start time that is a list' => ['https://acme.zendesk.com/api/v2/incremental/tickets.json?start_time[]=1', null],
        ];
    }

    #[DataProvider('nextPages')]
    public function test_it_reads_the_next_start_time_from_the_next_page(?string $nextPage, ?int $timestamp): void
    {
        $response = new ZendeskIncrementalTicketResponse(new Collection, new Collection, $nextPage);

        $this->assertSame($timestamp, $response->nextTimestamp());
    }
}
