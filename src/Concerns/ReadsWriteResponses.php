<?php

declare(strict_types=1);

namespace Integrations\Adapters\Concerns;

use Illuminate\Support\Arr;
use Integrations\Exceptions\SchemaDriftException;
use Spatie\LaravelData\Data;
use Throwable;

/**
 * Builds the object that a method returns after a provider creates something.
 * Never throws, because a caller that retried the write would create a duplicate.
 *
 * Do not use this for updates: the object can hold neutral values, such as 0 or
 * an empty string, and a caller that saved them would overwrite good data.
 */
trait ReadsWriteResponses
{
    /**
     * Hydrates `$class` from the response. If that fails, this reports a
     * `SchemaDriftException` and builds the object from `$fallbacks` and the
     * response's `$identifiers`, with the response in `original`. Returns null if
     * an identifier is missing or not an integer, or if the fallbacks cannot be
     * hydrated.
     *
     * @template T of Data
     *
     * @param  class-string<T>  $class
     * @param  non-empty-list<string>  $identifiers  the properties that must come from the response, all integers
     * @param  array<string, mixed>  $fallbacks  the values that were sent, and a neutral value for each other required property
     * @return T|null
     */
    private function dataFromWrite(string $class, mixed $response, array $identifiers, array $fallbacks): ?Data
    {
        if ($response === null) {
            return null;
        }

        try {
            return $class::from($response);
        } catch (Throwable $e) {
            report(new SchemaDriftException($this->integration, $class, $response, 'live', $e));
        }

        if (! is_array($response)) {
            return null;
        }

        $identity = array_filter(Arr::only($response, $identifiers), is_int(...));
        if (count($identity) !== count($identifiers)) {
            return null;
        }

        try {
            $data = $class::factory()->withoutValidation()->from([...$fallbacks, ...$identity, 'original' => $response]);
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        if (! $data instanceof $class) {
            return null;
        }

        return $data;
    }
}
