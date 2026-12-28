<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use MongoDB\Laravel\Schema\Blueprint;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('toll_troll_annotations', function (Blueprint $collection) {
            $collection->index(['dataset', 'label', 'created_at', '_id'], 'toll_troll_annotations_pending_index');
        });
    }

    public function down(): void
    {
        Schema::table('toll_troll_annotations', function (Blueprint $collection) {
            $collection->dropIndex('toll_troll_annotations_pending_index');
        });
    }
};
