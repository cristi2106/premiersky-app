<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per "Send for signature" link. A contract can have many over its
 * life (cancelled, superseded, expired), but at most one active (sent/viewed)
 * at a time — enforced in App\Services\ContractSigningService.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contract_signature_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();

            // sha256(plain token). The plain token is shown once and never stored.
            $table->char('token_hash', 64)->unique();

            // sent | viewed | signed | expired | cancelled
            $table->string('status', 16)->default('sent');
            $table->timestamp('expires_at');

            // Frozen copy of everything the client sees and signs, stored as
            // the exact canonical JSON string that snapshot_hash covers.
            $table->longText('snapshot');
            $table->char('snapshot_hash', 64);

            $table->timestamp('first_viewed_at')->nullable();
            $table->timestamp('last_viewed_at')->nullable();
            $table->unsignedInteger('view_count')->default(0);

            $table->timestamp('cancelled_at')->nullable();
            // manual | superseded | contract_edited
            $table->string('cancel_reason', 32)->nullable();

            // Audit trail — all timestamps UTC.
            $table->timestamp('signed_at')->nullable();
            $table->string('signer_name')->nullable();
            $table->string('signer_ip', 45)->nullable();
            $table->text('signer_user_agent')->nullable();
            $table->string('signature_path')->nullable();
            $table->string('signed_pdf_path')->nullable();
            $table->char('signed_pdf_hash', 64)->nullable();

            $table->timestamps();
            $table->index(['contract_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contract_signature_requests');
    }
};
