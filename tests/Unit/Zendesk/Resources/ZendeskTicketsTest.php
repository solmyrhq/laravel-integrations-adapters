<?php

declare(strict_types=1);

namespace Integrations\Adapters\Tests\Unit\Zendesk\Resources;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Integrations\Adapters\Tests\Support\FakesZendesk;
use Integrations\Adapters\Tests\TestCase;
use Integrations\Adapters\Zendesk\Data\ZendeskTicketData;
use Integrations\Adapters\Zendesk\Data\ZendeskUserData;
use Integrations\Adapters\Zendesk\ZendeskClient;
use Integrations\Exceptions\SchemaDriftException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\RequestInterface;
use Spatie\LaravelData\Support\Creation\ValidationStrategy;
use Zendesk\API\Exceptions\ApiResponseException;

class ZendeskTicketsTest extends TestCase
{
    use FakesZendesk;

    /**
     * A fake Zendesk account. `tickets.json` leaves out archived tickets. `search.json` and `tickets/show_many.json`
     * return them.
     *
     * @param  list<int>  $ids
     * @param  list<int>  $archivedIds
     * @param  int|null  $newestInSearch  the ID that the search returns, or null for the highest one
     * @return callable(RequestInterface): PromiseInterface
     */
    private function zendeskWithTickets(array $ids, array $archivedIds = [], ?int $newestInSearch = null): callable
    {
        return function (RequestInterface $request) use ($ids, $archivedIds, $newestInSearch): PromiseInterface {
            parse_str($request->getUri()->getQuery(), $query);

            if ($request->getUri()->getPath() === '/api/v2/search.json') {
                $all = [...$ids, ...$archivedIds];
                rsort($all);
                $newest = array_slice($newestInSearch === null ? $all : [$newestInSearch], 0, (int) $query['per_page']);

                return Create::promiseFor($this->jsonResponse([
                    'results' => array_map(fn (int $id): array => array_merge($this->fakeTicket(), ['id' => $id]), $newest),
                ]));
            }

            $found = null;
            if ($request->getUri()->getPath() === '/api/v2/tickets.json') {
                $found = array_slice(array_reverse($ids), 0, (int) $query['page']['size']);
            }

            if ($request->getUri()->getPath() === '/api/v2/tickets/show_many.json') {
                $asked = array_map(intval(...), explode(',', $query['ids']));
                if (count($asked) <= 100) {
                    $found = array_values(array_intersect([...$ids, ...$archivedIds], $asked));
                    rsort($found);
                }
            }

            if ($found === null) {
                return Create::promiseFor($this->jsonResponse(['error' => 'Unexpected request'], 422));
            }

            return Create::promiseFor($this->jsonResponse([
                'tickets' => array_map(fn (int $id): array => array_merge($this->fakeTicket(), ['id' => $id]), $found),
                'users' => [],
            ]));
        };
    }

    /**
     * @param  callable(RequestInterface): PromiseInterface  $zendesk
     * @return list<int>
     */
    private function idsNewerThan(int $minId, callable $zendesk): array
    {
        $ids = [];
        (new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk($zendesk)))->tickets()
            ->newerThan($minId, function (ZendeskTicketData $ticket) use (&$ids): void {
                $ids[] = $ticket->id;
            });

        return $ids;
    }

    /**
     * The first and last ID of each batch that the client asked for.
     *
     * @return list<array{int, int}>
     */
    private function batches(): array
    {
        $batches = [];
        foreach ($this->sent as ['request' => $request]) {
            if (str_ends_with($request->getUri()->getPath(), '/show_many.json')) {
                parse_str($request->getUri()->getQuery(), $query);
                $ids = array_map(intval(...), explode(',', $query['ids']));
                $batches[] = [min($ids), max($ids)];
            }
        }

        return $batches;
    }

    public function test_get_ticket_returns_ticket_data(): void
    {
        $mockHandler = new MockHandler([
            $this->jsonResponse(['ticket' => $this->fakeTicket()]),
        ]);

        $integration = $this->createIntegrationModel();
        $sdk = $this->createMockSdk($mockHandler);
        $client = new ZendeskClient($integration, $sdk);

        $result = $client->tickets()->get(123);

        $this->assertInstanceOf(ZendeskTicketData::class, $result);
        $this->assertSame(123, $result->id);
        $this->assertSame('Test ticket', $result->subject);
    }

    public function test_since_hydrates_incremental_tickets_through_real_decode_path(): void
    {
        $mockHandler = new MockHandler([
            $this->jsonResponse([
                'tickets' => [
                    array_merge($this->fakeTicket(), ['id' => 1001, 'requester_id' => 456]),
                    array_merge($this->fakeTicket(), ['id' => 1002, 'requester_id' => 456]),
                ],
                'users' => [$this->fakeUser()],
                'next_page' => null,
                'end_of_stream' => true,
                'count' => 2,
            ]),
        ]);

        $integration = $this->createIntegrationModel();
        $sdk = $this->createMockSdk($mockHandler);
        $client = new ZendeskClient($integration, $sdk);

        /** @var list<array{ZendeskTicketData, ?ZendeskUserData}> $received */
        $received = [];
        $client->tickets()->since(
            new \DateTimeImmutable('2026-01-01T00:00:00Z'),
            function (ZendeskTicketData $ticket, ?ZendeskUserData $user) use (&$received): void {
                $received[] = [$ticket, $user];
            },
        );

        $this->assertCount(2, $received);
        $this->assertSame(1001, $received[0][0]->id);
        $this->assertSame(1002, $received[1][0]->id);
        $this->assertInstanceOf(ZendeskUserData::class, $received[0][1]);
        $this->assertSame(456, $received[0][1]->id);
    }

    public function test_since_hydrates_incremental_tickets_with_an_empty_subject(): void
    {
        $mockHandler = new MockHandler([
            $this->jsonResponse([
                'tickets' => [
                    array_merge($this->fakeTicket(), ['id' => 1001, 'subject' => '', 'raw_subject' => '']),
                ],
                'users' => [],
                'next_page' => null,
                'end_of_stream' => true,
                'count' => 1,
            ]),
        ]);

        $integration = $this->createIntegrationModel();
        $sdk = $this->createMockSdk($mockHandler);
        $client = new ZendeskClient($integration, $sdk);

        /** @var list<ZendeskTicketData> $received */
        $received = [];
        $client->tickets()->since(
            new \DateTimeImmutable('2026-01-01T00:00:00Z'),
            function (ZendeskTicketData $ticket) use (&$received): void {
                $received[] = $ticket;
            },
        );

        $this->assertCount(1, $received);
        $this->assertSame('', $received[0]->subject);
        $this->assertSame('', $received[0]->raw_subject);
    }

    #[TestWith(['subject', 'subject'])]
    #[TestWith(['raw_subject', 'raw subject'])]
    #[TestWith(['description', 'description'])]
    public function test_since_rejects_an_incremental_ticket_without_a_text(string $property, string $label): void
    {
        $ticket = $this->fakeTicket();
        unset($ticket[$property]);

        $mockHandler = new MockHandler([
            $this->jsonResponse([
                'tickets' => [$ticket],
                'users' => [],
                'next_page' => null,
                'end_of_stream' => true,
                'count' => 1,
            ]),
        ]);

        $integration = $this->createIntegrationModel();
        $sdk = $this->createMockSdk($mockHandler);
        $client = new ZendeskClient($integration, $sdk);

        $this->expectException(SchemaDriftException::class);
        $this->expectExceptionMessage("The tickets.0.{$label} field");

        $client->tickets()->since(new \DateTimeImmutable('2026-01-01T00:00:00Z'), function (): void {});
    }

    public function test_tickets_newer_than_passes_each_new_ticket_with_its_requester_if_known(): void
    {
        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
            $this->jsonResponse(['tickets' => [array_merge($this->fakeTicket(), ['id' => 1003, 'status' => 'unheard-of'])]]),
            $this->jsonResponse(['results' => [array_merge($this->fakeTicket(), ['id' => 1003, 'status' => 'unheard-of'])]]),
            $this->jsonResponse([
                'tickets' => [
                    array_merge($this->fakeTicket(), ['id' => 1003, 'requester_id' => 456]),
                    array_merge($this->fakeTicket(), ['id' => 1002, 'requester_id' => 999]),
                ],
                'users' => [$this->fakeUser()],
            ]),
            $this->jsonResponse(['tickets' => []]),
        ])));

        /** @var list<array{int, ?int}> $received */
        $received = [];
        $client->tickets()->newerThan(1001, function (ZendeskTicketData $ticket, ?ZendeskUserData $user) use (&$received): void {
            $received[] = [$ticket->id, $user?->id];
        });

        $this->assertSame([[1002, null], [1003, 456]], $received);

        $this->assertCount(4, $this->sent);
        parse_str($this->sent[0]['request']->getUri()->getQuery(), $newest);
        $this->assertSame(['sort' => '-id', 'page' => ['size' => '1'], 'support_type_scope' => 'all'], $newest);
        $this->assertSame('/api/v2/search.json', $this->sent[1]['request']->getUri()->getPath());
        parse_str($this->sent[1]['request']->getUri()->getQuery(), $search);
        $this->assertEquals(['query' => 'type:ticket', 'sort_by' => 'created_at', 'sort_order' => 'desc', 'per_page' => '1'], $search);
        parse_str($this->sent[2]['request']->getUri()->getQuery(), $batch);
        $this->assertSame(['ids' => implode(',', range(1002, 1101)), 'include' => 'users'], $batch);
    }

    public function test_tickets_newer_than_sends_three_requests_when_there_is_nothing_new(): void
    {
        $this->assertSame([], $this->idsNewerThan(1003, $this->zendeskWithTickets([1002, 1003])));
        $this->assertCount(3, $this->sent);
        $this->assertSame([[1004, 1103]], $this->batches());
    }

    public function test_tickets_newer_than_accepts_an_account_with_no_tickets(): void
    {
        $this->assertSame([], $this->idsNewerThan(0, $this->zendeskWithTickets([])));
        $this->assertSame([[1, 100]], $this->batches());
    }

    public function test_tickets_newer_than_starts_at_the_first_ticket_for_a_negative_id(): void
    {
        $this->assertSame([1, 2], $this->idsNewerThan(-500, $this->zendeskWithTickets([1, 2])));
        $this->assertSame([[1, 100], [101, 200]], $this->batches());
    }

    public function test_tickets_newer_than_reads_past_a_gap_of_deleted_tickets(): void
    {
        $this->assertSame([101, 450], $this->idsNewerThan(100, $this->zendeskWithTickets([100, 101, 450])));
        $this->assertSame([[101, 200], [201, 300], [301, 400], [401, 500], [501, 600]], $this->batches());
    }

    public function test_tickets_newer_than_finds_archived_tickets_that_are_newer_than_the_newest_listed_one(): void
    {
        $this->assertSame([101, 150, 250], $this->idsNewerThan(100, $this->zendeskWithTickets([100, 101], archivedIds: [150, 250])));
        $this->assertSame([[101, 200], [201, 300], [301, 400]], $this->batches());
    }

    public function test_tickets_newer_than_finds_an_archived_ticket_after_a_gap_above_the_newest_listed_one(): void
    {
        $this->assertSame([101, 350], $this->idsNewerThan(100, $this->zendeskWithTickets([101], archivedIds: [350])));
        $this->assertSame([[101, 200], [201, 300], [301, 400], [401, 500]], $this->batches());
    }

    public function test_tickets_newer_than_reads_an_account_that_has_only_archived_tickets(): void
    {
        $this->assertSame([250], $this->idsNewerThan(0, $this->zendeskWithTickets([], archivedIds: [250])));
        $this->assertSame([[1, 100], [101, 200], [201, 300], [301, 400]], $this->batches());
    }

    public function test_tickets_newer_than_finds_a_listed_ticket_that_the_search_has_not_indexed_yet(): void
    {
        $this->assertSame([101, 350], $this->idsNewerThan(100, $this->zendeskWithTickets([101, 350], newestInSearch: 101)));
    }

    public function test_tickets_newer_than_can_continue_from_the_highest_id_after_a_failure(): void
    {
        $account = $this->zendeskWithTickets([1, 100, 101, 200, 250]);
        $requests = 0;
        $failsOnSecondBatch = function (RequestInterface $request) use ($account, &$requests): PromiseInterface {
            $requests++;
            if ($requests === 4) {
                return Create::promiseFor($this->jsonResponse(['error' => 'Forbidden'], 403));
            }

            return $account($request);
        };

        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk($failsOnSecondBatch));
        $ids = [];
        $collect = function (ZendeskTicketData $ticket) use (&$ids): void {
            $ids[] = $ticket->id;
        };

        try {
            $client->tickets()->newerThan(0, $collect);
            $this->fail('The second batch did not fail.');
        } catch (ApiResponseException) {
            $this->assertSame([1, 100], $ids);
        }

        $client->tickets()->newerThan(max($ids), $collect);

        $this->assertSame([1, 100, 101, 200, 250], $ids);
    }

    public function test_tickets_newer_than_stops_when_every_response_has_the_same_ticket(): void
    {
        $ticket = array_merge($this->fakeTicket(), ['id' => 5]);
        $sameTicket = fn (): PromiseInterface => Create::promiseFor($this->jsonResponse(['tickets' => [$ticket], 'results' => [$ticket]]));

        $this->assertSame([5], $this->idsNewerThan(0, $sameTicket));
        $this->assertSame([[1, 100], [101, 200]], $this->batches());
    }

    public function test_reading_tickets_accepts_an_empty_description(): void
    {
        config(['app.debug' => true]);

        $ticket = array_merge($this->fakeTicket(), ['description' => '']);
        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
            $this->jsonResponse(['ticket' => $ticket]),
            $this->jsonResponse(['tickets' => [$ticket], 'users' => [], 'next_page' => null, 'count' => 1]),
            $this->jsonResponse(['tickets' => [$ticket]]),
            $this->jsonResponse(['results' => [$ticket]]),
            $this->jsonResponse(['tickets' => [$ticket], 'users' => []]),
            $this->jsonResponse(['tickets' => []]),
        ])));

        $descriptions = [$client->tickets()->get(123)?->description];
        $collect = function (ZendeskTicketData $ticket) use (&$descriptions): void {
            $descriptions[] = $ticket->description;
        };
        $client->tickets()->since(new \DateTimeImmutable('2026-01-01T00:00:00Z'), $collect);
        $client->tickets()->newerThan(122, $collect);

        $this->assertSame(['', '', ''], $descriptions);
    }

    public function test_a_ticket_without_an_encoded_id_can_be_rebuilt_from_its_array(): void
    {
        $ticket = ZendeskTicketData::from($this->fakeTicket())->toArray();

        $this->assertSame('', $ticket['encoded_id']);
        $this->assertSame($ticket, ZendeskTicketData::from($ticket)->toArray());
    }

    #[DataProvider('nullableTicketProperties')]
    public function test_reading_tickets_accepts_a_null_and_keeps_the_rest_of_the_page(string $property): void
    {
        config(['app.debug' => true]);

        $withNull = array_merge($this->fakeTicket(), ['id' => 101, 'requester_id' => 456, $property => null]);
        $other = array_merge($this->fakeTicket(), ['id' => 102, 'requester_id' => 456]);
        $page = ['tickets' => [$withNull, $other], 'users' => [$this->fakeUser()]];

        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
            $this->jsonResponse(['ticket' => $withNull]),
            $this->jsonResponse([...$page, 'next_page' => null, 'count' => 2]),
            $this->jsonResponse(['tickets' => [$other]]),
            $this->jsonResponse(['results' => [$other]]),
            $this->jsonResponse($page),
            $this->jsonResponse(['tickets' => []]),
        ])));

        $ticket = $client->tickets()->get(101);
        $this->assertInstanceOf(ZendeskTicketData::class, $ticket);
        $this->assertNull($ticket->{$property});

        $received = [];
        $collect = function (ZendeskTicketData $ticket, ?ZendeskUserData $requester) use (&$received, $property): void {
            $received[] = [$ticket->id, $ticket->{$property}, $requester?->id];
        };
        $client->tickets()->since(new \DateTimeImmutable('2026-01-01T00:00:00Z'), $collect);
        $client->tickets()->newerThan(100, $collect);

        $requesterOfNull = $property === 'requester_id' ? null : 456;
        $expected = [[101, null, $requesterOfNull], [102, $other[$property], 456]];
        $this->assertSame([...$expected, ...$expected], $received);
    }

    /**
     * Null as an array offset is deprecated in PHP 8.5. This test sets its own error handler because Laravel's handler
     * keeps deprecations out of the test results.
     */
    public function test_reading_a_ticket_without_a_requester_causes_no_deprecation(): void
    {
        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
            $this->jsonResponse(['tickets' => [array_merge($this->fakeTicket(), ['requester_id' => null])], 'users' => [$this->fakeUser()], 'next_page' => null]),
        ])));

        $deprecations = [];
        set_error_handler(function (int $level, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, E_DEPRECATED);

        try {
            $client->tickets()->since(new \DateTimeImmutable('2026-01-01T00:00:00Z'), function (): void {});
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $deprecations);
    }

    #[DataProvider('nullableTicketProperties')]
    public function test_reading_tickets_refuses_a_ticket_without_a_nullable_property(string $property): void
    {
        $ticket = $this->fakeTicket();
        unset($ticket[$property]);

        foreach ([ValidationStrategy::Always, ValidationStrategy::OnlyRequests] as $strategy) {
            config(['data.validation_strategy' => $strategy->value]);

            $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
                $this->jsonResponse(['tickets' => [$ticket], 'users' => [], 'next_page' => null, 'count' => 1]),
            ])));

            $this->assertThrows(
                fn () => $client->tickets()->since(new \DateTimeImmutable('2026-01-01T00:00:00Z'), function (): void {}),
                fn (SchemaDriftException $e): bool => str_contains(str_replace('_', ' ', $e->getMessage()), str_replace('_', ' ', $property)),
            );
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nullableTicketProperties(): array
    {
        return [
            'group' => ['group_id'],
            'custom status' => ['custom_status_id'],
            'requester' => ['requester_id'],
            'submitter' => ['submitter_id'],
            'subject' => ['subject'],
            'raw subject' => ['raw_subject'],
        ];
    }

    public function test_since_passes_null_for_a_requester_that_zendesk_did_not_sideload(): void
    {
        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
            $this->jsonResponse([
                'tickets' => [array_merge($this->fakeTicket(), ['requester_id' => 999])],
                'users' => [$this->fakeUser()],
                'next_page' => null,
                'count' => 1,
            ]),
        ])));

        $received = [];
        $client->tickets()->since(
            new \DateTimeImmutable('2026-01-01T00:00:00Z'),
            function (ZendeskTicketData $ticket, ?ZendeskUserData $user) use (&$received): void {
                $received[] = $user;
            },
        );

        $this->assertSame([null], $received);
    }

    public function test_closing_and_reopening_a_ticket_return_ticket_data(): void
    {
        config(['app.debug' => true]);

        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
            $this->jsonResponse(['ticket' => array_merge($this->fakeTicket(), ['status' => 'solved'])]),
            $this->jsonResponse(['ticket' => $this->fakeTicket()]),
        ])));

        $this->assertSame('solved', $client->tickets()->close(123)?->status->value);
        $this->assertSame('open', $client->tickets()->reopen(123)?->status->value);
    }
}
