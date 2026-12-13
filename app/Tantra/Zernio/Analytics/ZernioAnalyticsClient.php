<?php

declare(strict_types=1);

namespace App\Tantra\Zernio\Analytics;

use App\Exceptions\PlatformUnavailableException;
use App\Exceptions\Social\ErrorCategory;
use App\Tantra\Zernio\ZernioPublishException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * tantra: the Zernio API v1 analytics reads (GET /analytics). Kept apart from ZernioClient so the analytics lane does
 * not edit the publishing client. The key comes from config('tantra.zernio.key') and is never logged.
 */
class ZernioAnalyticsClient
{
    /**
     * One page of an account's posts with their numbers, newest first: `posts[]` (postId, latePostId, publishedAt,
     * content, platformPostUrl, isExternal, mediaType, thumbnailUrl, analytics, platformAnalytics[]) and `pagination`.
     */
    public function accountPosts(string $accountId, string $fromDate, string $toDate, int $page, int $limit): Response
    {
        return $this->get([
            'accountId' => $accountId, 'source' => 'all', 'fromDate' => $fromDate, 'toDate' => $toDate,
            'sortBy' => 'date', 'order' => 'desc', 'page' => $page, 'limit' => $limit,
        ]);
    }

    /** One post's numbers by Zernio post id, external post id or the network's own id. 202 while Zernio syncs it. */
    public function post(string $postId, string $accountId): Response
    {
        return $this->get(['postId' => $postId, 'accountId' => $accountId]);
    }

    /** @param array<string, scalar> $query */
    private function get(array $query): Response
    {
        $key = (string) config('tantra.zernio.key');
        if ($key === '') {
            throw new ZernioPublishException('Zernio key missing. Add ZERNIO_API_KEY on the server.', ErrorCategory::Permission);
        }

        try {
            return Http::withToken($key)->acceptJson()->timeout(60)
                ->get(rtrim((string) config('tantra.zernio.url'), '/').'/analytics?'.http_build_query($query));
        } catch (ConnectionException $e) {
            throw new PlatformUnavailableException('Zernio is unreachable: '.$e->getMessage());
        }
    }
}
