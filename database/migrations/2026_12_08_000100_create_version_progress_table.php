<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Filling progress of each version, one row per day where something changed: the counters as
 * they stood at the end of that day. Derived data, written by the application when a user saves
 * (no scheduled task), so it carries no userstamps. Rows before the first save after delivery are
 * reconstructed from the history and dates already held (`reconstructed`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('version_progress', function (Blueprint $table) {
            $table->id();
            $table->foreignId('version_id')->constrained()->cascadeOnDelete();
            $table->date('recorded_on');
            $table->json('metrics');
            $table->boolean('reconstructed')->default(false);
            $table->timestamps();
            $table->unique(['version_id', 'recorded_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('version_progress');
    }
};
