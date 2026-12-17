<?php

declare(strict_types=1);

namespace App\Tantra\Boost;

use App\Tantra\Kit\KitEvents;
use App\Tantra\Unipile\UnipileClient;
use App\Tantra\Unipile\UnipileException;
use App\Tantra\Zernio\ZernioClient;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * tantra: posts one reaction, comment or reply from the person's own Unipile
 * account (PRD 10.5), or, on a Tantra page post, the page's own reply through Zernio. Each action posts at most once; a failure is retried once
 * after 15 seconds, then recorded. A restriction pauses that account for 72 hours.
 *
 * Right before posting, the human timing rules are checked again (Adi 2026-12-08): the
 * member's 08:00 to 22:00 hours, a reply 5 to 90 minutes after its comment, no two accounts
 * within about 2.5 minutes on the same post, and the account's daily safety ceiling. An
 * action that fails one is moved later, never dropped: every teammate still engages.
 */
class RunBoostAction implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 12;

    public function __construct(public string $actionId)
    {
        $this->onQueue(Boost::QUEUE);
    }

    /** How many boost actions this process is running inside one another (the sync driver nests them). */
    private static int $depth = 0;

    public function handle(UnipileClient $unipile, ?ZernioClient $zernio = null): void
    {
        self::$depth++;
        try {
            $this->work($unipile, $zernio);
        } finally {
            self::$depth--;
        }
    }

    private function work(UnipileClient $unipile, ?ZernioClient $zernio): void
    {
        $action = BoostAction::query()->with('run.post')->find($this->actionId);
        if ($action === null || $action->status !== 'queued') {
            return;
        }
        if (! Boost::enabled()) {
            $this->settle($action, 'skipped', 'boosting is switched off');

            return;
        }

        $profile = null;
        if ($action->via !== 'zernio') {
            $profile = $action->user_id ? MemberProfile::query()->find($action->user_id) : null;
            if ($profile === null || ($blocker = $profile->blocker()) !== null) {
                $this->settle($action, 'skipped', $blocker ?? 'no member profile');

                return;
            }
        }

        // 17 Dec 2026 (before the timing and cap checks and the post lookup, which all read the account): the action was planned with the teammate's account id then; if their profile moved to a live
        // session since (TeamChannels::repairMembers), act from the live one, never the dead id.
        if ($profile !== null && filled($profile->unipile_account_id) && $profile->unipile_account_id !== $action->unipile_account_id) {
            $action->forceFill(['unipile_account_id' => $profile->unipile_account_id])->save();
        }

        if ($action->kind === 'reply') {
            $parent = $action->parent;
            if ($parent === null || in_array($parent->status, ['skipped', 'failed'], true)) {
                $this->settle($action, 'skipped', 'its comment was not posted');

                return;
            }
        }

        // Human timing, checked again at the moment of posting (a backlog flushed after downtime must not burst):
        // never thrown away, only moved later.
        if (($later = $this->notYet($action, $profile)) !== null) {
            $this->defer($action, ...$later);

            return;
        }

        if ($action->via === 'zernio') {
            $this->asPage($action, $zernio ?? app(ZernioClient::class));

            return;
        }

        $run = $action->run;
        $postRef = $run->unipile_post_ref ?: $this->lookup($unipile, $action);
        if ($postRef === null) {
            // LinkedIn can take a minute to make a new post readable: try again for up to two minutes.
            if ($this->attempts() < 12) {
                $this->release(10);
            } else {
                $this->settle($action, 'failed', 'the post could not be found on LinkedIn');
            }

            return;
        }

        $parentRef = null;
        if ($action->kind === 'author_reply') {
            // The first comment went out from this same account when the post was published (UnipilePublisher).
            $parentRef = (string) data_get($run->post?->meta, 'unipile_first_comment_id', '');
            if ($parentRef === '') {
                $this->settle($action, 'skipped', 'the first comment was not posted through Unipile');

                return;
            }
        }
        if ($action->kind === 'reply') {
            $parentRef = $action->parent?->unipile_ref;
        }

        try {
            $ref = match ($action->kind) {
                'save' => $this->save($unipile, $action, $postRef),
                'reaction' => (string) ($unipile->react($action->unipile_account_id, $postRef, $action->reaction_type ?: 'linkedin_like')->json('id') ?? 'reaction'),
                'comment' => $unipile->comment($action->unipile_account_id, $postRef, (string) $action->text),
                'reply', 'author_reply' => $unipile->reply($action->unipile_account_id, $postRef, (string) $parentRef, (string) $action->text),
            };
            $action->forceFill(['status' => 'posted', 'unipile_ref' => $ref, 'posted_at' => now(), 'error' => null])->save();
            KitEvents::boostAction($action);
        } catch (UnipileException $e) {
            if ($e->isRestriction()) {
                $profile->forceFill(['boost_paused_until' => now()->addHours(72)])->save();
                $this->settle($action, 'failed', 'LinkedIn restricted the account; boosts from it are paused for 72 hours');

                return;
            }
            if ($e->response->status() === 404 && preg_match('/account with given id|account (?:was )?not found|no such account/i', $e->getMessage()) === 1) {
                $who = $profile?->user?->name ?: 'This teammate';
                $this->settle($action, 'skipped', "{$who}'s LinkedIn connection is gone, so this was not posted. Reconnect their LinkedIn under Sending accounts.");

                return;
            }
            $this->retryOnce($action, $e);
        } catch (Throwable $e) {
            $this->retryOnce($action, $e);
        }

        $this->finishRun($run);
    }

    /**
     * When the action must wait, the moment it may go and why; null when it may go now.
     *
     * @return array{0: CarbonImmutable, 1: string}|null
     */
    private function notYet(BoostAction $action, ?MemberProfile $profile): ?array
    {
        $now = now()->toImmutable();
        $random = app(BoostRandom::class);
        $clock = new BoostClock($random);
        $zone = $action->via === 'zernio'
            ? BoostClock::timezoneFor(null, (string) $action->run->item?->workspace_id)
            : BoostClock::timezoneFor($profile?->user);

        if (! $clock->inHours($now, $zone)) {
            return [$clock->fit($now, $zone), 'outside the member\'s hours'];
        }

        if ($action->kind === 'reply' && ($parent = $action->parent) !== null) {
            // As planned, and never sooner than 5 minutes after the comment actually went out.
            $gap = max((int) config('tantra.boost.reply_min', 300), (int) $action->offset_seconds - (int) $parent->offset_seconds);
            $planned = $parent->run_at !== null ? CarbonImmutable::instance($parent->run_at) : $now;
            $since = $parent->status === 'posted' && $parent->posted_at !== null
                ? CarbonImmutable::instance($parent->posted_at)
                : ($planned->isAfter($now) ? $planned : $now);
            $due = $since->addSeconds($gap);
            if ($parent->status !== 'posted' || $due->isAfter($now)) {
                return [$clock->fit($due, $zone), 'waits for its comment'];
            }
        }
        if ($action->kind === 'author_reply' && $action->run->published_at !== null) {
            $due = CarbonImmutable::instance($action->run->published_at)->addSeconds((int) config('tantra.boost.reply_min', 300));
            if ($due->isAfter($now)) {
                return [$clock->fit($due, $zone), 'waits for the first comment'];
            }
        }

        $gap = (int) config('tantra.boost.account_gap', 150);
        $who = fn (BoostAction $a): string => $a->via === 'zernio' ? 'page' : (string) $a->unipile_account_id;
        $latest = BoostAction::query()->where('run_id', $action->run_id)->where('status', 'posted')->where('posted_at', '>', $now->subSeconds($gap))->get()
            ->filter(fn (BoostAction $a): bool => $who($a) !== $who($action))
            ->max(fn (BoostAction $a): int => $a->posted_at->getTimestamp());
        if ($latest !== null) {
            $at = CarbonImmutable::createFromTimestamp($latest)->addSeconds($gap + $random->int(0, 90));

            return [$clock->fit($at, $zone), 'another teammate just acted on this post'];
        }

        if ($profile !== null && ! in_array($action->kind, ['reaction', 'save'], true)) {
            $postedToday = BoostAction::query()->where('unipile_account_id', $action->unipile_account_id)
                ->where('status', 'posted')->whereNotIn('kind', ['reaction', 'save'])
                ->where('posted_at', '>=', BoostClock::startOfDay($now, $zone))->count();
            if ($postedToday >= $profile->daily_boost_cap) {
                return [$clock->nextDay($now, $zone), 'daily safety ceiling reached'];
            }
        }

        return null;
    }

    /** Keep the action queued and run it again at $at. */
    private function defer(BoostAction $action, CarbonImmutable $at, string $why): void
    {
        $action->forceFill(['run_at' => $at])->save();
        Log::info('tantra boost: action moved later', ['action' => $action->id, 'kind' => $action->kind, 'run_at' => $at->toIso8601ZuluString(), 'why' => $why]);

        // A sync queue runs the job again at once, inside this one, forever; a real queue waits until $at.
        if (self::$depth > 1) {
            return;
        }
        self::dispatch($action->id)->delay($at);
    }

    /** The Tantra page answers on its own post through Zernio, in the comment's thread. */
    private function asPage(BoostAction $action, ZernioClient $zernio): void
    {
        $run = $action->run;
        $post = $run->post;
        $urn = $post ? Boost::nativeRef($post) : null;
        $accountId = (string) $post?->socialAccount?->platform_user_id;
        if ($urn === null || $accountId === '') {
            $this->settle($action, 'failed', 'the page post has no LinkedIn id yet');

            return;
        }

        $commentUrn = null;
        if ($action->kind === 'reply') {
            $commentUrn = ZernioClient::commentUrn($urn, (string) $action->parent?->unipile_ref);
        }

        $response = $zernio->commentAsPage($accountId, $urn, $commentUrn, (string) $action->text, 'tantra-boost-'.$action->id);
        if ($response->successful() && $response->json('success') !== false) {
            $action->forceFill(['status' => 'posted', 'unipile_ref' => (string) $response->json('data.commentId'), 'posted_at' => now(), 'error' => null])->save();
            KitEvents::boostAction($action);
            $this->finishRun($run);

            return;
        }

        $this->retryOnce($action, new RuntimeException('Zernio answered '.$response->status().': '.mb_substr((string) $response->body(), 0, 200)));
        $this->finishRun($run);
    }

    /** Save the post as the member (LinkedIn's Save button), then read the save state back to be sure it stuck. */
    private function save(UnipileClient $unipile, BoostAction $action, string $postRef): string
    {
        $urn = UnipileClient::activityUrn($postRef, (string) $action->run->post?->platform_url);
        if ($urn === null) {
            throw new RuntimeException('the post has no LinkedIn activity id to save');
        }
        $unipile->savePost((string) $action->unipile_account_id, $urn);
        if ($unipile->isSaved((string) $action->unipile_account_id, $urn) === false) {
            throw new RuntimeException('LinkedIn did not keep the save');
        }

        return 'saved:'.$urn;
    }

    private function lookup(UnipileClient $unipile, BoostAction $action): ?string
    {
        $native = Boost::nativeRef($action->run->post);
        $ref = $native ? $unipile->postId($action->unipile_account_id, $native) : null;
        if ($ref !== null) {
            $action->run->forceFill(['unipile_post_ref' => $ref])->save();
        }

        return $ref;
    }

    private function retryOnce(BoostAction $action, Throwable $e): void
    {
        if (! $action->getAttribute('error') || ! str_starts_with((string) $action->error, 'retry:')) {
            $action->forceFill(['error' => 'retry: '.mb_substr($e->getMessage(), 0, 200)])->save();
            $this->release(15);

            return;
        }

        $this->settle($action, 'failed', mb_substr($e->getMessage(), 0, 300));
    }

    private function settle(BoostAction $action, string $status, string $reason): void
    {
        $action->forceFill(['status' => $status, 'error' => $reason])->save();
        KitEvents::boostAction($action);
        $this->finishRun($action->run);
    }

    private function finishRun(BoostRun $run): void
    {
        $open = $run->actions()->where('status', 'queued')->exists();
        if ($open || $run->status !== 'running') {
            return;
        }

        $failed = $run->actions()->whereIn('status', ['failed'])->exists();
        $run->forceFill(['status' => $failed ? 'partial' : 'done'])->save();
    }
}
