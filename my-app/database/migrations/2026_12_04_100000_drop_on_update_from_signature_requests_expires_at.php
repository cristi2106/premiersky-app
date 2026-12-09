<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * MySQL/MariaDB with explicit_defaults_for_timestamp=OFF (MariaDB's
     * default) give the first NOT NULL timestamp column of a table
     * DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP. For
     * contract_signature_requests that column is expires_at, so every update
     * of a request (e.g. recording a view) reset its expiry to "now" and the
     * signing link expired at once. Redefine it with an explicit default and
     * no ON UPDATE. (The default must stay explicit: a timestamp column
     * without one gets the automatic behaviour back.) The app always sets
     * expires_at itself. SQLite has no such behaviour, so nothing to do there.
     */
    public function up(): void
    {
        if (! in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        Schema::table('contract_signature_requests', function (Blueprint $table) {
            $table->timestamp('expires_at')->useCurrent()->change();
        });
    }

    public function down(): void
    {
        // Deliberately not restoring ON UPDATE CURRENT_TIMESTAMP: it is the bug.
    }
};
