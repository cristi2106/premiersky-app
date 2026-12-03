<?php

namespace App\Services;

use App\Models\Contract;
use App\Models\ContractSignatureRequest as SignatureRequest;
use App\Models\User;
use App\Notifications\ContractSigned;
use App\Support\PdfResponse;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Every state change of a contract's e-signature lifecycle goes through
 * here, so the request rows and contracts.signature_status never disagree.
 */
class ContractSigningService
{
    public const DISK = 'signing';

    /**
     * Create a new signing link, cancelling any active one first.
     *
     * @return array{0: SignatureRequest, 1: string} the request and the PLAIN token
     *                                               (shown once, never stored)
     */
    public function createRequest(Contract $contract, CarbonImmutable $expiresAt, ?User $by): array
    {
        if ($contract->isLocked()) {
            throw new RuntimeException('This contract is already signed.');
        }

        $token = Str::random(config('signing.token_length', 48));

        $request = DB::transaction(function () use ($contract, $expiresAt, $by, $token) {
            $this->cancelActive($contract, 'superseded', syncContract: false);

            $snapshotJson = ContractDocument::canonicalJson(ContractDocument::fromContract($contract));

            $request = $contract->signatureRequests()->create([
                'created_by' => $by?->id,
                'token_hash' => SignatureRequest::hashToken($token),
                'status' => SignatureRequest::STATUS_SENT,
                'expires_at' => $expiresAt->utc(),
                'snapshot' => $snapshotJson,
                'snapshot_hash' => hash('sha256', $snapshotJson),
            ]);

            $contract->forceFill(['signature_status' => SignatureRequest::STATUS_SENT])->save();

            return $request;
        });

        return [$request, $token];
    }

    /** Cancel the contract's active link, if any. Returns whether one was cancelled. */
    public function cancelActive(Contract $contract, string $reason = 'manual', bool $syncContract = true): bool
    {
        $cancelled = SignatureRequest::where('contract_id', $contract->id)
            ->active()
            ->update([
                'status' => SignatureRequest::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancel_reason' => $reason,
                'updated_at' => now(),
            ]);

        if ($cancelled > 0 && $syncContract) {
            $contract->forceFill(['signature_status' => SignatureRequest::STATUS_CANCELLED])->save();
        }

        return $cancelled > 0;
    }

    /**
     * Mark active links whose expiry has passed as expired (lazily, on read,
     * plus an hourly schedule) and mirror that onto their contracts.
     */
    public function expireStale(?int $contractId = null): void
    {
        $stale = SignatureRequest::active()
            ->where('expires_at', '<=', now())
            ->when($contractId, fn ($q) => $q->where('contract_id', $contractId))
            ->get(['id', 'contract_id']);

        if ($stale->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($stale) {
            SignatureRequest::whereIn('id', $stale->pluck('id'))
                ->active()
                ->update(['status' => SignatureRequest::STATUS_EXPIRED, 'updated_at' => now()]);

            // Only touch contracts whose *current* state is still that link's.
            Contract::whereIn('id', $stale->pluck('contract_id')->unique())
                ->whereIn('signature_status', SignatureRequest::ACTIVE_STATUSES)
                ->whereDoesntHave('signatureRequests', fn ($q) => $q->active())
                ->update(['signature_status' => SignatureRequest::STATUS_EXPIRED]);
        });
    }

    /** Record that the client opened the link (first open → "viewed"). */
    public function recordView(SignatureRequest $request): void
    {
        $now = now();
        $first = $request->first_viewed_at === null;

        $request->forceFill([
            'first_viewed_at' => $request->first_viewed_at ?? $now,
            'last_viewed_at' => $now,
            'view_count' => $request->view_count + 1,
        ]);

        if ($request->status === SignatureRequest::STATUS_SENT) {
            $request->status = SignatureRequest::STATUS_VIEWED;
        }

        $request->save();

        if ($first) {
            Contract::whereKey($request->contract_id)
                ->where('signature_status', SignatureRequest::STATUS_SENT)
                ->update(['signature_status' => SignatureRequest::STATUS_VIEWED]);
        }
    }

    /**
     * Sign. The conditional UPDATE claims the request atomically, so a token
     * can be used to sign exactly once even under a double submit.
     *
     * @throws RuntimeException when the link is no longer signable
     */
    public function sign(
        SignatureRequest $request,
        string $signerName,
        string $signaturePng,
        ?string $ip,
        ?string $userAgent,
    ): SignatureRequest {
        $signedAt = CarbonImmutable::now('UTC')->startOfSecond();
        $writtenFiles = [];

        try {
            DB::transaction(function () use ($request, $signerName, $signaturePng, $ip, $userAgent, $signedAt, &$writtenFiles) {
                $claimed = SignatureRequest::whereKey($request->id)
                    ->active()
                    ->where('expires_at', '>', $signedAt)
                    ->update([
                        'status' => SignatureRequest::STATUS_SIGNED,
                        'signed_at' => $signedAt,
                        'signer_name' => $signerName,
                        'signer_ip' => $ip,
                        'signer_user_agent' => $userAgent ? Str::limit($userAgent, 1000, '') : null,
                        'updated_at' => $signedAt,
                    ]);

                if ($claimed !== 1) {
                    throw new RuntimeException('This link can no longer be used to sign.');
                }

                $request->refresh();
                $dir = "contracts/{$request->contract_id}/request-{$request->id}";

                $signaturePath = "{$dir}/signature.png";
                Storage::disk(self::DISK)->put($signaturePath, $signaturePng);
                $writtenFiles[] = $signaturePath;

                $pdfBytes = $this->renderPdf($request->snapshotData(), $this->signatureBlock($request, $signaturePng));
                $pdfPath = "{$dir}/signed-contract.pdf";
                Storage::disk(self::DISK)->put($pdfPath, $pdfBytes);
                $writtenFiles[] = $pdfPath;

                $request->forceFill([
                    'signature_path' => $signaturePath,
                    'signed_pdf_path' => $pdfPath,
                    'signed_pdf_hash' => hash('sha256', $pdfBytes),
                ])->save();

                $contract = Contract::findOrFail($request->contract_id);
                $contract->forceFill([
                    'signature_status' => SignatureRequest::STATUS_SIGNED,
                    'signed_at' => $signedAt,
                    // A signed contract is a confirmed booking.
                    'status' => $contract->status === 'completed' ? 'completed' : 'confirmed',
                ])->save();
            });
        } catch (Throwable $e) {
            foreach ($writtenFiles as $path) {
                Storage::disk(self::DISK)->delete($path);
            }
            throw $e;
        }

        $this->notifySigned($request);

        return $request;
    }

    /** Unsigned PDF straight from a snapshot (what the client downloads before signing). */
    public function renderPdf(array $doc, ?array $signature = null): string
    {
        return Pdf::loadView('contracts.pdf', ['doc' => $doc, 'signature' => $signature])->output();
    }

    public function auditLine(SignatureRequest $request): string
    {
        $utc = $request->signed_at->copy()->utc();
        $local = $utc->copy()->setTimezone(config('app.display_timezone'));

        return sprintf(
            'Signed electronically by %s on %s %s (%s UTC) · IP %s · Document ID %s · SHA-256 %s',
            $request->signer_name,
            $local->format('d M Y H:i:s'),
            $local->format('T'),
            $utc->format('Y-m-d H:i:s'),
            $request->signer_ip ?? 'unknown',
            $request->documentId(),
            $request->snapshot_hash,
        );
    }

    public static function filenameFor(array $doc, bool $signed): string
    {
        return PdfResponse::filename('Contract', $doc['reference_number'], $signed);
    }

    private function signatureBlock(SignatureRequest $request, string $signaturePng): array
    {
        $local = $request->signed_at->copy()->setTimezone(config('app.display_timezone'));

        return [
            'image' => 'data:image/png;base64,'.base64_encode($signaturePng),
            'name' => $request->signer_name,
            'signed_at_label' => $local->format('d M Y H:i').' '.$local->format('T'),
            'audit_line' => $this->auditLine($request),
        ];
    }

    private function notifySigned(SignatureRequest $request): void
    {
        try {
            $notification = new ContractSigned($request);

            Notification::send(User::all(), $notification);

            // "log" counts as configured on purpose: in development the email
            // then lands in storage/logs/laravel.log, which is how you test it.
            if (! in_array(config('mail.default'), ['array', null], true) && config('signing.notify_email')) {
                Notification::route('mail', config('signing.notify_email'))->notify($notification);
            }
        } catch (Throwable $e) {
            // The signature is already recorded; a notification failure must
            // never surface to the client as a failed signing.
            report($e);
        }
    }
}
