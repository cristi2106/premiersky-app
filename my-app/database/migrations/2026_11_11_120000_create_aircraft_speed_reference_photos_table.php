<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Photos of an aircraft type (aircraft_speed_reference). A table of its
     * own rather than columns on the type, so adding more photos per type
     * later needs no schema change: today the app keeps exactly one row per
     * type, flagged is_main; position is reserved for ordering a gallery.
     */
    public function up(): void
    {
        Schema::create('aircraft_speed_reference_photos', function (Blueprint $table) {
            $table->id();
            // Explicit constraint name: the generated one is 68 characters,
            // over MySQL/MariaDB's 64-character identifier limit.
            $table->foreignId('aircraft_speed_reference_id')
                ->constrained('aircraft_speed_reference', 'id', 'asr_photos_asr_id_foreign')
                ->cascadeOnDelete();
            $table->string('path');            // large version (max 1600px wide)
            $table->string('thumbnail_path');  // small version for lists
            $table->boolean('is_main')->default(false);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->index(['aircraft_speed_reference_id', 'is_main'], 'asr_photos_main_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('aircraft_speed_reference_photos');
    }
};
