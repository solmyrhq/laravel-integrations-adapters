<?php

declare(strict_types=1);

namespace Integrations\Adapters\Tests\Unit\Zendesk\Resources;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Integrations\Adapters\Tests\Support\FakesZendesk;
use Integrations\Adapters\Tests\TestCase;
use Integrations\Adapters\Zendesk\Data\ZendeskCommentData;
use Integrations\Adapters\Zendesk\ZendeskClient;
use Integrations\Exceptions\IdempotencyConflict;
use Integrations\Exceptions\SchemaDriftException;
use Integrations\Models\IntegrationRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\RequestInterface;

class ZendeskCommentsTest extends TestCase
{
    use FakesZendesk;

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

    #[TestWith([''])]
    #[TestWith([' '])]
    public function test_listing_comments_throws_when_the_cursor_for_the_next_page_is_blank(string $cursor): void
    {
        $page = ['comments' => [$this->fakeComment(1)], 'meta' => ['has_more' => true, 'after_cursor' => $cursor]];
        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
            $this->jsonResponse($page),
            $this->jsonResponse($page),
        ])));

        $this->assertThrows(fn () => $client->comments()->list(123, function (): void {}), \RuntimeException::class, 'gave no cursor');
        $this->assertCount(1, $this->sent);
    }

    /**
     * @param  list<string>  $cursors
     */
    #[TestWith([['cursor-2', 'cursor-2']])]
    #[TestWith([['cursor-2', 'cursor-3', 'cursor-2']])]
    public function test_listing_comments_throws_when_zendesk_repeats_a_cursor(array $cursors): void
    {
        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler(array_map(
            fn (string $cursor): Response => $this->jsonResponse(['comments' => [$this->fakeComment(1)], 'meta' => ['has_more' => true, 'after_cursor' => $cursor]]),
            [...$cursors, 'cursor-4'],
        ))));

        $this->assertThrows(fn () => $client->comments()->list(123, function (): void {}), \RuntimeException::class, 'repeated a cursor');
        $this->assertCount(count($cursors), $this->sent);
    }

    #[TestWith([''])]
    #[TestWith([' '])]
    public function test_comments_newer_than_throws_when_the_cursor_for_the_next_page_of_tickets_is_blank(string $cursor): void
    {
        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
            $this->searchPage([$this->fakeTicket()], $cursor),
            $this->searchPage([$this->fakeTicket()], $cursor),
        ])));

        $this->assertThrows(fn () => $client->comments()->newerThan(100, function (): void {}), \RuntimeException::class, 'gave no cursor');
        $this->assertCount(1, $this->sent);
    }

    /**
     * @param  list<string>  $cursors
     */
    #[TestWith([['cursor-2', 'cursor-2']])]
    #[TestWith([['cursor-2', 'cursor-3', 'cursor-2']])]
    public function test_comments_newer_than_throws_when_zendesk_repeats_a_cursor_of_the_ticket_search(array $cursors): void
    {
        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler(array_map(
            fn (string $cursor): Response => $this->searchPage([$this->fakeTicket()], $cursor),
            [...$cursors, 'cursor-4'],
        ))));

        $this->assertThrows(fn () => $client->comments()->newerThan(100, function (): void {}), \RuntimeException::class, 'repeated a cursor');
        $this->assertCount(count($cursors), $this->sent);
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

    public function test_adding_a_comment_keeps_a_null_author_when_the_audit_has_an_author(): void
    {
        Exceptions::fake();

        $client = new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk(new MockHandler([
            $this->jsonResponse(['audit' => [
                'id' => 77,
                'author_id' => 9,
                'created_at' => '2026-01-01T00:00:00Z',
                'events' => [array_merge($this->fakeCommentEvent(), ['author_id' => null])],
            ]]),
        ])));

        $comment = $client->comments()->add(123, 'Hello');

        $this->assertInstanceOf(ZendeskCommentData::class, $comment);
        $this->assertNull($comment->author_id);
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
}
