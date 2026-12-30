<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Searching people by a chain code looks up nodes by chain across every
     * tree; the existing (family_tree_id, chain) index needs a tree first.
     * Holding person_id answers the lookup from the index alone.
     */
    public function up(): void
    {
        Schema::table('family_tree_nodes', function (Blueprint $table) {
            $table->index(['chain', 'person_id'], 'ft_nodes_chain_lookup_idx');
        });
    }

    public function down(): void
    {
        Schema::table('family_tree_nodes', function (Blueprint $table) {
            $table->dropIndex('ft_nodes_chain_lookup_idx');
        });
    }
};
