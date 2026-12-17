<?php

declare(strict_types=1);

use App\Enums\Post\PublishStatus;
use App\Enums\Post\Status as PostStatus;
use App\Enums\SocialAccount\Platform;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use App\Support\PostingSchedule;
use App\Tantra\Create\ReviewFeed;
use App\Tantra\Review\Actions\ImportBatch;
use App\Tantra\Review\Actions\ReviewActions;
use App\Tantra\Review\Enums\ReviewStatus;
use App\Tantra\Review\Models\ReviewItem;
use App\Tantra\Review\Models\WorkspaceSettings;
use App\Tantra\Review\PublishTruth;
use App\Tantra\Review\ReviewGate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

// 17 Dec 2026: Review must say what really happened to a post (published, failed, missed), approving must always
// release the post, and a missed post can be moved to a new time.

beforeEach(function () {
    Mail::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-11 12:00:00', 'UTC'));

    $result = createApiTestToken();
    $this->owner = $result['user'];
    $this->adi = $result['workspace'];
    $this->teammate = User::factory()->create(['account_id' => $this->owner->account_id]);
    $this->team = Workspace::factory()->create(['account_id' => $this->owner->account_id, 'user_id' => $this->teammate->id]);
    $this->team->members()->attach($this->teammate->id, membershipPivot('admin'));
    $this->team->members()->attach($this->owner->id, membershipPivot('admin'));

    WorkspaceSettings::query()->create(['workspace_id' => $this->adi->id, 'brand_profile_key' => 'adi', 'review_owner_user_id' => $this->owner->id]);
    WorkspaceSettings::query()->create(['workspace_id' => $this->team->id, 'brand_profile_key' => 'mate', 'review_owner_user_id' => $this->teammate->id]);

    $weekdays = PostingSchedule::empty();
    foreach ([1, 2, 3, 4, 5] as $day) {
        $weekdays = $weekdays->withTime($day, '08:30');
    }
    foreach ([$this->adi, $this->team] as $workspace) {
        SocialAccount::factory()->create(['workspace_id' => $workspace->id, 'platform' => Platform::LinkedIn, 'timezone' => 'America/New_York', 'posting_schedule' => $weekdays]);
    }
});

function truthItem(object $test, string $id, string $profile = 'adi', string $date = '2026-11-16'): ReviewItem
{
    ImportBatch::execute($test->owner, ['engine_batch_id' => '9', 'posts' => [[
        'engine_post_id' => $id, 'profile' => $profile, 'platform' => 'linkedin', 'date' => $date, 'time' => '08:30', 'tz' => 'America/New_York', 'text' => "Copy for $id.",
    ]]]);

    return ReviewItem::query()->where('engine_post_id', $id)->sole();
}

function truthPost(ReviewItem $item): Post
{
    return Post::query()->where('post_group_id', $item->post_group_id)->sole();
}

it('releases the post when someone other than the review owner approves it over the CRM (no pending_approval)', function () {
    // The teammate joined and owns review in their workspace, so TryPost alone would park the owner's write for approval.
    $this->teammate->forceFill(['password' => bcrypt('x')])->save();
    $item = truthItem($this, 'E2', 'mate');
    ReviewGate::trustCrmCaller();

    $result = ReviewActions::approve($this->owner, $item);

    expect($result['status'])->toBe('scheduled')
        ->and(truthPost($item)->status)->toBe(PostStatus::Scheduled)
        ->and($item->refresh()->review_status)->toBe(ReviewStatus::Scheduled);
});

it('reports publish_state and publish_error on Review items, and moves review_status with the post', function () {
    $item = truthItem($this, 'T1');
    ReviewActions::approve($this->owner, $item);
    $post = truthPost($item);

    $card = fn (): array => collect(ReviewFeed::for($this->owner, 'approved')['items'])->firstWhere('ref', $item->id)
        ?? collect(ReviewFeed::for($this->owner, 'published')['items'])->firstWhere('ref', $item->id);

    expect($card()['publish_state'])->toBe('scheduled')->and($card()['publish_error'])->toBeNull()->and($card()['status'])->toBe('scheduled');

    $post->writePublication(['publish_status' => PublishStatus::Published, 'platform_url' => 'https://www.linkedin.com/feed/update/urn:li:share:1']);
    $post->markAsPublished();

    expect($item->refresh()->review_status)->toBe(ReviewStatus::Published)
        ->and($card()['publish_state'])->toBe('published')
        ->and($card()['status'])->toBe('published')
        ->and($card()['post_url'])->toBe('https://www.linkedin.com/feed/update/urn:li:share:1');
});

it('fails a missed post with a reason after 10 minutes, and Review says so', function () {
    $item = truthItem($this, 'M1');
    ReviewActions::approve($this->owner, $item);
    $post = truthPost($item);
    // Parked as TryPost used to leave it: never released.
    $post->forceFill(['status' => PostStatus::PendingApproval])->saveQuietly();

    $this->travelTo($post->scheduled_at->addMinutes(5));
    expect(PublishTruth::sweepMissed())->toBe([]);
    expect(PublishTruth::state(collect([$post->fresh()]))['publish_state'])->toBe('waiting_release');

    $this->travelTo($post->scheduled_at->addMinutes(11));
    expect(PublishTruth::sweepMissed())->toBe([$post->id]);

    $post->refresh();
    expect($post->status)->toBe(PostStatus::Failed)
        ->and($post->error_message)->toBe(PublishTruth::MISSED_NOT_RELEASED)
        ->and(data_get($post->error_context, 'reason'))->toBe('missed_slot')
        ->and($item->refresh()->review_status)->toBe(ReviewStatus::Failed);

    $card = collect(ReviewFeed::for($this->owner, 'published')['items'])->firstWhere('ref', $item->id);
    expect($card['publish_state'])->toBe('missed')->and($card['publish_error'])->toContain('Missed its time');
});

it('leaves a post held by the plan scheduled, and never sweeps posts of items not approved', function () {
    config(['tantra.billing.enforce' => true]);
    $item = truthItem($this, 'H1');
    ReviewActions::approve($this->owner, $item);
    $post = truthPost($item);
    $this->travelTo($post->scheduled_at->addHour());

    expect(PublishTruth::sweepMissed())->toBe([])
        ->and($post->fresh()->status)->toBe(PostStatus::Scheduled)
        ->and(PublishTruth::state(collect([$post->fresh()]))['publish_state'])->toBe('held');
});

it('reschedules a missed post to a new time with the error cleared, and refuses the past', function () {
    $item = truthItem($this, 'R1');
    ReviewActions::approve($this->owner, $item);
    $post = truthPost($item);
    $this->travelTo($post->scheduled_at->addMinutes(20));
    PublishTruth::sweepMissed();
    expect($item->refresh()->review_status)->toBe(ReviewStatus::Failed);

    expect(fn () => ReviewActions::reschedule($this->owner, $item, now()->subHour()->toIso8601String()))->toThrow(ValidationException::class, 'future');

    $at = now()->addDay()->startOfHour();
    $result = ReviewActions::reschedule($this->owner, $item->refresh(), $at->toIso8601String());

    $post->refresh();
    expect($result['status'])->toBe('scheduled')
        ->and($post->status)->toBe(PostStatus::Scheduled)
        ->and($post->publish_status)->toBe(PublishStatus::Pending)
        ->and($post->error_message)->toBeNull()
        ->and($post->scheduled_at->equalTo($at))->toBeTrue()
        ->and($item->refresh()->review_status)->toBe(ReviewStatus::Scheduled);
});

it('refuses to reschedule a published post', function () {
    $item = truthItem($this, 'R2');
    ReviewActions::approve($this->owner, $item);
    $post = truthPost($item);
    $post->writePublication(['publish_status' => PublishStatus::Published]);
    $post->markAsPublished();

    expect(fn () => ReviewActions::reschedule($this->owner, $item->refresh(), now()->addDay()->toIso8601String()))->toThrow(ValidationException::class);
});

it('unapproves a failed post back to an editable draft', function () {
    $item = truthItem($this, 'U1');
    ReviewActions::approve($this->owner, $item);
    $post = truthPost($item);
    $this->travelTo($post->scheduled_at->addMinutes(20));
    PublishTruth::sweepMissed();

    ReviewActions::unapprove($this->owner, $item->refresh());

    expect($item->refresh()->review_status)->toBe(ReviewStatus::InReview)
        ->and($post->refresh()->status)->toBe(PostStatus::Draft)
        ->and($post->error_message)->toBeNull();
});

it('releases only future stuck posts in the backfill, and reports what it did', function () {
    $future = truthItem($this, 'B1', 'adi', '2026-11-20');
    $past = truthItem($this, 'B2', 'adi', '2026-11-12');
    ReviewActions::approve($this->owner, $future);
    ReviewActions::approve($this->owner, $past);
    truthPost($future)->forceFill(['status' => PostStatus::PendingApproval])->saveQuietly();
    truthPost($past)->forceFill(['status' => PostStatus::PendingApproval])->saveQuietly();
    $this->travelTo(CarbonImmutable::parse('2026-11-13 12:00:00', 'UTC'));

    $this->artisan('tantra:review-truth --release')->assertSuccessful();

    expect(truthPost($future)->status)->toBe(PostStatus::Scheduled)
        ->and(truthPost($past)->status)->toBe(PostStatus::PendingApproval);

    $this->artisan('tantra:review-truth --missed --sync')->assertSuccessful();
    expect(truthPost($past)->status)->toBe(PostStatus::Failed)
        ->and($past->refresh()->review_status)->toBe(ReviewStatus::Failed);
});
