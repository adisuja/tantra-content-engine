<?php

declare(strict_types=1);

use App\Enums\Post\Status as PostStatus;
use App\Enums\SocialAccount\Platform;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use App\Tantra\Boost\BoostAction;
use App\Tantra\Boost\BoostClock;
use App\Tantra\Boost\BoostCommentRewriter;
use App\Tantra\Boost\BoostPlanner;
use App\Tantra\Boost\BoostRandom;
use App\Tantra\Boost\BoostRun;
use App\Tantra\Boost\CommentVariety;
use App\Tantra\Boost\MemberProfile;
use App\Tantra\Boost\RunBoostAction;
use App\Tantra\Review\Actions\ImportBatch;
use App\Tantra\Review\Models\ReviewItem;
use App\Tantra\Review\Models\WorkspaceSettings;
use App\Tantra\Unipile\UnipileClient;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/*
 * tantra: the team boost after the 30 Nov restrictions (Adi 2026-12-08). Six
 * teammates comment, react and get a reply on every post: never fewer actions,
 * only human timing, working hours and distinct words.
 */

const SAFETY_TEAM = ['adi', 'aquila', 'kim', 'ravi', 'sara', 'tom'];

beforeEach(function () {
    config([
        'tantra.boost.enabled' => true,
        'tantra.unipile.dsn' => 'https://unipile.test/v2',
        'tantra.unipile.key' => 'k',
    ]);

    $owner = createApiTestToken()['user'];
    $this->members = [];
    foreach (['nelbin', ...SAFETY_TEAM] as $key) {
        $user = $key === 'nelbin' ? $owner : User::factory()->create(['account_id' => $owner->account_id]);
        $ws = Workspace::factory()->create(['account_id' => $owner->account_id, 'user_id' => $user->id]);
        $ws->members()->attach($user->id, membershipPivot('admin'));
        WorkspaceSettings::query()->create(['workspace_id' => $ws->id, 'brand_profile_key' => $key, 'review_owner_user_id' => $user->id]);
        MemberProfile::query()->create(['user_id' => $user->id, 'unipile_account_id' => "acc_{$key}", 'unipile_confirmed_at' => now(), 'boost_consent_at' => now()]);
        $this->members[$key] = ['user' => $user, 'workspace' => $ws];
    }
    SocialAccount::factory()->create(['workspace_id' => $this->members['nelbin']['workspace']->id, 'platform' => Platform::LinkedIn]);

    // Each teammate comments once; Nelbin, the author, answers every comment.
    $comments = [
        'We saw the same thing when our SDRs started replying within the hour.',
        'Pricing pages convert better for us once the calculator sits above the fold.',
        'How do you keep the weekly review from turning into a status meeting?',
        'Our churn dropped after onboarding calls moved to the first week.',
        'The bit about follow up cadence matches what my clients report.',
        'Curious whether this holds for founder led sales too.',
    ];
    $thread = [];
    foreach (SAFETY_TEAM as $i => $key) {
        $thread[] = ['by' => $key, 'text' => $comments[$i], 'reply_to' => null];
    }
    foreach (SAFETY_TEAM as $i => $key) {
        $thread[] = ['by' => 'nelbin', 'text' => "Thanks {$key}, number {$i} is the one I keep coming back to.", 'reply_to' => $i];
    }
    ImportBatch::execute($owner, ['engine_batch_id' => '9', 'posts' => [[
        'engine_post_id' => 'SAFE1', 'profile' => 'nelbin', 'platform' => 'linkedin', 'date' => '2026-12-08', 'time' => '09:00',
        'tz' => 'Asia/Kolkata', 'text' => 'Post.', 'engagement_comments' => $thread,
    ]]]);

    $this->item = ReviewItem::query()->where('engine_post_id', 'SAFE1')->sole();
    $this->post = Post::query()->where('post_group_id', $this->item->post_group_id)->sole();
    $this->post->forceFill(['status' => PostStatus::Published, 'platform_post_id' => 'urn:li:share:7000000000000000777'])->saveQuietly();
});

/** @return Collection<int, BoostAction> */
function planBoost(object $test, BoostPlanner $planner, CarbonImmutable $start): Collection
{
    BoostRun::query()->where('post_id', $test->post->id)->delete();
    $run = BoostRun::query()->create(['post_id' => $test->post->id, 'review_item_id' => $test->item->id, 'status' => 'running']);

    return collect($planner->plan($run, $start));
}

function localHour(BoostAction $action, string $zone): float
{
    $local = CarbonImmutable::instance($action->run_at)->setTimezone($zone);

    return $local->hour + $local->minute / 60;
}

it('keeps every teammate engaging on every post while spreading them out like people', function () {
    // Go-live at 10:00 in India.
    $start = CarbonImmutable::parse('2026-12-08 04:30:00', 'UTC');
    $firstTouches = [];
    $reactedFirst = 0;
    $commentedFirst = 0;

    foreach (range(1, 25) as $seed) {
        $actions = planBoost($this, BoostPlanner::seeded($seed), $start);

        // Never throttled: all six comment and react, every reply and save is planned, nothing is skipped.
        expect($actions->where('status', 'queued')->count())->toBe($actions->count())
            ->and($actions->where('kind', 'comment')->pluck('profile_key')->sort()->values()->all())->toBe(SAFETY_TEAM)
            ->and($actions->where('kind', 'reaction')->pluck('profile_key')->sort()->values()->all())->toBe(SAFETY_TEAM)
            ->and($actions->where('kind', 'reply')->count())->toBe(6)
            ->and($actions->where('kind', 'save')->count())->toBe(7);

        foreach ($actions as $action) {
            // Nothing in the first 10 minutes, and only inside 08:00 to 22:00 in India.
            expect($action->offset_seconds)->toBeGreaterThanOrEqual(600)
                ->and(localHour($action, 'Asia/Kolkata'))->toBeGreaterThanOrEqual(8)->toBeLessThan(22);

            // No two different accounts act within about 2.5 minutes of each other.
            foreach ($actions as $other) {
                if ($other->id !== $action->id && $other->unipile_account_id !== $action->unipile_account_id) {
                    expect(abs($other->offset_seconds - $action->offset_seconds))->toBeGreaterThanOrEqual(150);
                }
            }
        }

        // A reply comes 5 to 90 minutes after the comment it answers (later only when pushed by the rules above).
        foreach ($actions->where('kind', 'reply') as $reply) {
            $comment = $actions->firstWhere('id', $reply->parent_action_id);
            expect($reply->offset_seconds - $comment->offset_seconds)->toBeGreaterThanOrEqual(300);
        }

        foreach (SAFETY_TEAM as $key) {
            $reaction = $actions->first(fn (BoostAction $a) => $a->kind === 'reaction' && $a->profile_key === $key);
            $comment = $actions->first(fn (BoostAction $a) => $a->kind === 'comment' && $a->profile_key === $key);
            $firstTouches[] = min($reaction->offset_seconds, $comment->offset_seconds);
            $reaction->offset_seconds < $comment->offset_seconds ? $reactedFirst++ : $commentedFirst++;
        }

        // The 30 Nov pattern (six accounts inside a couple of minutes) is gone.
        $comments = $actions->where('kind', 'comment')->pluck('offset_seconds');
        expect($comments->max() - $comments->min())->toBeGreaterThan(6 * 150);
    }

    // Front-weighted: most first touches land within the first three hours, a few much later, none past 36 hours plus a night.
    sort($firstTouches);
    $withinThreeHours = count(array_filter($firstTouches, fn (int $s): bool => $s <= 3 * 3600)) / count($firstTouches);
    expect($withinThreeHours)->toBeGreaterThan(0.6)
        ->and(max($firstTouches))->toBeGreaterThan(3 * 3600)
        ->and(max($firstTouches))->toBeLessThan(48 * 3600)
        // The order varies: some react first, some comment first.
        ->and($reactedFirst)->toBeGreaterThan(20)
        ->and($commentedFirst)->toBeGreaterThan(20);
});

it('plans the same thread from the same seed, and a different one from another', function () {
    $start = CarbonImmutable::parse('2026-12-08 04:30:00', 'UTC');
    $plan = fn (int $seed): array => planBoost($this, BoostPlanner::seeded($seed), $start)
        ->map(fn (BoostAction $a): string => "{$a->kind}:{$a->profile_key}:{$a->entry_index}:{$a->offset_seconds}:{$a->reaction_type}")->all();

    expect($plan(42))->toBe($plan(42))->and($plan(42))->not->toBe($plan(43));
});

it('moves actions that would land at night into the next morning in the member\'s timezone', function () {
    // Go-live at 21:50 in India: every action waits for 08:00, none is dropped.
    $start = CarbonImmutable::parse('2026-12-08 16:20:00', 'UTC');
    $actions = planBoost($this, BoostPlanner::seeded(7), $start);

    expect($actions->where('status', 'queued')->count())->toBe($actions->count());
    foreach ($actions as $action) {
        expect(localHour($action, 'Asia/Kolkata'))->toBeGreaterThanOrEqual(8)->toBeLessThan(22)
            ->and(CarbonImmutable::instance($action->run_at)->isAfter($start->addHours(10)))->toBeTrue();
    }

    // Kim lives in New York: her actions keep to her own 08:00 to 22:00.
    $this->members['kim']['user']->forceFill(['timezone' => 'America/New_York'])->save();
    $actions = planBoost($this, BoostPlanner::seeded(7), $start);
    foreach ($actions->where('profile_key', 'kim') as $action) {
        expect(localHour($action, 'America/New_York'))->toBeGreaterThanOrEqual(8)->toBeLessThan(22);
    }
});

it('reads the member timezone from the user, then the workspace they review, then Asia/Kolkata', function () {
    $kim = $this->members['kim']['user'];

    expect(BoostClock::timezoneFor($kim))->toBe('Asia/Kolkata');

    WorkspaceSettings::query()->whereKey($this->members['kim']['workspace']->id)->update(['timezone' => 'Europe/London']);
    expect(BoostClock::timezoneFor($kim))->toBe('Europe/London');

    $kim->forceFill(['timezone' => 'America/New_York'])->save();
    expect(BoostClock::timezoneFor($kim->refresh()))->toBe('America/New_York')
        ->and(BoostClock::timezoneFor(null))->toBe('Asia/Kolkata');
});

it('never lets two accounts post the same comment: a duplicate is rewritten and still posted', function () {
    $payload = $this->item->payload;
    $payload['engagement_comments'][1]['text'] = $payload['engagement_comments'][0]['text'];
    $payload['engagement_comments'][2]['text'] = mb_strtoupper($payload['engagement_comments'][0]['text']).'!!';
    $this->item->forceFill(['payload' => $payload])->save();

    BoostCommentRewriter::fake([
        ['text' => 'Same thing happened to us once the pipeline reviews went weekly.'],
        // Still too close to Adi's: the rewrite is tried again, then a stock line takes its place.
        ['text' => $payload['engagement_comments'][0]['text']],
        ['text' => $payload['engagement_comments'][0]['text']],
    ]);

    $actions = planBoost($this, BoostPlanner::seeded(3), CarbonImmutable::parse('2026-12-08 04:30:00', 'UTC'));
    $comments = $actions->where('kind', 'comment')->keyBy('profile_key');

    // Whichever of the three goes first keeps the words; the other two get new ones.
    $three = collect(['adi', 'aquila', 'kim'])->map(fn (string $key): string => $comments[$key]->text);
    expect($comments->count())->toBe(6)
        ->and($comments->every(fn (BoostAction $a) => $a->status === 'queued'))->toBeTrue()
        ->and($three->filter(fn (string $t): bool => CommentVariety::nearDuplicate($t, $payload['engagement_comments'][0]['text'])))->toHaveCount(1)
        ->and($three->all())->toContain('Same thing happened to us once the pipeline reviews went weekly.')
        ->and($three->intersect(CommentVariety::FALLBACK))->toHaveCount(1);

    // No two different accounts leave the same or nearly the same words anywhere on the post.
    $written = $actions->whereIn('kind', ['comment', 'reply'])->values();
    foreach ($written as $a) {
        foreach ($written as $b) {
            if ($a->unipile_account_id !== $b->unipile_account_id) {
                expect(CommentVariety::nearDuplicate($a->text, $b->text))->toBeFalse();
            }
        }
    }
});

it('treats normalised and nearly equal comments as the same text', function () {
    expect(CommentVariety::nearDuplicate('Great post, Nelbin!', 'great post nelbin'))->toBeTrue()
        ->and(CommentVariety::nearDuplicate('This is so useful for our sales team.', 'This is so useful for our sales teams'))->toBeTrue()
        ->and(CommentVariety::nearDuplicate('We saw the same with our SDR replies.', 'Pricing pages need the calculator first.'))->toBeFalse()
        ->and(CommentVariety::nearDuplicate('', 'Anything'))->toBeFalse();

    foreach (CommentVariety::FALLBACK as $i => $a) {
        foreach (CommentVariety::FALLBACK as $j => $b) {
            expect($i === $j || ! CommentVariety::nearDuplicate($a, $b))->toBeTrue();
        }
    }
});

it('draws a front-weighted, seedable delay that never comes inside the first 10 minutes', function () {
    $clock = new BoostClock(BoostRandom::seeded(11));
    $again = new BoostClock(BoostRandom::seeded(11));
    $delays = array_map(fn () => $clock->engagementDelay(), range(1, 400));

    expect(array_map(fn () => $again->engagementDelay(), range(1, 400)))->toBe($delays)
        ->and(min($delays))->toBeGreaterThanOrEqual(600)
        ->and(max($delays))->toBeLessThanOrEqual(129600);

    sort($delays);
    // Median near 75 minutes, most inside three hours.
    expect($delays[200])->toBeGreaterThan(3000)->toBeLessThan(6500)
        ->and($delays[(int) (400 * 0.8)])->toBeLessThan(3 * 3600)
        ->and(BoostClock::inverseNormal(0.5))->toEqualWithDelta(0.0, 1e-9)
        ->and(BoostClock::inverseNormal(0.975))->toEqualWithDelta(1.959964, 1e-5);
});

it('moves an action due at night to the next morning when the queue runs it late, without posting', function () {
    Queue::fake([RunBoostAction::class]);
    Http::fake();
    app()->instance(BoostRandom::class, BoostRandom::seeded(5));

    $actions = planBoost($this, BoostPlanner::seeded(5), CarbonImmutable::parse('2026-12-08 04:30:00', 'UTC'));
    $comment = $actions->first(fn (BoostAction $a) => $a->kind === 'comment' && $a->profile_key === 'adi');

    // A worker came back at 02:00 India time with a backlog.
    $this->travelTo(CarbonImmutable::parse('2026-12-08 20:30:00', 'UTC'));
    (new RunBoostAction($comment->id))->handle(app(UnipileClient::class));

    $comment->refresh();
    expect($comment->status)->toBe('queued')
        ->and(localHour($comment, 'Asia/Kolkata'))->toBeGreaterThanOrEqual(8)->toBeLessThan(22)
        ->and(CarbonImmutable::instance($comment->run_at)->isAfter(now()))->toBeTrue();
    Http::assertNothingSent();
    Queue::assertPushed(RunBoostAction::class, fn (RunBoostAction $job): bool => $job->actionId === $comment->id);
});

it('holds an account back when another account just acted on the same post', function () {
    Queue::fake([RunBoostAction::class]);
    Http::fake();

    $actions = planBoost($this, BoostPlanner::seeded(5), CarbonImmutable::parse('2026-12-08 04:30:00', 'UTC'));
    $adi = $actions->first(fn (BoostAction $a) => $a->kind === 'comment' && $a->profile_key === 'adi');
    $kim = $actions->first(fn (BoostAction $a) => $a->kind === 'comment' && $a->profile_key === 'kim');

    $this->travelTo($kim->run_at);
    $adi->forceFill(['status' => 'posted', 'posted_at' => now()->subSeconds(40), 'unipile_ref' => 'cmt_adi'])->save();
    (new RunBoostAction($kim->id))->handle(app(UnipileClient::class));

    expect($kim->refresh()->status)->toBe('queued')
        ->and((int) now()->diffInSeconds($kim->run_at))->toBeGreaterThanOrEqual(150 - 40);
    Http::assertNothingSent();
});

it('never posts a reply sooner than its planned gap after the comment actually went out', function () {
    Queue::fake([RunBoostAction::class]);
    Http::fake();

    $actions = planBoost($this, BoostPlanner::seeded(5), CarbonImmutable::parse('2026-12-08 04:30:00', 'UTC'));
    $reply = $actions->firstWhere('kind', 'reply');
    $comment = $actions->firstWhere('id', $reply->parent_action_id);

    // The comment went out late (a retry), one minute before the reply's planned moment.
    $this->travelTo($reply->run_at);
    $comment->forceFill(['status' => 'posted', 'posted_at' => now()->subMinute(), 'unipile_ref' => 'cmt_1'])->save();
    (new RunBoostAction($reply->id))->handle(app(UnipileClient::class));

    $gap = max(300, $reply->offset_seconds - $comment->offset_seconds);
    expect($reply->refresh()->status)->toBe('queued')
        ->and(CarbonImmutable::instance($reply->run_at)->greaterThanOrEqualTo(now()->subMinute()->addSeconds($gap)))->toBeTrue();
    Http::assertNothingSent();
});

it('defers to the next day when an account hits its daily safety ceiling, never drops the comment', function () {
    Queue::fake([RunBoostAction::class]);
    Http::fake();
    MemberProfile::query()->whereKey($this->members['adi']['user']->id)->update(['daily_boost_cap' => 1]);

    $actions = planBoost($this, BoostPlanner::seeded(5), CarbonImmutable::parse('2026-12-08 04:30:00', 'UTC'));
    $comment = $actions->first(fn (BoostAction $a) => $a->kind === 'comment' && $a->profile_key === 'adi');
    $this->travelTo($comment->run_at);

    // Adi already posted one comment today on another post.
    $otherPost = Post::factory()->create(['workspace_id' => $this->post->workspace_id]);
    $otherRun = BoostRun::query()->create(['post_id' => $otherPost->id, 'review_item_id' => $this->item->id, 'status' => 'done']);
    BoostAction::query()->create(['run_id' => $otherRun->id, 'user_id' => $this->members['adi']['user']->id, 'profile_key' => 'adi', 'unipile_account_id' => 'acc_adi',
        'via' => 'unipile', 'kind' => 'comment', 'text' => 'Earlier.', 'status' => 'posted', 'posted_at' => now()->subHours(2)]);

    (new RunBoostAction($comment->id))->handle(app(UnipileClient::class));

    $comment->refresh();
    $local = CarbonImmutable::instance($comment->run_at)->setTimezone('Asia/Kolkata');
    expect($comment->status)->toBe('queued')
        ->and($local->toDateString())->toBe(now()->setTimezone('Asia/Kolkata')->addDay()->toDateString())
        ->and(localHour($comment, 'Asia/Kolkata'))->toBeGreaterThanOrEqual(8)->toBeLessThan(22);
    Http::assertNothingSent();
    Queue::assertPushed(RunBoostAction::class, fn (RunBoostAction $job): bool => $job->actionId === $comment->id);
});
