<?php

declare(strict_types=1);

use App\Tantra\Unipile\UnipileClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

// 17 Dec 2026: Nelbin's 8 page carousel failed with "The body of the request exceeded the allowed size limit. Use
// multipart body to send larger files." Large media goes as multipart/form-data; small media keeps the JSON body.

beforeEach(function () {
    Http::preventStrayRequests();
    config(['tantra.unipile.dsn' => 'https://unipile.test/v2', 'tantra.unipile.key' => 'k']);
    Http::fake(['unipile.test/v2/acc_nelbin/posts' => Http::response(['id' => '7600', 'share_url' => 'https://www.linkedin.com/feed/update/urn:li:activity:7600'], 201)]);
});

it('sends a large carousel as multipart with every file and the text', function () {
    $pdf = str_repeat('P', UnipileClient::JSON_MEDIA_MAX_BYTES + 10);
    $response = app(UnipileClient::class)->createPost('acc_nelbin', [
        'text' => 'Six reminder timings',
        'document_title' => 'Six reminder timings',
        'attachments' => [['bytes' => $pdf, 'size' => strlen($pdf), 'content_type' => 'application/pdf', 'filename' => 'carousel.pdf']],
    ]);

    expect($response->json('id'))->toBe('7600');
    Http::assertSent(function (Request $r): bool {
        $parts = collect($r->data())->keyBy('name');

        return $r->isMultipart()
            && $parts->has('attachments') && $parts->get('attachments')['filename'] === 'carousel.pdf'
            && strlen((string) $parts->get('attachments')['contents']) === UnipileClient::JSON_MEDIA_MAX_BYTES + 10
            && $parts->get('text')['contents'] === 'Six reminder timings'
            && $parts->get('document_title')['contents'] === 'Six reminder timings'
            && $r->hasHeader('X-API-KEY', 'k');
    });
});

it('keeps small media as the JSON body with base64 files, as before', function () {
    app(UnipileClient::class)->createPost('acc_nelbin', [
        'text' => 'A GIF post',
        'attachments' => [['bytes' => 'GIF89a', 'size' => 6, 'content_type' => 'image/gif', 'filename' => 'a.gif']],
    ]);

    Http::assertSent(fn (Request $r): bool => ! $r->isMultipart()
        && $r['text'] === 'A GIF post'
        && $r['attachments'][0] === ['content' => base64_encode('GIF89a'), 'content_type' => 'image/gif', 'filename' => 'a.gif']);
});
