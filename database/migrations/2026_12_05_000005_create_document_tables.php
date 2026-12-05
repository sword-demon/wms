<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('documents', function (Blueprint $table) {
            $table->id();
            $table->string('doc_no', 30)->unique();
            $table->string('doc_type', 20)->index();
            $table->string('biz_type', 30)->nullable();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->foreignId('target_warehouse_id')->nullable()->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('partner_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('status', 20)->index();
            $table->foreignId('source_document_id')->nullable()->constrained('documents')->restrictOnDelete();
            $table->boolean('is_opening')->default(false);
            $table->string('scope_type', 20)->nullable();
            $table->json('scope_payload')->nullable();
            $table->dateTime('moved_from')->nullable();
            $table->dateTime('moved_to')->nullable();
            $table->string('remark', 500)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('approved_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('voided_at')->nullable();
            $table->timestamps();

            $table->index(['doc_type', 'status']);
            $table->index(['warehouse_id', 'created_at']);
        });

        Schema::create('document_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained()->restrictOnDelete();
            $table->foreignId('lot_id')->constrained()->restrictOnDelete();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->foreignId('to_location_id')->nullable()->constrained('locations')->restrictOnDelete();
            $table->decimal('quantity', 15, 3)->nullable();
            $table->decimal('snapshot_quantity', 15, 3)->nullable();
            $table->decimal('counted_quantity', 15, 3)->nullable();
            $table->string('remark', 255)->nullable();
            $table->timestamps();

            $table->index('document_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_lines');
        Schema::dropIfExists('documents');
    }
};
