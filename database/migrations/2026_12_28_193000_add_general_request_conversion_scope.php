<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('general_requests', 'conversion_scope')) {
            Schema::table('general_requests', function (Blueprint $table) {
                $table->string('conversion_scope', 20)->nullable()->after('is_converted');
            });
        }

        if (! Schema::hasColumn('purchase_requests', 'general_conversion_scope')) {
            Schema::table('purchase_requests', function (Blueprint $table) {
                $table->string('general_conversion_scope', 20)->nullable()->after('converted_from_general_request_id');
            });
        }

        DB::table('general_requests')
            ->where('is_converted', true)
            ->whereNull('conversion_scope')
            ->update(['conversion_scope' => 'total']);

        DB::table('purchase_requests')
            ->whereNotNull('converted_from_general_request_id')
            ->whereNull('general_conversion_scope')
            ->update(['general_conversion_scope' => 'total']);
    }

    public function down(): void
    {
        if (Schema::hasColumn('purchase_requests', 'general_conversion_scope')) {
            Schema::table('purchase_requests', function (Blueprint $table) {
                $table->dropColumn('general_conversion_scope');
            });
        }

        if (Schema::hasColumn('general_requests', 'conversion_scope')) {
            Schema::table('general_requests', function (Blueprint $table) {
                $table->dropColumn('conversion_scope');
            });
        }
    }
};
