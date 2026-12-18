<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Lets the retry job find invoices stuck in "sending" and give up after a fixed number of attempts.
     */
    public function up(): void
    {
        Schema::table('invoices', static function (Blueprint $table): void {
            $table->unsignedTinyInteger('send_attempts')->default(0)->after('status');
            $table->timestamp('last_send_attempt_at')->nullable()->after('send_attempts');
            $table->index(['status', 'last_send_attempt_at']);
        });
    }

    public function down(): void
    {
        Schema::table('invoices', static function (Blueprint $table): void {
            $table->dropIndex(['status', 'last_send_attempt_at']);
            $table->dropColumn(['send_attempts', 'last_send_attempt_at']);
        });
    }
};
