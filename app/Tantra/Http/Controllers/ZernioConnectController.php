<?php

declare(strict_types=1);

namespace App\Tantra\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Workspace;
use App\Tantra\Channels\CrmConnectLink;
use App\Tantra\Channels\LinkSignIn;
use App\Tantra\Zernio\ZernioAccounts;
use App\Tantra\Zernio\ZernioClient;
use App\Tantra\Zernio\ZernioConnectLink;
use App\Tantra\Zernio\ZernioProfiles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * tantra: a network connected through Zernio from the CRM's Content > Channels (Zernio connections PRD, P1).
 *
 *   GET tantra/zernio-connect       (signed, once, 10 minutes) makes sure the workspace has its Zernio profile, then leaves
 *                                   for Zernio's hosted connect screen with Tantra's welcome screen
 *   GET tantra/zernio-connect/back  (?t=<token>, the details cached here for 30 minutes) where Zernio sends the person back: the account
 *                                   becomes the workspace's channel, then the person returns to the CRM with
 *                                   ?network=&result=connected|cancelled|failed&provider=zernio
 *
 * The account id Zernio adds to the way back is never trusted on its own: it must be one of the accounts of this
 * workspace's own Zernio profile, on the network asked for.
 */
class ZernioConnectController extends Controller
{
    public function start(Request $request, ZernioClient $zernio, ZernioProfiles $profiles): RedirectResponse
    {
        $network = (string) $request->query('network');
        $return = CrmConnectLink::safeReturn($request->query('return'));
        abort_if($return === null || ! ZernioAccounts::isNetwork($network), 404);
        $fail = fn (): RedirectResponse => redirect()->away(CrmConnectLink::withResult($return, $network, CrmConnectLink::FAILED));

        // A network Zernio cannot connect now (Reddit, Snapchat) fails before Zernio's screen opens.
        if (! ZernioAccounts::available($network)) {
            return $fail();
        }

        // Once only: a link copied out of the address bar cannot start another connection.
        if (! LinkSignIn::once($request, 'zernio-connect', CrmConnectLink::TTL_MINUTES)) {
            return $fail();
        }

        $user = User::query()->find($request->query('u'));
        $workspace = Workspace::query()->find($request->query('w'));
        if (! $user instanceof User || ! $workspace instanceof Workspace || ! $user->can('manageAccounts', $workspace) || ! ZernioClient::configured()) {
            return $fail();
        }

        try {
            $profileId = $profiles->ensure($workspace);
            $authUrl = $zernio->connectUrl(
                ZernioAccounts::zernioPlatform(ZernioAccounts::platformFor($network)),
                $profileId,
                ZernioConnectLink::back($workspace, $network, $return),
            );
        } catch (Throwable $e) {
            report($e);

            return $fail();
        }

        return redirect()->away($authUrl);
    }

    public function back(Request $request, ZernioClient $zernio): RedirectResponse
    {
        // Short links carry a cache token (X caps the OAuth state at 500 characters); older signed links still work.
        if ($request->query->has('t')) {
            $state = ZernioConnectLink::resolve($request->query('t'));
            abort_if($state === null, 403);
        } else {
            $ignore = array_values(array_diff(array_keys($request->query()), ZernioConnectLink::SIGNED_BACK_KEYS));
            abort_unless($request->hasValidSignatureWhileIgnoring($ignore), 403);
            $state = ['w' => (string) $request->query('w'), 'network' => (string) $request->query('network'), 'return' => $request->query('return')];
        }

        $network = (string) $state['network'];
        $return = CrmConnectLink::safeReturn($state['return']);
        abort_if($return === null || ! ZernioAccounts::isNetwork($network), 404);
        $result = fn (string $result): RedirectResponse => redirect()->away(CrmConnectLink::withResult($return, $network, $result).'&provider=zernio');

        if (filled($request->query('error'))) {
            return $result(preg_match('/cancel|denied/i', (string) $request->query('error')) === 1 ? CrmConnectLink::CANCELLED : CrmConnectLink::FAILED);
        }

        $workspace = Workspace::query()->find($state['w']);
        $accountId = (string) $request->query('accountId');
        $profileId = $workspace instanceof Workspace ? (string) $workspace->getAttribute('zernio_profile_id') : '';
        $platform = ZernioAccounts::platformFor($network);
        if ($profileId === '' || $accountId === '' || $platform === null) {
            return $result(CrmConnectLink::FAILED);
        }

        try {
            $account = collect($zernio->accountsForProfile($profileId))
                ->first(fn (array $a): bool => ($a['_id'] ?? $a['id'] ?? null) === $accountId);
        } catch (Throwable $e) {
            report($e);

            return $result(CrmConnectLink::FAILED);
        }

        if ($account === null || ($account['platform'] ?? null) !== ZernioAccounts::zernioPlatform($platform)) {
            Log::warning('Zernio connect: account not in the workspace profile', ['workspace_id' => $workspace->id, 'network' => $network]);

            return $result(CrmConnectLink::FAILED);
        }

        ZernioAccounts::upsert($workspace, $platform, $account, $profileId);

        return $result(CrmConnectLink::CONNECTED);
    }
}
