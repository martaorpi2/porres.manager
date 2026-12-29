<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('supplier_invoice_items') || Schema::hasColumn('supplier_invoice_items', 'product_id')) {
            return;
        }

        Schema::table('supplier_invoice_items', function (Blueprint $table) {
            $table->foreignId('product_id')->nullable()->after('input_id')->constrained('products')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('supplier_invoice_items') || ! Schema::hasColumn('supplier_invoice_items', 'product_id')) {
            return;
        }

        Schema::table('supplier_invoice_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('product_id');
        });
    }
};
