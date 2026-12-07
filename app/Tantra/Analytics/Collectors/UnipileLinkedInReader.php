<?php

declare(strict_types=1);

namespace App\Tantra\Analytics\Collectors;

use App\Enums\SocialAccount\Platform;
use App\Enums\SocialAccount\Status;
use App\Exceptions\Analytics\AnalyticsCollectionException;
use App\Exceptions\PlatformUnavailableException;
use App\Models\AnalyticsPublication;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Support\Analytics\RetryAfter;
use App\Tantra\Boost\Boost;
use App\Tantra\Boost\MemberProfile;
use App\Tantra\Review\Models\WorkspaceSettings;
use App\Tantra\Unipile\UnipileClient;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * tantra: reads a LinkedIn profile's numbers through Unipile for the upstream
 * Insights collectors (PRD 25.7). A Unipile LinkedIn channel is read through its
 * own account (platform_user_id); an OAuth LinkedIn channel, whose grant has no
 * analytics scope, through the workspace review owner's matched Unipile account.
 *
 * Unipile limits users/me and LinkedIn watches volume, so every read is cached:
 * the profile for 6 hours (or the identity sync's follower count when it is a
 * day old at most) and each page of the post list for an hour, shared by the
 * discovery and every post's metrics read.
 */
class UnipileLinkedInReader
{
    public const int PAGE_SIZE = 50;

    public const int POSTS_TTL_MINUTES = 60;

    public const int PROFILE_TTL_HOURS = 6;

    /** How far a metrics read pages back through the list to find one post. */
    public const int MAX_PAGES = 6;

    /** @var array<string, array<string, string>> per channel: every key one of our posts is known by => its platform_post_id */
    private array $keys = [];

    /** @var array<string, list<array{urn: string, remote: string, published_at: ?CarbonImmutable}>> */
    private array $urnPosts = [];

    public function __construct(private readonly UnipileClient $unipile) {}

    /** Separates the reading session, the member read and their handle in a read through a teammate's session. */
    public const string VIA = '~';

    /**
     * The read a channel's posts and numbers come from (7 Dec 2026), as a key the rest of the reader takes:
     *  1. the channel's own Unipile session while Unipile lists it as running;
     *  2. else another running session of the same person (a reconnect the channel does not point at yet: Nayana's new
     *     session, Nelbin's next to his publish-only OAuth channel), which still sees impressions;
     *  3. else the member's posts through a running teammate's session (`<session>~<member id>~<handle>`): reactions,
     *     comments and reposts, no impressions, so a dropped session or a publish-only OAuth grant no longer hides them.
     * Only sessions that back one of our connected Unipile channels read for others, never an outreach-only account.
     *
     * @throws AnalyticsCollectionException
     */
    public function accountFor(SocialAccount $channel): string
    {
        if (! UnipileClient::configured()) {
            throw new AnalyticsCollectionException('permission', 'Unipile is not set up on the server, so LinkedIn numbers cannot be read.');
        }

        $member = $channel->platform === Platform::UnipileLinkedIn ? null : self::memberFor($channel);
        $own = $channel->platform === Platform::UnipileLinkedIn
            ? (blank($channel->platform_user_id) ? null : (string) $channel->platform_user_id)
            : (blank($member?->unipile_account_id) ? null : (string) $member->unipile_account_id);

        // A session we know is up is read as before, with no account list read.
        $upOnOurSide = $channel->platform === Platform::UnipileLinkedIn
            ? $channel->status === Status::Connected
            : in_array($member?->unipile_status, ['connected', null], true);
        if ($own !== null && $upOnOurSide) {
            return $own;
        }

        $live = $this->liveSessions();
        if ($live === null) {
            // The account list could not be read: keep the old behaviour rather than guess.
            if ($own === null) {
                throw new AnalyticsCollectionException('permission', 'no Unipile account matched for this LinkedIn profile');
            }

            return $own;
        }

        if ($own !== null && isset($live[$own])) {
            return $own;
        }

        $name = mb_strtolower(trim((string) $channel->display_name));
        foreach ($live as $id => $sessionName) {
            if ($name !== '' && $sessionName === $name) {
                return $id;
            }
        }

        $handle = self::channelHandle($channel) ?? $this->handleFromOwnPost($channel, $live);
        $team = $this->teamSessions($live);
        foreach ($team as $via) {
            $member = $this->memberId($via, $handle);
            if ($member !== null) {
                return $via.self::VIA.$member.self::VIA.$handle;
            }
        }

        throw new AnalyticsCollectionException('permission', $own === null
            ? 'no Unipile account matched for this LinkedIn profile'
            : 'This LinkedIn session is disconnected and no teammate session can read its posts.');
    }

    /** The Unipile session a read key uses. */
    public static function session(string $key): string
    {
        return explode(self::VIA, $key)[0];
    }

    /** @return array{0: string, 1: string, 2: string}|null session, member id and handle of a read through a teammate */
    public static function through(string $key): ?array
    {
        $parts = explode(self::VIA, $key);

        return count($parts) === 3 ? [$parts[0], $parts[1], $parts[2]] : null;
    }

    /**
     * Running LinkedIn sessions by id => lower-cased name, cached 10 minutes; null when Unipile's list cannot be read.
     *
     * @return array<string, string>|null
     */
    public function liveSessions(): ?array
    {
        $cached = Cache::get('tantra:insights:unipile-live');
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $list = $this->unipile->allAccounts();
        } catch (Throwable) {
            return null;
        }

        if ($list['items'] === []) {
            return null; // an empty list says nothing about which sessions run
        }

        $live = [];
        foreach ($list['items'] as $account) {
            $type = strtolower((string) ($account['type'] ?? $account['provider'] ?? ''));
            if ($type === 'linkedin' && is_string($account['id'] ?? null) && UnipileClient::statusOf($account) === 'connected') {
                $live[$account['id']] = mb_strtolower(trim((string) ($account['name'] ?? '')));
            }
        }
        Cache::put('tantra:insights:unipile-live', $live, now()->addMinutes(10));

        return $live;
    }

    /**
     * Running sessions that back one of our connected Unipile LinkedIn channels, the most used first.
     *
     * @param  array<string, string>  $live
     * @return list<string>
     */
    private function teamSessions(array $live): array
    {
        return SocialAccount::query()
            ->where('platform', Platform::UnipileLinkedIn)
            ->connected()
            ->whereIn('platform_user_id', array_keys($live))
            ->orderByDesc('last_used_at')
            ->pluck('platform_user_id')
            ->unique()->values()->all();
    }

    /** A member's LinkedIn id (what users/{id}/posts takes) from their handle, read through a session and remembered. */
    private function memberId(string $via, ?string $handle): ?string
    {
        if ($handle === null || $handle === '') {
            return null;
        }
        $key = "tantra:insights:unipile-member:{$handle}";
        $known = Cache::get($key);
        if (is_string($known) && $known !== '') {
            return $known;
        }

        try {
            $profile = $this->unipile->userProfile($via, $handle);
        } catch (Throwable) {
            return null;
        }
        $id = $profile['provider_id'] ?? $profile['id'] ?? null;
        if (! is_string($id) || $id === '') {
            return null;
        }
        Cache::forever($key, $id);

        return $id;
    }

    /**
     * The handle of a channel no team profile names (an OAuth channel such as scott's): the author of the latest post
     * the Engine published there, read through a running team session, remembered per channel.
     *
     * @param  array<string, string>  $live
     */
    private function handleFromOwnPost(SocialAccount $channel, array $live): ?string
    {
        $key = "tantra:insights:channel-handle:{$channel->id}";
        $known = Cache::get($key);
        if (is_string($known)) {
            return $known === '' ? null : $known;
        }

        $via = $this->teamSessions($live)[0] ?? null;
        if ($via === null) {
            return null;
        }

        $posts = Post::query()->where('social_account_id', $channel->id)->whereNotNull('platform_post_id')
            ->latest('published_at')->limit(3)->get(['id', 'platform', 'platform_post_id', 'platform_url', 'published_at', 'meta']);
        foreach ($posts as $post) {
            $ref = Boost::nativeRef($post) ?? (string) $post->platform_post_id;
            try {
                $item = $this->unipile->postDetails($via, $ref);
            } catch (Throwable) {
                continue;
            }
            $handle = is_array($item) ? self::authorHandle($item) : null;
            if ($handle !== null) {
                Cache::put($key, $handle, now()->addDays(7));

                return $handle;
            }
        }
        Cache::put($key, '', now()->addHours(6));

        return null;
    }

    /**
     * The person whose Unipile account an OAuth LinkedIn channel is read through: the member whose LinkedIn or Unipile
     * name is the channel's name (a connected one first). The workspace's review owner only when their names are not
     * known yet. Before 5 Dec 2026 every OAuth channel was read through the review owner, so a teammate's channel in
     * the owner's workspace listed the owner's posts as its own; a channel named for someone else is never read that way.
     */
    public static function memberFor(SocialAccount $channel): ?MemberProfile
    {
        $name = mb_strtolower(trim((string) $channel->display_name));
        if ($name !== '') {
            $match = MemberProfile::query()->whereNotNull('unipile_account_id')
                ->where(fn ($q) => $q->whereRaw('lower(linkedin_name) = ?', [$name])->orWhereRaw('lower(unipile_name) = ?', [$name]))
                ->get()->sortBy(fn (MemberProfile $p): int => $p->unipile_status === 'connected' ? 0 : 1)->first();
            if ($match !== null) {
                return $match;
            }
        }

        $ownerId = WorkspaceSettings::query()->find($channel->workspace_id)?->review_owner_user_id;
        $owner = $ownerId ? MemberProfile::query()->find($ownerId) : null;
        if ($owner === null) {
            return null;
        }
        $ownerNames = array_values(array_filter([mb_strtolower(trim((string) $owner->linkedin_name)), mb_strtolower(trim((string) $owner->unipile_name))]));

        return $ownerNames === [] || $name === '' || in_array($name, $ownerNames, true) ? $owner : null;
    }

    /**
     * The profile's followers: the identity sync's count when it is fresh,
     * else users/me, cached.
     *
     * @throws AnalyticsCollectionException
     */
    public function followers(string $accountId): int
    {
        if (($through = self::through($accountId)) !== null) {
            $key = "tantra:insights:unipile-member-profile:{$through[1]}";
            $profile = Cache::get($key);
            if (! is_array($profile)) {
                try {
                    $profile = $this->unipile->userProfile($through[0], $through[1]);
                } catch (Throwable $e) {
                    throw self::unreachable('Unipile', $e);
                }
                if ($profile === null) {
                    throw AnalyticsCollectionException::malformed('LinkedIn profile read through a teammate failed');
                }
                Cache::put($key, $profile, now()->addHours(self::PROFILE_TTL_HOURS));
            }
            $count = $profile['followers_count'] ?? $profile['follower_count'] ?? null;
            if (! is_numeric($count)) {
                throw AnalyticsCollectionException::malformed('missing follower metric');
            }

            return (int) $count;
        }

        $synced = MemberProfile::query()
            ->where('unipile_account_id', $accountId)
            ->whereNotNull('linkedin_followers')
            ->where('linkedin_synced_at', '>=', now()->subDay())
            ->value('linkedin_followers');

        if (is_numeric($synced)) {
            return (int) $synced;
        }

        $key = "tantra:insights:unipile-me:{$accountId}";
        $me = Cache::get($key);

        if (! is_array($me)) {
            try {
                $answer = $this->unipile->profile($accountId);
            } catch (Throwable $e) {
                throw self::unreachable('Unipile', $e);
            }

            if ($answer['data'] === null) {
                throw self::failed($answer['status'], 'LinkedIn profile read', null);
            }

            $me = $answer['data'];
            Cache::put($key, $me, now()->addHours(self::PROFILE_TTL_HOURS));
        }

        $followers = $me['followers_count'] ?? $me['follower_count'] ?? null;

        if (! is_numeric($followers)) {
            throw AnalyticsCollectionException::malformed('missing follower metric');
        }

        return (int) $followers;
    }

    /**
     * One page of the account's own posts, newest first, cached for an hour.
     *
     * @return array{items: list<array<string, mixed>>, next: ?string}
     *
     * @throws AnalyticsCollectionException
     */
    public function page(string $accountId, ?string $cursor): array
    {
        $key = "tantra:insights:unipile-posts:{$accountId}:".($cursor === null ? 'first' : hash('sha256', $cursor));
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return $cached;
        }

        try {
            $through = self::through($accountId);
            $response = $through === null
                ? $this->unipile->ownPosts($accountId, self::PAGE_SIZE, $cursor)
                : $this->unipile->userPosts($through[0], $through[1], self::PAGE_SIZE, $cursor);
        } catch (Throwable $e) {
            throw self::unreachable('Unipile', $e);
        }

        if (! $response->successful()) {
            if ($cursor !== null && in_array($response->status(), [400, 422], true)) {
                throw new AnalyticsCollectionException('invalid_cursor', 'LinkedIn post list cursor expired');
            }

            throw self::failed($response->status(), 'LinkedIn post list read', $response);
        }

        $next = $response->json('cursor') ?? $response->json('next_cursor') ?? $response->json('paging.cursor');
        $page = [
            'items' => array_values(array_filter((array) ($response->json('items') ?? $response->json('data') ?? []), 'is_array')),
            'next' => is_string($next) && $next !== '' ? $next : null,
        ];
        Cache::put($key, $page, now()->addMinutes(self::POSTS_TTL_MINUTES));

        return $page;
    }

    /**
     * The id a listed post is stored under: the platform_post_id of the Engine
     * post it is (so our own posts link up), else Unipile's own id.
     *
     * @param  array<string, mixed>  $item
     */
    public function providerId(SocialAccount $channel, string $accountId, array $item): ?string
    {
        $candidates = self::keysOf($item);

        if ($candidates === []) {
            return null;
        }

        $keys = $this->ownKeys($channel);

        foreach ($candidates as $candidate) {
            if (isset($keys[$candidate])) {
                return $keys[$candidate];
            }
        }

        $matched = $this->resolveNear($channel, $accountId, $item);

        return $matched ?? $candidates[0];
    }

    /**
     * A post from the cached list by the id it is stored under, paging back until
     * the list is older than the post.
     *
     * @return array<string, mixed>|null
     *
     * @throws AnalyticsCollectionException
     */
    public function find(SocialAccount $channel, string $accountId, string $remoteId, ?CarbonImmutable $publishedAt): ?array
    {
        $cursor = null;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $list = $this->page($accountId, $cursor);
            $older = false;

            foreach ($list['items'] as $item) {
                if ($this->providerId($channel, $accountId, $item) === $remoteId) {
                    return $item;
                }

                $created = self::publishedAt($item);
                $older = $older || ($publishedAt !== null && $created !== null && $created->lessThan($publishedAt->subDay()));
            }

            if ($older || $list['next'] === null) {
                return null;
            }

            $cursor = $list['next'];
        }

        return null;
    }

    /**
     * The LinkedIn handle (public identifier) of the person a Unipile account belongs to: the team profile's when it is
     * known, else users/me (cached with the follower read). Null when neither says.
     */
    public function ownHandle(string $accountId): ?string
    {
        if (($through = self::through($accountId)) !== null) {
            return mb_strtolower($through[2]);
        }
        $known = MemberProfile::query()->where('unipile_account_id', $accountId)->whereNotNull('linkedin_public_identifier')->value('linkedin_public_identifier');
        if (is_string($known) && $known !== '') {
            return mb_strtolower($known);
        }
        $key = "tantra:insights:unipile-me:{$accountId}";
        $me = Cache::get($key);
        if (! is_array($me)) {
            try {
                $answer = $this->unipile->profile($accountId);
            } catch (Throwable) {
                return null;
            }
            if ($answer['data'] === null) {
                return null;
            }
            $me = $answer['data'];
            Cache::put($key, $me, now()->addHours(self::PROFILE_TTL_HOURS));
        }
        $handle = $me['public_identifier'] ?? null;

        return is_string($handle) && $handle !== '' ? mb_strtolower($handle) : null;
    }

    /**
     * Who wrote a listed post, by LinkedIn handle: Unipile's author, else the handle in the post's link
     * (linkedin.com/posts/<handle>_...). Null when neither says.
     *
     * @param  array<string, mixed>  $item
     */
    public static function authorHandle(array $item): ?string
    {
        $author = $item['author']['public_identifier'] ?? null;
        if (is_string($author) && $author !== '') {
            return mb_strtolower($author);
        }

        return self::handleInLink(is_string($item['share_url'] ?? null) ? $item['share_url'] : null);
    }

    /** A LinkedIn channel's own handle, from the team profile its Unipile account or name matches; null when unknown. */
    public static function channelHandle(SocialAccount $channel): ?string
    {
        $profile = match ($channel->platform) {
            // A Unipile channel's own account first; a reconnected account the team profile does not point at yet is matched by name.
            Platform::UnipileLinkedIn => (blank($channel->platform_user_id) ? null : MemberProfile::query()->where('unipile_account_id', $channel->platform_user_id)->whereNotNull('linkedin_public_identifier')->first())
                ?? self::profileNamed((string) $channel->display_name),
            Platform::LinkedIn => self::memberFor($channel),
            default => null,
        };
        $handle = $profile?->linkedin_public_identifier;

        return is_string($handle) && $handle !== '' ? mb_strtolower($handle) : null;
    }

    /** The team profile with a known handle whose LinkedIn or Unipile name is this name, or null. */
    private static function profileNamed(string $name): ?MemberProfile
    {
        $name = mb_strtolower(trim($name));

        return $name === '' ? null : MemberProfile::query()->whereNotNull('linkedin_public_identifier')
            ->where(fn ($q) => $q->whereRaw('lower(linkedin_name) = ?', [$name])->orWhereRaw('lower(unipile_name) = ?', [$name]))->first();
    }

    /** Who wrote a discovered publication: the author stored at discovery, else the handle in its link. */
    public static function publicationAuthor(AnalyticsPublication $publication): ?string
    {
        $meta = is_array($publication->provider_metadata) ? $publication->provider_metadata : [];
        $author = $meta['author'] ?? null;

        return is_string($author) && $author !== '' ? mb_strtolower($author) : self::handleInLink($publication->permalink);
    }

    /** The author's handle in a LinkedIn post link (linkedin.com/posts/<handle>_<slug>-activity-...), or null. */
    public static function handleInLink(?string $url): ?string
    {
        if ($url === null || ! preg_match('~linkedin\.com/posts/([^/_?]+)_~i', $url, $m)) {
            return null;
        }

        return mb_strtolower(rawurldecode($m[1]));
    }

    /** @param array<string, mixed> $item */
    public static function publishedAt(array $item): ?CarbonImmutable
    {
        foreach (['created_at', 'parsed_datetime', 'published_at'] as $field) {
            $value = $item[$field] ?? null;

            if (is_string($value) && $value !== '') {
                try {
                    return CarbonImmutable::parse($value)->utc();
                } catch (Throwable) {
                    continue;
                }
            }
        }

        return null;
    }

    /**
     * The post's numbers, null where Unipile gives none (never 0 for missing).
     *
     * @param  array<string, mixed>  $item
     * @return array{impressions: ?int, reactions: ?int, comments: ?int, reposts: ?int}
     */
    public static function counters(array $item): array
    {
        $reactions = $item['reactions_counter'] ?? $item['reaction_counter'] ?? null;

        if (is_array($reactions)) {
            $reactions = array_sum(array_map(
                fn (mixed $entry): int => is_array($entry) ? (int) ($entry['count'] ?? 0) : (is_numeric($entry) ? (int) $entry : 0),
                $reactions,
            ));
        }

        return [
            'impressions' => self::int(data_get($item, 'analytics.impressions_counter') ?? $item['impressions_counter'] ?? null),
            'reactions' => self::int($reactions),
            'comments' => self::int($item['comments_counter'] ?? $item['comment_counter'] ?? null),
            'reposts' => self::int($item['reposts_counter'] ?? $item['repost_counter'] ?? null),
        ];
    }

    /** `urn:li:share:1`, `share:1`, an `activity-1` link: each LinkedIn post id found, as a URN. @return list<string> */
    public static function urns(string $value): array
    {
        preg_match_all('/(?:urn:li:)?(share|ugcPost|activity)[:-](\d{10,})/', $value, $matches, PREG_SET_ORDER);

        return array_values(array_unique(array_map(fn (array $m): string => "urn:li:{$m[1]}:{$m[2]}", $matches)));
    }

    /**
     * Every id a listed post is known by: Unipile's id, then its URNs.
     *
     * @param  array<string, mixed>  $item
     * @return list<string>
     */
    private static function keysOf(array $item): array
    {
        $id = is_scalar($item['id'] ?? null) ? (string) $item['id'] : '';
        $keys = $id !== '' ? [$id] : [];

        if ($id !== '' && ctype_digit($id)) {
            $keys[] = "urn:li:activity:{$id}";
        }

        foreach (['social_id', 'share_url', 'url'] as $field) {
            if (is_string($item[$field] ?? null)) {
                array_push($keys, ...self::urns($item[$field]));
            }
        }

        return array_values(array_unique($keys));
    }

    /** @return array<string, string> */
    private function ownKeys(SocialAccount $channel): array
    {
        if (isset($this->keys[$channel->id])) {
            return $this->keys[$channel->id];
        }

        $keys = [];
        $urnPosts = [];

        Post::query()
            ->where('social_account_id', $channel->id)
            ->whereNotNull('platform_post_id')
            ->where('published_at', '>=', now()->subDays(400))
            ->get(['id', 'platform', 'platform_post_id', 'platform_url', 'published_at', 'meta'])
            ->each(function (Post $post) use (&$keys, &$urnPosts): void {
                $remote = (string) $post->platform_post_id;
                $keys[$remote] ??= $remote;

                if (filled($unipileId = data_get($post->meta, 'unipile_post_id'))) {
                    $keys[(string) $unipileId] ??= $remote;
                }

                if (($urn = Boost::nativeRef($post)) !== null) {
                    $keys[$urn] ??= $remote;
                    $urnPosts[] = ['urn' => $urn, 'remote' => $remote, 'published_at' => $post->published_at?->toImmutable()];
                }
            });

        $this->urnPosts[$channel->id] = $urnPosts;

        return $this->keys[$channel->id] = $keys;
    }

    /**
     * A share URN (what LinkedIn's own API hands the OAuth publisher) is not the
     * activity id Unipile lists, so our posts published near this one are asked
     * Unipile for their own id once and remembered.
     *
     * @param  array<string, mixed>  $item
     */
    private function resolveNear(SocialAccount $channel, string $accountId, array $item): ?string
    {
        $created = self::publishedAt($item);
        $id = is_scalar($item['id'] ?? null) ? (string) $item['id'] : '';

        if ($created === null || $id === '') {
            return null;
        }

        foreach ($this->urnPosts[$channel->id] ?? [] as $index => $post) {
            if ($post['published_at'] === null || abs($post['published_at']->diffInHours($created)) > 48) {
                continue;
            }

            $unipileId = $this->unipileIdOf($accountId, $post['urn']);
            unset($this->urnPosts[$channel->id][$index]);

            if ($unipileId !== null) {
                $this->keys[$channel->id][$unipileId] = $post['remote'];
            }

            if ($unipileId === $id) {
                return $post['remote'];
            }
        }

        return null;
    }

    private function unipileIdOf(string $accountId, string $urn): ?string
    {
        $key = "tantra:insights:unipile-post-id:{$accountId}:{$urn}";
        $known = Cache::get($key);

        if (is_string($known)) {
            return $known === '' ? null : $known;
        }

        try {
            $id = $this->unipile->postId(self::session($accountId), $urn);
        } catch (Throwable) {
            return null;
        }

        $id === null
            ? Cache::put($key, '', now()->addDay())
            : Cache::forever($key, $id);

        return $id;
    }

    /**
     * A failed read as the upstream categories. A missing account (404) is a
     * permission problem, never "the post is gone".
     */
    private static function failed(int $status, string $operation, ?Response $response): AnalyticsCollectionException
    {
        $category = match (true) {
            $status === 429 => 'rate_limited',
            $status === 401 => 'authentication',
            in_array($status, [403, 404, 410], true) => 'permission',
            $status >= 500 => 'transient',
            default => 'malformed',
        };

        return new AnalyticsCollectionException($category, "{$operation} failed with HTTP {$status}", $response ? RetryAfter::from($response) : null);
    }

    /**
     * A read that never got an answer, for any reason, is retried later like a
     * network blip: an analytics read must never fail the job that asked for it.
     */
    public static function unreachable(string $service, Throwable $error): AnalyticsCollectionException
    {
        if (! $error instanceof PlatformUnavailableException) {
            Log::warning("tantra insights: {$service} read failed", ['error' => $error->getMessage()]);
        }

        return new AnalyticsCollectionException('transient', "{$service} is unreachable.");
    }

    private static function int(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
