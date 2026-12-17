<?php

declare(strict_types=1);

use App\Enums\Post\Status as PostStatus;
use App\Enums\PostPlatform\ContentType;
use App\Enums\SocialAccount\Platform;
use App\Enums\SocialAccount\Status;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use App\Tantra\Review\Actions\ImportBatch;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

// tantra: Part D2, a person's Content LinkedIn moves onto their Sending account's Unipile session. Unipile is faked: nothing is published.

beforeEach(function () {
    Cache::flush();
    config(['tantra.unipile.dsn' => 'https://unipile.test/v2', 'tantra.unipile.key' => 'k']);
    $this->owner = User::factory()->create();
    $this->ws = Workspace::factory()->create(['account_id' => $this->owner->account_id, 'user_id' => $this->owner->id, 'name' => 'Adi']);
    $this->nelbin = SocialAccount::factory()->create(['workspace_id' => $this->ws->id, 'platform' => Platform::LinkedIn, 'display_name' => 'Nelbin Joseph', 'status' => Status::Connected, 'platform_user_id' => 'FubkJrZETv']);
    $this->scott = SocialAccount::factory()->create(['workspace_id' => $this->ws->id, 'platform' => Platform::LinkedIn, 'display_name' => 'scott mcarthur', 'status' => Status::Connected]);
    config([
        'tantra.engagement_channels.key' => 'crm-key',
        'tantra.engagement_channels.workspaces' => "ws_team={$this->ws->id}",
    ]);
    Http::fake(['unipile.test/v2/accounts*' => Http::response(['data' => [
        ['id' => 'acc_nelbin', 'name' => 'Nelbin Joseph', 'type' => 'LINKEDIN', 'status' => 'running'],
        ['id' => 'acc_nelbin2', 'name' => 'Nelbin Joseph', 'type' => 'LINKEDIN', 'status' => 'running'],
        ['id' => 'acc_dead', 'name' => 'Nelbin Joseph', 'type' => 'LINKEDIN', 'status' => 'disconnected'],
        ['id' => 'acc_other', 'name' => 'Someone Else', 'type' => 'LINKEDIN', 'status' => 'running'],
    ]])]);
});

function liRoutes(object $t, array $routes, bool $dry): \Illuminate\Testing\TestResponse
{
    return $t->withHeaders(['Authorization' => 'Bearer crm-key', 'X-Tantra-Client' => 'crm-content'])
        ->postJson('/api/tantra/engagement/publish/linkedin-routes', ['workspace' => 'ws_team', 'dry_run' => $dry, 'routes' => $routes]);
}

function nelbinPost(object $t, array $over = []): Post
{
    return Post::factory()->create([
        'workspace_id' => $t->ws->id, 'social_account_id' => $t->nelbin->id, 'platform' => Platform::LinkedIn, 'content_type' => ContentType::LinkedInPost,
        'status' => PostStatus::Scheduled, 'scheduled_at' => now()->addDay(), 'content' => 'Six reminder timings', ...$over,
    ]);
}

it('dry run changes nothing and says what would move', function () {
    $post = nelbinPost($this);
    $r = liRoutes($this, [['channel' => $this->nelbin->id, 'unipile_account_id' => 'acc_nelbin']], true)->assertOk();

    expect($r->json('data.0.result'))->toBe('would_route')
        ->and($r->json('data.0.posts_moved'))->toBe(1)
        ->and($r->json('data.0.new_channel_made'))->toBeTrue()
        ->and(SocialAccount::query()->where('platform', Platform::UnipileLinkedIn)->count())->toBe(0)
        ->and($post->fresh()->social_account_id)->toBe($this->nelbin->id);
});

it('moves unpublished posts to the Sending account channel and keeps the old channel', function () {
    $scheduled = nelbinPost($this);
    $failed = nelbinPost($this, ['status' => PostStatus::Failed, 'scheduled_at' => now()->subHour()]);
    $published = nelbinPost($this, ['status' => PostStatus::Published, 'published_at' => now()->subDay(), 'platform_post_id' => 'urn:1']);
    $poll = nelbinPost($this, ['content_type' => ContentType::LinkedInPoll]);

    $r = liRoutes($this, [['channel' => $this->nelbin->id, 'unipile_account_id' => 'acc_nelbin']], false)->assertOk();
    $new = SocialAccount::query()->where('platform', Platform::UnipileLinkedIn)->sole();

    expect($r->json('data.0.result'))->toBe('routed')
        ->and($r->json('data.0.posts_moved'))->toBe(2)
        ->and($r->json('data.0.polls_kept'))->toBe(1)
        ->and($new->platform_user_id)->toBe('acc_nelbin')
        ->and($new->workspace_id)->toBe($this->ws->id)
        ->and($scheduled->fresh()->social_account_id)->toBe($new->id)
        ->and($scheduled->fresh()->platform)->toBe(Platform::UnipileLinkedIn)
        ->and($scheduled->fresh()->content_type)->toBe(ContentType::UnipileLinkedInPost)
        ->and($scheduled->fresh()->content)->toBe('Six reminder timings')
        ->and($failed->fresh()->social_account_id)->toBe($new->id)
        ->and($published->fresh()->social_account_id)->toBe($this->nelbin->id)
        ->and($poll->fresh()->social_account_id)->toBe($this->nelbin->id)
        ->and($this->nelbin->fresh()->status)->toBe(Status::Connected)
        ->and(data_get($this->nelbin->fresh()->meta, 'replaced_by'))->toBe($new->id)
        ->and(ImportBatch::current($this->nelbin->fresh())->id)->toBe($new->id);

    // The CRM list shows the new one, not the old one; scott is untouched.
    $list = collect($this->withHeaders(['Authorization' => 'Bearer crm-key', 'X-Tantra-Client' => 'crm-content'])
        ->postJson('/api/tantra/engagement/publish/channels', ['workspace' => 'ws_team'])->json('data'));
    expect($list->pluck('id')->all())->toContain($new->id, $this->scott->id)->not->toContain($this->nelbin->id)
        ->and($list->firstWhere('id', $new->id)['unipile_account_id'])->toBe('acc_nelbin')
        ->and($list->firstWhere('id', $this->scott->id)['unipile_account_id'])->toBeNull();
});

it('refuses a disconnected, unknown or differently named account and changes nothing', function () {
    nelbinPost($this);
    $r = liRoutes($this, [
        ['channel' => $this->nelbin->id, 'unipile_account_id' => 'acc_dead'],
        ['channel' => $this->nelbin->id, 'unipile_account_id' => 'acc_gone'],
        ['channel' => $this->nelbin->id, 'unipile_account_id' => 'acc_other'],
    ], false)->assertOk();

    expect($r->json('data.*.result'))->toBe(['refused', 'refused', 'refused'])
        ->and($r->json('data.2.reason'))->toContain('another name')
        ->and(SocialAccount::query()->where('platform', Platform::UnipileLinkedIn)->count())->toBe(0)
        ->and(data_get($this->nelbin->fresh()->meta, 'replaced_by'))->toBeNull();
});

it('rolls back: moved posts that have not gone out return, the mark is lifted, nothing is deleted', function () {
    $post = nelbinPost($this);
    liRoutes($this, [['channel' => $this->nelbin->id, 'unipile_account_id' => 'acc_nelbin']], false)->assertOk();
    $new = SocialAccount::query()->where('platform', Platform::UnipileLinkedIn)->sole();

    $r = liRoutes($this, [['channel' => $this->nelbin->id, 'unipile_account_id' => null]], false)->assertOk();

    expect($r->json('data.0.result'))->toBe('cleared')
        ->and($r->json('data.0.posts_moved_back'))->toBe(1)
        ->and($post->fresh()->social_account_id)->toBe($this->nelbin->id)
        ->and($post->fresh()->platform)->toBe(Platform::LinkedIn)
        ->and($post->fresh()->content_type)->toBe(ContentType::LinkedInPost)
        ->and(data_get($this->nelbin->fresh()->meta, 'replaced_by'))->toBeNull()
        ->and(data_get($new->fresh()->meta, 'standby'))->toBeTrue();

    $ids = collect($this->withHeaders(['Authorization' => 'Bearer crm-key', 'X-Tantra-Client' => 'crm-content'])
        ->postJson('/api/tantra/engagement/publish/channels', ['workspace' => 'ws_team'])->json('data'))->pluck('id')->all();
    expect($ids)->toContain($this->nelbin->id)->not->toContain($new->id);

    // Routing again reuses the set aside channel.
    liRoutes($this, [['channel' => $this->nelbin->id, 'unipile_account_id' => 'acc_nelbin']], false)->assertOk();
    expect(SocialAccount::query()->where('platform', Platform::UnipileLinkedIn)->count())->toBe(1)
        ->and(data_get($new->fresh()->meta, 'standby'))->toBeNull()
        ->and($post->fresh()->social_account_id)->toBe($new->id);
});

it('publishing to the old channel id goes to the new channel', function () {
    liRoutes($this, [['channel' => $this->nelbin->id, 'unipile_account_id' => 'acc_nelbin']], false)->assertOk();
    $new = SocialAccount::query()->where('platform', Platform::UnipileLinkedIn)->sole();
    \Illuminate\Support\Facades\Bus::fake([\App\Jobs\PublishPost::class]);
    \Illuminate\Support\Facades\Notification::fake();
    workspaceMember($this->ws, 'member', ['email' => 'dana@example.test']);

    $this->withHeaders(['Authorization' => 'Bearer crm-key', 'X-Tantra-Client' => 'crm-content'])->postJson('/api/tantra/engagement/publish', [
        'workspace' => 'ws_team', 'actor_email' => 'dana@example.test', 'channels' => [$this->nelbin->id], 'content' => 'Hello',
        'mode' => 'schedule', 'scheduled_at' => now()->addDays(2)->utc()->toIso8601String(),
    ])->assertSuccessful();

    expect(Post::query()->where('content', 'Hello')->sole()->social_account_id)->toBe($new->id);
});

it('refuses a channel that is not a LinkedIn profile of the team', function () {
    $x = SocialAccount::factory()->create(['workspace_id' => $this->ws->id, 'platform' => Platform::X, 'display_name' => 'Nelbin Joseph']);
    $r = liRoutes($this, [['channel' => $x->id, 'unipile_account_id' => 'acc_nelbin']], false)->assertOk();
    expect($r->json('data.0.result'))->toBe('refused');
});

it('the duplicate guard still sees what the old channel published', function () {
    nelbinPost($this, ['status' => PostStatus::Published, 'publish_status' => \App\Enums\Post\PublishStatus::Published, 'published_at' => now()->subDay(), 'platform_post_id' => 'urn:1', 'content' => 'Give your funnel one line of maths today']);
    liRoutes($this, [['channel' => $this->nelbin->id, 'unipile_account_id' => 'acc_nelbin']], false)->assertOk();
    $new = SocialAccount::query()->where('platform', Platform::UnipileLinkedIn)->sole();
    config(['tantra.unipile.key' => '']); // no profile read: only the Engine's own posts are checked
    $again = Post::factory()->create(['workspace_id' => $this->ws->id, 'social_account_id' => $new->id, 'platform' => Platform::UnipileLinkedIn, 'content_type' => ContentType::UnipileLinkedInPost,
        'status' => PostStatus::Scheduled, 'scheduled_at' => now()->addHour(), 'content' => 'Give your funnel one line of maths today']);

    expect(app(\App\Tantra\LinkedIn\DuplicatePostGuard::class)->duplicateOf($again->load('socialAccount')))->not->toBeNull();
});

it('rollback also brings back posts made on the new channel, and the guard still sees the new channel afterwards', function () {
    liRoutes($this, [['channel' => $this->nelbin->id, 'unipile_account_id' => 'acc_nelbin']], false)->assertOk();
    $new = SocialAccount::query()->where('platform', Platform::UnipileLinkedIn)->sole();
    $made = Post::factory()->create(['workspace_id' => $this->ws->id, 'social_account_id' => $new->id, 'platform' => Platform::UnipileLinkedIn, 'content_type' => ContentType::UnipileLinkedInPost,
        'status' => PostStatus::Scheduled, 'scheduled_at' => now()->addDay(), 'content' => 'Made after routing']);
    Post::factory()->create(['workspace_id' => $this->ws->id, 'social_account_id' => $new->id, 'platform' => Platform::UnipileLinkedIn, 'content_type' => ContentType::UnipileLinkedInPost,
        'status' => PostStatus::Published, 'publish_status' => \App\Enums\Post\PublishStatus::Published, 'published_at' => now()->subHour(), 'platform_post_id' => 'u1', 'content' => 'Sent through the Sending account last week']);
    liRoutes($this, [['channel' => $this->nelbin->id, 'unipile_account_id' => null]], false)->assertOk();

    expect($made->fresh()->social_account_id)->toBe($this->nelbin->id);
    config(['tantra.unipile.key' => '']);
    $again = nelbinPost($this, ['content' => 'Sent through the Sending account last week']);
    expect(app(\App\Tantra\LinkedIn\DuplicatePostGuard::class)->duplicateOf($again->load('socialAccount')))->not->toBeNull();
});

it('a new Sending session id moves the person on, and the earlier channel is set aside', function () {
    nelbinPost($this);
    liRoutes($this, [['channel' => $this->nelbin->id, 'unipile_account_id' => 'acc_nelbin']], false)->assertOk();
    $first = SocialAccount::query()->where('platform', Platform::UnipileLinkedIn)->sole();
    $r = liRoutes($this, [['channel' => $this->nelbin->id, 'unipile_account_id' => 'acc_nelbin2']], false)->assertOk();
    $second = SocialAccount::query()->where('platform_user_id', 'acc_nelbin2')->sole();

    expect($r->json('data.0.posts_moved'))->toBe(1)
        ->and(Post::query()->where('content', 'Six reminder timings')->sole()->social_account_id)->toBe($second->id)
        ->and(data_get($first->fresh()->meta, 'standby'))->toBeTrue()
        ->and(data_get($this->nelbin->fresh()->meta, 'replaced_by'))->toBe($second->id);
});
