<?php

declare(strict_types=1);

namespace App\Tantra\Review;

use App\Actions\Post\FinalizePostPublication;
use App\Enums\Post\Status as PostStatus;
use App\Models\Post;
use App\Tantra\Billing\PublishingGate;
use App\Tantra\Repurpose\WeeklyCadence;
use App\Tantra\Review\Enums\EventKind;
use App\Tantra\Review\Enums\ReviewStatus;
use App\Tantra\Review\Models\ReviewItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * tantra (17 Dec 2026): what really happened to a Review item's post, so Review never says
 * "Scheduled" for a post that went out, failed, or was never released.
 *
 * - state(): publish_state (scheduled, waiting_release, publishing, published, failed, missed, held, or null) and
 *   publish_error (a reason a person can act on) from the item's posts.
 * - sync(): moves review_status to Published when a post went out, to Failed when every post failed, and back
 *   to Scheduled when a failed post is put back on the schedule.
 * - sweepMissed(): a post of an approved item still waiting more than MISSED_AFTER_MINUTES after its time fails
 *   with a reason (and the usual failure email and CRM mirror), unless the workspace plan holds publishing.
 */
final class PublishTruth
{
    public const MISSED_AFTER_MINUTES = 10;

    public const REASON_MISSED = 'missed_slot';

    public const MISSED_NOT_RELEASED = 'Missed its time: it was approved in Review but never released for publishing. Pick a new time to post it.';

    public const MISSED_NOT_SENT = 'Missed its time: it did not go out within 10 minutes of its slot. Pick a new time to post it.';

    public const HELD = 'Held: publishing is paused for this workspace, so it waits until the plan allows it.';

    /** Review states a post outcome may move. */
    private const SYNCABLE = [ReviewStatus::Approved, ReviewStatus::Scheduled, ReviewStatus::Failed, ReviewStatus::Published];

    /**
     * @param  Collection<int, Post>  $posts
     * @return array{publish_state: string|null, publish_error: string|null}
     */
    public static function state(Collection $posts): array
    {
        if ($posts->isEmpty()) {
            return ['publish_state' => null, 'publish_error' => null];
        }

        $has = fn (PostStatus $s): bool => $posts->contains(fn (Post $p): bool => $p->status === $s);
        $late = fn (Post $p): bool => $p->scheduled_at !== null && $p->scheduled_at->lt(now()->subMinutes(self::MISSED_AFTER_MINUTES));

        if ($has(PostStatus::Published)) {
            return ['publish_state' => 'published', 'publish_error' => null];
        }
        if ($has(PostStatus::Publishing)) {
            return ['publish_state' => 'publishing', 'publish_error' => null];
        }

        $waiting = $posts->filter(fn (Post $p): bool => in_array($p->status, [PostStatus::Scheduled, PostStatus::PendingApproval], true));
        if ($waiting->isNotEmpty()) {
            $first = $waiting->sortBy('scheduled_at')->first();
            if ($late($first)) {
                if ($first->status === PostStatus::Scheduled && ! PublishingGate::allows($first->workspace_id)) {
                    return ['publish_state' => 'held', 'publish_error' => self::HELD];
                }

                return ['publish_state' => 'missed', 'publish_error' => $first->status === PostStatus::PendingApproval ? self::MISSED_NOT_RELEASED : self::MISSED_NOT_SENT];
            }

            return ['publish_state' => $first->status === PostStatus::PendingApproval ? 'waiting_release' : 'scheduled', 'publish_error' => null];
        }

        $failed = $posts->first(fn (Post $p): bool => $p->status === PostStatus::Failed);
        if ($failed !== null) {
            $missed = data_get($failed->error_context, 'reason') === self::REASON_MISSED;

            return ['publish_state' => $missed ? 'missed' : 'failed', 'publish_error' => self::reason($failed)];
        }

        return ['publish_state' => null, 'publish_error' => null];
    }

    /** The failure as a person reads it. */
    public static function reason(Post $post): string
    {
        $message = trim((string) $post->error_message);
        if (data_get($post->error_context, 'reason') === 'duplicate_text' && ! str_contains(mb_strtolower($message), 'already')) {
            return 'Not published: this text is already live on the profile. '.$message;
        }

        return $message !== '' ? $message : 'It failed to publish, with no reason given by the network.';
    }

    /** The Review item whose posts include this one, if any. */
    public static function itemFor(Post $post): ?ReviewItem
    {
        return $post->post_group_id === null ? null : ReviewItem::query()->where('post_group_id', $post->post_group_id)->first();
    }

    /** Moves the item's review_status to match its posts. Returns true when it changed. */
    public static function sync(ReviewItem $item): bool
    {
        if (! in_array($item->review_status, self::SYNCABLE, true)) {
            return false;
        }

        $posts = $item->posts();
        if ($posts->isEmpty()) {
            return false;
        }

        $target = match (true) {
            $posts->contains(fn (Post $p): bool => $p->status === PostStatus::Published) => ReviewStatus::Published,
            $posts->every(fn (Post $p): bool => $p->status === PostStatus::Failed) => ReviewStatus::Failed,
            $posts->contains(fn (Post $p): bool => in_array($p->status, [PostStatus::Scheduled, PostStatus::Publishing], true)) => ReviewStatus::Scheduled,
            default => null,
        };

        if ($target === null || $target === $item->review_status) {
            return false;
        }
        // A published item never goes back.
        if ($item->review_status === ReviewStatus::Published) {
            return false;
        }

        DB::transaction(function () use ($item, $target, $posts): void {
            $item->review_status = $target;
            $item->save();
            $url = $posts->pluck('platform_url')->filter()->first();
            $failed = $posts->first(fn (Post $p): bool => $p->status === PostStatus::Failed);
            $note = match ($target) {
                ReviewStatus::Published => 'Published on '.ucfirst((string) $item->platform).'.',
                ReviewStatus::Failed => 'Not published: '.($failed ? self::reason($failed) : 'it failed.'),
                default => 'Back on the schedule.',
            };
            $item->record(EventKind::Comment, null, $note, array_filter(['publish_state' => $target->value, 'post_url' => $url]));
            if ($target === ReviewStatus::Published) {
                WeeklyCadence::baseline($item);
            }
        });

        return true;
    }

    /** Cache key the scheduler (posts:process-scheduled) stamps on every run. */
    public const string SCHEDULER_HEARTBEAT = 'tantra:scheduler:heartbeat';

    /** Called at the start of every posts:process-scheduled run. */
    public static function markSchedulerAlive(): void
    {
        Cache::put(self::SCHEDULER_HEARTBEAT, now()->getTimestamp(), now()->addMinutes(10));
    }

    /** True when the scheduler ran in the last 2 minutes, so a still-scheduled late post is really stuck. */
    public static function schedulerAlive(): bool
    {
        $at = Cache::get(self::SCHEDULER_HEARTBEAT);

        return is_numeric($at) && (int) $at >= now()->subMinutes(2)->getTimestamp();
    }

    /**
     * Fails every post of an approved item still waiting past its time.
     *
     * @return list<string> ids of the posts marked missed
     */
    public static function sweepMissed(bool $dryRun = false): array
    {
        $groups = ReviewItem::query()
            ->whereIn('review_status', [ReviewStatus::Approved->value, ReviewStatus::Scheduled->value])
            ->whereNotNull('post_group_id')
            ->pluck('post_group_id');
        if ($groups->isEmpty()) {
            return [];
        }

        $schedulerAlive = self::schedulerAlive();
        $marked = [];
        Post::query()
            ->whereIn('post_group_id', $groups)
            ->whereIn('status', [PostStatus::Scheduled->value, PostStatus::PendingApproval->value])
            ->where('scheduled_at', '<', now()->subMinutes(self::MISSED_AFTER_MINUTES))
            ->orderBy('scheduled_at')
            ->each(function (Post $post) use ($dryRun, $schedulerAlive, &$marked): void {
                // A scheduled post is the scheduler's to send: it publishes any late one on its next run, so only fail
                // it when the scheduler is demonstrably running (it would have claimed the post) and the plan allows it.
                if ($post->status === PostStatus::Scheduled && (! $schedulerAlive || ! PublishingGate::allows($post->workspace_id))) {
                    return;
                }
                $marked[] = $post->id;
                if ($dryRun) {
                    return;
                }
                // Atomic claim, the same way the scheduler claims a due post (scheduled to publishing): whichever
                // runs first wins, so a post the scheduler is sending this minute is never also failed here.
                $claimed = Post::query()->whereKey($post->id)->where('status', $post->status->value)
                    ->update(['status' => PostStatus::Publishing->value]);
                if ($claimed !== 1) {
                    array_pop($marked);

                    return;
                }
                $message = $post->status === PostStatus::PendingApproval ? self::MISSED_NOT_RELEASED : self::MISSED_NOT_SENT;
                $post->markPublicationFailed($message, [
                    'category' => 'missed_slot',
                    'reason' => self::REASON_MISSED,
                    'missed_at' => now()->toIso8601String(),
                    'was' => $post->status->value,
                ]);
                app(FinalizePostPublication::class)->handle($post->fresh());
            });

        return $marked;
    }
}
