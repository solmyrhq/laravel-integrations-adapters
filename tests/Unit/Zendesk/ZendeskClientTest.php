<?php

declare(strict_types=1);

namespace Integrations\Adapters\Tests\Unit\Zendesk;

use GuzzleHttp\Handler\MockHandler;
use Illuminate\Validation\ValidationException;
use Integrations\Adapters\Tests\Support\FakesZendesk;
use Integrations\Adapters\Tests\TestCase;
use Integrations\Adapters\Zendesk\Data\ZendeskUserData;
use Integrations\Adapters\Zendesk\ZendeskClient;
use Integrations\Adapters\Zendesk\ZendeskProvider;

class ZendeskClientTest extends TestCase
{
    use FakesZendesk;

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
