<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nfes', function (Blueprint $table): void {
            $table->foreignId('nfce_origem_id')->nullable()->unique()->constrained('nfes')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('nfes')->whereNotNull('nfce_origem_id')->exists()) {
            throw new RuntimeException('A reversão perderia o vínculo das NFC-e convertidas.');
        }

        Schema::table('nfes', function (Blueprint $table): void {
            $table->dropUnique(['nfce_origem_id']);
            $table->dropConstrainedForeignId('nfce_origem_id');
        });
    }
};
