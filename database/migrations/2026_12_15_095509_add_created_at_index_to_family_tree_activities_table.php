<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Staff read the whole activity history newest first; without this index
     * every page sorted the full table.
     */
    public function up(): void
    {
        Schema::table('family_tree_activities', function (Blueprint $table) {
            $table->index(['created_at', 'id'], 'ft_activities_created_idx');
        });
    }

    public function down(): void
    {
        Schema::table('family_tree_activities', function (Blueprint $table) {
            $table->dropIndex('ft_activities_created_idx');
        });
    }
};
