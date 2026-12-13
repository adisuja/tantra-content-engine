<?php

declare(strict_types=1);

namespace App\Tantra\Zernio\Analytics;

use App\Enums\SocialAccount\Platform;
use App\Models\SocialAccount;
use App\Tantra\Zernio\ZernioAccounts;

/**
 * tantra: Zernio P3, Insights (tantra-crm docs/crm/PRD_2026_12_13_ZERNIO_SOCIAL_CONNECTIONS.md, 4.4).
 *
 * A channel connected through Zernio (meta via = zernio) has no token of its own, so the upstream follower, post history
 * and post metrics jobs read it through the collectors in this folder instead of the network's API. They write the same
 * analytics tables, so Insights and the CRM's Content Insights show them unchanged. The Zernio LinkedIn page keeps its
 * own collectors (app/Tantra/Analytics/Collectors/ZernioPage*), which read LinkedIn numbers by URN.
 *
 * Switch: tantra.zernio.analytics (ZERNIO_ANALYTICS, on). Off, managed channels stay out of analytics as in P1.
 */
final class ZernioAnalytics
{
    public static function enabled(): bool
    {
        return (bool) config('tantra.zernio.analytics', true);
    }

    /** Whether this channel's numbers come from Zernio's analytics API. */
    public static function handles(?SocialAccount $account): bool
    {
        return $account !== null
            && self::enabled()
            && $account->platform !== Platform::ZernioLinkedInPage
            && ZernioAccounts::managed($account);
    }
}
