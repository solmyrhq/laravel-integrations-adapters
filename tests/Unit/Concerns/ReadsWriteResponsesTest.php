<?php

declare(strict_types=1);

namespace Integrations\Adapters\Tests\Unit\Concerns;

use Illuminate\Support\Facades\Exceptions;
use Integrations\Adapters\Concerns\ReadsWriteResponses;
use Integrations\Adapters\Tests\TestCase;
use Integrations\Adapters\Zendesk\Data\ZendeskAttachmentData;
use Integrations\Adapters\Zendesk\ZendeskProvider;
use Integrations\Exceptions\SchemaDriftException;
use Integrations\Models\Integration;
use Spatie\LaravelData\Exceptions\CannotCreateData;

class ReadsWriteResponsesTest extends TestCase
{
    private const array FALLBACKS = [
        'size' => 0,
        'url' => '',
        'file_name' => 'carol.txt',
        'content_url' => '',
        'mapped_content_url' => '',
        'content_type' => '',
    ];

    public function test_a_response_that_does_not_hydrate_gives_its_identifiers_and_the_fallbacks(): void
    {
        Exceptions::fake();

        $attachment = $this->read(['id' => 1, 'size' => 2, 'file_name' => null], self::FALLBACKS);

        $this->assertSame(1, $attachment?->id);
        $this->assertSame(2, $attachment->size);
        $this->assertSame('carol.txt', $attachment->file_name);
        $this->assertSame(['id' => 1, 'size' => 2, 'file_name' => null], $attachment->original);
        Exceptions::assertReported(SchemaDriftException::class);
        Exceptions::assertReportedCount(1);
    }

    public function test_a_fallback_never_stands_in_for_an_identifier(): void
    {
        Exceptions::fake();

        $this->assertNull($this->read(['id' => 1], self::FALLBACKS));
        Exceptions::assertReportedCount(1);
    }

    public function test_fallbacks_that_do_not_hydrate_are_reported_and_give_null(): void
    {
        Exceptions::fake();

        $this->assertNull($this->read(['id' => 1, 'size' => 2], []));
        Exceptions::assertReported(SchemaDriftException::class);
        Exceptions::assertReported(CannotCreateData::class);
        Exceptions::assertReportedCount(2);
    }

    /**
     * @param  array<string, mixed>  $response
     * @param  array<string, mixed>  $fallbacks
     */
    private function read(array $response, array $fallbacks): ?ZendeskAttachmentData
    {
        $integration = $this->createIntegration(
            providerKey: 'zendesk',
            providerClass: ZendeskProvider::class,
            credentials: ['email' => 'bob@cratchit.example', 'token' => 'fake-token'],
            metadata: ['subdomain' => 'cratchit'],
        );

        $reader = new class($integration)
        {
            use ReadsWriteResponses;

            public function __construct(private readonly Integration $integration) {}

            /**
             * @param  array<string, mixed>  $response
             * @param  array<string, mixed>  $fallbacks
             */
            public function read(array $response, array $fallbacks): ?ZendeskAttachmentData
            {
                return $this->dataFromWrite(ZendeskAttachmentData::class, $response, ['id', 'size'], $fallbacks);
            }
        };

        return $reader->read($response, $fallbacks);
    }
}
