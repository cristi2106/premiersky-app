<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * One way to serve every PDF in the app (quote, contract, signed contract,
 * and the client's copies on /sign/{token}).
 *
 * Defaults to Content-Disposition: attachment, so a tap on "Download" saves
 * the file instead of opening it in a viewer with no way out. That matters
 * most in the iOS home-screen app, where an inline PDF has no share button
 * or Done button. A preview link asks for ?view=1 to get it inline.
 *
 * File names only ever carry the document kind and our reference number:
 * never an operator, tail or client name.
 */
class PdfResponse
{
    public static function filename(string $kind, ?string $reference, bool $signed = false): string
    {
        // "12-2026/02" -> "12-2026-02". Anything outside A-Z, 0-9 becomes a
        // dash, so the name is the same in every browser and share target.
        $ref = trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', (string) $reference), '-');

        return implode('-', array_filter(['Premier-Sky', $kind, $ref, $signed ? 'signed' : null])).'.pdf';
    }

    /** Raw PDF bytes, e.g. from dompdf. */
    public static function make(string $bytes, string $filename, ?Request $request = null): Response
    {
        return response($bytes, 200, self::headers($filename, $request));
    }

    /** A stored PDF, streamed from disk. */
    public static function fromDisk(string $disk, string $path, string $filename, ?Request $request = null): StreamedResponse
    {
        return Storage::disk($disk)->response($path, $filename, self::headers($filename, $request));
    }

    public static function headers(string $filename, ?Request $request = null): array
    {
        $request ??= request();
        $disposition = $request->boolean('view') ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT;

        return [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition($disposition, $filename),
            // Never kept by the browser cache or any service worker / proxy:
            // each tap fetches the current file.
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            // Lets the Share button read the file name from a fetch().
            'Access-Control-Expose-Headers' => 'Content-Disposition',
        ];
    }
}
