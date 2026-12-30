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
            $table->string('case_group', 64)->nullable();
            $table->index(['case_group', 'sample_key'], 'toll_troll_case_group_index');
            $table->index(['dataset', 'sample_key'], 'toll_troll_case_dataset_index');
        });
        Schema::create('toll_troll_case_reviews', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('case_group', 64);
            $table->string('sample_key');
            $table->text('expected');
            $table->unsignedInteger('version');
            $table->boolean('complete');
            $table->string('annotation_signature', 64);
            $table->string('reviewer_id');
            $table->timestamps();
            $table->unique(['case_group', 'sample_key'], 'toll_troll_case_review_unique');
        });
        Schema::create('toll_troll_case_review_history', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('case_review_id')->constrained('toll_troll_case_reviews')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->text('expected');
            $table->string('reviewer_id');
            $table->timestamp('created_at');
            $table->unique(['case_review_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('toll_troll_case_review_history');
        Schema::dropIfExists('toll_troll_case_reviews');
        Schema::table('toll_troll_annotations', function (Blueprint $table) {
            $table->dropIndex('toll_troll_case_group_index');
            $table->dropIndex('toll_troll_case_dataset_index');
            $table->dropColumn('case_group');
        });
    }
};
