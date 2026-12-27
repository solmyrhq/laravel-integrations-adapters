<?php

declare(strict_types=1);

namespace Integrations\Adapters\Tests\Unit\Zendesk;

use Integrations\Adapters\Tests\TestCase;
use Integrations\Adapters\Zendesk\Data\ZendeskUserData;
use PHPUnit\Framework\Attributes\DataProvider;

class ZendeskUserDataTest extends TestCase
{
    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function emails(): array
    {
        return [
            'an email address' => [['id' => 456, 'email' => 'user@test.example'], 'user@test.example'],
            'no email address' => [['id' => 456, 'email' => null], '456@zendesk.local'],
            'an empty email address' => [['id' => 456, 'email' => ''], '456@zendesk.local'],
            'no email address and an ID that is not an integer' => [['id' => '456'], '0@zendesk.local'],
            'no email address and no ID' => [[], '0@zendesk.local'],
        ];
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    #[DataProvider('emails')]
    public function test_a_user_without_an_email_address_gets_a_placeholder(array $properties, string $email): void
    {
        $this->assertSame($email, ZendeskUserData::prepareForPipeline($properties)['email']);
    }
}
