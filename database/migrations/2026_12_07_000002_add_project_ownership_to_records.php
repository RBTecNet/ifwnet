<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['clientes', 'produtos', 'nfe_naturezas_operacao', 'nfes', 'nfses', 'fiscal_batches', 'api_operations'] as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->foreignId('project_id')->nullable()->after('id')->constrained('projects')->restrictOnDelete();
                $blueprint->index(['project_id', 'id']);
            });
        }
    }

    public function down(): void
    {
        foreach (['api_operations', 'fiscal_batches', 'nfses', 'nfes', 'nfe_naturezas_operacao', 'produtos', 'clientes'] as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->dropForeign(['project_id']);
                $blueprint->dropIndex(['project_id', 'id']);
                $blueprint->dropColumn('project_id');
            });
        }
    }
};
