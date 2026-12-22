# Theory stage

Theory runs in Moodle (training.vatssa.com). Control Center enrols students by itself, reads every exam attempt, and keeps a training on theory until the exam is passed. Full explanation, with every rule and email: [theory-stage-explained.md](theory-stage-explained.md). Where they differ, that one is right.

Two switches, both off by default:

- `VATSSA_THEORY_STAGE`: the Theory list, the lock, the gate on Active, the Open order, the solo check, closing on leaving Discord.
- `VATSSA_THEORY_AUTOMATION` (needs the first): automatic enrolment, status moves and the theory emails. Upstream's "request received" and "pre-training" emails are replaced.

With both off, results are only stored: no status changes, staff still mark theory by hand, and the forms keep their tick box. The email log and the admin pages work.

## For staff

**Theory state** of a training: Not passed and Passed are set by the system from Moodle. Overridden and Not required are set by hand, with a reason, by the ATC Training Manager or an admin. An override is always a permanent pass of that rating's exam (2 Dec). Undoing it removes that pass and the queue date with it: when the student passes, the day they passed becomes the queue date, as for everyone else. Changing the ratings ends the override.

**Sidebar, Requests:** Theory (ATC Training Manager and admin), Open, Closed. Open has a tab per pipeline (S1, S2, S3, C1, Endorsements) and lists Awaiting exam, In training, Priority: needs a mentor, Waiting for a mentor, and Paused. Empty sections are hidden. The queue date is the later of the application and the day the theory was passed (for an override or Not required, the day it was set). On the same date, whose theory was done first goes first, then who applied first. A student's place counts every area of their pipeline, on every page, even for a coordinator who sees only some areas. Pre-training means waiting for a mentor and is shown as "Waiting for a mentor"; all theory happens in In queue, shown as "Theory stage" (labels since 17 Dec). Awaiting exam means the student is ready and the exam is being scheduled or already is.

**On a training in the theory stage** only the ATC Training Manager and admins change anything. Nobody moves a training to Active or Awaiting exam without theory passed, overridden or not required. A student can close their own training in In queue or Pre-training, not in Active. There is no status picker: staff get a button for each move that is allowed. Ready for exam needs Active training and a mentor, so a training on the priority list cannot be marked ready.

**Mentor:** one per training. Assigning one on the waiting list starts Active training. Mentor lost puts the training on the priority list. A paused training is never on it: without a mentor, it joins on the day the leave ends. `vatssa:mentor-watch` keeps to this, and repairs a mentor in the wrong stage: a waiting-list training with theory done becomes Active; otherwise the mentor is removed and emailed.

**Theory actions in the staff bar** (ATC Training Manager, admin): override or Not required, grant extra exam attempts (still 24 hours apart), override the Discord or Moodle requirement, link a Moodle account by hand, change the queue date (every change kept).

**Pause** (Pipeline Coordinator and up, Active training with a mentor only; Resume stays for leave already started): an end date (no limit), a reason, and whether the mentor stays or is released; it resumes by itself. Pausing ends the student's active solo endorsement. Awaiting exam cannot be paused: staff first cancel the CPT with Events and the examiner and press Mark not ready for exam (2 Dec). A pause also settles an open activity check, and so does losing the mentor. Students, their mentors and staff can request a leave of absence, which goes to every coordinator. Pausing the training, from the request or with the Pause button, completes it. Closing a paused training ends its pause.

**Mentor lost** reasons are open to anyone who can remove a mentor; "Student asked for a new mentor" is agreed with the ATM first. A new mentor sends VATSSA's "Your mentor is…" email instead of upstream's.

**Check activity** (trainings with a mentor, not while paused): sends "Do you want to continue your training?" with a Confirm button (upstream's interest email while the automation is off). No answer in 14 days closes the training. The student can also confirm on My training.

**Applying** needs the member on the VATSSA Discord (checked from the bot's data; "Unknown" is allowed). When creating a training, staff with the override can skip Discord, Moodle or the hour requirement, each with a reason. Leaving the Discord closes the training if the member is still out when CC handles it (Closed by system, "Left the VATSSA Discord") and alerts staff in Discord.

**Pages:** My training (students, only while the stage is on), the Moodle card on the member page (staff and mentors, not the member), Reports → Theory and waiting, Administration → Theory exams and Email templates (admin).

**Reopening** a closed training tells the student: "reopened", then, when the theory is already done, the waiting-list email.

**Fixtures:** every new model has a factory; `php artisan db:seed --class=VatssaTheorySeeder` (dev and staging only, after VatssaSeeder) adds one training in every theory-stage state.

**Emails** are logged: training emails to the student with their text, every other email by subject only. The training page shows that training's emails (a student sees only their own); the member page (staff) shows all of them. Reply-To: the area's contact email, otherwise the address on the Email templates page.

## How it works

- Tables: `vatssa_theory_exams` (rating → Moodle course, quiz, override group, courses below), `vatssa_theory_results` (every attempt and permanent override), `vatssa_training_meta` (state per training), `vatssa_queue_date_history`, `vatssa_moodle_links`, `vatssa_message_templates`, `vatssa_email_log`, `vatssa_staff_alerts`, `vatssa_wait_estimates`, `vatssa_requests`. `trainings.theory_completed` stays as a cache of "theory done".
- Wiring: `VatssaTheoryStage::register()`, called from `VatssaServiceProvider`. Logic: `VatssaTheory`, `VatssaTheoryFlow`, `VatssaEnrolment`, `VatssaMoodleClient`, `VatssaTrainingMail`, `VatssaMessageTemplates`, `VatssaEmailLogger`, `VatssaWaitEstimates`, `VatssaPause`, `VatssaDiscordGate`, `VatssaStaffAlerts`, `VatssaPipelines`, `VatssaTrainingRules`. Queued work: `VatssaTheoryJob` (needs a queue worker).
- **Solo check:** `VatssaExamAdapter` wraps the no-op Division API adapter and answers the exam calls from our results. `divisionApiEnabled` stays off; nothing reaches VATEUD.
- **Moodle:** plugins `local_vatssa` and `quizaccess_vatssapassed` (repo `moodle-vatssa-plugins`). They push `POST /api/vatssa/moodle/login` and `/attempt` with `X-VATSSA-Token` (`VATSSA_MOODLE_PUSH_TOKEN`, 32+ characters). Caddy must refuse `/api/vatssa/moodle/*` from outside; Moodle calls CC over the Docker network. CC calls Moodle with `VATSSA_MOODLE_URL` and `VATSSA_MOODLE_TOKEN`.
- **Bot:** `POST /api/vatssa/staff-alerts/claim` and `/{id}/result`, bot token.
- **Schedule:** `vatssa:theory-sync` every 15 minutes (and `--retry-only` every 5), `vatssa:mentor-watch` every 5, `vatssa:interest-watch` hourly, `vatssa:pause-resume` 00:05, `vatssa:wait-estimates` 03:00. The sync does nothing while the stage is off. While a student's theory is not done, it also removes attempts that two reads no longer return. An empty list removes nothing and alerts staff.
- **Going live:** migrate; map the exams; import the old exams' results, one CSV each (`php artisan vatssa:theory-import-old <file> --rating=S2`, Moodle's quiz results export: Username = CID, Finished only, pass = 80% of Grade/N, times read as Africa/Johannesburg; `--dry-run` first); `php artisan vatssa:theory-backfill --dry-run`, then without (it refuses once the stage is on); set `VATSSA_THEORY_STAGE=true`; approve the email texts; set `VATSSA_THEORY_AUTOMATION=true`. The backfill: no theory goes to In queue (mentor taken off); theory done goes to Pre-training by the later of applying and the theory, or Active training if it has a mentor; anyone who had a mentor before, and Active or Awaiting exam without one, goes on the priority list; Active or Awaiting exam always counts as theory done. An old exam pass is a record only (`vatssa_archived_exam_results`, shown on the member page under Old exams), except that the backfill gives an open training with no current pass but an old one Pass by override for that training, dated the old pass (reason "Passed the old Moodle exam"), so it keeps its place (Daniël, 4 Dec).
- **Privacy:** pseudonymising a member removes their Moodle link and strips address and text from their email log (their mentors' rows lose the subject); their closed trainings keep results and requests under the pseudonym. Deleting a member removes all their theory data.
- Tests: `tests/Feature/VatssaTheoryCompletedTest.php`.

---
*VATSSA Control Center documentation © 2026 Daniël Schoonraad*

## Moodle web service functions CC calls

The CC token's external service in Moodle must list all of these:

- `core_user_get_users_by_field`: find a member's Moodle account by username = CID
- `core_enrol_get_users_courses`: the Moodle card on the member page
- `enrol_manual_enrol_users`, `core_group_add_group_members`: enrolment and the override group
- `core_course_get_courses`, `mod_quiz_get_quizzes_by_courses`: the exam map page
- `local_vatssa_get_exam_attempts`, `local_vatssa_set_user_attempts`: from the `local_vatssa` plugin

## Statuses

In queue is the theory stage. Passing theory, or an override / Not required, moves the training to Pre-training: the waiting list for a mentor. If theory stops counting (override removed, a passing attempt deleted) it moves back to In queue.

## Training types (VatssaTrainingRules)

Checked on apply, staff create and edit (only when the type or ratings change):

- Standard / Fast-track: VATSSA members; a rating above the current one, up to C1; active on the roster unless the training is for S1.
- Refresh: VATSSA members who are not active on the roster; the current rating only.
- Familiarisation: controllers from another division; the current rating only. Completing it raises a Visiting endorsement request.
- Transfer: controllers whose division is now VATSSA; the current rating only.
- FSS endorsement: C1 or higher and active on the roster.

Completed needs Awaiting exam and a passed exam report, except that Refresh, Transfer, Familiarisation and FSS endorsement training finish on their mentor's OK, with an optional checkout (for FSS, the Operational Training Session), no solo and no rating upgrade request. The mentor records that OK with a Ready to complete request; marking it done completes the training. A passed checkout counts without it (2 Dec). A training in the Theory stage, on the waiting list, without a mentor or in Awaiting exam cannot be paused. Solo endorsements: with a mentor, in Active training or Awaiting exam (to bridge to the exam date), never for S1.

## Requests

- **Theory stage, waiting list, and Active without a mentor:** staff raise Task or Close training. In the Theory stage and on the waiting list, the student has no Request menu but can close their own training. In Active without a mentor, the student can ask to close it.
- **Active with a mentor:** staff and the mentor raise Solo endorsement (not S1), Ready for exam, Leave of absence or Task; the mentor of a Refresh, Transfer, Familiarisation or FSS training raises Ready to complete; the student asks for leave or to close, and is told the mentor must request the solo and the exam.
- **Awaiting exam:** staff and the mentor raise Solo endorsement (not S1), Leave of absence or Task; the student asks for leave or to close. Leave there is refused until the exam is cancelled and the training marked not ready.

A Solo endorsement request has no Done: Grant solo opens the page where the solo is made, and the request closes by itself when a solo is issued to that student. A Visiting endorsement request is marked done only by staff who can grant visiting endorsements, and only once the student has one in CC: Membership checks the visitor's history, the ATM grants it, and without it the visitor cannot control. A Rating upgrade request is marked done once the DD, DDD or Membership Manager has upgraded the rating at VATSIM.

Approving Close training needs the same right as the normal close button. The approver writes the reason the student sees.

**Privacy:** a student sees only the requests they raised, and none of VATSSA's timeline notes or override reasons. Staff and the training's mentor see them.

 CC raises Rating upgrade (on a passed exam) and Visiting endorsement (on a completed Familiarisation). Open requests show as chips on the training's row, and in an Action needed box on the training page. Those on trainings outside the viewer's lists are grouped at the top of Open requests. Any Pipeline Coordinator, ATM or admin marks them done or declines them. Known problem: a coordinator limited to some areas sees other areas' requests but cannot open those trainings. Upstream tasks are no longer created; old pending ones are listed until closed.
