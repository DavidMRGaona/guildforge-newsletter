<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Accounts that ticked the newsletter box on registering and have not verified their address
     * yet. Never the address nor the name: whose it is and when, only until then.
     */
    public function up(): void
    {
        Schema::create('newsletter_registration_choices', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->primary()->constrained('users')->cascadeOnDelete();
            // Milliseconds since the epoch, as in newsletter_pending_erasures: tells which came first
            $table->unsignedBigInteger('asked_ms')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('newsletter_registration_choices');
    }
};
