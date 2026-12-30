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
            $collection->index(['case_group', 'sample_key'], 'toll_troll_case_group_index');
            $collection->index(['dataset', 'sample_key'], 'toll_troll_case_dataset_index');
        });
        Schema::create('toll_troll_case_reviews', function (Blueprint $collection) {
            $collection->unique(['case_group', 'sample_key'], 'toll_troll_case_review_unique');
        });
        Schema::create('toll_troll_case_review_history', function (Blueprint $collection) {
            $collection->unique(['case_review_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('toll_troll_case_review_history');
        Schema::dropIfExists('toll_troll_case_reviews');
        Schema::table('toll_troll_annotations', function (Blueprint $collection) {
            $collection->dropIndex('toll_troll_case_group_index');
            $collection->dropIndex('toll_troll_case_dataset_index');
        });
    }
};
