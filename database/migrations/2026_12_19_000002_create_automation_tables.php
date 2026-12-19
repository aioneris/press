<?php

use App\Jobs\RebuildCollectionIndex;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Automations: what the website's app does by itself when something
 * happens in a collection, what happened (app_events, an outbox written
 * with the change itself), every run with its steps, and the messages
 * members find in their account.
 */
return new class extends Migration
{
    private const ABILITY = 'manage_automations';

    public function up(): void
    {
        Schema::create('automations', function (Blueprint $table) {
            $table->id();
            // Stays the same on every website it is imported into.
            $table->string('key', 26)->unique();
            $table->string('name', 120);
            $table->foreignId('collection_id')->constrained('content_collections')->cascadeOnDelete();
            // From the active version, to find the ones an event concerns.
            $table->string('trigger', 20);
            $table->unsignedBigInteger('active_version_id')->nullable();
            // Null while switched off. Only what happens after this moment counts.
            $table->timestamp('enabled_at')->nullable();
            // How far dates were looked at (the "date" trigger).
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();

            $table->index(['collection_id', 'trigger']);
        });

        Schema::create('automation_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('automation_id')->constrained('automations')->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('definition');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('app_events', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20);
            $table->foreignId('collection_id')->constrained('content_collections')->cascadeOnDelete();
            $table->string('subject_type', 20);
            $table->unsignedBigInteger('subject_id');
            // Statuses and the like. Never what somebody typed.
            $table->json('details')->nullable();
            // Set when the event concerns one automation alone (a date that came), with a key so it happens once.
            $table->foreignId('automation_id')->nullable()->constrained('automations')->cascadeOnDelete();
            $table->string('once', 120)->nullable()->unique();
            // What set it off, when an automation did: how long the chain is, and where it began.
            $table->unsignedTinyInteger('depth')->default(0);
            $table->unsignedBigInteger('root_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('processed_at')->nullable();

            $table->index(['processed_at', 'created_at']);
            $table->index(['subject_type', 'subject_id', 'type']);
        });

        Schema::create('automation_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('automation_id')->constrained('automations')->cascadeOnDelete();
            $table->foreignId('version_id')->constrained('automation_versions')->cascadeOnDelete();
            $table->foreignId('event_id')->constrained('app_events')->cascadeOnDelete();
            $table->unsignedBigInteger('root_id');
            $table->string('subject_type', 20);
            $table->unsignedBigInteger('subject_id');
            $table->string('status', 12);
            $table->unsignedTinyInteger('attempts')->default(0);
            // Null while waiting: held until the automation is switched on again.
            $table->timestamp('next_at')->nullable();
            // Who works on it, and until when nobody else may take over.
            $table->string('locked_by', 36)->nullable();
            $table->timestamp('locked_until')->nullable();
            $table->string('error')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('finished_at')->nullable();

            $table->unique(['event_id', 'version_id']);
            $table->index(['status', 'next_at']);
            $table->index(['automation_id', 'id']);
            $table->index('root_id');
        });

        Schema::create('automation_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('automation_runs')->cascadeOnDelete();
            $table->unsignedTinyInteger('position');
            // Each email has a line of its own. 0: the step as a whole.
            $table->unsignedBigInteger('user_id')->default(0);
            $table->string('action', 20);
            $table->string('status', 12);
            $table->string('note')->nullable();
            $table->timestamps();

            $table->unique(['run_id', 'position', 'user_id']);
        });

        // Messages in members' accounts.
        Schema::create('app_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('run_id')->nullable();
            $table->unsignedTinyInteger('position')->default(0);
            $table->string('subject_type', 20);
            $table->unsignedBigInteger('subject_id');
            $table->text('text');
            $table->string('url', 2048)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('read_at')->nullable();

            $table->unique(['run_id', 'position', 'user_id']);
            $table->index(['user_id', 'read_at']);
            $table->index(['subject_type', 'subject_id']);
        });

        $tables = config('permission.table_names');
        $now = now();
        DB::table($tables['permissions'])->insertOrIgnore(['name' => self::ABILITY, 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        $roleId = DB::table($tables['roles'])->where('name', 'administrator')->where('guard_name', 'web')->value('id');

        if ($roleId) {
            DB::table($tables['role_has_permissions'])->insertOrIgnore([
                'permission_id' => DB::table($tables['permissions'])->where('name', self::ABILITY)->where('guard_name', 'web')->value('id'),
                'role_id' => $roleId,
            ]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // Records made before this did not keep every number, date and choice where totals and automations read them.
        DB::table('content_collections')->where('kind', 'record')->pluck('id')->each(fn ($id) => RebuildCollectionIndex::dispatch((int) $id));
    }

    public function down(): void
    {
        foreach (['app_notifications', 'automation_steps', 'automation_runs', 'app_events', 'automation_versions', 'automations'] as $table) {
            Schema::dropIfExists($table);
        }

        DB::table(config('permission.table_names')['permissions'])->where('name', self::ABILITY)->where('guard_name', 'web')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
