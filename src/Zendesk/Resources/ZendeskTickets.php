<?php

declare(strict_types=1);

namespace Integrations\Adapters\Zendesk\Resources;

use Illuminate\Support\Collection;
use Integrations\Adapters\Zendesk\Data\ZendeskIncrementalTicketResponse;
use Integrations\Adapters\Zendesk\Data\ZendeskSearchResponse;
use Integrations\Adapters\Zendesk\Data\ZendeskTicketData;
use Integrations\Adapters\Zendesk\Data\ZendeskUserData;
use Integrations\Adapters\Zendesk\Enums\ZendeskStatus;
use Integrations\Adapters\Zendesk\ZendeskResource;
use stdClass;
use Zendesk\API\Http;

class ZendeskTickets extends ZendeskResource
{
    public function get(int $ticketId): ?ZendeskTicketData
    {
        return $this->executeWithErrorHandling(function () use ($ticketId): ZendeskTicketData {
            return $this->integration
                ->at("tickets/{$ticketId}.json")
                ->as(ZendeskTicketData::class)
                ->get(function () use ($ticketId): ?stdClass {
                    $response = $this->sdk()->tickets()->find($ticketId);

                    return self::objectOrNull($response->ticket ?? null);
                });
        });
    }

    /**
     * Close a ticket. Pass `$idempotencyKey` (e.g. `"close-ticket:{$ticketId}"`)
     * for at-most-once execution. Zendesk doesn't natively dedupe by
     * header, so the local row in `integration_idempotency_keys` is the
     * only protection against double-close under retry. A second call
     * with the same key throws `Integrations\Exceptions\IdempotencyConflict`.
     */
    public function close(int $ticketId, ?string $idempotencyKey = null): ?ZendeskTicketData
    {
        return $this->executeWithErrorHandling(function () use ($ticketId, $idempotencyKey): ZendeskTicketData {
            return $this->integration
                ->at("tickets/{$ticketId}.json")
                ->as(ZendeskTicketData::class)
                ->withData(['status' => ZendeskStatus::Solved->value])
                ->withIdempotencyKey($idempotencyKey)
                ->put(function () use ($ticketId): ?stdClass {
                    $response = $this->sdk()->tickets()->update($ticketId, ['status' => ZendeskStatus::Solved->value]);

                    return self::objectOrNull($response->ticket ?? null);
                });
        });
    }

    /**
     * Reopen a ticket. Same idempotency semantics as close().
     */
    public function reopen(int $ticketId, ?string $idempotencyKey = null): ?ZendeskTicketData
    {
        return $this->executeWithErrorHandling(function () use ($ticketId, $idempotencyKey): ZendeskTicketData {
            return $this->integration
                ->at("tickets/{$ticketId}.json")
                ->as(ZendeskTicketData::class)
                ->withData(['status' => ZendeskStatus::Open->value])
                ->withIdempotencyKey($idempotencyKey)
                ->put(function () use ($ticketId): ?stdClass {
                    $response = $this->sdk()->tickets()->update($ticketId, ['status' => ZendeskStatus::Open->value]);

                    return self::objectOrNull($response->ticket ?? null);
                });
        });
    }

    /**
     * Iterate through all tickets and call the callback for each.
     *
     * @param  callable(object): void  $callback
     *
     * @param-immediately-invoked-callable $callback
     */
    public function list(callable $callback): void
    {
        $this->integration
            ->at('tickets.json')
            ->get(function () use ($callback): void {
                $iterator = $this->sdk()->tickets()->iterator();

                foreach ($iterator as $ticket) {
                    if (is_object($ticket)) {
                        $callback($ticket);
                    }
                }
            });
    }

    /**
     * Get tickets modified since a specific time (incremental sync).
     * Uses the Ticket Export API with sideloading for efficiency.
     *
     * @param  callable(ZendeskTicketData, ZendeskUserData|null): void  $callback
     *
     * @param-immediately-invoked-callable $callback
     */
    public function since(\DateTimeInterface $startTime, callable $callback): void
    {
        $timestamp = $startTime->getTimestamp();
        $originalBasePath = $this->sdk()->getApiBasePath();

        try {
            do {
                $this->sdk()->setApiBasePath('api/v2/');

                $response = $this->integration
                    ->at("incremental/tickets.json?start_time={$timestamp}")
                    ->as(ZendeskIncrementalTicketResponse::class)
                    ->withData(['start_time' => $timestamp])
                    ->get(fn () => self::decodeSdkResponse(Http::send(
                        $this->sdk(),
                        'incremental/tickets.json',
                        [
                            'queryParams' => [
                                'start_time' => $timestamp,
                                'include' => 'users',
                            ],
                        ]
                    )));

                if ($response->tickets->isEmpty()) {
                    break;
                }

                $this->dispatchTickets($response->tickets, $response->users->keyBy('id'), $callback);

                $newTimestamp = $response->nextTimestamp();

                if ($newTimestamp !== null && $newTimestamp > $timestamp) {
                    $timestamp = $newTimestamp;
                } else {
                    break;
                }
            } while (true);
        } finally {
            $this->sdk()->setApiBasePath($originalBasePath);
        }
    }

    /**
     * Get tickets with ID greater than the specified minimum.
     * Fetches recent tickets via Search API and filters locally by ID.
     *
     * @param  callable(ZendeskTicketData, ZendeskUserData|null): void  $callback
     *
     * @param-immediately-invoked-callable $callback
     */
    public function newerThan(int $minId, callable $callback): void
    {
        $page = 1;
        $originalBasePath = $this->sdk()->getApiBasePath();

        try {
            do {
                $this->sdk()->setApiBasePath('api/v2/');

                $response = $this->integration
                    ->at("search.json?page={$page}")
                    ->as(ZendeskSearchResponse::class)
                    ->withData(['min_id' => $minId, 'page' => $page])
                    ->get(fn () => self::decodeSdkResponse(Http::send(
                        $this->sdk(),
                        'search.json',
                        [
                            'queryParams' => [
                                'query' => 'type:ticket',
                                'sort_by' => 'created_at',
                                'sort_order' => 'desc',
                                'page' => $page,
                                'include' => 'tickets(users)',
                            ],
                        ]
                    )));

                $users = $response->users->keyBy('id');

                $this->dispatchTicketsNewerThan($response->results, $users, $minId, $callback);

                $hasNextPage = $response->next_page !== null;
                $page++;
            } while ($hasNextPage);
        } finally {
            $this->sdk()->setApiBasePath($originalBasePath);
        }
    }

    /**
     * @param  Collection<int, ZendeskTicketData>  $tickets
     * @param  Collection<int|string, ZendeskUserData>  $users
     * @param  callable(ZendeskTicketData, ZendeskUserData|null): void  $callback
     *
     * @param-immediately-invoked-callable $callback
     */
    private function dispatchTickets(Collection $tickets, Collection $users, callable $callback): void
    {
        foreach ($tickets as $ticket) {
            $callback($ticket, self::requesterOf($ticket, $users));
        }
    }

    /**
     * @param  Collection<int, ZendeskTicketData>  $tickets
     * @param  Collection<int|string, ZendeskUserData>  $users
     * @param  callable(ZendeskTicketData, ZendeskUserData|null): void  $callback
     *
     * @param-immediately-invoked-callable $callback
     */
    private function dispatchTicketsNewerThan(Collection $tickets, Collection $users, int $minId, callable $callback): void
    {
        foreach ($tickets as $ticket) {
            if ($ticket->id <= $minId) {
                continue;
            }

            $callback($ticket, self::requesterOf($ticket, $users));
        }
    }

    /**
     * @param  Collection<int|string, ZendeskUserData>  $users
     */
    private static function requesterOf(ZendeskTicketData $ticket, Collection $users): ?ZendeskUserData
    {
        $user = $users[$ticket->requester_id] ?? null;

        if (! $user instanceof ZendeskUserData) {
            return null;
        }

        return $user;
    }

    private static function objectOrNull(mixed $value): ?stdClass
    {
        if (! $value instanceof stdClass) {
            return null;
        }

        return $value;
    }
}
