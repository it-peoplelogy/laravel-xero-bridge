<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Peoplelogy\XeroBridge\Exceptions\XeroBridgeException;
use Peoplelogy\XeroBridge\Facades\XeroBridge;

beforeEach(fn () => connection());

function attachmentList(): array
{
    return ['Attachments' => [
        ['AttachmentID' => 'att-1', 'FileName' => 'Receipt.jpg', 'MimeType' => 'image/jpeg', 'ContentLength' => 10],
        ['AttachmentID' => 'att-2', 'FileName' => 'E-Invoice INV-0001.pdf', 'MimeType' => 'application/pdf', 'ContentLength' => 8],
    ]];
}

it('lists an invoice\'s attachments', function () {
    Http::fake(['api.xero.com/*' => Http::response(attachmentList())]);

    $list = XeroBridge::invoices()->attachments('inv-1');

    expect($list)->toHaveCount(2)
        ->and($list[1]['FileName'])->toBe('E-Invoice INV-0001.pdf');

    Http::assertSent(fn (Request $r) => str_ends_with(parse_url($r->url(), PHP_URL_PATH), 'Invoices/inv-1/Attachments'));
});

it('answers an empty list for an invoice with none', function () {
    Http::fake(['api.xero.com/*' => Http::response(['Attachments' => []])]);

    expect(XeroBridge::invoices()->attachments('inv-1'))->toBe([]);
});

it('fetches one by file name, asking for it by its own type', function () {
    Http::fake([
        'api.xero.com/api.xro/2.0/Invoices/inv-1/Attachments/att-2*' => Http::response('%PDF-1.7', 200, ['Content-Type' => 'application/pdf']),
        'api.xero.com/*' => Http::response(attachmentList()),
    ]);

    $file = XeroBridge::invoices()->attachment('inv-1', 'e-invoice inv-0001.PDF');

    expect($file)->toBe([
        'attachment_id' => 'att-2',
        'file_name' => 'E-Invoice INV-0001.pdf',
        'mime_type' => 'application/pdf',
        'content' => '%PDF-1.7',
    ]);

    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'Attachments/att-2')
        && $r->header('Accept')[0] === 'application/pdf');
});

it('fetches one by its AttachmentID', function () {
    Http::fake([
        'api.xero.com/api.xro/2.0/Invoices/inv-1/Attachments/att-1*' => Http::response('JPEG', 200, ['Content-Type' => 'image/jpeg']),
        'api.xero.com/*' => Http::response(attachmentList()),
    ]);

    expect(XeroBridge::invoices()->attachment('inv-1', 'att-1')['content'])->toBe('JPEG');
});

it('says so when the invoice has no such attachment', function () {
    Http::fake(['api.xero.com/*' => Http::response(attachmentList())]);

    expect(fn () => XeroBridge::invoices()->attachment('inv-1', 'missing.pdf'))
        ->toThrow(XeroBridgeException::class, 'has no attachment [missing.pdf]');
});

it('refuses an identifier with a slash before calling Xero', function () {
    expect(fn () => XeroBridge::invoices()->attachments('INV/0001'))->toThrow(XeroBridgeException::class);

    Http::assertNothingSent();
});
