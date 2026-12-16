<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// VATSSA: the Terminal log (11 Dec 2026). One row per VATSIM terminal profile opened, with
// what was done while it was open. Replaces the Terminal Management and Transfer In sheets.
// CIDs are stored as numbers, never as keys to users: most members looked up, and some staff
// in the old sheets, have no CC account. Only verdicts are kept, never terminal data.
// Roster snapshots: the division list as it stood on the 1st and 15th, for join/leave statistics.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vatssa_terminal_comments', function (Blueprint $table) {
            $table->string('code', 20)->primary();
            $table->string('label', 60);
            $table->text('text');
            $table->boolean('active')->default(true);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('vatssa_terminal_queries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('cid')->index();
            $table->string('member_name', 120)->nullable();
            $table->string('reason', 20)->index();
            $table->string('reason_other', 255)->nullable();
            $table->boolean('opened_in_error')->default(false);
            // What happened, when a profile was opened in error. Required then.
            $table->string('opened_in_error_reason', 500)->nullable();
            // Transfer in: approved / denied. Visiting check: accepted / not_accepted.
            $table->string('decision', 20)->nullable();
            $table->string('deny_reason', 20)->nullable();
            $table->string('deny_other', 500)->nullable();
            // The checks behind a transfer or visiting decision, as verdicts only:
            // disciplinary history in the last year (none / found), request from the account's
            // email (yes / no, transfers), and the TVCP requirements ticked before accepting.
            $table->string('check_disciplinary', 10)->nullable();
            $table->string('check_email', 10)->nullable();
            $table->json('requirements')->nullable();
            $table->string('previous_region', 8)->nullable();
            $table->string('previous_division', 10)->nullable();
            $table->string('previous_subdivision', 10)->nullable();
            // The outcome email: when it went. The address is used to send and never stored.
            $table->timestamp('email_sent_at')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('opened_by')->index();
            $table->timestamp('opened_at')->index();
            $table->string('source', 10)->default('cc'); // cc, or import (the old sheets)
            // The old sheet row an imported entry came from (QL:244, TI:55), so the import can run twice.
            $table->string('import_key', 20)->nullable()->unique();
            $table->timestamps();
        });

        Schema::create('vatssa_terminal_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('query_id')->constrained('vatssa_terminal_queries')->cascadeOnDelete();
            $table->string('type', 30);
            $table->string('from_value', 20)->nullable();
            $table->string('to_value', 20)->nullable();
            $table->string('comment_code', 20)->nullable();
            // A comment written by hand instead of a preset.
            $table->string('comment_text', 1000)->nullable();
            $table->boolean('fast_track')->default(false);
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->string('note', 500)->nullable();
            $table->timestamps();
            $table->unique(['query_id', 'type']);
        });

        Schema::create('vatssa_roster_snapshots', function (Blueprint $table) {
            $table->id();
            $table->timestamp('taken_at')->index();
            // When the nightly division pull behind it ran.
            $table->timestamp('pulled_at')->nullable();
            $table->unsignedInteger('member_count');
            $table->timestamps();
        });

        Schema::create('vatssa_roster_snapshot_members', function (Blueprint $table) {
            $table->foreignId('snapshot_id')->constrained('vatssa_roster_snapshots')->cascadeOnDelete();
            $table->unsignedBigInteger('cid');
            $table->tinyInteger('rating');
            $table->primary(['snapshot_id', 'cid']);
        });

        // The preset comments from the Terminal Management sheet, as they stood on 11 Dec 2026.
        // SSA-VT-016 was written SSA-VT-16 on the sheet's list and SSA-VT-016 in its log.
        $now = now();
        $presets = [
            ['SSA-VT-001', 'OBS to S1', 'SSA | MM - Member Rating Upgrade from OBS to S1 after successfully passing the Theory Exam, Mentor Sessions and Checkride.', true],
            ['SSA-VT-002', 'I1 Removal', 'SSA | DD - Instructor Rating (I1) removed as member is no longer an active member of the ATC Training Team. Changed to his previous permanent rating of C1.', true],
            ['SSA-VT-003', 'S1 to S2', 'SSA | MM - Member Rating Upgrade from S1 to S2 after successfully passing the Theory Exam, Mentor Sessions and Controller Practical Test (CPT).', true],
            ['SSA-VT-004', 'S2 to S3', 'SSA | MM - Member Rating Upgrade from S2 to S3 after successfully passing the Theory Exam, Mentor Sessions and Controller Practical Test (CPT).', true],
            ['SSA-VT-005', 'S3 to C1', 'SSA | MM - Member Rating Upgrade from S3 to C1 after successfully passing the Theory Exam, Mentor Sessions and Controller Practical Test (CPT).', true],
            ['SSA-VT-006', 'FT OBS to S1', "SSA | MM - Member Rating Upgrade from OBS to S1 after successfully passing an Introductory Session and the Theory Exam, as per the Division's Fast Track Path Policy.", true],
            ['SSA-VT-007', 'FT S1 to S2', "SSA | MM - Member Rating Upgrade from S1 to S2 as per the Division's Fast Track Path Policy to allow for the Candidate to Solo for an S3 Rating.", true],
            ['SSA-VT-008', 'FT S2 to S3', "SSA | MM - Member Rating Upgrade from S2 to S3 as per the Division's Fast Track Path Policy, following License Validation, S1 Theory Exam and S3 Checkride.", true],
            ['SSA-VT-009', 'Transfer Denied', 'SSA | MM - Member Transfer Request to VATSSA Denied due to TVCP 5.4, Disciplinary History in the Last 12 Months. Member has been informed.', true],
            ['SSA-VT-010', 'C1 to I1', 'SSA | DD - Member Rating Update from C1 to I1 as Member has been designated as an ATC Training Instructor. Member to retain Rating for as long as he maintains his duties within the ATC Training Department.', true],
            ['SSA-VT-011', 'C1 to C3', "SSA | DD - Member Rating Update from C1 to C3 in recognition for the members' extraordinary contribution to the Division and its community in the last few years as determined by the Division Director.", false],
            ['SSA-VT-012', 'I1 to I3', "SSA | DD - Member Rating Update from C1 to C3 in recognition for the members' extraordinary contribution to the Division and its community in the last few years as determined by the Division Director. As the Member currently holds an I1 Rating, the member's Rating is therefore updated to I3. Member to retain Rating for as long as he maintains his duties within the ATC Training Department, after which it will reverted to a C3 Rating", false],
            ['SSA-VT-013', 'TVCP Check', 'SSA | MM - CERT accessed for TVCP check, visiting controller request SSA.', true],
            ['SSA-VT-014', 'Staff Check', 'SSA | MM - CERT accessed for staff eligibility check, staff application in SSA.', true],
            ['SSA-VT-015', 'I3 Removal', 'SSA | DD - Instructor Rating (I3) removed as member is no longer an active member of the ATC Training Team. Changed to his previous permanent rating of C3.', true],
            ['SSA-VT-016', 'Transfer Request Denied', 'SSA | MM - CERT accessed for transfer request, transfer denied.', true],
        ];
        DB::table('vatssa_terminal_comments')->insert(array_map(fn ($p) => [
            'code' => $p[0], 'label' => $p[1], 'text' => $p[2], 'active' => $p[3], 'created_at' => $now, 'updated_at' => $now,
        ], $presets));
    }

    public function down(): void
    {
        Schema::dropIfExists('vatssa_roster_snapshot_members');
        Schema::dropIfExists('vatssa_roster_snapshots');
        Schema::dropIfExists('vatssa_terminal_actions');
        Schema::dropIfExists('vatssa_terminal_queries');
        Schema::dropIfExists('vatssa_terminal_comments');
    }
};
