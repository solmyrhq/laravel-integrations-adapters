<?php

declare(strict_types=1);

namespace Integrations\Adapters\Tests\Unit\Zendesk;

use Integrations\Adapters\Tests\TestCase;
use Integrations\Adapters\Zendesk\Data\ZendeskPhotoData;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\LaravelData\Support\Creation\ValidationStrategy;

class ZendeskPhotoDataTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function fakeImage(int $id): array
    {
        return [
            'id' => $id,
            'url' => "https://acme.zendesk.com/api/v2/attachments/{$id}.json",
            'file_name' => 'photo.svg',
            'content_url' => "https://acme.zendesk.com/system/photos/{$id}/photo.svg",
            'mapped_content_url' => "https://acme.zendesk.com/system/photos/{$id}/photo.svg",
            'content_type' => 'image/svg+xml',
            'size' => 12,
            'width' => 80,
            'height' => 60,
            'inline' => false,
            'deleted' => false,
        ];
    }

    public function test_a_photo_and_its_thumbnails_can_have_an_unknown_size(): void
    {
        $unknown = ['width' => null, 'height' => null];

        $photo = ZendeskPhotoData::from([...$this->fakeImage(1), ...$unknown, 'thumbnails' => [[...$this->fakeImage(2), ...$unknown], $this->fakeImage(3)]]);

        $this->assertNull($photo->width);
        $this->assertNull($photo->height);
        $this->assertSame([null, 80], $photo->thumbnails->pluck('width')->all());
        $this->assertSame([null, 60], $photo->thumbnails->pluck('height')->all());
    }

    #[TestWith(['width'])]
    #[TestWith(['height'])]
    public function test_a_photo_and_its_thumbnails_must_say_that_the_size_is_unknown(string $property): void
    {
        $image = $this->fakeImage(1);
        unset($image[$property]);

        foreach ([ValidationStrategy::Always, ValidationStrategy::OnlyRequests] as $strategy) {
            config(['data.validation_strategy' => $strategy->value]);

            $this->assertThrows(fn () => ZendeskPhotoData::from($image), \Exception::class, $property);
            $this->assertThrows(fn () => ZendeskPhotoData::from([...$this->fakeImage(1), 'thumbnails' => [$image]]), \Exception::class, $property);
        }
    }
}
