<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * VATSSA: no-shows per training (Daniël, 6 Dec). Policy: the student is warned after the second, and the
 * training may close after the third. A removed no-show is kept, with who removed it and why.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vatssa_no_shows', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('training_id')->index();
            $table->date('session_on')->nullable();                    // the missed session; null when it came from a request
            $table->string('note', 1000)->nullable();
            $table->unsignedBigInteger('request_id')->nullable();      // the mentor's No-show request it came from
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('removed_by')->nullable();
            $table->string('removed_reason', 500)->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vatssa_no_shows');
    }
};
