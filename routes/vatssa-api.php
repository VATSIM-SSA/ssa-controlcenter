<?php

use App\Http\Controllers\VatssaDiscordSyncController;
use App\Http\Controllers\VatssaGroupController;
use App\Http\Controllers\VatssaMoodlePushController;
use App\Http\Controllers\VatssaStaffAlertController;
use App\Http\Middleware\VatssaDiscordBotToken;
use App\Http\Middleware\VatssaMoodleToken;
use Illuminate\Support\Facades\Route;

/*
| VATSSA API routes for the Discord role sync bot. Loaded by VatssaServiceProvider
| under /api with bindings, not upstream's api group, and its own rate limits. The bot
| makes about two calls per member, so a rule change needs far more than an API client. Every route needs the bot's own token
| (VATSSA_DISCORD_BOT_TOKEN); a CC API key opens none of them.
*/

Route::middleware([VatssaDiscordBotToken::class, 'throttle:3000,1,vatssa-discord-bot'])->group(function () {
    Route::post('/vatssa/discord-queue/claim', [VatssaDiscordSyncController::class, 'claim'])
        ->name('api.vatssa.discord-queue.claim');
    Route::post('/vatssa/discord-queue/{cid}/result', [VatssaDiscordSyncController::class, 'result'])
        ->whereNumber('cid')->name('api.vatssa.discord-queue.result');
    Route::post('/vatssa/discord-members', [VatssaDiscordSyncController::class, 'members'])
        ->name('api.vatssa.discord-members');
    Route::post('/vatssa/discord-roles', [VatssaDiscordSyncController::class, 'roles'])
        ->name('api.vatssa.discord-roles');
    Route::post('/vatssa/discord-guild-roles', [VatssaDiscordSyncController::class, 'guildRoles'])
        ->name('api.vatssa.discord-guild-roles');
    Route::post('/vatssa/controller-names', [VatssaDiscordSyncController::class, 'controllerNames'])
        ->name('api.vatssa.controller-names');
    Route::post('/vatssa/controller-authorisation', [VatssaDiscordSyncController::class, 'controllerAuthorisation'])
        ->name('api.vatssa.controller-authorisation');
    // Staff alerts: the bot claims, posts in the staff alerts channel, and reports back.
    Route::post('/vatssa/staff-alerts/claim', [VatssaStaffAlertController::class, 'claim'])
        ->name('api.vatssa.staff-alerts.claim');
    Route::post('/vatssa/staff-alerts/{alert}/result', [VatssaStaffAlertController::class, 'result'])
        ->whereNumber('alert')->name('api.vatssa.staff-alerts.result');
});

// The local_vatssa Moodle plugin: first login and exam attempts. Its own token
// (VATSSA_MOODLE_PUSH_TOKEN); Caddy refuses the path from outside.
Route::middleware([VatssaMoodleToken::class, 'throttle:600,1,vatssa-moodle'])->group(function () {
    Route::post('/vatssa/moodle/login', [VatssaMoodlePushController::class, 'login'])->name('api.vatssa.moodle.login');
    Route::post('/vatssa/moodle/attempt', [VatssaMoodlePushController::class, 'attempt'])->name('api.vatssa.moodle.attempt');
});

// Groups for any CC API key (read-only is enough), like upstream's /api/users.
Route::middleware(['throttle:600,1,vatssa-api', 'api-token'])->group(function () {
    Route::get('/vatssa/groups', [VatssaGroupController::class, 'apiIndex'])->name('api.vatssa.groups.index');
    Route::get('/vatssa/members/{cid}', [VatssaGroupController::class, 'apiMember'])->whereNumber('cid')->name('api.vatssa.members.show');
});
