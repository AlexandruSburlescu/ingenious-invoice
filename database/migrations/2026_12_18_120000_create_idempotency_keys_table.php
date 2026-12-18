<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('idempotency_keys', static function (Blueprint $table): void {
            $table->id();
            $table->string('scope', 191);          // "POST api/invoices"
            // sha256 of the client's Idempotency-Key: case-sensitive on every database
            // (MySQL's default collation would treat "abc" and "ABC" as the same key).
            $table->char('key_hash', 64);
            $table->char('request_hash', 64);      // sha256 fingerprint of the request
            $table->string('status', 16);          // in_progress | completed
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->text('response_headers')->nullable();
            $table->longText('response_body')->nullable();
            $table->timestamp('locked_at');
            $table->timestamp('expires_at')->index();
            $table->timestamps();

            $table->unique(['scope', 'key_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
    }
};
