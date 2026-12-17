<?php

declare(strict_types=1);

use App\Enums\Post\Status as PostStatus;
use App\Enums\SocialAccount\Platform;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use App\Tantra\Boost\Boost;
use App\Tantra\Boost\BoostAction;
use App\Tantra\Boost\BoostPlanner;
use App\Tantra\Boost\BoostRun;
use App\Tantra\Boost\MemberProfile;
use App\Tantra\Boost\RunBoostAction;
use App\Tantra\Boost\ThreadDelivery;
use App\Tantra\Review\Actions\ImportBatch;
use App\Tantra\Review\Models\ReviewItem;
use App\Tantra\Review\Models\WorkspaceSettings;
use App\Tantra\Unipile\UnipileClient;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'tantra.boost.enabled' => true,
        'tantra.unipile.dsn' => 'https://unipile.test/v2',
        'tantra.unipile.key' => 'k',
    ]);

    $result = createApiTestToken();
    $this->adi = $result['user'];
    $this->adiWs = $result['workspace'];
    $this->nelbin = User::factory()->create(['account_id' => $this->adi->account_id]);
    $this->nelbinWs = Workspace::factory()->create(['account_id' => $this->adi->account_id, 'user_id' => $this->nelbin->id]);
    $this->aquila = User::factory()->create(['account_id' => $this->adi->account_id]);
    $this->aquilaWs = Workspace::factory()->create(['account_id' => $this->adi->account_id, 'user_id' => $this->aquila->id]);
    $this->nelbinWs->members()->attach($this->nelbin->id, membershipPivot('admin'));
    $this->aquilaWs->members()->attach($this->aquila->id, membershipPivot('admin'));

    foreach ([[$this->adiWs, 'adi', $this->adi], [$this->nelbinWs, 'nelbin', $this->nelbin], [$this->aquilaWs, 'aquila', $this->aquila]] as [$ws, $key, $user]) {
        WorkspaceSettings::query()->create(['workspace_id' => $ws->id, 'brand_profile_key' => $key, 'review_owner_user_id' => $user->id]);
    }
    SocialAccount::factory()->create(['workspace_id' => $this->nelbinWs->id, 'platform' => Platform::LinkedIn]);

    // Adi and Nelbin can boost; Aquila never gave consent.
    MemberProfile::query()->create(['user_id' => $this->adi->id, 'unipile_account_id' => 'acc_adi', 'unipile_confirmed_at' => now(), 'boost_consent_at' => now()]);
    MemberProfile::query()->create(['user_id' => $this->nelbin->id, 'unipile_account_id' => 'acc_nelbin', 'unipile_confirmed_at' => now(), 'boost_consent_at' => now()]);
    MemberProfile::query()->create(['user_id' => $this->aquila->id, 'unipile_account_id' => 'acc_aquila', 'unipile_confirmed_at' => now()]);

    ImportBatch::execute($this->adi, ['engine_batch_id' => '4', 'posts' => [[
        'engine_post_id' => 'NA1', 'profile' => 'nelbin', 'platform' => 'linkedin', 'date' => '2026-11-16', 'time' => '08:30',
        'tz' => 'America/New_York', 'text' => 'Post.',
        'engagement_comments' => [
            ['by' => 'adi', 'text' => 'Adi comment.', 'reply_to' => null],
            ['by' => 'aquila', 'text' => 'Aquila comment.', 'reply_to' => null],
            ['by' => 'nelbin', 'text' => 'Author answers Adi.', 'reply_to' => 0],
            ['by' => 'nelbin', 'text' => 'Author answers Aquila.', 'reply_to' => 1],
        ],
    ]]]);

    $this->item = ReviewItem::query()->where('engine_post_id', 'NA1')->sole();
    $this->post = Post::query()->where('post_group_id', $this->item->post_group_id)->sole();
    $this->post->forceFill(['status' => PostStatus::Published, 'platform_post_id' => 'urn:li:share:7000000000000000001'])->saveQuietly();
});

it('plans the thread as written: comments from each person\'s own moment, a reaction too, replies after their comment', function () {
    $run = BoostRun::query()->create(['post_id' => $this->post->id, 'review_item_id' => $this->item->id, 'status' => 'running']);
    $start = CarbonImmutable::parse('2026-11-16 13:30:00', 'UTC');

    $actions = collect((new BoostPlanner(fn (int $min, int $max): int => intdiv($min + $max, 2)))->plan($run, $start));

    $adiComment = $actions->first(fn (BoostAction $a) => $a->kind === 'comment' && $a->profile_key === 'adi');
    $adiReaction = $actions->first(fn (BoostAction $a) => $a->kind === 'reaction' && $a->profile_key === 'adi');
    $replyToAdi = $actions->first(fn (BoostAction $a) => $a->kind === 'reply' && $a->entry_index === 2);
    $aquilaComment = $actions->first(fn (BoostAction $a) => $a->kind === 'comment' && $a->profile_key === 'aquila');
    $replyToAquila = $actions->first(fn (BoostAction $a) => $a->kind === 'reply' && $a->entry_index === 3);

    // Every draw at its midpoint: Adi's first touch lands at the median (75 minutes), he reacts first, then comments.
    expect($adiComment->status)->toBe('queued')
        ->and($adiReaction->offset_seconds)->toBe(4500)
        ->and($adiComment->offset_seconds)->toBe(4500 + 310)
        ->and($replyToAdi->parent_action_id)->toBe($adiComment->id)
        ->and($replyToAdi->unipile_account_id)->toBe('acc_nelbin')
        ->and($replyToAdi->offset_seconds - $adiComment->offset_seconds)->toBeGreaterThanOrEqual(300)->toBeLessThanOrEqual(5400 + 240)
        ->and($aquilaComment->status)->toBe('skipped')
        ->and($aquilaComment->error)->toBe('no consent to post in their name')
        ->and($replyToAquila->status)->toBe('skipped')
        ->and($actions->where('kind', 'reaction')->pluck('profile_key')->all())->toBe(['adi']);
});

it('posts a reply in its comment thread once the comment is posted', function () {
    Http::fake([
        'unipile.test/v2/acc_adi/posts/*/comments' => Http::response(['id' => 'cmt_1'], 201),
        'unipile.test/v2/acc_nelbin/posts/*/comments/cmt_1' => Http::response(['id' => 'rep_1'], 201),
        'unipile.test/v2/*/posts/*' => Http::response(['id' => 'soc_1']),
    ]);

    $run = BoostRun::query()->create(['post_id' => $this->post->id, 'review_item_id' => $this->item->id, 'status' => 'running']);
    (new BoostPlanner(fn (int $min, int $max): int => $min))->plan($run, CarbonImmutable::now());

    $comment = BoostAction::query()->where('kind', 'comment')->where('profile_key', 'adi')->sole();
    $reply = BoostAction::query()->where('kind', 'reply')->where('entry_index', 2)->sole();

    runBoostActionWhenDue($comment);
    runBoostActionWhenDue($reply);

    expect($comment->refresh()->status)->toBe('posted')
        ->and($comment->unipile_ref)->toBe('cmt_1')
        ->and($reply->refresh()->status)->toBe('posted')
        ->and($reply->unipile_ref)->toBe('rep_1')
        ->and($run->refresh()->unipile_post_ref)->toBe('soc_1');

    Http::assertSent(fn ($r): bool => str_ends_with($r->url(), '/acc_nelbin/posts/soc_1/comments/cmt_1') && $r['text'] === 'Author answers Adi.');
});

it('pauses an account for 72 hours when LinkedIn restricts it', function () {
    Http::fake([
        'unipile.test/v2/acc_adi/posts/*/comments' => Http::response(['detail' => 'Account restricted by LinkedIn'], 403),
        'unipile.test/v2/*/posts/*' => Http::response(['id' => 'soc_1']),
    ]);

    $run = BoostRun::query()->create(['post_id' => $this->post->id, 'review_item_id' => $this->item->id, 'status' => 'running']);
    (new BoostPlanner(fn (int $min, int $max): int => $min))->plan($run, CarbonImmutable::now());
    $comment = BoostAction::query()->where('kind', 'comment')->where('profile_key', 'adi')->sole();

    runBoostActionWhenDue($comment);

    expect($comment->refresh()->status)->toBe('failed')
        ->and(MemberProfile::query()->find($this->adi->id)->boost_paused_until->isFuture())->toBeTrue();
});

it('posts nothing while boosting is switched off', function () {
    config(['tantra.boost.enabled' => false]);
    Http::fake();

    $run = BoostRun::query()->create(['post_id' => $this->post->id, 'review_item_id' => $this->item->id, 'status' => 'running']);
    (new BoostPlanner)->plan($run, CarbonImmutable::now());
    $comment = BoostAction::query()->where('kind', 'comment')->where('profile_key', 'adi')->sole();

    (new RunBoostAction($comment->id))->handle(app(UnipileClient::class));

    expect($comment->refresh()->status)->toBe('skipped');
    Http::assertNothingSent();
});

it('reads the LinkedIn id of a published post from its id or URL', function () {
    $post = (new Post)->forceFill(['platform_post_id' => 'zp_1', 'platform_url' => 'https://www.linkedin.com/feed/update/urn:li:share:7526183703878864896']);

    expect(Boost::nativeRef($post))->toBe('urn:li:share:7526183703878864896');
});

it('boosts the thread as the review owner left it: edits applied, removed comments and their replies left out', function () {
    $this->actingAs($this->nelbin)->postJson(route('tantra.review.items.thread', [$this->item, 0]), ['text' => 'Adi comment, edited.'])->assertOk();
    $this->actingAs($this->nelbin)->postJson(route('tantra.review.items.thread', [$this->item, 1]), ['excluded' => true])->assertOk();

    $thread = collect($this->item->refresh()->thread());
    expect($thread[0]['edited'])->toBeTrue()
        ->and($thread[1]['excluded'])->toBeTrue()
        ->and($thread[3]['excluded'])->toBeTrue(); // the reply under the removed comment goes too

    $run = BoostRun::query()->create(['post_id' => $this->post->id, 'review_item_id' => $this->item->id, 'status' => 'running']);
    $actions = collect((new BoostPlanner(fn (int $min, int $max): int => $min))->plan($run, CarbonImmutable::now()));

    expect($actions->firstWhere('kind', 'comment')->text)->toBe('Adi comment, edited.')
        ->and($actions->pluck('entry_index')->unique()->sort()->values()->all())->toBe([0, 2])
        ->and($actions->where('profile_key', 'aquila')->all())->toBe([]);
});

it('lets only the review owner edit the thread, without dashes', function () {
    $this->actingAs($this->aquila)->postJson(route('tantra.review.items.thread', [$this->item, 0]), ['text' => 'Mine now.'])->assertClientError();
    $this->actingAs($this->nelbin)->postJson(route('tantra.review.items.thread', [$this->item, 0]), ['text' => "Good point \u{2014} agreed."])->assertStatus(422);
    $this->actingAs($this->nelbin)->postJson(route('tantra.review.items.thread', [$this->item, 9]), ['text' => 'Nothing here.'])->assertStatus(422);

    expect($this->item->refresh()->thread()[0]['text'])->toBe('Adi comment.');
});

it('shows on the review screen exactly what the boost will do, before and after go-live', function () {
    Http::fake([
        'unipile.test/v2/acc_adi/posts/*/comments' => Http::response(['id' => 'cmt_1'], 201),
        'unipile.test/v2/*/posts/*' => Http::response(['id' => 'soc_1']),
    ]);

    $before = collect(ThreadDelivery::for($this->item, $this->post, null)['entries'])->keyBy('index');
    expect($before[0]['state'])->toBe('ready')->and($before[0]['via'])->toBe('unipile')
        ->and($before[1]['state'])->toBe('blocked')->and($before[1]['reason'])->toBe('no consent to post in their name')
        ->and($before[2]['kind'])->toBe('reply')->and($before[2]['state'])->toBe('ready')
        ->and($before[3]['state'])->toBe('blocked')->and($before[3]['reason'])->toBe('its comment cannot be posted');

    $run = BoostRun::query()->create(['post_id' => $this->post->id, 'review_item_id' => $this->item->id, 'status' => 'running']);
    (new BoostPlanner(fn (int $min, int $max): int => $min))->plan($run, CarbonImmutable::now());
    $comment = BoostAction::query()->where('kind', 'comment')->where('profile_key', 'adi')->sole();
    runBoostActionWhenDue($comment);

    $after = collect(ThreadDelivery::for($this->item, $this->post, null)['entries'])->keyBy('index');
    expect($after[0]['state'])->toBe('posted')
        ->and($after[1]['state'])->toBe('skipped')
        ->and($after[2]['state'])->toBe('queued');
});

it('has every pod member who can boost save the post once, after their first comment or reply', function () {
    $run = BoostRun::query()->create(['post_id' => $this->post->id, 'review_item_id' => $this->item->id, 'status' => 'running']);
    $actions = collect((new BoostPlanner(fn (int $min, int $max): int => $min))->plan($run, CarbonImmutable::parse('2026-11-16 13:30:00', 'UTC')));

    $saves = $actions->where('kind', 'save');
    $adiComment = $actions->first(fn (BoostAction $a) => $a->kind === 'comment' && $a->profile_key === 'adi');

    // Aquila never gave consent, so her comment is skipped and she saves nothing; Adi and Nelbin save once each.
    expect($saves->pluck('unipile_account_id')->sort()->values()->all())->toBe(['acc_adi', 'acc_nelbin'])
        ->and($saves->every(fn (BoostAction $a) => $a->status === 'queued'))->toBeTrue()
        ->and($saves->firstWhere('unipile_account_id', 'acc_adi')->offset_seconds)->toBeGreaterThan($adiComment->offset_seconds);
});

it('plans no saves when saving is switched off', function () {
    config(['tantra.boost.save' => false]);
    $run = BoostRun::query()->create(['post_id' => $this->post->id, 'review_item_id' => $this->item->id, 'status' => 'running']);
    $actions = collect((new BoostPlanner(fn (int $min, int $max): int => $min))->plan($run, CarbonImmutable::now()));

    expect($actions->where('kind', 'save'))->toBeEmpty();
});

it('saves the post through the LinkedIn raw route and checks the save stuck', function () {
    $postRef = base64_encode('["activity:7000000000000000009"]');
    Http::fake([
        'unipile.test/v2/acc_adi/linkedin/' => Http::sequence()
            ->push('', 200)
            ->push(['object' => 'LinkedInRawResponse', 'data' => ['saved' => true]], 200),
        'unipile.test/v2/*/posts/*' => Http::response(['id' => $postRef]),
    ]);

    $run = BoostRun::query()->create(['post_id' => $this->post->id, 'review_item_id' => $this->item->id, 'status' => 'running']);
    (new BoostPlanner(fn (int $min, int $max): int => $min))->plan($run, CarbonImmutable::now());
    $save = BoostAction::query()->where('kind', 'save')->where('unipile_account_id', 'acc_adi')->sole();

    runBoostActionWhenDue($save);

    expect($save->refresh()->status)->toBe('posted')
        ->and($save->unipile_ref)->toBe('saved:urn:li:activity:7000000000000000009');
    Http::assertSent(fn ($r): bool => str_ends_with($r->url(), '/acc_adi/linkedin/') && $r['method'] === 'POST'
        && str_contains((string) $r['url'], 'voyagerFeedDashSaveStates/') && str_contains((string) $r['url'], rawurlencode('urn:li:fsd_saveState:(SAVE,urn:li:activity:7000000000000000009)'))
        && $r['body'] === ['patch' => ['$set' => ['saved' => true]]]);
});

it('reads the activity behind a Unipile post id or a share URL', function () {
    expect(UnipileClient::activityUrn(base64_encode('["activity:7533194797499514881"]')))->toBe('urn:li:activity:7533194797499514881')
        ->and(UnipileClient::activityUrn('soc_1', 'https://www.linkedin.com/posts/x_we-reached-activity-7533194797499514881-I6l_'))->toBe('urn:li:activity:7533194797499514881')
        ->and(UnipileClient::activityUrn('soc_1', 'urn:li:share:1'))->toBeNull();
});

it('skips with a readable reason when the teammate\'s Unipile account is gone (404)', function () {
    Http::fake([
        'unipile.test/v2/acc_adi/posts/*/comments' => Http::response(['detail' => 'Account with given id acc_adi not found'], 404),
        'unipile.test/v2/*/posts/*' => Http::response(['id' => 'soc_1']),
    ]);

    $run = BoostRun::query()->create(['post_id' => $this->post->id, 'review_item_id' => $this->item->id, 'status' => 'running']);
    (new BoostPlanner(fn (int $min, int $max): int => $min))->plan($run, CarbonImmutable::now());
    $comment = BoostAction::query()->where('kind', 'comment')->where('profile_key', 'adi')->sole();

    runBoostActionWhenDue($comment);

    expect($comment->refresh()->status)->toBe('skipped')
        ->and($comment->error)->toContain('LinkedIn connection is gone')
        ->and(MemberProfile::query()->find($this->adi->id)->boost_paused_until)->toBeNull();
});

it('does not call a 404 about a missing post a gone account', function () {
    Http::fake([
        'unipile.test/v2/acc_adi/posts/*/comments' => Http::response(['detail' => 'Post not found for this account'], 404),
        'unipile.test/v2/*/posts/*' => Http::response(['id' => 'soc_1']),
    ]);

    $run = BoostRun::query()->create(['post_id' => $this->post->id, 'review_item_id' => $this->item->id, 'status' => 'running']);
    (new BoostPlanner(fn (int $min, int $max): int => $min))->plan($run, CarbonImmutable::now());
    $comment = BoostAction::query()->where('kind', 'comment')->where('profile_key', 'adi')->sole();

    runBoostActionWhenDue($comment);

    expect((string) $comment->refresh()->error)->not->toContain('LinkedIn connection is gone');
});

it('acts from the teammate\'s current Unipile id when their profile moved after the run was planned', function () {
    Http::fake([
        'unipile.test/v2/acc_adi_live/posts/*/comments' => Http::response(['id' => 'cm_live']),
        'unipile.test/v2/*/posts/*' => Http::response(['id' => 'soc_1']),
    ]);

    $run = BoostRun::query()->create(['post_id' => $this->post->id, 'review_item_id' => $this->item->id, 'status' => 'running']);
    (new BoostPlanner(fn (int $min, int $max): int => $min))->plan($run, CarbonImmutable::now());
    $comment = BoostAction::query()->where('kind', 'comment')->where('profile_key', 'adi')->sole();
    MemberProfile::query()->whereKey($this->adi->id)->update(['unipile_account_id' => 'acc_adi_live']);

    runBoostActionWhenDue($comment);

    expect($comment->refresh()->status)->toBe('posted')
        ->and($comment->unipile_account_id)->toBe('acc_adi_live');
});
