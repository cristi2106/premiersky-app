<?php

namespace App\Http\Controllers;

use App\Models\ContractSignatureRequest as SignatureRequest;
use App\Services\ContractDocument;
use App\Services\ContractSigningService;
use App\Support\PdfResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The public, no-login /sign/{token} pages.
 *
 * Isolation rule: everything here is resolved from the token to ONE
 * ContractSignatureRequest row and rendered from its frozen snapshot. This
 * controller never loads the Contract model, its relations, or anything
 * admin-side, and never renders through Inertia (so no shared props leak).
 */
class PublicSigningController extends Controller
{
    /** Largest accepted signature PNG (decoded bytes). */
    private const MAX_SIGNATURE_BYTES = 512 * 1024;

    public function __construct(private readonly ContractSigningService $signing) {}

    public function show(string $token): Response
    {
        $request = $this->resolve($token);

        if (! $request) {
            return $this->statePage('invalid', null, $token);
        }

        if ($request->status === SignatureRequest::STATUS_SIGNED) {
            // A short window to download the signed copy, then closed for good.
            return $request->signedLinkIsOpen()
                ? $this->statePage('signed', $request, $token)
                : $this->statePage('closed', null, $token);
        }

        if ($request->status !== SignatureRequest::STATUS_SENT && $request->status !== SignatureRequest::STATUS_VIEWED) {
            return $this->statePage($request->status, $request, $token);
        }

        $this->signing->recordView($request);

        $doc = $request->snapshotData();

        return $this->secure(response()->view('signing.show', [
            'token' => $token,
            'doc' => $doc,
            'documentId' => $request->documentId(),
            'expiresAt' => $request->expires_at,
            'termsParagraphs' => ContractDocument::termsParagraphs($doc['terms_text'] ?? null),
        ]));
    }

    public function sign(Request $httpRequest, string $token): Response|RedirectResponse
    {
        $request = $this->resolve($token);

        if (! $request || ! $request->isActive()) {
            return redirect()->route('signing.show', $token);
        }

        $data = $httpRequest->validate([
            'agree' => ['accepted'],
            'signer_name' => ['required', 'string', 'min:2', 'max:120'],
            'signature' => ['required', 'string', 'max:'.(int) ceil(self::MAX_SIGNATURE_BYTES * 4 / 3 + 64)],
        ], [
            'agree.accepted' => __('signing.errors.agree'),
            'signer_name.required' => __('signing.errors.name'),
            'signer_name.min' => __('signing.errors.name'),
            'signature.required' => __('signing.errors.signature'),
            'signature.max' => __('signing.errors.signature_too_large'),
        ]);

        $png = $this->decodeSignature($data['signature']);

        try {
            $this->signing->sign(
                $request,
                trim(preg_replace('/\s+/u', ' ', $data['signer_name'])),
                $png,
                $httpRequest->ip(),
                $httpRequest->userAgent(),
            );
        } catch (RuntimeException) {
            // Raced with expiry/cancel/another submit — show whatever state it's in now.
            return redirect()->route('signing.show', $token);
        }

        return redirect()->route('signing.show', $token);
    }

    /** Unsigned PDF, rendered from the frozen snapshot. */
    public function pdf(string $token): Response
    {
        $request = $this->resolve($token);
        abort_unless($request && $request->isActive(), 404);

        $doc = $request->snapshotData();

        return $this->secure(PdfResponse::make(
            $this->signing->renderPdf($doc),
            ContractSigningService::filenameFor($doc, signed: false),
        ));
    }

    public function signedPdf(string $token): Response
    {
        $request = $this->resolve($token);
        abort_unless($request && $request->status === SignatureRequest::STATUS_SIGNED && $request->signed_pdf_path, 404);

        if (! $request->signedLinkIsOpen()) {
            // 410 Gone: the signing page reloads on this and shows the closed page.
            return $this->statePage('closed', null, $token, 410);
        }

        return $this->secure(PdfResponse::fromDisk(
            ContractSigningService::DISK,
            $request->signed_pdf_path,
            ContractSigningService::filenameFor($request->snapshotData(), signed: true),
        ));
    }

    private function resolve(string $token): ?SignatureRequest
    {
        $request = SignatureRequest::findByToken($token);

        if ($request && $request->isActive() && $request->isPastExpiry()) {
            $this->signing->expireStale($request->contract_id);
            $request->refresh();
        }

        return $request;
    }

    private function statePage(string $state, ?SignatureRequest $request, string $token, ?int $status = null): Response
    {
        // The signed and closed pages carry nothing about the contract: the
        // signed one only offers the signed PDF, the closed one only contacts.
        $doc = in_array($state, ['signed', 'closed'], true) ? null : $request?->snapshotData();

        return $this->secure(response()->view('signing.state', [
            'state' => $state,
            'token' => $token,
            'reference' => $doc['reference_number'] ?? null,
        ], $status ?? ($state === 'invalid' ? 404 : 200)));
    }

    private function decodeSignature(string $dataUri): string
    {
        $fail = fn (string $key) => throw ValidationException::withMessages(['signature' => __($key)]);

        if (! str_starts_with($dataUri, 'data:image/png;base64,')) {
            $fail('signing.errors.signature');
        }

        $png = base64_decode(substr($dataUri, 22), true);

        if ($png === false || strlen($png) > self::MAX_SIGNATURE_BYTES || ! str_starts_with($png, "\x89PNG\r\n\x1a\n")) {
            $fail('signing.errors.signature');
        }

        $size = @getimagesizefromstring($png);
        if (! $size || $size[2] !== IMAGETYPE_PNG || $size[0] < 50 || $size[1] < 20 || $size[0] > 4000 || $size[1] > 4000) {
            $fail('signing.errors.signature');
        }

        if (! $this->hasInk($png)) {
            $fail('signing.errors.signature');
        }

        return $png;
    }

    /** Rejects a blank canvas: needs a minimum number of non-transparent pixels. */
    private function hasInk(string $png): bool
    {
        if (! function_exists('imagecreatefromstring')) {
            return true;
        }

        $image = @imagecreatefromstring($png);
        if (! $image) {
            return false;
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $step = max(1, (int) floor(min($width, $height) / 150));
        $inked = 0;

        for ($x = 0; $x < $width; $x += $step) {
            for ($y = 0; $y < $height; $y += $step) {
                $rgba = imagecolorat($image, $x, $y);
                $alpha = ($rgba >> 24) & 0x7F; // 127 = fully transparent
                $r = ($rgba >> 16) & 0xFF;
                $g = ($rgba >> 8) & 0xFF;
                $b = $rgba & 0xFF;
                if ($alpha < 100 && ($r + $g + $b) < 600) {
                    if (++$inked >= 15) {
                        imagedestroy($image);

                        return true;
                    }
                }
            }
        }

        imagedestroy($image);

        return false;
    }

    /** Headers every public signing response carries. */
    private function secure(Response $response): Response
    {
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
