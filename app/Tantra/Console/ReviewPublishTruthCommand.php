<?php

declare(strict_types=1);

namespace App\Tantra\Console;

use App\Enums\Post\Status as PostStatus;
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
 * With none, runs all three. --dry-run lists without changing anything.
 */
class ReviewPublishTruthCommand extends Command
{
    protected $signature = 'tantra:review-truth {--missed} {--sync} {--release} {--dry-run}';

    protected $description = 'Release stuck approved posts, mark missed ones failed, and sync Review states with what was published';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $all = ! $this->option('missed') && ! $this->option('sync') && ! $this->option('release');

        if ($all || $this->option('release')) {
            $released = 0;
            ReviewItem::query()->whereIn('review_status', [ReviewStatus::Approved->value, ReviewStatus::Scheduled->value])->whereNotNull('post_group_id')->each(function (ReviewItem $item) use ($dry, &$released): void {
                foreach ($item->posts() as $post) {
                    if ($post->status !== PostStatus::PendingApproval || $post->scheduled_at === null || ! $post->scheduled_at->gt(now()->addMinutes(ReviewActions::UNAPPROVE_CUTOFF_MINUTES))) {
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

        return self::SUCCESS;
    }
}
