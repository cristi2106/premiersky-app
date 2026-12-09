<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A manual override of which pictures an offer uses on the quote PDF.
     * NULL (the default, and every existing row) means automatic — assigned
     * tail, then a same-operator tail of the same type, then the aircraft
     * type library; see OfferPhotoResolver. Automatic choices are computed,
     * never stored. 'tail' + photo_tail_id pins one tail's photos;
     * 'library' pins the aircraft type library. If the pinned tail is later
     * deleted, photo_tail_id goes NULL and the offer falls back to automatic.
     */
    public function up(): void
    {
        Schema::table('quote_offers', function (Blueprint $table) {
            $table->string('photo_source', 10)->nullable()->after('selected');
            $table->foreignId('photo_tail_id')->nullable()->after('photo_source')
                ->constrained('tails')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('quote_offers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('photo_tail_id');
            $table->dropColumn('photo_source');
        });
    }
};
