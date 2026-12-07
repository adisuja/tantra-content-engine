<?php

declare(strict_types=1);

namespace App\Tantra\Http\Middleware;

use App\Models\Account;
use App\Models\User;
use App\Models\Workspace;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * tantra: the engine import API (profiles, uploads, previews, batches, results) through a short lived signed address, so a
 * teammate pushes a batch with nothing but their Tantra CRM key (one key, Adi 2026-12-07).
 *
 * The CRM key reaches the engine only as a signed gateway call (POST /api/gateway/tantra/import-session, content:write), which
 * answers with these addresses (GatewayImportController). Each address names the Account and the member it was made for and
 * expires after GatewayImportController::TTL_MINUTES. The request then runs as the Account owner, exactly as the owner's
 * personal key did, so ImportBatch and the review records behave the same; the member is kept on the request for the log.
 * `workspace_id` and `batch` are left out of the signature: they are checked here (workspace in this Account) or by the
 * controller (results of this Account only).
 */
class EnsureSignedImport
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasValidSignatureWhileIgnoring(['workspace_id', 'batch'])) {
            return response()->json(['message' => 'This import address has expired or is not valid. Ask for a new import session.', 'code' => 'bad_signature'], Response::HTTP_FORBIDDEN);
        }

        $account = Account::query()->find((string) $request->query('account'));
        $owner = $account?->owner_id ? User::query()->find($account->owner_id) : null;
        $member = User::query()->find((string) $request->query('member'));

        if ($account === null || $owner === null || $member === null || ! $this->belongs($member, $account)) {
            return response()->json(['message' => 'This import address no longer matches a member of the Account.', 'code' => 'no_member'], Response::HTTP_FORBIDDEN);
        }

        if (! config('trypost.self_hosted') && ! $account->hasAppAccess()) {
            return response()->json(['message' => 'Active subscription required.'], Response::HTTP_PAYMENT_REQUIRED);
        }

        Auth::setUser($owner);
        $request->setUserResolver(fn () => $owner);
        $request->attributes->set('tantra_import_member', $member->id);

        $workspaceId = $request->input('workspace_id', $request->query('workspace_id'));

        if (filled($workspaceId)) {
            $workspace = Workspace::query()->where('account_id', $account->id)->find((string) $workspaceId);

            if ($workspace === null) {
                return response()->json(['message' => 'Workspace not found in this Account.'], Response::HTTP_NOT_FOUND);
            }

            $owner->setRelation('currentWorkspace', $workspace);
            $owner->current_workspace_id = $workspace->id;
            $request->attributes->set('tantra_workspace', $workspace);
        }

        return $next($request);
    }

    /** The member is in the Account: its own user, or a member of one of its workspaces. */
    private function belongs(User $member, Account $account): bool
    {
        if ($member->account_id === $account->id) {
            return true;
        }

        return Workspace::query()
            ->where('account_id', $account->id)
            ->whereHas('members', fn ($q) => $q->whereKey($member->id))
            ->exists();
    }
}
