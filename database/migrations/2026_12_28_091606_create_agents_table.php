<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('agents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained();
            $table->string('name')->nullable(false);
            $table->string('phone')->nullable(false);
            $table->float('lat');
            $table->float('lon');
            $table->geography('location', subtype: 'point', srid: 4326)
                ->storedAs('ST_MakePoint(lon, lat)::geography');
            $table->string('status');
            $table->timestamp('location_last_updated_at');
            $table->timestamps();

            $table->spatialIndex('location');
        });

        DB::statement('CREATE INDEX agents_location_bbox_idx ON agents USING gist ((location::geometry))');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('agents');
    }
};
