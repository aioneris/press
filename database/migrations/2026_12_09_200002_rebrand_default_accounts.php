<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/**
 * Moves the starter accounts created by the 2025 settings migration to the
 * Press by C domain and flags any that still use the well-known default
 * password. In production, flagged accounts must choose a new password
 * before they can use the application (see RequirePasswordChange).
 */
return new class extends Migration
{
    /**
     * old email => new email
     */
    private const ACCOUNTS = [
        'admin@saasphp.com' => 'demo@pressbyc.com',
        'user1@saasphp.com' => 'user1@pressbyc.com',
        'user2@saasphp.com' => 'user2@pressbyc.com',
    ];

    private const DEFAULT_PASSWORD = 'password';

    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('must_change_password')->default(false)->after('password');
        });

        foreach (self::ACCOUNTS as $old => $new) {
            $this->rename($old, $new);

            $user = DB::table('users')->where('email', $new)->first(['id', 'password']);

            if ($user !== null && $user->password !== null && Hash::check(self::DEFAULT_PASSWORD, $user->password)) {
                DB::table('users')->where('id', $user->id)->update(['must_change_password' => true]);
            }
        }
    }

    public function down(): void
    {
        foreach (self::ACCOUNTS as $old => $new) {
            $this->rename($new, $old);
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('must_change_password');
        });
    }

    private function rename(string $from, string $to): void
    {
        if (DB::table('users')->where('email', $to)->exists()) {
            return;
        }

        DB::table('users')->where('email', $from)->update(['email' => $to, 'updated_at' => now()]);
    }
};
