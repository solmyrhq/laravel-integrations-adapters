<?php

declare(strict_types=1);

namespace Integrations\Adapters\GitHub\Resources;

use Github\Exception\RuntimeException;
use Github\ResultPager;
use Integrations\Adapters\Concerns\ReadsWriteResponses;
use Integrations\Adapters\GitHub\Data\GitHubEventData;
use Integrations\Adapters\GitHub\Data\GitHubIssueData;
use Integrations\Adapters\GitHub\Enums\GitHubIssueStateReason;
use Integrations\Adapters\GitHub\GitHubResource;
use Integrations\Exceptions\IdempotencyConflict;
use Integrations\RequestContext;

class GitHubIssues extends GitHubResource
{
    use ReadsWriteResponses;

    /**
     * Create a new GitHub issue.
     *
     * Pass `$idempotencyKey` (e.g. `"open-issue:order-{$order->id}"`)
     * for at-most-once execution: the package writes a row in
     * `integration_idempotency_keys` before the call fires and throws
     * {@see IdempotencyConflict} on a second
     * call with the same key. GitHub itself doesn't natively dedupe by
     * the header, so the local row is the only protection here. Pass
     * `null` (the default) to skip idempotency entirely.
     *
     * If GitHub creates the issue but its response cannot be hydrated, this
     * reports a `SchemaDriftException` and returns an issue with the response's
     * ID and number, the values that were sent, an empty author and empty URLs.
     * `original` holds the response. If the ID or number is missing or invalid,
     * this throws an exception. Both cases keep the idempotency key.
     *
     * @param  array<string>  $labels
     */
    public function create(
        string $title,
        string $body,
        array $labels = [],
        ?string $idempotencyKey = null,
    ): GitHubIssueData {
        try {
            $params = [
                'title' => $title,
                'body' => $body,
            ];

            if ($labels !== []) {
                $params['labels'] = $labels;
            }

            $response = $this->integration
                ->at("repos/{$this->owner()}/{$this->repo()}/issues")
                ->withData($params)
                ->withIdempotencyKey($idempotencyKey)
                ->post(function (RequestContext $ctx) use ($params): mixed {
                    $issue = $this->getIssueApi()->create($this->owner(), $this->repo(), $params);
                    $this->reportGitHubMetadata($ctx);

                    return $issue;
                });

            $issue = $this->dataFromWrite(GitHubIssueData::class, $response, identifiers: ['id', 'number'], fallbacks: [
                'node_id' => '',
                'url' => '',
                'html_url' => '',
                'title' => $title,
                'body' => $body,
                'state' => 'open',
                'labels' => array_map(static fn (string $label): array => ['name' => $label], array_values($labels)),
                'user' => self::UNKNOWN_USER,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($issue === null) {
                throw new RuntimeException('GitHub created the issue, but its response does not identify it.');
            }

            return $issue;
        } catch (\Throwable $e) {
            if (str_contains($e->getMessage(), 'permission to create labels') && $labels !== []) {
                $labelList = implode(', ', array_map(fn (string $l): string => "\"{$l}\"", $labels));
                $code = 0;
                if (is_int($e->getCode())) {
                    $code = $e->getCode();
                }

                throw new RuntimeException(
                    $e->getMessage()." Labels requested: [{$labelList}]",
                    $code,
                    $e
                );
            }
            throw $e;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(int $issueNumber): ?array
    {
        /** @var array<string, mixed>|null */
        return $this->executeWithErrorHandling(fn () => $this->integration
            ->at("repos/{$this->owner()}/{$this->repo()}/issues/{$issueNumber}")
            ->get(function (RequestContext $ctx) use ($issueNumber): array {
                $issue = $this->getIssueApi()->show($this->owner(), $this->repo(), $issueNumber);
                $this->reportGitHubMetadata($ctx);

                return $issue;
            }));
    }

    public function close(int $issueNumber, ?GitHubIssueStateReason $stateReason = null, ?string $idempotencyKey = null): ?GitHubIssueData
    {
        if ($stateReason === GitHubIssueStateReason::Reopened) {
            throw new \DomainException('Cannot close an issue with state_reason "reopened".');
        }

        return $this->executeWithErrorHandling(function () use ($issueNumber, $stateReason, $idempotencyKey): GitHubIssueData {
            $params = ['state' => 'closed'];

            if ($stateReason !== null) {
                $params['state_reason'] = $stateReason->value;
            }

            /** @var array<string, mixed> $response */
            $response = $this->integration
                ->at("repos/{$this->owner()}/{$this->repo()}/issues/{$issueNumber}")
                ->withData($params)
                ->withIdempotencyKey($idempotencyKey)
                ->patch(function (RequestContext $ctx) use ($issueNumber, $params): array {
                    $issue = $this->getIssueApi()->update($this->owner(), $this->repo(), $issueNumber, $params);
                    $this->reportGitHubMetadata($ctx);

                    return $issue;
                });

            return GitHubIssueData::from($response);
        });
    }

    public function reopen(int $issueNumber, ?string $idempotencyKey = null): ?GitHubIssueData
    {
        return $this->executeWithErrorHandling(function () use ($issueNumber, $idempotencyKey): GitHubIssueData {
            /** @var array<string, mixed> $response */
            $response = $this->integration
                ->at("repos/{$this->owner()}/{$this->repo()}/issues/{$issueNumber}")
                ->withData(['state' => 'open'])
                ->withIdempotencyKey($idempotencyKey)
                ->patch(function (RequestContext $ctx) use ($issueNumber): array {
                    $issue = $this->getIssueApi()->update($this->owner(), $this->repo(), $issueNumber, ['state' => 'open']);
                    $this->reportGitHubMetadata($ctx);

                    return $issue;
                });

            return GitHubIssueData::from($response);
        });
    }

    /**
     * Edit an existing issue's title and/or body.
     *
     * Pass `$title` and/or `$body`; at least one must be non-null. A PATCH
     * with nothing to change is a programmer error, not a no-op, so it throws
     * rather than firing a wasted request. `$idempotencyKey` behaves exactly
     * as on {@see create()}.
     */
    public function update(
        int $issueNumber,
        ?string $title = null,
        ?string $body = null,
        ?string $idempotencyKey = null,
    ): ?GitHubIssueData {
        if ($title === null && $body === null) {
            throw new \InvalidArgumentException('update() requires a title and/or body to change.');
        }

        return $this->executeWithErrorHandling(function () use ($issueNumber, $title, $body, $idempotencyKey): GitHubIssueData {
            $params = [];

            if ($title !== null) {
                $params['title'] = $title;
            }

            if ($body !== null) {
                $params['body'] = $body;
            }

            /** @var array<string, mixed> $response */
            $response = $this->integration
                ->at("repos/{$this->owner()}/{$this->repo()}/issues/{$issueNumber}")
                ->withData($params)
                ->withIdempotencyKey($idempotencyKey)
                ->patch(function (RequestContext $ctx) use ($issueNumber, $params): array {
                    $issue = $this->getIssueApi()->update($this->owner(), $this->repo(), $issueNumber, $params);
                    $this->reportGitHubMetadata($ctx);

                    return $issue;
                });

            return GitHubIssueData::from($response);
        });
    }

    /**
     * Get issues updated since a specific time.
     *
     * @param  callable(array<string, mixed>): void  $callback
     *
     * @param-immediately-invoked-callable $callback
     */
    public function since(\DateTimeInterface $since, callable $callback): void
    {
        $page = 1;
        $perPage = 100;

        do {
            /** @var list<array<string, mixed>> $issues */
            $issues = $this->integration
                ->at("repos/{$this->owner()}/{$this->repo()}/issues?page={$page}")
                ->withData(['since' => $since->format('c'), 'page' => $page])
                ->get(function (RequestContext $ctx) use ($since, $perPage, $page): array {
                    $result = $this->getIssueApi()
                        ->configure('full')
                        ->all(
                            $this->owner(),
                            $this->repo(),
                            [
                                'state' => 'all',
                                'since' => $since->format('c'),
                                'sort' => 'updated',
                                'direction' => 'desc',
                                'per_page' => $perPage,
                                'page' => $page,
                            ]
                        );
                    $this->reportGitHubMetadata($ctx);

                    return $result;
                });

            if ($issues === []) {
                break;
            }

            foreach ($issues as $issue) {
                if (array_key_exists('pull_request', $issue)) {
                    continue;
                }

                $callback($issue);
            }

            $page++;
        } while (count($issues) === $perPage);
    }

    /**
     * Get timeline events for an issue.
     *
     * @param  callable(GitHubEventData): void  $callback
     *
     * @param-immediately-invoked-callable $callback
     */
    public function timeline(int $issueNumber, callable $callback): void
    {
        $pager = new ResultPager($this->sdk(), 100);
        $page = 1;

        /** @var list<array<string, mixed>> $timeline */
        $timeline = $this->integration
            ->at("repos/{$this->owner()}/{$this->repo()}/issues/{$issueNumber}/timeline?page={$page}")
            ->withData(['issue_number' => $issueNumber, 'page' => $page])
            ->get(function (RequestContext $ctx) use ($pager, $issueNumber): array {
                $result = $pager->fetch($this->getIssueApi()->timeline(), 'all', [$this->owner(), $this->repo(), $issueNumber]);
                $this->reportGitHubMetadata($ctx);

                return $result;
            });

        foreach ($timeline as $event) {
            $callback(GitHubEventData::from($event));
        }

        while ($pager->hasNext()) {
            $page++;

            /** @var list<array<string, mixed>> $timeline */
            $timeline = $this->integration
                ->at("repos/{$this->owner()}/{$this->repo()}/issues/{$issueNumber}/timeline?page={$page}")
                ->withData(['issue_number' => $issueNumber, 'page' => $page])
                ->get(function (RequestContext $ctx) use ($pager): array {
                    $result = $pager->fetchNext();
                    $this->reportGitHubMetadata($ctx);

                    return $result;
                });

            foreach ($timeline as $event) {
                $callback(GitHubEventData::from($event));
            }
        }
    }
}
