<?php

declare(strict_types=1);

namespace Integrations\Adapters\Tests\Unit\Zendesk\Resources;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Integrations\Adapters\Tests\Support\FakesZendesk;
use Integrations\Adapters\Tests\Support\RecordsFetches;
use Integrations\Adapters\Tests\TestCase;
use Integrations\Adapters\Zendesk\ZendeskClient;
use PHPUnit\Framework\Attributes\TestWith;

class ZendeskAttachmentsTest extends TestCase
{
    use FakesZendesk;
    use RecordsFetches;

    private const string CONTENT_URL = 'https://acme.zendesk.com/attachments/token/abc/?name=log.txt';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => true]);
    }

    private function createClient(MockHandler $mockHandler = new MockHandler): ZendeskClient
    {
        return new ZendeskClient($this->createIntegrationModel(), $this->createMockSdk($mockHandler));
    }

    public function test_download_refuses_a_redirect_to_a_private_address(): void
    {
        $this->fakeFetches(
            dns: [
                'acme.zendesk.com' => ['216.198.53.6'],
                'internal.example' => ['172.16.4.2'],
            ],
            responses: [
                self::CONTENT_URL => Http::response('', 302, ['Location' => 'https://internal.example/']),
                'https://internal.example/' => Http::response('internal page'),
            ],
        );

        $this->assertBlocked(fn () => $this->createClient()->attachments()->download(self::CONTENT_URL));

        $this->assertSame([self::CONTENT_URL], array_column($this->fetches, 'url'));
    }

    public function test_download_follows_a_redirect_to_a_public_address(): void
    {
        $cdnUrl = 'https://zdusercontent.example/log.txt';

        $this->fakeFetches(
            dns: [
                'acme.zendesk.com' => ['216.198.53.6'],
                'zdusercontent.example' => ['104.16.51.111'],
            ],
            responses: [
                self::CONTENT_URL => Http::response('', 302, ['Location' => $cdnUrl]),
                $cdnUrl => Http::response('log contents'),
            ],
        );

        $this->assertSame('log contents', $this->createClient()->attachments()->download(self::CONTENT_URL));

        $this->assertSame(['zdusercontent.example:443:104.16.51.111'], $this->fetches[1]['curl'][CURLOPT_RESOLVE]);
    }

    public function test_fresh_url_searches_every_page_of_comments_for_the_attachment(): void
    {
        $mockHandler = new MockHandler([
            $this->commentPage(attachmentId: 1, meta: ['has_more' => true, 'after_cursor' => 'cursor-2']),
            $this->commentPage(attachmentId: 2, meta: ['has_more' => true, 'after_cursor' => 'cursor-3']),
        ]);

        $url = $this->createClient($mockHandler)->attachments()->freshUrl(123, 2);

        $this->assertSame('https://acme.zendesk.com/attachments/2', $url);
        $this->assertStringContainsString('cursor-2', (string) $mockHandler->getLastRequest()?->getUri());
    }

    public function test_fresh_url_returns_null_when_no_page_has_the_attachment(): void
    {
        $mockHandler = new MockHandler([
            $this->commentPage(attachmentId: 1, meta: ['has_more' => true, 'after_cursor' => 'cursor-2']),
            $this->commentPage(attachmentId: 2, meta: ['has_more' => false, 'after_cursor' => 'cursor-3']),
        ]);

        $this->assertNull($this->createClient($mockHandler)->attachments()->freshUrl(123, 3));
        $this->assertCount(0, $mockHandler);
    }

    public function test_fresh_url_does_not_report_an_attachment_as_missing_when_it_cannot_read_every_page(): void
    {
        $mockHandler = new MockHandler([
            $this->commentPage(attachmentId: 1, meta: ['has_more' => true, 'after_cursor' => null]),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('incomplete');

        $this->createClient($mockHandler)->attachments()->freshUrl(123, 3);
    }

    public function test_fresh_url_reports_an_incomplete_search_and_returns_null_outside_debug_mode(): void
    {
        config(['app.debug' => false]);
        Exceptions::fake();
        $mockHandler = new MockHandler([
            $this->commentPage(attachmentId: 1, meta: ['has_more' => true, 'after_cursor' => null]),
        ]);

        $this->assertNull($this->createClient($mockHandler)->attachments()->freshUrl(123, 3));

        Exceptions::assertReported(fn (\RuntimeException $e): bool => str_contains($e->getMessage(), 'gave no cursor'));
    }

    #[TestWith([''])]
    #[TestWith([' '])]
    public function test_fresh_url_throws_when_the_cursor_for_the_next_page_is_blank(string $cursor): void
    {
        $mockHandler = new MockHandler([
            $this->commentPage(attachmentId: 1, meta: ['has_more' => true, 'after_cursor' => $cursor]),
            $this->commentPage(attachmentId: 1, meta: ['has_more' => true, 'after_cursor' => $cursor]),
        ]);

        $this->assertThrows(fn () => $this->createClient($mockHandler)->attachments()->freshUrl(123, 3), \RuntimeException::class, 'gave no cursor');
        $this->assertCount(1, $mockHandler);
    }

    /**
     * @param  list<string>  $cursors
     */
    #[TestWith([['cursor-2', 'cursor-2']])]
    #[TestWith([['cursor-2', 'cursor-3', 'cursor-2']])]
    public function test_fresh_url_throws_when_zendesk_repeats_a_cursor(array $cursors): void
    {
        $mockHandler = new MockHandler(array_map(
            fn (string $cursor): Response => $this->commentPage(attachmentId: 1, meta: ['has_more' => true, 'after_cursor' => $cursor]),
            [...$cursors, 'cursor-4'],
        ));

        $this->assertThrows(fn () => $this->createClient($mockHandler)->attachments()->freshUrl(123, 3), \RuntimeException::class, 'repeated a cursor');
        $this->assertCount(1, $mockHandler);
    }

    /**
     * @param  array{has_more: bool, after_cursor: string|null}  $meta
     */
    private function commentPage(int $attachmentId, array $meta): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'comments' => [[
                'id' => 500 + $attachmentId,
                'type' => 'Comment',
                'author_id' => 1,
                'audit_id' => 1001,
                'body' => 'See the log.',
                'html_body' => '<p>See the log.</p>',
                'plain_body' => 'See the log.',
                'public' => true,
                'attachments' => [[
                    'id' => $attachmentId,
                    'url' => "https://acme.zendesk.com/api/v2/attachments/{$attachmentId}.json",
                    'file_name' => 'log.txt',
                    'content_url' => "https://acme.zendesk.com/attachments/{$attachmentId}",
                    'mapped_content_url' => "https://acme.zendesk.com/attachments/{$attachmentId}",
                    'content_type' => 'text/plain',
                    'size' => 12,
                    'malware_scan_result' => 'malware_not_found',
                ]],
                'via' => ['channel' => 'web', 'source' => []],
                'created_at' => '2026-01-01T00:00:00Z',
            ]],
            'meta' => $meta,
        ]));
    }
}
