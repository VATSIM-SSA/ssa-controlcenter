<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * VATSSA: Moodle's export gives completion times to the minute, so two attempts at one exam in the same
 * minute shared a key and the second overwrote the first (Sourcery, PR 70). `seq` numbers those within
 * one import file; rows already stored are the first of their minute (0).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vatssa_archived_exam_results', function (Blueprint $table) {
            $table->unsignedSmallInteger('seq')->default(0)->after('finished_at');
        });
        Schema::table('vatssa_archived_exam_results', function (Blueprint $table) {
            $table->dropUnique('vatssa_archived_exam_unique');
            $table->unique(['user_id', 'rating_id', 'exam', 'finished_at', 'seq'], 'vatssa_archived_exam_unique');
        });
    }

    public function down(): void
    {
        Schema::table('vatssa_archived_exam_results', function (Blueprint $table) {
            $table->dropUnique('vatssa_archived_exam_unique');
            $table->unique(['user_id', 'rating_id', 'exam', 'finished_at'], 'vatssa_archived_exam_unique');
        });
        Schema::table('vatssa_archived_exam_results', function (Blueprint $table) {
            $table->dropColumn('seq');
        });
    }
};
