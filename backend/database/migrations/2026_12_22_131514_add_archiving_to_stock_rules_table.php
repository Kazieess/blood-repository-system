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
        Schema::table('stock_rules', function (Blueprint $table) {
            $table->unsignedBigInteger('created_by')->nullable();
            $table->softDeletes();
            $table->unsignedBigInteger('archive_key')->default(0);
            $table->dropUnique(['blood_type', 'component', 'location']);
            $table->unique(['blood_type', 'component', 'location', 'archive_key'], 'stock_rules_live_scope');
        });
        DB::table('stock_rules')->eachById(function ($rule): void {
            $creator = DB::table('audit_logs')->where('action', 'stock.rule.saved')
                ->where('subject_id', (string) $rule->id)->orderBy('id')->value('actor_id');
            DB::table('stock_rules')->where('id', $rule->id)->update(['created_by' => $creator]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('stock_rules', function (Blueprint $table) {
            $table->dropUnique('stock_rules_live_scope');
            $table->unique(['blood_type', 'component', 'location']);
            $table->dropColumn(['created_by', 'archive_key', 'deleted_at']);
        });
    }
};
