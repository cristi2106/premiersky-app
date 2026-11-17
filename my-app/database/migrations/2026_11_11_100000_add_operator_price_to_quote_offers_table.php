<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * operator_price is the operator's own quoted price — the figure shown in
     * bold on an offer card — and from now on never moves when commission or
     * the client-facing Price is edited. The card's Price field edits
     * final_price instead (operator_price + commission).
     *
     * commission_type, commission_value and final_price already exist on this
     * table (create_quote_offers_table), so operator_price is the only new
     * column. Together the four give a future Statistics page operator cost,
     * client price and commission earned per offer.
     *
     * offered_price is deliberately left as is: it is the price as originally
     * parsed from the Avinode email, and AvinodeQuoteEmailParser::
     * findOfferItinerary() matches an offer back to its email block by it.
     *
     * Backfill: operator_price = offered_price, the only record of the
     * original price that exists for current rows. Nothing is overwritten or
     * dropped; rows with no price yet (a manual quote's unpriced reference
     * offer) stay NULL.
     */
    public function up(): void
    {
        Schema::table('quote_offers', function (Blueprint $table) {
            $table->decimal('operator_price', 12, 2)->nullable()->after('offered_currency');
        });

        DB::table('quote_offers')
            ->whereNotNull('offered_price')
            ->update(['operator_price' => DB::raw('offered_price')]);
    }

    public function down(): void
    {
        Schema::table('quote_offers', function (Blueprint $table) {
            $table->dropColumn('operator_price');
        });
    }
};
