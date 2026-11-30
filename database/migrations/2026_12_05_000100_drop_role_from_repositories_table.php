<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A repository no longer has a role: backend and frontend stacks come from the components.
     */
    public function up(): void
    {
        Schema::table('repositories', function (Blueprint $table) {
            $table->dropColumn('role');
        });
    }

    /**
     * The role comes back as « other »; the former values cannot be recovered.
     */
    public function down(): void
    {
        Schema::table('repositories', function (Blueprint $table) {
            $table->enum('role', ['backend', 'frontend', 'other'])->default('other')->after('web_url');
        });
    }
};
