<?php

declare(strict_types=1);

namespace App\Tantra\Console;

use App\Enums\Post\Status as PostStatus;
use App\Models\Post;
use App\Tantra\Ideas\IdeaMeta;
use App\Tantra\Links\CrmTracking;
use App\Tantra\Links\LinkRules;
use App\Tantra\Links\Piece;
use App\Tantra\Links\PieceLinks;
use App\Tantra\Links\TrackedLink;
use App\Tantra\Review\Enums\ReviewStatus;
use App\Tantra\Review\Models\ReviewItem;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * tantra: remakes the short links of UNPUBLISHED pieces that are on an old short host (go.usetantra.com, go.jointantra.com)
 * or have a long code (over 10 characters): a fresh CRM link in the new code format to the same destination, the tracked
 * row updated in place, and the old short URL replaced by the new one in the copy of open pieces only. Published posts
 * keep the link they went out with. Old and new are logged (Log + storage/app/tantra/link-rewrites.csv is not touched).
 */
class RemakeLinksCommand extends Command
{
    protected $signature = 'tantra:links:remake {--dry-run : print what would change, change nothing and call no CRM}';

    protected $description = 'Remake old or long short links on unpublished pieces in the new short format';

    private const OLD_HOSTS = ['go.usetantra.com', 'go.jointantra.com'];

    public function handle(CrmTracking $crm): int
    {
        $dry = (bool) $this->option('dry-run');
        if (! $dry && ! PieceLinks::enabled()) {
            $this->warn('Link tracking is off: no CRM key, or TANTRA_CRM_LINKS=false.');

            return self::SUCCESS;
        }

        $links = new PieceLinks($crm);
        $done = 0;
        $skipped = 0;
        $failed = 0;

        TrackedLink::query()->where('shortened', true)->whereNotNull('short_url')->orderBy('created_at')->each(function (TrackedLink $row) use ($links, $dry, &$done, &$skipped, &$failed): void {
            if (! self::stale($row)) {
                return;
            }
            $piece = self::pieceOf($row);
            if ($piece === null) {
                $skipped++;

                return;
            }
            $old = (string) $row->short_url;

            if ($dry) {
                $this->line("would remake {$old}  ->  <host>/".LinkRules::code($piece->memberKey, $piece->name, $piece->platform, $row->placement, $row->medium)."  ({$row->destination})");
                $done++;

                return;
            }
            try {
                $new = $links->link($piece, $row->placement, $row->medium, $row->destination, false, remake: true)?->refresh();
            } catch (Throwable $e) {
                $this->error("{$old}: ".$e->getMessage());
                $failed++;

                return;
            }
            $newUrl = $new?->url() ?? '';
            if ($newUrl === '' || $newUrl === $old) {
                $failed++;

                return;
            }
            $count = self::swap($row->piece_ref, $old, $newUrl);
            Log::info('tantra: short link remade', ['old' => $old, 'new' => $newUrl, 'piece' => $row->piece_ref, 'old_crm_link_id' => $row->getOriginal('crm_link_id'), 'texts' => $count]);
            $this->line("{$old}  ->  {$newUrl}  ({$count} texts)");
            $done++;
        });

        $this->info(($dry ? 'would remake ' : 'remade ')."{$done}, skipped {$skipped} (published or gone), failed {$failed}.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    public static function stale(TrackedLink $row): bool
    {
        return in_array(LinkRules::host((string) $row->short_url), self::OLD_HOSTS, true) || strlen((string) $row->code) > LinkRules::CODE_MAX;
    }

    /** The piece behind a link, only while it is still unpublished. */
    private static function pieceOf(TrackedLink $row): ?Piece
    {
        $ref = (string) $row->piece_ref;
        if (str_starts_with($ref, 'ri:')) {
            $item = ReviewItem::query()->find(substr($ref, 3));

            return $item !== null && ! in_array($item->review_status?->value ?? $item->review_status, self::closed(), true) ? Piece::ofReviewItem($item, $row->platform) : null;
        }
        if (str_starts_with($ref, 'post:')) {
            $post = Post::query()->find(substr($ref, 5));

            return $post !== null && self::open($post) ? Piece::ofPost($post) : null;
        }
        if (str_starts_with($ref, 'idea:')) {
            $meta = IdeaMeta::query()->find(substr($ref, 5));

            return $meta !== null && $meta->state === IdeaMeta::STATE_IDEA ? Piece::ofIdea($meta) : null;
        }

        return null;
    }

    /** Replace the old URL in the copy of the piece's open records. @return int texts changed */
    private static function swap(string $ref, string $old, string $new): int
    {
        $n = 0;
        $fix = function (mixed $v) use (&$fix, $old, $new, &$n): mixed {
            if (is_string($v)) {
                $r = LinkRules::replace($v, $old, $new);
                $n += $r !== $v ? 1 : 0;

                return $r;
            }

            return is_array($v) ? array_map($fix, $v) : $v;
        };

        if (str_starts_with($ref, 'ri:')) {
            $item = ReviewItem::query()->find(substr($ref, 3));
            if ($item !== null) {
                $item->forceFill(['payload' => $fix((array) $item->payload), 'message_overrides' => $item->message_overrides === null ? null : $fix((array) $item->message_overrides)])->saveQuietly();
                if (filled($item->post_group_id)) {
                    Post::query()->where('post_group_id', $item->post_group_id)->get()->filter(fn (Post $p): bool => self::open($p))
                        ->each(fn (Post $p) => $p->forceFill(['content' => $fix((string) $p->content), 'meta' => $fix((array) ($p->meta ?? []))])->saveQuietly());
                }
                IdeaMeta::query()->where('source_review_item_id', $item->id)->where('state', IdeaMeta::STATE_IDEA)->get()
                    ->each(fn (IdeaMeta $m) => $m->forceFill(['preview' => $fix((array) ($m->preview ?? []))])->saveQuietly());
            }
        } elseif (str_starts_with($ref, 'post:')) {
            $post = Post::query()->find(substr($ref, 5));
            if ($post !== null && self::open($post)) {
                $post->forceFill(['content' => $fix((string) $post->content), 'meta' => $fix((array) ($post->meta ?? []))])->saveQuietly();
            }
        } elseif (str_starts_with($ref, 'idea:')) {
            $meta = IdeaMeta::query()->find(substr($ref, 5));
            $meta?->forceFill(['preview' => $fix((array) ($meta->preview ?? []))])->saveQuietly();
        }

        return $n;
    }

    private static function open(Post $post): bool
    {
        return in_array($post->status, [PostStatus::Draft, PostStatus::PendingApproval, PostStatus::Scheduled], true);
    }

    /** @return list<string> */
    private static function closed(): array
    {
        return [ReviewStatus::Published->value, ReviewStatus::Rejected->value, ReviewStatus::Superseded->value];
    }
}
