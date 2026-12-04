<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Renames the existing admin account in place (same row, same id) so every
 * quote, contract, session and passkey linked to it stays attached.
 * Idempotent: does nothing once the old address is gone.
 */
return new class extends Migration
{
    private const OLD = 'admin@premiersky.ro';

    private const NEW = 'office@premiersky.ro';

    public function up(): void
    {
        if (! DB::table('users')->where('email', self::OLD)->exists()) {
            return;
        }

        if (DB::table('users')->where('email', self::NEW)->exists()) {
            throw new RuntimeException(
                'Cannot rename '.self::OLD.' to '.self::NEW.': a user with that email already exists. Resolve manually.'
            );
        }

        DB::table('users')->where('email', self::OLD)->update([
            'email' => self::NEW,
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        if (DB::table('users')->where('email', self::OLD)->exists()) {
            return;
        }

        DB::table('users')->where('email', self::NEW)->update([
            'email' => self::OLD,
            'updated_at' => now(),
        ]);
    }
};
