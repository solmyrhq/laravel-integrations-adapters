<?php

declare(strict_types=1);

namespace Integrations\Adapters\Zendesk\Resources;

use Illuminate\Support\Collection;
use Integrations\Adapters\Http\PublicUrlFetcher;
use Integrations\Adapters\Zendesk\Data\ZendeskCommentData;
use Integrations\Adapters\Zendesk\Data\ZendeskCommentPageResponse;
use Integrations\Adapters\Zendesk\ZendeskResource;

class ZendeskAttachments extends ZendeskResource
{
    public function download(string $url): ?string
    {
        return $this->executeWithErrorHandling(function () use ($url): ?string {
            $result = $this->integration
                ->at($url)
                ->get(function () use ($url): string {
                    return app(PublicUrlFetcher::class)->get($url)->body();
                });

            if (! is_string($result)) {
                return null;
            }

            return $result;
        });
    }

    /**
     * Get a fresh content_url for an attachment by fetching comments from its ticket.
     */
    public function freshUrl(int $ticketId, int $attachmentId): ?string
    {
        return $this->executeWithErrorHandling(function () use ($ticketId, $attachmentId): ?string {
            /** @var array<string, mixed> $params */
            $params = ['page[size]' => 100];
            $usedCursors = [];

            do {
                $response = $this->fetchCommentPage($ticketId, $params);

                $url = $this->findAttachmentContentUrl($response->comments, $attachmentId);
                if ($url !== null) {
                    return $url;
                }

                $cursor = $response->meta->nextCursor($usedCursors);
                if ($cursor !== null) {
                    $params['page[after]'] = $cursor;
                    $usedCursors[] = $cursor;
                }
            } while ($cursor !== null);

            return null;
        });
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function fetchCommentPage(int $ticketId, array $params): ZendeskCommentPageResponse
    {
        return $this->integration
            ->at("tickets/{$ticketId}/comments.json")
            ->as(ZendeskCommentPageResponse::class)
            ->withData($params)
            ->get(fn () => $this->sdk()->tickets($ticketId)->comments()->findAll($params));
    }

    /**
     * @param  Collection<int, ZendeskCommentData>  $comments
     */
    private function findAttachmentContentUrl(Collection $comments, int $attachmentId): ?string
    {
        foreach ($comments as $comment) {
            foreach ($comment->attachments as $attachment) {
                if ($attachment->id === $attachmentId) {
                    return $attachment->content_url;
                }
            }
        }

        return null;
    }
}
