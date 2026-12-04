<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Same two photo slots a Tail has: 1 = exterior, 2 = cabin. The quote PDF
     * fills each slot independently (assigned tail, then a same-operator tail,
     * then this library), so a type needs to hold one photo per slot.
     * is_main stays true for slot 1 only. The table was created earlier the
     * same day and is empty, so nothing needs backfilling; any existing row
     * would default to slot 1.
     */
    public function up(): void
    {
        Schema::table('aircraft_speed_reference_photos', function (Blueprint $table) {
            $table->unsignedTinyInteger('slot')->default(1)->after('aircraft_speed_reference_id');
            $table->unique(['aircraft_speed_reference_id', 'slot'], 'asr_photos_slot_unique');
        });
    }

    public function down(): void
    {
        Schema::table('aircraft_speed_reference_photos', function (Blueprint $table) {
            $table->dropUnique('asr_photos_slot_unique');
            $table->dropColumn('slot');
        });
    }
};
