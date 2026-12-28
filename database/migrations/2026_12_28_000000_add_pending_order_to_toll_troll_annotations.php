<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('toll_troll_annotations', function (Blueprint $table) {
            $table->index(['dataset', 'label', 'created_at', 'id'], 'toll_troll_annotations_pending_index');
        });
    }

    public function down(): void
    {
        Schema::table('toll_troll_annotations', function (Blueprint $table) {
            $table->dropIndex('toll_troll_annotations_pending_index');
        });
    }
};
