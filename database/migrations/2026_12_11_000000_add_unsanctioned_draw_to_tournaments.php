<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            $table->unsignedTinyInteger('unsanctioned_boxes')->default(4);
            $table->string('unsanctioned_unused_pair', 2)->nullable();
            $table->json('unsanctioned_draw')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tournaments', fn (Blueprint $table) => $table->dropColumn([
            'unsanctioned_boxes', 'unsanctioned_unused_pair', 'unsanctioned_draw',
        ]));
    }
};
