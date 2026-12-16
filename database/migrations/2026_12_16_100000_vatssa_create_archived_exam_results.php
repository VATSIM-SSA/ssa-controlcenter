<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * VATSSA: results from the old, archived Moodle exam courses, imported from their CSV exports
 * (Daniël, 4 Dec). A record, kept for good, never a pass: only the backfill reads them, to give
 * students with an open training at go-live Pass by override with the real date.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vatssa_archived_exam_results', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index(); // the CID; the member may not be in CC yet
            $table->unsignedBigInteger('rating_id');
            $table->string('exam', 120); // the quiz as the export names it, e.g. "[ARCHIVED] S2 Theory Exam"
            $table->decimal('grade', 6, 2);
            $table->decimal('max_grade', 6, 2);
            $table->decimal('score_percent', 5, 2);
            $table->boolean('passed')->default(false); // at or above 80% of the maximum
            $table->timestamp('finished_at');
            $table->timestamps();
            $table->unique(['user_id', 'rating_id', 'exam', 'finished_at'], 'vatssa_archived_exam_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vatssa_archived_exam_results');
    }
};
