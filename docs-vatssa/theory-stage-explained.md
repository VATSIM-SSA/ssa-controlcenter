# CC theory stage: how it all works

This document covers what is built in the Control Center fork, why each rule exists, the assumptions behind it, and the places where it may not match what you intend.

- **Where the code is:** `D:/0. GitHub/cc-theory-stage`, branch `feat/theory-stage`. Nothing is committed.
- **If you only have ten minutes:** read section 16. It lists every assumption you should confirm.
- **Email texts:** the appendix has every email word for word.

**State on 30 November 2026:** 146 theory tests pass (107, plus 39 in `VatssaTheoryReviewTest`). **Read `CC-UI-REALITY-CHECK.md` (in the AIOS vault, `projects/vatssa-training`) before relying on this document:** parts of what it describes conflict with VATSSA's real process. The full suite shows the same 160 failures as clean staging, and no new ones.

**Changed on 2 December 2026 (branch 9; where the sections below differ, this list is right, and so is `theory-stage.md`):**
- Refresh, Transfer, Familiarisation and **FSS** finish on the mentor's OK, which the mentor records with a **Ready to complete** request. A passed checkout counts without it.
- **No S1 solo.** A solo can be requested and granted in **Awaiting exam** too. A Solo request has no Done: **Grant solo** opens the endorsement page, and the request closes when a solo is issued.
- **Visiting endorsement** requests: only staff who grant visiting endorsements mark them done, and only once one exists in CC. **Rating upgrade**: done once the DD, DDD or Membership Manager has upgraded the rating at VATSIM.
- **Overrides are always permanent.** Undoing one clears the queue date.
- **Queue date** = the later of applying and the day the theory was passed; ties go to whose theory was done first, then who applied first. Places count every area of the pipeline.
- **Leave**: no length limit; pausing ends the student's solo; Awaiting exam cannot be paused (cancel the CPT, Mark not ready for exam, then pause).
- **Emails**: Moodle-waived request text, "straight to the exam" for every type but Standard, two emails on reopening, VATSSA's "Your mentor is…" (upstream's held back), and "Do you want to continue your training?" for Check activity. "First in line" became the priority list everywhere.
- **Backfill** follows the five go-live rules in section 14, and refuses to run once the stage is on.
- **Privacy**: pseudonymising or deleting a member clears their theory data.
- **Fixtures**: factories for every new model, and `VatssaTheorySeeder`.
- Assumption 6 (FSS) is decided: FSS finishes like Refresh.

---

## 1. The two switches

Everything is off until you turn it on in `.env`.

| Switch | What it turns on |
|---|---|
| `VATSSA_THEORY_STAGE=true` | The new behaviour: status buttons and rules, the staff bar, the new Open requests page, requests and tasks, priority list, training-type rules, Discord gate on reopening, interest checks on trainings in progress, mentor watch, the "Theory stage" label, the theory lock. |
| `VATSSA_THEORY_AUTOMATION=true` | Needs the first one. Talking to Moodle and sending VATSSA's own emails: enrolment, attempt limits, and every email in the appendix. |

**With both switches off**, training works as it does today: the apply and create forms keep their tick box, staff with the update right mark theory by hand, and Moodle changes no status. Exam results are still stored, and the email log, the Reply-To and the admin pages work. These are not behind a switch: the Pause button, the reworded inactivity emails and dashboard lines, the log and Theory card on the training page, the Theory and waiting report, and Familiarisation counting for the Trainee role.

**Production must have `APP_MODE=division` and `APP_OWNER_CODE=SSA`.** CC uses these to decide who is a VATSSA member. The demo had the defaults (`subdivision`, `UNK`), so nobody counted as a member and account 10000010 was eligible for nothing. Check production before switching on.

---

## 2. Statuses and the buttons that move them

Upstream's status values stay; their meaning is VATSSA's.

| Status (shown as) | Meaning | How a training gets here |
|---|---|---|
| In queue, shown as **Theory stage** | Applied; doing the theory course and exam. | Applying or staff creating it. |
| Pre-training, shown as **Waiting for a mentor** | Theory done; on the **waiting list** for a mentor. | By itself when theory is passed, overridden or marked not required. |
| Active training | Training with a mentor. | By itself when a mentor is assigned on the waiting list; or "Mark not ready for exam". |
| Awaiting exam | Ready for the practical exam. | "Mark ready for exam", or a mentor's Ready for exam request marked done. |
| Completed | Finished. | "Complete training", only from Awaiting exam with a passed exam report. |
| Closed by staff / system / student | Closed; the mentor is always released. | Staff (with a reason); CC (left Discord, interest not confirmed); the student (Theory stage or waiting list only). |

There is **no status picker**. Each training shows only the buttons that make sense where it is:

| Where the training is | Buttons in the Status block |
|---|---|
| Theory stage | Close training |
| Waiting list | Close training (Assign mentor is in the Mentor block) |
| Active training | Mark ready for exam (only with a mentor: not on the priority list), Close training, Grant solo endorsement, Pause or Resume, Check activity |
| Awaiting exam | Mark not ready for exam, Complete training (once a passed exam report exists), Close training, Pause or Resume, Check activity |
| Priority list (Active, no mentor) | Close training (Assign mentor is in the Mentor block) |
| On leave without a mentor | Close training, Resume (Assign mentor is in the Mentor block) |
| Closed | Reopen training (to the Theory stage, or the waiting list if theory is done) |

The server enforces the same rules, so nothing can be forced through by editing the page:

- **Theory stage and waiting list:** never swapped by hand.
- **Waiting list to Active:** only by assigning a mentor.
- **Active:** never goes back to the waiting list or the Theory stage.
- **Awaiting exam:** only reached from Active.
- **Completed:** only from Awaiting exam, with a passed exam report. Refresh, Transfer and Familiarisation differ (below).

**Refresh, Transfer and Familiarisation (Daniël, 30 Nov):** the mentor's OK is enough, and a checkout is optional.

- **Finishing:** with a mentor, staff can press **Complete training** in Active training or Awaiting exam. The dialog says to do so only once the mentor is satisfied; CC does not record the mentor's OK. Without a mentor, it needs Awaiting exam and a passed checkout report.
- **Checkout:** staff press **Arrange a checkout**, or the mentor asks with **Ready for checkout**. The training moves to Awaiting exam, and a result can be recorded. After a failed checkout the mentor still decides, and the dialog mentions the result.
- **Not offered:** solo requests and the Grant solo button (the Endorsements page is unchanged). A passed checkout raises no rating upgrade request.
- **Students** see no Exam step, only a Checkout step while one is being arranged.

**Pause and leave of absence** only exist for trainings in Active training or Awaiting exam, and starting either needs a mentor (Daniël, 30 Nov). Approving a leave request from when there was a mentor is refused too: assign a mentor first, or decline it. Leave that already started is not affected, and Resume stays. Grant solo endorsement is only hidden on the training page: the Endorsements page works as before. In the Theory stage or on the waiting list there is nothing to pause: close the training instead.

**Reopening:**

- It never brings the old mentor back.
- A Completed training follows the same rule as any other: the Theory stage, or the waiting list if its theory is done (Daniël, 30 Nov). The backfill only covers open trainings, so one completed before go-live with no theory mark reopens in the Theory stage.

**Out-of-date pages:** a status or mentor dialog is refused if the status, mentor or pause has changed since the page was opened. Only Pause and Resume can change a pause; upstream's form cannot. Moving in the list needs both students on the same waiting list, and a date cannot be in the future. Only a waiting-list training can go back from the priority list.

**Two people at once:** requests, the Pause button and Check activity handle one action per training at a time. The same theory pass is logged and emailed once.

**Repeated submits:** submitting one of VATSSA's action dialogs locks its button for ten seconds. Mentor lost, Check activity, adding to the priority list and Pause show a message, not an error page, when sent from an out-of-date page. Resuming twice changes nothing.

**Multi-rating trainings** (for example S2 plus an endorsement) complete through upstream's Complete menu: "Complete one rating" or "Complete the whole training". The whole-training option has the same rules.

---

## 3. Theory

### States (kept per training)

| State | Set by | Counts as done? |
|---|---|---|
| Not passed | CC, from exam results | No |
| Passed | CC, from exam results | Yes |
| Overridden | Staff with `training.override` and a reason | Yes |
| Not required | Staff with `training.override` and a reason | Yes |

- **A pass belongs to the rating.** Once the S2 exam is passed, every later S2 training counts as passed.
- **Override records a pass** of that rating's exam, so it counts for later trainings too. Undoing the override removes that pass.
- **Changing the ratings** ends an override or Not required: the new ratings' own passes decide. The old rating keeps its pass. If no new rating has an exam, the training waits in the Theory stage.
- **Not required** is for a rating with no exam. Such a training waits in the Theory stage until someone marks it.

### Override buttons

The Theory block shows plain buttons, only where they apply:

- **In the Theory stage:** Pass by override, Not required, Extra attempts, and a Moodle menu (Sync now, Link an account, Waive Moodle).
- **On the waiting list after an override:** **Back to the Theory stage**. This removes the override; if the exam was not passed, the training goes back to the Theory stage.
- **In the Theory stage after an override:** "Undo the override".

### The theory lock (new)

Once a training has a mentor, or is past the waiting list, **its theory is settled**:

- No override, Not required, or "Remove the override".
- A later regrade or deleted attempt in Moodle changes nothing.

"Remove the override" only works in the Theory stage or on the waiting list, while there is no mentor. That puts the training back in the Theory stage, off the waiting list.

### Exams and Moodle

- **Exam map.** Admins map each rating to a Moodle course and quiz on Theory exams. Two optional extras:
  - an **override group**, for non-standard training types;
  - **lower courses**, so an S3 student also gets the S1 and S2 courses.
- **One quiz, one rating.** The exam map refuses a quiz another rating already uses.
- **No exam linked yet.** The training is not marked enrolled. The sync enrols it once an exam is linked. Changing an exam's mapping enrols the affected students again.
- **Failed enrolments** are retried, also after a rating change or reopening, without another email.
- **Linking an account by hand** is refused if it is linked to another member, or if its username is another member's CID. A different account is enrolled and gets its attempts from the start. An attempt never moves from one member to another: staff get an alert.
- **Enrolment.** With automation on, CC finds the Moodle account (username = CID, or a hand-made link) and enrols it.
- **No account yet.** The Moodle plugin tells CC at the student's first login. The 15-minute sync is the fallback.
- **Attempts.** Each training gets 3 attempts on top of earlier ones. Staff can grant more.
- **Plugin limits.** The plugin forces 24 hours between attempts and blocks any attempt after a pass.
- **Missing attempts.** The sync drops an attempt only if CC had it before the read and a second read misses it too. An empty list deletes nothing: staff get an alert, at most once a day per exam.
- **Sync now** enrols again and reads the attempts.
- **Results.** Every attempt is pushed to CC, including regrades and deletions. Running out of attempts raises a staff alert.
- **Theory-stage only:** grant attempts, Moodle waiver, Moodle link and Sync are all limited to the Theory stage.
- **Enrolments are never removed.**

### Queue date

The waiting list is ordered by **queue date**: when theory became done, or when the training was created if that is later. It is set once and kept, including through a reopen. Only the ATC Training Manager and admins can move someone ("Move in the list"). Every change is kept.

---

## 4. Pipelines, the waiting list and the priority list

- **Five pipelines**, one Pipeline Coordinator each: S1, S2, S3, C1, Endorsements.
- A training's pipeline is its **highest VATSIM rating**, with anything above C1 counted as C1. A training with only endorsement ratings is in Endorsements.
- **Waiting list:** theory done, no mentor, not on the priority list. Ordered by queue date, per pipeline.
- **Priority list** (new name for "Needs a new mentor"). It sits ahead of the waiting list, oldest first. A training is on it when:
  - it **lost its mentor** in Active training (Mentor lost, or found by the mentor watch) and is not paused; or
  - it **came back from leave without a mentor**. Its date is the day the leave ended: the planned end date, or the day staff resume it early; or
  - the **ATC Training Manager moved it there** from the waiting list ("Move to priority", with a reason). "Back to the waiting list" undoes it.
- **On leave (paused):** a training without a mentor is never on the priority list (Daniël, 30 Nov).
  - If it was on the list before, it comes off, loses its old date, and joins again on the day the leave ends.
  - If a new mentor is assigned during the leave, it goes straight back to training.
- **Leaving the priority list:** a training leaves as soon as a mentor is assigned, when it is paused, and when it is closed or completed.
- **Shared tabs:** the pipeline tabs on Open requests and the Theory list share the remembered choice. On Open requests, a dot on a tab means something needs attention: hover over it for the number on the priority list and the number of open requests.

---

## 5. Mentors

- **One mentor per training.**
  - "Assign mentor" shows when there is none; otherwise the button is **Change mentor**, which replaces them. It always shows; it is greyed out, with the reason on hover, when the area has no other mentor.
  - **Changing or removing the mentor while Awaiting exam** takes the training back to Active training and clears the ready-for-exam mark; the new mentor marks it ready again. Removing them also puts it on the priority list, unless it is paused.
  - Assigning on the waiting list starts Active training.
- **No mentor in the Theory stage.**
- **Mentor lost** (Active): takes the mentor off, asks why, and puts the training on the priority list (if it is paused, when the pause ends). The mentor gets "No longer mentoring" and the student gets "Your mentor has changed". In other statuses the button is "Remove mentor".
- **Closing always releases the mentor**, whoever or whatever closes it (leaving Discord or the division included), and the mentor gets the "No longer mentoring" email with the closure reason.
- **Pause** (Active training or Awaiting exam only): when the training has a mentor, the pause dialog asks:
  - **Keep the mentor.** The mentor is emailed that the student is paused, and again when it resumes.
  - **Release the mentor.** The mentor is emailed and freed. The student gets a version of "Your mentor has changed" that says they join the priority list when the pause ends.
- **Mentor watch** (every 5 minutes): the safety net that puts an Active training whose mentor vanished some other way onto the priority list, unless it is paused. It also takes off anything paused, closed or completed, and fixes a mentor in the wrong stage (section 14).

---

## 6. Training types

Checked on apply, create and edit (edit only when type or ratings change, whoever edits). An edit with no ratings is refused.

| Type | Who | Which rating |
|---|---|---|
| Standard / Fast-track | VATSSA members; active on the roster unless the training is for S1 | Above the current rating, up to C1 |
| Refresh | VATSSA members **not** active on the roster | Current rating only |
| Familiarisation | Controllers from **another division** | Current rating only |
| Transfer | Controllers whose division is **now VATSSA** | Current rating only |
| Endorsement (any, FSS included) | The area's minimum rating for that endorsement (FSS at least C1) **and** active on the roster | |

- **Above C1** (C3, I1, I3, SUP, ADM): Refresh, Familiarisation and Transfer train C1. Standard is never possible.
- **Hours:** a Standard or Fast-track training that staff create must meet the area's hour requirement on the member's current rating. This is the same rule upstream applies to a student's own application, and CC reads the hours from VATSIM.
  - Staff with `training.override` can turn on **Too few hours** with a reason, which goes on the timeline.
  - If VATSIM can't be reached, CC never blocks: the training is created and the timeline says the hours were not checked.
- **Overrides when creating a training:** Not on Discord, No Moodle and Too few hours. Each is a switch, and its reason appears, and is required, only when it is on. Only people with `training.override` see them; the server checks again.
  - **No Moodle** is saved before enrolment starts, so CC does not look for or enrol an account. The theory still needs an override or Not required. The 15-minute sync and the Moodle card on the member page can still look the student up.
- **Familiarisation and visiting endorsements:** Familiarisation is refused when the member already holds a valid visiting endorsement up to that rating. It is allowed for a rating above it.
- **Bundled endorsements:** an endorsement bundled with a new rating (upstream's bundles, e.g. S2 plus an endorsement) is judged on the rating being trained, without the roster rule. An endorsement-only training needs the minimum rating and an active roster place.
- **One open training:** a closed training cannot be reopened while the student has another open training. The page says why.
- **Rating changed at VATSIM:** if a member's rating changes while a training is open and the new rating already covers what is being trained, CC leaves the training alone. A training that already has a passed exam is skipped, because that upgrade is expected. It adds a task on the training ("Rating changed at VATSIM to …: check whether this training should continue or close") and posts a staff alert.
- **The forms only offer what is possible**, with the reason for each blocked type.

---

## 7. Exams, completion, upgrades, endorsements

- **No training report or exam report in the Theory stage.** The server refuses it.
- **Completed needs Awaiting exam and a passed exam report**, except for Refresh, Transfer and Familiarisation (section 2).
- **A passed exam raises a Rating upgrade request** (not for Refresh, Transfer or Familiarisation). Marking it done writes upstream's completed upgrade task, which the roster sync relies on.
- **A completed Familiarisation raises a Visiting endorsement request.**
- **Familiarisation counts as "in training"** for the Discord Trainee role, in every status.

---

## 8. Requests and tasks (new presentation)

There is **no separate list or history page any more**. A request belongs to its training and is shown on it.

### The Request menu, by role and stage (Daniël, 30 Nov)

| Stage | Staff (PC, ATM, admin) | Its mentor | Student |
|---|---|---|---|
| Theory stage | Task, Close training | (no mentor) | No menu; has **Close my training** |
| Waiting list | Task, Close training | (no mentor) | No menu; has **Close my training** |
| Priority list, or on leave without a mentor | Task, Close training | (no mentor) | Close training (a request) |
| Active training with a mentor | Solo endorsement, Ready for exam, Leave of absence, Task | Same as staff | Leave of absence, Close training; plus a notice that the mentor must request solo or ready for exam |
| Awaiting exam | Leave of absence, Task | Same as staff | Leave of absence, Close training |
| Closed or completed | No menu | No menu | No menu |

- The server enforces the same table.
- **Refresh, Transfer and Familiarisation** have no Solo endorsement, and Ready for exam is called **Ready for checkout**. Their students do not get the mentor notice.
- **A student's Close training request** leaves the training open until staff accept it. Staff and the mentor can read the student's message, and the dialog says so.
- **The notice** is on the student's training page (Requests card) and on My training.
- **Mentors** can ask but not approve. **Staff** approve or decline.
- CC itself raises Rating upgrade and Visiting endorsement.

### Who sees what

| | Staff and the training's mentor | Student |
|---|---|---|
| Requests and tasks | All of them | Only the ones they raised, with the outcome and any decline reason |
| VATSSA's timeline notes (reasons, request messages, waivers, priority list) | Yes | No. The same rule as upstream's internal comments, also with the stage off |
| Why the theory was overridden, who did it, and why Discord was waived | Yes | No: they see that the training staff did it |
| Status changes, exam results, their emails, pause reason, closing reason | Yes | Yes |

Staff see, raise and handle requests only in their own areas (Daniël, 30 Nov). A role without an area covers them all.

One open request of each type per training, except Task (several allowed). For Close training, only the student's own open request stops them from asking, so they cannot tell that staff asked to close their training. Both can be open at once; closing the training completes both.

### How they show

- **Open requests:**
  - Each open request is a **purple chip on its training's row** ("Solo endorsement 2d"); after 7 days it turns red.
  - Click a chip to open a dialog with what was asked, what Done will do, and **Done** or **Decline…** (with a reason).
  - **"Action needed only"** shows only rows with open requests.
  - Requests on trainings not in the viewer's lists (the Theory stage, finished, or another area) are in a box at the top.
  - Old upstream tasks still open are one line at the bottom, by who holds them.
- **Training page (staff):** an **Action needed** box under the header lists each open request with a **Handle** button, any old task, and any open interest check.
- **Mentors** see a Requests card with every request. **Students** see the card with only their own.
- Every request, done and decline is on the training's timeline, for staff and the mentor. That is the history.

### What Done does

| Request | Done does this |
|---|---|
| Ready for exam | Moves the training to Awaiting exam. |
| Leave of absence | Its button is **Pause training**. Pauses until the end date; keeps or releases the mentor as the mentor chose, or as staff choose. That choice counts only while the mentor who asked is still the mentor. The normal Pause button fills in the request's date and reason, follows the same choice, and completes the request. |
| Close training | Its button is **Close training**. It needs the same right as the normal close button, so in the Theory stage only the ATC Training Manager or an admin can approve it; a coordinator can ask. The approver writes the reason the student sees; the student never sees a staff request's message. Closing the training any other way also completes the request. |
| Rating upgrade | Writes upstream's completed upgrade task (section 7). |
| Others | Just marks it done. |

**Mark ready for exam** also closes an open Ready for exam request.

---

## 9. Pause, leave and interest checks

- **Pause** (staff): end date, reason, and keep or release the mentor (section 5). It resumes by itself at 00:05 on the end date. Only for Active training and Awaiting exam, and only with a mentor.
- **Leave of absence** (student, mentor or staff), a request, only for Active training and Awaiting exam:
  - When the **mentor** asks, they choose in the form whether they stay or are released.
  - When the **student or staff** ask, whoever pauses the training chooses.
  - **Pause training** on the request, or the normal Pause button, approves it. The reason is emailed to the student, and to the mentor if they stay.
  - Not available without a mentor (the priority list, or already on leave without one).
- **When the leave ends without a mentor,** the training joins the priority list that day (section 4). If the job runs late, the planned end date still counts.
- **Closing a paused training** ends its pause, so the student is never told a closed training has resumed.
- **Check activity** (trainings with a mentor; for a student who seems to have gone quiet, and it cannot be resent until they answer):
  - Sends upstream's normal interest email.
  - A reminder goes a week before the deadline.
  - Not confirmed within 14 days, the training closes ("Continued training interest was not confirmed within deadline."), the mentor is released and the student gets upstream's closure email.
  - Pausing the training or losing the mentor settles an open check, and a paused training cannot get one.
  - The student also sees the check, with a confirm button, on My training.
  - Upstream still runs its own automatic checks for the Theory stage and the waiting list.

---

## 10. Discord

- **Applying needs the VATSSA Discord.** Staff creating a training for someone off Discord need the Discord override.
- **Reopening needs Discord too**, unless waived.
- **Leaving Discord** closes the open training (unless waived, or they are back by the time CC handles it): the mentor is released, the student is emailed and staff are alerted.
- **The bot silent for two hours** counts as unknown and lets things through.
- **Where to waive it:** "Waive Discord requirement" sits next to the Discord chip in the training header. Staff can also do it when creating a training.
- **The apply page says it plainly:** Discord is how the automated route works. Anyone who cannot use it emails the training department, and staff make another plan, using the Discord waiver.

---

## 11. Emails

- **Reply-To:** the area's staff contact, else the `vatssaReplyTo` setting, else atc.training@vatssa.com.
- **Editing:** texts are editable on Email templates (admin). The texts in the appendix are drafts awaiting approval.
- **Who receives what:**
  - **Student emails** use upstream's training email layout ("Hello {first name},").
  - **Mentor emails** use upstream's mentor notice layout ("Hello,"), with a button to open the training.
  - **Interest checks and closures** use upstream's own emails.
- **The log:** every email to a member is recorded on the member page and the training page. On the training page, the student sees only their own training emails, and no technical Moodle errors.

---

## 12. The pages

### Training page (staff)

**Header:**
- Name (to the member page) and copy buttons for CID, name and email.
- Edit, VATSIM stats and Request (section 8).
- Chips: status, the theory chip only while theory can still change, the Moodle chip only in the Theory stage, Discord with Waive Discord requirement, Paused, and the priority list.
- The exceptions box: every override with who set it and why.
- Action needed (section 8).

**Blocks** (each appears only when it applies):
- **Status:** the buttons in section 2.
- **Mentor:** from the waiting list on. On leave without a mentor, it says when the training joins the priority list.
- **Waiting list:** place or priority, Move, Move to priority / Back to the waiting list.
- **Theory:** only while theory is open and there is something to do (Override menu).

The Theory card shows Waiting list only in the Theory stage and on the waiting list. Upstream's duplicate details card is hidden. Reports and solo cards are hidden in the Theory stage.

### Other pages

- **Open requests:** pipeline tabs (a dot means something needs attention; an empty tab says so), search, area, and "Action needed only" with the number of trainings in that tab. Requests on trainings the viewer's lists do not show are grouped per training in a box at the top, for the chosen tab. Still-open old tasks are one line at the bottom. Then Awaiting exam, In training, Priority: needs a mentor, Waiting for a mentor, Paused.
  - **Paused** trainings leave the other sections and sit in Paused, showing the end date, whether the mentor was kept, and the reason. They return to their list when the pause ends, or join the priority list if they have no mentor.
  - **Empty sections are not shown.** When a tab or filter leaves a section empty it hides, and its count shows what the filter leaves.
- **Theory list** (ATM, admin): everyone in the Theory stage, with filters.
- **Theory and waiting report:**
  - All areas and training types together, one row per pipeline (S1, S2, S3, C1, Endorsements), plus "All".
  - Columns: in the Theory stage, pass rates, attempts per pass, days to pass, extra attempts, waiting now (longest, average), waited for a mentor (queue date to start of Active, in the period), active, per mentor, sessions to rating, first-try CPT pass.
  - The tiles read from the "All" row.
- **Member page:** Theory exams card, Moodle card (staff and mentors only: it holds staff notes), email log. Upstream's Division Exams card is back when the stage is off.
- **My training** (only while the stage is on): the student's tracker, what to do now, their place, and the interest and Discord notice.

---

## 13. Permissions

| Permission | Who | What |
|---|---|---|
| `training.theory.manage` | ATM, admin | Theory list; change a training in the Theory stage |
| `training.override` | ATM, admin | Override, Not required, Discord and Moodle waivers, extra attempts, Moodle link |
| `training.ratings.change` | ATM, admin | Change ratings (Theory stage or waiting list) |
| `training.queue.manage` | ATM, admin | Move in the waiting list; move to or off the priority list |
| `training.requests.handle` | PC, ATM, admin (in their areas) | Handle requests, add tasks |
| `vatssa.theory.exams.manage` | admin | Theory exams page |
| `vatssa.templates.manage` | admin | Email templates |

Pause, Check activity, status buttons and mentor changes use upstream's "update training" right: PC, ATM and admin.

---

## 14. Background jobs

| Command | When | What |
|---|---|---|
| `vatssa:theory-sync` | every 15 min (retries every 5) | Re-read attempts, drop attempts two reads show are gone, enrol anyone missed and retry failures. Does nothing while the stage is off |
| `vatssa:mentor-watch` | every 5 min | Priority list safety net: adds trainings that lost their mentor, and takes off paused ones. Also repairs a mentor in the wrong stage: on the waiting list the training moves to Active; in the Theory stage the mentor is removed |
| `vatssa:interest-watch` | hourly | Reminders and closures for interest checks on trainings in progress |
| `vatssa:pause-resume` | 00:05 | End pauses. Without a mentor, the training joins the priority list, dated the day its leave ended |
| `vatssa:wait-estimates` | 03:00 | Average wait for the apply page and My training |
| `vatssa:theory-backfill` | once, by hand, before the stage is on (refused once it is on; a dry run works any time) | Bring existing open trainings in without emailing (Daniël, 2 Dec). In queue or Pre-training with no theory (no old tick, no passed exam): In queue, and any mentor is taken off. With theory: Pre-training, queue date the later of applying and the theory (its first pass or its tick); one with a mentor goes to Active training. On the waiting list and had a mentor before: priority list. Active or Awaiting exam: theory done (Passed, or Overridden if nothing shows it), and on the priority list if it has no mentor and is not paused |

A queue worker must run in production.

---

## 15. The Moodle side

**`local_vatssa`:**
- Pushes logins and attempts to CC.
- Offers two web services: get exam attempts, and set a user's attempt limit.

**`quizaccess_vatssapassed`:** no attempt after a pass, and 24 hours between attempts.

The CC token's Moodle service must list these functions:
- `core_user_get_users_by_field`
- `core_enrol_get_users_courses`
- `enrol_manual_enrol_users`
- `core_group_add_group_members`
- `core_course_get_courses`
- `mod_quiz_get_quizzes_by_courses`
- `local_vatssa_get_exam_attempts`
- `local_vatssa_set_user_attempts`

Both run in a local test Moodle (section 17), but not yet on staging or production.

---

## 16. Assumptions to confirm

1. Production has `APP_MODE=division` and `APP_OWNER_CODE=SSA`.
2. Fast-track follows Standard's rules.
3. Transfer requires the division to already be VATSSA, with no override.
4. An inactive visiting controller gets Familiarisation, not Refresh.
5. Mentor lost keeps the training in Active training, on the priority list. A mentor released for a pause also leaves it in Active training, but it joins the priority list only when the leave ends (Daniël, 30 Nov).
6. Completed needs a passed exam report for Standard, Fast-track and endorsement trainings. Refresh, Transfer and Familiarisation need only the mentor's OK (decided 30 Nov). FSS is not decided.
7. Override always counts as a permanent pass of the rating.
8. A rating with no exam linked waits in the Theory stage until marked Not required.
9. Coordinators can log Leave of absence too; pausing the training approves it (Daniël, 30 Nov). They can also pause without a request.
10. One open request per type, except Task, and except that a student's and a staff Close training request can both be open (section 8).
11. Requests have no Discord or email alert; Open requests and the training page are the signal.
12. Pipeline = highest VATSIM rating, capped at C1; endorsement-only = Endorsements.
13. Discord unknown (bot silent two hours) lets people through.
14. Familiarisation counts for the Trainee role in every status.
15. The Needs attention and Stalled flags are hidden while the stage is on, replaced by tasks.
16. "In queue" reads "Theory stage" everywhere while the stage is on, including emails that print the status.
17. **New:**
    - Check activity is only offered for trainings with a mentor.
    - 14 days to answer, with a reminder 7 days before the deadline.
    - Leave of absence: the mentor decides when they ask; staff decide when the student or staff ask.
18. **New:**
    - Priority list order is the date it joined the list, oldest first. After leave, that is the day the leave ended.
    - It is kept per pipeline, like the waiting list.
19. **New:** once a training has a mentor its theory is settled. Even a deleted passing attempt changes nothing.
20. **New (30 Nov):** staff notes and other people's requests are never shown to the student (section 8).
21. **New (30 Nov):** without a mentor, the Request menu has only Task and Close training. The staff bar has no Pause or Grant solo endorsement there either (Daniël, 30 Nov); Resume stays for leave already started.

---

## 17. Ready to push? Checklist

**CC code:** 146 theory tests pass, and the full suite shows no new failures. It is not committed. Push it to staging behind the two switches, with both off at first.

**Before switching the stage on in production:**
1. Check `.env` has `APP_MODE=division` and `APP_OWNER_CODE=SSA`.
2. Run the migrations, including the two theory-stage migrations. They create new tables only.
3. Check a queue worker runs (`QUEUE_CONNECTION` is not `sync`) and the scheduler runs every minute.
4. Run `vatssa:theory-backfill --dry-run` and read its table: where each training goes, its theory, its queue date, and any mentor taken off (section 14). Then run it for real, once, and set `VATSSA_THEORY_STAGE=true`.
5. Check for open old tasks (the journal has the command) and close them.
6. Approve the email texts.
7. Turn on `VATSSA_THEORY_AUTOMATION` soon after the stage. With only the stage on, VATSSA's own emails are not sent, but dialogs such as Mentor lost still say people are emailed.

**Moodle: not ready for production. Ready for a Moodle staging copy.** Both plugins install in a clean local Moodle 4.5.16 (PHP 8.3, PostgreSQL 16) and both PHPUnit suites passed there in full on 30 November: local_vatssa 36 of 36, the access rule 8 of 8 (`D:/moodle-test/rerun-results.log`). The first run, on 29 November, found only test faults: the observer tests needed `preventResetByRollback()`, because the observers deliberately wait for the database commit, and one type check was wrong. They have not yet run against real VATSIM logins, the CC push endpoint or a copy of the live site. A review against Moodle 4.5's own source found no blocker for installing, and the defects it found are fixed:
- The CID is taken from the username only. Before, it could be read from the profile field students can edit.
- The access-rule tests are fixed, and the 24-hour rule now has its own tests.
- A grade change is no longer skipped while a push is running.
- Attempt limits refuse a deleted user.
- An unlimited quiz stays unlimited.
- The out-of-attempts alert also fires when a hand-marked attempt gets its score.
- CC now retries one failed Moodle call.

**Steps on the Moodle staging copy:**
1. Install both plugins. Run their tests again (section 19) if the plugin code has changed since 30 November.
2. Create the CC service user and role from the README. The role needs `moodle/role:assign`, Student under "Allow role assignments", `enrol/manual:enrol`, and `moodle/user:viewdetails`. Each exam course needs an enabled Manual enrolments instance.
3. Create the web-service token and the push token. Put them in CC's `.env` on staging, and set the CC URL in the plugin settings.
4. Map the exams on CC's Theory exams page, using the `vatssa-exam-` idnumbers.
5. Test end to end with a test student: apply, enrol, sit and fail, wait 24 hours, pass, and check CC moves the training to the waiting list. Also test a hand-marked attempt and a deleted attempt.
6. Only then move to production Moodle.

**Things only a running Moodle can show:** whether the service user can see hidden exam quizzes; whether finding a user by username returns them; the proxy settings for reaching CC inside Docker; ad hoc task retries on this cron; how the rule looks on the quiz page and in the mobile app.

## 18. Not done yet

- Delete dead files (Claude cannot delete):
  - `resources/views/vatssa/training/theory-button.blade.php`
  - `resources/views/vatssa/training/open-requests-mentor.blade.php`
  - `resources/views/vatssa/requests/board.blade.php`
  - `resources/views/vatssa/requests/_table.blade.php`
  - `app/Tasks/Types/VatssaLeaveOfAbsence.php`, with its two guards in `VatssaServiceProvider` and its test
- Approve the email texts below. New on 30 November: the line for a student with Moodle waived, and "Your mentor has changed" for a paused student. The rest of the Request received email still tells a student with Moodle waived to do the course and exam.
- Daniël still has to read rule 7 (S1 for new members).
- Test the Moodle plugins on a staging copy of Moodle.
- Update the privacy policy, and the staff SOP and handbook.
- Build the homepage page for `linkContact`.
- Check the production queue worker and any open old tasks.
- Nothing is committed, in either repo. The Moodle plugin repo has no commits at all.
- **Queue date after undoing an override (Daniël decides):** the undo dialog says the date is kept, but it is cleared unless the student has already passed. Keeping it is fair after a mistaken undo. But if the override itself was the mistake, the student would later jump ahead.
- **Minor, not fixed:** two students put ahead of the same person get the same queue date, so their order can be wrong. A student whose theory is done but who has no Moodle account is still told to do the course. With automation on, reopening to Pre-training says an email was sent, but none is. The new models have no factories or seeders.

## 19. Working on this: demo and tests

- **Demo:** `D:/cc-theory-demo` (SQLite, made-up members, no real data). Start `cc-theory-demo` from `.claude/launch.json`, port 8140. Sign in with `http://localhost:8140/_demo/login?id=10000010&to=/trainings`: 10000010 admin, 10000009 ATC Training Manager, 10000005 Pipeline Coordinator (all areas), 10000008 Pipeline Coordinator (some areas). It serves the working copy directly. Run a command on the demo data with `D:/cc-theory-demo/artisan.cmd vatssa:mentor-watch`. Its scheduler is not running, and automation is off, so VATSSA's own emails are not sent.
- **Sign in as a student or mentor:** use their CID. At the time of writing, 10000006 was a mentor, 1700004 a student in Active training, and 1700003 a student on the waiting list.
- **PowerShell and php.bat:** never put a `|` in a PHPUnit `--filter`. The batch file treats it as a pipe, so nothing runs.
- **CC test files:** `tests/Feature/VatssaTheoryCompletedTest.php` and `VatssaTheoryReviewTest.php` (the full review). Run Pint after changing PHP.
- **CC tests:** there is no `.env`, so pass a throwaway `APP_KEY`. The full suite needs `-d memory_limit=2G`. It has known failures: compare names with `D:/cc-theory-demo/known-failures.lst` (leave out the data set suffix), not the count alone.
- **Moodle tests:** `D:/moodle-test`. Start Docker Desktop, then `docker compose up -d` in that folder. The database is in memory, so after every restart make `/var/www/phpunitdata` and `/var/www/moodledata` writable and run `php admin/tool/phpunit/cli/init.php` again (slow on Windows). Then `vendor/bin/phpunit --testsuite local_vatssa_testsuite` (about 10 minutes) and `quizaccess_vatssapassed_testsuite`. Delete the leftover `moodle/lib/tests/zz_vatssa_debug_test.php`.
- **Blade trap:** never put an inline `@php(...)` before a `@php ... @endphp` block in the same file. Blade reads everything between them as PHP, so sections vanish or the page crashes. On 29 November this removed two sections of Open requests and made the cards narrow.

---

## Appendix: every email, word for word

Placeholders in braces are filled in by CC.

### To the student (VATSSA templates, editable)

**Request received** (when the training is created)
- Subject: Training request received
- Body:
  > Thank you for your training request for {rating} in {area}.
  >
  > {moodle_step}
  >
  > How it works: first you complete the theory course and exam, at your own pace. You are not on the waiting list for a mentor yet: you join it only once your theory is complete (it can take up to an hour after your pass before Control Center shows it). The current average wait for a mentor for {rating}, counted from then, is {wait}.
  >
  > Every 30 days we email you to ask whether you are still interested. Please answer each one, or your request is closed.
- {moodle_step} is one of:
  - with a Moodle account: "We are enrolling you in the theory course now. You will get a second email as soon as you are enrolled."
  - without one: "First, log in once to our training platform, {platform_link}, with your VATSIM account. The moment you do, we enrol you in the theory course and email you."
  - with Moodle waived (new, 30 Nov, not approved yet): "You do not need an account on our training platform for this training. Training staff will contact you about your theory." The rest of the email still says to complete the theory course and exam, so that needs rewording for these students.

**Enrolled in the theory course**
- Subject: You are enrolled in the theory course
- Body:
  > You are now enrolled in the {rating} theory course on our training platform: {course_link}
  >
  > Work through the course at your own pace. The exam opens at the end. You have 3 attempts, with at least 24 hours between attempts. Once you pass, you cannot sit the exam again, but you can still review it.
  >
  > You join the waiting list for a mentor only once you pass (it can take up to an hour after your pass before Control Center shows it). The current average wait for a mentor for {rating}, counted from then, is {wait}.

**Theory already passed at application**
- Subject: Theory already passed: you are on the waiting list
- Body:
  > You have already passed the {rating} theory exam, so you skip that step. You are now on the waiting list for a mentor.
  >
  > The current average wait for a mentor for {rating} is {wait}. We will email you when a mentor is assigned.
  >
  > The theory course stays open to you for reference: {course_link}

**Theory complete** (passed, overridden or not required)
- Subject: Theory complete: you are on the waiting list
- Body:
  > Your theory for {rating} is complete. You are now on the waiting list for a mentor.
  >
  > The current average wait for a mentor for {rating} is {wait}. We will email you when a mentor is assigned.

**Mentor no longer available** (Mentor lost or mentor watch, not paused)
- Subject: Your mentor has changed
- Body:
  > Your mentor is no longer available. Your progress is kept: your reports and status stay as they are.
  >
  > You are first in line for the next free {rating} mentor. We will email you when one is assigned.

**Mentor no longer available, while paused** (released at pause, or Mentor lost during a pause; new, 30 Nov, not approved yet)
- Subject: Your mentor has changed
- Body:
  > Your mentor is no longer available. Your progress is kept: your reports and status stay as they are.
  >
  > Your training is paused until {pause_until}. When the pause ends, you join the priority list for the next free {rating} mentor. We will email you when one is assigned.

**Training paused**
- Subject: Your training is paused
- Body:
  > Your {rating} training is paused until {pause_until}.
  >
  > Reason: {reason}
  >
  > It resumes by itself on that date.

**Training resumed**
- Subject: Your training has resumed
- Body:
  > Your {rating} training has resumed.

**Extra exam attempts**
- Subject: Extra exam attempts
- Body:
  > You have been given {attempts} more attempt(s) at the {exam} theory exam: {course_link}
  >
  > There must still be at least 24 hours between attempts.

### To the mentor (VATSSA templates, editable; new)

**No longer mentoring this student** (Mentor lost, released at pause)
- Subject: You are no longer mentoring {student}
- Body:
  > You are no longer the mentor for {student}'s {rating} training.
  >
  > Reason: {reason}
  >
  > Thank you for your work with them. Nothing else is needed from you.

**Student paused** (pause, mentor kept)
- Subject: {student} has paused their training
- Body:
  > {student}'s {rating} training is paused until {pause_until}.
  >
  > Reason: {reason}
  >
  > You stay their mentor. The training resumes by itself on that date.

**Student resumed**
- Subject: {student} has resumed their training
- Body:
  > {student}'s {rating} training has resumed. Please get in touch with them to plan the next session.

### Upstream emails CC reuses (not editable here)

**Interest check** (Check activity, and upstream's automatic checks)
- Subject: Confirm Continued Training Interest
- Reminder subject: starts with "Reminder: ".
- Body:
  > Periodically we are asking you to confirm the interest for your ATC controller application with us.
  >
  > Please confirm your continued interest for your {rating} {type} training.
  >
  > **Deadline:** {date}
  >
  > *If no confirmation is received within deadline, your training request will be automatically closed and your slot in the queue or training will be lost.*
- Button: Confirm Interest

**Training closed** (any closure)
- Subject: Training Request Closed
- Body:
  > We would like to inform you that your training request for {rating} in {area} has been *closed by …*.
  >
  > **Reason for closure:** {reason}
