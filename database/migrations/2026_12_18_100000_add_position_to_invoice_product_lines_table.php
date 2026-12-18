<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * UUID keys carry no order, so lines need an explicit position to come back as submitted.
     */
    public function up(): void
    {
        Schema::table('invoice_product_lines', static function (Blueprint $table): void {
            $table->unsignedInteger('position')->default(0)->after('invoice_id');
            $table->index(['invoice_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::table('invoice_product_lines', static function (Blueprint $table): void {
            $table->dropIndex(['invoice_id', 'position']);
            $table->dropColumn('position');
        });
    }
};
