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
        Schema::create('deliveries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('customer_id')->constrained();
            $table->foreignUuid('customer_address_id')->constrained();
            $table->foreignUuid('branch_id')->constrained();
            $table->foreignUuid('agent_id')->nullable()->constrained();
            $table->string('status')->default('new');
            $table->timestamp('assigned_at')->nullable(true);
            $table->timestamp('picked_up_at')->nullable(true);
            $table->timestamp('delivered_at')->nullable(true);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('deliveries');
    }
};
