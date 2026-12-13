<?php

declare(strict_types=1);

namespace App\Tantra\Http\Controllers;

use App\Enums\SocialAccount\Platform;
use App\Enums\SocialAccount\Status;
use App\Http\Controllers\Controller;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Tantra\Zernio\ZernioAccounts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * tantra: Zernio's post.published / post.failed / post.partial events (PRD 10.4
 * step 6), and account.disconnected (Zernio connections PRD, P1). Verified with X-Zernio-Signature (HMAC-SHA256 of the raw body). The
 * event is recorded on the Engine post; the publish job, which reads the same
 * Zernio post on its next attempt, settles the publication.
 */
class ZernioWebhookController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $secret = (string) config('tantra.zernio.webhook_secret');
        $expected = hash_hmac('sha256', $request->getContent(), $secret);

        if ($secret === '' || ! hash_equals($expected, (string) $request->header('X-Zernio-Signature'))) {
            return response()->json(['message' => 'Invalid signature'], 400);
        }

        $event = (string) $request->input('event');

        if ($event === 'account.disconnected') {
            return $this->accountDisconnected($request);
        }

        $zernioPostId = (string) $request->input('post.id');

        if (! in_array($event, ['post.published', 'post.failed', 'post.partial'], true) || $zernioPostId === '') {
            return response()->json(['ok' => true]);
        }

        $post = Post::query()->where('meta->zernio_post_id', $zernioPostId)->first();
        if ($post === null) {
            return response()->json(['ok' => true]);
        }

        $target = collect((array) $request->input('post.platforms'))->first() ?? [];
        $post->forceFill(['meta' => [...((array) $post->meta), 'zernio_event' => array_filter([
            'event' => $event,
            'event_id' => (string) $request->header('X-Zernio-Event-Id'),
            'url' => $target['publishedUrl'] ?? null,
            'error' => $target['error'] ?? null,
            'at' => now()->toIso8601String(),
        ])]])->saveQuietly();

        Log::info('Zernio webhook', ['post_id' => $post->id, 'event' => $event]);

        return response()->json(['ok' => true]);
    }

    /**
     * The Zernio connections PRD (2026-12-13, P1): an account that stopped working or was removed marks its channels
     * disconnected, so scheduling stops and the owner is told. A repeat of the event changes nothing.
     */
    private function accountDisconnected(Request $request): JsonResponse
    {
        $accountId = (string) $request->input('account.accountId');
        if ($accountId === '') {
            return response()->json(['ok' => true]);
        }

        $reason = trim((string) $request->input('account.reason'));
        $channels = SocialAccount::query()
            ->where('platform_user_id', $accountId)
            ->where(fn ($q) => $q->where('platform', Platform::ZernioLinkedInPage)->orWhere('meta->via', ZernioAccounts::VIA))
            ->get()
            ->filter(fn (SocialAccount $channel): bool => ZernioAccounts::managed($channel) && $channel->status === Status::Connected);

        foreach ($channels as $channel) {
            $channel->markAsDisconnected($reason !== '' ? 'Zernio: '.$reason : 'This channel was disconnected in Zernio. Connect it again.');
        }

        Log::info('Zernio webhook', ['event' => 'account.disconnected', 'channels' => $channels->count()]);

        return response()->json(['ok' => true]);
    }
}
