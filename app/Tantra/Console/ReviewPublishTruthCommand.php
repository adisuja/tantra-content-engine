<?php

declare(strict_types=1);

namespace App\Tantra\Console;

use App\Enums\Post\Status as PostStatus;
use App\Tantra\Repurpose\WeeklyCadence;
use App\Tantra\Review\Actions\ReviewActions;
use App\Tantra\Review\Enums\ReviewStatus;
use App\Tantra\Review\Models\ReviewItem;
use App\Tantra\Review\PublishTruth;
use Illuminate\Console\Command;

/**
 * tantra (17 Dec 2026): keeps Review honest about what went out.
 * --missed   fail posts of approved items still waiting past their time (scheduled every five minutes)
 * --sync     move review_status to Published or Failed from the posts (idempotent backfill)
 * --release  release approved items' FUTURE posts stuck in pending_approval (past-due ones are left for --missed)
 * --cadence-baseline  for items PublishTruth moved to Published, record weekly repurpose steps already overdue (or all
 *            steps of a post older than 14 days) as skipped, so the Monday cadence never fires a backlog (run once after deploy)
 * With none, runs --release, --missed and --sync. --dry-run lists without changing anything.
 */
class ReviewPublishTruthCommand extends Command
{
    protected $signature = 'tantra:review-truth {--missed} {--sync} {--release} {--cadence-baseline} {--dry-run}';

    protected $description = 'Release stuck approved posts, mark missed ones failed, and sync Review states with what was published';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $all = ! $this->option('missed') && ! $this->option('sync') && ! $this->option('release') && ! $this->option('cadence-baseline');

        if ($all || $this->option('release')) {
            $released = 0;
            ReviewItem::query()->whereIn('review_status', [ReviewStatus::Approved->value, ReviewStatus::Scheduled->value])->whereNotNull('post_group_id')->each(function (ReviewItem $item) use ($dry, &$released): void {
                foreach ($item->posts() as $post) {
                    if ($post->status !== PostStatus::PendingApproval || $post->scheduled_at === null || ! $post->scheduled_at->gt(now()->addMinutes(ReviewActions::UNAPPROVE_CUTOFF_MINUTES))) {
                        continue;
                    }
                    // Only a post parked by the approval itself is released. A post changed after the item was approved (a teammate's
                    // composer edit parks it for the owner's approval) keeps waiting: releasing it would publish unapproved text.
                    if ($item->approved_at === null || $post->updated_at === null || $post->updated_at->gt($item->approved_at->copy()->addMinute())) {
                        continue;
                    }
                    $this->line(($dry ? 'would release ' : 'released ').$post->id.' at '.$post->scheduled_at->toIso8601String());
                    $released++;
                    if (! $dry) {
                        ReviewActions::releasePost($item, $post);
                    }
                }
            });
            $this->components->info("release: {$released}");
        }

        if ($all || $this->option('missed')) {
            $missed = PublishTruth::sweepMissed($dry);
            foreach ($missed as $id) {
                $this->line(($dry ? 'would mark missed ' : 'missed ').$id);
            }
            $this->components->info('missed: '.count($missed));
        }

        if ($all || $this->option('sync')) {
            $changed = 0;
            ReviewItem::query()->whereIn('review_status', [ReviewStatus::Approved->value, ReviewStatus::Scheduled->value, ReviewStatus::Failed->value])->whereNotNull('post_group_id')->each(function (ReviewItem $item) use ($dry, &$changed): void {
                if ($dry) {
                    $state = PublishTruth::state($item->posts());
                    $this->line("{$item->id} {$item->review_status->value} -> ".($state['publish_state'] ?? '-'));

                    return;
                }
                if (PublishTruth::sync($item)) {
                    $changed++;
                    $this->line("synced {$item->id} -> {$item->fresh()->review_status->value}");
                }
            });
            $this->components->info("sync: {$changed}");
        }

        if ($this->option('cadence-baseline')) {
            $count = 0;
            ReviewItem::query()->where('review_status', ReviewStatus::Published->value)->each(function (ReviewItem $item) use ($dry, &$count): void {
                $byTruth = $item->events()->get()->contains(fn ($e): bool => data_get($e->value, 'publish_state') === ReviewStatus::Published->value);
                if (! $byTruth) {
                    return;
                }
                if ($dry) {
                    $this->line("would baseline {$item->id}");

                    return;
                }
                $skipped = WeeklyCadence::baseline($item);
                if ($skipped !== []) {
                    $count++;
                    $this->line("baseline {$item->id}: skipped ".implode(', ', $skipped));
                }
            });
            $this->components->info("cadence baseline: {$count}");
        }

        return self::SUCCESS;
    }
}
