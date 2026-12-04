<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-offer catering, shown on the quote PDF. NULL (default, and every
     * existing row) = not chosen, so the PDF shows no catering line at all.
     * Values: see QuoteOffer::CATERING_OPTIONS.
     */
    public function up(): void
    {
        Schema::table('quote_offers', function (Blueprint $table) {
            $table->string('catering', 20)->nullable()->after('selected');
        });
    }

    public function down(): void
    {
        Schema::table('quote_offers', function (Blueprint $table) {
            $table->dropColumn('catering');
        });
    }
};
