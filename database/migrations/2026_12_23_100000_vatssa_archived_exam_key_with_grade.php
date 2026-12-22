<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * VATSSA: an old exam attempt is keyed by member, exam, minute AND grade; `seq` only tells identical attempts
 * apart. Numbering by file order let a later export in another order overwrite a different attempt (Sourcery,
 * PR 75). Each step checks first, so it can run again after stopping halfway.
 */
return new class extends Migration
{
    private const TABLE = 'vatssa_archived_exam_results';

    private const INDEX = 'vatssa_archived_exam_unique';

    public function up(): void
    {
        if (Schema::hasIndex(self::TABLE, self::INDEX)) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropUnique(self::INDEX));
        }
        // Rows numbered by file order: renumber within each identical group (same member, exam, minute, grade).
        $rows = DB::table(self::TABLE)->orderBy('id')->get(['id', 'user_id', 'rating_id', 'exam', 'finished_at', 'grade']);
        $seen = [];
        foreach ($rows as $row) {
            $group = implode('|', [$row->user_id, $row->rating_id, $row->exam, $row->finished_at, $row->grade]);
            $seen[$group] = isset($seen[$group]) ? $seen[$group] + 1 : 0;
            DB::table(self::TABLE)->where('id', $row->id)->update(['seq' => $seen[$group]]);
        }
        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->unique(['user_id', 'rating_id', 'exam', 'finished_at', 'grade', 'seq'], self::INDEX);
        });
    }

    public function down(): void
    {
        if (Schema::hasIndex(self::TABLE, self::INDEX)) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropUnique(self::INDEX));
        }
        // Back to file-order numbering within the minute.
        $rows = DB::table(self::TABLE)->orderBy('id')->get(['id', 'user_id', 'rating_id', 'exam', 'finished_at']);
        $seen = [];
        foreach ($rows as $row) {
            $group = implode('|', [$row->user_id, $row->rating_id, $row->exam, $row->finished_at]);
            $seen[$group] = isset($seen[$group]) ? $seen[$group] + 1 : 0;
            DB::table(self::TABLE)->where('id', $row->id)->update(['seq' => $seen[$group]]);
        }
        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->unique(['user_id', 'rating_id', 'exam', 'finished_at', 'seq'], self::INDEX);
        });
    }
};
