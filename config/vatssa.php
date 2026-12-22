<?php

// VATSSA-owned settings. Values come from .env; nothing secret is written here.
return [
    // Bearer token the Discord role sync bot uses to report sync results.
    // Unset: the result endpoint refuses everyone.
    'discord_bot_token' => env('VATSSA_DISCORD_BOT_TOKEN'),

    // Off: VATSIM's answers are stored and previewed (vatssa:vatsim-leavers), `users` is not
    // touched. On: `users` follows VATSIM, and upstream's 05:00 job closes leavers' trainings.
    'vatsim_write_users' => filter_var(env('VATSSA_VATSIM_WRITE_USERS', false), FILTER_VALIDATE_BOOL),

    // Theory stage: Moodle (training.vatssa.com). See docs-vatssa/theory-stage.md.
    'moodle' => [
        // Base URL CC uses to call Moodle's web services, e.g. http://moodle:8080 on the Docker network.
        'url' => env('VATSSA_MOODLE_URL'),
        // Web service token of Moodle's dedicated CC service user.
        'token' => env('VATSSA_MOODLE_TOKEN'),
        // What the local_vatssa plugin sends to CC (X-VATSSA-Token). At least 32 characters, or closed.
        'push_token' => env('VATSSA_MOODLE_PUSH_TOKEN'),
        // Public link to the training platform, used in emails.
        'public_url' => env('VATSSA_MOODLE_PUBLIC_URL', 'https://training.vatssa.com'),
        // Attempts a student gets per exam on each new training.
        'attempts_per_training' => 3,
    ],

    // Off: CC behaves as before (no Theory list filtering, no lock, no Active gate, no Discord
    // closure, solo check unchanged). Results, the email log and the admin pages work either
    // way. Turn on after vatssa:theory-backfill and once the exams are mapped.
    'theory_stage' => filter_var(env('VATSSA_THEORY_STAGE', false), FILTER_VALIDATE_BOOL),

    // Needs theory_stage. Off: no automatic enrolment, status moves or theory emails, and upstream's own training
    // emails are not replaced. Results, lists, gates and overrides work either way. Turn on
    // only once the email texts are approved.
    'theory_automation' => filter_var(env('VATSSA_THEORY_AUTOMATION', false), FILTER_VALIDATE_BOOL),

    // The Discord bot going quiet (vatssa:bot-watch): an email to tech, and a Discord webhook when set (22 Dec).
    'tech_alert_email' => env('VATSSA_TECH_ALERT_EMAIL', 'tech@vatssa.com'),
    'tech_alert_webhook' => env('VATSSA_TECH_ALERT_WEBHOOK'),

    // Reply-To when the training's area has no contact email.
    'reply_to_default' => env('VATSSA_REPLY_TO', 'atc.training@vatssa.com'),

    // Terminal log: the transfer outcome emails. Unset reply_to: the mailer's own From.
    'terminal' => [
        'reply_to' => env('VATSSA_TERMINAL_REPLY_TO'),
        'website_url' => env('VATSSA_WEBSITE_URL', 'https://vatssa.com'),
        // The Discord invite. Unset: the email links the website instead.
        'discord_url' => env('VATSSA_DISCORD_INVITE'),
    ],
];
