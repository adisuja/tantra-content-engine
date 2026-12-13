<?php

declare(strict_types=1);

namespace App\Jobs\Analytics;

use App\Actions\Analytics\QueuePublicationMetricsForPage;
use App\Actions\Analytics\SyncTryPostPublication as SyncTryPostPublicationAction;
use App\Dto\Analytics\TryPostPublicationIdentity;
use App\Enums\SocialAccount\Platform;
use App\Models\Post;
use App\Tantra\Zernio\Analytics\ZernioAnalytics;
use App\Tantra\Zernio\ZernioAccounts;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SyncTryPostPublication implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public TryPostPublicationIdentity $identity,
        public string $postId,
    ) {
        $this->onQueue('analytics');
    }

    public function handle(SyncTryPostPublicationAction $sync, QueuePublicationMetricsForPage $metrics): void
    {
        $post = Post::query()
            ->publicationPublished()
            ->find($this->postId);

        if (! $post || ! filled($post->platform_post_id)) {
            return;
        }

        // tantra: a post on a channel connected through Zernio has no native numbers; it is read from Zernio's analytics
        // when they are on (Zernio P3), so only skip it while they are off.
        if (ZernioAccounts::managed($post->socialAccount) && $post->socialAccount->platform !== Platform::ZernioLinkedInPage && ! ZernioAnalytics::enabled()) {
            return;
        }

        $publication = $sync->fromIdentity($this->identity, $post);

        if ($post->workspace->account->hasAppAccess()) {
            $metrics->queue($publication);
        }
    }
}
