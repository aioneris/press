<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Newsletters sent to subscribers through the website's own mail service
 * (App\Services\Newsletter\Newsletters): each issue, who it went to, and the
 * addresses that bounced or complained, which get nothing again.
 */
return new class extends Migration
{
    private const ABILITY = 'send_newsletters';

    public function up(): void
    {
        Schema::create('newsletter_issues', function (Blueprint $table) {
            $table->id();
            $table->string('subject', 200);
            // The line mail apps show after the subject.
            $table->string('preheader', 200)->nullable();
            // Markdown, written in the admin.
            $table->text('body')->nullable();
            // A published post the issue points to, with its title, excerpt and link.
            $table->foreignId('post_id')->nullable()->constrained('posts')->nullOnDelete();
            $table->string('audience', 20)->default('all');
            $table->string('status', 20)->default('draft')->index();
            $table->dateTime('scheduled_at')->nullable()->index();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->unsignedInteger('recipients')->default(0);
            $table->unsignedInteger('sent')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->string('error', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('newsletter_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('issue_id')->constrained('newsletter_issues')->cascadeOnDelete();
            $table->foreignId('subscriber_id')->nullable()->constrained('newsletter_subscribers')->nullOnDelete();
            $table->string('email', 254);
            $table->string('status', 20)->default('queued');
            $table->string('error', 500)->nullable();
            $table->dateTime('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['issue_id', 'email']);
            $table->index(['issue_id', 'status']);
        });

        Schema::create('newsletter_suppressions', function (Blueprint $table) {
            $table->id();
            $table->string('email', 254)->unique();
            // bounce or complaint.
            $table->string('reason', 20);
            $table->string('provider', 30)->nullable();
            $table->string('detail', 500)->nullable();
            $table->timestamps();
        });

        $tables = config('permission.table_names');
        $now = now();
        DB::table($tables['permissions'])->insertOrIgnore(['name' => self::ABILITY, 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        $permission = DB::table($tables['permissions'])->where('name', self::ABILITY)->where('guard_name', 'web')->value('id');

        foreach (DB::table($tables['roles'])->whereIn('name', ['administrator'])->where('guard_name', 'web')->pluck('id') as $role) {
            DB::table($tables['role_has_permissions'])->insertOrIgnore(['permission_id' => $permission, 'role_id' => $role]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('newsletter_suppressions');
        Schema::dropIfExists('newsletter_deliveries');
        Schema::dropIfExists('newsletter_issues');

        $tables = config('permission.table_names');
        $id = DB::table($tables['permissions'])->where('name', self::ABILITY)->where('guard_name', 'web')->value('id');

        if ($id !== null) {
            DB::table($tables['role_has_permissions'])->where('permission_id', $id)->delete();
            DB::table($tables['model_has_permissions'])->where('permission_id', $id)->delete();
            DB::table($tables['permissions'])->where('id', $id)->delete();
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
