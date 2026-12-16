<?php

declare(strict_types=1);

use App\Enums\Post\PublishStatus;
use App\Enums\PostPlatform\ContentType;
use App\Enums\SocialAccount\Platform;
use App\Jobs\PublishToSocialPlatform;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Social\LinkedInPublisher;
use App\Tantra\LinkedIn\DuplicatePostGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

const DUP_TEXT = "Your offer just became a score out of 40.\n\nHere is the **maths** behind it, line by line, so you can run it on your own funnel today.";

const DUP_SHARE_URL = 'https://www.linkedin.com/feed/update/urn:li:activity:7406000000000000001';

beforeEach(function () {
    Mail::fake();
    Http::preventStrayRequests();
    config(['tantra.unipile.dsn' => 'https://unipile.test/v2', 'tantra.unipile.key' => 'k']);

    $this->user = User::factory()->create();
    $this->workspace = Workspace::factory()->create(['user_id' => $this->user->id, 'name' => 'Bhaskar']);
    $this->workspace->members()->attach($this->user->id, membershipPivot('admin'));
    $this->channel = SocialAccount::factory()->create([
        'workspace_id' => $this->workspace->id,
        'platform' => Platform::UnipileLinkedIn,
        'platform_user_id' => 'acc_bhaskar',
        'display_name' => 'Bhaskar Dev',
        'access_token' => 'unipile-managed',
    ]);
    $this->post = Post::factory()->forAccount($this->channel, ContentType::UnipileLinkedInPost)->scheduled()->create([
        'user_id' => $this->user->id,
        'content' => DUP_TEXT,
    ]);
});

function fakeProfilePosts(mixed $answer): void
{
    Http::fake([
        'unipile.test/v2/acc_bhaskar/users/me/posts*' => $answer,
        'unipile.test/v2/acc_bhaskar/posts' => Http::response(['id' => '7499', 'share_url' => 'https://www.linkedin.com/feed/update/urn:li:activity:7499'], 201),
    ]);
}

function profileItem(string $text, array $extra = []): array
{
    return ['id' => 'p1', 'text' => $text, 'share_url' => DUP_SHARE_URL, 'created_at' => now()->subDay()->toIso8601ZuluString(), 'is_repost' => false, ...$extra];
}

function createPostSent(): bool
{
    return Http::recorded(fn (Request $r): bool => $r->method() === 'POST' && $r->url() === 'https://unipile.test/v2/acc_bhaskar/posts')->isNotEmpty();
}

it('does not publish text that is already on the LinkedIn profile, and says where', function () {
    // The live copy differs in case, punctuation, Unicode bold and spacing only.
    fakeProfilePosts(Http::response(['items' => [
        profileItem('Something else entirely, posted last week on the same profile.'),
        profileItem("YOUR offer just became a score out of 40!!\nHere is the 𝗺𝗮𝘁𝗵𝘀 behind it, line by line, so you can run it on your own funnel today."),
    ]]));

    (new PublishToSocialPlatform($this->post))->handle();

    $post = $this->post->fresh();
    expect($post->publish_status)->toBe(PublishStatus::Failed)
        ->and($post->error_message)->toBe("This text is already on Bhaskar Dev's LinkedIn (".DUP_SHARE_URL.'), so it was not published again.')
        ->and($post->error_message)->not->toContain('—')->not->toContain('–')
        ->and($post->error_context['reason'])->toBe('duplicate_text')
        ->and($post->error_context['duplicate_url'])->toBe(DUP_SHARE_URL)
        ->and(createPostSent())->toBeFalse();
    Http::assertSent(fn (Request $r): bool => str_starts_with($r->url(), 'https://unipile.test/v2/acc_bhaskar/users/me/posts?limit=20'));
});

it('publishes when nothing on the profile matches (reposts and posts older than 30 days do not count)', function () {
    fakeProfilePosts(Http::response(['items' => [
        profileItem('Give your funnel one line of maths, and watch what it says about your offer.'),
        profileItem(DUP_TEXT, ['is_repost' => true]),
        profileItem(DUP_TEXT, ['created_at' => now()->subDays(45)->toIso8601ZuluString()]),
        profileItem('Your offer'),
    ]]));

    (new PublishToSocialPlatform($this->post))->handle();

    expect($this->post->fresh()->publish_status)->toBe(PublishStatus::Published)
        ->and(createPostSent())->toBeTrue();
});

it('publishes as before when the profile lookup fails', function (Closure $answer) {
    fakeProfilePosts($answer());

    (new PublishToSocialPlatform($this->post))->handle();

    expect($this->post->fresh()->publish_status)->toBe(PublishStatus::Published)
        ->and(createPostSent())->toBeTrue();
})->with([
    'server error' => fn () => fn () => Http::response('upstream down', 503),
    'unknown shape' => fn () => fn () => Http::response(['unexpected' => true]),
    'network failure' => fn () => fn () => fn () => throw new ConnectionException('cURL error 28: timed out'),
]);

it('blocks text the Engine already published on the same LinkedIn identity in another workspace, even when Unipile is down', function () {
    fakeProfilePosts(fn () => throw new ConnectionException('cURL error 7: refused'));

    $other = Workspace::factory()->create(['user_id' => $this->user->id, 'name' => 'Tantra']);
    $twin = SocialAccount::factory()->create([
        'workspace_id' => $other->id,
        'platform' => Platform::UnipileLinkedIn,
        'platform_user_id' => 'acc_bhaskar',
        'display_name' => 'Bhaskar Dev',
        'access_token' => 'unipile-managed',
    ]);
    $earlier = Post::factory()->forAccount($twin, ContentType::UnipileLinkedInPost)->create(['user_id' => $this->user->id, 'content' => '<p>'.DUP_TEXT.'</p>']);
    $earlier->forceFill(['publish_status' => PublishStatus::Published, 'published_at' => now()->subHours(17), 'platform_url' => DUP_SHARE_URL])->save();

    (new PublishToSocialPlatform($this->post))->handle();

    $post = $this->post->fresh();
    expect($post->publish_status)->toBe(PublishStatus::Failed)
        ->and($post->error_message)->toBe("This text is already on Bhaskar Dev's LinkedIn (".DUP_SHARE_URL.'), so it was not published again.')
        ->and($post->error_context['duplicate_post_id'])->toBe((string) $earlier->id)
        ->and(createPostSent())->toBeFalse();
});

it('blocks an own-table duplicate on a native LinkedIn channel without calling the network', function () {
    config(['tantra.unipile.key' => null]);
    Http::fake();
    $publisher = Mockery::mock(LinkedInPublisher::class);
    $publisher->shouldNotReceive('publish');
    $this->app->instance(LinkedInPublisher::class, $publisher);

    $native = SocialAccount::factory()->linkedin()->create(['workspace_id' => $this->workspace->id, 'platform_user_id' => 'li-123', 'display_name' => 'Ben Basil Tomy']);
    Post::factory()->forAccount($native)->create(['user_id' => $this->user->id, 'content' => 'Give your funnel one line of maths.'])
        ->forceFill(['publish_status' => PublishStatus::Published, 'published_at' => now()->subDay()])->save();
    $post = Post::factory()->forAccount($native)->scheduled()->create(['user_id' => $this->user->id, 'content' => 'Give your funnel one line of maths.']);

    (new PublishToSocialPlatform($post))->handle();

    expect($post->fresh()->publish_status)->toBe(PublishStatus::Failed)
        ->and($post->fresh()->error_message)->toBe("This text is already on Ben Basil Tomy's LinkedIn, so it was not published again.");
    Http::assertNothingSent();
});

it('matches on the first 200 normalised characters, or a prefix of at least 40', function () {
    $long = str_repeat('word ', 60);

    expect(DuplicatePostGuard::same(DuplicatePostGuard::normalise($long.'one ending'), DuplicatePostGuard::normalise($long.'another ending')))->toBeTrue()
        ->and(DuplicatePostGuard::same(DuplicatePostGuard::normalise('Give your funnel one line of maths today'), DuplicatePostGuard::normalise('Give your funnel one line of maths today, and more after it')))->toBeTrue()
        ->and(DuplicatePostGuard::same(DuplicatePostGuard::normalise('Your offer'), DuplicatePostGuard::normalise('Your offer just became a score out of 40')))->toBeFalse()
        ->and(DuplicatePostGuard::same(DuplicatePostGuard::normalise('Three numbers every RevOps lead should know'), DuplicatePostGuard::normalise('Four numbers every RevOps lead should know')))->toBeFalse();
});
