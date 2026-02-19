<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->date('deactivated_at')->nullable()->after('is_active');
        });

        // 為已停用的員工補填 deactivated_at（用 updated_at 作為近似值）
        DB::table('employees')
            ->where('is_active', false)
            ->whereNull('deactivated_at')
            ->update(['deactivated_at' => DB::raw('DATE(updated_at)')]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn('deactivated_at');
        });
    }
};
