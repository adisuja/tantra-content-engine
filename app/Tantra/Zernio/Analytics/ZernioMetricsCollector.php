<?php

declare(strict_types=1);

namespace App\Tantra\Zernio\Analytics;

use App\Dto\Analytics\PublicationMetricObservation;
use App\Enums\Analytics\MetricKey;
use App\Enums\Analytics\MetricUnit;
use App\Exceptions\Analytics\AnalyticsCollectionException;
use App\Models\AnalyticsPublication;
use App\Services\Analytics\Collectors\Metrics\AbstractPublicationMetricsCollector;
use Carbon\CarbonImmutable;

/**
 * tantra: one Zernio channel post's numbers, in Zernio's one shape for every network: impressions, reach, views,
 * reactions (likes), comments, shares, saves, clicks, follows, profile visits and watch time where the network reports
 * them. Engagements are reactions, comments, shares and saves, never clicks, as Tantra counts them everywhere.
 *
 * Every read of an X post is written to the X read ledger (ZernioUsage), once per post a day.
 */
class ZernioMetricsCollector extends AbstractPublicationMetricsCollector
{
    public function __construct(private readonly ZernioAnalyticsReader $reader) {}

    public function collect(AnalyticsPublication $publication, CarbonImmutable $date): PublicationMetricObservation
    {
        $channel = $this->account($publication);
        $entry = $this->reader->numbers($channel, (string) $publication->remote_id);

        if (($entry['errorCode'] ?? null) === 'post_not_found') {
            throw AnalyticsCollectionException::deletedOnNetwork("{$channel->platform->label()} no longer returns this post.");
        }

        if (($entry['syncStatus'] ?? null) === 'pending' && array_filter((array) $entry['analytics'], 'is_numeric') === []) {
            throw new AnalyticsCollectionException('transient', 'Zernio is still reading this post\'s numbers.', CarbonImmutable::now('UTC')->addHour());
        }

        $values = (array) $entry['analytics'];
        $interactions = array_filter([$values['likes'] ?? null, $values['comments'] ?? null, $values['shares'] ?? null, $values['saves'] ?? null], 'is_numeric');

        $observation = $this->observation($date, $this->present([
            $this->count(MetricKey::Impressions, $values, 'impressions'),
            $this->count(MetricKey::Reach, $values, 'reach'),
            $this->count(MetricKey::Views, $values, 'views'),
            $this->count(MetricKey::Reactions, $values, 'likes'),
            $this->count(MetricKey::Comments, $values, 'comments'),
            $this->count(MetricKey::Shares, $values, 'shares'),
            $this->count(MetricKey::Saves, $values, 'saves'),
            $this->count(MetricKey::Clicks, $values, 'clicks'),
            $this->count(MetricKey::Follows, $values, 'follows'),
            $this->count(MetricKey::ProfileVisits, $values, 'profileViews'),
            $this->positive($values, 'igReelsAvgWatchTime') ? $this->decimal(MetricKey::AverageWatchTimeMilliseconds, $values, 'igReelsAvgWatchTime', MetricUnit::Milliseconds) : null,
            $this->positive($values, 'igReelsVideoViewTotalTime') ? $this->decimal(MetricKey::WatchTimeMilliseconds, $values, 'igReelsVideoViewTotalTime', MetricUnit::Milliseconds) : null,
            $interactions === [] ? null : $this->count(MetricKey::Engagements, ['engagements' => array_sum(array_map('intval', $interactions))], 'engagements'),
        ]), array_filter(['zernio_last_updated' => $values['lastUpdated'] ?? null]) ?: null);

        if (ZernioAnalyticsReader::isX($channel)) {
            ZernioUsage::xRead($channel, (string) $publication->remote_id, $date);
        }

        return $observation;
    }

    /** Zernio sends 0 for watch time on media that has none, so only a positive value is a reading. @param array<string, mixed> $values */
    private function positive(array $values, string $field): bool
    {
        return is_numeric($values[$field] ?? null) && $values[$field] > 0;
    }
}
