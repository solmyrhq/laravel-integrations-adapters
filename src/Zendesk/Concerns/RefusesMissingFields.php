<?php

declare(strict_types=1);

namespace Integrations\Adapters\Zendesk\Concerns;

use InvalidArgumentException;

trait RefusesMissingFields
{
    /**
     * Throws if a field is missing. Whatever the validation strategy,
     * laravel-data would set a missing nullable property to null, and a caller
     * could not tell it from a null that Zendesk sent.
     *
     * @param  array<mixed>  $properties
     * @param  non-empty-list<string>  $names
     */
    private static function refuseMissing(array $properties, array $names): void
    {
        foreach ($names as $name) {
            if (! array_key_exists($name, $properties)) {
                throw new InvalidArgumentException(sprintf('%s needs the field %s. It can be null, but it must be there.', self::class, $name));
            }
        }
    }
}
