<?php

declare(strict_types=1);

namespace App\Tantra\Zernio;

use App\Models\User;
use App\Models\Workspace;
use App\Tantra\Channels\CrmConnectLink;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * tantra: the signed links of a Zernio connect (Zernio connections PRD, P1). POST publish/connect answers start(): it opens
 * GET tantra/zernio-connect, which makes sure the workspace has its Zernio profile and leaves for Zernio's hosted connect
 * screen. Zernio sends the person back to back() (GET tantra/zernio-connect/back), which stores the account and returns
 * to the CRM's return URL with the result.
 */
final class ZernioConnectLink
{
    /** How long the way back from Zernio works: the person may take a while on the network's own screens. */
    public const int BACK_TTL_MINUTES = 30;

    /** The query keys this Engine signs on the way back; Zernio adds its own (connected, accountId, error, ...). */
    public const array SIGNED_BACK_KEYS = ['w', 'network', 'return', 'expires', 'signature'];

    public static function start(User $user, Workspace $workspace, string $network, string $returnUrl): string
    {
        return URL::temporarySignedRoute('tantra.zernio-connect', now()->addMinutes(CrmConnectLink::TTL_MINUTES), [
            'u' => $user->id,
            'w' => $workspace->id,
            'network' => $network,
            'return' => $returnUrl,
        ]);
    }

    /**
     * The way back from Zernio. Zernio packs redirect_url into the network's OAuth state, and X allows at most 500
     * characters, so a signed URL carrying the CRM return URL is too long. The details stay here in the cache under a
     * random token and the link carries only the token: route('tantra.zernio-connect.back', ['t' => token]).
     */
    public static function back(Workspace $workspace, string $network, string $returnUrl): string
    {
        $token = Str::random(40);
        Cache::put(self::cacheKey($token), ['w' => (string) $workspace->id, 'network' => $network, 'return' => $returnUrl], now()->addMinutes(self::BACK_TTL_MINUTES));

        return route('tantra.zernio-connect.back', ['t' => $token]);
    }

    /** The details behind a back token, or null when it is unknown or expired. @return array{w: string, network: string, return: string}|null */
    public static function resolve(mixed $token): ?array
    {
        if (! is_string($token) || preg_match('/^[A-Za-z0-9]{40}$/', $token) !== 1) {
            return null;
        }
        $data = Cache::get(self::cacheKey($token));

        return is_array($data) && isset($data['w'], $data['network'], $data['return']) ? $data : null;
    }

    private static function cacheKey(string $token): string
    {
        return 'tantra:zernio-back:'.hash('sha256', $token);
    }
}
