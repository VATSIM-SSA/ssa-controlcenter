<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * VATSSA: mentor requests. No assignee: every Pipeline Coordinator, ATM and admin sees the
 * board, split by pipeline, and anyone of them completes or declines. Kept indefinitely.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vatssa_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('training_id')->index();
            $table->unsignedBigInteger('user_id')->index();          // the student
            $table->string('type', 20);                                // solo | exam_ready | loa | other | rating_upgrade
            $table->string('message', 1000);
            $table->date('until')->nullable();                         // leave of absence end date
            $table->boolean('release_mentor')->nullable();             // leave of absence: the mentor chose to be released (null: staff decide)
            $table->unsignedBigInteger('rating_id')->nullable();       // rating upgrade: the rating passed
            $table->unsignedBigInteger('task_id')->nullable();         // rating upgrade: upstream's completed task written on done
            $table->unsignedBigInteger('created_by');
            $table->string('status', 10)->default('open')->index();    // open | done | declined
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->string('closed_note', 500)->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vatssa_requests');
    }
};
