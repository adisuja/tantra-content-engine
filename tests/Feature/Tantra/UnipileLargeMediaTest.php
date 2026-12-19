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

it('sends a large carousel as multipart in the documented v2 shape: indexed files, bracket keys, title under specifics', function () {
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
            && $parts->has('attachments[0]') && $parts->get('attachments[0]')['filename'] === 'carousel.pdf'
            && strlen((string) $parts->get('attachments[0]')['contents']) === UnipileClient::JSON_MEDIA_MAX_BYTES + 10
            && $parts->get('text')['contents'] === 'Six reminder timings'
            && $parts->get('specifics[linkedin][document_title]')['contents'] === 'Six reminder timings'
            && ! $parts->has('document_title') && ! $parts->has('attachments')
            && $r->hasHeader('X-API-KEY', 'k');
    });
});

it('sends several large images as attachments[0], attachments[1], ... each with its own name and type', function () {
    $big = str_repeat('J', 2_000_000);
    app(UnipileClient::class)->createPost('acc_nelbin', [
        'text' => 'Two pictures',
        'attachments' => [
            ['bytes' => $big, 'size' => strlen($big), 'content_type' => 'image/jpeg', 'filename' => 'p1.jpg'],
            ['bytes' => $big, 'size' => strlen($big), 'content_type' => 'image/png', 'filename' => 'p2.png'],
        ],
    ]);

    Http::assertSent(function (Request $r): bool {
        $parts = collect($r->data())->keyBy('name');

        return $r->isMultipart()
            && $parts->get('attachments[0]')['filename'] === 'p1.jpg' && $parts->get('attachments[1]')['filename'] === 'p2.png'
            && ($parts->get('attachments[1]')['headers']['Content-Type'] ?? null) === 'image/png'
            && $parts->count() === 3;
    });
});

it('puts the document title under specifics.linkedin in the JSON body too', function () {
    app(UnipileClient::class)->createPost('acc_nelbin', [
        'text' => 'A small PDF',
        'document_title' => 'Small deck',
        'attachments' => [['bytes' => '%PDF-1.4', 'size' => 8, 'content_type' => 'application/pdf', 'filename' => 'd.pdf']],
    ]);

    Http::assertSent(fn (Request $r): bool => ! $r->isMultipart()
        && $r['specifics'] === ['linkedin' => ['document_title' => 'Small deck']]
        && ! isset($r['document_title']));
});

it('sends a carousel under 3 MB as multipart too (18 Dec failure at about 2.5 MB)', function () {
    $pdf = str_repeat('P', 2_500_000);
    app(UnipileClient::class)->createPost('acc_nelbin', [
        'text' => 'Run a webinar funnel first',
        'document_title' => 'Run a webinar funnel first',
        'attachments' => [['bytes' => $pdf, 'size' => strlen($pdf), 'content_type' => 'application/pdf', 'filename' => 'carousel.pdf']],
    ]);

    Http::assertSent(fn (Request $r): bool => $r->isMultipart() && collect($r->data())->keyBy('name')->has('attachments[0]'));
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

it('keeps an empty text for a media only post, as Unipile requires, in JSON and multipart', function () {
    app(UnipileClient::class)->createPost('acc_nelbin', [
        'text' => '',
        'attachments' => [['bytes' => 'GIF89a', 'size' => 6, 'content_type' => 'image/gif', 'filename' => 'a.gif']],
    ]);
    Http::assertSent(fn (Request $r): bool => ! $r->isMultipart() && array_key_exists('text', $r->data()) && $r['text'] === '');

    expect(UnipileClient::formFields(['text' => '', 'account_id' => 'acc']))->toHaveKey('text')
        ->and(UnipileClient::formFields(['text' => '', 'account_id' => 'acc'])['text'])->toBe('');
});
