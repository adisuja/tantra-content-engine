<?php

declare(strict_types=1);

namespace App\Tantra\LinkedIn;

use App\Enums\Post\PublishStatus;
use App\Enums\Post\Status as PostStatus;
use App\Enums\PostPlatform\ContentType;
use App\Enums\SocialAccount\Platform;
use App\Enums\SocialAccount\Status;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Rules\ContentTypeCompatibleWithMedia;
use App\Tantra\Unipile\UnipileClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * tantra: Part D2 (Adithya, 16 Dec 2026): one LinkedIn connection per person. A person's LinkedIn profile posts go out
 * through their Sending account (their Unipile session in the Tantra app), not a separate Content sign in.
 *
 * The Tantra app (behind its switch content_linkedin_one_account) names, per person, the Content LinkedIn channel and the
 * Unipile account of their running Sending account. Here:
 *  - the account must be in Unipile, a LinkedIn account, connected, and carry the channel's name (identity check);
 *  - the person's Unipile channel in the same workspace is found or made (platform unipile-linkedin, that account);
 *  - the old channel's posts that have not gone out move to it: same post id, text, time, approval and review item;
 *    the platform and content type become the Unipile ones; polls stay (Unipile cannot post a poll);
 *  - the old channel is kept as it is (token, status, history, analytics) and marked meta.replaced_by.
 * Clearing (rollback) moves the still unpublished moved posts back and lifts the mark. Nothing is ever deleted.
 */
final class SendingAccountRoute
{
    /** Post states that have not gone out and are not going out right now. */
    private const MOVABLE = [PostStatus::Draft, PostStatus::PendingApproval, PostStatus::Scheduled, PostStatus::Failed];

    public function __construct(private readonly UnipileClient $unipile) {}

    /**
     * @param  list<string>  $workspaceIds  the team's Engine workspaces
     * @param  list<array{channel: string, unipile_account_id: ?string}>  $routes
     * @return list<array<string, mixed>>
     */
    public function run(array $workspaceIds, array $routes, bool $apply): array
    {
        $accounts = null;
        $out = [];
        foreach ($routes as $r) {
            $channel = SocialAccount::query()->whereIn('workspace_id', $workspaceIds)->whereKey($r['channel'])->first();
            if ($channel === null || $channel->platform !== Platform::LinkedIn) {
                $out[] = ['channel' => $r['channel'], 'result' => 'refused', 'reason' => 'Not a LinkedIn profile channel of this team.'];

                continue;
            }
            $base = ['channel' => $channel->id, 'name' => $channel->display_name];
            $accountId = $r['unipile_account_id'] ?? null;
            if ($accountId === null || $accountId === '') {
                $out[] = [...$base, ...$this->clear($channel, $apply)];

                continue;
            }
            try {
                $accounts ??= collect($this->unipile->allAccounts()['items']);
            } catch (Throwable $e) {
                report($e);

                return [['result' => 'refused', 'reason' => 'The Sending accounts could not be read, so nothing changed.']];
            }
            $a = $accounts->first(fn (array $x): bool => ($x['id'] ?? null) === $accountId);
            $refuse = match (true) {
                $a === null => 'The Sending account is not connected any more.',
                Str::upper((string) ($a['type'] ?? $a['provider'] ?? '')) !== 'LINKEDIN' => 'The Sending account is not a LinkedIn account.',
                UnipileClient::statusOf($a) !== 'connected' => 'The Sending account is not connected.',
                self::norm($a['name'] ?? '') !== self::norm($channel->display_name) => 'The Sending account carries another name, so it was not matched.',
                default => null,
            };
            if ($refuse !== null) {
                $out[] = [...$base, 'result' => 'refused', 'reason' => $refuse];

                continue;
            }
            $out[] = [...$base, ...$this->route($channel, $accountId, $apply)];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function route(SocialAccount $old, string $accountId, bool $apply): array
    {
        $target = SocialAccount::query()->where('workspace_id', $old->workspace_id)->where('platform', Platform::UnipileLinkedIn)->where('platform_user_id', $accountId)->first();
        // The person's Sending session got a new account id: posts waiting on the channel they were routed to before move on too.
        $previous = ($prev = data_get($old->meta, 'replaced_by')) !== null && $prev !== $target?->id ? SocialAccount::query()->find($prev) : null;
        [$posts, $mediaKept] = $this->split($this->movable($old)->merge($previous ? $this->movable($previous) : []));
        $plan = [
            'result' => $apply ? 'routed' : 'would_route',
            'unipile_account_id' => $accountId,
            'new_channel' => $target?->id,
            'new_channel_made' => $target === null,
            'posts_moved' => $posts->count(),
            'polls_kept' => $this->polls($old),
            'media_kept' => $mediaKept,
            'already' => data_get($old->meta, 'replaced_by') !== null && data_get($old->meta, 'replaced_by') === $target?->id,
        ];
        if (! $apply) {
            return $plan;
        }

        DB::transaction(function () use ($old, $accountId, &$target, $posts, $previous): void {
            $target ??= SocialAccount::query()->create([
                'workspace_id' => $old->workspace_id,
                'platform' => Platform::UnipileLinkedIn,
                'platform_user_id' => $accountId,
                'username' => '',
                'display_name' => $old->display_name,
                'avatar_url' => $old->getRawOriginal('avatar_url'),
                'access_token' => 'unipile-managed',
                'status' => Status::Connected,
                'timezone' => $old->timezone,
                'posting_schedule' => $old->posting_schedule,
                'meta' => ['provider' => 'unipile', 'placed_by' => 'sending_account', 'replaces' => $old->id],
            ]);
            if ($target->status !== Status::Connected || data_get($target->meta, 'standby')) {
                $target->forceFill(['status' => Status::Connected, 'meta' => [...(array) $target->meta, 'standby' => null, 'replaces' => $old->id]])->save();
            }
            foreach ($posts as $post) {
                self::moveLocked($post->id, $target, ['moved_from' => $old->id]);
            }
            $old->forceFill(['meta' => [...(array) $old->fresh()->meta, 'replaced_by' => $target->id, 'replaced_at' => now()->toIso8601ZuluString()]])->save();
            if ($previous !== null && data_get($previous->meta, 'placed_by') === 'sending_account') {
                $previous->forceFill(['meta' => [...(array) $previous->fresh()->meta, 'standby' => true]])->save();
            }
        });
        Log::info('tantra: LinkedIn channel routed to the Sending account', ['old' => $old->id, 'new' => $target->id, 'account' => $accountId, 'posts' => $posts->count()]);

        return [...$plan, 'new_channel' => $target->id, 'new_channel_made' => $plan['new_channel'] === null];
    }

    /** Rollback: unpublished moved posts go back; the mark is lifted; the Unipile channel stays, set aside. @return array<string, mixed> */
    private function clear(SocialAccount $old, bool $apply): array
    {
        $targetId = data_get($old->meta, 'replaced_by');
        if ($targetId === null) {
            return ['result' => 'unchanged', 'reason' => 'Not routed.'];
        }
        $target = SocialAccount::query()->find($targetId);
        // Every post still waiting on a channel this route made goes back (posts made there after routing too), so nothing goes out
        // through the set aside channel. On a channel that existed before, only the posts the route moved.
        $made = $target !== null && data_get($target->meta, 'placed_by') === 'sending_account';
        $back = $target === null ? collect() : $this->movable($target)->filter(fn (Post $p): bool => $made || data_get($p->meta, 'moved_from') === $old->id)->values();
        if (! $apply) {
            return ['result' => 'would_clear', 'posts_moved_back' => $back->count()];
        }
        DB::transaction(function () use ($old, $target, $back): void {
            foreach ($back as $post) {
                self::moveLocked($post->id, $old, ['moved_from' => null]);
            }
            $meta = (array) $old->fresh()->meta;
            unset($meta['replaced_by'], $meta['replaced_at']);
            $old->forceFill(['meta' => $meta])->save();
            if ($target !== null && data_get($target->meta, 'placed_by') === 'sending_account') {
                $target->forceFill(['meta' => [...(array) $target->fresh()->meta, 'standby' => true]])->save();
            }
        });

        return ['result' => 'cleared', 'posts_moved_back' => $back->count()];
    }

    /** @return \Illuminate\Support\Collection<int, Post> */
    private function movable(SocialAccount $channel): \Illuminate\Support\Collection
    {
        return Post::query()->where('social_account_id', $channel->id)->whereIn('status', self::MOVABLE)->get()
            ->filter(fn (Post $p): bool => self::canMove($p))->values();
    }

    /** Not out, not going out now, no publish attempt on record, not a poll (Unipile cannot post one). */
    private static function canMove(Post $p): bool
    {
        return in_array($p->status, self::MOVABLE, true)
            && $p->published_at === null && blank($p->platform_post_id)
            && ! in_array($p->publish_status, [PublishStatus::Published, PublishStatus::Publishing, PublishStatus::Retrying], true)
            && $p->content_type !== ContentType::LinkedInPoll
            && blank(data_get($p->meta, 'unipile_attempt_at')) && blank(data_get($p->meta, 'unipile_post_id'));
    }

    /**
     * Posts whose media the Unipile post type cannot carry (more images or larger files than it takes) stay where they are.
     *
     * @param  \Illuminate\Support\Collection<int, Post>  $posts
     * @return array{0: \Illuminate\Support\Collection<int, Post>, 1: int}
     */
    private function split(\Illuminate\Support\Collection $posts): array
    {
        [$ok, $kept] = $posts->partition(function (Post $p): bool {
            if ($p->content_type !== ContentType::LinkedInPost || empty($p->media)) {
                return true;
            }

            return ContentTypeCompatibleWithMedia::errorsFor([['key' => 'media', 'content_type' => ContentType::UnipileLinkedInPost->value]], (array) $p->media, $p->workspace) === [];
        });

        return [$ok->values(), $kept->count()];
    }

    /** Move one post under a row lock, re-checked, so a post the scheduler picked up in between is never moved. @param array<string, mixed> $meta */
    private static function moveLocked(string $id, SocialAccount $to, array $meta): void
    {
        $post = Post::query()->whereKey($id)->lockForUpdate()->first();
        if ($post !== null && self::canMove($post)) {
            self::move($post, $to, $meta);
        }
    }

    private function polls(SocialAccount $channel): int
    {
        return Post::query()->where('social_account_id', $channel->id)->whereIn('status', self::MOVABLE)->where('content_type', ContentType::LinkedInPoll)->count();
    }

    /** @param array<string, mixed> $meta */
    private static function move(Post $post, SocialAccount $to, array $meta): void
    {
        $type = match (true) {
            $to->platform === Platform::UnipileLinkedIn && $post->content_type === ContentType::LinkedInPost => ContentType::UnipileLinkedInPost,
            $to->platform === Platform::LinkedIn && $post->content_type === ContentType::UnipileLinkedInPost => ContentType::LinkedInPost,
            default => $post->content_type,
        };
        $post->forceFill([
            'social_account_id' => $to->id,
            'platform' => $to->platform,
            'content_type' => $type,
            ...$to->channelSnapshot(),
            'meta' => array_filter([...(array) $post->meta, ...$meta], fn ($v): bool => $v !== null),
        ])->save();
    }

    public static function replaced(SocialAccount $c): bool
    {
        return filled(data_get($c->meta, 'replaced_by')) || data_get($c->meta, 'standby') === true;
    }

    private static function norm(?string $s): string
    {
        return Str::of((string) $s)->lower()->squish()->value();
    }
}
