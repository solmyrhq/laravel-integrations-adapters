<?php

declare(strict_types=1);

namespace Integrations\Adapters\Tests\Unit\Zendesk;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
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
use Zendesk\API\HttpClient as ZendeskAPI;

class ZendeskClientTest extends TestCase
{
    use CreatesIntegration;

    private function createIntegrationModel(): Integration
    {
        return $this->createIntegration(
            providerKey: 'zendesk',
            providerClass: ZendeskProvider::class,
            credentials: ['email' => 'test@acme.com', 'token' => 'fake-token'],
            metadata: ['subdomain' => 'acme'],
        );
    }

    private function createMockSdk(MockHandler $mockHandler): ZendeskAPI
    {
        $handlerStack = HandlerStack::create($mockHandler);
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
            $this->jsonResponse([
                'results' => [$this->fakeTicket(), array_merge($this->fakeTicket(), ['id' => 456])],
                'next_page' => null,
            ]),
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
        $mockHandler = new MockHandler([
            $this->jsonResponse([
                'results' => [],
                'next_page' => null,
            ]),
        ]);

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
            $this->jsonResponse([
                'results' => [$this->fakeTicket()],
                'next_page' => 'https://acme.zendesk.com/api/v2/search.json?page=2',
            ]),
            // Search page 2: 1 ticket, no next page
            $this->jsonResponse([
                'results' => [array_merge($this->fakeTicket(), ['id' => 456])],
                'next_page' => null,
            ]),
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

    public function test_since_rejects_an_incremental_ticket_without_a_subject(): void
    {
        $ticket = $this->fakeTicket();
        unset($ticket['subject']);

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
        $this->expectExceptionMessage('tickets.0.subject');

        $client->tickets()->since(new \DateTimeImmutable('2026-01-01T00:00:00Z'), function (): void {});
    }

    public function test_tickets_newer_than_passes_each_new_ticket_with_its_requester_if_known(): void
    {
        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
            $this->jsonResponse([
                'results' => [
                    array_merge($this->fakeTicket(), ['id' => 1003, 'requester_id' => 456]),
                    array_merge($this->fakeTicket(), ['id' => 1002, 'requester_id' => 999]),
                    array_merge($this->fakeTicket(), ['id' => 1001, 'requester_id' => 456]),
                ],
                'users' => [$this->fakeUser()],
                'next_page' => null,
            ]),
        ])));

        /** @var list<array{int, ?int}> $received */
        $received = [];
        $client->tickets()->newerThan(1001, function (ZendeskTicketData $ticket, ?ZendeskUserData $user) use (&$received): void {
            $received[] = [$ticket->id, $user?->id];
        });

        $this->assertSame([[1003, 456], [1002, null]], $received);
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
        $this->assertSame(0, $comment->author_id);
        $this->assertSame(0, $comment->audit_id);
        $this->assertTrue($comment->created_at->equalTo(now()));
        $this->assertSame('yesterday', $comment->original['created_at'] ?? null);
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
