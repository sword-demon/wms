<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recommendation_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained()->restrictOnDelete();
            $table->foreignId('document_line_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('recommendation_type', 30);
            $table->json('recommended');
            $table->json('selected');
            $table->string('override_reason', 500)->nullable();
            $table->dateTime('created_at')->index();

            $table->index(['document_id', 'document_line_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recommendation_decisions');
    }
};
