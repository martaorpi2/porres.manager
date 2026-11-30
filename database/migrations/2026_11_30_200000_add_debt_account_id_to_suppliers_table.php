<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('suppliers') || Schema::hasColumn('suppliers', 'debt_account_id')) {
            return;
        }

        Schema::table('suppliers', function (Blueprint $table) {
            $table->foreignId('debt_account_id')
                ->nullable()
                ->after('accounting_account_id')
                ->constrained('accounting_accounts')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('suppliers') || ! Schema::hasColumn('suppliers', 'debt_account_id')) {
            return;
        }

        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('debt_account_id');
        });
    }
};
