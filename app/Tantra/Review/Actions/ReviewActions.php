<?php

declare(strict_types=1);

namespace App\Tantra\Review\Actions;

use App\Actions\Post\Queue\ListFreeQueueSlots;
use App\Actions\Post\Queue\ReflowChannelQueue;
use App\Actions\Post\UpdatePost;
use App\Enums\Post\PublishStatus;
use App\Enums\Post\ScheduleMode;
use App\Enums\Post\Status as PostStatus;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\User;
use App\Tantra\Kit\KitEvents;
use App\Tantra\Manual\ManualTask;
use App\Tantra\Manual\ManualTasks;
use App\Tantra\Review\Enums\EventKind;
use App\Tantra\Review\Enums\ReviewStatus;
use App\Tantra\Review\Messages;
use App\Tantra\Review\Models\ReviewItem;
use App\Tantra\Review\Models\WorkspaceSettings;
use App\Tantra\Review\ReviewGate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * tantra: the review actions (PRD 10.2 and 10.3). Every action writes an event;
 * review_status is the cached projection of those events.
 */
final class ReviewActions
{
    public const UNAPPROVE_CUTOFF_MINUTES = 10;

    /**
     * Approve and schedule: the engine's planned slot when it is free and in the
     * future, otherwise the channel's next free queue slot. Assisted-manual items
     * (X, personal-profile polls) become `approved` and wait for the manual step.
     *
     * @return array{status: string, scheduled_at: string|null, slot_fallback: bool, message: string}
     */
    public static function approve(User $user, ReviewItem $item, ?string $note = null, bool $confirmNumbers = false): array
    {
        ReviewGate::assertReviewOwnerUnlessCrm($user, $item);
        self::assertStatus($item, [ReviewStatus::InReview, ReviewStatus::ChangesRequested]);

        // On the review screen approving also confirms the numbers this person may sign off.
        if ($confirmNumbers) {
            foreach ((array) ($item->numbers_for_signoff ?? []) as $index => $n) {
                if (blank($n['signed_at'] ?? null) && ReviewGate::canSign($user, $item, (string) ($n['signer'] ?? 'owner'))) {
                    self::signOff($user, $item, (int) $index);
                    $item->refresh();
                }
            }
        }

        $open = collect($item->numbers_for_signoff ?? [])->first(fn (array $n): bool => blank($n['signed_at'] ?? null));
        if ($open !== null) {
            $who = $open['signer'] === 'adi' ? 'Adi' : 'the review owner';
            throw ValidationException::withMessages(['review' => "Sign off this number first ({$who}): {$open['text']}"]);
        }

        if ($item->post_group_id === null && ! $item->assisted_manual && DraftMaker::forItem($item, $user)) {
            $item->refresh();
        }

        if ($item->assisted_manual || $item->post_group_id === null) {
            if (! $item->assisted_manual) {
                throw ValidationException::withMessages(['review' => 'Connect your LinkedIn under Channels first, then approve again.']);
            }
            self::settle($item, $user, ReviewStatus::Approved, EventKind::Approve, $note, ['manual' => true]);
            $task = ManualTasks::createFor($item);

            $when = $task->due_at
                ? 'It is yours to post by hand on '.$task->due_at->setTimezone(self::zone($item, null))->format('D j M H:i').'.'
                : 'It is yours to post by hand once its LinkedIn post is scheduled.';

            return ['status' => ReviewStatus::Approved->value, 'scheduled_at' => null, 'slot_fallback' => false, 'message' => 'Approved. '.$when];
        }

        $posts = $item->posts();
        $channelIds = $posts->pluck('social_account_id')->filter()->unique()->values()->all();

        return ReflowChannelQueue::withLock($channelIds, function () use ($user, $item, $posts, $note): array {
            $first = $posts->first();
            /** @var SocialAccount $channel */
            $channel = SocialAccount::query()->findOrFail($first->social_account_id);
            [$at, $fallback] = self::slotFor($item, $channel);

            if ($item->cta_date !== null && CarbonImmutable::parse($at)->setTimezone(self::zone($item, $channel))->toDateString() >= $item->cta_date->toDateString()) {
                $message = $fallback
                    ? 'The fallback slot is on or after the event. Pick a date or swap to the fallback CTA.'
                    : 'The planned slot is on or after the event. Pick a date or swap to the fallback CTA.';
                $item->record(EventKind::Comment, null, $message, ['blocked' => 'cta_date']);
                throw ValidationException::withMessages(['review' => $message]);
            }

            // Approving in Review IS the approval: the write goes through as the system (no actor), so TryPost's own
            // post approval (PostApproval::isRequired) never parks the posts in pending_approval where nothing
            // releases them (17 Dec 2026: Adithya's approved posts sat unpublished).
            foreach ($posts as $post) {
                UpdatePost::execute($item->workspace, $post, [
                    'status' => PostStatus::Scheduled->value,
                    'scheduled_at' => $at->toIso8601String(),
                ], null);
            }

            $item->slot_fallback = $fallback;
            self::settle($item, $user, ReviewStatus::Scheduled, EventKind::Approve, $note, [
                'scheduled_at' => $at->toIso8601String(),
                'slot_fallback' => $fallback,
                'comments_approved' => [],
            ]);

            $local = $at->setTimezone(self::zone($item, $channel));
            $message = $fallback
                ? 'Moved to '.$local->format('D j M H:i').', the planned slot was taken or past.'
                : 'Scheduled for '.$local->format('D j M H:i').'.';

            return ['status' => ReviewStatus::Scheduled->value, 'scheduled_at' => $at->toIso8601String(), 'slot_fallback' => $fallback, 'message' => $message];
        });
    }

    /** Release one post of an approved item that TryPost's own approval parked (system write, same time). */
    public static function releasePost(ReviewItem $item, Post $post): void
    {
        if ($post->status !== PostStatus::PendingApproval || $post->scheduled_at === null) {
            return;
        }
        $item->loadMissing('workspace');
        UpdatePost::execute($item->workspace, $post, [
            'status' => PostStatus::Scheduled->value,
            'scheduled_at' => $post->scheduled_at->toIso8601String(),
        ], null);
        $item->record(EventKind::Comment, null, 'Released for publishing at its approved time.', ['post_id' => $post->id]);
    }

    /**
     * tantra (17 Dec 2026): move an approved item's post that missed, failed or is waiting to a new time.
     * Same text, same approval; the error is cleared and the duplicate guard still runs when it publishes.
     *
     * @return array{status: string, scheduled_at: string, message: string}
     */
    public static function reschedule(User $user, ReviewItem $item, string $scheduledAt): array
    {
        ReviewGate::assertReviewOwnerUnlessCrm($user, $item);
        self::assertStatus($item, [ReviewStatus::Approved, ReviewStatus::Scheduled, ReviewStatus::Failed]);
        $item->loadMissing('workspace');

        $posts = $item->posts();
        if ($posts->contains(fn (Post $p): bool => in_array($p->status, [PostStatus::Published, PostStatus::Publishing], true))) {
            throw ValidationException::withMessages(['review' => 'It is already published, so it cannot be moved.']);
        }
        $movable = $posts->filter(fn (Post $p): bool => in_array($p->status, [PostStatus::Scheduled, PostStatus::PendingApproval, PostStatus::Failed], true));
        if ($movable->isEmpty()) {
            throw ValidationException::withMessages(['review' => 'There is no post to move.']);
        }
        $channelIds = $movable->pluck('social_account_id')->filter()->unique()->values()->all();
        $channel = $channelIds === [] ? null : SocialAccount::query()->find($channelIds[0]);
        $zone = self::zone($item, $channel);

        // A time with no offset is the item's own local time (what the person picked), never UTC.
        try {
            $raw = trim($scheduledAt);
            $hasOffset = preg_match('/(Z|[+-]\d{2}:?\d{2})$/i', $raw) === 1;
            $at = ($hasOffset ? CarbonImmutable::parse($raw) : CarbonImmutable::parse($raw, $zone))->utc();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['scheduled_at' => 'Give the new time as a date and time.']);
        }
        if ($at->lte(now()->addMinutes(2))) {
            throw ValidationException::withMessages(['scheduled_at' => 'Pick a time in the future.']);
        }
        if ($at->gt(now()->addYear())) {
            throw ValidationException::withMessages(['scheduled_at' => 'Pick a time within the next year.']);
        }
        if ($item->cta_date !== null && $at->setTimezone($zone)->toDateString() >= $item->cta_date->toDateString()) {
            $message = 'That time is on or after the event. Pick an earlier time or swap to the fallback CTA.';
            $item->record(EventKind::Comment, null, $message, ['blocked' => 'cta_date']);
            throw ValidationException::withMessages(['review' => $message]);
        }

        return ReflowChannelQueue::withLock($channelIds, function () use ($user, $item, $movable, $at, $zone): array {
            $ids = $movable->pluck('id')->all();
            foreach (array_unique($movable->pluck('social_account_id')->filter()->all()) as $channelId) {
                // The same slot check approve makes: another post (or a hand-posted poll) already holds this minute.
                $taken = Post::query()->occupyingSlotsOn($channelId, now())->where('scheduled_at', $at)->whereNotIn('posts.id', $ids)->exists()
                    || isset(ManualTask::heldSlotsOn($channelId, now())[$at->getTimestamp()]);
                if ($taken) {
                    throw ValidationException::withMessages(['scheduled_at' => 'Another post already goes out on this channel at that time. Pick another time.']);
                }
            }

            $local = $at->setTimezone($zone)->format('D j M H:i');
            DB::transaction(function () use ($user, $item, $movable, $at, $local): void {
                // The item moves first, so the post listener sees nothing to change and only one event is logged.
                $item->slot_fallback = false;
                $item->review_status = ReviewStatus::Scheduled;
                $item->save();
                foreach ($movable as $post) {
                    $post->forceFill([
                        'status' => PostStatus::Scheduled,
                        'scheduled_at' => $at,
                        'schedule_mode' => ScheduleMode::Custom,
                        'publish_status' => PublishStatus::Pending,
                        'error_message' => null,
                        'error_context' => null,
                        'retry_at' => null,
                    ])->save();
                }
                $item->record(EventKind::Comment, $user, 'Moved to '.$local.'.', ['scheduled_at' => $at->toIso8601String(), 'rescheduled' => true]);
            });

            return ['status' => ReviewStatus::Scheduled->value, 'scheduled_at' => $at->toIso8601String(), 'message' => 'Scheduled for '.$local.'.'];
        });
    }

    public static function unapprove(User $user, ReviewItem $item): void
    {
        ReviewGate::assertReviewOwnerUnlessCrm($user, $item);
        self::assertStatus($item, [ReviewStatus::Scheduled, ReviewStatus::Approved, ReviewStatus::Failed]);

        foreach ($item->posts() as $post) {
            if ($post->status === PostStatus::Scheduled && $post->scheduled_at?->isFuture() && $post->scheduled_at->lte(now()->addMinutes(self::UNAPPROVE_CUTOFF_MINUTES))) {
                throw ValidationException::withMessages(['review' => 'It goes out in under '.self::UNAPPROVE_CUTOFF_MINUTES.' minutes, too late to unapprove.']);
            }
        }

        foreach ($item->posts() as $post) {
            if ($post->status === PostStatus::Scheduled || $post->status === PostStatus::PendingApproval) {
                UpdatePost::execute($item->workspace, $post, ['status' => PostStatus::Draft->value, 'scheduled_at' => null], null);
            } elseif ($post->status === PostStatus::Failed) {
                // tantra: a missed or failed post comes back as a draft to edit and approve again.
                $post->forceFill(['status' => PostStatus::Draft, 'scheduled_at' => null, 'publish_status' => PublishStatus::Pending, 'error_message' => null, 'error_context' => null, 'retry_at' => null])->save();
            }
        }

        ManualTask::query()->where('review_item_id', $item->id)->delete();

        $item->slot_fallback = false;
        $item->approved_by = null;
        $item->approved_at = null;
        self::settle($item, $user, ReviewStatus::InReview, EventKind::Unapprove);
    }

    public static function requestChanges(User $user, ReviewItem $item, string $note): void
    {
        ReviewGate::assertReviewOwnerUnlessCrm($user, $item);
        self::assertStatus($item, [ReviewStatus::InReview, ReviewStatus::ChangesRequested]);

        if (blank($note)) {
            throw ValidationException::withMessages(['note' => 'Say what to change.']);
        }

        self::settle($item, $user, ReviewStatus::ChangesRequested, EventKind::RequestChanges, $note);
    }

    public static function reject(User $user, ReviewItem $item, ?string $note = null): void
    {
        ReviewGate::assertReviewOwnerUnlessCrm($user, $item);

        // A failed item still holds a post that can be retried or moved: unapprove it first, which returns it to a draft.
        if (in_array($item->review_status, [ReviewStatus::Scheduled, ReviewStatus::Published, ReviewStatus::Failed], true)) {
            throw ValidationException::withMessages(['review' => 'Unapprove it first.']);
        }

        self::settle($item, $user, ReviewStatus::Rejected, EventKind::Reject, $note);
    }

    public static function comment(User $user, ReviewItem $item, string $body): void
    {
        if (! ReviewGate::canView($user, $item)) {
            throw ValidationException::withMessages(['review' => 'You cannot comment here.']);
        }
        if (blank($body)) {
            throw ValidationException::withMessages(['body' => 'Write a comment.']);
        }

        $item->record(EventKind::Comment, $user, $body);
    }

    /**
     * Edit, remove or restore one entry of the team thread (PRD 10.5 step 2).
     * Removing a comment also removes the replies under it.
     */
    /**
     * tantra: the review owner edits one follow-up message (Messages::CHANNELS).
     * The edit is kept apart from the pushed text, so a re-push never loses it, and
     * every follow-up reads it through Messages::for(). Empty text restores the pushed one.
     */
    public static function editMessage(User $user, ReviewItem $item, string $channel, ?string $text): void
    {
        ReviewGate::assertReviewOwnerUnlessCrm($user, $item);
        if (! array_key_exists($channel, Messages::CHANNELS)) {
            throw ValidationException::withMessages(['channel' => 'No such message.']);
        }
        [$label, $max] = Messages::CHANNELS[$channel];
        $text = $text === null ? null : trim(str_replace("\r\n", "\n", $text));
        if ($text !== null && $text !== '' && preg_match('/[\x{2013}\x{2014}]/u', $text)) {
            throw ValidationException::withMessages(['text' => 'No en or em dashes, please.']);
        }
        if ($text !== null && mb_strlen($text) > $max) {
            throw ValidationException::withMessages(['text' => "{$label} can be {$max} characters at most."]);
        }

        $overrides = (array) ($item->message_overrides ?? []);
        if ($text === null || $text === '') {
            unset($overrides[$channel]);
        } else {
            $overrides[$channel] = $text;
        }

        DB::transaction(function () use ($item, $overrides, $user, $channel, $label, $text): void {
            $item->message_overrides = $overrides === [] ? null : $overrides;
            $item->save();
            $item->record(EventKind::Comment, $user, $text === null || $text === '' ? "{$label} restored." : "{$label} edited.", ['message' => $channel, 'text' => $text]);
        });
    }

    public static function editThreadEntry(User $user, ReviewItem $item, int $index, ?string $text, ?bool $excluded): void
    {
        ReviewGate::assertReviewOwnerUnlessCrm($user, $item);
        if (in_array($item->review_status, [ReviewStatus::Published, ReviewStatus::Rejected, ReviewStatus::Superseded], true)) {
            throw ValidationException::withMessages(['thread' => 'This post is '.str_replace('_', ' ', $item->review_status->value).'.']);
        }

        $entries = (array) data_get($item->payload, 'engagement_comments', []);
        if (! isset($entries[$index])) {
            throw ValidationException::withMessages(['index' => 'No such comment.']);
        }
        if ($text !== null && (blank($text) || preg_match('/[\x{2013}\x{2014}]/u', $text))) {
            throw ValidationException::withMessages(['text' => blank($text) ? 'Write the comment, or remove it instead.' : 'No en or em dashes, please.']);
        }

        $overrides = (array) ($item->thread_overrides ?? []);
        $current = (array) ($overrides[(string) $index] ?? []);
        if ($text !== null) {
            $current['text'] = trim($text);
        }
        if ($excluded !== null) {
            $current['excluded'] = $excluded;
        }
        $overrides[(string) $index] = $current;

        DB::transaction(function () use ($item, $overrides, $user, $index, $text, $excluded): void {
            $item->thread_overrides = $overrides;
            $item->save();
            $what = $excluded === true ? 'removed' : ($excluded === false ? 'restored' : 'edited');
            $item->record(EventKind::Comment, $user, 'Team comment '.($index + 1)." {$what}.", ['thread_index' => $index, 'text' => $text, 'excluded' => $excluded]);
        });
    }

    public static function signOff(User $user, ReviewItem $item, int $index): void
    {
        $numbers = $item->numbers_for_signoff ?? [];
        $entry = $numbers[$index] ?? null;

        if ($entry === null) {
            throw ValidationException::withMessages(['index' => 'No such number.']);
        }
        if (! ReviewGate::canSign($user, $item, (string) $entry['signer'])) {
            throw ValidationException::withMessages(['index' => $entry['signer'] === 'adi' ? 'Only Adi can sign off this number.' : 'Only the review owner can sign off this number.']);
        }

        $numbers[$index] = [...$entry, 'signed_by' => $user->id, 'signed_at' => now()->toIso8601String()];
        DB::transaction(function () use ($item, $numbers, $user, $index, $entry): void {
            $item->numbers_for_signoff = $numbers;
            $item->save();
            $item->record(EventKind::SignoffNumber, $user, $entry['text'], ['index' => $index]);
        });
    }

    /**
     * The planned instant if it is in the future and free, else the next free slot.
     *
     * @return array{0: CarbonImmutable, 1: bool}
     */
    public static function slotFor(ReviewItem $item, SocialAccount $channel): array
    {
        $planned = null;
        if ($item->planned_date !== null && filled($item->planned_time)) {
            $planned = CarbonImmutable::parse($item->planned_date->toDateString().' '.$item->planned_time, self::zone($item, $channel))->utc();
        }

        if ($planned !== null && $planned->greaterThan(now()->addMinute())) {
            // A poll posted by hand holds its slot too.
            $taken = Post::query()->occupyingSlotsOn($channel->id, now())->where('scheduled_at', $planned)->exists()
                || isset(ManualTask::heldSlotsOn($channel->id, now())[$planned->getTimestamp()]);
            if (! $taken) {
                return [$planned, false];
            }
        }

        $free = ListFreeQueueSlots::handle($channel)[0] ?? null;
        if ($free === null) {
            throw ValidationException::withMessages(['review' => 'The planned slot is taken or past and this channel has no free posting slot. Set its posting schedule, then approve again.']);
        }

        return [$free, true];
    }

    private static function zone(ReviewItem $item, ?SocialAccount $channel): string
    {
        return $item->timezone
            ?? WorkspaceSettings::query()->find($item->workspace_id)?->timezone
            ?? $channel?->timezone
            ?? 'UTC';
    }

    /** @param list<ReviewStatus> $allowed */
    private static function assertStatus(ReviewItem $item, array $allowed): void
    {
        if (! in_array($item->review_status, $allowed, true)) {
            throw ValidationException::withMessages(['review' => 'This post is '.str_replace('_', ' ', $item->review_status->value).'.']);
        }
    }

    /** @param array<string, mixed>|null $value */
    private static function settle(ReviewItem $item, User $user, ReviewStatus $status, EventKind $kind, ?string $note = null, ?array $value = null): void
    {
        DB::transaction(function () use ($item, $user, $status, $kind, $note, $value): void {
            $item->review_status = $status;
            if ($kind === EventKind::Approve) {
                $item->approved_by = $user->id;
                $item->approved_at = now();
                $item->approval_note = $note;
            }
            $item->save();
            $item->record($kind, $user, $note, $value);
        });

        // One Content app PRD 4.2: the CRM runs or pauses the post's follow-ups on these.
        $decision = match ($kind) {
            EventKind::Approve => 'approved',
            EventKind::Unapprove => 'unapproved',
            EventKind::Reject => 'rejected',
            default => null,
        };
        if ($decision !== null) {
            KitEvents::decision($item, $user, $decision);
        }
    }
}
