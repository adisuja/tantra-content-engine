<?php

declare(strict_types=1);

use App\Enums\Post\Status as PostStatus;
use App\Enums\SocialAccount\Platform;
use App\Enums\SocialAccount\Status;
use App\Models\AnalyticsPublication;
use App\Models\AnalyticsPublicationDailySnapshot;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use App\Tantra\Boost\MemberProfile;
use App\Tantra\Engagement\EngagementChannels;
use App\Tantra\Provision\TantraWorkspaceLink;
use App\Tantra\Review\Models\WorkspaceSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

// tantra: the Tantra app's Content > Insights and Content > Settings, read only, server to server (docs/crm/engine-patches/p4-c07b).

beforeEach(function () {
    Cache::flush();
    $this->owner = User::factory()->create(['name' => 'Adi Murali', 'email' => 'adi@example.test']);
    $this->team = Workspace::factory()->create(['account_id' => $this->owner->account_id, 'user_id' => $this->owner->id, 'name' => 'Tantra']);
    $this->second = Workspace::factory()->create(['account_id' => $this->owner->account_id, 'user_id' => $this->owner->id, 'name' => 'Aquila']);
    $this->asker = workspaceMember($this->team, 'approval', ['email' => 'ann@example.test', 'name' => 'Ann Asker']);
    $this->direct = workspaceMember($this->team, 'member', ['email' => 'dana@example.test', 'name' => 'Dana Direct']);
    $stranger = User::factory()->create(['email' => 'stan@example.test', 'name' => 'Stan Stranger']);
    $this->other = Workspace::factory()->create(['account_id' => $stranger->account_id, 'user_id' => $stranger->id, 'name' => 'Not ours']);
    $this->linkedin = SocialAccount::factory()->create(['workspace_id' => $this->team->id, 'platform' => Platform::LinkedIn, 'status' => Status::Connected]);
    $this->x = SocialAccount::factory()->create(['workspace_id' => $this->team->id, 'platform' => Platform::X, 'status' => Status::Connected]);
    $this->theirs = SocialAccount::factory()->create(['workspace_id' => $this->other->id, 'platform' => Platform::LinkedIn, 'status' => Status::Connected]);

    config([
        'tantra.engagement_channels.key' => 'crm-key',
        'tantra.engagement_channels.workspaces' => "ws_team={$this->team->id}|{$this->second->id},ws_other={$this->other->id}",
    ]);
});

function crmIns(object $test, string $path, array $body, ?string $key = 'crm-key'): TestResponse
{
    return $test->withHeaders(array_filter(['Authorization' => $key === null ? null : "Bearer {$key}", 'X-Tantra-Client' => 'crm-content']))->postJson("/api/tantra/engagement/{$path}", $body);
}

/** A published post with one analytics reading; a null impressions count stays null. */
function crmInsPost(object $test, SocialAccount $account, array $over = [], array $metrics = ['impressions_count' => 1000, 'reactions_count' => 40, 'comments_count' => 5, 'shares_count' => 5]): Post
{
    $post = Post::factory()->forAccount($account)->create(['status' => PostStatus::Published, 'content' => 'A post', 'published_at' => now()->subDays(2), 'platform_url' => 'https://example.test/p', ...$over]);
    $publication = AnalyticsPublication::factory()->create(['workspace_id' => $account->workspace_id, 'post_id' => $post->id, 'platform' => $account->platform, 'network' => $account->platform->network()]);
    AnalyticsPublicationDailySnapshot::factory()->create(['publication_id' => $publication->id, 'date' => today(), ...$metrics]);

    return $post;
}

it('answers 401 to a missing or wrong key on both', function () {
    crmIns($this, 'insights', ['workspace' => 'ws_team', 'days' => 30], null)->assertUnauthorized();
    crmIns($this, 'insights', ['workspace' => 'ws_team', 'days' => 30], 'nope')->assertUnauthorized();
    crmIns($this, 'settings', ['workspace' => 'ws_team', 'actor_email' => 'adi@example.test'], null)->assertUnauthorized();
    crmIns($this, 'settings', ['workspace' => 'ws_team', 'actor_email' => 'adi@example.test'], 'nope')->assertUnauthorized();
});

it('counts the numbers of the mapped team only', function () {
    crmInsPost($this, $this->linkedin);
    crmInsPost($this, $this->x, ['content' => 'On X'], ['impressions_count' => 500, 'engagement_count' => 20]);
    crmInsPost($this, $this->theirs, ['content' => 'Not ours'], ['impressions_count' => 99999, 'engagement_count' => 9999]);
    Post::factory()->forAccount($this->linkedin)->create(['status' => PostStatus::Scheduled, 'scheduled_at' => now()->subHours(3)]);
    Post::factory()->forAccount($this->linkedin)->create(['status' => PostStatus::Failed, 'content' => 'Broke']);

    $r = crmIns($this, 'insights', ['workspace' => 'ws_team', 'days' => 30])->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    expect($r->json('data.totals'))->toBe(['posts' => 4, 'published' => 2, 'native' => 0, 'scheduled' => 1, 'failed' => 1, 'removed' => 0, 'impressions' => 1500, 'engagements' => 70])
        ->and(collect($r->json('data.by_network'))->pluck('platform')->sort()->values()->all())->toBe(['linkedin', 'x'])
        ->and(collect($r->json('data.top'))->pluck('content')->all())->toBe(['A post', 'On X'])
        ->and($r->json('data.updated_at'))->not->toBeNull();
    expect(collect(crmIns($this, 'insights', ['workspace' => 'ws_other', 'days' => 30])->json('data.top'))->pluck('content')->all())->toBe(['Not ours']);
});

it('honours days and leaves a post outside the window out', function () {
    crmInsPost($this, $this->linkedin, ['content' => 'Recent', 'published_at' => now()->subDays(3)]);
    crmInsPost($this, $this->linkedin, ['content' => 'Last month', 'published_at' => now()->subDays(20)]);
    crmInsPost($this, $this->linkedin, ['content' => 'Old', 'published_at' => now()->subDays(60)]);

    expect(crmIns($this, 'insights', ['workspace' => 'ws_team', 'days' => 7])->json('data.totals.published'))->toBe(1)
        ->and(crmIns($this, 'insights', ['workspace' => 'ws_team', 'days' => 30])->json('data.totals.published'))->toBe(2)
        ->and(crmIns($this, 'insights', ['workspace' => 'ws_team', 'days' => 90])->json('data.totals.published'))->toBe(3);
});

it('keeps null impressions null, never 0', function () {
    crmInsPost($this, $this->x, [], ['impressions_count' => null, 'engagement_count' => 12]);

    $r = crmIns($this, 'insights', ['workspace' => 'ws_team', 'days' => 30])->assertOk();
    expect($r->json('data.totals.impressions'))->toBeNull()
        ->and($r->json('data.totals.engagements'))->toBe(12)
        ->and($r->json('data.by_network.0.impressions'))->toBeNull()
        ->and($r->json('data.top.0.impressions'))->toBeNull();
});

it('caps top at 10, best engagements first then impressions, and only https links', function () {
    foreach (range(1, 12) as $n) {
        crmInsPost($this, $this->linkedin, ['content' => "Post {$n}"], ['impressions_count' => 100 * $n, 'engagement_count' => $n]);
    }
    crmInsPost($this, $this->linkedin, ['content' => 'Tie, more impressions', 'platform_url' => 'http://insecure.test/p'], ['impressions_count' => 5000, 'engagement_count' => 12]);

    $top = crmIns($this, 'insights', ['workspace' => 'ws_team', 'days' => 30])->assertOk()->json('data.top');
    expect($top)->toHaveCount(10)
        ->and($top[0]['content'])->toBe('Tie, more impressions')
        ->and($top[0]['platform_url'])->toBeNull()
        ->and($top[1]['content'])->toBe('Post 12')
        ->and(collect($top)->pluck('engagements')->all())->toBe([12, 12, 11, 10, 9, 8, 7, 6, 5, 4])
        ->and($top[1]['platform_url'])->toBe('https://example.test/p');
});

it('leaves a post the network took down out of the posts and counts it as removed', function () {
    crmInsPost($this, $this->linkedin, ['content' => 'Live']);
    $gone = crmInsPost($this, $this->x, ['content' => 'Publishing check'], ['impressions_count' => null, 'engagement_count' => null]);
    AnalyticsPublication::query()->where('post_id', $gone->id)->update(['availability' => 'deleted']);

    $r = crmIns($this, 'insights', ['workspace' => 'ws_team', 'days' => 30])->assertOk();
    expect($r->json('data.totals.published'))->toBe(1)
        ->and($r->json('data.totals.removed'))->toBe(1)
        ->and(collect($r->json('data.by_network'))->pluck('platform')->all())->toBe(['linkedin'])
        ->and(collect($r->json('data.top'))->pluck('content')->all())->toBe(['Live'])
        ->and(collect($r->json('data.by_profile'))->firstWhere('platform', 'x')['posts'])->toBe(0);
});

it('says why a profile\'s numbers cannot be read when its last read failed for good', function () {
    DB::table('analytics_sync_states')->insert([
        'id' => (string) Str::uuid(), 'social_account_id' => $this->x->id, 'workspace_id' => $this->team->id, 'network' => 'x',
        'identity_key' => 'x-test', 'collector' => 'publication_backfill', 'status' => 'failed', 'last_error_category' => 'plan_required', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $profiles = collect(crmIns($this, 'insights', ['workspace' => 'ws_team', 'days' => 30])->assertOk()->json('data.by_profile'));
    expect($profiles->firstWhere('platform', 'x')['blocked'])->toBe('plan_required')
        ->and($profiles->firstWhere('platform', 'linkedin')['blocked'])->toBeNull();
});

/** A post made on LinkedIn itself, as the Engine discovered it, with one daily reading. */
function crmInsNative(SocialAccount $account, string $remote, string $text, array $metrics = ['impressions_count' => 200, 'engagement_count' => 9], array $over = []): AnalyticsPublication
{
    $publication = AnalyticsPublication::factory()->create(['workspace_id' => $account->workspace_id, 'social_account_id' => $account->id, 'post_id' => null,
        'platform' => $account->platform, 'network' => $account->platform->network(), 'remote_id' => $remote, 'excerpt' => $text,
        'permalink' => "https://www.linkedin.com/feed/update/{$remote}", 'provider_published_at' => now()->subDays(4), 'availability' => 'available', ...$over]);
    AnalyticsPublicationDailySnapshot::factory()->create(['publication_id' => $publication->id, 'date' => today(), ...$metrics]);

    return $publication;
}

it('counts LinkedIn posts made on LinkedIn itself, with their numbers, per profile', function () {
    crmInsPost($this, $this->linkedin, ['content' => 'Through the Engine']);
    crmInsNative($this->linkedin, 'urn:li:share:1', 'Typed on LinkedIn');
    $page = SocialAccount::factory()->create(['workspace_id' => $this->second->id, 'platform' => Platform::ZernioLinkedInPage, 'status' => Status::Connected, 'display_name' => 'Tantra']);
    crmInsNative($page, 'urn:li:share:2', 'Company page post', ['impressions_count' => 50, 'engagement_count' => 3]);
    crmInsNative($this->linkedin, 'urn:li:share:3', 'Too old', over: ['provider_published_at' => now()->subDays(40)]);
    crmInsNative($this->linkedin, 'urn:li:share:4', 'Taken down', over: ['availability' => 'deleted']);
    crmInsNative($this->theirs, 'urn:li:share:5', 'Not ours');

    $r = crmIns($this, 'insights', ['workspace' => 'ws_team', 'days' => 30])->assertOk();
    expect($r->json('data.totals.published'))->toBe(3)
        ->and($r->json('data.totals.native'))->toBe(2)
        ->and($r->json('data.totals.impressions'))->toBe(1250)
        ->and(collect($r->json('data.top'))->pluck('content')->sort()->values()->all())->toBe(['Company page post', 'Through the Engine', 'Typed on LinkedIn'])
        ->and(collect($r->json('data.top'))->firstWhere('content', 'Typed on LinkedIn')['origin'])->toBe('native');
    $profiles = collect($r->json('data.by_profile'));
    expect($profiles->firstWhere('platform', 'linkedin')['posts'])->toBe(2)
        ->and($profiles->firstWhere('platform', 'linkedin')['native_posts'])->toBe(1)
        ->and($profiles->firstWhere('platform', 'zernio-linkedin-page')['posts'])->toBe(1);
});

it('never counts a LinkedIn post twice: once published by the Engine, or copied under a teammate read through the owner', function () {
    WorkspaceSettings::query()->create(['workspace_id' => $this->team->id, 'review_owner_user_id' => $this->owner->id]);
    MemberProfile::query()->create(['user_id' => $this->owner->id, 'unipile_account_id' => 'acc_adi', 'linkedin_name' => 'Adi Murali', 'unipile_status' => 'connected']);
    $this->linkedin->update(['display_name' => 'Adi Murali']);
    $mate = SocialAccount::factory()->create(['workspace_id' => $this->team->id, 'platform' => Platform::LinkedIn, 'status' => Status::Connected, 'display_name' => 'Scott Mate']);
    $post = crmInsPost($this, $this->linkedin, ['content' => 'Engine post']);
    AnalyticsPublication::query()->where('post_id', $post->id)->update(['remote_id' => 'urn:li:share:10', 'social_account_id' => $this->linkedin->id]);
    crmInsNative($mate, 'urn:li:share:10', 'Engine post copy');
    crmInsNative($mate, 'urn:li:share:11', 'Owner native, copied', over: ['first_seen_at' => now()->subDays(3)]);
    crmInsNative($this->linkedin, 'urn:li:share:11', 'Owner native', over: ['first_seen_at' => now()->subDay()]);

    $r = crmIns($this, 'insights', ['workspace' => 'ws_team', 'days' => 30])->assertOk();
    expect($r->json('data.totals.published'))->toBe(2)
        ->and($r->json('data.totals.native'))->toBe(1)
        ->and(collect($r->json('data.top'))->pluck('content')->sort()->values()->all())->toBe(['Engine post', 'Owner native']);
    expect(collect($r->json('data.by_profile'))->firstWhere('display_name', 'Scott Mate')['posts'])->toBe(0);
});

it('leaves out a copy of a post stored under another id: the Engine post\'s URN against the activity id Unipile lists', function () {
    $mate = SocialAccount::factory()->create(['workspace_id' => $this->team->id, 'platform' => Platform::LinkedIn, 'status' => Status::Connected, 'display_name' => 'Nelbin Mate']);
    crmInsPost($this, $this->linkedin, ['content' => "One AI now writes to every buyer on four channels.\nEmail and more.", 'published_at' => now()->subDays(2)]);
    crmInsNative($mate, 'WyJhY3Rpdml0eTo3NTMz', 'One AI now writes to every buyer on four channels. Email and more.', over: ['provider_published_at' => now()->subDays(2)->addSeconds(40)]);
    crmInsNative($mate, 'WyJhY3Rpdml0eTo3NTM0', 'A different post of the same day', over: ['provider_published_at' => now()->subDays(2)]);

    $r = crmIns($this, 'insights', ['workspace' => 'ws_team', 'days' => 30])->assertOk();
    expect($r->json('data.totals.published'))->toBe(2)->and($r->json('data.totals.native'))->toBe(1);
});

it('reports every workspace the env map gives the team, even when provisioning linked one', function () {
    TantraWorkspaceLink::query()->create(['tantra_workspace_id' => 'ws_team', 'workspace_id' => $this->team->id, 'name' => 'Tantra']);
    $nayana = SocialAccount::factory()->create(['workspace_id' => $this->second->id, 'platform' => Platform::UnipileLinkedIn, 'status' => Status::Connected, 'platform_user_id' => 'acc_n']);
    crmInsNative($nayana, 'urn:li:share:20', 'Teammate post');

    expect(EngagementChannels::engineWorkspaces('ws_team'))->toBe([$this->team->id])
        ->and(crmIns($this, 'insights', ['workspace' => 'ws_team', 'days' => 30])->json('data.totals.native'))->toBe(1);
});

/** A teammate's Unipile LinkedIn channel in the second workspace, matched to a team profile with this handle. */
function crmInsMate(object $test, string $name, string $account, ?string $handle): SocialAccount
{
    $user = User::factory()->create(['account_id' => $test->owner->account_id]);
    MemberProfile::query()->create(['user_id' => $user->id, 'unipile_account_id' => $account, 'linkedin_name' => $name, 'linkedin_public_identifier' => $handle, 'unipile_status' => 'connected']);

    return SocialAccount::factory()->create(['workspace_id' => $test->second->id, 'platform' => Platform::UnipileLinkedIn, 'status' => Status::Connected, 'platform_user_id' => $account, 'display_name' => $name]);
}

it('counts only the team roster\'s profiles when the CRM sends it: someone outside the team account is left out everywhere', function () {
    TantraWorkspaceLink::query()->create(['tantra_workspace_id' => 'ws_team', 'workspace_id' => $this->team->id, 'name' => 'Tantra']);
    $bhaskar = crmInsMate($this, 'Bhaskar Dev', 'acc_b', 'bhaskar-dev');
    $abhay = crmInsMate($this, 'Abhay Rajesh', 'acc_a', 'abhay-rajesh');
    crmInsNative($bhaskar, 'urn:li:share:30', 'Bhaskar post', over: ['permalink' => 'https://www.linkedin.com/posts/bhaskar-dev_bhaskar-post-activity-30']);
    crmInsNative($abhay, 'urn:li:share:31', 'Abhay post', over: ['permalink' => 'https://www.linkedin.com/posts/abhay-rajesh_abhay-post-activity-31']);
    crmInsPost($this, $abhay, ['content' => 'Abhay through the Engine']);
    crmInsNative($this->linkedin, 'urn:li:share:32', 'Home workspace post');

    $all = crmIns($this, 'insights', ['workspace' => 'ws_team', 'days' => 30])->assertOk();
    expect($all->json('data.totals.published'))->toBe(4);

    $r = crmIns($this, 'insights', ['workspace' => 'ws_team', 'days' => 30, 'team' => ['Bhaskar-Dev', 'nayana-b-sen']])->assertOk();
    $names = collect($r->json('data.by_profile'))->pluck('display_name');
    expect($r->json('data.totals.published'))->toBe(2)
        ->and($r->json('data.totals.native'))->toBe(2)
        ->and($names)->toContain('Bhaskar Dev')->not->toContain('Abhay Rajesh')
        ->and(collect($r->json('data.top'))->pluck('content')->sort()->values()->all())->toBe(['Bhaskar post', 'Home workspace post']);
});

it('counts only posts the channel\'s own person wrote: a co-authored or tagged post by someone else is left out', function () {
    $bhaskar = crmInsMate($this, 'Bhaskar Dev', 'acc_b', 'bhaskar-dev');
    $scott = SocialAccount::factory()->create(['workspace_id' => $this->team->id, 'platform' => Platform::LinkedIn, 'status' => Status::Connected, 'display_name' => 'scott mcarthur']);
    crmInsNative($bhaskar, 'act-1', 'His own', over: ['permalink' => 'https://www.linkedin.com/posts/bhaskar-dev_his-own-activity-1']);
    crmInsNative($bhaskar, 'act-2', 'A client wrote this', over: ['permalink' => 'https://www.linkedin.com/posts/greejo-john-4b2b2724_client-activity-2']);
    crmInsNative($bhaskar, 'act-3', 'Stored author wins', over: ['permalink' => 'https://www.linkedin.com/posts/bhaskar-dev_x-activity-3', 'provider_metadata' => ['author' => 'someone-else']]);
    crmInsNative($scott, 'act-4', 'Bhaskar post in scott list', over: ['permalink' => 'https://www.linkedin.com/posts/bhaskar-dev_y-activity-4']);

    $r = crmIns($this, 'insights', ['workspace' => 'ws_team', 'days' => 30])->assertOk();
    $profiles = collect($r->json('data.by_profile'));
    expect($r->json('data.totals.native'))->toBe(1)
        ->and($profiles->firstWhere('display_name', 'Bhaskar Dev')['posts'])->toBe(1)
        ->and($profiles->firstWhere('display_name', 'scott mcarthur')['posts'])->toBe(0);
});

it('removes stored copies of other people\'s LinkedIn posts once, keeping each person\'s own', function () {
    $bhaskar = crmInsMate($this, 'Bhaskar Dev', 'acc_b', 'bhaskar-dev');
    $scott = SocialAccount::factory()->create(['workspace_id' => $this->team->id, 'platform' => Platform::LinkedIn, 'status' => Status::Connected, 'display_name' => 'scott mcarthur']);
    $own = crmInsNative($bhaskar, 'act-1', 'His own', over: ['permalink' => 'https://www.linkedin.com/posts/bhaskar-dev_his-own-activity-1']);
    $client = crmInsNative($bhaskar, 'act-2', 'A client wrote this', over: ['permalink' => 'https://www.linkedin.com/posts/greejo-john_client-activity-2']);
    $copy = crmInsNative($scott, 'act-3', 'Bhaskar post in scott list', over: ['permalink' => 'https://www.linkedin.com/posts/bhaskar-dev_y-activity-3']);
    $unknown = crmInsNative($scott, 'act-4', 'No handle in the link');

    (require base_path('database/migrations/tantra/2026_12_06_100000_tantra_drop_other_authors_linkedin_publications.php'))->up();

    expect(AnalyticsPublication::query()->whereKey([$own->id, $unknown->id])->count())->toBe(2)
        ->and(AnalyticsPublication::query()->whereKey([$client->id, $copy->id])->count())->toBe(0);
});

it('counts a post once when one person has two channels (an old and a new connection) listing it', function () {
    $old = SocialAccount::factory()->create(['workspace_id' => $this->second->id, 'platform' => Platform::UnipileLinkedIn, 'status' => Status::Disconnected, 'platform_user_id' => 'acc_t_old', 'display_name' => 'Timmy Joy']);
    $new = SocialAccount::factory()->create(['workspace_id' => $this->second->id, 'platform' => Platform::UnipileLinkedIn, 'status' => Status::Connected, 'platform_user_id' => 'acc_t_new', 'display_name' => 'Timmy Joy']);
    crmInsNative($old, 'act-old-1', 'Same post on both', over: ['first_seen_at' => now()->subDays(3)]);
    crmInsNative($new, 'act-new-1', 'Same post on both', over: ['first_seen_at' => now()->subDay()]);
    crmInsNative($new, 'act-new-2', 'Only on the new one');

    expect(crmIns($this, 'insights', ['workspace' => 'ws_team', 'days' => 30])->assertOk()->json('data.totals.native'))->toBe(2);
});

it('reads a person through their live connection: their new channel\'s own posts count, the dead old one\'s do not', function () {
    $old = crmInsMate($this, 'Timmy Joy', 'acc_t_old', 'timmy-joy');
    $old->update(['status' => Status::Disconnected]);
    $new = SocialAccount::factory()->create(['workspace_id' => $this->second->id, 'platform' => Platform::UnipileLinkedIn, 'status' => Status::Connected, 'platform_user_id' => 'acc_t_new', 'display_name' => 'Timmy Joy']);
    crmInsNative($old, 'act-o1', 'Old only, cannot be checked', over: ['permalink' => 'https://www.linkedin.com/posts/timmy-joy_old-activity-1']);
    crmInsNative($new, 'act-n1', 'His own on the new one', over: ['permalink' => 'https://www.linkedin.com/posts/timmy-joy_new-activity-2']);
    crmInsNative($new, 'act-n2', 'Second own', over: ['permalink' => 'https://www.linkedin.com/posts/timmy-joy_new2-activity-3']);

    TantraWorkspaceLink::query()->create(['tantra_workspace_id' => 'ws_team', 'workspace_id' => $this->team->id, 'name' => 'Tantra']);
    $r = crmIns($this, 'insights', ['workspace' => 'ws_team', 'days' => 30, 'team' => ['timmy-joy']])->assertOk();
    expect($r->json('data.totals.native'))->toBe(2)
        ->and(collect($r->json('data.top'))->pluck('content')->sort()->values()->all())->toBe(['His own on the new one', 'Second own'])
        ->and(collect($r->json('data.by_profile'))->where('display_name', 'Timmy Joy')->pluck('posts')->sort()->values()->all())->toBe([0, 2]);
});

it('does not show a LinkedIn channel as connected when its numbers cannot be read, though it can still publish', function () {
    DB::table('analytics_sync_states')->insert([
        'id' => (string) Str::uuid(), 'social_account_id' => $this->linkedin->id, 'workspace_id' => $this->team->id, 'network' => 'linkedin',
        'identity_key' => 'li-test', 'collector' => 'publication_backfill', 'status' => 'failed', 'last_error_category' => 'permission', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $li = collect(crmIns($this, 'insights', ['workspace' => 'ws_team', 'days' => 30])->assertOk()->json('data.by_profile'))->firstWhere('platform', 'linkedin');
    expect($li['connected'])->toBeFalse()->and($li['can_publish'])->toBeTrue()->and($li['blocked'])->toBe('permission');
});

it('refuses a days value that is not 7, 30 or 90', function () {
    crmIns($this, 'insights', ['workspace' => 'ws_team', 'days' => 5])->assertStatus(422);
    crmIns($this, 'insights', ['workspace' => 'ws_team'])->assertStatus(422);
});

it('gives an unmapped team the empty answer', function () {
    crmInsPost($this, $this->linkedin);

    $r = crmIns($this, 'insights', ['workspace' => 'ws_unknown', 'days' => 30])->assertOk();
    expect($r->json('data.by_network'))->toBe([])->and($r->json('data.top'))->toBe([])->and($r->json('data.updated_at'))->toBeNull()
        ->and(collect($r->json('data.totals'))->filter(fn ($v) => $v !== null))->toBeEmpty();
});

it('puts no token, meta or workspace id in the insights JSON', function () {
    crmInsPost($this, $this->linkedin);

    $body = crmIns($this, 'insights', ['workspace' => 'ws_team', 'days' => 30])->assertOk()->getContent();
    expect($body)->not->toContain($this->team->id)->not->toContain('access_token')->not->toContain('refresh_token')->not->toContain('meta')->not->toContain('workspace_id')->not->toContain('social_account');
});

it('lists the workspaces of the mapped team only, with members by name and role and nothing else', function () {
    $r = crmIns($this, 'settings', ['workspace' => 'ws_team', 'actor_email' => 'adi@example.test'])->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    $rows = collect($r->json('data.workspaces'));
    expect($rows->pluck('name')->all())->toBe(['Aquila', 'Tantra'])
        ->and($rows->firstWhere('name', 'Tantra')['channels_count'])->toBe(2)
        ->and($rows->firstWhere('name', 'Tantra'))->toHaveKeys(['id', 'name', 'timezone', 'channels_count', 'approval_required', 'members']);
    $members = collect($rows->firstWhere('name', 'Tantra')['members']);
    expect($members->pluck('name')->all())->toContain('Adi Murali', 'Ann Asker', 'Dana Direct')->not->toContain('Stan Stranger')
        ->and($members->every(fn (array $m): bool => array_keys($m) === ['name', 'role']))->toBeTrue()
        ->and($members->firstWhere('name', 'Adi Murali')['role'])->toBe('owner');
    expect($r->getContent())->not->toContain('@example.test')->not->toContain('access_token');
});

it('says approval is required for an approval person and not for an owner', function () {
    $ann = crmIns($this, 'settings', ['workspace' => 'ws_team', 'actor_email' => 'ann@example.test'])->assertOk();
    expect($ann->json('data.you.needs_approval'))->toBeTrue()
        ->and(collect($ann->json('data.workspaces'))->firstWhere('name', 'Tantra')['approval_required'])->toBeTrue();
    $adi = crmIns($this, 'settings', ['workspace' => 'ws_team', 'actor_email' => 'adi@example.test'])->assertOk();
    expect($adi->json('data.you'))->toBe(['role' => 'owner', 'needs_approval' => false])
        ->and(collect($adi->json('data.workspaces'))->pluck('approval_required')->all())->each->toBeFalse();
});

it('answers 403 unknown_person to an email of another Engine account (M1: never moved)', function () {
    User::factory()->create(['email' => 'nobody@example.test']);
    crmIns($this, 'settings', ['workspace' => 'ws_team', 'actor_email' => 'nobody@example.test'])->assertForbidden()->assertJsonPath('error', 'unknown_person');
    crmIns($this, 'settings', ['workspace' => 'ws_team', 'actor_email' => 'stan@example.test'])->assertForbidden();
});

it('gives an unmapped team the empty settings answer', function () {
    crmIns($this, 'settings', ['workspace' => 'ws_unknown', 'actor_email' => 'adi@example.test'])->assertOk()->assertExactJson(['data' => ['workspaces' => [], 'you' => null]]);
});
