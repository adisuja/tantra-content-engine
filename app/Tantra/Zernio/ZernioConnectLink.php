<?php

declare(strict_types=1);

namespace App\Tantra\Zernio;

use App\Models\User;
use App\Models\Workspace;
use App\Tantra\Channels\CrmConnectLink;
use Illuminate\Support\Facades\URL;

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

    public static function back(Workspace $workspace, string $network, string $returnUrl): string
    {
        return URL::temporarySignedRoute('tantra.zernio-connect.back', now()->addMinutes(self::BACK_TTL_MINUTES), [
            'w' => $workspace->id,
            'network' => $network,
            'return' => $returnUrl,
        ]);
    }
}
