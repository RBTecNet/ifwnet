<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fiscal_guard_recoveries', function (Blueprint $table) {
            $table->string('resource', 100)->nullable()->after('id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('fiscal_guard_recoveries', function (Blueprint $table) {
            $table->dropIndex(['resource']);
            $table->dropColumn('resource');
        });
    }
};
