<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Quotes and contracts belong to a trip and carry our reference:
     * "K7QX-Q1", "K7QX-Q2"… for quotes, "K7QX-C", "K7QX-C2"… for contracts.
     *
     * Nullable only so rows from before trips existed can be assigned one
     * by `php artisan trips:backfill`; every new row gets one on creation
     * (see the QuoteRequest and Contract models).
     *
     * The old numbers (quotation_reference, reference_number) are kept for
     * existing rows and search, but no longer generated, so
     * reference_number becomes nullable. The Avinode trip ID is now unique
     * per trip (trips.avinode_trip_id) rather than per quote, so a trip
     * can hold a revised Q2.
     */
    public function up(): void
    {
        Schema::table('quote_requests', function (Blueprint $table) {
            $table->foreignId('trip_id')->nullable()->after('id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('version')->nullable()->after('trip_id');
            $table->string('reference', 12)->nullable()->unique()->after('version');
            $table->unique(['trip_id', 'version']);
            $table->dropUnique(['avinode_trip_id']);
            $table->index('avinode_trip_id');
        });

        Schema::table('contracts', function (Blueprint $table) {
            $table->foreignId('trip_id')->nullable()->after('id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('version')->nullable()->after('trip_id');
            $table->string('reference', 12)->nullable()->unique()->after('version');
            $table->unique(['trip_id', 'version']);
            $table->string('reference_number')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->dropForeign(['trip_id']);
            $table->dropUnique(['trip_id', 'version']);
            $table->dropUnique(['reference']);
            $table->dropColumn(['trip_id', 'version', 'reference']);
            $table->string('reference_number')->nullable(false)->change();
        });

        Schema::table('quote_requests', function (Blueprint $table) {
            $table->dropIndex(['avinode_trip_id']);
            $table->unique('avinode_trip_id');
            $table->dropForeign(['trip_id']);
            $table->dropUnique(['trip_id', 'version']);
            $table->dropUnique(['reference']);
            $table->dropColumn(['trip_id', 'version', 'reference']);
        });
    }
};
