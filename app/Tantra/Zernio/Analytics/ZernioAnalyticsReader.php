<?php

declare(strict_types=1);

namespace App\Tantra\Zernio\Analytics;

use App\Enums\SocialAccount\Platform;
use App\Exceptions\Analytics\AnalyticsCollectionException;
use App\Models\SocialAccount;
use App\Support\Analytics\RetryAfter;
use App\Tantra\Analytics\Collectors\UnipileLinkedInReader;
use App\Tantra\Analytics\Collectors\ZernioPageReader;
use App\Tantra\Zernio\ZernioAccounts;
use App\Tantra\Zernio\ZernioClient;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * tantra: reads a Zernio channel's numbers for the upstream Insights jobs (Zernio P3).
 *
 * Zernio asks integrations not to poll per post, so a channel costs one list read per page (GET /analytics?accountId=)
 * and every post's numbers on that page are kept for the metrics run, which then reads nothing more. An X channel's
 * pages and numbers are kept for most of a day: Zernio passes X reads on at cost, and the CRM charges 8 credits a read.
 * A 402 (no analytics on the Zernio plan) pauses every Zernio analytics read for a day, shared with the LinkedIn page
 * collectors and tantra:collect-metrics.
 */
class ZernioAnalyticsReader
{
    public const string FOLLOWERS = 'tantra:zernio-analytics:followers:';

    public const string NUMBERS = 'tantra:zernio-analytics:post:';

    public const string PAGE = 'tantra:zernio-analytics:page:';

    /** Zernio reads at most 366 days per list request. */
    public const int MAX_DAYS = 365;

    public function __construct(
        private readonly ZernioAnalyticsClient $analytics,
        private readonly ZernioClient $zernio,
    ) {}

    /** @throws AnalyticsCollectionException */
    public function accountId(SocialAccount $channel): string
    {
        if (! ZernioClient::configured()) {
            throw new AnalyticsCollectionException('permission', 'Zernio is not set up on the server, so this channel\'s numbers cannot be read.');
        }

        $id = ZernioAccounts::accountId($channel);
        if ($id === '') {
            throw new AnalyticsCollectionException('permission', 'This channel has no Zernio account.');
        }

        return $id;
    }

    /** The channel's followers from Zernio's account list, kept 6 hours. */
    public function followers(SocialAccount $channel): int
    {
        $accountId = $this->accountId($channel);
        $key = self::FOLLOWERS.$accountId;

        $followers = Cache::remember($key, now()->addHours(6), function () use ($accountId): ?int {
            $response = $this->call(fn (): Response => $this->zernio->account($accountId), 'Zernio account read');
            $account = collect((array) $response->json('accounts'))
                ->first(fn (mixed $a): bool => is_array($a) && (string) ($a['_id'] ?? $a['id'] ?? '') === $accountId);
            $value = is_array($account) ? ($account['followersCount'] ?? $account['followerCount'] ?? null) : null;

            return is_numeric($value) ? (int) $value : null;
        });

        if ($followers === null) {
            Cache::forget($key);

            throw AnalyticsCollectionException::malformed('missing follower metric');
        }

        return $followers;
    }

    /**
     * One page of the channel's posts, newest first, each with its numbers. Every post's numbers are kept for the
     * metrics run under each id it goes by (Zernio's post id, the external post id and the network's own id).
     *
     * @return array{posts: list<array<string, mixed>>, pages: int}
     */
    public function page(SocialAccount $channel, int $page, int $limit, CarbonImmutable $cutoff): array
    {
        $accountId = $this->accountId($channel);
        $this->assertNotPaused();

        $today = CarbonImmutable::now('UTC');
        $from = $cutoff->max($today->subDays(self::MAX_DAYS))->toDateString();
        $key = self::PAGE."{$accountId}:{$from}:{$page}:{$limit}";

        $body = Cache::get($key);
        if (! is_array($body)) {
            $response = $this->call(fn (): Response => $this->analytics->accountPosts($accountId, $from, $today->toDateString(), $page, $limit), 'Zernio analytics list read');
            $body = [
                'posts' => array_values(array_filter((array) $response->json('posts'), 'is_array')),
                'pages' => (int) $response->json('pagination.pages', $page),
            ];
            Cache::put($key, $body, $this->listTtl($channel));
        }

        foreach ($body['posts'] as $post) {
            $entry = self::entry($post, $accountId);
            foreach (self::ids($post, $entry) as $id) {
                Cache::put(self::NUMBERS."{$accountId}:{$id}", $entry, $this->numbersTtl($channel));
            }
        }

        return $body;
    }

    /**
     * One post's entry for this account: analytics, platformPostId, platformPostUrl, syncStatus, errorCode. From the
     * last list read when it is kept, else one lookup by id (kept the same time).
     *
     * @return array<string, mixed>
     */
    public function numbers(SocialAccount $channel, string $remoteId): array
    {
        $accountId = $this->accountId($channel);
        $key = self::NUMBERS."{$accountId}:{$remoteId}";

        $kept = Cache::get($key);
        if (is_array($kept)) {
            return $kept;
        }

        $this->assertNotPaused();
        $response = $this->call(fn (): Response => $this->analytics->post($remoteId, $accountId), 'Zernio post analytics read');

        if ($response->status() === 202) {
            throw new AnalyticsCollectionException('transient', 'Zernio is still reading this post\'s numbers.', CarbonImmutable::now('UTC')->addHour());
        }

        $entry = self::entry((array) $response->json(), $accountId);
        Cache::put($key, $entry, $this->numbersTtl($channel));

        return $entry;
    }

    /**
     * The account's own platformAnalytics entry of a post, falling back to the post's own fields (a post published to
     * one account, or an external post).
     *
     * @param  array<string, mixed>  $post
     * @return array<string, mixed>
     */
    public static function entry(array $post, string $accountId): array
    {
        $own = collect((array) ($post['platformAnalytics'] ?? []))->first(fn (mixed $p): bool => is_array($p)
            && (string) (is_array($p['accountId'] ?? null) ? ($p['accountId']['_id'] ?? '') : ($p['accountId'] ?? '')) === $accountId);
        $own = is_array($own) ? $own : [];

        return [
            'analytics' => (array) ($own['analytics'] ?? $post['analytics'] ?? []),
            'platformPostId' => $own['platformPostId'] ?? null,
            'platformPostUrl' => $own['platformPostUrl'] ?? $post['platformPostUrl'] ?? null,
            'syncStatus' => $own['syncStatus'] ?? $post['syncStatus'] ?? null,
            'errorCode' => $own['errorCode'] ?? null,
        ];
    }

    /**
     * Every id a post goes by. Zernio's own post id comes first: it is what ZernioPublisher keeps as the Engine post's
     * platform_post_id, so the Engine's posts link to their numbers.
     *
     * @param  array<string, mixed>  $post
     * @param  array<string, mixed>  $entry
     * @return list<string>
     */
    public static function ids(array $post, array $entry): array
    {
        return array_values(array_unique(array_filter(
            [$post['latePostId'] ?? null, $post['postId'] ?? $post['_id'] ?? null, $entry['platformPostId'] ?? null],
            fn (mixed $id): bool => is_string($id) && $id !== '',
        )));
    }

    public static function isX(SocialAccount $channel): bool
    {
        return $channel->platform === Platform::X;
    }

    private function listTtl(SocialAccount $channel): CarbonImmutable
    {
        return CarbonImmutable::now()->addHours(self::isX($channel) ? 20 : 1);
    }

    private function numbersTtl(SocialAccount $channel): CarbonImmutable
    {
        return CarbonImmutable::now()->addHours(self::isX($channel) ? 23 : 6);
    }

    private function assertNotPaused(): void
    {
        if (Cache::has(ZernioPageReader::ADD_ON_PAUSE)) {
            throw new AnalyticsCollectionException('permission', 'Zernio analytics need its analytics add-on.');
        }
    }

    /**
     * @param  Closure(): Response  $request
     *
     * @throws AnalyticsCollectionException
     */
    private function call(Closure $request, string $operation): Response
    {
        try {
            $response = $request();
        } catch (Throwable $e) {
            throw UnipileLinkedInReader::unreachable('Zernio', $e);
        }

        if ($response->successful()) {
            return $response;
        }

        $status = $response->status();
        if ($status === 402) {
            Cache::put(ZernioPageReader::ADD_ON_PAUSE, true, now()->addDay());

            throw new AnalyticsCollectionException('permission', 'Zernio analytics need its analytics add-on.');
        }

        $category = match (true) {
            $status === 429 => 'rate_limited',
            $status === 401 => 'authentication',
            in_array($status, [403, 404, 410, 424], true) => 'permission',
            $status >= 500 => 'transient',
            default => 'malformed',
        };

        throw new AnalyticsCollectionException($category, "{$operation} failed with HTTP {$status}", RetryAfter::from($response));
    }
}
