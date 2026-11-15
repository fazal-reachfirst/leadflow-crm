<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('workspaces', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            // A plain unique index also covers soft-deleted rows, so a slug is never reused.
            $table->string('slug', 140)->unique();
            $table->string('timezone', 64)->default('UTC');
            $table->char('country', 2)->nullable();
            $table->string('industry', 50)->nullable();
            $table->string('website', 255)->nullable();
            $table->timestamp('onboarded_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('workspaces');
    }
};
