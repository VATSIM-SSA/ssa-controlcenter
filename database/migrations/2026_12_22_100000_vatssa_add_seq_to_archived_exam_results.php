<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * VATSSA: Moodle's export gives completion times to the minute, so two attempts at one exam in the same
 * minute shared a key and the second overwrote the first (Sourcery, PR 70). `seq` numbers those within
 * one import file; rows already stored are the first of their minute (0).
 */
return new class extends Migration
{
    /** Each step checks first, so a run that stopped halfway can be run again (Sourcery, PR 75). */
    public function up(): void
    {
        if (! Schema::hasColumn('vatssa_archived_exam_results', 'seq')) {
            Schema::table('vatssa_archived_exam_results', function (Blueprint $table) {
                $table->unsignedSmallInteger('seq')->default(0)->after('finished_at');
            });
        }
        if (Schema::hasIndex('vatssa_archived_exam_results', 'vatssa_archived_exam_unique')) {
            Schema::table('vatssa_archived_exam_results', fn (Blueprint $table) => $table->dropUnique('vatssa_archived_exam_unique'));
        }
        Schema::table('vatssa_archived_exam_results', function (Blueprint $table) {
            $table->unique(['user_id', 'rating_id', 'exam', 'finished_at', 'seq'], 'vatssa_archived_exam_unique');
        });
    }

    /** Back to one row per minute: the extra same-minute attempts go first, or the old key cannot be built. */
    public function down(): void
    {
        DB::table('vatssa_archived_exam_results')->where('seq', '>', 0)->delete();
        if (Schema::hasIndex('vatssa_archived_exam_results', 'vatssa_archived_exam_unique')) {
            Schema::table('vatssa_archived_exam_results', fn (Blueprint $table) => $table->dropUnique('vatssa_archived_exam_unique'));
        }
        Schema::table('vatssa_archived_exam_results', function (Blueprint $table) {
            $table->unique(['user_id', 'rating_id', 'exam', 'finished_at'], 'vatssa_archived_exam_unique');
        });
        if (Schema::hasColumn('vatssa_archived_exam_results', 'seq')) {
            Schema::table('vatssa_archived_exam_results', fn (Blueprint $table) => $table->dropColumn('seq'));
        }
    }
};
