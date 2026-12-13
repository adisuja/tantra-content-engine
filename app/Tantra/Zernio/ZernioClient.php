<?php

declare(strict_types=1);

namespace App\Tantra\Zernio;

use App\Exceptions\PlatformUnavailableException;
use App\Exceptions\Social\ErrorCategory;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * tantra: the few Zernio API calls the Engine makes (PRD 10.4). The key comes
 * from config('tantra.zernio.key') and never reaches the browser or the database.
 */
class ZernioClient
{
    public static function configured(): bool
    {
        return filled(config('tantra.zernio.key'));
    }

    /** @return list<array<string, mixed>> */
    public function accounts(): array
    {
        return array_values((array) ($this->send('get', '/accounts')->json('accounts') ?? []));
    }

    /**
     * One account by its id: GET /accounts with `search` (a 24-character hex
     * value matches only that account) and status counts, which say whether it
     * needs a reconnect.
     */
    public function account(string $accountId): Response
    {
        return $this->send('get', '/accounts?'.http_build_query(['search' => $accountId, 'includeStatusCounts' => 'true']), allowFailure: true);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function createPost(array $payload, string $idempotencyKey): Response
    {
        return $this->send('post', '/posts', $payload, ['Idempotency-Key' => $idempotencyKey], allowFailure: true);
    }

    public function getPost(string $postId): Response
    {
        return $this->send('get', "/posts/{$postId}", allowFailure: true);
    }

    /**
     * One page of the published LinkedIn posts made through Zernio, newest first,
     * each with `platforms[]` (accountId, platformPostUrl, publishedAt), and
     * `pagination` {page, pages}.
     */
    public function publishedLinkedInPosts(int $page, int $limit = 50): Response
    {
        return $this->send('get', '/posts?'.http_build_query(['platform' => 'linkedin', 'status' => 'published', 'page' => $page, 'limit' => $limit]), allowFailure: true);
    }

    /** One LinkedIn post's numbers by URN: impressions, reach, likes, comments, shares, clicks. */
    public function linkedInPostAnalytics(string $accountId, string $urn): Response
    {
        return $this->send('get', "/accounts/{$accountId}/linkedin-post-analytics?".http_build_query(['urn' => $urn]), allowFailure: true);
    }

    /**
     * Page totals for a LinkedIn organization over a date range (at most 89 days,
     * follower numbers end two days ago).
     *
     * @param  list<string>  $metrics
     */
    public function linkedInOrgTotals(string $accountId, string $from, string $to, array $metrics): Response
    {
        return $this->send('get', '/analytics/linkedin/org-aggregate-analytics?'.http_build_query([
            'accountId' => $accountId, 'fromDate' => $from, 'toDate' => $to,
            'metrics' => implode(',', $metrics), 'metricType' => 'total_value',
        ]), allowFailure: true);
    }

    /**
     * The comments under one of the page's LinkedIn posts, each with its replies
     * nested and `from.isOwner` set on the page's own (Spike S6, 2026-11-12).
     *
     * @return list<array<string, mixed>>
     */
    public function linkedInComments(string $accountId, string $urn): array
    {
        $response = $this->send('get', '/inbox/comments/'.rawurlencode($urn).'?'.http_build_query(['accountId' => $accountId, 'limit' => 100]), allowFailure: true);

        return $response->successful() ? array_values((array) $response->json('comments')) : [];
    }

    /**
     * Comment on the page's post as the page, or reply in a comment's thread when
     * $commentUrn is given (urn:li:comment:(<post urn>,<comment id>)).
     */
    public function commentAsPage(string $accountId, string $urn, ?string $commentUrn, string $message, string $idempotencyKey): Response
    {
        return $this->send('post', '/inbox/comments/'.rawurlencode($urn), array_filter([
            'accountId' => $accountId,
            'message' => $message,
            'commentId' => $commentUrn,
        ]), ['Idempotency-Key' => $idempotencyKey], allowFailure: true);
    }

    /** The composite id LinkedIn and Zernio use for a comment on a post. */
    public static function commentUrn(string $postUrn, string $commentId): string
    {
        return str_starts_with($commentId, 'urn:li:comment:') ? $commentId : "urn:li:comment:({$postUrn},{$commentId})";
    }

    public function retryPost(string $postId): Response
    {
        return $this->send('post', "/posts/{$postId}/retry", [], allowFailure: true);
    }

    /**
     * The profile tagged with this externalId (one per Engine workspace, 'tce-<workspace id>'), or null.
     *
     * @return array<string, mixed>|null
     */
    public function profileByExternalId(string $externalId): ?array
    {
        $found = collect((array) ($this->send('get', '/profiles?'.http_build_query(['externalId' => $externalId]))->json('profiles') ?? []))
            ->first(fn ($p): bool => is_array($p) && ($p['externalId'] ?? null) === $externalId);

        return is_array($found) ? $found : null;
    }

    /** POST /profiles {name, externalId}: 201 with `profile`, or 409 when the name or the externalId is taken. */
    public function createProfile(string $name, string $externalId): Response
    {
        return $this->send('post', '/profiles', ['name' => $name, 'externalId' => $externalId], allowFailure: true);
    }

    /**
     * The hosted connect link for one network into one profile, with Tantra's welcome screen. Zernio sends the
     * person back to $redirectUrl with `connected`, `accountId` and `username`, or with `error`.
     */
    public function connectUrl(string $platform, string $profileId, string $redirectUrl): string
    {
        $query = array_filter([
            'profileId' => $profileId,
            'redirect_url' => $redirectUrl,
            'welcome' => 'true',
            'brandName' => 'Tantra',
            'logoUrl' => config('tantra.zernio.logo_url'),
        ], fn ($value): bool => filled($value));

        $url = $this->send('get', '/connect/'.rawurlencode($platform).'?'.http_build_query($query))->json('authUrl');
        if (! is_string($url) || ! str_starts_with($url, 'https://')) {
            throw new PlatformUnavailableException('Zernio answered without a connect link.');
        }

        return $url;
    }

    /**
     * Every account in one profile.
     *
     * @return list<array<string, mixed>>
     */
    public function accountsForProfile(string $profileId): array
    {
        return array_values(array_filter(
            (array) ($this->send('get', '/accounts?'.http_build_query(['profileId' => $profileId]))->json('accounts') ?? []),
            'is_array',
        ));
    }

    /** DELETE /accounts/{id}: disconnects the account and stops its billing. A 404 means it is gone already. */
    public function deleteAccount(string $accountId): Response
    {
        return $this->send('delete', '/accounts/'.rawurlencode($accountId), allowFailure: true);
    }

    /** Health of every account in one profile: can post, token valid, needs reconnect, issues. */
    public function health(string $profileId): Response
    {
        return $this->send('get', '/accounts/health?'.http_build_query(['profileId' => $profileId]), allowFailure: true);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $headers
     */
    private function send(string $method, string $path, array $payload = [], array $headers = [], bool $allowFailure = false): Response
    {
        $key = (string) config('tantra.zernio.key');
        if ($key === '') {
            throw new ZernioPublishException('Zernio key missing. Add ZERNIO_API_KEY on the server.', ErrorCategory::Permission);
        }

        try {
            $response = $this->request($key, $headers)->{$method}(rtrim((string) config('tantra.zernio.url'), '/').$path, in_array($method, ['get', 'delete'], true) ? null : $payload);
        } catch (ConnectionException $e) {
            throw new PlatformUnavailableException('Zernio is unreachable: '.$e->getMessage());
        }

        if (! $allowFailure && $response->failed()) {
            throw ZernioPublishException::fromApiResponse($response);
        }

        return $response;
    }

    /** @param array<string, string> $headers */
    private function request(string $key, array $headers): PendingRequest
    {
        return Http::withToken($key)->acceptJson()->asJson()->timeout(60)->withHeaders($headers);
    }
}
