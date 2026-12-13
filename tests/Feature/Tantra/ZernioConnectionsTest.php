<?php

declare(strict_types=1);

use App\Enums\Post\PublishStatus as PlatformStatus;
use App\Enums\Post\Status as PostStatus;
use App\Enums\PostPlatform\ContentType;
use App\Enums\SocialAccount\Platform;
use App\Enums\SocialAccount\Status;
use App\Exceptions\TokenExpiredException;
use App\Jobs\Analytics\BootstrapAccountAnalytics;
use App\Jobs\Analytics\CollectAccountDailySnapshot;
use App\Jobs\PublishToSocialPlatform;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Social\ConnectionVerifier;
use App\Services\Social\ThreadsPublisher;
use App\Tantra\Zernio\ZernioAccounts;
use App\Tantra\Zernio\ZernioConnectLink;
use App\Tantra\Zernio\ZernioPublisher;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/OneContent/GatewayHelpers.php';

// tantra: Zernio connections PRD P1 (tantra-crm docs/crm/PRD_2026_12_13_ZERNIO_SOCIAL_CONNECTIONS.md): every network but
// LinkedIn profiles, Bluesky and Mastodon connects through Zernio's hosted flow and publishes through Zernio. Nothing reaches
// Zernio or a network: every call is faked, and a stray one fails the test.

const ZN_RETURN = 'https://crm.usetantra.com/content/channels';

beforeEach(function () {
    Cache::flush();
    Mail::fake();
    config([
        'tantra.zernio.key' => 'test-key',
        'tantra.zernio.url' => 'https://zernio.test/api/v1',
        'tantra.zernio.webhook_secret' => 'whsec',
        'tantra.zernio.logo_url' => null,
    ]);
    $this->owner = User::factory()->create();
    $this->team = Workspace::factory()->create(['account_id' => $this->owner->account_id, 'user_id' => $this->owner->id, 'name' => 'Tantra']);
    $this->admin = workspaceMember($this->team, 'admin', ['email' => 'dana@example.test']);
    config([
        'tantra.engagement_channels.key' => 'crm-key',
        'tantra.engagement_channels.workspaces' => "ws_team={$this->team->id}",
    ]);
});

function znCrm(object $test, string $path, array $body): TestResponse
{
    return $test->withHeaders(['Authorization' => 'Bearer crm-key', 'X-Tantra-Client' => 'crm-content'])->postJson("/api/tantra/engagement/{$path}", $body);
}

function znConnect(object $test, array $over = []): TestResponse
{
    return znCrm($test, 'publish/connect', ['workspace' => 'ws_team', 'actor_email' => 'dana@example.test', 'network' => 'instagram', 'return_url' => ZN_RETURN, ...$over]);
}

function znPath(string $url): string
{
    $parts = parse_url($url);

    return $parts['path'].'?'.$parts['query'];
}

/** A channel connected through Zernio, as the way back stores one. */
function znChannel(Workspace $workspace, Platform $platform, string $accountId, array $over = []): SocialAccount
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
        ...$over,
    ]);
}

describe('connect', function () {
    it('answers a Zernio link for a Zernio network when no provider is named', function () {
        $r = znConnect($this)->assertOk();

        expect($r->json('data.provider'))->toBe('zernio')
            ->and($r->json('data.network'))->toBe('instagram')
            ->and($r->json('data.url'))->toStartWith(route('tantra.zernio-connect'))->toContain('signature=');
    });

    it('accepts LinkedIn pages and Google Business, which only Zernio connects', function (string $network) {
        expect(znConnect($this, ['network' => $network, 'provider' => 'zernio'])->assertOk()->json('data.provider'))->toBe('zernio');
    })->with(['linkedin-page', 'google_business']);

    it('keeps the native path when the CRM asks for it', function () {
        $r = znConnect($this, ['network' => 'x', 'provider' => 'native'])->assertOk();

        expect($r->json('data.provider'))->toBe('native')
            ->and($r->json('data.url'))->toStartWith(route('tantra.crm-connect'));
    });

    it('keeps LinkedIn profiles native even when Zernio is asked for', function () {
        $r = znConnect($this, ['network' => 'linkedin', 'provider' => 'zernio'])->assertOk();
        expect($r->json('data.provider'))->toBe('native')
            ->and($r->json('data.url'))->toStartWith(route('tantra.crm-connect'));

        // New networks lane: Bluesky connects through Zernio now (ZernioNetworksTest).
        expect(znConnect($this, ['network' => 'bluesky', 'provider' => 'zernio'])->assertOk()->json('data.provider'))->toBe('zernio');
    });

    it('falls back to the native path when Zernio has no key here', function () {
        config(['tantra.zernio.key' => null]);

        expect(znConnect($this, ['network' => 'x'])->assertOk()->json('data.provider'))->toBe('native');
        znConnect($this, ['network' => 'linkedin-page'])->assertNotFound()->assertJsonPath('error', 'no_link');
    });

    it('refuses an unknown provider', function () {
        znConnect($this, ['provider' => 'other'])->assertStatus(422)->assertJsonPath('error', 'validation');
    });

    it('makes the workspace profile once and leaves for the hosted connect screen', function () {
        Http::fake([
            'zernio.test/api/v1/profiles?*' => Http::response(['profiles' => []]),
            'zernio.test/api/v1/profiles' => Http::response(['profile' => ['_id' => 'prof_1', 'name' => 'Tantra', 'externalId' => 'tce-'.$this->team->id]], 201),
            'zernio.test/api/v1/connect/instagram*' => Http::response(['authUrl' => 'https://zernio.com/connect/welcome?ticket=abc']),
        ]);
        $url = znConnect($this)->json('data.url');

        $this->get(znPath($url))->assertRedirect('https://zernio.com/connect/welcome?ticket=abc');

        expect($this->team->fresh()->zernio_profile_id)->toBe('prof_1');
        Http::assertSent(fn (Request $r): bool => $r->method() === 'POST' && $r->url() === 'https://zernio.test/api/v1/profiles'
            && $r['externalId'] === 'tce-'.$this->team->id && $r['name'] === 'Tantra');
        Http::assertSent(function (Request $r): bool {
            if (! str_starts_with($r->url(), 'https://zernio.test/api/v1/connect/instagram')) {
                return false;
            }
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

            return $q['profileId'] === 'prof_1' && $q['welcome'] === 'true' && $q['brandName'] === 'Tantra'
                && str_starts_with($q['redirect_url'], route('tantra.zernio-connect.back')) && ! isset($q['logoUrl'])
                // X caps the OAuth state Zernio builds from redirect_url at 500 characters: keep the link short.
                && strlen(rawurlencode($q['redirect_url'])) < 200;
        });

        // Once only.
        $this->get(znPath($url))->assertRedirect(ZN_RETURN.'?network=instagram&result=failed');
    });

    it('refuses a back link with an unknown or malformed token', function () {
        $this->get(znPath(route('tantra.zernio-connect.back', ['t' => str_repeat('a', 40)])).'&connected=instagram&accountId=acc_ig_1')->assertForbidden();
        $this->get(znPath(route('tantra.zernio-connect.back', ['t' => 'short'])))->assertForbidden();
    });

    it('finds a lost profile by its externalId instead of making another', function () {
        Http::fake([
            'zernio.test/api/v1/profiles?*' => Http::response(['profiles' => [['_id' => 'prof_9', 'externalId' => 'tce-'.$this->team->id]]]),
            'zernio.test/api/v1/connect/twitter*' => Http::response(['authUrl' => 'https://x.com/i/oauth2/authorize?z=1']),
        ]);

        $this->get(znPath(znConnect($this, ['network' => 'x'])->json('data.url')))->assertRedirect('https://x.com/i/oauth2/authorize?z=1');

        expect($this->team->fresh()->zernio_profile_id)->toBe('prof_9');
        Http::assertNotSent(fn (Request $r): bool => $r->method() === 'POST');
    });
});

describe('the way back', function () {
    beforeEach(function () {
        $this->team->forceFill(['zernio_profile_id' => 'prof_1'])->save();
        Http::fake([
            'zernio.test/api/v1/accounts?*' => Http::response(['accounts' => [
                ['_id' => 'acc_ig_1', 'platform' => 'instagram', 'username' => 'tantra.app', 'displayName' => 'Tantra', 'profilePicture' => 'https://cdn.zernio.test/a.jpg'],
                ['_id' => 'acc_x_1', 'platform' => 'twitter', 'username' => 'usetantra', 'displayName' => 'Tantra on X'],
            ]]),
        ]);
    });

    it('stores the account as the workspace channel, once, and returns to the CRM', function () {
        $back = ZernioConnectLink::back($this->team, 'instagram', ZN_RETURN).'&connected=instagram&profileId=prof_1&accountId=acc_ig_1&username=tantra.app';

        $this->get(znPath($back))->assertRedirect(ZN_RETURN.'?network=instagram&result=connected&provider=zernio');
        $this->get(znPath($back))->assertRedirect(ZN_RETURN.'?network=instagram&result=connected&provider=zernio');

        $rows = SocialAccount::query()->where('workspace_id', $this->team->id)->where('platform', Platform::Instagram)->get();
        expect($rows)->toHaveCount(1);
        $channel = $rows->first();
        expect($channel->platform_user_id)->toBe('acc_ig_1')
            ->and($channel->display_name)->toBe('Tantra')
            ->and($channel->username)->toBe('tantra.app')
            ->and($channel->access_token)->toBe('zernio-managed')
            ->and($channel->token_expires_at)->toBeNull()
            ->and($channel->status)->toBe(Status::Connected)
            ->and($channel->meta)->toMatchArray(['via' => 'zernio', 'zernio_account_id' => 'acc_ig_1', 'zernio_profile_id' => 'prof_1'])
            ->and(ZernioAccounts::managed($channel))->toBeTrue();
    });

    it('reconnects a disconnected channel in place', function () {
        $old = znChannel($this->team, Platform::X, 'acc_x_1', ['status' => Status::Disconnected, 'disconnected_at' => now()]);
        $back = ZernioConnectLink::back($this->team, 'x', ZN_RETURN).'&connected=twitter&profileId=prof_1&accountId=acc_x_1';

        $this->get(znPath($back))->assertRedirect(ZN_RETURN.'?network=x&result=connected&provider=zernio');

        expect($old->fresh()->status)->toBe(Status::Connected)
            ->and(SocialAccount::query()->where('platform', Platform::X)->count())->toBe(1);
    });

    it('refuses an account that is not in the workspace profile, or not on the network asked for', function () {
        $foreign = ZernioConnectLink::back($this->team, 'instagram', ZN_RETURN).'&connected=instagram&accountId=acc_someone_else';
        $wrongNetwork = ZernioConnectLink::back($this->team, 'instagram', ZN_RETURN).'&connected=instagram&accountId=acc_x_1';

        $this->get(znPath($foreign))->assertRedirect(ZN_RETURN.'?network=instagram&result=failed&provider=zernio');
        $this->get(znPath($wrongNetwork))->assertRedirect(ZN_RETURN.'?network=instagram&result=failed&provider=zernio');
        expect(SocialAccount::query()->where('workspace_id', $this->team->id)->count())->toBe(0);
    });

    it('says cancelled when the person said no, and failed on any other error', function () {
        $cancelled = ZernioConnectLink::back($this->team, 'instagram', ZN_RETURN).'&error=access_denied&platform=instagram';
        $failed = ZernioConnectLink::back($this->team, 'instagram', ZN_RETURN).'&error=server_error&platform=instagram';

        $this->get(znPath($cancelled))->assertRedirect(ZN_RETURN.'?network=instagram&result=cancelled&provider=zernio');
        $this->get(znPath($failed))->assertRedirect(ZN_RETURN.'?network=instagram&result=failed&provider=zernio');
    });

    it('refuses a way back whose token was changed, and ignores a network added to the link', function () {
        $back = ZernioConnectLink::back($this->team, 'instagram', ZN_RETURN);
        $token = (string) str($back)->after('t=');

        $this->get(str_replace($token, strrev($token), znPath($back)).'&accountId=acc_x_1')->assertForbidden();
        expect(SocialAccount::query()->count())->toBe(0);

        // The network comes from the cached state, not the query: an X account cannot be passed off as the Instagram one.
        $this->get(znPath($back).'&network=x&connected=twitter&accountId=acc_x_1')
            ->assertRedirect(ZN_RETURN.'?network=instagram&result=failed&provider=zernio');
        expect(SocialAccount::query()->count())->toBe(0);
    });

    it('still accepts an older signed way back', function () {
        $signed = \Illuminate\Support\Facades\URL::temporarySignedRoute('tantra.zernio-connect.back', now()->addMinutes(30), [
            'w' => $this->team->id, 'network' => 'instagram', 'return' => ZN_RETURN,
        ]);

        $this->get(znPath($signed).'&error=access_denied')->assertRedirect(ZN_RETURN.'?network=instagram&result=cancelled&provider=zernio');
        $this->get(str_replace('network=instagram', 'network=x', znPath($signed)).'&accountId=acc_x_1')->assertForbidden();
    });
});

function znPost(object $test, SocialAccount $channel, array $over = []): Post
{
    $post = Post::factory()->forAccount($channel, $over['content_type'] ?? null)->create([
        'user_id' => $test->admin->id,
        'content' => $over['content'] ?? 'We just opened the December webinar.',
        'meta' => $over['meta'] ?? [],
    ]);
    $post->setRelation('socialAccount', $channel);

    return $post;
}

function znPublished(): void
{
    Http::fake(['zernio.test/api/v1/posts' => Http::response(['post' => [
        '_id' => 'zp_1', 'status' => 'published',
        'platforms' => [['status' => 'published', 'platformPostUrl' => 'https://example.test/p/1']],
    ]], 201)]);
}

describe('publishing', function () {
    it('sends each network its Zernio name and its own options', function (Platform $platform, ?ContentType $type, array $meta, string $network, array $specific) {
        znPublished();
        $channel = znChannel($this->team, $platform, 'acc_'.Str::lower($platform->name));
        $post = znPost($this, $channel, ['content_type' => $type, 'meta' => $meta]);

        expect(app(ZernioPublisher::class)->publish($post))->toBe(['id' => 'zp_1', 'url' => 'https://example.test/p/1']);

        Http::assertSent(function (Request $r) use ($network, $specific, $channel): bool {
            $target = $r['platforms'][0];

            return $target['platform'] === $network && $target['accountId'] === $channel->platform_user_id
                && array_intersect_key((array) $target['platformSpecificData'], $specific) == $specific
                && count((array) $target['platformSpecificData']) === count($specific);
        });
    })->with([
        'instagram first comment' => [Platform::Instagram, ContentType::InstagramFeed, ['thread_replies' => [['text' => 'Link in bio']]], 'instagram', ['firstComment' => 'Link in bio']],
        'instagram story' => [Platform::Instagram, ContentType::InstagramStory, [], 'instagram', ['contentType' => 'story']],
        'facebook reel' => [Platform::Facebook, ContentType::FacebookReel, ['thread_replies' => [['text' => 'More here']]], 'facebook', ['firstComment' => 'More here', 'contentType' => 'reel']],
        'facebook story' => [Platform::Facebook, ContentType::FacebookStory, [], 'facebook', ['contentType' => 'story']],
        'youtube title' => [Platform::YouTube, ContentType::YouTubeShort, ['title' => 'Webinar in 60 seconds'], 'youtube', ['title' => 'Webinar in 60 seconds']],
        'pinterest board' => [Platform::Pinterest, ContentType::PinterestPin, ['board_id' => 'b_42', 'title' => 'Funnel map'], 'pinterest', ['boardId' => 'b_42', 'title' => 'Funnel map']],
        'x' => [Platform::X, ContentType::XPost, [], 'twitter', []],
        'threads' => [Platform::Threads, ContentType::ThreadsPost, [], 'threads', []],
        'google business' => [Platform::GoogleBusiness, ContentType::GoogleBusinessPost, [], 'googlebusiness', []],
    ]);

    it('falls back to the first line of the post for a YouTube title', function () {
        znPublished();
        $post = znPost($this, znChannel($this->team, Platform::YouTube, 'acc_yt'), ['content_type' => ContentType::YouTubeShort, 'content' => "Five funnel mistakes\nAnd how to fix them."]);

        app(ZernioPublisher::class)->publish($post);

        Http::assertSent(fn (Request $r): bool => $r['platforms'][0]['platformSpecificData']['title'] === 'Five funnel mistakes');
    });

    it('sends TikTok its privacy and consent settings', function () {
        znPublished();
        $post = znPost($this, znChannel($this->team, Platform::TikTok, 'acc_tt'), ['content_type' => ContentType::TikTokVideo, 'meta' => ['privacy_level' => 'SELF_ONLY']]);

        app(ZernioPublisher::class)->publish($post);

        Http::assertSent(fn (Request $r): bool => $r['platforms'][0]['platform'] === 'tiktok'
            && $r['tiktokSettings']['privacy_level'] === 'SELF_ONLY'
            && $r['tiktokSettings']['content_preview_confirmed'] === true
            && $r['tiktokSettings']['express_consent_given'] === true);
    });

    it('names the network when Zernio reports a refusal without a message', function () {
        Http::fake(['zernio.test/api/v1/posts' => Http::response(['post' => ['_id' => 'zp_2', 'status' => 'failed', 'platforms' => [['status' => 'failed', 'errorCategory' => 'platform_rejected']]]], 207)]);
        $post = znPost($this, znChannel($this->team, Platform::Instagram, 'acc_ig'), ['content_type' => ContentType::InstagramFeed]);

        expect(fn () => app(ZernioPublisher::class)->publish($post))->toThrow(Exception::class, 'Instagram refused the post.');
    });

    it('publishes a managed channel through Zernio, never the network app, and skips the scope check', function () {
        Event::fake();
        $channel = znChannel($this->team, Platform::Threads, 'acc_threads');
        $post = Post::factory()->forAccount($channel)->create([
            'user_id' => $this->admin->id,
            'status' => PostStatus::Publishing,
            'scheduled_at' => now()->subMinute(),
            'publish_status' => PlatformStatus::Pending,
            'scheduled_before_media_checks' => true,
        ]);
        $native = Mockery::mock(ThreadsPublisher::class);
        $native->shouldNotReceive('publish');
        app()->instance(ThreadsPublisher::class, $native);
        $zernio = Mockery::mock(ZernioPublisher::class);
        $zernio->shouldReceive('publish')->once()->andReturn(['id' => 'zp_7', 'url' => 'https://www.threads.net/@tantra/post/7']);
        app()->instance(ZernioPublisher::class, $zernio);

        (new PublishToSocialPlatform($post))->handle();

        expect($post->fresh()->publish_status)->toBe(PlatformStatus::Published)
            ->and($post->fresh()->platform_post_id)->toBe('zp_7');
    });
});

describe('checks', function () {
    it('checks a managed channel at Zernio, never at the network', function () {
        // A new channel starts its Insights reads (Zernio P3); this test counts only the checks.
        Queue::fake([BootstrapAccountAnalytics::class, CollectAccountDailySnapshot::class]);
        Http::fake(['zernio.test/api/v1/accounts*' => Http::response(['accounts' => [['_id' => 'acc_fb', 'platform' => 'facebook']], 'statusCounts' => ['disconnected' => 0]])]);
        $channel = znChannel($this->team, Platform::Facebook, 'acc_fb');
        $verifier = app(ConnectionVerifier::class);

        expect($verifier->verify($channel))->toBeTrue()
            ->and($verifier->verifyAccessToken($channel))->toBeTrue()
            ->and($verifier->refreshToken($channel))->toBeFalse();
        Http::assertSentCount(3);
    });

    it('checks a managed Google Business channel without asking for a native location', function () {
        Http::fake(['zernio.test/api/v1/accounts*' => Http::response(['accounts' => [['_id' => 'acc_gbp', 'platform' => 'googlebusiness']], 'statusCounts' => ['disconnected' => 0]])]);

        expect(app(ConnectionVerifier::class)->verify(znChannel($this->team, Platform::GoogleBusiness, 'acc_gbp')))->toBeTrue();
    });

    it('names the network when the Zernio account is gone', function () {
        Http::fake(['zernio.test/api/v1/accounts*' => Http::response(['accounts' => [], 'statusCounts' => ['disconnected' => 0]])]);

        expect(fn () => app(ConnectionVerifier::class)->verify(znChannel($this->team, Platform::Instagram, 'acc_ig')))
            ->toThrow(TokenExpiredException::class, 'This Instagram is no longer connected in Zernio.');
    });

    it('keeps managed channels out of token refreshes, and out of analytics only while Zernio analytics are off', function () {
        $managed = znChannel($this->team, Platform::Instagram, 'acc_ig', ['token_expires_at' => now()->addMinutes(5)]);
        $page = znChannel($this->team, Platform::ZernioLinkedInPage, 'acc_page');
        $native = SocialAccount::factory()->create(['workspace_id' => $this->team->id, 'platform' => Platform::Instagram]);

        expect(SocialAccount::query()->withoutZernioManaged()->pluck('id')->all())->toBe([$native->id])
            ->and(SocialAccount::query()->includedInAnalytics()->pluck('id')->all())->toEqualCanonicalizing([$managed->id, $page->id, $native->id]);

        config(['tantra.zernio.analytics' => false]);

        expect(SocialAccount::query()->includedInAnalytics()->pluck('id')->all())->toEqualCanonicalizing([$page->id, $native->id])
            ->and(SocialAccount::query()->readableForAnalytics()->pluck('id')->all())->not->toContain($managed->id);
    });
});

describe('the CRM endpoints', function () {
    it('lists the team channels with how each is connected', function () {
        $managed = znChannel($this->team, Platform::Instagram, 'acc_ig', ['display_name' => 'Tantra IG']);
        SocialAccount::factory()->create(['workspace_id' => $this->team->id, 'platform' => Platform::LinkedIn, 'display_name' => 'Adi']);

        $rows = collect(znCrm($this, 'publish/channels', ['workspace' => 'ws_team'])->assertOk()->json('data'));

        expect($rows->firstWhere('name', 'Tantra IG'))->toMatchArray(['via' => 'zernio', 'zernio_account_id' => 'acc_ig', 'connected' => true])
            ->and($rows->firstWhere('name', 'Tantra IG')['connected_at'])->toBe($managed->created_at->toIso8601String())
            ->and($rows->firstWhere('name', 'Adi'))->toMatchArray(['via' => null, 'zernio_account_id' => null]);
    });

    it('lists the team Zernio accounts by the CRM network key', function () {
        znChannel($this->team, Platform::Instagram, 'acc_ig', ['display_name' => 'Tantra IG', 'username' => 'tantra.app']);
        znChannel($this->team, Platform::ZernioLinkedInPage, 'acc_page', ['display_name' => 'Tantra page', 'status' => Status::Disconnected]);
        SocialAccount::factory()->create(['workspace_id' => $this->team->id, 'platform' => Platform::Instagram]);
        $other = Workspace::factory()->create();
        znChannel($other, Platform::X, 'acc_not_ours');

        $rows = collect(znCrm($this, 'publish/zernio-accounts', ['workspace' => 'ws_team'])->assertOk()->json('data'));

        expect($rows->pluck('zernio_account_id')->all())->toEqualCanonicalizing(['acc_ig', 'acc_page'])
            ->and($rows->firstWhere('zernio_account_id', 'acc_ig'))->toMatchArray(['network' => 'instagram', 'name' => 'Tantra IG', 'username' => 'tantra.app', 'status' => 'connected'])
            ->and($rows->firstWhere('zernio_account_id', 'acc_page'))->toMatchArray(['network' => 'linkedin-page', 'status' => 'disconnected']);
    });

    it('disconnects a Zernio account at Zernio and here', function () {
        Http::fake(['zernio.test/api/v1/accounts/acc_ig' => Http::response(['message' => 'Account disconnected', 'gracePeriodEndsAt' => now()->addHour()->toIso8601String()])]);
        $channel = znChannel($this->team, Platform::Instagram, 'acc_ig');

        znCrm($this, 'publish/zernio-disconnect', ['workspace' => 'ws_team', 'zernio_account_id' => 'acc_ig'])->assertOk()->assertJsonPath('data.disconnected', true);

        expect(SocialAccount::query()->find($channel->id))->toBeNull();
        Http::assertSent(fn (Request $r): bool => $r->method() === 'DELETE' && $r->url() === 'https://zernio.test/api/v1/accounts/acc_ig');
    });

    it('counts an account Zernio no longer has as disconnected', function () {
        Http::fake(['zernio.test/api/v1/accounts/acc_gone' => Http::response(['error' => 'Not found'], 404)]);
        $channel = znChannel($this->team, Platform::X, 'acc_gone');

        znCrm($this, 'publish/zernio-disconnect', ['workspace' => 'ws_team', 'zernio_account_id' => 'acc_gone'])->assertOk();
        expect(SocialAccount::query()->find($channel->id))->toBeNull();
    });

    it('keeps the channel when Zernio fails, and never touches another team', function () {
        Http::fake(['zernio.test/api/v1/accounts/acc_ig' => Http::response(['error' => 'Down'], 500)]);
        $channel = znChannel($this->team, Platform::Instagram, 'acc_ig');
        $theirs = znChannel(Workspace::factory()->create(), Platform::X, 'acc_theirs');

        znCrm($this, 'publish/zernio-disconnect', ['workspace' => 'ws_team', 'zernio_account_id' => 'acc_ig'])->assertStatus(502)->assertJsonPath('error', 'zernio_failed');
        znCrm($this, 'publish/zernio-disconnect', ['workspace' => 'ws_team', 'zernio_account_id' => 'acc_theirs'])->assertNotFound();

        expect(SocialAccount::query()->find($channel->id))->not->toBeNull()
            ->and(SocialAccount::query()->find($theirs->id))->not->toBeNull();
    });
});

describe('the webhook', function () {
    it('marks the channels of a disconnected Zernio account disconnected', function () {
        $channel = znChannel($this->team, Platform::Instagram, 'acc_ig');
        // A native channel in another workspace whose network id happens to match is never touched.
        $native = SocialAccount::factory()->create(['workspace_id' => Workspace::factory()->create()->id, 'platform' => Platform::Instagram, 'platform_user_id' => 'acc_ig']);
        $body = json_encode(['id' => 'evt_9', 'event' => 'account.disconnected', 'account' => [
            'accountId' => 'acc_ig', 'profileId' => 'prof_1', 'platform' => 'instagram', 'username' => 'tantra.app',
            'disconnectionType' => 'unintentional', 'reason' => 'Token expired',
        ]]);

        $this->call('POST', route('tantra.webhooks.zernio'), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_ZERNIO_SIGNATURE' => 'bad'], $body)->assertStatus(400);
        expect($channel->fresh()->status)->toBe(Status::Connected);

        $this->call('POST', route('tantra.webhooks.zernio'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_ZERNIO_SIGNATURE' => hash_hmac('sha256', $body, 'whsec'),
        ], $body)->assertOk();

        expect($channel->fresh()->status)->toBe(Status::Disconnected)
            ->and($channel->fresh()->error_message)->toBe('Zernio: Token expired')
            ->and($native->fresh()->status)->toBe(Status::Connected);
    });
});

describe('Content > Channels', function () {
    beforeEach(function () {
        oneGatewaySetUp($this);
        $result = createApiTestToken();
        subscribeAccount($result['user']->account);
        $this->gwOwner = $result['user'];
        $this->ws = $result['workspace'];
        $this->gwOwner->forceFill(['clerk_user_id' => ONE_GW_CLERK])->save();
    });

    it('deletes a managed channel at Zernio when it is disconnected', function () {
        Http::fake(['zernio.test/api/v1/accounts/acc_th' => Http::response(['message' => 'ok'])]);
        $channel = znChannel($this->ws, Platform::Threads, 'acc_th');

        oneGatewayCall($this, 'DELETE', "/api/gateway/tantra/channels/{$channel->id}")->assertOk();

        expect(SocialAccount::query()->find($channel->id))->toBeNull();
        Http::assertSent(fn (Request $r): bool => $r->method() === 'DELETE' && $r->url() === 'https://zernio.test/api/v1/accounts/acc_th');
    });

    it('never calls Zernio for a native channel', function () {
        // The native channel's own analytics calls are answered; only Zernio must stay untouched.
        Http::fake();
        $channel = SocialAccount::factory()->create(['workspace_id' => $this->ws->id, 'platform' => Platform::Threads]);

        oneGatewayCall($this, 'DELETE', "/api/gateway/tantra/channels/{$channel->id}")->assertOk();

        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), 'zernio.test'));
    });
});
