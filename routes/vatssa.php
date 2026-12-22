<?php

use App\Http\Controllers\VatssaDiscordRuleController;
use App\Http\Controllers\VatssaDiscordSyncController;
use App\Http\Controllers\VatssaGroupController;
use App\Http\Controllers\VatssaMemberRefreshController;
use App\Http\Controllers\VatssaNoShowController;
use App\Http\Controllers\VatssaPauseController;
use App\Http\Controllers\VatssaQueryUserController;
use App\Http\Controllers\VatssaRequestController;
use App\Http\Controllers\VatssaTerminalController;
use App\Http\Controllers\VatssaTerminalStatsController;
use App\Http\Controllers\VatssaTheoryAdminController;
use App\Http\Controllers\VatssaTheoryController;
use App\Http\Controllers\VatssaTheoryListController;
use App\Http\Controllers\VatssaTheoryPagesController;
use App\Http\Controllers\VatssaTrainingFlagController;
use App\Services\VatssaTrainingFlags;
use Illuminate\Support\Facades\Route;

/*
| VATSSA routes. Loaded by VatssaServiceProvider with the same middleware as
| the authenticated group in routes/web.php: web, auth, activity, suspended.
*/

// The hand-set theory mark, until the theory stage is on.
Route::post('/training/{training}/action/theory', [VatssaTheoryController::class, 'mark'])->name('training.action.theory');

// Theory stage. Rights in VatssaTheoryStage::gates() and config/roles.php.
Route::get('/trainings/theory', [VatssaTheoryListController::class, 'index'])->name('vatssa.theory.list');
Route::prefix('training/{training}/vatssa')->name('vatssa.training.')->group(function () {
    Route::post('/theory', [VatssaTheoryController::class, 'state'])->name('theory');
    Route::post('/attempts', [VatssaTheoryController::class, 'grantAttempts'])->name('attempts');
    Route::post('/attempts/revoke', [VatssaTheoryController::class, 'revokeAttempts'])->name('attempts.revoke');
    Route::post('/requirement', [VatssaTheoryController::class, 'requirementOverride'])->name('requirement');
    Route::post('/moodle-link', [VatssaTheoryController::class, 'linkMoodle'])->name('moodle-link');
    Route::post('/moodle-retry', [VatssaTheoryController::class, 'retry'])->name('moodle-retry');
    Route::post('/queue-date', [VatssaTheoryController::class, 'queueDate'])->name('queue-date');
    Route::post('/mentor-lost', [VatssaTheoryController::class, 'mentorLost'])->name('mentor-lost');
    Route::post('/interest', [VatssaTheoryController::class, 'checkInterest'])->name('interest');
    Route::post('/priority', [VatssaTheoryController::class, 'priority'])->name('priority');
    Route::post('/pause', [VatssaPauseController::class, 'pause'])->name('pause');
    Route::post('/resume', [VatssaPauseController::class, 'resume'])->name('resume');
    Route::post('/no-show', [VatssaNoShowController::class, 'store'])->name('no-show');
    Route::post('/no-show/{noShow}/remove', [VatssaNoShowController::class, 'destroy'])->name('no-show.remove');
});
// Requests and tasks: on the training's row on Open requests and on the training page (VatssaRequestController).
Route::post('/training/{training}/vatssa/request', [VatssaRequestController::class, 'store'])->middleware('throttle:20,60')->name('vatssa.training.request');
Route::get('/requests/special', [VatssaRequestController::class, 'index'])->name('vatssa.requests.index');
Route::get('/reports/pipeline', [VatssaTheoryPagesController::class, 'pipeline'])->name('vatssa.stats.pipeline');
Route::post('/requests/{vatssaRequest}/done', [VatssaRequestController::class, 'complete'])->name('vatssa.requests.done');
Route::post('/requests/{vatssaRequest}/decline', [VatssaRequestController::class, 'decline'])->name('vatssa.requests.decline');
Route::get('/vatssa/training-options/{user}', [VatssaTheoryPagesController::class, 'trainingOptions'])->name('vatssa.training-options');
Route::get('/my-training', [VatssaTheoryPagesController::class, 'myTraining'])->name('vatssa.my-training');
Route::get('/reports/theory', [VatssaTheoryPagesController::class, 'stats'])->name('vatssa.stats.theory');
Route::prefix('admin/vatssa')->name('vatssa.admin.')->controller(VatssaTheoryAdminController::class)->group(function () {
    Route::get('/theory-exams', 'exams')->name('theory-exams');
    Route::post('/theory-exams', 'saveExam')->name('theory-exams.save');
    Route::post('/theory-exams/{exam}/delete', 'deleteExam')->name('theory-exams.delete');
    Route::get('/templates', 'templates')->name('templates');
    Route::post('/templates', 'saveTemplate')->name('templates.save');
    Route::post('/templates/area', 'saveAreaText')->name('templates.area');
});
foreach (array_keys(VatssaTrainingFlags::FLAGS) as $flag) {
    Route::post("/training/{training}/action/{$flag}", [VatssaTrainingFlagController::class, 'update'])
        ->defaults('flag', $flag)
        ->name("training.action.{$flag}");
}
Route::post('/user/{user}/refresh', [VatssaMemberRefreshController::class, 'store'])
    ->middleware('throttle:20,1,vatssa-member-refresh')->name('vatssa.user.refresh');
Route::post('/user/{user}/discord-sync', [VatssaDiscordSyncController::class, 'store'])
    ->middleware('throttle:30,1,vatssa-discord-button')->name('vatssa.user.discord-sync');
Route::get('/discord/members', [VatssaDiscordSyncController::class, 'index'])->name('vatssa.discord.members');
Route::prefix('discord/rules')->whereNumber('rule')->name('vatssa.discord.rules.')->controller(VatssaDiscordRuleController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('/new', 'create')->name('create');
    Route::get('/{rule}', 'edit')->name('edit');
});

// Groups: named lists of people by VATSIM ID. Rights in VatssaGroup.
Route::prefix('groups')->whereNumber('group')->name('vatssa.groups.')->controller(VatssaGroupController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'store')->name('store');
    Route::get('/{group}', 'show')->name('show');
    Route::patch('/{group}', 'update')->name('update');
    Route::delete('/{group}', 'destroy')->name('destroy');
    Route::post('/{group}/members', 'addMembers')->name('members.add');
    Route::post('/{group}/members/remove', 'removeMembers')->name('members.remove');
    Route::post('/{group}/managers', 'addManager')->name('managers.add');
    Route::post('/{group}/managers/{manager}/remove', 'removeManager')->name('managers.remove');
    Route::post('/{group}/archive', 'archive')->name('archive');
});

// Terminal log: every VATSIM terminal profile opened (11 Dec 2026). Rights: vatssa.terminal.* in config/roles.php.
Route::prefix('terminal')->name('vatssa.terminal.')->group(function () {
    Route::get('/', [VatssaTerminalController::class, 'index'])->name('index');
    Route::get('/log', [VatssaTerminalController::class, 'create'])->name('create');
    Route::post('/log', [VatssaTerminalController::class, 'store'])->middleware('throttle:30,1')->name('store');
    Route::post('/comment-draft', [VatssaTerminalController::class, 'draftComment'])->middleware('throttle:60,1')->name('comment-draft');
    Route::get('/statistics', [VatssaTerminalStatsController::class, 'index'])->name('stats');
    Route::get('/statistics/{snapshot}', [VatssaTerminalStatsController::class, 'period'])->whereNumber('snapshot')->name('stats.period');
    Route::get('/{terminalQuery}', [VatssaTerminalController::class, 'show'])->whereNumber('terminalQuery')->name('show');
});
// Query user: a VATSIM ID's public record, live. Any staff member. Paced: VATSIM's limit is shared by the server.
Route::get('/query-user', [VatssaQueryUserController::class, 'show'])->middleware('throttle:10,1')->name('vatssa.query-user');
