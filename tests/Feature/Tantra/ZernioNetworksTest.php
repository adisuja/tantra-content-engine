<?php

declare(strict_types=1);

use App\Enums\PostPlatform\ContentType;
use App\Enums\SocialAccount\Platform;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use App\Support\PostPlatformMetaRules;
use App\Tantra\Zernio\ZernioAccounts;
use App\Tantra\Zernio\ZernioPublisher;
use App\Tantra\Zernio\ZernioPublishException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/OneContent/GatewayHelpers.php';

// tantra: Zernio connections PRD, new networks lane. Snapchat, WhatsApp, Slack and Reddit have no app here: Zernio connects
// and publishes them. Telegram, Discord and Bluesky connect natively or through Zernio. Reddit and Snapchat stay off until
// Zernio offers them (tantra.zernio.unavailable). Every Zernio call is faked.

const ZNN_RETURN = 'https://crm.usetantra.com/content/channels';

beforeEach(function () {
    Cache::flush();
    Mail::fake();
    config([
        'tantra.zernio.key' => 'test-key',
        'tantra.zernio.url' => 'https://zernio.test/api/v1',
        'tantra.zernio.webhook_secret' => 'whsec',
        'tantra.zernio.logo_url' => null,
        'tantra.zernio.unavailable' => 'reddit,snapchat',
    ]);
    $this->owner = User::factory()->create();
    $this->team = Workspace::factory()->create(['account_id' => $this->owner->account_id, 'user_id' => $this->owner->id, 'name' => 'Tantra']);
    $this->admin = workspaceMember($this->team, 'admin', ['email' => 'dana@example.test']);
    config([
        'tantra.engagement_channels.key' => 'crm-key',
        'tantra.engagement_channels.workspaces' => "ws_team={$this->team->id}",
    ]);
});

function znnConnect(object $test, array $over = []): TestResponse
{
    return $test->withHeaders(['Authorization' => 'Bearer crm-key', 'X-Tantra-Client' => 'crm-content'])
        ->postJson('/api/tantra/engagement/publish/connect', ['workspace' => 'ws_team', 'actor_email' => 'dana@example.test', 'return_url' => ZNN_RETURN, ...$over]);
}

function znnChannel(Workspace $workspace, Platform $platform, string $accountId, array $meta = []): SocialAccount
{
    return SocialAccount::factory()->create([
        'workspace_id' => $workspace->id,
        'platform' => $platform,
        'platform_user_id' => $accountId,
        'access_token' => ZernioAccounts::MANAGED_TOKEN,
        'refresh_token' => null,
        'token_expires_at' => null,
        'scopes' => [],
        'meta' => ['via' => 'zernio', 'zernio_account_id' => $accountId, 'zernio_profile_id' => 'prof_1', ...$meta],
    ]);
}

function znnPost(object $test, SocialAccount $channel, ?ContentType $type = null, array $meta = [], string $content = 'Doors open at six.'): Post
{
    $post = Post::factory()->forAccount($channel, $type)->create(['user_id' => $test->admin->id, 'content' => $content, 'meta' => $meta]);
    $post->setRelation('socialAccount', $channel);

    return $post;
}

describe('platforms', function () {
    it('adds the networks only Zernio connects, with their own rules', function () {
        expect(Platform::Snapchat->maxImages())->toBe(1)
            ->and(Platform::Snapchat->supportsTextOnly())->toBeFalse()
            ->and(Platform::Snapchat->maxContentLength())->toBe(160)
            ->and(Platform::Slack->maxContentLength())->toBe(40000)
            ->and(Platform::Slack->maxImages())->toBe(10)
            ->and(Platform::Reddit->maxImages())->toBe(20)
            ->and(Platform::WhatsApp->acceptsRepurposeDestination())->toBeFalse()
            ->and(ContentType::defaultFor(Platform::Snapchat))->toBe(ContentType::SnapchatStory)
            ->and(ContentType::SnapchatStory->isCaptionless())->toBeTrue()
            ->and(ContentType::SnapchatSpotlight->supportsImage())->toBeFalse()
            ->and(ContentType::SlackMessage->requiresMedia())->toBeFalse()
            ->and(ContentType::RedditPost->platform())->toBe(Platform::Reddit);
    });

    it('never offers them as native cards in the Engine', function (Platform $platform) {
        expect($platform->isZernioOnly())->toBeTrue()
            ->and($platform->isConnectable())->toBeFalse();
    })->with([Platform::Snapchat, Platform::WhatsApp, Platform::Slack, Platform::Reddit]);

    it('keeps Reddit and Snapchat off until Zernio offers them', function () {
        expect(ZernioAccounts::available('slack'))->toBeTrue()
            ->and(ZernioAccounts::available(Platform::WhatsApp))->toBeTrue()
            ->and(ZernioAccounts::available('reddit'))->toBeFalse()
            ->and(ZernioAccounts::available(Platform::Snapchat))->toBeFalse();

        config(['tantra.zernio.unavailable' => 'reddit']);
        expect(ZernioAccounts::available('snapchat'))->toBeTrue();

        config(['tantra.zernio.key' => null]);
        expect(ZernioAccounts::available('slack'))->toBeFalse();
    });

    it('labels every new content type and ships every new logo', function () {
        foreach (['snapchat_story', 'snapchat_spotlight', 'whatsapp_message', 'slack_message', 'reddit_post'] as $type) {
            expect(trans("posts.content_types.{$type}.label"))->not->toBe("posts.content_types.{$type}.label");
        }
        foreach (['snapchat', 'whatsapp', 'slack', 'reddit'] as $network) {
            expect(public_path("images/accounts/{$network}.png"))->toBeFile();
        }
    });
});

describe('connect', function () {
    it('connects the new networks through Zernio', function (string $network) {
        $r = znnConnect($this, ['network' => $network])->assertOk();

        expect($r->json('data.provider'))->toBe('zernio')
            ->and($r->json('data.url'))->toStartWith(route('tantra.zernio-connect'));
    })->with(['whatsapp', 'slack', 'telegram', 'discord', 'bluesky']);

    it('leaves the native flow of Telegram, Discord and Bluesky as it was when the CRM asks for it', function (string $network) {
        // Their native connect is a form in the Engine, not a signed link, so the native ask answers no_link as before.
        znnConnect($this, ['network' => $network, 'provider' => 'native'])->assertNotFound()->assertJsonPath('error', 'no_link');
    })->with(['telegram', 'discord', 'bluesky']);

    it('refuses the native path for a network that has no app here', function () {
        znnConnect($this, ['network' => 'slack', 'provider' => 'native'])->assertStatus(422)->assertJsonPath('error', 'no_native_app');
    });

    it('refuses Reddit and Snapchat while Zernio cannot connect them', function (string $network) {
        znnConnect($this, ['network' => $network])->assertStatus(409)->assertJsonPath('error', 'network_unavailable');
    })->with(['reddit', 'snapchat']);

    it('stores the channel a Discord account was bound to', function () {
        $row = ZernioAccounts::upsert($this->team, Platform::Discord, [
            '_id' => 'acc_dc', 'platform' => 'discord', 'displayName' => 'Tantra Community',
            'metadata' => ['channelId' => '1234567890', 'channelName' => 'announcements'],
        ], 'prof_1');

        expect(data_get($row->meta, 'zernio_channel_id'))->toBe('1234567890')
            ->and(data_get($row->meta, 'zernio_channel_name'))->toBe('announcements')
            ->and(ZernioAccounts::managed($row))->toBeTrue()
            ->and(ZernioAccounts::crmNetwork($row))->toBe('discord');
    });
});

describe('publishing', function () {
    beforeEach(function () {
        Http::fake(['zernio.test/api/v1/posts' => Http::response(['post' => [
            '_id' => 'zp_1', 'status' => 'published',
            'platforms' => [['status' => 'published', 'platformPostUrl' => 'https://example.test/p/1']],
        ]], 201)]);
    });

    it('sends each new network its Zernio name and options', function (Platform $platform, ?ContentType $type, array $channelMeta, array $postMeta, string $network, array $specific) {
        $channel = znnChannel($this->team, $platform, 'acc_'.$network, $channelMeta);
        $post = znnPost($this, $channel, $type, $postMeta);

        expect(app(ZernioPublisher::class)->publish($post))->toBe(['id' => 'zp_1', 'url' => 'https://example.test/p/1']);

        Http::assertSent(function (Request $r) use ($network, $specific): bool {
            $target = $r['platforms'][0];

            return $target['platform'] === $network
                && $target['accountId'] === 'acc_'.$network
                && (array) $target['platformSpecificData'] == $specific;
        });
    })->with([
        'snapchat story' => [Platform::Snapchat, null, [], [], 'snapchat', ['contentType' => 'story']],
        'snapchat spotlight' => [Platform::Snapchat, ContentType::SnapchatSpotlight, [], [], 'snapchat', ['contentType' => 'spotlight']],
        'slack' => [Platform::Slack, null, [], [], 'slack', []],
        'telegram' => [Platform::Telegram, null, [], [], 'telegram', ['parseMode' => 'HTML']],
        'discord, the connect channel' => [Platform::Discord, null, ['zernio_channel_id' => '111'], [], 'discord', ['channelId' => '111']],
        'discord, the picked channel' => [Platform::Discord, null, ['zernio_channel_id' => '111'], ['channel_id' => '222'], 'discord', ['channelId' => '222']],
        'bluesky' => [Platform::Bluesky, null, [], [], 'bluesky', []],
        'reddit' => [Platform::Reddit, null, [], ['subreddit' => 'revops'], 'reddit', ['subreddit' => 'revops']],
    ]);

    it('never publishes a post to WhatsApp', function () {
        $channel = znnChannel($this->team, Platform::WhatsApp, 'acc_wa');
        $post = znnPost($this, $channel);

        expect(fn () => app(ZernioPublisher::class)->publish($post))->toThrow(ZernioPublishException::class, 'not posts');
        Http::assertNothingSent();
    });

    it('lets a Zernio Discord channel post without picking a channel', function () {
        $zernio = znnChannel($this->team, Platform::Discord, 'acc_dc', ['zernio_channel_id' => '111']);
        $native = SocialAccount::factory()->create(['workspace_id' => $this->team->id, 'platform' => Platform::Discord]);

        expect(PostPlatformMetaRules::requiredMetaViolation($zernio, []))->toBeNull()
            ->and(PostPlatformMetaRules::requiredMetaViolation($native, [])[0] ?? null)->toBe('channel_id');
    });
});
