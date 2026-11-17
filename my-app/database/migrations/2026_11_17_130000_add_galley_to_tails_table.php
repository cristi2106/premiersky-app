<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Galley amenity on a tail; unticked on every existing tail. */
    public function up(): void
    {
        Schema::table('tails', function (Blueprint $table) {
            $table->boolean('galley')->default(false)->after('entertainment_system');
        });
    }

    public function down(): void
    {
        Schema::table('tails', function (Blueprint $table) {
            $table->dropColumn('galley');
        });
    }
};
