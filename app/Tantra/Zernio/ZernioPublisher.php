<?php

declare(strict_types=1);

namespace App\Tantra\Zernio;

use App\Dto\MediaItem;
use App\Enums\PostPlatform\ContentType;
use App\Enums\SocialAccount\Platform;
use App\Exceptions\PlatformUnavailableException;
use App\Exceptions\Social\ErrorCategory;
use App\Models\Post;
use App\Services\Social\ContentSanitizer;
use App\Support\ThreadReplies;
use App\Support\YouTubeMetadata;
use Illuminate\Http\Client\Response;

/**
 * tantra: publishes a post through Zernio (PRD 10.4): the Tantra LinkedIn page, and since the Zernio connections PRD
 * (2026-12-13, P1) every channel connected through Zernio (X, Facebook, Instagram, Threads, TikTok, YouTube,
 * Pinterest, LinkedIn pages, Google Business), and since the new networks lane Snapchat, Slack, Telegram, Discord,
 * Bluesky and Reddit (WhatsApp connects for the inbox only).
 *
 * TryPost's scheduler owns the timing, so every post goes out with
 * `publishNow`. A Zernio post is created at most once per Engine post: the
 * Idempotency-Key is stable (`tantra-<post id>`) and, once a Zernio id is
 * stored on the post, every later attempt reads or retries that post instead
 * of creating another one.
 */
class ZernioPublisher
{
    /** Zernio error categories that no retry can fix. */
    private const PERMANENT = ['user_content', 'user_abuse', 'platform_rejected', 'auth_expired', 'account_issue', 'quota_exhausted'];

    public function __construct(private readonly ZernioClient $zernio) {}

    /**
     * @return array{id: string, url: ?string}
     */
    public function publish(Post $post): array
    {
        $stored = data_get($post->meta, 'zernio_post_id');

        if (filled($stored)) {
            return $this->resume($post, (string) $stored);
        }

        // New networks lane: Zernio connects WhatsApp for the inbox but publishes no posts to it.
        $platform = $post->platform ?? $post->socialAccount?->platform;
        if ($platform !== null && ! ZernioAccounts::publishes($platform)) {
            throw new ZernioPublishException('Zernio: '.$platform->label().' takes messages and broadcasts, not posts.', ErrorCategory::ContentPolicy);
        }

        $response = $this->zernio->createPost($this->payload($post), 'tantra-'.$post->id);

        if ($response->status() === 409 && filled($existing = $response->json('details.existingPostId'))) {
            $this->remember($post, (string) $existing);

            return $this->resume($post, (string) $existing);
        }

        if ($response->failed()) {
            throw $this->failure($response);
        }

        $zernioPost = (array) ($response->json('post') ?? []);
        $id = (string) ($zernioPost['_id'] ?? $zernioPost['id'] ?? '');
        if ($id === '') {
            throw new PlatformUnavailableException('Zernio answered without a post id.', $response->status());
        }

        $this->remember($post, $id);

        return $this->settle($zernioPost, $id, $this->networkLabel($post));
    }

    /**
     * The Zernio post this Engine post already created: done, retry it, or wait.
     *
     * @return array{id: string, url: ?string}
     */
    private function resume(Post $post, string $id): array
    {
        $response = $this->zernio->getPost($id);
        if ($response->failed()) {
            throw $response->status() >= 500 || $response->status() === 429
                ? new PlatformUnavailableException('Zernio could not read the post yet.', $response->status())
                : $this->failure($response);
        }

        $zernioPost = (array) ($response->json('post') ?? $response->json());

        if (in_array($zernioPost['status'] ?? null, ['failed', 'partial'], true)) {
            $retried = $this->zernio->retryPost($id);
            if ($retried->failed()) {
                throw $this->failure($retried);
            }
            $zernioPost = (array) ($retried->json('post') ?? $zernioPost);
        }

        return $this->settle($zernioPost, $id, $this->networkLabel($post));
    }

    /**
     * @param  array<string, mixed>  $zernioPost
     * @return array{id: string, url: ?string}
     */
    private function settle(array $zernioPost, string $id, string $network): array
    {
        $target = collect((array) ($zernioPost['platforms'] ?? []))->first() ?? [];
        $status = (string) ($target['status'] ?? $zernioPost['status'] ?? '');
        $url = $target['platformPostUrl'] ?? $target['publishedUrl'] ?? null;

        if ($status === 'published' || ($zernioPost['status'] ?? null) === 'published') {
            return ['id' => $id, 'url' => is_string($url) && $url !== '' ? $url : null];
        }

        if ($status === 'failed') {
            $message = (string) ($target['errorMessage'] ?? $target['error'] ?? $network.' refused the post.');
            $category = $target['errorCategory'] ?? null;

            if ($category === 'platform_rate_limit') {
                throw new ZernioPublishException('Zernio: '.$message, ErrorCategory::RateLimit);
            }
            if (in_array($category, self::PERMANENT, true)) {
                throw new ZernioPublishException('Zernio: '.$message, ZernioPublishException::fromText($message, $category));
            }
        }

        // Still publishing, or a failure that may clear: the next attempt reads
        // the same Zernio post and retries it (PRD 10.4 step 4).
        $stillGoing = $status === '' || in_array($status, ['pending', 'processing', 'publishing', 'uploading', 'scheduled'], true);

        throw new PlatformUnavailableException(
            'The Zernio post is '.($status ?: 'publishing').'.',
            null,
            ['zernio_post_id' => $id],
            // Zernio publishes in seconds: check again in a minute while it is still going.
            retryDelaySeconds: $stillGoing ? 60 : null,
            maxRetries: $stillGoing ? 20 : null,
        );
    }

    /** @return array<string, mixed> */
    private function payload(Post $post): array
    {
        $account = $post->socialAccount;
        $network = ZernioAccounts::zernioPlatform($post->platform ?? $account?->platform ?? Platform::ZernioLinkedInPage);

        $media = $post->mediaItems->map(fn (MediaItem $item): array => [
            'url' => $item->url,
            'type' => match (true) {
                $item->isDocument() => 'document',
                $item->isVideo() => 'video',
                str_contains((string) $item->mime_type, 'gif') => 'gif',
                default => 'image',
            },
        ])->values()->all();

        $specific = array_filter($this->platformSpecificData($post, $network), fn ($value): bool => filled($value));

        return array_filter([
            'content' => app(ContentSanitizer::class)->forPost($post),
            'mediaItems' => $media ?: null,
            'publishNow' => true,
            'platforms' => [[
                'platform' => $network,
                'accountId' => $account !== null ? ZernioAccounts::accountId($account) : '',
                'platformSpecificData' => $specific ?: (object) [],
            ]],
            'tiktokSettings' => $network === 'tiktok' ? $this->tiktokSettings($post) : null,
        ], fn ($value): bool => $value !== null);
    }

    /**
     * Zernio's options for this network (docs.zernio.com/platforms/<network>).
     *
     * @return array<string, mixed>
     */
    private function platformSpecificData(Post $post, string $network): array
    {
        $account = $post->socialAccount;
        $firstComment = ThreadReplies::of($post->meta)[0]['text'] ?? null;
        $document = $post->mediaItems->first(fn (MediaItem $item): bool => $item->isDocument());

        return match ($network) {
            'linkedin' => [
                'firstComment' => $firstComment,
                'organizationUrn' => data_get($account?->meta, 'organization_urn'),
                // A text post with a link shows its card unless the card was turned off.
                'disableLinkPreview' => $post->attachesLinkPreview() ? null : true,
                'documentTitle' => $document === null ? null : (string) (data_get($post->meta, 'document_title') ?: $document->original_filename ?: 'Document'),
            ],
            'instagram' => [
                'firstComment' => $firstComment,
                // A single video is a Reel with no content type; only a Story names one.
                'contentType' => $post->content_type === ContentType::InstagramStory ? 'story' : null,
            ],
            'facebook' => [
                'firstComment' => $firstComment,
                'contentType' => match ($post->content_type) {
                    ContentType::FacebookStory => 'story',
                    ContentType::FacebookReel => 'reel',
                    default => null,
                },
            ],
            'youtube' => [
                'firstComment' => $firstComment,
                'title' => YouTubeMetadata::title($post->meta, (string) $post->content),
            ],
            // New networks lane (docs.zernio.com/platforms/<network>/posts).
            'snapchat' => [
                'contentType' => $post->content_type === ContentType::SnapchatSpotlight ? 'spotlight' : 'story',
            ],
            // ContentSanitizer writes Telegram text as Telegram HTML.
            'telegram' => ['parseMode' => 'HTML'],
            'discord' => [
                // The channel the composer picked, else the one chosen on Zernio's connect screen.
                'channelId' => data_get($post->meta, 'channel_id') ?? data_get($account?->meta, 'zernio_channel_id'),
            ],
            'reddit' => [
                // Without a subreddit Zernio posts to the account's default one; the first line of content is the title.
                'subreddit' => data_get($post->meta, 'subreddit') ?? data_get($account?->meta, 'default_subreddit'),
                'title' => filled(data_get($post->meta, 'title')) ? mb_substr((string) data_get($post->meta, 'title'), 0, 300) : null,
                'url' => data_get($post->meta, 'link'),
            ],
            'pinterest' => [
                // The board the native Pinterest flow uses: the post's own, else the channel's default.
                'boardId' => data_get($post->meta, 'board_id') ?? data_get($account?->meta, 'default_board_id'),
                'title' => filled(data_get($post->meta, 'title')) ? mb_substr((string) data_get($post->meta, 'title'), 0, 100) : null,
                'link' => data_get($post->meta, 'link'),
            ],
            default => [],
        };
    }

    /**
     * TikTok's settings: the privacy the composer picked (public when none), and the consent the composer asks for.
     *
     * @return array<string, mixed>
     */
    private function tiktokSettings(Post $post): array
    {
        return [
            'privacy_level' => (string) (data_get($post->meta, 'privacy_level') ?: 'PUBLIC_TO_EVERYONE'),
            'allow_comment' => ! data_get($post->meta, 'disable_comment', false),
            'allow_duet' => ! data_get($post->meta, 'disable_duet', false),
            'allow_stitch' => ! data_get($post->meta, 'disable_stitch', false),
            'content_preview_confirmed' => true,
            'express_consent_given' => true,
        ];
    }

    /** The network's name in a failure message ("Instagram refused the post."). */
    private function networkLabel(Post $post): string
    {
        $platform = $post->platform ?? $post->socialAccount?->platform;

        return match ($platform) {
            null => 'The network',
            Platform::ZernioLinkedInPage, Platform::LinkedInPage => 'LinkedIn',
            Platform::YouTube => 'YouTube',
            Platform::Facebook => 'Facebook',
            Platform::GoogleBusiness => 'Google Business',
            default => $platform->label(),
        };
    }

    private function remember(Post $post, string $id): void
    {
        $post->forceFill(['meta' => [...((array) $post->meta), 'zernio_post_id' => $id]])->saveQuietly();
    }

    private function failure(Response $response): \Throwable
    {
        if ($response->serverError()) {
            return new PlatformUnavailableException('Zernio answered '.$response->status().'.', $response->status());
        }

        return ZernioPublishException::fromApiResponse($response);
    }
}
