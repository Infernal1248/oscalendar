<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meteo_last_requests', function (Blueprint $table) {
            $table->json('recent_lists')->nullable();
        });

        Schema::create('meteo_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('airports', 400);
            $table->index(['user_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meteo_templates');
        Schema::table('meteo_last_requests', function (Blueprint $table) {
            $table->dropColumn('recent_lists');
        });
    }
};
