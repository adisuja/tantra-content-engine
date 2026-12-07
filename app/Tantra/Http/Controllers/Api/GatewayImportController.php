<?php

declare(strict_types=1);

namespace App\Tantra\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * tantra: one key for the batch push (Adi 2026-12-07). A teammate's Tantra CRM key with content:write asks the CRM for an
 * import session; the CRM signs the call to POST /api/gateway/tantra/import-session, and this answers with signed addresses
 * for the engine import API in the member's Account (EnsureSignedImport). Files go straight to those addresses, so a
 * carousel PDF or a GIF never has to pass through the gateway's JSON size limit, and no engine key lives on a laptop.
 */
class GatewayImportController extends Controller
{
    public const TTL_MINUTES = 120;

    public function session(Request $request): JsonResponse
    {
        $member = $request->user();
        $account = $member->currentWorkspace?->account;
        abort_if($account === null, Response::HTTP_FORBIDDEN, 'No Content workspace for this member.');

        $expires = now()->addMinutes(self::TTL_MINUTES);
        $params = ['account' => $account->id, 'member' => $member->id];
        $url = fn (string $name): string => URL::temporarySignedRoute("tantra.signed.{$name}", $expires, $params);

        return response()->json(['data' => [
            'expires_at' => $expires->toIso8601String(),
            'profiles' => $url('profiles'),
            'uploads' => $url('uploads'),
            'previews' => $url('previews'),
            'batches' => $url('batches'),
            'results' => $url('results'),
        ]], Response::HTTP_CREATED);
    }
}
