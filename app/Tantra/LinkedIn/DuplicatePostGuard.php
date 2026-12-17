<?php

declare(strict_types=1);

namespace App\Tantra\LinkedIn;

use App\Enums\Post\PublishStatus;
use App\Enums\SocialAccount\Platform;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Tantra\Analytics\Collectors\UnipileLinkedInReader;
use App\Tantra\Unipile\UnipileClient;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Normalizer;
use Throwable;

/**
 * tantra: stops a LinkedIn post whose text is already on the same profile
 * (16 Dec 2026: the CRM posted Bhaskar's and Ben's text through Unipile, then
 * the Engine published its own approved copy of it on top).
 *
 * Two checks, both on the text only:
 *  1. our own posts table: a published post in any workspace on the same
 *     LinkedIn identity (platform_user_id) in the last 30 days. Always runs.
 *  2. the profile itself, read through Unipile (users/me/posts, 20 newest,
 *     30 days, reposts skipped), which also sees posts made outside the Engine.
 *     A lookup that fails or times out lets the post publish (fail open).
 */
class DuplicatePostGuard
{
    public const int WINDOW_DAYS = 30;

    public const int LOOKUP_LIMIT = 20;

    public const int LOOKUP_TIMEOUT_SECONDS = 5;

    public const int COMPARE_LENGTH = 200;

    public const int MIN_PREFIX_LENGTH = 40;

    /** Personal LinkedIn profiles, whose own posts Unipile lists. */
    private const array PROFILE_PLATFORMS = [Platform::LinkedIn, Platform::UnipileLinkedIn];

    /** Every LinkedIn platform the table check covers. */
    private const array LINKEDIN_PLATFORMS = [Platform::LinkedIn, Platform::UnipileLinkedIn, Platform::LinkedInPage, Platform::ZernioLinkedInPage];

    public function __construct(private readonly UnipileClient $unipile) {}

    /**
     * The duplicate the post would be, or null when it may publish.
     *
     * @return array{source: string, url: ?string, message: string, post_id?: string}|null
     */
    public function duplicateOf(Post $post): ?array
    {
        $account = $post->socialAccount;

        if ($account === null || ! in_array($post->platform, self::LINKEDIN_PLATFORMS, true) || ! self::checkable($post)) {
            return null;
        }

        $text = self::normalise((string) $post->content);
        if ($text === '') {
            return null;
        }

        $found = $this->inOwnPosts($post, $account, $text) ?? $this->onProfile($post, $account, $text);

        return $found === null ? null : [...$found, 'message' => self::message($account, $found['url'])];
    }

    /**
     * Lowercase, letters, digits and spaces only, single spaced, first 200 characters.
     * NFKC first, so LinkedIn's Unicode bold reads as plain letters.
     */
    public static function normalise(string $text): string
    {
        $text = html_entity_decode(preg_replace('/<[^>]*>/', ' ', $text) ?? $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        if (class_exists(Normalizer::class)) {
            $text = Normalizer::normalize($text, Normalizer::FORM_KC) ?: $text;
        }

        $text = mb_strtolower($text);
        $text = preg_replace('/[^\p{L}\p{N}\s]+/u', '', $text) ?? '';
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        return mb_substr($text, 0, self::COMPARE_LENGTH);
    }

    /** Equal, or the shorter (at least 40 characters) starts the other. Both already normalised. */
    public static function same(string $a, string $b): bool
    {
        if ($a === '' || $b === '') {
            return false;
        }

        if ($a === $b) {
            return true;
        }

        [$short, $long] = mb_strlen($a) <= mb_strlen($b) ? [$a, $b] : [$b, $a];

        return mb_strlen($short) >= self::MIN_PREFIX_LENGTH && str_starts_with($long, $short);
    }

    public static function message(SocialAccount $account, ?string $url): string
    {
        $name = trim((string) ($account->display_name ?: $account->username)) ?: 'this profile';
        $where = $url !== null && $url !== '' ? " ({$url})" : '';

        return "This text is already on {$name}'s LinkedIn{$where}, so it was not published again.";
    }

    /**
     * A post that already went out (or may have) is finishing its own publish,
     * so it would only find itself. A recurring post repeats its text on purpose.
     */
    private static function checkable(Post $post): bool
    {
        $meta = (array) $post->meta;

        return ! $post->isRecurring()
            && blank($post->platform_post_id)
            && blank($meta['unipile_post_id'] ?? null)
            && blank($meta['unipile_attempt_at'] ?? null);
    }

    /** @return array{source: string, url: ?string, post_id: string}|null */
    private function inOwnPosts(Post $post, SocialAccount $account, string $text): ?array
    {
        $identity = (string) $account->platform_user_id;

        $accountIds = $identity === ''
            ? [$account->id]
            : SocialAccount::query()
                ->where('platform_user_id', $identity)
                ->whereIn('platform', self::LINKEDIN_PLATFORMS)
                ->pluck('id')->push($account->id)
                // Part D2: a channel that took over a person's LinkedIn (SendingAccountRoute) also checks what the old one published.
                ->push(...array_filter([data_get($account->meta, 'replaces'), data_get($account->meta, 'replaced_by')]))
                ->merge(SocialAccount::query()->whereIn('platform', self::LINKEDIN_PLATFORMS)
                    ->where(fn ($q) => $q->where('meta->replaced_by', $account->id)->orWhere('meta->replaces', $account->id))->pluck('id'))
                ->unique()->values()->all();

        $match = Post::query()
            ->whereIn('social_account_id', $accountIds)
            ->where('publish_status', PublishStatus::Published)
            ->where('published_at', '>=', now()->subDays(self::WINDOW_DAYS))
            ->whereKeyNot($post->getKey())
            ->latest('published_at')
            ->get(['id', 'content', 'platform_url'])
            ->first(fn (Post $other): bool => self::same($text, self::normalise((string) $other->content)));

        return $match === null ? null : ['source' => 'engine', 'url' => $match->platform_url, 'post_id' => (string) $match->id];
    }

    /** @return array{source: string, url: ?string}|null */
    private function onProfile(Post $post, SocialAccount $account, string $text): ?array
    {
        $accountId = UnipileClient::configured() ? $this->unipileAccountFor($account) : null;

        if ($accountId === null) {
            return null;
        }

        try {
            $response = $this->unipile->ownPosts($accountId, self::LOOKUP_LIMIT, timeout: self::LOOKUP_TIMEOUT_SECONDS);

            if (! $response->successful()) {
                Log::warning('tantra: LinkedIn duplicate check skipped, Unipile answered '.$response->status(), ['post_id' => $post->id, 'account' => $accountId]);

                return null;
            }

            $items = $response->json('items') ?? $response->json('data');
            if (! is_array($items)) {
                Log::warning('tantra: LinkedIn duplicate check skipped, unknown Unipile answer', ['post_id' => $post->id, 'account' => $accountId]);

                return null;
            }

            $since = CarbonImmutable::now()->subDays(self::WINDOW_DAYS);
            foreach ($items as $item) {
                if (! is_array($item) || ($item['is_repost'] ?? false) === true || ! is_string($item['text'] ?? null)) {
                    continue;
                }

                $created = UnipileLinkedInReader::publishedAt($item);
                if ($created !== null && $created->lessThan($since)) {
                    continue;
                }

                if (self::same($text, self::normalise($item['text']))) {
                    $url = $item['share_url'] ?? $item['url'] ?? null;

                    return ['source' => 'linkedin', 'url' => is_string($url) && $url !== '' ? $url : null];
                }
            }
        } catch (Throwable $e) {
            Log::warning('tantra: LinkedIn duplicate check skipped, Unipile lookup failed', ['post_id' => $post->id, 'account' => $accountId, 'error' => $e->getMessage()]);
        }

        return null;
    }

    /** The Unipile session that sees this profile's own posts: its own for a Unipile channel, the matched member's for an OAuth one. */
    private function unipileAccountFor(SocialAccount $account): ?string
    {
        if (! in_array($account->platform, self::PROFILE_PLATFORMS, true)) {
            return null;
        }

        try {
            $id = $account->platform === Platform::UnipileLinkedIn
                ? (string) $account->platform_user_id
                : (string) UnipileLinkedInReader::memberFor($account)?->unipile_account_id;
        } catch (Throwable) {
            return null;
        }

        return $id === '' || str_contains($id, UnipileLinkedInReader::VIA) ? null : $id;
    }
}
