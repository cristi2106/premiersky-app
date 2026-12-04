<?php

namespace App\Http\Controllers;

use App\Models\Contract;
use App\Models\ContractSignatureRequest;
use App\Services\ContractSigningService;
use App\Support\PdfResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Staff-side (auth) actions on a contract's signing links and evidence.
 */
class ContractSignatureController extends Controller
{
    public function __construct(private readonly ContractSigningService $signing) {}

    public function store(Request $request, Contract $contract): RedirectResponse
    {
        abort_if($contract->isLocked(), 403, 'This contract is signed and locked.');

        $presets = array_map('strval', config('signing.expiry_presets'));
        $data = $request->validate([
            'expiry' => ['required', Rule::in([...$presets, 'custom'])],
            'expires_at' => ['required_if:expiry,custom', 'nullable', 'date'],
        ]);

        if ($data['expiry'] === 'custom') {
            $expiresAt = CarbonImmutable::parse($data['expires_at'])->utc();
            $min = now()->addHours(config('signing.min_expiry_hours'))->subMinute();
            $max = now()->addDays(config('signing.max_expiry_days'));

            if ($expiresAt->lt($min) || $expiresAt->gt($max)) {
                throw ValidationException::withMessages([
                    'expires_at' => sprintf(
                        'Choose an expiry between %d hour(s) and %d days from now.',
                        config('signing.min_expiry_hours'),
                        config('signing.max_expiry_days'),
                    ),
                ]);
            }
        } else {
            $expiresAt = CarbonImmutable::now()->addHours((int) $data['expiry']);
        }

        [, $token] = $this->signing->createRequest($contract, $expiresAt, $request->user());

        // Flashed once: only the hash is stored, so this is the only time the
        // full link exists anywhere after this request.
        return Redirect::route('contracts.edit', $contract)
            ->with('signing_link', route('signing.show', $token))
            ->with('success', 'Signing link created. Copy or share it now — it is shown only once.');
    }

    public function destroy(Contract $contract): RedirectResponse
    {
        $cancelled = $this->signing->cancelActive($contract, 'manual');

        return Redirect::route('contracts.edit', $contract)->with(
            $cancelled ? 'success' : 'error',
            $cancelled ? 'Signing link cancelled.' : 'There is no active signing link to cancel.',
        );
    }

    public function signedPdf(Contract $contract): StreamedResponse
    {
        $request = $this->signedRequest($contract);

        return PdfResponse::fromDisk(
            ContractSigningService::DISK,
            $request->signed_pdf_path,
            ContractSigningService::filenameFor($request->snapshotData(), signed: true),
        );
    }

    public function signatureImage(Contract $contract): StreamedResponse
    {
        $request = $this->signedRequest($contract);

        return Storage::disk(ContractSigningService::DISK)->response(
            $request->signature_path,
            'signature.png',
            ['Content-Type' => 'image/png', 'Cache-Control' => 'private, no-store'],
        );
    }

    private function signedRequest(Contract $contract): ContractSignatureRequest
    {
        $request = $contract->signedSignatureRequest()->first();
        abort_unless($request && $request->signed_pdf_path, 404);

        return $request;
    }
}
