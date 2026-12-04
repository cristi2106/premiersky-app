<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            // draft | sent | viewed | signed | expired | cancelled — mirrors the
            // latest signature request so the list needs no join. Separate from
            // the business `status` (draft/confirmed/completed).
            $table->string('signature_status', 16)->default('draft')->index();
            // Non-null = signed and locked against edits.
            $table->timestamp('signed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->dropIndex(['signature_status']);
            $table->dropColumn(['signature_status', 'signed_at']);
        });
    }
};
