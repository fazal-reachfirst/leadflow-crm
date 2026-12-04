<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Team invitations (milestone-3-plan §2.1). Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workspace_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('email', 255);
            // 'admin' or 'member' — never 'owner' (D-M3-1).
            $table->string('role', 20);
            // SHA-256 of the plain token; the plain token is never stored (§4.2).
            $table->char('token_hash', 64)->unique();
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            // Equals `email` while the invitation is open, NULL once closed, so the
            // unique index below allows only one open invitation per email.
            $table->string('pending_email', 255)->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->foreignId('accepted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('last_sent_at')->nullable();
            $table->unsignedSmallInteger('send_count')->default(1);
            $table->timestamps();

            $table->unique(['workspace_id', 'pending_email']);
            $table->index(['workspace_id', 'accepted_at', 'revoked_at']);
            $table->index('email');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_invitations');
    }
};
