<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('handle');
            $table->string('display_name')->nullable();
            $table->text('bio')->nullable();
            $table->unsignedBigInteger('likes')->nullable();
            $table->unsignedBigInteger('revision')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('next_refresh_at')->nullable()->index();
            $table->timestamp('refresh_queued_at')->nullable()->index();
            $table->timestamp('last_attempted_at')->nullable();
            $table->timestamp('last_succeeded_at')->nullable();
            $table->timestamp('last_failed_at')->nullable();
            $table->string('last_error_code')->nullable();
            $table->text('last_error_message')->nullable();
            $table->timestamps();

            $table->unique(['account_id', 'handle']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('profiles');
    }
};
