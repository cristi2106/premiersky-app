<?php

namespace App\Notifications;

use App\Models\ContractSignatureRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * "Contract X was signed by Y". Staff users get it in the app (database,
 * delivered immediately); the office mailbox gets it by email (queued).
 */
class ContractSigned extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public ContractSignatureRequest $signatureRequest) {}

    public function via(object $notifiable): array
    {
        return $notifiable instanceof AnonymousNotifiable ? ['mail'] : ['database'];
    }

    /** In-app notifications must not wait for a queue worker. */
    public function viaConnections(): array
    {
        return ['database' => 'sync'];
    }

    public function toArray(object $notifiable): array
    {
        $request = $this->signatureRequest;
        $doc = $request->snapshotData();

        return [
            'type' => 'contract_signed',
            'contract_id' => $request->contract_id,
            'reference_number' => $doc['reference_number'],
            'client_name' => $doc['client']['name'],
            'signer_name' => $request->signer_name,
            'signed_at' => $request->signed_at?->toIso8601String(),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $request = $this->signatureRequest;
        $doc = $request->snapshotData();
        $local = $request->signed_at->copy()->setTimezone(config('app.display_timezone'));

        return (new MailMessage)
            ->subject("Contract {$doc['reference_number']} signed by {$request->signer_name}")
            ->line("{$doc['client']['name']} has signed charter agreement {$doc['reference_number']} online.")
            ->line("Signer: {$request->signer_name}")
            ->line('Signed: '.$local->format('d M Y H:i T'))
            ->line("IP: {$request->signer_ip}")
            ->line("Document ID: {$request->documentId()}")
            ->action('Open contract', route('contracts.edit', $request->contract_id));
    }
}
