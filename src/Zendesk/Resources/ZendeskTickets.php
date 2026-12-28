<?php

declare(strict_types=1);

namespace Integrations\Adapters\Zendesk\Resources;

use Illuminate\Support\Collection;
use Integrations\Adapters\Zendesk\Data\ZendeskIncrementalTicketResponse;
use Integrations\Adapters\Zendesk\Data\ZendeskTicketData;
use Integrations\Adapters\Zendesk\Data\ZendeskTicketIdListResponse;
use Integrations\Adapters\Zendesk\Data\ZendeskTicketIdSearchResponse;
use Integrations\Adapters\Zendesk\Data\ZendeskTicketListResponse;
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
     * Get tickets with an ID greater than `$minId`, in ascending order of ID.
     *
     * Sends one request for every 100 IDs, including IDs that have no ticket.
     * If the newest ID is 1,000,000, a `$minId` of 0 takes about 10,000
     * requests.
     *
     * Can miss an archived ticket that has a higher ID than every ticket Zendesk
     * lists and comes after a gap of at least 100 IDs with no ticket. This
     * happens if the ticket was imported with an old creation date or if
     * Zendesk's search has not indexed it yet. A later call finds it once
     * Zendesk lists a ticket with a higher ID.
     *
     * If a request fails, this throws. The callback has then received every
     * ticket from the earlier requests, so pass the highest ID it received as
     * `$minId` to continue. A ticket with a lower ID can appear later, because
     * Zendesk can assign an ID before the ticket exists. To find such tickets,
     * start a little lower and skip the tickets that you already have.
     *
     * @param  callable(ZendeskTicketData, ZendeskUserData|null): void  $callback
     *
     * @param-immediately-invoked-callable $callback
     */
    public function newerThan(int $minId, callable $callback): void
    {
        // Zendesk does not list archived tickets, and new tickets can take a few minutes to appear in its search.
        $newestId = max($this->newestListedTicketId(), $this->newestTicketIdInSearch());
        $lastId = max($minId, 0);

        do {
            $ids = range($lastId + 1, $lastId + 100);
            $lastId += 100;

            $response = $this->integration
                ->at('tickets/show_many.json')
                ->as(ZendeskTicketListResponse::class)
                ->withData(['ids' => implode(',', $ids), 'include' => 'users'])
                ->get(fn () => $this->sdk()->tickets()->findMany($ids, ['include' => ['users']]));

            // Ends the loop when a test's fake always returns the same ticket.
            $tickets = $response->tickets->whereIn('id', $ids)->sortBy('id');

            $this->dispatchTickets($tickets, $response->users->keyBy('id'), $callback);
        } while ($tickets->isNotEmpty() || $lastId < $newestId);
    }

    /**
     * Returns 0 if Zendesk lists no tickets.
     */
    private function newestListedTicketId(): int
    {
        // By default, Zendesk lists only the tickets that human agents handled.
        $params = ['sort' => '-id', 'page[size]' => 1, 'support_type_scope' => 'all'];

        $response = $this->integration
            ->at('tickets.json?sort=-id')
            ->as(ZendeskTicketIdListResponse::class)
            ->withData($params)
            ->get(fn () => $this->sdk()->tickets()->findAll($params));

        return $response->tickets->first()->id ?? 0;
    }

    /**
     * Returns 0 if the search finds no tickets.
     */
    private function newestTicketIdInSearch(): int
    {
        $query = 'type:ticket';
        $params = ['sort_by' => 'created_at', 'sort_order' => 'desc', 'per_page' => 1];

        $response = $this->integration
            ->at('search.json')
            ->as(ZendeskTicketIdSearchResponse::class)
            ->withData(['query' => $query, ...$params])
            ->get(fn () => $this->sdk()->search()->find($query, $params));

        return $response->results->first()->id ?? 0;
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
     * @param  Collection<int|string, ZendeskUserData>  $users
     */
    private static function requesterOf(ZendeskTicketData $ticket, Collection $users): ?ZendeskUserData
    {
        if ($ticket->requester_id === null) {
            return null;
        }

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
