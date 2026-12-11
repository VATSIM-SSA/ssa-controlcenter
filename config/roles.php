<?php

// VATSSA config/roles.php: drafted 2026-08-26 against upstream v7.0.0.
// This is the ONLY upstream file VATSSA modifies. Everything else is an addition.
// Diverges from upstream in three places, all marked VATSSA:
//   1. the roles catalogue          (VATSSA roles replace upstream's; event-staff kept as upstream wrote it)
//   2. the roles.*.manage entries   (renamed to match the VATSSA role keys)
//   3. the matrix                   (VATSSA's own grants)
// The permission catalogue is otherwise upstream's, verbatim. Keep it that way:
// a permission must be listed to exist, and adding one here does not create a gate.

return [
    'roles' => [
        'admin' => [
            'name' => 'Administrator',
            'description' => 'System-wide administrator, assignable only via the user:makeadmin CLI command',
            'scope' => 'global',
        ],
        'atc-training-manager' => [
            'name' => 'ATC Training Manager',
            'description' => 'Division training authority',
            'scope' => 'both',
        ],
        'pipeline-coordinator' => [
            'name' => 'Pipeline Coordinator',
            'description' => 'Day-to-day running of the training pipeline',
            'scope' => 'both',
        ],
        'mentor' => [
            'name' => 'Mentor',
            'description' => 'Training mentor',
            'scope' => 'area',
        ],
        'nav-editor' => [
            'name' => 'Navigational Editor',
            'description' => 'Editor of navigational and operationally relevant sector data',
            'scope' => 'area',
        ],
        'feedback-team' => [
            'name' => 'Feedback Team',
            'description' => 'Reviews controller feedback',
            'scope' => 'global',
        ],
        // VATSSA: adopted from upstream v7.3.0 unchanged (2026-11-11).
        'event-staff' => [
            'name' => 'Event Staff',
            'description' => 'Event staff with organisation-wide booking management and bulk booking access',
            'scope' => 'global',
        ],
        // VATSSA (11 Dec 2026): people with VATSIM terminal access. Not implied by admin's
        // role, though admin holds every permission through '**'.
        'terminal-operator' => [
            'name' => 'Terminal Operator',
            'description' => 'Has VATSIM terminal access and logs every terminal profile they open',
            'scope' => 'global',
        ],
    ],

    'permissions' => [
        // Training
        'training.view',
        'training.create',
        'training.update',
        'training.delete',
        'training.mentor',
        'training.mentor-dashboard.view',
        'training.ratings.manage',
        'training.reports.view',
        'training.reports.create',
        'training.reports.update',
        'training.reports.delete',
        'training.reports.one-time-link',
        'training.attachments.view-hidden',
        'training.activities.view',
        'training.statistics.view',
        'training.notifications.receive',
        // VATSSA theory stage. ATM gets these through 'training.**'; Pipeline Coordinator is denied them below.
        'training.theory.manage',               // the Theory list; change a training in the theory stage
        'training.override',                    // Overridden, Not required, Moodle and Discord overrides, extra attempts, Moodle link
        'training.ratings.change',              // change ratings, In queue or Pre-training only
        'training.queue.manage',                // set a queue date by hand (history kept)
        'training.requests.handle',             // requests and tasks on Open requests: complete or decline (PC, ATM, admin)
        'training.requests.special',            // Special requests: the page, and completing or declining one (ATM, admin; 4 Dec)

        // Examinations
        'examinations.manage',
        'examinations.create',

        // Endorsements
        'endorsements.solo.manage',
        'endorsements.solo.delete',
        'endorsements.visiting.manage',
        'endorsements.visiting.delete',
        'endorsements.examiner.manage',
        'endorsements.examiner.delete',

        // FIR operations
        'fir.positions.view',
        'fir.positions.manage',
        'fir.management.reports.view',

        // Users
        'users.manage',
        'users.access.view',
        'users.workmail.use',

        // Tasks
        'tasks.manage',
        'tasks.suggested-recipient',

        // Files
        'files.manage',
        'files.upload',

        // Feedback
        'feedback.correlated.view',
        'feedback.uncorrelated.view',
        'feedback.update',

        // Bookings
        'bookings.bypass-restrictions',
        'bookings.manage',
        'bookings.sweatbox.use',
        'bookings.sweatbox.manage',

        // Notifications
        'notifications.inactivity.receive',
        'notifications.templates.manage',

        // System
        'system.health.view',
        'system.settings.manage',
        'system.votes.manage',
        'system.activity-log.view',

        // VATSSA: grant authority, one per grantable role. Renamed from upstream's
        // director/moderator/training-staff/staff/buddy to the VATSSA role keys.
        // UserPolicy::updateRole builds "roles.{$requestedRole}.manage", so these
        // MUST stay spelled exactly like the keys above or nobody can grant anything.
        'roles.atc-training-manager.manage',
        'roles.pipeline-coordinator.manage',
        'roles.nav-editor.manage',
        'roles.mentor.manage',
        'roles.feedback-team.manage',
        'roles.event-staff.manage',             // admin only, through '**'
        'roles.terminal-operator.manage',       // admin only, through '**'

        // VATSSA: admin holds these through '**'.
        'vatssa.groups.manage',
        'vatssa.discord.members.view',
        'vatssa.discord.rules.view',
        'vatssa.discord.rules.manage',
        'vatssa.theory.exams.manage',           // Theory exams admin page (admin)
        'vatssa.templates.manage',              // Email templates and Reply-To (admin)
        'vatssa.terminal.view',                 // Terminal log and roster statistics (Terminal Operator, admin)
        'vatssa.terminal.log',                  // log a terminal profile opened (Terminal Operator, admin)
        'vatssa.terminal.comments.manage',      // preset terminal comments (admin)
    ],

    'matrix' => [
        // Everything, no denies. Upstream withholds one-time-link and
        // attachments.view-hidden from admin; VATSSA grants them (2026-07-17).
        'admin' => [
            '**',
        ],

        // Training authority. MUST remain a superset of pipeline-coordinator.
        'atc-training-manager' => [
            'training.**',
            '!training.delete',                 // admin only
            '!training.ratings.manage',         // admin only
            'examinations.**',                  // create BYPASSES the examiner-endorsement check: knowingly granted
            'endorsements.**',                  // solo + visiting + examiner; only role besides admin with examiner
            'fir.positions.view',               // read-only; fir.positions.manage stays Nav Team + admin
            'fir.management.reports.view',      // ALSO the training-request queue: never remove
            'users.**',                         // manage + access.view + workmail.use
            'notifications.inactivity.receive', // NOT notifications.templates.manage
            'tasks.**',
            'files.**',
            'bookings.**',
            'roles.mentor.manage',              // the only role ATM may grant
        ],

        // Day-to-day pipeline.
        'pipeline-coordinator' => [
            'training.**',
            '!training.delete',                 // admin only
            '!training.reports.delete',         // ATM + admin only
            '!training.ratings.manage',         // admin only
            '!training.theory.manage',          // ATM + admin only: 'training.**' would grant it
            '!training.override',               // ATM + admin only
            '!training.ratings.change',         // ATM + admin only
            '!training.queue.manage',           // ATM + admin only
            '!training.requests.special',       // ATM + admin only (Daniël, 4 Dec)
            'examinations.manage',
            'endorsements.solo.*',
            'fir.positions.view',
            'fir.management.reports.view',      // ALSO the training-request queue: never remove
            // UserPolicy::view/index require users.manage, so without it
            // users.access.view is unreachable and a Pipeline Coordinator
            // cannot open a member profile at all.
            'users.manage',
            'users.access.view',
            'users.workmail.use',
            'tasks.**',
            'files.**',
            'bookings.**',
        ],

        // Mentors: their own students only; cannot create training for others.
        'mentor' => [
            'training.mentor',
            'training.mentor-dashboard.view',
            'training.reports.one-time-link',
            'training.attachments.view-hidden',
            'tasks.manage',
            'files.upload',
            'bookings.bypass-restrictions',
            'bookings.sweatbox.use',
        ],

        'nav-editor' => [
            'fir.positions.*',                  // now expands to view + manage
        ],

        'feedback-team' => [
            'feedback.**',                      // now includes the new feedback.update
        ],

        // Upstream's grants, verbatim: every booking, plus bulk booking.
        'event-staff' => [
            'bookings.manage',
            'bookings.bypass-restrictions',
        ],

        // VATSSA (11 Dec 2026): the Terminal log. Logging an open is the opener's job.
        'terminal-operator' => [
            'vatssa.terminal.view',
            'vatssa.terminal.log',
        ],
    ],
];
