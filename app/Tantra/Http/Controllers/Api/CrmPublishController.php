<?php

declare(strict_types=1);

namespace App\Tantra\Http\Controllers\Api;

use App\Actions\Post\CreatePosts;
use App\Enums\Post\CreatedVia;
use App\Enums\Post\PublishStatus;
use App\Enums\Post\Status as PostStatus;
use App\Enums\SocialAccount\Platform;
use App\Enums\SocialAccount\Status as AccountStatus;
use App\Exceptions\PlatformUnavailableException;
use App\Exceptions\Post\QueueBusyException;
use App\Http\Controllers\Controller;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\Workspace;
use App\Tantra\Channels\CrmConnectLink;
use App\Tantra\Crm\CrmContent;
use App\Tantra\Crm\CrmDeleteRefused;
use App\Tantra\Crm\CrmNetworkDelete;
use App\Tantra\Crm\CrmPostPresenter;
use App\Tantra\LinkedIn\SendingAccountRoute;
use App\Tantra\Repurpose\Reposts;
use App\Tantra\Zernio\ZernioAccounts;
use App\Tantra\Zernio\ZernioClient;
use App\Tantra\Zernio\ZernioConnectLink;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * tantra: the Tantra app's Content > Publish, server to server (tantra-crm docs/crm/engine-patches/p4-phase3/README.md). Shared key
 * (EnsureCrmKey); the Tantra team id maps to Engine workspaces. A post is made exactly as the Engine's own API makes it
 * (CreatePosts::execute as the person found by email), so every Engine rule applies: approval (a person whose posts need approval gets
 * pending_approval, never a published post), network limits, scheduling. Text posts for now: no media.
 *
 *   POST publish/channels   the channels of the team, by name, with whether each is connected (never a token)
 *   POST publish            schedule a post, or publish it now, to one or more channels of one workspace
 *   POST publish/delete     delete a published post on its network (D33, docs/crm/engine-patches/d33-delete-post/README.md)
 *   POST publish/connect    a signed link that connects one network and comes back to the Tantra app (RF-10, CrmConnectLink);
 *                           through Zernio for every Zernio network unless provider=native (ZernioConnectLink)
 *   POST publish/zernio-accounts    the team's channels connected through Zernio
 *   POST publish/zernio-disconnect  disconnect one of them at Zernio and here
 */
class CrmPublishController extends Controller
{
    public function channels(Request $request): JsonResponse
    {
        $data = $request->validate(['workspace' => ['required', 'string', 'max:100']]);
        $ids = CrmContent::workspaceIds($data['workspace']);
        $rows = $ids === [] ? collect() : SocialAccount::query()->whereIn('workspace_id', $ids)->with('workspace')->orderBy('workspace_id')->orderBy('display_name')->get()
            // Part D2: a LinkedIn channel that moved to the person's Sending account (or a set aside one) is kept, not listed.
            ->reject(fn (SocialAccount $c): bool => SendingAccountRoute::replaced($c));

        return response()->json(['data' => $rows->map(fn (SocialAccount $c): array => [
            'id' => $c->id,
            'name' => (string) ($c->display_name ?: $c->username),
            'username' => $c->username,
            'platform' => $c->platform->value,
            'network' => Reposts::NETWORK_OF[$c->platform->value] ?? $c->platform->value,
            'workspace' => $c->workspace?->name,
            'connected' => $c->status === AccountStatus::Connected,
            // 17 Dec 2026: a channel that is not connected says why, so the CRM shows Reconnect instead of Connected.
            'reason' => match ($c->status) {
                AccountStatus::Connected => null,
                AccountStatus::TokenExpired => 'Reconnect needed: the sign in to '.(Reposts::NETWORK_OF[$c->platform->value] ?? $c->platform->value).' expired.',
                default => 'Reconnect needed: this account is no longer connected.',
            },
            // Zernio connections PRD P1: which channels run through Zernio, for the billing and health lines.
            'via' => ZernioAccounts::managed($c) ? ZernioAccounts::VIA : null,
            'zernio_account_id' => ZernioAccounts::managed($c) ? ZernioAccounts::accountId($c) : null,
            'connected_at' => $c->created_at?->toIso8601String(),
            // Part D1: the Unipile account behind a Unipile LinkedIn channel, so the Tantra app matches it to the Sending account by id.
            'unipile_account_id' => $c->platform === Platform::UnipileLinkedIn ? $c->platform_user_id : null,
        ])->values()])->header('Cache-Control', 'no-store, private');
    }

    /**
     * Part D2 (16 Dec 2026): move a person's LinkedIn profile channel onto their Sending account's Unipile session, or back
     * (unipile_account_id null). dry_run (the default) only says what would change. SendingAccountRoute holds the rules.
     */
    public function linkedinRoutes(Request $request, SendingAccountRoute $route): JsonResponse
    {
        $data = $request->validate([
            'workspace' => ['required', 'string', 'max:100'],
            'dry_run' => ['sometimes', 'boolean'],
            'routes' => ['required', 'array', 'min:1', 'max:50'],
            'routes.*.channel' => ['required', 'uuid'],
            'routes.*.unipile_account_id' => ['present', 'nullable', 'string', 'max:100'],
        ]);
        $ids = CrmContent::workspaceIds($data['workspace']);
        if ($ids === []) {
            return $this->refuse(404, 'unknown_channel');
        }

        return response()->json(['data' => $route->run($ids, $data['routes'], ! ($data['dry_run'] ?? true)), 'dry_run' => $data['dry_run'] ?? true])
            ->header('Cache-Control', 'no-store, private');
    }

    public function publish(Request $request): JsonResponse
    {
        $data = $request->validate([
            'workspace' => ['required', 'string', 'max:100'],
            'actor_email' => ['required', 'email', 'max:255'],
            'channels' => ['required', 'array', 'min:1', 'max:10'],
            'channels.*' => ['uuid', 'distinct'],
            'content' => ['required', 'string', 'max:10000'],
            'mode' => ['required', 'in:now,schedule'],
            'scheduled_at' => ['required_if:mode,schedule', 'nullable', 'date', 'after:now', 'before:2038-01-19'],
            'client_key' => ['nullable', 'string', 'max:80'],
        ]);
        if (trim($data['content']) === '') {
            return $this->refuse(422, 'validation', 'Write the text of the post first.');
        }

        $ids = CrmContent::workspaceIds($data['workspace']);
        // Part D2: a channel that moved to the person's Sending account posts through its replacement.
        $data['channels'] = $ids === [] ? $data['channels'] : array_values(array_unique(array_map(
            fn (string $id): string => (string) (\App\Tantra\Review\Actions\ImportBatch::current(SocialAccount::query()->whereIn('workspace_id', $ids)->find($id))?->id ?? $id),
            $data['channels'],
        )));
        $accounts = $ids === [] ? collect() : SocialAccount::query()->whereIn('workspace_id', $ids)->whereIn('id', $data['channels'])->with('workspace')->get();
        if ($accounts->count() !== count($data['channels'])) {
            return $this->refuse(404, 'unknown_channel');
        }
        if ($accounts->pluck('workspace_id')->unique()->count() > 1) {
            return $this->refuse(422, 'one_workspace', 'Pick channels from one workspace at a time.');
        }
        $offline = $accounts->reject(fn (SocialAccount $c): bool => $c->status === AccountStatus::Connected);
        if ($offline->isNotEmpty()) {
            return $this->refuse(422, 'channel_not_connected', 'Connect '.$offline->map(fn (SocialAccount $c): string => (string) ($c->display_name ?: $c->username))->implode(', ').' again before posting to it.');
        }
        $workspace = $accounts->first()->workspace;
        $actor = CrmContent::actorOrJoin($workspace, $data['actor_email']);
        if ($actor === null) {
            return $this->unknownPerson($workspace, $data['actor_email']);
        }

        // A post goes out once: the same key (or the same words to the same channels at the same time) is refused for ten minutes, not published twice.
        $channelIds = collect($data['channels'])->sort()->values()->all();
        $key = 'tantra:crm-publish:'.sha1($workspace->id.'|'.($data['client_key'] ?? implode(',', $channelIds).'|'.$data['mode'].'|'.($data['scheduled_at'] ?? '').'|'.$data['content']));
        if (! Cache::add($key, 1, 600)) {
            return $this->refuse(409, 'duplicate');
        }

        try {
            $posts = CreatePosts::execute($workspace, $actor, [
                'status' => $data['mode'] === 'now' ? PostStatus::Publishing->value : PostStatus::Scheduled->value,
                'content' => $data['content'],
                'media' => [],
                'scheduled_at' => $data['mode'] === 'schedule' ? $data['scheduled_at'] : null,
                'label_ids' => [],
                'created_via' => CreatedVia::Api,
                'destinations' => collect($data['channels'])->map(fn (string $id): array => ['social_account_id' => $id])->all(),
            ]);
        } catch (ValidationException $e) {
            Cache::forget($key);

            return $this->refuse(422, 'validation', (string) collect($e->errors())->flatten()->first());
        } catch (\Throwable $e) {
            Cache::forget($key);
            throw $e;
        }

        $presented = $posts->map(fn (Post $post): array => CrmPostPresenter::present($post->load(['socialAccount', 'labels'])))->values();

        return response()->json([
            'data' => $presented,
            'approval' => $posts->contains(fn (Post $post): bool => $post->status === PostStatus::PendingApproval),
        ], 201)->header('Cache-Control', 'no-store, private');
    }

    public function delete(Request $request, CrmNetworkDelete $network): JsonResponse
    {
        try {
            $data = $request->validate([
                'workspace' => ['required', 'string', 'max:100'],
                'actor_email' => ['required', 'email', 'max:255'],
                'post_id' => ['required', 'uuid'],
            ]);
        } catch (ValidationException $e) {
            return $this->refuse(422, 'validation', (string) collect($e->errors())->flatten()->first());
        }

        // A post of another team, or of no mapped team, is the same not_found: nothing tells whether it exists.
        $ids = CrmContent::workspaceIds($data['workspace']);
        $post = $ids === [] ? null : Post::query()->whereIn('workspace_id', $ids)->whereNotNull('social_account_id')->with(['socialAccount', 'workspace'])->find($data['post_id']);
        if (! $post instanceof Post || $post->workspace === null) {
            return $this->refuse(404, 'not_found');
        }

        $actor = CrmContent::actorOrJoin($post->workspace, $data['actor_email']);
        if ($actor === null) {
            return $this->unknownPerson($post->workspace, $data['actor_email']);
        }
        if ($post->user_id !== $actor->id && $post->workspace->user_id !== $actor->id && ! $actor->isWorkspaceAdmin($post->workspace)) {
            return $this->refuse(403, 'forbidden', 'Only the person who wrote this post, or an owner or admin of the workspace, can delete it.');
        }

        $livePost = $post->status === PostStatus::Published || ($post->status === PostStatus::Publishing && filled($post->platform_post_id));
        if (! $livePost) {
            return $this->refuse(422, 'not_published', 'That post is not published yet, so there is nothing to delete.');
        }

        // The network already reports it gone (deleted there by hand): only the Engine's own record is left to settle.
        if ($post->publish_status !== PublishStatus::Deleted) {
            try {
                $network->delete($post);
            } catch (CrmDeleteRefused $e) {
                return $this->refuse($e->httpStatus, $e->errorCode, $e->getMessage());
            }
        }

        $platform = $post->platform?->network();
        // In a transaction, as Post::markPublicationDeleted() is: the "deleted on the network" webhook is sent after commit and must read the post once its timestamps are back.
        DB::transaction(fn () => $post->writePublication(['publish_status' => PublishStatus::Deleted, 'deleted_at' => now(), 'deleted_by' => $actor->id]));

        return response()->json(['data' => ['deleted' => true, 'platform' => $platform]])->header('Cache-Control', 'no-store, private');
    }

    /**
     * RF-10: the link that connects one network for this person and comes back to the return URL (only
     * https://crm.usetantra.com/content/invite). 404 no_link when this network has no sign in link here (a form network,
     * or no keys yet): the Tantra app then opens its own fallback.
     */
    public function connect(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'workspace' => ['required', 'string', 'max:100'],
                'actor_email' => ['required', 'email', 'max:255'],
                'network' => ['required', 'string', 'in:'.implode(',', array_unique([...CrmConnectLink::NETWORKS, ...array_keys(ZernioAccounts::NETWORKS)]))],
                'return_url' => ['required', 'string', 'max:1000'],
                'provider' => ['nullable', 'string', 'in:zernio,native'],
            ]);
        } catch (ValidationException $e) {
            return $this->refuse(422, 'validation', (string) collect($e->errors())->flatten()->first());
        }
        $return = CrmConnectLink::safeReturn($data['return_url']);
        if ($return === null) {
            return $this->refuse(422, 'invalid_return', 'The return URL must be the invite page of the Tantra app.');
        }

        // Zernio connections PRD P1: every network but LinkedIn profiles and Mastodon connects through Zernio when it is set
        // up here, unless the CRM asks for the native app (the main team's switch). New networks lane: Snapchat, WhatsApp,
        // Slack and Reddit have no native app, so they connect through Zernio or not at all; Telegram, Discord and Bluesky
        // connect either way.
        $platform = ZernioAccounts::platformFor($data['network']);
        if ($platform?->isZernioOnly() && ($data['provider'] ?? null) === 'native') {
            return $this->refuse(422, 'no_native_app', $platform->label().' connects through Zernio only.');
        }
        if (ZernioAccounts::isNetwork($data['network']) && ZernioClient::configured() && ($data['provider'] ?? null) !== 'native'
            && ! ZernioAccounts::available($data['network'])) {
            return $this->refuse(409, 'network_unavailable', ($platform?->label() ?? $data['network']).' cannot be connected through Zernio right now.');
        }
        $viaZernio = ($data['provider'] ?? null) !== 'native' && ZernioClient::configured() && ZernioAccounts::isNetwork($data['network']);
        $route = $viaZernio ? null : CrmConnectLink::startRoute($data['network']);
        if (! $viaZernio && $route === null) {
            return $this->refuse(404, 'no_link');
        }

        // The person's own place in the team: the first mapped workspace they belong to. M1: a teammate the Tantra app names joins
        // the first mapped workspace as a member, and every member may add channels (WorkspacePolicy::manageAccounts).
        $ids = CrmContent::workspaceIds($data['workspace']);
        $pick = CrmContent::actorInTeam($ids, $data['actor_email']);
        if ($pick === null) {
            $first = $ids === [] ? null : Workspace::query()->find($ids[0]);

            return $first === null ? $this->refuse(403, 'unknown_person') : $this->unknownPerson($first, $data['actor_email']);
        }
        [$workspace, $actor] = $pick;
        if (! $actor->can('manageAccounts', $workspace)) {
            return $this->refuse(403, 'cannot_connect', 'This channel could not be connected for you. Try again in a minute.');
        }

        return response()->json(['data' => [
            'network' => $data['network'],
            'provider' => $viaZernio ? ZernioAccounts::VIA : 'native',
            'url' => $viaZernio
                ? ZernioConnectLink::start($actor, $workspace, $data['network'], $return)
                : CrmConnectLink::signedUrl($actor, $workspace, $data['network'], $return),
            'expires_at' => now()->addMinutes(CrmConnectLink::TTL_MINUTES)->toIso8601String(),
        ]])->header('Cache-Control', 'no-store, private');
    }

    /**
     * Zernio connections PRD P1: every channel connected through Zernio in the team's workspaces, by the CRM's network key,
     * for its billing and health lines.
     */
    public function zernioAccounts(Request $request): JsonResponse
    {
        try {
            $data = $request->validate(['workspace' => ['required', 'string', 'max:100']]);
        } catch (ValidationException $e) {
            return $this->refuse(422, 'validation', (string) collect($e->errors())->flatten()->first());
        }

        return response()->json(['data' => $this->managedChannels($data['workspace'])->map(fn (SocialAccount $c): array => [
            'zernio_account_id' => ZernioAccounts::accountId($c),
            'network' => ZernioAccounts::crmNetwork($c),
            'name' => (string) ($c->display_name ?: $c->username),
            'username' => $c->username,
            'connected_at' => $c->created_at?->toIso8601String(),
            'status' => $c->status->value,
        ])->values()])->header('Cache-Control', 'no-store, private');
    }

    /**
     * Zernio connections PRD P1: disconnects one Zernio account of the team. It is deleted at Zernio first (so its monthly
     * charge stops; a 404 there counts as done), then its channels here go the way Content > Channels removes one.
     */
    public function zernioDisconnect(Request $request, ZernioClient $zernio): JsonResponse
    {
        try {
            $data = $request->validate([
                'workspace' => ['required', 'string', 'max:100'],
                'zernio_account_id' => ['required', 'string', 'max:100'],
            ]);
        } catch (ValidationException $e) {
            return $this->refuse(422, 'validation', (string) collect($e->errors())->flatten()->first());
        }

        $channels = $this->managedChannels($data['workspace'])->filter(fn (SocialAccount $c): bool => ZernioAccounts::accountId($c) === $data['zernio_account_id'])->values();
        if ($channels->isEmpty()) {
            return $this->refuse(404, 'not_found');
        }

        $usedElsewhere = SocialAccount::query()
            ->whereNotIn('id', $channels->pluck('id'))
            ->where('platform_user_id', $data['zernio_account_id'])
            ->where(fn ($q) => $q->where('platform', Platform::ZernioLinkedInPage)->orWhere('meta->via', ZernioAccounts::VIA))
            ->exists();
        if (! $usedElsewhere && ZernioClient::configured()) {
            try {
                $response = $zernio->deleteAccount($data['zernio_account_id']);
            } catch (PlatformUnavailableException) {
                return $this->refuse(502, 'zernio_failed', 'Zernio did not answer. Try again in a minute.');
            }
            if ($response->failed() && $response->status() !== 404) {
                return $this->refuse(502, 'zernio_failed', 'Zernio did not disconnect the account. Try again in a minute.');
            }
        }

        try {
            $channels->each(fn (SocialAccount $c) => ZernioAccounts::removeLocal($c));
        } catch (QueueBusyException $e) {
            return $this->refuse(409, 'queue_busy', $e->getMessage());
        }

        return response()->json(['data' => ['disconnected' => true]])->header('Cache-Control', 'no-store, private');
    }

    /** @return Collection<int, SocialAccount> */
    private function managedChannels(string $crmWorkspace): Collection
    {
        $ids = CrmContent::workspaceIds($crmWorkspace);

        return $ids === [] ? new Collection : SocialAccount::query()
            ->whereIn('workspace_id', $ids)
            ->where(fn ($q) => $q->where('platform', Platform::ZernioLinkedInPage)->orWhere('meta->via', ZernioAccounts::VIA))
            ->orderBy('workspace_id')
            ->get()
            ->filter(fn (SocialAccount $c): bool => ZernioAccounts::managed($c))
            ->values();
    }

    /** 403 unknown_person, with the reason when the email already belongs to another Engine account (it is never moved). */
    private function unknownPerson(Workspace $workspace, ?string $email): JsonResponse
    {
        return CrmContent::heldElsewhere($workspace, $email)
            ? $this->refuse(403, 'unknown_person', 'This email already has its own Content account, so it cannot join this team here. Sign in with your team email, or ask Tantra support to move it.')
            : $this->refuse(403, 'unknown_person');
    }

    private function refuse(int $status, string $code, ?string $message = null): JsonResponse
    {
        return response()->json(array_filter(['error' => $code, 'message' => $message], fn ($v): bool => $v !== null), $status)->header('Cache-Control', 'no-store, private');
    }
}
