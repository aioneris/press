<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The smaller copies a picture has (their widths), so pages can let
     * phones load a smaller one. Pictures uploaded before get them from
     * `php artisan media:make-sizes`.
     */
    public function up(): void
    {
        Schema::table('media', function (Blueprint $table) {
            $table->json('widths')->nullable()->after('height');
        });
    }

    public function down(): void
    {
        Schema::table('media', function (Blueprint $table) {
            $table->dropColumn('widths');
        });
    }
};
