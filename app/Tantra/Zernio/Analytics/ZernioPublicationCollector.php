<?php

declare(strict_types=1);

namespace App\Tantra\Zernio\Analytics;

use App\Dto\Analytics\DiscoveredPublication;
use App\Dto\Analytics\PublicationPage;
use App\Enums\Analytics\PublicationContentType;
use App\Enums\SocialAccount\Platform;
use App\Models\SocialAccount;
use App\Services\Analytics\Collectors\Publications\AbstractPublicationHistoryCollector;
use Carbon\CarbonImmutable;

/**
 * tantra: a Zernio channel's posts, made through Zernio or on the network itself, newest first. A post made through
 * Zernio is stored under Zernio's post id (ZernioPublisher keeps it as platform_post_id), any other under its external
 * post id. Reading the page also keeps every post's numbers for the metrics run (ZernioAnalyticsReader::page).
 */
class ZernioPublicationCollector extends AbstractPublicationHistoryCollector
{
    public const int PAGE_SIZE = 50;

    public function __construct(private readonly ZernioAnalyticsReader $reader) {}

    public function page(SocialAccount $account, ?string $cursor, CarbonImmutable $cutoff): PublicationPage
    {
        $accountId = $this->reader->accountId($account);
        $pageNumber = max(1, (int) ($cursor ?? 1));
        $body = $this->reader->page($account, $pageNumber, self::PAGE_SIZE, $cutoff);
        $publications = [];
        $crossedCutoff = false;

        foreach ($body['posts'] as $post) {
            $entry = ZernioAnalyticsReader::entry($post, $accountId);
            $id = ZernioAnalyticsReader::ids($post, $entry)[0] ?? null;
            $publishedAt = $this->publishedAt($post['publishedAt'] ?? null);

            if ($id === null || ! $publishedAt || in_array($post['status'] ?? 'published', ['failed', 'scheduled', 'publishing', 'draft', 'cancelled'], true)) {
                continue;
            }

            if ($publishedAt->lessThan($cutoff)) {
                $crossedCutoff = true;

                break;
            }

            $thumbnail = $post['thumbnailUrl'] ?? data_get($post, 'mediaItems.0.thumbnail');

            $publications[] = new DiscoveredPublication(
                providerPostId: $id,
                publishedAt: $publishedAt,
                contentType: $this->contentType($account->platform, $post),
                providerContentType: is_string($post['mediaProductType'] ?? null) ? $post['mediaProductType'] : (is_string($post['mediaType'] ?? null) ? $post['mediaType'] : null),
                permalink: is_string($entry['platformPostUrl']) ? $entry['platformPostUrl'] : null,
                excerpt: is_string($post['content'] ?? null) ? $post['content'] : null,
                previewMetadata: is_string($thumbnail) && $thumbnail !== '' ? ['thumbnail_url' => $thumbnail] : null,
                providerMetadata: array_filter([
                    'zernio_post_id' => $post['latePostId'] ?? null,
                    'external_post_id' => $post['postId'] ?? null,
                    'platform_post_id' => $entry['platformPostId'],
                    'external' => (bool) ($post['isExternal'] ?? false),
                ], fn (mixed $value): bool => $value !== null),
                contentTypeReported: filled($post['mediaType'] ?? null),
            );
        }

        $hasNext = ! $crossedCutoff && $body['posts'] !== [] && $pageNumber < $body['pages'];

        return new PublicationPage($publications, $hasNext ? (string) ($pageNumber + 1) : null, ! $hasNext, providerRowCount: count($body['posts']));
    }

    /** @param array<string, mixed> $post */
    private function contentType(Platform $platform, array $post): PublicationContentType
    {
        $product = strtoupper((string) ($post['mediaProductType'] ?? ''));

        return match (true) {
            $product === 'STORY' => PublicationContentType::Story,
            $product === 'REELS' => PublicationContentType::Reel,
            default => match (strtolower((string) ($post['mediaType'] ?? ''))) {
                'video' => $platform === Platform::YouTube ? PublicationContentType::Short : PublicationContentType::Video,
                'carousel' => PublicationContentType::Carousel,
                'image' => PublicationContentType::Image,
                'text' => PublicationContentType::Text,
                default => PublicationContentType::Unknown,
            },
        };
    }
}
