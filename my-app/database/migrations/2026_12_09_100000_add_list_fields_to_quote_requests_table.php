<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the Quotes list needs to show, search, filter and page through
     * quotes in the database rather than in PHP.
     *
     * pdf_generated_at / converted_at drive the list's status (Draft /
     * Sent / Converted to contract) — see QuoteRequest::listStatus().
     * Contracts deliberately keep no link back to their quote, so
     * "converted" is recorded here, on the quote, by Generate Contract.
     *
     * The route columns are a stored summary of the trip (first flight
     * date, first departure, last arrival, number of legs, and every
     * airport's code and city for search) — for an email quote that
     * otherwise lives only inside its stored emails. Filled by
     * QuoteRouteSummary when a quote is pulled or its schedule saved;
     * existing quotes stay null until quotes:backfill-route-summary is run.
     */
    public function up(): void
    {
        Schema::table('quote_requests', function (Blueprint $table) {
            $table->timestamp('pdf_generated_at')->nullable()->after('quotation_reference');
            $table->timestamp('converted_at')->nullable()->after('pdf_generated_at');
            $table->date('first_flight_date')->nullable()->after('converted_at');
            $table->string('route_departure_icao', 8)->nullable()->after('first_flight_date');
            $table->string('route_arrival_icao', 8)->nullable()->after('route_departure_icao');
            $table->unsignedSmallInteger('leg_count')->nullable()->after('route_arrival_icao');
            $table->string('route_search', 1000)->nullable()->after('leg_count');

            $table->index('first_flight_date');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::table('quote_requests', function (Blueprint $table) {
            $table->dropIndex(['first_flight_date']);
            $table->dropIndex(['created_at']);
            $table->dropColumn([
                'pdf_generated_at', 'converted_at', 'first_flight_date',
                'route_departure_icao', 'route_arrival_icao', 'leg_count', 'route_search',
            ]);
        });
    }
};
