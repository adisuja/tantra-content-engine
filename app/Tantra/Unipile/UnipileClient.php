<?php

declare(strict_types=1);

namespace App\Tantra\Unipile;

use App\Exceptions\PlatformUnavailableException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * tantra: Unipile V2 for team engagement (PRD 10.5): read a post, react,
 * comment, reply in a comment's thread, list comments. Server side only; the
 * key is config('tantra.unipile.key'), sent as X-API-KEY.
 */
class UnipileClient
{
    public static function configured(): bool
    {
        return filled(config('tantra.unipile.key')) && filled(config('tantra.unipile.dsn'));
    }

    /** @return list<array<string, mixed>> */
    public function accounts(): array
    {
        $response = $this->get('/accounts');

        return array_values((array) ($response->json('data') ?? $response->json('items') ?? []));
    }

    /** Unipile's own id for a LinkedIn post, from a native id (ugcPost:..., activity:...) or a URN. */
    public function postId(string $accountId, string $nativeId): ?string
    {
        $native = preg_replace('/^urn:li:/', '', $nativeId);
        $response = $this->get("/{$accountId}/posts/".rawurlencode((string) $native), allowFailure: true);

        return $response->successful() ? ((string) $response->json('id') ?: null) : null;
    }

    /**
     * A post as Unipile sees it through its author's account: reactions_counter,
     * comments_counter, reposts_counter. No impressions (Spike S2).
     *
     * @return array<string, mixed>|null
     */
    public function postDetails(string $accountId, string $nativeId): ?array
    {
        $native = preg_replace('/^urn:li:/', '', $nativeId);
        $response = $this->get("/{$accountId}/posts/".rawurlencode((string) $native), allowFailure: true);

        return $response->successful() ? (array) $response->json() : null;
    }

    /**
     * tantra: save (bookmark) a post as the account, the way LinkedIn's own Save button does. Unipile has no Save route, so this
     * goes through its raw LinkedIn route (POST /{account}/linkedin/) to voyagerFeedDashSaveStates with a `saved` patch.
     * LinkedIn answers 200 (or 204) with an empty body; the save state reads back as {"saved": true} (Adi 2026-11-30).
     */
    public function savePost(string $accountId, string $activityUrn, bool $saved = true): Response
    {
        return $this->post("/{$accountId}/linkedin/", [
            'method' => 'POST',
            'url' => 'https://www.linkedin.com/voyager/api/voyagerFeedDashSaveStates/'.rawurlencode("urn:li:fsd_saveState:(SAVE,{$activityUrn})"),
            'bypass_url_encoding' => true,
            'headers' => ['x-restli-protocol-version' => '2.0.0'],
            'body' => ['patch' => ['$set' => ['saved' => $saved]]],
        ]);
    }

    /** Whether the account has the post saved (the same save state, read back), or null when LinkedIn does not say. */
    public function isSaved(string $accountId, string $activityUrn): ?bool
    {
        $response = $this->send('post', "/{$accountId}/linkedin/", [
            'method' => 'GET',
            'url' => 'https://www.linkedin.com/voyager/api/voyagerFeedDashSaveStates/'.rawurlencode("urn:li:fsd_saveState:(SAVE,{$activityUrn})"),
            'bypass_url_encoding' => true,
            'headers' => ['x-restli-protocol-version' => '2.0.0'],
        ], true);
        $saved = $response->successful() ? $response->json('data.saved') : null;

        return is_bool($saved) ? $saved : null;
    }

    /**
     * The activity URN behind a post: Unipile's post id is base64 of ["activity:N"], and a share URL carries "activity-N".
     */
    public static function activityUrn(?string $unipilePostId, ?string $fallback = null): ?string
    {
        foreach ([(string) base64_decode((string) $unipilePostId, true), (string) $unipilePostId, (string) $fallback] as $candidate) {
            if (preg_match('/activity[:-](\d{10,})/', $candidate, $m)) {
                return "urn:li:activity:{$m[1]}";
            }
        }

        return null;
    }

    public function react(string $accountId, string $postId, string $reaction = 'linkedin_like'): Response
    {
        return $this->post("/{$accountId}/posts/{$postId}/reactions", ['reaction' => $reaction]);
    }

    /** Delete a post of the account (v2 DELETE /{account}/posts/{post}); the response comes back whatever its status (D33). */
    public function deletePost(string $accountId, string $postId): Response
    {
        return $this->send('delete', "/{$accountId}/posts/".rawurlencode($postId), null, true);
    }

    /** @return string the new comment's id */
    public function comment(string $accountId, string $postId, string $text): string
    {
        return (string) $this->post("/{$accountId}/posts/{$postId}/comments", ['text' => $text])->json('id');
    }

    /** @return string the reply's id */
    public function reply(string $accountId, string $postId, string $commentId, string $text): string
    {
        return (string) $this->post("/{$accountId}/posts/{$postId}/comments/{$commentId}", ['text' => $text])->json('id');
    }

    /** @return array<string, mixed>|null the account's own LinkedIn profile (users/me is rate limited) */
    public function me(string $accountId): ?array
    {
        return $this->profile($accountId)['data'];
    }

    /**
     * The account's own LinkedIn profile with the HTTP status, so a disconnected
     * account (401) can be told from a busy one (429).
     *
     * @return array{status: int, data: array<string, mixed>|null}
     */
    public function profile(string $accountId): array
    {
        $response = $this->get("/{$accountId}/users/me", allowFailure: true);

        return ['status' => $response->status(), 'data' => $response->successful() ? (array) $response->json() : null];
    }

    /**
     * One page of the account's own LinkedIn posts, newest first (GET users/me/posts),
     * each with reactions_counter, comments_counter, reposts_counter and
     * analytics.impressions_counter, plus the cursor of the next page. Failures come
     * back as the response, so Insights can tell a busy account from a dropped one.
     * A timeout (seconds) shortens the wait for a caller that must not hold a publish up.
     */
    public function ownPosts(string $accountId, int $limit = 50, ?string $cursor = null, ?int $timeout = null): Response
    {
        $query = http_build_query(array_filter(['limit' => $limit, 'cursor' => $cursor], fn ($value): bool => $value !== null && $value !== ''));

        return $this->send('get', "/{$accountId}/users/me/posts?{$query}", null, true, $timeout);
    }

    /**
     * One page of another member's LinkedIn posts read through this account (GET users/{id}/posts), for a teammate
     * whose own session is gone: reactions, comments and reposts come back; impressions only to the author.
     */
    public function userPosts(string $accountId, string $userId, int $limit = 50, ?string $cursor = null): Response
    {
        $query = http_build_query(array_filter(['limit' => $limit, 'cursor' => $cursor], fn ($value): bool => $value !== null && $value !== ''));

        return $this->get("/{$accountId}/users/".rawurlencode($userId)."/posts?{$query}", allowFailure: true);
    }

    /** @return array<string, mixed>|null a member's LinkedIn profile (handle or id) read through this account */
    public function userProfile(string $accountId, string $identifier): ?array
    {
        $response = $this->get("/{$accountId}/users/".rawurlencode($identifier), allowFailure: true);

        return $response->successful() ? (array) $response->json() : null;
    }

    /** Update the connected account's own LinkedIn profile (PATCH users/me); true when Unipile accepted it. */
    public function updateProfile(string $accountId, array $fields): bool
    {
        return $this->send('patch', "/{$accountId}/users/me", $fields, true)->successful();
    }

    /** The LinkedIn member id of the account itself, to tell its own comments apart. */
    public function ownId(string $accountId): ?string
    {
        $response = $this->get("/{$accountId}/users/me", allowFailure: true);

        return $response->successful() ? ((string) ($response->json('provider_id') ?? $response->json('id')) ?: null) : null;
    }

    /** @return list<array<string, mixed>> */
    public function comments(string $accountId, string $postId, int $limit = 100): array
    {
        return array_values((array) ($this->get("/{$accountId}/posts/{$postId}/comments?limit={$limit}")->json('data') ?? []));
    }

    /** @return list<array<string, mixed>> the replies under one comment */
    public function replies(string $accountId, string $postId, string $commentId): array
    {
        $response = $this->get("/{$accountId}/posts/{$postId}/comments/{$commentId}/replies", allowFailure: true);

        return $response->successful() ? array_values((array) ($response->json('data') ?? [])) : [];
    }

    /**
     * Every account, and whether the list is known to be complete. Unipile v2
     * pages with `has_more` but takes no cursor, so a list that says there is
     * more is never used to mark anything disconnected.
     *
     * @return array{items: list<array<string, mixed>>, complete: bool}
     */
    public function allAccounts(): array
    {
        $response = $this->get('/accounts?limit=250');

        return [
            'items' => array_values((array) ($response->json('data') ?? $response->json('items') ?? [])),
            'complete' => $response->json('has_more') !== true,
        ];
    }

    /**
     * Create a post on the account (v2 POST /{account}/posts). HTTP failures come
     * back as the response and connection failures as the exception, so the
     * publisher can tell "never sent" from "maybe posted".
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws ConnectionException
     */
    /**
     * Media above this many raw bytes goes as multipart (base64 adds a third; Unipile caps JSON bodies).
     * 19 Dec 2026: 3 MB was too high: Adithya's carousel under 3 MB still failed on 18 Dec with "The body of the request
     * exceeded the allowed size limit". Multipart is Unipile's documented shape for files, so everything but small media
     * (a GIF, a small picture) goes that way.
     */
    public const int JSON_MEDIA_MAX_BYTES = 500_000;

    public function createPost(string $accountId, array $payload): Response
    {
        if (! self::configured()) {
            throw new RuntimeException('LinkedIn publishing is not set up on the server.');
        }

        $url = rtrim((string) config('tantra.unipile.dsn'), '/')."/{$accountId}/posts";
        $payload = self::v2PostBody($payload);
        $attachments = (array) ($payload['attachments'] ?? []);
        $raw = array_sum(array_map(fn (array $a): int => (int) ($a['size'] ?? strlen((string) ($a['bytes'] ?? ''))), $attachments));

        // 17 Dec 2026: an 8 page carousel as base64 JSON is over Unipile's body limit ("Use multipart body to send
        // larger files"). Large media goes as multipart/form-data, in the shape Unipile documents for v2 (API usage,
        // Sending Files): files as indexed parts attachments[0], attachments[1], ... and nested fields as bracket keys
        // (specifics[linkedin][document_title]). Everything else keeps the JSON body that works today.
        if ($raw > self::JSON_MEDIA_MAX_BYTES) {
            $request = Http::withHeaders(['X-API-KEY' => (string) config('tantra.unipile.key')])->acceptJson()->timeout(240)->asMultipart();
            foreach (array_values($attachments) as $i => $a) {
                $request = $request->attach("attachments[{$i}]", (string) $a['bytes'], (string) $a['filename'], ['Content-Type' => (string) $a['content_type']]);
            }

            return $request->post($url, self::formFields(Arr::except($payload, ['attachments'])));
        }

        if ($attachments !== []) {
            $payload['attachments'] = array_map(fn (array $a): array => [
                'content' => base64_encode((string) $a['bytes']),
                'content_type' => (string) $a['content_type'],
                'filename' => (string) $a['filename'],
            ], $attachments);
        }

        return $this->request()->timeout(180)->post($url, $payload);
    }

    /**
     * The v2 Create a Post body: the document title lives in specifics.linkedin.document_title (v1 took it top level),
     * and empty values are dropped.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function v2PostBody(array $payload): array
    {
        $title = $payload['document_title'] ?? null;
        unset($payload['document_title']);
        if (is_string($title) && trim($title) !== '') {
            $payload['specifics']['linkedin']['document_title'] = mb_substr(trim($title), 0, 58);
        }

        // text is required by Unipile even for a media only post (an empty string then), so it is never dropped.
        return array_filter($payload, fn ($v, $k): bool => $k === 'text' || ($v !== null && $v !== '' && $v !== []), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Flattens nested fields into multipart form names with bracket keys (specifics[linkedin][document_title]).
     * Booleans go as true or false.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, string>
     */
    public static function formFields(array $fields, string $prefix = ''): array
    {
        $out = [];
        foreach ($fields as $key => $value) {
            $name = $prefix === '' ? (string) $key : "{$prefix}[{$key}]";
            if ($value === null || ($value === '' && $name !== 'text')) {
                continue;
            }
            if (is_array($value)) {
                $out += self::formFields($value, $name);

                continue;
            }
            $out[$name] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }

        return $out;
    }

    /**
     * One account's state, from the list: connected or disconnected.
     *
     * @param  array<string, mixed>  $account
     */
    public static function statusOf(array $account): string
    {
        $raw = is_string($account['status'] ?? null) ? $account['status'] : (string) data_get($account, 'sources.0.status', '');

        return in_array(strtoupper($raw), ['OK', 'RUNNING', 'CONNECTED', 'CREATION_SUCCESS', 'RECONNECTED', 'SYNC_SUCCESS'], true) ? 'connected' : 'disconnected';
    }

    private function get(string $path, bool $allowFailure = false): Response
    {
        return $this->send('get', $path, null, $allowFailure);
    }

    /** @param array<string, mixed> $body */
    private function post(string $path, array $body): Response
    {
        return $this->send('post', $path, $body, false);
    }

    /** @param array<string, mixed>|null $body */
    private function send(string $method, string $path, ?array $body, bool $allowFailure, ?int $timeout = null): Response
    {
        if (! self::configured()) {
            throw new RuntimeException('Unipile is not configured (UNIPILE_DSN, UNIPILE_API_KEY).');
        }

        try {
            $request = $timeout === null ? $this->request() : $this->request()->timeout($timeout)->connectTimeout(min($timeout, 3));
            $response = $request->{$method}(rtrim((string) config('tantra.unipile.dsn'), '/').$path, $body);
        } catch (ConnectionException $e) {
            throw new PlatformUnavailableException('Unipile is unreachable: '.$e->getMessage());
        }

        if (! $allowFailure && $response->failed()) {
            throw new UnipileException($response);
        }

        return $response;
    }

    private function request(): PendingRequest
    {
        return Http::withHeaders(['X-API-KEY' => (string) config('tantra.unipile.key')])->acceptJson()->asJson()->timeout(45);
    }
}
