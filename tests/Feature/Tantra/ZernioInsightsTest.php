<?php

declare(strict_types=1);

use App\Dto\Analytics\DiscoveredPublication;
use App\Enums\Analytics\PublicationContentType;
use App\Enums\Analytics\SyncCollector;
use App\Enums\Post\Status as PostStatus;
use App\Enums\SocialAccount\Platform;
use App\Exceptions\Analytics\AnalyticsCollectionException;
use App\Jobs\Analytics\BackfillAccountPublications;
use App\Jobs\Analytics\BootstrapAccountAnalytics;
use App\Jobs\Analytics\CollectAccountDailySnapshot;
use App\Jobs\Analytics\CollectPublicationMetrics;
use App\Models\AnalyticsAccountDailySnapshot;
use App\Models\AnalyticsPublication;
use App\Models\AnalyticsSyncState;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Services\Analytics\Collectors\Publications\PublicationHistoryCollectorFactory;
use App\Tantra\Analytics\Collectors\ZernioPagePublicationCollector;
use App\Tantra\Analytics\Collectors\ZernioPageReader;
use App\Tantra\Zernio\Analytics\ZernioAnalytics;
use App\Tantra\Zernio\Analytics\ZernioMetricsCollector;
use App\Tantra\Zernio\Analytics\ZernioPublicationCollector;
use App\Tantra\Zernio\Analytics\ZernioUsage;
use App\Tantra\Zernio\ZernioAccounts;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

// tantra: Zernio P3 (tantra-crm docs/crm/PRD_2026_12_13_ZERNIO_SOCIAL_CONNECTIONS.md, 4.4): Insights numbers for channels
// connected through Zernio, read from Zernio's analytics into the same tables the native collectors fill.

beforeEach(function () {
    Queue::fake([BootstrapAccountAnalytics::class, CollectAccountDailySnapshot::class]);
    $this->travelTo(CarbonImmutable::parse('2026-12-13 06:05:00', 'UTC'));
    config(['tantra.zernio.key' => 'zk', 'tantra.zernio.url' => 'https://zernio.test/api/v1', 'tantra.zernio.analytics' => true]);

    $result = createApiTestToken();
    $this->ws = $result['workspace'];
    $this->ig = ziChannel($this->ws, Platform::Instagram, 'acc_ig');
    $this->x = ziChannel($this->ws, Platform::X, 'acc_x');
});

function ziChannel($workspace, Platform $platform, string $accountId): SocialAccount
{
    return SocialAccount::factory()->create([
        'workspace_id' => $workspace->id,
        'platform' => $platform,
        'platform_user_id' => $accountId,
        'access_token' => ZernioAccounts::MANAGED_TOKEN,
        'refresh_token' => null,
        'token_expires_at' => null,
        'scopes' => [],
        'meta' => ['via' => 'zernio', 'zernio_account_id' => $accountId, 'zernio_profile_id' => 'prof_1'],
    ]);
}

/** Zernio's GET /analytics list for one account: a post made through Zernio, one made on Instagram, one older. */
function ziList(string $accountId, int $page = 1, int $pages = 1): array
{
    return [
        'posts' => [
            [
                'postId' => 'ext_1', 'latePostId' => 'zp_1', 'status' => 'published', 'content' => 'Made in Tantra.',
                'publishedAt' => '2026-12-12T09:00:00Z', 'platform' => 'instagram', 'isExternal' => false,
                'mediaType' => 'video', 'mediaProductType' => 'REELS', 'thumbnailUrl' => 'https://cdn.test/reel.jpg',
                'analytics' => ['impressions' => 999, 'likes' => 999],
                'platformAnalytics' => [[
                    'platform' => 'instagram', 'status' => 'published', 'accountId' => $accountId, 'platformPostId' => '1789',
                    'platformPostUrl' => 'https://www.instagram.com/reel/abc/', 'syncStatus' => 'synced',
                    'analytics' => [
                        'impressions' => 1200, 'reach' => 900, 'views' => 1500, 'likes' => 80, 'comments' => 12, 'shares' => 5,
                        'saves' => 3, 'clicks' => 7, 'follows' => 2, 'profileViews' => 0, 'igReelsAvgWatchTime' => 4200, 'igReelsVideoViewTotalTime' => 0,
                    ],
                ]],
            ],
            [
                'postId' => 'ext_2', 'latePostId' => null, 'status' => 'published', 'content' => 'Posted on Instagram itself.',
                'publishedAt' => '2026-12-10T09:00:00Z', 'platform' => 'instagram', 'isExternal' => true, 'mediaType' => 'image',
                'platformPostUrl' => 'https://www.instagram.com/p/def/', 'syncStatus' => 'synced',
                'analytics' => ['impressions' => 300, 'reach' => 250, 'likes' => 20, 'comments' => 1, 'shares' => 0, 'saves' => 0],
            ],
            [
                'postId' => 'ext_old', 'status' => 'published', 'publishedAt' => '2024-01-01T09:00:00Z', 'mediaType' => 'text',
                'analytics' => ['likes' => 1],
            ],
        ],
        'pagination' => ['page' => $page, 'limit' => 50, 'total' => 3, 'pages' => $pages],
    ];
}

function ziValues($observation): array
{
    return collect($observation->metrics)->mapWithKeys(fn ($m): array => [$m->key->value => $m->value])->all();
}

function ziPublication(SocialAccount $channel, string $remoteId, array $over = []): AnalyticsPublication
{
    return AnalyticsPublication::factory()->create([
        'workspace_id' => $channel->workspace_id, 'social_account_id' => $channel->id, 'social_account_key' => $channel->id,
        'platform' => $channel->platform, 'network' => $channel->platform->network(), 'platform_user_id' => $channel->platform_user_id,
        'remote_id' => $remoteId, 'provider_published_at' => CarbonImmutable::parse('2026-12-12 09:00', 'UTC'), ...$over,
    ]);
}

it('reads channels connected through Zernio with the Zernio collectors, and leaves the LinkedIn page and native channels alone', function () {
    $page = SocialAccount::factory()->create(['workspace_id' => $this->ws->id, 'platform' => Platform::ZernioLinkedInPage, 'platform_user_id' => 'zacc', 'access_token' => 'zernio-managed']);
    $native = SocialAccount::factory()->create(['workspace_id' => $this->ws->id, 'platform' => Platform::Instagram]);

    expect(ZernioAnalytics::handles($this->ig))->toBeTrue()
        ->and(ZernioAnalytics::handles($page))->toBeFalse()
        ->and(ZernioAnalytics::handles($native))->toBeFalse()
        ->and(app(PublicationHistoryCollectorFactory::class)->for($this->ig))->toBeInstanceOf(ZernioPublicationCollector::class)
        ->and(app(PublicationHistoryCollectorFactory::class)->for($page))->toBeInstanceOf(ZernioPagePublicationCollector::class)
        ->and(SocialAccount::query()->readableForAnalytics()->includedInAnalytics()->pluck('id')->all())->toContain($this->ig->id, $this->x->id, $native->id);

    config(['tantra.zernio.analytics' => false]);

    expect(ZernioAnalytics::handles($this->ig))->toBeFalse()
        ->and(SocialAccount::query()->readableForAnalytics()->includedInAnalytics()->pluck('id')->all())->not->toContain($this->ig->id);
});

it('lists a channel\'s posts under Zernio\'s post id when made through Zernio, else the external id, and stops at the cutoff', function () {
    Http::fake(['zernio.test/api/v1/analytics*' => Http::response(ziList('acc_ig'))]);

    $page = app(ZernioPublicationCollector::class)->page($this->ig, null, CarbonImmutable::parse('2025-12-13', 'UTC'));

    expect(array_map(fn (DiscoveredPublication $p): string => $p->providerPostId, $page->publications))->toBe(['zp_1', 'ext_2'])
        ->and($page->publications[0]->contentType)->toBe(PublicationContentType::Reel)
        ->and($page->publications[0]->permalink)->toBe('https://www.instagram.com/reel/abc/')
        ->and($page->publications[0]->previewMetadata)->toBe(['thumbnail_url' => 'https://cdn.test/reel.jpg'])
        ->and($page->publications[1]->contentType)->toBe(PublicationContentType::Image)
        ->and($page->publications[1]->permalink)->toBe('https://www.instagram.com/p/def/')
        ->and($page->providerExhausted)->toBeTrue()
        ->and($page->nextCursor)->toBeNull();

    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), '/analytics?')
        && $r['accountId'] === 'acc_ig' && $r['source'] === 'all' && $r['fromDate'] === '2025-12-13' && $r['page'] === '1'
        && $r->hasHeader('Authorization', 'Bearer zk'));
});

it('pages on while Zernio has more pages', function () {
    Http::fake(['zernio.test/api/v1/analytics*' => Http::response(['posts' => array_slice(ziList('acc_ig')['posts'], 0, 2), 'pagination' => ['page' => 1, 'pages' => 3]])]);

    $page = app(ZernioPublicationCollector::class)->page($this->ig, null, CarbonImmutable::parse('2025-12-13', 'UTC'));

    expect($page->nextCursor)->toBe('2')->and($page->providerExhausted)->toBeFalse();
});

it('reads every post\'s numbers from the one list read, under any id it goes by', function () {
    Http::fake(['zernio.test/api/v1/analytics*' => Http::response(ziList('acc_ig'))]);
    app(ZernioPublicationCollector::class)->page($this->ig, null, CarbonImmutable::parse('2025-12-13', 'UTC'));

    $collector = app(ZernioMetricsCollector::class);
    $reel = ziValues($collector->collect(ziPublication($this->ig, 'zp_1'), CarbonImmutable::parse('2026-12-13')));
    $byNativeId = ziValues($collector->collect(ziPublication($this->ig, '1789'), CarbonImmutable::parse('2026-12-13')));
    $external = ziValues($collector->collect(ziPublication($this->ig, 'ext_2'), CarbonImmutable::parse('2026-12-13')));

    // The account's own entry, never the post's roll-up; engagements are likes, comments, shares and saves.
    expect($reel)->toMatchArray([
        'impressions' => 1200, 'reach' => 900, 'views' => 1500, 'reactions' => 80, 'comments' => 12, 'shares' => 5,
        'saves' => 3, 'clicks' => 7, 'follows' => 2, 'profile_visits' => 0, 'average_watch_time_milliseconds' => 4200, 'engagements' => 100,
    ])
        ->and($reel)->not->toHaveKey('watch_time_milliseconds')
        ->and($byNativeId)->toBe($reel)
        ->and($external)->toMatchArray(['impressions' => 300, 'reach' => 250, 'reactions' => 20, 'comments' => 1, 'engagements' => 21]);
    Http::assertSentCount(1);
});

it('looks a post up by id when no list read holds it, waits while Zernio syncs, and knows a deleted post', function () {
    Http::fakeSequence('zernio.test/api/v1/analytics*')
        ->push(['postId' => 'zp_9', 'syncStatus' => 'pending', 'status' => 'published', 'analytics' => []], 202)
        ->push(['postId' => 'zp_9', 'latePostId' => 'zp_9', 'status' => 'published', 'syncStatus' => 'synced', 'analytics' => ['impressions' => 40, 'likes' => 4, 'comments' => 0, 'shares' => 1]])
        ->push(['postId' => 'zp_8', 'status' => 'published', 'analytics' => [], 'platformAnalytics' => [['accountId' => 'acc_ig', 'syncStatus' => 'unavailable', 'errorCode' => 'post_not_found', 'analytics' => []]]]);
    $collector = app(ZernioMetricsCollector::class);
    $publication = ziPublication($this->ig, 'zp_9');

    expect(fn () => $collector->collect($publication, CarbonImmutable::parse('2026-12-13')))
        ->toThrow(fn (AnalyticsCollectionException $e) => expect($e->category)->toBe('transient'));
    expect(ziValues($collector->collect($publication, CarbonImmutable::parse('2026-12-13'))))->toMatchArray(['impressions' => 40, 'reactions' => 4, 'engagements' => 5]);
    expect(fn () => $collector->collect(ziPublication($this->ig, 'zp_8'), CarbonImmutable::parse('2026-12-13')))
        ->toThrow(fn (AnalyticsCollectionException $e) => expect($e->deletedOnNetwork)->toBeTrue());

    Http::assertSent(fn (Request $r): bool => ($r->data()['postId'] ?? null) === 'zp_9' && ($r->data()['accountId'] ?? null) === 'acc_ig');
});

it('pauses every Zernio analytics read for a day on a 402, shared with the LinkedIn page', function () {
    Http::fake(['zernio.test/api/v1/analytics*' => Http::response(['error' => 'Analytics add-on required'], 402)]);

    expect(fn () => app(ZernioPublicationCollector::class)->page($this->ig, null, CarbonImmutable::parse('2025-12-13', 'UTC')))
        ->toThrow(fn (AnalyticsCollectionException $e) => expect($e->category)->toBe('permission'));
    expect(Cache::has(ZernioPageReader::ADD_ON_PAUSE))->toBeTrue();
    expect(fn () => app(ZernioMetricsCollector::class)->collect(ziPublication($this->ig, 'zp_1'), CarbonImmutable::parse('2026-12-13')))
        ->toThrow(AnalyticsCollectionException::class);
    Http::assertSentCount(1);
});

it('never reads a missing Zernio key or account as a deleted post', function () {
    config(['tantra.zernio.key' => null]);
    Http::fake();

    expect(fn () => app(ZernioMetricsCollector::class)->collect(ziPublication($this->ig, 'zp_1'), CarbonImmutable::parse('2026-12-13')))
        ->toThrow(fn (AnalyticsCollectionException $e) => expect($e->category)->toBe('permission')->and($e->deletedOnNetwork)->toBeFalse());
    Http::assertNothingSent();
});

it('keeps an X channel\'s list for most of a day and records each X post read once a day for the CRM', function () {
    Http::fake(['zernio.test/api/v1/analytics*' => Http::response(ziList('acc_x'))]);
    $collector = app(ZernioPublicationCollector::class);
    $collector->page($this->x, null, CarbonImmutable::parse('2026-11-13', 'UTC'));

    $this->travel(12)->hours();
    $collector->page($this->x, null, CarbonImmutable::parse('2026-11-13', 'UTC'));
    Http::assertSentCount(1);

    $metrics = app(ZernioMetricsCollector::class);
    $publication = ziPublication($this->x, 'zp_1');
    $metrics->collect($publication, CarbonImmutable::parse('2026-12-13'));
    $metrics->collect($publication, CarbonImmutable::parse('2026-12-13'));
    $metrics->collect($publication, CarbonImmutable::parse('2026-12-14'));
    // Reads on other networks are not billed per read.
    app(ZernioPublicationCollector::class)->page($this->ig, null, CarbonImmutable::parse('2026-11-13', 'UTC'));
    $metrics->collect(ziPublication($this->ig, 'zp_1'), CarbonImmutable::parse('2026-12-13'));

    $rows = ZernioUsage::unreported();
    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('meter')->unique()->all())->toBe([ZernioUsage::X_READ])
        ->and($rows->pluck('social_account_id')->unique()->all())->toBe([$this->x->id])
        ->and($rows->pluck('day')->map(fn ($d): string => substr((string) $d, 0, 10))->all())->toBe(['2026-12-13', '2026-12-14'])
        ->and(ZernioUsage::markReported($rows->pluck('id')->all()))->toBe(2)
        ->and(ZernioUsage::unreported())->toHaveCount(0);
});

it('backfills a Zernio channel through the upstream job, links the Engine post and adds nothing to the calendar', function () {
    Bus::fake();
    Http::fake(['zernio.test/api/v1/analytics*' => Http::response(ziList('acc_ig'))]);
    $engine = Post::factory()->forAccount($this->ig)->create(['status' => PostStatus::Published, 'published_at' => now()->subDay()]);
    $engine->forceFill(['platform_post_id' => 'zp_1'])->saveQuietly();
    $state = AnalyticsSyncState::factory()->create([
        'social_account_id' => $this->ig->id,
        'collector' => SyncCollector::PublicationBackfill,
        'checkpoint' => ['cursor' => null, 'revision' => 0],
        'target_since' => CarbonImmutable::parse('2025-12-13', 'UTC'),
    ]);
    $posts = Post::query()->count();

    app()->call([new BackfillAccountPublications($this->ig->id, $state->id), 'handle']);

    expect(AnalyticsPublication::query()->where('social_account_id', $this->ig->id)->pluck('remote_id')->sort()->values()->all())->toBe(['ext_2', 'zp_1'])
        ->and(AnalyticsPublication::query()->where('remote_id', 'zp_1')->value('post_id'))->toBe($engine->id)
        ->and(AnalyticsPublication::query()->where('remote_id', 'ext_2')->value('post_id'))->toBeNull()
        ->and(Post::query()->count())->toBe($posts);
});

it('writes followers and post numbers through the upstream daily jobs', function () {
    Http::fake([
        'zernio.test/api/v1/accounts*' => Http::response(['accounts' => [['_id' => 'acc_ig', 'platform' => 'instagram', 'followersCount' => 4321]]]),
        'zernio.test/api/v1/analytics*' => Http::response([
            'postId' => 'ext_1', 'latePostId' => 'zp_1', 'status' => 'published', 'syncStatus' => 'synced',
            'analytics' => ['impressions' => 1200, 'likes' => 80, 'comments' => 12, 'shares' => 5],
        ]),
    ]);

    app()->call([new CollectAccountDailySnapshot($this->ig->id, '2026-12-13'), 'handle']);
    expect(AnalyticsAccountDailySnapshot::query()->where('workspace_id', $this->ws->id)->value('followers_count'))->toBe(4321);

    $publication = ziPublication($this->ig, 'zp_1');
    app()->call([new CollectPublicationMetrics($publication->id, '2026-12-13'), 'handle']);

    expect($publication->dailySnapshots()->count())->toBe(1);
    Http::assertSent(fn (Request $r): bool => ($r->data()['postId'] ?? null) === 'zp_1' && ($r->data()['accountId'] ?? null) === 'acc_ig');
});
