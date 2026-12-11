<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// VATSSA: the theory stage. Side tables only, so upstream migrations on `trainings`
// never collide. `trainings.theory_completed` stays as a cache of the theory state
// (true for Passed, Overridden and Not required) so existing badges keep working.
return new class extends Migration
{
    public function up(): void
    {
        // Which Moodle exam belongs to which rating or endorsement.
        Schema::create('vatssa_theory_exams', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('rating_id')->unique();
            $table->unsignedBigInteger('moodle_course_id');
            $table->unsignedBigInteger('moodle_quiz_id');
            $table->unsignedBigInteger('moodle_cmid')->nullable();
            $table->unsignedBigInteger('override_group_id')->nullable();
            $table->json('lower_course_ids')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        // Every attempt, and every permanent override. A pass belongs to the rating.
        Schema::create('vatssa_theory_results', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('rating_id');
            $table->unsignedBigInteger('moodle_quiz_id')->nullable();
            $table->unsignedBigInteger('moodle_attempt_id')->nullable()->unique();
            $table->unsignedInteger('attempt_number')->nullable();
            $table->decimal('score_percent', 5, 2)->nullable();
            $table->boolean('passed')->default(false);
            $table->timestamp('finished_at')->nullable();
            $table->string('source', 10)->default('moodle'); // moodle | override
            $table->unsignedBigInteger('override_by')->nullable();
            $table->string('override_reason', 500)->nullable();
            $table->timestamps();
            $table->index(['user_id', 'rating_id']);
        });

        // One row per training: the theory stage's state.
        Schema::create('vatssa_training_meta', function (Blueprint $table) {
            $table->unsignedBigInteger('training_id')->primary();
            $table->string('theory_state', 15)->default('not_passed'); // not_passed | passed | overridden | not_required
            $table->string('theory_state_reason', 500)->nullable();
            $table->unsignedBigInteger('theory_state_by')->nullable();
            $table->timestamp('theory_state_at')->nullable();
            $table->string('override_scope', 10)->nullable(); // training | permanent
            $table->timestamp('queue_date')->nullable()->index();
            $table->timestamp('mentor_lost_at')->nullable();     // on the priority list since (lost a mentor, or moved there)
            $table->string('priority_reason', 300)->nullable();
            $table->date('paused_until')->nullable();
            $table->string('pause_reason', 1000)->nullable(); // as long as a request's message
            $table->unsignedBigInteger('discord_override_by')->nullable();
            $table->string('discord_override_reason', 500)->nullable();
            $table->unsignedBigInteger('moodle_override_by')->nullable();
            $table->string('moodle_override_reason', 500)->nullable();
            $table->string('moodle_sync_state', 12)->default('pending'); // pending | ok | failed | no_account | skipped
            $table->string('moodle_sync_error', 500)->nullable();
            $table->timestamp('moodle_sync_since')->nullable();
            $table->boolean('moodle_alerted')->default(false);
            $table->boolean('enrolled')->default(false);
            $table->boolean('attempts_reset')->default(false);
            $table->unsignedInteger('attempts_granted')->default(0);
            $table->timestamps();
        });

        Schema::create('vatssa_queue_date_history', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('training_id')->index();
            $table->timestamp('old_date')->nullable();
            $table->timestamp('new_date')->nullable();
            $table->string('reason', 500);
            $table->unsignedBigInteger('changed_by')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        // Only for Moodle accounts whose username is not the CID.
        Schema::create('vatssa_moodle_links', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->primary();
            $table->unsignedBigInteger('moodle_user_id')->unique(); // one member per account
            $table->unsignedBigInteger('linked_by')->nullable();
            $table->timestamps();
        });

        Schema::create('vatssa_message_templates', function (Blueprint $table) {
            $table->string('key', 40)->primary();
            $table->string('subject', 150);
            $table->text('body');
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('vatssa_email_log', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->unsignedBigInteger('training_id')->nullable()->index();
            $table->string('to_address', 255);
            $table->string('subject', 255);
            $table->mediumText('body')->nullable();
            $table->string('source', 150)->nullable();
            $table->string('category', 10); // training | other
            $table->timestamp('sent_at')->useCurrent()->index();
        });

        Schema::create('vatssa_staff_alerts', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 30);
            $table->string('message', 1500);
            $table->json('payload')->nullable();
            $table->string('state', 10)->default('pending')->index(); // pending | leased | sent | failed
            $table->timestamp('lease_until')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('detail', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('sent_at')->nullable();
        });

        Schema::create('vatssa_wait_estimates', function (Blueprint $table) {
            $table->unsignedBigInteger('area_id');
            $table->unsignedBigInteger('rating_id');
            $table->decimal('avg_days', 7, 1)->nullable();
            $table->unsignedInteger('sample_size')->default(0);
            $table->timestamp('computed_at');
            $table->primary(['area_id', 'rating_id']);
        });
    }

    public function down(): void
    {
        foreach (['vatssa_wait_estimates', 'vatssa_staff_alerts', 'vatssa_email_log', 'vatssa_message_templates',
            'vatssa_moodle_links', 'vatssa_queue_date_history', 'vatssa_training_meta', 'vatssa_theory_results',
            'vatssa_theory_exams'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
