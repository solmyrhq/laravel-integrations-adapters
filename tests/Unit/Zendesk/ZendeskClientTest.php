<?php

declare(strict_types=1);

namespace Integrations\Adapters\Tests\Unit\Zendesk;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Integrations\Adapters\Tests\TestCase;
use Integrations\Adapters\Zendesk\Data\ZendeskCommentData;
use Integrations\Adapters\Zendesk\Data\ZendeskTicketData;
use Integrations\Adapters\Zendesk\Data\ZendeskUserData;
use Integrations\Adapters\Zendesk\ZendeskClient;
use Integrations\Adapters\Zendesk\ZendeskProvider;
use Integrations\Exceptions\IdempotencyConflict;
use Integrations\Exceptions\SchemaDriftException;
use Integrations\Models\Integration;
use Integrations\Models\IntegrationRequest;
use Integrations\Testing\CreatesIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\RequestInterface;
use Spatie\LaravelData\Support\Creation\ValidationStrategy;
use Zendesk\API\Exceptions\ApiResponseException;
use Zendesk\API\HttpClient as ZendeskAPI;

class ZendeskClientTest extends TestCase
{
    use CreatesIntegration;

    /** @var list<array{request: RequestInterface}> */
    private array $sent = [];

    private function createIntegrationModel(): Integration
    {
        return $this->createIntegration(
            providerKey: 'zendesk',
            providerClass: ZendeskProvider::class,
            credentials: ['email' => 'test@acme.com', 'token' => 'fake-token'],
            metadata: ['subdomain' => 'acme'],
        );
    }

    /**
     * @param  callable(RequestInterface, array<string, mixed>): PromiseInterface  $handler
     */
    private function createMockSdk(callable $handler): ZendeskAPI
    {
        $handlerStack = HandlerStack::create($handler);
        $handlerStack->push(Middleware::history($this->sent));
        $sdk = new ZendeskAPI('acme');
        $sdk->setAuth('basic', ['username' => 'test@acme.com', 'token' => 'fake-token']);
        $sdk->guzzle = new GuzzleClient(['handler' => $handlerStack]);

        return $sdk;
    }

    /**
     * @return array<string, mixed>
     */
    private function fakeTicket(): array
    {
        return [
            'id' => 123,
            'url' => 'https://acme.zendesk.com/api/v2/tickets/123.json',
            'external_id' => null,
            'subject' => 'Test ticket',
            'raw_subject' => 'Test ticket',
            'description' => 'Test ticket description',
            'status' => 'open',
            'type' => null,
            'priority' => null,
            'custom_status_id' => 0,
            'requester_id' => 1,
            'submitter_id' => 1,
            'assignee_id' => null,
            'organization_id' => null,
            'group_id' => 1,
            'brand_id' => null,
            'forum_topic_id' => null,
            'problem_id' => null,
            'created_at' => '2026-01-01T00:00:00Z',
            'updated_at' => '2026-01-01T00:00:00Z',
            'due_at' => null,
            'generated_timestamp' => 1735689600,
            'via' => ['channel' => 'web', 'source' => []],
            'custom_fields' => [],
            'has_incidents' => false,
            'is_public' => true,
            'allow_channelback' => false,
            'allow_attachments' => true,
            'from_messaging_channel' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fakeUser(): array
    {
        return [
            'id' => 456,
            'url' => 'https://acme.zendesk.com/api/v2/users/456.json',
            'name' => 'Test User',
            'email' => 'user@test.com',
            'external_id' => null,
            'active' => true,
            'suspended' => false,
            'verified' => true,
            'role' => 'end-user',
            'role_type' => null,
            'custom_role_id' => null,
            'moderator' => false,
            'ticket_restriction' => 'requested',
            'only_private_comments' => false,
            'restricted_agent' => true,
            'organization_id' => null,
            'default_group_id' => null,
            'phone' => null,
            'shared_phone_number' => null,
            'photo' => null,
            'time_zone' => 'UTC',
            'iana_time_zone' => 'Etc/UTC',
            'locale_id' => 1,
            'locale' => 'en-US',
            'created_at' => '2026-01-01T00:00:00Z',
            'updated_at' => '2026-01-01T00:00:00Z',
            'last_login_at' => null,
            'two_factor_auth_enabled' => null,
            'shared' => false,
            'shared_agent' => false,
            'report_csv' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fakeComment(int $id): array
    {
        return [
            'id' => $id,
            'type' => 'Comment',
            'author_id' => 1,
            'audit_id' => 1000 + $id,
            'body' => "Comment {$id}",
            'html_body' => "<p>Comment {$id}</p>",
            'plain_body' => "Comment {$id}",
            'public' => true,
            'attachments' => [],
            'via' => ['channel' => 'web', 'source' => []],
            'created_at' => '2026-01-01T00:00:00Z',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fakeCommentEvent(): array
    {
        return [
            'id' => 500,
            'type' => 'Comment',
            'author_id' => 1,
            'body' => 'Hello',
            'html_body' => '<p>Hello</p>',
            'plain_body' => 'Hello',
            'public' => true,
            'attachments' => [],
        ];
    }

    private function jsonResponse(mixed $data, int $status = 200): Response
    {
        $json = json_encode($data);

        return new Response($status, ['Content-Type' => 'application/json'], is_string($json) ? $json : '{}');
    }

    /**
     * A fake Zendesk account. `tickets.json` leaves out archived tickets, and `tickets/show_many.json` returns them.
     *
     * @param  list<int>  $ids
     * @param  list<int>  $archivedIds
     * @return callable(RequestInterface): PromiseInterface
     */
    private function zendeskWithTickets(array $ids, array $archivedIds = []): callable
    {
        return function (RequestInterface $request) use ($ids, $archivedIds): PromiseInterface {
            parse_str($request->getUri()->getQuery(), $query);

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

    /**
     * @param  list<array<string, mixed>>  $results
     */
    private function searchPage(array $results, ?string $nextCursor = null): Response
    {
        return $this->jsonResponse([
            'results' => $results,
            'meta' => ['has_more' => $nextCursor !== null, 'after_cursor' => $nextCursor ?? 'end', 'before_cursor' => null],
        ]);
    }

    /**
     * A fake Zendesk account with one ticket per page and one comment per ticket. A comment's ID is 10,000 higher than its
     * ticket's. As in Zendesk, a request for page 11 of a normal search fails with a 422.
     *
     * @return callable(RequestInterface): PromiseInterface
     */
    private function zendeskWithElevenPagesOfTickets(): callable
    {
        return function (RequestInterface $request): PromiseInterface {
            parse_str($request->getUri()->getQuery(), $query);

            if (preg_match('#/tickets/(\d+)/comments#', $request->getUri()->getPath(), $match) === 1) {
                return Create::promiseFor($this->jsonResponse([
                    'comments' => [$this->fakeComment(10_000 + (int) $match[1])],
                    'meta' => ['has_more' => false],
                ]));
            }

            if (str_ends_with($request->getUri()->getPath(), '/search.json')) {
                $page = (int) $query['page'];
                if ($page > 10) {
                    return Create::promiseFor($this->jsonResponse(['error' => 'Insufficient Resource Error'], 422));
                }

                return Create::promiseFor($this->jsonResponse([
                    'results' => [array_merge($this->fakeTicket(), ['id' => $page])],
                    'next_page' => 'https://acme.zendesk.com/api/v2/search.json?page='.($page + 1),
                ]));
            }

            $page = (int) ($query['page']['after'] ?? 1);
            $nextCursor = null;
            if ($page < 11) {
                $nextCursor = (string) ($page + 1);
            }

            return Create::promiseFor($this->searchPage([array_merge($this->fakeTicket(), ['id' => $page])], $nextCursor));
        };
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

    public function test_get_user_returns_user_data(): void
    {
        $mockHandler = new MockHandler([
            $this->jsonResponse(['user' => $this->fakeUser()]),
        ]);

        $integration = $this->createIntegrationModel();
        $sdk = $this->createMockSdk($mockHandler);
        $client = new ZendeskClient($integration, $sdk);

        $result = $client->users()->get(456);

        $this->assertInstanceOf(ZendeskUserData::class, $result);
        $this->assertSame(456, $result->id);
        $this->assertSame('Test User', $result->name);
    }

    public function test_get_ticket_comments_calls_callback_per_comment(): void
    {
        $mockHandler = new MockHandler([
            $this->jsonResponse([
                'comments' => [
                    [
                        'id' => 500,
                        'type' => 'Comment',
                        'audit_id' => 1001,
                        'body' => 'First comment',
                        'html_body' => '<p>First comment</p>',
                        'plain_body' => 'First comment',
                        'author_id' => 1,
                        'public' => true,
                        'attachments' => [],
                        'via' => ['channel' => 'web', 'source' => []],
                        'created_at' => '2026-01-01T00:00:00Z',
                    ],
                    [
                        'id' => 501,
                        'type' => 'Comment',
                        'audit_id' => 1002,
                        'body' => 'Second comment',
                        'html_body' => '<p>Second comment</p>',
                        'plain_body' => 'Second comment',
                        'author_id' => 2,
                        'public' => false,
                        'attachments' => [],
                        'via' => ['channel' => 'web', 'source' => []],
                        'created_at' => '2026-01-02T00:00:00Z',
                    ],
                ],
                'meta' => ['has_more' => false],
            ]),
        ]);

        $integration = $this->createIntegrationModel();
        $sdk = $this->createMockSdk($mockHandler);
        $client = new ZendeskClient($integration, $sdk);

        $comments = [];
        $client->comments()->list(123, function ($comment) use (&$comments): void {
            $comments[] = $comment;
        });

        $this->assertCount(2, $comments);
    }

    public function test_comments_newer_than_returns_matching_comments(): void
    {
        $mockHandler = new MockHandler([
            // Search response: 2 tickets
            $this->searchPage([$this->fakeTicket(), array_merge($this->fakeTicket(), ['id' => 456])]),
            // Comments for ticket 123: one old, one new
            $this->jsonResponse([
                'comments' => [$this->fakeComment(90), $this->fakeComment(110)],
                'meta' => ['has_more' => false],
            ]),
            // Comments for ticket 456: one old, one new
            $this->jsonResponse([
                'comments' => [$this->fakeComment(95), $this->fakeComment(105)],
                'meta' => ['has_more' => false],
            ]),
        ]);

        $integration = $this->createIntegrationModel();
        $sdk = $this->createMockSdk($mockHandler);
        $client = new ZendeskClient($integration, $sdk);

        /** @var list<array{ZendeskCommentData, int}> $results */
        $results = [];
        $client->comments()->newerThan(100, function (ZendeskCommentData $comment, int $ticketId) use (&$results): void {
            $results[] = [$comment, $ticketId];
        });

        $this->assertCount(2, $results);
        $this->assertSame(110, $results[0][0]->id);
        $this->assertSame(123, $results[0][1]);
        $this->assertSame(105, $results[1][0]->id);
        $this->assertSame(456, $results[1][1]);
    }

    public function test_comments_newer_than_handles_no_search_results(): void
    {
        $mockHandler = new MockHandler([$this->searchPage([])]);

        $integration = $this->createIntegrationModel();
        $sdk = $this->createMockSdk($mockHandler);
        $client = new ZendeskClient($integration, $sdk);

        $called = false;
        $client->comments()->newerThan(100, function () use (&$called): void {
            $called = true;
        });

        $this->assertFalse($called);
    }

    public function test_comments_newer_than_paginates_search_results(): void
    {
        $mockHandler = new MockHandler([
            // Search page 1: 1 ticket, has next page
            $this->searchPage([$this->fakeTicket()], 'cursor-2'),
            // Search page 2: no tickets, has next page
            $this->searchPage([], 'cursor-3'),
            // Search page 3: 1 ticket, no next page
            $this->searchPage([array_merge($this->fakeTicket(), ['id' => 456])]),
            // Comments for ticket 123
            $this->jsonResponse([
                'comments' => [$this->fakeComment(200)],
                'meta' => ['has_more' => false],
            ]),
            // Comments for ticket 456
            $this->jsonResponse([
                'comments' => [$this->fakeComment(201)],
                'meta' => ['has_more' => false],
            ]),
        ]);

        $integration = $this->createIntegrationModel();
        $sdk = $this->createMockSdk($mockHandler);
        $client = new ZendeskClient($integration, $sdk);

        /** @var list<array{ZendeskCommentData, int}> $results */
        $results = [];
        $client->comments()->newerThan(100, function (ZendeskCommentData $comment, int $ticketId) use (&$results): void {
            $results[] = [$comment, $ticketId];
        });

        $this->assertCount(2, $results);
        $this->assertSame(200, $results[0][0]->id);
        $this->assertSame(123, $results[0][1]);
        $this->assertSame(201, $results[1][0]->id);
        $this->assertSame(456, $results[1][1]);

        foreach ([null, 'cursor-2', 'cursor-3'] as $index => $cursor) {
            $uri = $this->sent[$index]['request']->getUri();
            parse_str($uri->getQuery(), $query);

            $this->assertSame('/api/v2/search/export', $uri->getPath());
            $this->assertSame(['type' => 'ticket'], $query['filter'] ?? null);
            $this->assertStringStartsWith('updated>', $query['query'] ?? '');
            $this->assertSame('100', $query['page']['size'] ?? null);
            $this->assertSame($cursor, $query['page']['after'] ?? null);
        }
    }

    public function test_comments_newer_than_restores_the_api_base_path(): void
    {
        $sdk = $this->createMockSdk(new MockHandler([$this->searchPage([])]));
        $sdk->setApiBasePath('custom/');

        (new ZendeskClient($this->createIntegrationModel(), $sdk))->comments()->newerThan(100, function (): void {});

        $this->assertSame('/api/v2/search/export', $this->sent[0]['request']->getUri()->getPath());
        $this->assertSame('custom/', $sdk->getApiBasePath());
    }

    public function test_comments_newer_than_reads_more_tickets_than_a_normal_search_returns(): void
    {
        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk($this->zendeskWithElevenPagesOfTickets()));

        $ticketIds = [];
        $client->comments()->newerThan(10_000, function (ZendeskCommentData $comment, int $ticketId) use (&$ticketIds): void {
            $ticketIds[] = $ticketId;
        });

        $this->assertSame(range(1, 11), $ticketIds);
    }

    public function test_comments_newer_than_accepts_a_ticket_with_a_value_that_the_package_does_not_know(): void
    {
        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
            $this->searchPage([array_merge($this->fakeTicket(), ['status' => 'unheard-of'])]),
            $this->jsonResponse(['comments' => [$this->fakeComment(200)], 'meta' => ['has_more' => false]]),
        ])));

        $ids = [];
        $client->comments()->newerThan(100, function (ZendeskCommentData $comment) use (&$ids): void {
            $ids[] = $comment->id;
        });

        $this->assertSame([200], $ids);
    }

    public function test_comments_newer_than_throws_when_zendesk_gives_no_cursor_for_the_next_page_of_tickets(): void
    {
        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
            $this->jsonResponse(['results' => [$this->fakeTicket()], 'meta' => ['has_more' => true, 'after_cursor' => null]]),
            $this->jsonResponse(['comments' => [$this->fakeComment(200)], 'meta' => ['has_more' => false]]),
        ])));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('incomplete');

        $client->comments()->newerThan(100, function (): void {
            throw new \LogicException('The callback got a comment from an incomplete list of tickets.');
        });
    }

    public function test_comments_newer_than_throws_when_zendesk_does_not_say_whether_there_are_more_tickets(): void
    {
        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
            $this->jsonResponse(['results' => [$this->fakeTicket()]]),
        ])));

        $this->expectException(SchemaDriftException::class);
        $this->expectExceptionMessage('meta');

        $client->comments()->newerThan(100, function (): void {});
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

        $this->assertCount(3, $this->sent);
        parse_str($this->sent[0]['request']->getUri()->getQuery(), $newest);
        $this->assertSame(['sort' => '-id', 'page' => ['size' => '1'], 'support_type_scope' => 'all'], $newest);
        parse_str($this->sent[1]['request']->getUri()->getQuery(), $batch);
        $this->assertSame(['ids' => implode(',', range(1002, 1101)), 'include' => 'users'], $batch);
    }

    public function test_tickets_newer_than_sends_two_requests_when_there_is_nothing_new(): void
    {
        $this->assertSame([], $this->idsNewerThan(1003, $this->zendeskWithTickets([1002, 1003])));
        $this->assertCount(2, $this->sent);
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

    public function test_tickets_newer_than_can_continue_from_the_highest_id_after_a_failure(): void
    {
        $account = $this->zendeskWithTickets([1, 100, 101, 200, 250]);
        $requests = 0;
        $failsOnThirdRequest = function (RequestInterface $request) use ($account, &$requests): PromiseInterface {
            $requests++;
            if ($requests === 3) {
                return Create::promiseFor($this->jsonResponse(['error' => 'Forbidden'], 403));
            }

            return $account($request);
        };

        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk($failsOnThirdRequest));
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
        $sameTicket = fn (): PromiseInterface => Create::promiseFor($this->jsonResponse(['tickets' => [array_merge($this->fakeTicket(), ['id' => 5])]]));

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

    public function test_a_comment_whose_attachment_has_no_malware_scan_can_be_rebuilt_from_its_array(): void
    {
        $comment = ZendeskCommentData::from(array_merge($this->fakeComment(1), ['attachments' => [[
            'id' => 5,
            'url' => 'https://acme.zendesk.com/api/v2/attachments/5.json',
            'file_name' => 'log.txt',
            'content_url' => 'https://acme.zendesk.com/attachments/token/abc/?name=log.txt',
            'mapped_content_url' => 'https://acme.zendesk.com/attachments/token/abc/?name=log.txt',
            'content_type' => 'text/plain',
            'size' => 12,
        ]]]))->toArray();

        $this->assertSame('', $comment['attachments'][0]['malware_scan_result']);
        $this->assertSame($comment, ZendeskCommentData::from($comment)->toArray());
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

    public function test_listing_comments_accepts_a_null_author_but_not_a_missing_one(): void
    {
        $withoutAuthor = $this->fakeComment(3);
        unset($withoutAuthor['author_id']);

        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
            $this->jsonResponse([
                'comments' => [array_merge($this->fakeComment(1), ['author_id' => null]), $this->fakeComment(2)],
                'meta' => ['has_more' => false],
            ]),
            $this->jsonResponse(['comments' => [$withoutAuthor], 'meta' => ['has_more' => false]]),
        ])));

        $authors = [];
        $client->comments()->list(123, function (ZendeskCommentData $comment) use (&$authors): void {
            $authors[$comment->id] = $comment->author_id;
        });
        $this->assertSame([1 => null, 2 => 1], $authors);

        $this->expectException(SchemaDriftException::class);
        $this->expectExceptionMessage('author_id');
        $client->comments()->list(123, function (): void {});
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

    public function test_get_ticket_comments_follows_the_cursor_until_there_are_no_more_pages(): void
    {
        $mockHandler = new MockHandler([
            $this->jsonResponse([
                'comments' => [$this->fakeComment(1)],
                'meta' => ['has_more' => true, 'after_cursor' => 'cursor-2'],
            ]),
            $this->jsonResponse([
                'comments' => [$this->fakeComment(2)],
                'meta' => ['has_more' => false, 'after_cursor' => 'cursor-3'],
            ]),
        ]);
        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk($mockHandler));

        $ids = [];
        $client->comments()->list(123, function (ZendeskCommentData $comment) use (&$ids): void {
            $ids[] = $comment->id;
        });

        $this->assertSame([1, 2], $ids);
        $this->assertCount(0, $mockHandler);
        $this->assertStringContainsString('cursor-2', (string) $mockHandler->getLastRequest()?->getUri());
    }

    public function test_listing_comments_throws_when_zendesk_gives_no_cursor_for_the_next_page(): void
    {
        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
            $this->jsonResponse(['comments' => [$this->fakeComment(1)], 'meta' => ['has_more' => true, 'after_cursor' => null]]),
        ])));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('incomplete');

        $client->comments()->list(123, function (): void {});
    }

    public function test_adding_a_comment_returns_the_comment_from_the_audit(): void
    {
        config(['app.debug' => true]);

        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
            $this->jsonResponse(['audit' => [
                'id' => 77,
                'created_at' => '2026-01-01T00:00:00Z',
                'metadata' => ['system' => ['client' => 'curl']],
                'via' => ['channel' => 'web', 'source' => ['rel' => 'web_widget']],
                'events' => [['type' => 'Change'], $this->fakeCommentEvent()],
            ]]),
        ])));

        $comment = $client->comments()->add(123, 'Hello');

        $this->assertInstanceOf(ZendeskCommentData::class, $comment);
        $this->assertSame(77, $comment->audit_id);
        $this->assertSame('2026-01-01T00:00:00+00:00', $comment->created_at->toIso8601String());
        $this->assertSame(['system' => ['client' => 'curl']], $comment->metadata);
        $this->assertSame('web', $comment->via->channel);
        $this->assertSame(['rel' => 'web_widget'], $comment->via->source);
    }

    public function test_adding_an_internal_note_uses_defaults_when_the_audit_has_no_metadata_or_channel(): void
    {
        config(['app.debug' => true]);

        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
            $this->jsonResponse(['audit' => [
                'id' => 77,
                'created_at' => '2026-01-01T00:00:00Z',
                'events' => [$this->fakeCommentEvent()],
            ]]),
        ])));

        $comment = $client->comments()->addInternalNote(123, 'Hello');

        $this->assertInstanceOf(ZendeskCommentData::class, $comment);
        $this->assertSame([], $comment->metadata);
        $this->assertSame('api', $comment->via->channel);
        $this->assertSame([], $comment->via->source);
    }

    public function test_adding_a_comment_keeps_the_metadata_and_channel_of_the_comment_event(): void
    {
        config(['app.debug' => true]);

        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
            $this->jsonResponse(['audit' => [
                'id' => 77,
                'created_at' => '2026-01-01T00:00:00Z',
                'metadata' => ['from' => 'audit'],
                'via' => ['channel' => 'web', 'source' => []],
                'events' => [array_merge($this->fakeCommentEvent(), [
                    'metadata' => ['from' => 'event'],
                    'via' => ['channel' => 'email', 'source' => []],
                ])],
            ]]),
        ])));

        $comment = $client->comments()->add(123, 'Hello');

        $this->assertInstanceOf(ZendeskCommentData::class, $comment);
        $this->assertSame(['from' => 'event'], $comment->metadata);
        $this->assertSame('email', $comment->via->channel);
    }

    public function test_adding_a_comment_returns_null_when_zendesk_returns_no_body(): void
    {
        config(['app.debug' => true]);

        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
            new Response(200, [], ''),
            new Response(200, [], ''),
        ])));

        $this->assertNull($client->comments()->add(123, 'Hello'));
        $this->assertNull($client->comments()->addInternalNote(123, 'Hello'));
    }

    public function test_listing_comments_accepts_missing_and_empty_metadata(): void
    {
        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
            $this->jsonResponse([
                'comments' => [
                    $this->fakeComment(1),
                    array_merge($this->fakeComment(2), ['metadata' => []]),
                    array_merge($this->fakeComment(3), ['metadata' => new \stdClass]),
                ],
                'meta' => ['has_more' => false],
            ]),
        ])));

        $metadata = [];
        $client->comments()->list(123, function (ZendeskCommentData $comment) use (&$metadata): void {
            $metadata[$comment->id] = $comment->metadata;
        });

        $this->assertSame([1 => [], 2 => [], 3 => []], $metadata);
    }

    public function test_listing_comments_accepts_empty_bodies(): void
    {
        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
            $this->jsonResponse([
                'comments' => [array_merge($this->fakeComment(1), ['body' => '', 'html_body' => '', 'plain_body' => ''])],
                'meta' => ['has_more' => false],
            ]),
        ])));

        $bodies = [];
        $client->comments()->list(123, function (ZendeskCommentData $comment) use (&$bodies): void {
            $bodies = [$comment->body, $comment->html_body, $comment->plain_body];
        });

        $this->assertSame(['', '', ''], $bodies);
    }

    #[TestWith(['body', 'body'])]
    #[TestWith(['html_body', 'html body'])]
    #[TestWith(['plain_body', 'plain body'])]
    public function test_listing_comments_refuses_a_comment_without_a_body(string $property, string $label): void
    {
        $comment = $this->fakeComment(1);
        unset($comment[$property]);

        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
            $this->jsonResponse(['comments' => [$comment], 'meta' => ['has_more' => false]]),
        ])));

        $this->expectException(SchemaDriftException::class);
        $this->expectExceptionMessage("The comments.0.{$label} field");

        $client->comments()->list(123, function (): void {});
    }

    public function test_listing_comments_refuses_metadata_that_is_not_an_array(): void
    {
        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
            $this->jsonResponse([
                'comments' => [array_merge($this->fakeComment(1), ['metadata' => 'none'])],
                'meta' => ['has_more' => false],
            ]),
        ])));

        $this->expectException(SchemaDriftException::class);
        $this->expectExceptionMessage('The comments.0.metadata field must be an array.');

        $client->comments()->list(123, function (): void {});
    }

    public function test_adding_a_comment_reads_the_audit_that_zendesk_documents(): void
    {
        Exceptions::fake();

        // Based on the "Show Audit" example in Zendesk's Ticket Audits reference.
        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
            $this->jsonResponse(['audit' => [
                'author_id' => 5246746,
                'created_at' => '2011-09-25T22:35:44Z',
                'events' => [[
                    'attachments' => [],
                    'body' => 'Hello',
                    'html_body' => '<p>Hello</p>',
                    'id' => 2127301148,
                    'public' => false,
                    'type' => 'Comment',
                ]],
                'id' => 2127301143,
                'metadata' => ['custom' => new \stdClass],
                'ticket_id' => 666,
                'via' => ['channel' => 'web'],
            ]]),
        ])));

        $comment = $client->comments()->addInternalNote(666, 'Hello');

        $this->assertInstanceOf(ZendeskCommentData::class, $comment);
        $this->assertSame(5246746, $comment->author_id);
        $this->assertSame(2127301143, $comment->audit_id);
        $this->assertSame('Hello', $comment->plain_body);
        $this->assertSame('2011-09-25T22:35:44+00:00', $comment->created_at->toIso8601String());
        Exceptions::assertNothingReported();
    }

    #[DataProvider('debugModes')]
    public function test_a_posted_comment_is_returned_when_the_response_does_not_hydrate(bool $debug): void
    {
        config(['app.debug' => $debug]);
        Exceptions::fake();

        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
            $this->jsonResponse(['audit' => [
                'id' => 77,
                'author_id' => 9,
                'created_at' => '2026-01-01T00:00:00Z',
                'events' => [['id' => 500, 'type' => 'Comment', 'body' => 'Fish and chips', 'html_body' => null, 'attachments' => 'none']],
            ]]),
        ])));

        $comment = $client->comments()->addInternalNote(123, 'Fish & chips', 'note:1');

        $this->assertInstanceOf(ZendeskCommentData::class, $comment);
        $this->assertSame(500, $comment->id);
        $this->assertSame('Fish & chips', $comment->body);
        $this->assertSame('Fish &amp; chips', $comment->html_body);
        $this->assertSame('Fish & chips', $comment->plain_body);
        $this->assertFalse($comment->public);
        $this->assertSame(9, $comment->author_id);
        $this->assertSame(77, $comment->audit_id);
        $this->assertSame('2026-01-01T00:00:00+00:00', $comment->created_at->toIso8601String());
        $this->assertCount(0, $comment->attachments);
        $this->assertSame('api', $comment->via->channel);
        $this->assertSame('Fish and chips', $comment->original['body'] ?? null);
        $this->assertSame('none', $comment->original['attachments'] ?? null);
        Exceptions::assertReported(SchemaDriftException::class);
        Exceptions::assertReportedCount(1);
        $this->assertTrue(IntegrationRequest::query()->sole()->response_success);

        $this->expectException(IdempotencyConflict::class);
        $client->comments()->addInternalNote(123, 'Fish & chips', 'note:1');
    }

    public function test_a_posted_comment_is_returned_when_the_audit_fields_have_the_wrong_type(): void
    {
        Exceptions::fake();
        $this->freezeSecond();

        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
            $this->jsonResponse(['audit' => [
                'id' => 'audit',
                'author_id' => 'author',
                'created_at' => 'yesterday',
                'events' => [['id' => 500, 'type' => 'Comment']],
            ]]),
        ])));

        $comment = $client->comments()->add(123, 'Hello');

        $this->assertInstanceOf(ZendeskCommentData::class, $comment);
        $this->assertTrue($comment->public);
        $this->assertNull($comment->author_id);
        $this->assertSame(0, $comment->audit_id);
        $this->assertTrue($comment->created_at->equalTo(now()));
        $this->assertSame('yesterday', $comment->original['created_at'] ?? null);
    }

    public function test_a_posted_comment_has_a_null_author_and_is_reported_when_the_response_has_no_author(): void
    {
        Exceptions::fake();

        $event = $this->fakeCommentEvent();
        unset($event['author_id']);

        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
            $this->jsonResponse(['audit' => ['id' => 77, 'created_at' => '2026-01-01T00:00:00Z', 'events' => [$event]]]),
        ])));

        $comment = $client->comments()->add(123, 'Hello');

        $this->assertInstanceOf(ZendeskCommentData::class, $comment);
        $this->assertNull($comment->author_id);
        $this->assertSame(77, $comment->audit_id);
        Exceptions::assertReported(fn (SchemaDriftException $e): bool => str_contains($e->getMessage(), 'author_id'));
    }

    #[DataProvider('debugModes')]
    public function test_a_posted_comment_that_the_response_does_not_identify_keeps_its_idempotency_key(bool $debug): void
    {
        config(['app.debug' => $debug]);
        Log::spy();

        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
            $this->jsonResponse(['audit' => ['id' => 77, 'events' => [['type' => 'Comment', 'body' => 'Hello']]]]),
        ])));

        $this->assertNull($client->comments()->add(123, 'Hello', 'comment:1'));
        Log::shouldHaveReceived('warning')->withArgs(
            static fn (string $message, array $context = []): bool => str_contains($message, 'does not identify') && $context === ['ticket_id' => 123],
        );

        $this->expectException(IdempotencyConflict::class);
        $client->comments()->add(123, 'Hello', 'comment:1');
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function debugModes(): array
    {
        return ['debug mode' => [true], 'production' => [false]];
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

    public function test_list_users_collects_each_user_and_calls_the_callback(): void
    {
        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
            $this->jsonResponse([
                'users' => [$this->fakeUser(), array_merge($this->fakeUser(), ['id' => 457])],
                'meta' => ['has_more' => false],
            ]),
        ])));

        $called = [];
        $users = $client->users()->list(function (ZendeskUserData $user) use (&$called): void {
            $called[] = $user->id;
        });

        $this->assertSame([456, 457], $users->pluck('id')->all());
        $this->assertSame([456, 457], $called);
    }

    public function test_list_users_returns_the_users_collected_before_an_error(): void
    {
        config(['app.debug' => false]);

        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
            $this->jsonResponse([
                'users' => [$this->fakeUser(), array_merge($this->fakeUser(), ['id' => 457])],
                'meta' => ['has_more' => false],
            ]),
        ])));

        $users = $client->users()->list(function (ZendeskUserData $user): void {
            if ($user->id === 457) {
                throw new \RuntimeException('Stop.');
            }
        });

        $this->assertSame([456], $users->pluck('id')->all());
    }

    public function test_deferred_validation_throws_on_first_use(): void
    {
        config(['app.debug' => true]);

        $integration = $this->createIntegration(
            providerKey: 'zendesk',
            providerClass: ZendeskProvider::class,
            credentials: ['invalid' => 'data'],
            metadata: ['subdomain' => 'acme'],
        );

        $client = new ZendeskClient($integration);

        $this->expectException(ValidationException::class);

        $client->tickets()->get(1);
    }
}
