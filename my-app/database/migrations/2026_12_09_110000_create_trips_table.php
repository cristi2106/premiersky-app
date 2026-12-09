<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A trip: the short internal Trip ID ("K7QX") that links the quotes and
     * contracts for the same charter. Data only for now; a Trips module
     * can be built on this table later without touching quotes/contracts.
     *
     * Trips are only ever soft-deleted, so a code stays taken for good.
     */
    public function up(): void
    {
        Schema::create('trips', function (Blueprint $table) {
            $table->id();
            $table->char('code', 4)->unique();
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            // One trip per Avinode trip: pulling the same Avinode ID again
            // reuses this trip instead of starting a second one.
            $table->string('avinode_trip_id')->nullable()->unique();
            // The last Q / C number handed out, so Q2 or C2 is never
            // reused after a quote or contract is deleted.
            $table->unsignedSmallInteger('last_quote_version')->default(0);
            $table->unsignedSmallInteger('last_contract_version')->default(0);
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trips');
    }
};
