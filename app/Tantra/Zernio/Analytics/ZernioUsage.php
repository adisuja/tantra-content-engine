<?php

declare(strict_types=1);

namespace App\Tantra\Zernio\Analytics;

use App\Models\SocialAccount;
use App\Tantra\Zernio\ZernioAccounts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * tantra: the X reads made for Insights, one row per X post per day (tantra_zernio_usage, meter x_read). The CRM charges
 * 8 credits for each (PRD section 3, meter x_read in src/credits/zernio.ts). There is no Engine to CRM usage path yet:
 * the rows wait with reported_at null until one exists, and `unreported()` / `markReported()` are what it calls.
 * The row id is stable, so the CRM can use it as the charge's ref and stay idempotent.
 */
final class ZernioUsage
{
    public const string TABLE = 'tantra_zernio_usage';

    public const string X_READ = 'x_read';

    /** Records one read of an X post, once per post and day. Returns whether a new row was written. */
    public static function xRead(SocialAccount $channel, string $postId, CarbonImmutable $day): bool
    {
        if ($postId === '') {
            return false;
        }

        return DB::table(self::TABLE)->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'workspace_id' => $channel->workspace_id,
            'social_account_id' => $channel->id,
            'zernio_account_id' => ZernioAccounts::accountId($channel),
            'meter' => self::X_READ,
            'ref' => $postId,
            'day' => $day->toDateString(),
            'units' => 1,
            'reported_at' => null,
            'created_at' => now(),
        ]) > 0;
    }

    /** @return Collection<int, object> rows not yet sent to the CRM, oldest first */
    public static function unreported(int $limit = 500): Collection
    {
        return DB::table(self::TABLE)->whereNull('reported_at')->orderBy('created_at')->orderBy('day')->orderBy('id')->limit($limit)->get();
    }

    /** @param list<string> $ids */
    public static function markReported(array $ids): int
    {
        return $ids === [] ? 0 : DB::table(self::TABLE)->whereIn('id', $ids)->whereNull('reported_at')->update(['reported_at' => now()]);
    }
}
