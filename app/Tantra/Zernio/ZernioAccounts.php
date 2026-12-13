<?php

declare(strict_types=1);

namespace App\Tantra\Zernio;

use App\Actions\Post\DeleteChannelPosts;
use App\Actions\Post\Queue\ReflowChannelQueue;
use App\Enums\SocialAccount\Platform;
use App\Enums\SocialAccount\Status;
use App\Models\SocialAccount;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * tantra: channels connected through Zernio (tantra-crm docs/crm/PRD_2026_12_13_ZERNIO_SOCIAL_CONNECTIONS.md, P1).
 *
 * A Zernio account is a normal SocialAccount of its native platform (a LinkedIn page keeps ZernioLinkedInPage), marked
 * with meta via = zernio, zernio_account_id and zernio_profile_id. Its platform_user_id is the Zernio account id and it
 * holds no token of its own, so nothing may send it to a network's own API: publishing, checks and refreshes go to
 * Zernio, and analytics skip it until Zernio analytics arrive.
 */
final class ZernioAccounts
{
    public const string VIA = 'zernio';

    public const string MANAGED_TOKEN = 'zernio-managed';

    /** The CRM's network keys that connect through Zernio, and the platform each one is stored as. */
    public const array NETWORKS = [
        'x' => Platform::X,
        'facebook' => Platform::Facebook,
        'instagram' => Platform::Instagram,
        'threads' => Platform::Threads,
        'tiktok' => Platform::TikTok,
        'youtube' => Platform::YouTube,
        'pinterest' => Platform::Pinterest,
        'linkedin-page' => Platform::ZernioLinkedInPage,
        'google_business' => Platform::GoogleBusiness,
        // New networks lane: networks with no app here, and Telegram, Discord and Bluesky, which also connect natively.
        'snapchat' => Platform::Snapchat,
        'whatsapp' => Platform::WhatsApp,
        'slack' => Platform::Slack,
        'telegram' => Platform::Telegram,
        'discord' => Platform::Discord,
        'bluesky' => Platform::Bluesky,
        'reddit' => Platform::Reddit,
    ];

    /**
     * Networks Zernio connects but does not publish posts to: WhatsApp sends messages and broadcasts only
     * (docs.zernio.com/platforms/whatsapp), so its channel serves the inbox.
     */
    public const array NO_POSTS = ['whatsapp'];

    /** Whether Zernio offers this network now: set up here, and not on the tantra.zernio.unavailable list. */
    public static function available(Platform|string $network): bool
    {
        $key = $network instanceof Platform ? (string) (array_search($network, self::NETWORKS, true) ?: $network->value) : $network;
        $off = array_map('trim', explode(',', (string) config('tantra.zernio.unavailable', '')));

        return ZernioClient::configured() && self::isNetwork($key) && ! in_array($key, $off, true);
    }

    /** Whether Zernio publishes posts to this network (WhatsApp it does not). */
    public static function publishes(Platform $platform): bool
    {
        return ! in_array(self::zernioPlatform($platform), self::NO_POSTS, true);
    }

    /** Whether this channel publishes through Zernio. */
    public static function managed(?SocialAccount $account): bool
    {
        return $account !== null
            && ($account->platform === Platform::ZernioLinkedInPage || data_get($account->meta, 'via') === self::VIA);
    }

    /** Zernio's name for a platform. */
    public static function zernioPlatform(Platform $platform): string
    {
        return match ($platform) {
            Platform::X => 'twitter',
            Platform::Facebook => 'facebook',
            Platform::Instagram, Platform::InstagramFacebook => 'instagram',
            Platform::Threads => 'threads',
            Platform::TikTok => 'tiktok',
            Platform::YouTube => 'youtube',
            Platform::Pinterest => 'pinterest',
            Platform::GoogleBusiness => 'googlebusiness',
            Platform::ZernioLinkedInPage, Platform::LinkedInPage, Platform::LinkedIn, Platform::UnipileLinkedIn => 'linkedin',
            default => $platform->value,
        };
    }

    public static function isNetwork(string $network): bool
    {
        return isset(self::NETWORKS[$network]);
    }

    public static function platformFor(string $network): ?Platform
    {
        return self::NETWORKS[$network] ?? null;
    }

    /** The CRM's network key for a managed channel (x, facebook, ..., linkedin-page, google_business). */
    public static function crmNetwork(SocialAccount $account): string
    {
        return (string) (array_search($account->platform, self::NETWORKS, true) ?: $account->platform->value);
    }

    public static function accountId(SocialAccount $account): string
    {
        return (string) (data_get($account->meta, 'zernio_account_id') ?: $account->platform_user_id);
    }

    /**
     * Stores the Zernio account as this workspace's channel: one row per (workspace, platform, Zernio account id),
     * reconnected in place when it is there already.
     *
     * @param  array<string, mixed>  $account  Zernio's account record
     */
    public static function upsert(Workspace $workspace, Platform $platform, array $account, string $profileId): SocialAccount
    {
        $id = (string) ($account['_id'] ?? $account['id'] ?? '');

        $row = SocialAccount::query()
            ->where('workspace_id', $workspace->id)
            ->where('platform', $platform)
            ->where('platform_user_id', $id)
            ->first() ?? new SocialAccount(['workspace_id' => $workspace->id, 'platform' => $platform, 'platform_user_id' => $id]);

        $username = (string) ($account['username'] ?? '');
        $row->fill([
            'username' => $username,
            'display_name' => (string) ($account['displayName'] ?? $account['name'] ?? ($username ?: $platform->label())),
            'avatar_url' => $account['profilePicture'] ?? $account['avatar'] ?? null,
            'access_token' => self::MANAGED_TOKEN,
            'refresh_token' => null,
            'token_expires_at' => null,
            'scopes' => [],
            'status' => Status::Connected,
            'error_message' => null,
            'disconnected_at' => null,
            'meta' => array_filter([
                ...((array) $row->meta),
                'provider' => self::VIA,
                'via' => self::VIA,
                'zernio_account_id' => $id,
                'zernio_profile_id' => $profileId,
                'profile_url' => $account['profileUrl'] ?? null,
                'organization_urn' => data_get($account, 'metadata.organizationUrn') ?? data_get($account, 'organizationUrn'),
                // Discord and Slack: the channel picked on Zernio's connect screen.
                'zernio_channel_id' => data_get($account, 'metadata.channelId') ?? data_get($account, 'metadata.channel.id') ?? data_get($account, 'channelId'),
                'zernio_channel_name' => data_get($account, 'metadata.channelName') ?? data_get($account, 'metadata.channel.name'),
            ], fn ($value): bool => $value !== null),
        ])->save();

        return $row;
    }

    /** Removes the channel here the way Content > Channels does: its unpublished posts go with it. */
    public static function removeLocal(SocialAccount $account): void
    {
        ReflowChannelQueue::withLock([$account->id], fn () => DB::transaction(function () use ($account): void {
            DeleteChannelPosts::forAccount($account);
            $account->delete();
        }));
    }

    /**
     * Deletes the account at Zernio so its monthly charge stops, unless another channel still uses it. A 404 counts as
     * done. Returns whether Zernio no longer has it (or it was kept for another channel).
     */
    public static function forgetAtZernio(SocialAccount $account): bool
    {
        if (! self::managed($account) || ! ZernioClient::configured()) {
            return true;
        }

        $id = self::accountId($account);
        $stillUsed = SocialAccount::query()
            ->whereKeyNot($account->id)
            ->where('platform_user_id', $id)
            ->where(fn ($q) => $q->where('platform', Platform::ZernioLinkedInPage)->orWhere('meta->via', self::VIA))
            ->exists();
        if ($id === '' || $stillUsed) {
            return true;
        }

        try {
            $response = app(ZernioClient::class)->deleteAccount($id);
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        if ($response->successful() || $response->status() === 404) {
            return true;
        }

        Log::warning('Zernio account delete failed', ['zernio_account_id' => $id, 'status' => $response->status()]);

        return false;
    }
}
