<?php

declare(strict_types=1);

namespace App\Tantra\LinkedIn;

use App\Enums\SocialAccount\Platform;
use App\Models\SocialAccount;
use App\Tantra\Unipile\UnipileClient;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * tantra: a profile (photo, headline, name, profile link, followers) for every Unipile LinkedIn channel, read from
 * LinkedIn through the channel's own Unipile account (GET users/me, read only) and stored on the channel itself.
 *
 * LinkedInSync only reads people matched to an Engine user on the Team page (MemberProfile). A channel placed
 * another way (listed by a Tantra API key, named with --person, or a teammate with no match) had no profile row, so it
 * never got a photo or headline (Nelbin and Scott, 13 Dec 2026). This reads the channel directly, matched or not.
 * The photo is copied to tantra/linkedin/{channel id}.jpg because LinkedIn's picture links expire.
 */
final class ChannelProfiles
{
    public const STALE_HOURS = 24;

    public static function path(SocialAccount $channel): string
    {
        return "tantra/linkedin/{$channel->id}.jpg";
    }

    /** @return array{read: int, photos: int, disconnected: int, failed: int} */
    public static function run(UnipileClient $unipile, bool $force = false, ?string $channelId = null): array
    {
        $out = ['read' => 0, 'photos' => 0, 'disconnected' => 0, 'failed' => 0];
        if (! UnipileClient::configured()) {
            return $out;
        }

        $channels = SocialAccount::query()->where('platform', Platform::UnipileLinkedIn)->whereNotNull('platform_user_id')
            ->when($channelId, fn ($q) => $q->whereKey($channelId))->orderBy('created_at')->get()
            ->filter(fn (SocialAccount $c): bool => $force || $channelId !== null || self::due($c));

        foreach ($channels->values() as $i => $channel) {
            if ($i > 0) {
                usleep(1_500_000); // users/me is rate limited
            }
            try {
                $state = self::channel($unipile, $channel);
            } catch (Throwable $e) {
                report($e);
                $state = 'failed';
            }
            match ($state) {
                'photo' => [$out['read']++, $out['photos']++],
                'synced' => $out['read']++,
                'disconnected' => $out['disconnected']++,
                default => $out['failed']++,
            };
        }

        foreach (SocialAccount::query()->where('platform', Platform::LinkedIn)->orderBy('created_at')->get() as $channel) {
            if ($channelId !== null && $channel->id !== $channelId) {
                continue;
            }
            try {
                if (self::direct($channel)) {
                    $out['photos']++;
                    $out['read']++;
                }
            } catch (Throwable $e) {
                report($e);
                $out['failed']++;
            }
        }

        return $out;
    }

    /**
     * A directly connected (OAuth) LinkedIn channel has no Unipile account to read: its photo is the one stored when it
     * connected, copied to tantra/linkedin/{channel id}.jpg so every channel's photo lives at the same address, and its
     * headline comes from the Unipile channel of the same person when there is one.
     */
    public static function direct(SocialAccount $channel): bool
    {
        $path = self::path($channel);
        $meta = (array) ($channel->meta ?? []);
        $changed = false;

        $own = $channel->getRawOriginal('avatar_url');
        if (filled($own) && $own !== $path && ! Storage::exists($path) && Storage::exists($own)) {
            Storage::put($path, (string) Storage::get($own), 'public');
            $changed = true;
        }

        if (blank($meta['linkedin_headline'] ?? null) && filled($channel->display_name)) {
            $name = Str::of($channel->display_name)->lower()->squish()->value();
            $twin = SocialAccount::query()->where('platform', Platform::UnipileLinkedIn)->get()
                ->first(fn (SocialAccount $c): bool => Str::of($c->display_name)->lower()->squish()->value() === $name && filled(data_get($c->meta, 'linkedin_headline')));
            if ($twin !== null) {
                $meta['linkedin_headline'] = data_get($twin->meta, 'linkedin_headline');
                $meta['linkedin_profile_url'] ??= data_get($twin->meta, 'linkedin_profile_url');
                $channel->forceFill(['meta' => array_filter($meta, fn ($v): bool => $v !== null)])->save();
                $changed = true;
            }
        }

        return $changed;
    }

    /** No headline or no photo of its own yet, or not read for a day. */
    public static function due(SocialAccount $channel): bool
    {
        $meta = (array) ($channel->meta ?? []);
        if (data_get($meta, 'linkedin_profile_state') === 'disconnected') {
            return false; // reconnecting the account clears this (TeamChannels::refresh)
        }
        if (blank($meta['linkedin_headline'] ?? null) || $channel->getRawOriginal('avatar_url') !== self::path($channel)) {
            return true;
        }
        $at = $meta['linkedin_synced_at'] ?? null;

        return ! is_string($at) || now()->diffInHours($at, false) < -self::STALE_HOURS;
    }

    /** @return 'photo'|'synced'|'disconnected'|'busy' */
    public static function channel(UnipileClient $unipile, SocialAccount $channel): string
    {
        $answer = $unipile->profile((string) $channel->platform_user_id);
        $meta = (array) ($channel->meta ?? []);
        if ($answer['data'] === null) {
            if (in_array($answer['status'], [401, 403, 404], true)) {
                $channel->forceFill(['meta' => [...$meta, 'linkedin_profile_state' => 'disconnected']])->save();

                return 'disconnected';
            }

            return 'busy';
        }

        $me = $answer['data'];
        $name = trim((string) ($me['display_name'] ?? trim(($me['first_name'] ?? '').' '.($me['last_name'] ?? ''))));
        $source = collect(['public_picture_url_large', 'public_picture_url', 'profile_picture_url'])
            ->map(fn (string $k) => $me[$k] ?? null)->first(fn ($v) => is_string($v) && str_starts_with($v, 'https://'));

        $state = 'synced';
        $avatar = $channel->getRawOriginal('avatar_url');
        $sameSource = $source !== null && Str::before($source, '?') === Str::before((string) ($meta['linkedin_picture_source'] ?? ''), '?');
        if ($source !== null && ! ($sameSource && $avatar === self::path($channel) && Storage::exists(self::path($channel)))) {
            try {
                $image = Http::timeout(20)->get($source)->throw()->body();
                Storage::put(self::path($channel), $image, 'public');
                $avatar = self::path($channel);
                $meta['linkedin_picture_source'] = $source;
                $state = 'photo';
            } catch (Throwable $e) {
                report($e);
            }
        }

        $channel->forceFill([
            'avatar_url' => $avatar,
            'display_name' => $channel->display_name ?: ($name ?: 'LinkedIn'),
            'meta' => array_filter([...$meta,
                'linkedin_name' => $name ?: ($meta['linkedin_name'] ?? null),
                'linkedin_headline' => filled($me['description'] ?? null) ? Str::limit((string) $me['description'], 490, '') : ($meta['linkedin_headline'] ?? null),
                'linkedin_profile_url' => $me['profile_url'] ?? ($meta['linkedin_profile_url'] ?? null),
                'profile_url' => $meta['profile_url'] ?? ($me['profile_url'] ?? null),
                'linkedin_followers' => is_numeric($me['followers_count'] ?? null) ? (int) $me['followers_count'] : ($meta['linkedin_followers'] ?? null),
                'linkedin_synced_at' => now()->toIso8601ZuluString(),
                'linkedin_profile_state' => 'connected',
            ], fn ($v): bool => $v !== null),
        ])->save();

        return $state;
    }
}
