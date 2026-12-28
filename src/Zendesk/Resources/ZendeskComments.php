<?php

declare(strict_types=1);

namespace Integrations\Adapters\Zendesk\Resources;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Integrations\Adapters\Concerns\ReadsWriteResponses;
use Integrations\Adapters\Zendesk\Data\ZendeskCommentData;
use Integrations\Adapters\Zendesk\Data\ZendeskCommentPageResponse;
use Integrations\Adapters\Zendesk\Data\ZendeskTicketIdExportResponse;
use Integrations\Adapters\Zendesk\ZendeskResource;
use InvalidArgumentException;
use stdClass;
use Throwable;
use Zendesk\API\Http;

use function Safe\json_decode;
use function Safe\json_encode;

class ZendeskComments extends ZendeskResource
{
    use ReadsWriteResponses;

    /**
     * Iterate through all comments for a ticket.
     *
     * @param  callable(ZendeskCommentData): void  $callback
     *
     * @param-immediately-invoked-callable $callback
     */
    public function list(int $ticketId, callable $callback): void
    {
        /** @var array<string, mixed> $params */
        $params = ['page[size]' => 100];
        $usedCursors = [];

        do {
            $response = $this->integration
                ->at("tickets/{$ticketId}/comments.json")
                ->as(ZendeskCommentPageResponse::class)
                ->withData($params)
                ->get(fn () => $this->sdk()->tickets($ticketId)->comments()->findAll($params));

            foreach ($response->comments as $comment) {
                $callback($comment);
            }

            $cursor = $response->meta->nextCursor($usedCursors);
            if ($cursor !== null) {
                $params['page[after]'] = $cursor;
                $usedCursors[] = $cursor;
            }
        } while ($cursor !== null);
    }

    /**
     * Find comments with ID greater than $minCommentId across recently-updated tickets.
     *
     * @param  callable(ZendeskCommentData, int): void  $callback
     *
     * @param-immediately-invoked-callable $callback
     */
    public function newerThan(int $minCommentId, callable $callback, int $lookbackDays = 7): void
    {
        if ($lookbackDays < 1) {
            throw new InvalidArgumentException("lookbackDays must be at least 1, got {$lookbackDays}.");
        }

        $ticketIds = $this->searchRecentlyUpdatedTicketIds($lookbackDays);

        foreach ($ticketIds as $ticketId) {
            $this->list($ticketId, function (ZendeskCommentData $comment) use ($minCommentId, $callback, $ticketId): void {
                if ($comment->id > $minCommentId) {
                    $callback($comment, $ticketId);
                }
            });
        }
    }

    /**
     * @return Collection<int, int>
     */
    private function searchRecentlyUpdatedTicketIds(int $lookbackDays): Collection
    {
        $cutoff = now()->subDays($lookbackDays)->format('Y-m-d');
        $params = ['filter[type]' => 'ticket', 'query' => "updated>{$cutoff}", 'page[size]' => 100];

        /** @var Collection<int, int> $ticketIds */
        $ticketIds = new Collection;
        $usedCursors = [];

        do {
            $response = $this->integration
                ->at('search/export')
                ->as(ZendeskTicketIdExportResponse::class)
                ->withData($params)
                ->get(fn (): mixed => $this->exportSearch($params));

            foreach ($response->results as $ticket) {
                $ticketIds->push($ticket->id);
            }

            $cursor = $response->meta->nextCursor($usedCursors);
            if ($cursor !== null) {
                $params['page[after]'] = $cursor;
                $usedCursors[] = $cursor;
            }
        } while ($cursor !== null);

        return $ticketIds->unique()->values();
    }

    /**
     * Uses Zendesk's search export because its normal search returns at most
     * 1,000 results.
     *
     * @param  array<string, int|string>  $params
     */
    private function exportSearch(array $params): mixed
    {
        $sdk = $this->sdk();
        $originalBasePath = $sdk->getApiBasePath();
        $sdk->setApiBasePath('api/v2/');

        try {
            return self::decodeSdkResponse(Http::send($sdk, 'search/export', ['queryParams' => $params]));
        } finally {
            $sdk->setApiBasePath($originalBasePath);
        }
    }

    /**
     * Add a public comment to a ticket. Pass `$idempotencyKey` (e.g.
     * `"comment:order-{$order->id}:zendesk"`) for at-most-once
     * execution. Zendesk doesn't natively dedupe by header, so the local
     * row in `integration_idempotency_keys` is the only protection
     * against double-posts under retry. A second call with the same key
     * throws `Integrations\Exceptions\IdempotencyConflict`.
     *
     * If Zendesk accepts the comment but its response cannot be hydrated, this
     * reports a `SchemaDriftException` and returns a comment with the response's
     * ID, the text that was sent and no attachments. `author_id` is null and
     * `audit_id` is 0 if the response has no valid value for them. `original`
     * holds the comment from the response. If the ID is missing or invalid, this
     * logs a warning and returns null. Both cases keep the idempotency key.
     */
    public function add(int $ticketId, string $comment, ?string $idempotencyKey = null): ?ZendeskCommentData
    {
        return $this->postComment($ticketId, $comment, public: true, requestData: ['comment' => $comment], idempotencyKey: $idempotencyKey);
    }

    /**
     * Add an internal (non-public) note to a ticket. Same idempotency
     * semantics and return value as add().
     */
    public function addInternalNote(int $ticketId, string $note, ?string $idempotencyKey = null): ?ZendeskCommentData
    {
        return $this->postComment($ticketId, $note, public: false, requestData: ['note' => $note], idempotencyKey: $idempotencyKey);
    }

    /**
     * @param  array<string, string>  $requestData
     */
    private function postComment(int $ticketId, string $body, bool $public, array $requestData, ?string $idempotencyKey): ?ZendeskCommentData
    {
        return $this->executeWithErrorHandling(function () use ($ticketId, $body, $public, $requestData, $idempotencyKey): ?ZendeskCommentData {
            $result = $this->integration
                ->at("tickets/{$ticketId}.json")
                ->withData($requestData)
                ->withIdempotencyKey($idempotencyKey)
                ->put(function () use ($ticketId, $body, $public): ?ZendeskCommentData {
                    $response = $this->sdk()->tickets()->update($ticketId, [
                        'comment' => [
                            'body' => $body,
                            'public' => $public,
                        ],
                    ]);

                    return $this->commentDataFromResponse($response, $body, $public);
                });

            if (! $result instanceof ZendeskCommentData) {
                Log::warning('Zendesk accepted the comment, but its response does not identify it.', ['ticket_id' => $ticketId]);

                return null;
            }

            return $result;
        });
    }

    private function commentDataFromResponse(mixed $response, string $body, bool $public): ?ZendeskCommentData
    {
        if (! $response instanceof stdClass) {
            return null;
        }

        $audit = $response->audit ?? null;
        if (! $audit instanceof stdClass) {
            return null;
        }

        $events = $audit->events ?? [];
        if (! is_array($events)) {
            return null;
        }

        foreach ($events as $event) {
            $comment = $this->commentDataFromEvent($event, $audit, $body, $public);
            if ($comment !== null) {
                return $comment;
            }
        }

        return null;
    }

    private function commentDataFromEvent(mixed $event, stdClass $audit, string $body, bool $public): ?ZendeskCommentData
    {
        if (! $event instanceof stdClass || ($event->type ?? null) !== 'Comment') {
            return null;
        }

        $commentArray = json_decode(json_encode($event), true);
        if (! is_array($commentArray)) {
            return null;
        }

        $defaultVia = ['channel' => 'api', 'source' => []];

        $commentArray['audit_id'] = $audit->id ?? $commentArray['audit_id'] ?? null;
        $auditAuthorId = $audit->author_id ?? null;
        // The audit's author can be a different person, so a null author stays null.
        if ($auditAuthorId !== null && ! array_key_exists('author_id', $commentArray)) {
            $commentArray['author_id'] = $auditAuthorId;
        }
        $commentArray['created_at'] ??= $audit->created_at ?? null;
        $commentArray['plain_body'] ??= $commentArray['body'] ?? null;
        $commentArray['metadata'] ??= self::decodeObject($audit->metadata ?? null, default: []);
        $commentArray['via'] ??= self::decodeObject($audit->via ?? null, default: $defaultVia);

        return $this->dataFromWrite(ZendeskCommentData::class, $commentArray, identifiers: ['id'], fallbacks: [
            'type' => 'Comment',
            'author_id' => self::intOrNull($commentArray['author_id'] ?? null),
            'audit_id' => self::intOrNull($commentArray['audit_id']) ?? 0,
            'body' => $body,
            'html_body' => e($body),
            'plain_body' => $body,
            'public' => $public,
            'attachments' => [],
            'via' => $defaultVia,
            'created_at' => self::timestampOrNow($commentArray['created_at']),
        ]);
    }

    private static function intOrNull(mixed $value): ?int
    {
        if (! is_int($value)) {
            return null;
        }

        return $value;
    }

    private static function timestampOrNow(mixed $value): Carbon
    {
        if (! is_string($value)) {
            return now();
        }

        try {
            return Carbon::createFromFormat(DATE_ATOM, $value) ?? now();
        } catch (Throwable) {
            return now();
        }
    }

    /**
     * @param  array<string, mixed>  $default
     */
    private static function decodeObject(mixed $value, array $default): mixed
    {
        if (! is_object($value)) {
            return $default;
        }

        return json_decode(json_encode($value), true);
    }
}
