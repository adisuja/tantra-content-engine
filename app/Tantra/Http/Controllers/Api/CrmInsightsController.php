<?php

declare(strict_types=1);

namespace App\Tantra\Http\Controllers\Api;

use App\Dto\MediaItem;
use App\Enums\Analytics\PublicationAvailability;
use App\Enums\Post\Status as PostStatus;
use App\Enums\SocialAccount\Platform;
use App\Enums\SocialAccount\Status as AccountStatus;
use App\Http\Controllers\Controller;
use App\Models\AnalyticsPublication;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Tantra\Analytics\Collectors\UnipileLinkedInReader;
use App\Tantra\Crm\CrmContent;
use App\Tantra\Engagement\EngagementChannels;
use App\Tantra\Review\Models\WorkspaceSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * tantra: the Tantra app's Content > Insights, server to server and read only (tantra-crm docs/crm/engine-patches/p4-c07b/README.md).
 * Shared key (EnsureCrmKey); the Tantra team id maps to Engine workspaces and an unmapped team gets nothing. Numbers come from the
 * same analytics the Engine's Insights page reads (the latest daily snapshot of each post's publication). A network that does not
 * report a number gives null, never 0. No token, meta or workspace id leaves here.
 *
 *   POST insights   totals, per network, per connected profile (AF-09: one view of every profile) and the best posts of the last 7, 30 or 90 days
 */
class CrmInsightsController extends Controller
{
    private const CACHE_SECONDS = 300;

    /**
     * Networks whose posts made on the network itself never become Engine posts (ImportExternalPosts skips them, PRD 25.7):
     * their own posts are read here straight from the discovered publications, with the same daily numbers.
     */
    private const NATIVE_PLATFORMS = [Platform::LinkedIn, Platform::ZernioLinkedInPage, Platform::UnipileLinkedIn];

    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'workspace' => ['required', 'string', 'max:100'],
            'days' => ['required', 'integer', 'in:7,30,90'],
            // The team's LinkedIn handles (the CRM's Engagement team roster, 6 Dec 2026): a profile in a reporting workspace counts
            // only when it is one of these people. Profiles in the team's own linked workspace and company pages always count.
            'team' => ['sometimes', 'nullable', 'array', 'max:200'],
            'team.*' => ['string', 'max:120'],
        ]);
        // Every teammate's workspace and the company page's, not only the mapped one (5 Dec 2026).
        $ids = CrmContent::reportingWorkspaceIds($data['workspace']);
        $days = (int) $data['days'];
        $team = isset($data['team']) && is_array($data['team'])
            ? array_values(array_unique(array_filter(array_map(fn ($h): string => mb_strtolower(trim((string) $h)), $data['team']))))
            : null;
        sort($ids);
        if ($team !== null) {
            sort($team);
        }
        $home = EngagementChannels::engineWorkspaces($data['workspace']);

        $answer = $ids === []
            ? self::empty()
            : Cache::remember('tantra:crm-insights:v4:'.sha1($data['workspace'].'|'.implode(',', $ids).'|'.$days.'|'.($team === null ? '*' : implode(',', $team))), self::CACHE_SECONDS, fn (): array => $this->build($ids, $days, $team, $home));

        return response()->json(['data' => $answer])->header('Cache-Control', 'no-store, private');
    }

    /** @return array<string, mixed> */
    private static function empty(): array
    {
        return ['totals' => ['posts' => null, 'published' => null, 'scheduled' => null, 'failed' => null, 'impressions' => null, 'engagements' => null], 'by_network' => [], 'by_profile' => [], 'top' => [], 'updated_at' => null];
    }

    /**
     * @param  list<string>  $ids
     * @param  list<string>|null  $team
     * @param  list<string>  $home
     * @return array<string, mixed>
     */
    private function build(array $ids, int $days, ?array $team = null, array $home = []): array
    {
        $end = now()->utc();
        $start = $end->copy()->subDays($days);

        // Only the team's profiles (6 Dec 2026): someone outside the team account (another Tantra user's LinkedIn) is never
        // counted, even when their workspace is one the report reads.
        $accounts = SocialAccount::query()->whereIn('workspace_id', $ids)->orderBy('created_at')->limit(200)->get();
        $handles = $accounts->mapWithKeys(fn (SocialAccount $a): array => [(string) $a->id => UnipileLinkedInReader::channelHandle($a)]);
        $accounts = $accounts->filter(fn (SocialAccount $a): bool => self::onTeam($a, $handles->get((string) $a->id), $team, $home))->values();
        $allowed = $accounts->pluck('id')->map(fn ($id): string => (string) $id)->all();
        $teamPosts = fn ($q) => $q->where(fn ($w) => $w->whereNull('social_account_id')->orWhereIn('social_account_id', $allowed));

        $published = Post::query()->whereIn('workspace_id', $ids)->where('status', PostStatus::Published->value)->where($teamPosts)
            ->whereBetween('published_at', [$start, $end])->with('socialAccount')->get();
        // A post taken down on the network since (a publishing check, a post someone removed) has no numbers left to read: it is
        // counted apart as removed, never as a post with unknown reach (5 Dec 2026).
        $removed = $this->removed($published->pluck('id')->all());
        $published = $published->reject(fn (Post $post): bool => isset($removed[(string) $post->id]))->values();
        $scheduled = Post::query()->whereIn('workspace_id', $ids)->where('status', PostStatus::Scheduled->value)->where($teamPosts)->whereBetween('scheduled_at', [$start, $end])->count();
        $failed = Post::query()->whereIn('workspace_id', $ids)->where('status', PostStatus::Failed->value)->where($teamPosts)->whereBetween('updated_at', [$start, $end])->count();

        $metrics = $this->metrics($published->pluck('id')->all());
        $rows = $published->map(function (Post $post) use ($metrics): array {
            $m = $metrics[$post->id] ?? ['impressions' => null, 'engagements' => null];

            return [
                'id' => (string) $post->id,
                'account' => $post->social_account_id === null ? null : (string) $post->social_account_id,
                'platform' => $post->platform?->value ?? 'unknown',
                'origin' => 'engine',
                'content' => (string) $post->content,
                'display_name' => $post->display_name,
                'published_at' => $post->published_at?->utc()->toIso8601String(),
                'impressions' => $m['impressions'],
                'engagements' => $m['engagements'],
                'platform_url' => self::https($post->platform_url),
                // The post's images, videos or PDF, so the CRM can preview the post as it went out (5 Dec 2026).
                'media' => $post->media_items
                    ->filter(fn (MediaItem $i): bool => $i->isImage() || $i->isVideo() || $i->isDocument())
                    ->take(4)
                    ->map(fn (MediaItem $i): array => [
                        'url' => self::https($i->url),
                        'type' => $i->isVideo() ? 'video' : ($i->isImage() ? 'image' : 'document'),
                        'mime' => $i->mime_type,
                        'width' => $i->width(),
                        'height' => $i->height(),
                    ])
                    ->filter(fn (array $m): bool => $m['url'] !== null)
                    ->values()->all(),
            ];
        });
        $native = $this->native($accounts, $handles->all(), $start, $end, $rows);
        $rows = $rows->concat($native)->values();

        $byNetwork = $rows->groupBy('platform')->map(fn (Collection $group, string $platform): array => [
            'platform' => $platform,
            'posts' => $group->count(),
            'impressions' => self::sum($group->pluck('impressions')),
            'engagements' => self::sum($group->pluck('engagements')),
        ])->sortByDesc('posts')->values()->all();

        $byProfile = $this->profiles($accounts, $rows);
        $rows = $rows->map(fn (array $r): array => array_diff_key($r, ['account' => true]));

        $top = $rows->sort(fn (array $a, array $b): int => [$b['engagements'] ?? -1, $b['impressions'] ?? -1] <=> [$a['engagements'] ?? -1, $a['impressions'] ?? -1])
            ->take(10)->values()->all();

        return [
            'totals' => [
                'posts' => $rows->count() + $scheduled + $failed,
                'published' => $rows->count(),
                // Of those, the posts made on the network itself (LinkedIn), not through the Engine.
                'native' => $native->count(),
                'scheduled' => $scheduled,
                'failed' => $failed,
                'removed' => count($removed),
                'impressions' => self::sum($rows->pluck('impressions')),
                'engagements' => self::sum($rows->pluck('engagements')),
            ],
            'by_network' => $byNetwork,
            'by_profile' => $byProfile,
            'top' => $top,
            'updated_at' => $end->toIso8601String(),
        ];
    }

    /**
     * AF-09: every profile connected to the team's workspaces with its numbers for the period, the busiest first. A profile
     * with no post in the period still shows (posts 0, numbers null). The account's own id never leaves here.
     *
     * @param  Collection<int, SocialAccount>  $accounts
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function profiles(Collection $accounts, Collection $rows): array
    {
        $byAccount = $rows->groupBy(fn (array $r): string => (string) ($r['account'] ?? ''));
        // Why the network's numbers cannot be read for a profile, when its last read failed for good (for example X's plan_required:
        // the X app has no API credits). Null when reads work.
        $blocked = DB::table('analytics_sync_states')->whereIn('social_account_id', $accounts->pluck('id')->all())
            ->where('status', 'failed')->whereNotNull('last_error_category')
            ->pluck('last_error_category', 'social_account_id');

        return $accounts->map(function (SocialAccount $a) use ($byAccount, $blocked): array {
            $group = $byAccount->get((string) $a->id, new Collection);
            $why = $blocked->get((string) $a->id);
            $impressions = self::sum($group->pluck('impressions'));
            $engagements = self::sum($group->pluck('engagements'));
            // What its numbers are read as (7 Dec 2026): full with impressions (its own session), engagement when only reactions,
            // comments and reposts come back (read through a teammate's session), none when nothing is read.
            $read = $impressions !== null ? 'full' : ($engagements !== null ? 'engagement' : 'none');

            return [
                'platform' => $a->platform?->value ?? 'unknown',
                'display_name' => $a->display_name ?: $a->username,
                'username' => $a->username,
                'avatar' => self::https($a->avatar_url),
                // Connected means its numbers can be read too (6 Dec 2026): an OAuth LinkedIn channel can publish, but with no
                // Unipile account behind it (permission) nothing about its posts can be read, so it is not shown as connected.
                'connected' => $why !== 'permission' && ($a->status === AccountStatus::Connected || $read !== 'none'),
                'can_publish' => $a->status === AccountStatus::Connected,
                'posts' => $group->count(),
                'native_posts' => $group->where('origin', 'native')->count(),
                'impressions' => $impressions,
                'engagements' => $engagements,
                'read' => $read,
                'blocked' => $why,
            ];
        })->sortByDesc(fn (array $p): array => [$p['posts'], $p['impressions'] ?? -1])->values()->all();
    }

    /**
     * The latest daily snapshot of each post's publication: impressions, and engagements (the stored engagement count, else the sum
     * of reactions, comments and shares). Null when the network reports nothing.
     *
     * @param  list<string>  $postIds
     * @return array<string, array{impressions: ?int, engagements: ?int}>
     */
    private function metrics(array $postIds): array
    {
        if ($postIds === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk($postIds, 500) as $chunk) {
            $latest = DB::table('analytics_publication_daily_snapshots as d')
                ->join('analytics_publications as p', 'p.id', '=', 'd.publication_id')
                ->whereIn('p.post_id', $chunk)
                ->selectRaw('d.publication_id, MAX(d.date) as latest_date')->groupBy('d.publication_id');
            $rows = DB::table('analytics_publications as p')
                ->joinSub($latest, 'l', 'l.publication_id', '=', 'p.id')
                ->join('analytics_publication_daily_snapshots as s', fn ($j) => $j->on('s.publication_id', '=', 'p.id')->on('s.date', '=', 'l.latest_date'))
                ->whereIn('p.post_id', $chunk)
                ->get(['p.post_id', 's.impressions_count', 's.engagement_count', 's.reactions_count', 's.comments_count', 's.shares_count']);
            foreach ($rows as $row) {
                $parts = [$row->reactions_count, $row->comments_count, $row->shares_count];
                $known = array_filter($parts, fn ($v): bool => $v !== null);
                $engagements = $row->engagement_count !== null ? (int) $row->engagement_count : ($known === [] ? null : (int) array_sum($known));
                $out[$row->post_id] = ['impressions' => $row->impressions_count === null ? null : (int) $row->impressions_count, 'engagements' => $engagements];
            }
        }

        return $out;
    }

    /**
     * The LinkedIn posts the team's profiles made on LinkedIn itself in the period, from the publications the Engine
     * discovered (Unipile for people, Zernio for the company page): live ones not tied to an Engine post, with their latest
     * daily numbers. A post listed under more than one profile (an OAuth channel read through the review owner before
     * 5 Dec 2026 copied the owner's posts) counts once, under the profile it belongs to; a post the Engine published is
     * never counted again here.
     *
     * The same post can carry a different id under each channel (an Engine post keeps its URN, a copy read through Unipile
     * its activity id), so a post is also matched by its text and time: the same opening words within 10 minutes of a post
     * already counted under another profile is a copy and is left out, for OAuth channels not read through their own account.
     *
     * Only posts the channel's own person wrote count (6 Dec 2026): a post whose author handle (stored at discovery, else
     * the handle in its link) is someone else's is left out, and the same post read under two channels of one person (an
     * old and a new connection) counts once.
     *
     * @param  Collection<int, SocialAccount>  $accounts
     * @param  array<string, ?string>  $handles
     * @param  Collection<int, array<string, mixed>>  $engineRows
     * @return Collection<int, array<string, mixed>>
     */
    private function native(Collection $accounts, array $handles, \DateTimeInterface $start, \DateTimeInterface $end, Collection $engineRows): Collection
    {
        $platforms = array_map(fn (Platform $p): string => $p->value, self::NATIVE_PLATFORMS);
        $channels = $accounts->filter(fn (SocialAccount $a): bool => in_array($a->platform?->value, $platforms, true))->keyBy(fn (SocialAccount $a): string => (string) $a->id);
        $ids = $channels->pluck('workspace_id')->map(fn ($id): string => (string) $id)->unique()->values()->all();
        if ($channels->isEmpty()) {
            return new Collection;
        }
        $pubs = AnalyticsPublication::query()->whereIn('social_account_id', $channels->keys()->all())
            ->whereNull('post_id')->whereNull('post_dismissed_at')
            ->where('availability', PublicationAvailability::Available->value)
            ->whereBetween('provider_published_at', [$start, $end])
            ->get();
        if ($pubs->isEmpty()) {
            return new Collection;
        }
        $engineRemote = AnalyticsPublication::query()->whereIn('workspace_id', $ids)->whereNotNull('post_id')
            ->whereIn('remote_id', $pubs->pluck('remote_id')->filter()->unique()->values()->all())->pluck('remote_id')->flip();

        $owners = WorkspaceSettings::query()->whereIn('workspace_id', $channels->pluck('workspace_id')->unique()->all())->pluck('review_owner_user_id', 'workspace_id');
        $rank = $channels->map(function (SocialAccount $a) use ($owners): int {
            if ($a->platform !== Platform::LinkedIn) {
                return 0;
            }
            $member = UnipileLinkedInReader::memberFor($a);
            $owner = $owners->get((string) $a->workspace_id);

            return $member !== null && $owner !== null && (string) $member->user_id === (string) $owner ? 0 : ($member !== null ? 1 : 2);
        });

        $nameOf = fn (string $account): string => mb_strtolower(trim((string) $channels->get($account)?->display_name));
        // Each known handle and the person (name) whose channel carries it.
        $owners = [];
        foreach ($handles as $account => $h) {
            if ($h !== null && $channels->has((string) $account)) {
                $owners[$h] = $nameOf((string) $account);
            }
        }
        $person = function (string $account) use ($handles, $nameOf, $owners): string {
            $name = $nameOf($account);
            $h = $handles[$account] ?? null;

            // A channel with no known handle belongs to the person whose handle channel has the same name (an old and a new connection).
            return $h ?? (array_search($name, $owners, true) ?: $name);
        };
        $pubs = $pubs->reject(function (AnalyticsPublication $p) use ($handles, $owners, $nameOf): bool {
            $author = UnipileLinkedInReader::publicationAuthor($p);
            if ($author === null) {
                return false;
            }
            $account = (string) $p->social_account_id;
            $own = $handles[$account] ?? null;

            // Someone else's post: the channel's own handle is known and differs, or (own handle unknown) it is the handle of a
            // different person's channel in this report (6 Dec 2026: a person's second channel is not someone else).
            return $own !== null ? $author !== $own : (isset($owners[$author]) && $owners[$author] !== $nameOf($account));
        });
        // A person with a connected channel is read through it: posts listed only under their old, disconnected connection
        // (which can no longer be checked) are left out.
        $live = $channels->filter(fn (SocialAccount $a): bool => $a->status === AccountStatus::Connected)->keys()->map(fn ($k): string => $person((string) $k))->flip();
        $pubs = $pubs->reject(function (AnalyticsPublication $p) use ($channels, $live, $person): bool {
            $account = (string) $p->social_account_id;

            return $channels->get($account)?->status !== AccountStatus::Connected && $live->has($person($account));
        });

        $kept = $pubs->reject(fn (AnalyticsPublication $p): bool => $p->remote_id !== null && $engineRemote->has($p->remote_id))
            ->sortBy(fn (AnalyticsPublication $p): array => [$rank->get((string) $p->social_account_id, 2), $p->first_seen_at?->getTimestamp() ?? PHP_INT_MAX])
            ->unique(fn (AnalyticsPublication $p): string => (string) ($p->remote_id ?? $p->id))
            ->values();

        $seen = $engineRows->map(fn (array $r): array => ['account' => (string) ($r['account'] ?? ''), 'text' => self::opening((string) $r['content']), 'at' => strtotime((string) $r['published_at']) ?: null])->all();
        $seen = array_map(fn (array $s): array => [...$s, 'person' => $person($s['account'])], $seen);
        $kept = $kept->filter(function (AnalyticsPublication $p) use (&$seen, $rank, $person): bool {
            $text = self::opening((string) $p->excerpt);
            $at = $p->provider_published_at?->getTimestamp();
            $account = (string) $p->social_account_id;
            // Only an OAuth channel read through someone else's account (rank above 0) can hold copies; teammates who post
            // the same words at the same time on their own accounts are two posts.
            $suspect = $rank->get($account, 2) > 0;
            $who = $person($account);
            foreach ($seen as $s) {
                // The same person's post read again under their other channel (an old and a new connection) is one post.
                $samePerson = $who !== '' && $s['person'] === $who;
                if (($suspect || $samePerson) && $s['account'] !== $account && $text !== '' && $s['text'] === $text && $at !== null && $s['at'] !== null && abs($s['at'] - $at) <= 600) {
                    return false;
                }
            }
            $seen[] = ['account' => $account, 'person' => $who, 'text' => $text, 'at' => $at];

            return true;
        })->values();

        $metrics = $this->publicationMetrics($kept->pluck('id')->all());

        return $kept->map(function (AnalyticsPublication $p) use ($channels, $metrics): array {
            $a = $channels->get((string) $p->social_account_id);
            $m = $metrics[(string) $p->id] ?? ['impressions' => null, 'engagements' => null];
            $thumb = self::https(is_array($p->preview_metadata) ? ($p->preview_metadata['thumbnail_url'] ?? null) : null);

            return [
                'id' => 'pub_'.$p->id,
                'account' => (string) $p->social_account_id,
                'platform' => $a?->platform?->value ?? ($p->platform?->value ?? 'unknown'),
                'origin' => 'native',
                'content' => (string) $p->excerpt,
                'display_name' => $a?->display_name ?: $a?->username,
                'published_at' => $p->provider_published_at?->utc()->toIso8601String(),
                'impressions' => $m['impressions'],
                'engagements' => $m['engagements'],
                'platform_url' => self::https($p->permalink),
                'media' => $thumb === null ? [] : [['url' => $thumb, 'type' => 'image', 'mime' => null, 'width' => null, 'height' => null]],
            ];
        })->sortByDesc('published_at')->values();
    }

    /**
     * Whether a profile is the team's: a company page, a channel in the team's own linked workspace, or a person whose
     * LinkedIn handle is on the team roster. With no roster given every profile counts (older CRMs).
     *
     * @param  list<string>|null  $team
     * @param  list<string>  $home
     */
    private static function onTeam(SocialAccount $a, ?string $handle, ?array $team, array $home): bool
    {
        if ($team === null || in_array((string) $a->workspace_id, $home, true)) {
            return true;
        }
        if (in_array($a->platform, [Platform::ZernioLinkedInPage, Platform::LinkedInPage], true)) {
            return true;
        }

        return $handle !== null && in_array($handle, $team, true);
    }

    /** The first 60 characters of a post, lower case with spaces folded, to tell a copy of the same post. */
    private static function opening(string $text): string
    {
        return mb_substr(mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text))), 0, 60);
    }

    /**
     * The latest daily snapshot of each publication, keyed by publication id (same reading as metrics()).
     *
     * @param  list<string>  $publicationIds
     * @return array<string, array{impressions: ?int, engagements: ?int}>
     */
    private function publicationMetrics(array $publicationIds): array
    {
        $out = [];
        foreach (array_chunk($publicationIds, 500) as $chunk) {
            $latest = DB::table('analytics_publication_daily_snapshots as d')->whereIn('d.publication_id', $chunk)
                ->selectRaw('d.publication_id, MAX(d.date) as latest_date')->groupBy('d.publication_id');
            $rows = DB::table('analytics_publication_daily_snapshots as s')
                ->joinSub($latest, 'l', fn ($j) => $j->on('l.publication_id', '=', 's.publication_id')->on('s.date', '=', 'l.latest_date'))
                ->get(['s.publication_id', 's.impressions_count', 's.engagement_count', 's.reactions_count', 's.comments_count', 's.shares_count']);
            foreach ($rows as $row) {
                $out[(string) $row->publication_id] = self::reading($row);
            }
        }

        return $out;
    }

    /** @return array{impressions: ?int, engagements: ?int} */
    private static function reading(object $row): array
    {
        $known = array_filter([$row->reactions_count, $row->comments_count, $row->shares_count], fn ($v): bool => $v !== null);
        $engagements = $row->engagement_count !== null ? (int) $row->engagement_count : ($known === [] ? null : (int) array_sum($known));

        return ['impressions' => $row->impressions_count === null ? null : (int) $row->impressions_count, 'engagements' => $engagements];
    }

    /**
     * The posts whose publication the network has since taken down, keyed by post id.
     *
     * @param  list<string>  $postIds
     * @return array<string, true>
     */
    private function removed(array $postIds): array
    {
        $out = [];
        foreach (array_chunk($postIds, 500) as $chunk) {
            foreach (DB::table('analytics_publications')->whereIn('post_id', $chunk)->where('availability', PublicationAvailability::Deleted->value)->pluck('post_id') as $id) {
                $out[(string) $id] = true;
            }
        }

        return $out;
    }

    /** @param Collection<int, mixed> $values */
    private static function sum(Collection $values): ?int
    {
        $known = $values->filter(fn ($v): bool => $v !== null);

        return $known->isEmpty() ? null : (int) $known->sum();
    }

    private static function https(?string $url): ?string
    {
        return is_string($url) && str_starts_with(strtolower($url), 'https://') ? $url : null;
    }
}
