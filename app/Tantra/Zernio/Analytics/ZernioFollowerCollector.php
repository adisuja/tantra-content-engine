<?php

declare(strict_types=1);

namespace App\Tantra\Zernio\Analytics;

use App\Dto\Analytics\AccountDailyObservation;
use App\Models\SocialAccount;
use App\Services\Analytics\Collectors\Followers\AbstractFollowerCollector;
use Carbon\CarbonImmutable;

/** tantra: a Zernio channel's followers, from Zernio's account list (followersCount). */
class ZernioFollowerCollector extends AbstractFollowerCollector
{
    public function __construct(private readonly ZernioAnalyticsReader $reader) {}

    public function collect(SocialAccount $account, CarbonImmutable $date): AccountDailyObservation
    {
        return $this->observation($date, $this->reader->followers($account));
    }
}
