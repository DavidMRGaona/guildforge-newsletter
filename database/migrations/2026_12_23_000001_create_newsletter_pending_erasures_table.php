<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Subscribers the provider still has to delete for good. Never the address, the name nor the
     * account: the hash the provider needs, encrypted, only until it is done.
     */
    public function up(): void
    {
        Schema::create('newsletter_pending_erasures', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('list_id', 32);
            // Encrypted; emptied once done
            $table->text('subscriber_hash')->nullable();
            // Signed with the application key: tells whether an address has an erasure
            $table->string('fingerprint', 64)->index();
            $table->dateTime('pending_since');
            // Milliseconds since the epoch, to tell what was asked for first. The erasure: sign-ups
            // asked for before it are dropped
            $table->unsignedBigInteger('asked_ms');
            // The last sign-up asked for on the site since then, if any
            $table->unsignedBigInteger('signup_asked_ms')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->dateTime('last_attempt_at')->nullable();
            $table->string('last_failure', 40)->nullable();
            $table->dateTime('notified_at')->nullable();
            $table->dateTime('completed_at')->nullable()->index();

            $table->unique(['list_id', 'fingerprint']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('newsletter_pending_erasures');
    }
};
