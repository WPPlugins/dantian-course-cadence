=== Dantian Course Cadence – Student Check-in Emails to Reduce Course Drop-off ===
Contributors: dantianhealth
Tags: student retention, course completion, student engagement, tutor lms, lifterlms
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Weekly check-in emails that keep students on track, catch up late joiners and show you who is falling behind. For Tutor LMS, LifterLMS or standalone.

== Description ==

Students rarely quit in one go. They fall a week behind, then two, then stop.

**Dantian Course Cadence** keeps them moving. It sends each student the right guidance for their week, catches up late joiners automatically, lets you send a catch-up to students who are behind, and tells you how many are falling behind after every weekly dispatch.

Built for cohort-based training providers and course creators. It works with Tutor LMS and LifterLMS built in, and with any other LMS (such as LearnDash) or no LMS at all in standalone mode.

**Built from our own experience.** We created Cadence for our own training courses. Since using it, we've seen engagement with course content and course completion improve significantly, and students tell us they now have a much clearer idea of what to do next and what to focus on each week.

**How it helps students finish**

* **Catch-up for late joiners.** Students who enrol after the course has started get the weeks they missed automatically, rather than starting out behind.
* **Review & send for students who are behind.** See who has missed weeks and send them a catch-up in one step, in the background.
* **Admin digest.** An optional email after each weekly dispatch counts emails sent, failed and held back, and how many students are behind, with the trainer guidance going out for each course.
* **The right guidance for the right week.** Fixed-period or rolling timelines (each student's weeks count from their own enrolment date), with prompts aimed at students, trainers or both.
* **Delivery you can trust.** Automatic retry of failed sends, plus delivery dashboards showing what went out and what failed.

**Who it's for**

* **Cohort programs** — a 12-week certificate or diploma intake where every student starts together and gets the same Week 1, Week 2, Week 3 email on the same day.
* **Rolling-enrolment courses** — self-paced or continuous-intake courses where each student's weekly emails count from their own enrolment date, and a student who joins just after the week's emails went out still gets week 1.
* **Trainer-led programs** — teams where trainers know the content best: trainers suggest edits to the weekly guidance from the front end and an administrator approves them before they go out.
* **Training providers running several courses** — one dashboard showing what goes out this week across every course, what was delivered, and what failed.

It is built around four anchors:

* **Timelines and prompts.** Define Fixed period or Rolling timelines per course (a rolling timeline counts each student's weeks from their own enrolment date), then attach week- or day-level prompts targeted at students, trainers, or both.
* **Email delivery.** Send weekly guidance emails via WP-Cron, with optional consolidation of multi-course learners into a single email, plain-text fallback, automatic retry of failed sends, and an optional "View this guidance online" link back to the on-page guidance. Emails are styled with your LMS's own email template (Tutor LMS or LifterLMS), or a built-in template in standalone mode.
* **Trainer workflow.** Trainers can suggest prompt edits from the frontend; an administrator reviews each suggestion with a word-level diff before it takes effect, and every change is audit-logged. Pending suggestions appear in a dedicated review queue. An optional Auto-Approve mode applies administrators' own suggestions straight away (trainers' suggestions always wait for review).
* **Operational dashboards.** Cross-course overview, a Next dispatch view, email delivery metrics, and an Activity log viewer give operations teams a clear picture of every cohort. Each report has a print view.

The plugin also ships student-facing shortcodes (current week with progress bar, optional history of earlier weeks, search of the current and earlier weeks, and an email-preferences/unsubscribe centre), trainer edit shortcode, Site Health integration, prompt versioning with rollback, manual and background catch-up dispatch, a first-run setup checklist, and optional admin emails: a digest after each weekly dispatch, a preview before it, and a warning if it runs late.

**Supported LMS platforms**

* **Tutor LMS** — built in; the plugin selects this adapter automatically when Tutor LMS is active, and enrolments sync automatically.
* **LifterLMS** — built in; the plugin selects this adapter automatically when LifterLMS is active, and enrolments sync automatically.
* **Any other LMS (including LearnDash) or no LMS — standalone mode.** Administrators manage cohort classes and members directly from the plugin admin. There is no automatic enrolment sync with other LMS plugins, so you maintain the class lists yourself.

If both Tutor LMS and LifterLMS are active, Tutor LMS takes precedence. Only one LMS adapter is active at a time.

**Part of the Dantian suite**

Want progress tracking and more for your cohorts? See Dantian Training Hub (free). Shared class tables mean both plugins read and write the same cohort data when installed together.

**External services**

This plugin does not connect to any external services or third-party APIs. All data processing occurs locally on your WordPress installation. There is no licence check, telemetry, or outbound HTTP call of any kind.

**Free distribution**

This plugin is released free on WordPress.org. It does not contain any paid tier, upgrade prompt, feature lockout, or data collection. The full feature set documented here is the free baseline and is fixed as such.

**Full feature list**

**Authoring**

* Timeline-based weekly guidance per course (Fixed period or Rolling, where each student's weeks count from their own enrolment date)
* Plain-text prompt body (a small set of basic HTML tags such as paragraphs, lists and links is kept)
* One optional attachment link per prompt, shown on the guidance pages with a file-type icon (it must point to this site or an allowed domain, and it is not included in emails)
* Linked course lessons per prompt, rendered as live links in emails and on-page
* Placeholders in email subjects, prompt bodies and the email template: `{student_name}`, `{first_name}`, `{last_name}`, `{course_name}`, `{week_number}`, `{instructor_name}` (LMS mode) and `{current_date}`
* Prompt versioning and rollback with automatic snapshots before edits
* Timeline cloning between courses, including support for approved edits

**Delivery**

* Weekly email dispatch via WP-Cron; a large dispatch continues automatically in passes of up to 100 emails, five minutes apart
* Consolidated multi-course emails (default) or per-course emails (toggle)
* Catch-up emails for late enrolees (automatic on enrolment, a manual one-shot from Email Delivery, and a background "Review & send" for students who are behind)
* Email retry queue for transient failures (hourly cron; the first attempt plus up to 3 retries)
* Plain-text email fallback for deliverability
* "View this guidance online" link in weekly emails (one per course in a consolidated email), opening the guidance page for that course and week (the published page holding `[dhcc_student]` is detected automatically, or set the Student Guidance Page URL under Settings → Emails)
* Optional admin emails (off by default): a digest after each dispatch (emails sent, failed and held back, students behind, and the trainer guidance going out for each course), a preview a set number of days before the dispatch, and a warning if the dispatch runs late

**Trainer workflow**

* Trainer edit suggestions via the `[dhcc_trainer_edit]` frontend shortcode, reviewed by an administrator (an optional Auto-Approve mode applies administrators' own suggestions at once)
* Pending Suggestions review queue with word-level diff
* Suggestion status badges (pending / approved / rejected) for trainers
* Audit-logged trail of every change (who, when, what, why)
* Email notifications for submit / approve / reject events
* Trainers can opt out of their weekly trainer email and of edit-review emails on the email preferences page

**Student experience**

* `[dhcc_student]` shortcode with current-week view and progress tracker
* `[dhcc_this_week]` shortcode: this week's guidance for each current subject on one landing page, with a link to open each
* Guidance search across the current week and earlier weeks
* Optional history of earlier weeks on single-course pages (`show_history="true"`)
* Multi-course consolidated card layout with shared week navigation
* `[dhcc_email_prefs]` shortcode for per-course opt-out
* Unsubscribe link option in guidance emails

**Operations**

* Cross-course Overview dashboard with year→course cascading filters
* Next dispatch view (Overview → Next dispatch) — every prompt due across all courses for any week, grouped by course and week, with quick-preview modal and an "Edit in Timelines & Prompts" link that opens the prompt in the editor
* Email Delivery Dashboard with summary cards and per-course stats
* Activity log viewer with filters
* Print view for each report, without the admin menu
* First-run setup checklist on the Overview, with a one-click "Create student page"
* WordPress Site Health integration (dependency, database, cron checks)
* Versioned database schema: the plugin's tables are created or brought up to date when it is activated or upgraded
* Test-email tooling for single-course and consolidated multi-course previews

== Privacy ==

This plugin stores data locally in your WordPress database to deliver scheduled guidance emails. It does **not** send any data to external services, set tracking cookies, or phone home.

Data stored:

* **Email delivery log** — user ID, course ID, timeline and prompt IDs, week number, send timestamp, delivery status (sent, failed, waived by an administrator, or superseded), retry count and the last error message for each guidance email. Used to prevent duplicate sends, drive automatic retries and show delivery status to administrators.
* **Trainer edit suggestions** — the suggested subject/body text, the reason, attribution to the submitting trainer, the review status, and — when the entry has been reviewed — the reviewer's identity and any review note. Pending suggestions are kept until reviewed; approved and rejected ones are removed automatically once the retention period has passed since review. A submitter's suggestions are deleted on erasure; a reviewer's identity and note are anonymised.
* **Activity log** — administrative actions (such as prompt edits) attributed to the acting user: action, record concerned, previous and new values, metadata and timestamp, retained for security and integrity auditing. An entry for a catch-up action (dismissing or restoring a student's past weeks) also names the student it concerned; that entry is included in the student's export. On erasure the entries are kept for the audit trail, and the user's identifier is removed from them whether they were the actor or the student concerned; free text they wrote (a suggestion reason or review note) is stripped from the entries they performed.
* **Guidance-email opt-out** — a per-site user preference listing the courses the user unsubscribed from. Kept on erasure, so that the user is not emailed again, and deleted when the user account is deleted or the user is removed from the site.
* **Trainer-email opt-out** — a per-site user preference listing which trainer emails (weekly trainer guidance, edit-review emails) a trainer unsubscribed from. Trainer emails are operational, and trainers can opt out of each kind on the email preferences page, where this is disclosed before they choose. Kept on erasure and deleted with the account, like the guidance-email opt-out.
* **Trainer guidance-weeks choice** — a per-site user preference listing the courses on which a trainer chose to receive the weekly trainer guidance only in the weeks they run a scheduled session (offered only when the Dantian Training Hub companion plugin publishes session allocations). Deleted on erasure and with the account; the trainer then receives every week again.
* **Trainer view-mode preference** — a per-site user preference for viewing one course at a time or several together. Deleted on erasure.
* **Prompt version history** — snapshots of a prompt (subject, body, attachment link, linked lessons, placeholders, audience, day offset), taken automatically before each edit, attributed to the editing user. Kept while the prompt exists and removed once it is deleted. On erasure the author identifier is removed and the version content is retained (once the author link is severed the snapshot is no longer personal data).
* **Class / cohort membership** (standalone mode only) — when the plugin manages classes itself (the Dantian Training Hub companion plugin is not active), the classes a user belongs to, their role, and the date added, in the shared `dthub_class_members` table. Included in export and deleted on erasure only while this plugin owns the table; when Training Hub is active it owns and discloses this data instead.
* **Class notes** — free-text notes an administrator writes on a class (the `notes` column of the shared `dthub_classes` table). The plugin does not link them to a user account, so the exporter and eraser do not search them; do not record personal data about individuals there, and edit or delete the notes by hand if you do.
* **Lesson lengths** — the length in minutes an administrator enters for an LMS lesson in the prompt dialog's lesson picker, when the LMS does not store one (Tutor LMS stores a lesson's length with its video; Cadence then shows that and stores nothing). Kept on the lesson as the `_dhcc_lesson_minutes` post meta. It is not tied to a user account, so export and erasure do not include it; the opt-in data removal on uninstall deletes it.
* **Admin digest recipient address** — the email address entered under Settings → Emails to receive the optional admin digest. It is a setting, not tied to a user account, so a personal data erasure request does not remove it; change or clear it in the settings.

Retention: Activity log records are purged automatically after the period configured in the plugin settings (default 365 days); email delivery records are purged after the same period once their course timeline has finished (records of running courses, including all rolling cohorts, are kept because they record who has already received which week). Approved and rejected trainer edit suggestions are purged after the same period has passed since they were reviewed; pending ones are kept until reviewed. On erasure, email delivery records are kept while the user is still enrolled in a course, so that past weeks are not sent again, and deleted once no enrolment is left. Activity-log and prompt-version rows are retained for audit integrity with the personal identifier removed on erasure, rather than deleted.

On uninstall: by default the plugin **preserves** its data so nothing is lost across reinstalls: every table and user-linked row (the email delivery log, the Activity log, prompt version history, trainer edit suggestions, the user meta preferences and lesson lengths) and the plugin settings stay in the database. Once the plugin is deleted, its export, erasure and retention clean-up no longer run, so that data stays until it is removed. Scheduled tasks and temporary caches are always removed. To delete the plugin's own data on uninstall, enable **Course Cadence → Settings → System → Remove All Data on Uninstall** before deleting the plugin. The shared cohort/class tables (`dthub_classes` / `dthub_class_members`) are co-owned with the Dantian Training Hub plugin: the opt-in purge removes them only when Training Hub is **not** installed and no other plugin is still listed as using them; otherwise it keeps them, and they are removed by whichever plugin is uninstalled last.

The plugin integrates with the WordPress Privacy tools: personal data is included in the **Tools → Export Personal Data** report and removed or anonymised (Activity log entries are kept for the audit trail with the user's identifier removed; the email opt-outs, and the delivery records of a user who is still enrolled, are kept so that the user is not emailed again) via **Tools → Erase Personal Data**. Deleting a user account (or removing the user from a site on a multisite network) removes or anonymises the same records, and also deletes that user's email delivery records. A privacy-policy snippet is also registered under **Settings → Privacy**.

== Installation ==

1. Upload the plugin files to `/wp-content/plugins/dantian-course-cadence/`, or install directly through the WordPress plugins screen.
2. Activate the plugin through the **Plugins** screen in WordPress.
3. Ensure at least one supported LMS is active (Tutor LMS or LifterLMS), or use standalone mode if no LMS is installed.
4. Configure timelines and prompts under **Course Cadence → Timelines & Prompts** in the WordPress admin menu.
5. Configure the schedule, email templates, and admin digest and alerts under **Course Cadence → Settings**.

== Frequently Asked Questions ==

= Which LMS platforms does the plugin support? =

Tutor LMS and LifterLMS are built in, with automatic enrolment sync. For any other LMS (including LearnDash), or no LMS, use standalone mode: the plugin provides its own class and membership management, and you maintain the class lists yourself. There is no automatic enrolment sync with other LMS plugins.

= How do I configure weekly guidance? =

Open **Course Cadence → Timelines & Prompts** in the WordPress admin menu to create timelines and prompts, then use **Course Cadence → Settings** for the schedule (Schedule tab), email templates (Emails tab), and admin digest and alert settings (Emails tab → Admin digest & alerts).

= Does the plugin send any data to external services? =

No. All data processing occurs locally on your WordPress installation. There is no licence check, telemetry, or external API call.

= Is there a paid version? =

No. The full feature set is shipped free and is the locked baseline. Future capability, if added, will appear either in this plugin or in a separate add-on plugin — it will not move existing features behind a pay-wall.

= Where can I get support? =

Documentation and guides are available at [https://studio.dantianhealth.com.au/plugins/course-cadence/](https://studio.dantianhealth.com.au/plugins/course-cadence/). Issues can also be reported through the plugin's support forum on its WordPress.org page.

= How are the JavaScript and CSS assets built? =

For full transparency: the human-readable source for every asset is included in the plugin (`src/js/**/*.js` and `src/css/**/*.css`). The minified assets are produced with [esbuild](https://esbuild.github.io/) — the admin-app bundles in `build/` are bundled and minified (`--bundle --minify`), while the frontend modules (`src/js/**/*.min.js`) are minified per file (they load individually through the WordPress Script Modules import map, not as one bundle). Minification only, never obfuscation. No build step is required to run the plugin; the compiled assets ship ready to use.

== Screenshots ==

1. Timelines & Prompts — pick a course, view its timeline, and author weekly prompts with student/trainer audience targeting.
2. Classes — run cohorts standalone with no LMS required: codes, year, status, and member counts.
3. Overview → Next dispatch — every prompt due in the selected week, grouped by course and week, with its audience and status.
4. Cross-Course Overview — delivery and cadence across all active courses, with recent activity and edit-suggestion summary.
5. Pending Suggestions — review and approve trainer edit suggestions with a word-level diff before they go out.
6. Email Delivery → Analytics — per-course delivery metrics for any week, with a badge on the tab when sends fail.
7. Student guidance (frontend) — the learner's weekly view with progress tracker, history, and cross-course search.
8. Trainer editor (frontend) — trainers review and refine a course's weekly guidance and suggest edits from the front end.

== Changelog ==

= 1.1.0 =
* New: Session plan and Notice trainer prompts. Notices reach every trainer each week, highlighted at the top of the email.
* New: with Dantian Training Hub, weekly trainer guidance can go only to the trainers allocated to each session, and trainers can choose this per class.
* New: link a prompt to a Training Hub tutorial or clinic. A moved, cancelled or deleted session is flagged for the admin, never moved silently.
* New: send a moved prompt again in its new week, or Send now into a week already sent.
* New: lesson durations in the lesson picker and Related Lessons.
* New: the Weekly Prompts list shows when each week goes out and how many received it.
* New: "No recipients" group in the dispatch preview, top-up email framing, and Classes screen links to timelines.
* New: `[dhcc_this_week]` shortcode, this week's guidance for each current subject, one row each with a link that opens that subject on the weekly page. A trainer version (`mode="trainer"`) shows a trainer's classes with Edit links that open the first week still editable. Links follow your theme's link colour.
* Change: the `heading` attribute of `[dhcc_student]` and `[dhcc_trainer_edit]` takes a level (`h2` to `h6`) or `none`, and the headings below it step down from it.
* Change: the student weekly page names the subjects with nothing scheduled in one line instead of one card each, and lists finished subjects together, each linking to its final week.
* Change: the trainer class list opens on the current year, with a Show all years link. A class that has not started yet shows its name and the way back to the list.
* Fix: trainer edit locks and email retries now follow each week's own timeline.
* Fix: legacy {{placeholder}} text, trainer-only weeks in the dispatch preview, and the 320px layout.
* Fix: the Pending Suggestions print view shows each suggestion and its notes without Approve or Reject, which acted there without asking first, and prints the full text of each body change.
* Fix: with dark mode on, the unselected view button at the top of the trainer page is white again, not pale blue on teal.
* Change: Timelines & Prompts shows the first prompt without scrolling on a laptop, with one Add New Prompt button that opens on the first empty week.
* Change: a Rolling class is listed on the Next dispatch tab with the week its trainers are sent.
* Fix: a link to an archived or deleted class says so. It no longer opens another class in its place.
* Fix: long links and class names wrap on phones instead of pushing the page sideways.
* Fix: dialogs ask before discarding what you typed, take no typing while they save, and can be closed if the server never answers.
* Fix: Send now leaves out prompts an administrator dismissed for a student.
* Fix: trainers can no longer change a running timeline so that weeks already sent open again.
* Fix: a week that failed to send before a student's access lapsed comes back if they enrol again.
* Fix: on the last day of a fixed period, the guidance page shows the week that was emailed.
* Fix: the Activity log prints every entry (up to 1,000), not only the first page.
* Fix: a scheduled send that is overdue says "Due since", not a next run in the past.
* Fix: triggering the weekly dispatch by hand shortly before the scheduled time no longer makes the scheduled run skip a new week.
* Fix: the late-dispatch alert now reports a weekly run that sent nothing because another dispatch was still running.
* Fix: Send now reaches students when the week was sent by hand ahead of its scheduled time.
* Fix: a trainer's weekly email that failed to send is retried when the week has a prompt for both trainers and students.
* Fix: a student who joins a Rolling class on the send day, after the send time, is now sent week 1.
* Fix: when saving a prompt or timeline fails, the reason shows beside the Save button, where it can be seen without scrolling.
* Fix: an administrator who teaches a course can turn off the weekly trainer email.
* New: Email Delivery lists each failed email with the person, week, reason and retries used.
* Fix: the Approved and Rejected counts on the Overview open the matching Activity log entries.
* Fix: after Pause emails or Resume emails, the week headings update at once and keyboard focus stays on the button.
* New: an Insert example button puts the example email template into the editor, ready to use.
* Change: Pending Suggestions gives the comparison half the table, and labels rewritten text Before and After.
* New: the trainer's Suggest Edit form lists the available placeholders.
* New: give a reason when you reject an edit suggestion; the trainer sees it on the trainer page.
* Change: Archive on the Classes list asks first and says what it does.
* Change: buttons on the Course Cadence admin screens use WordPress's own size, corners and colour.
* Database update to version 2, applied automatically.

= 1.0.1 =
* Improved: on phones, every button, link and checkbox on the student, trainer and email-preference pages is now large enough to tap comfortably (at least 44 pixels), and buttons show they are pressed straight away.
* Improved: status labels (Current, Upcoming, Locked, Subscribed, Pending and so on) each carry their own small icon, so they no longer rely on colour alone, and the current week's label matches the others' lighter style.
* Improved: guidance text and page notes keep to a comfortable reading width on wide screens.
* Improved: the search box hint text on the student page is easier to read.
* Improved: if part of the Timelines & Prompts screen fails, it now says which part, offers a Reload button, and shows any text you had typed so you can copy it before reloading.
* Changed: confirmation and welcome messages state the result plainly ("Class created.") instead of with exclamation marks. Translations of these few messages will show in English until they are updated.
* Fixed: guidance typed as plain text keeps its paragraphs, blank lines and numbered lists on the student and trainer pages, as it already did in emails.
* Fixed: the Overview and Email Delivery print views leave out buttons and filters that did nothing on the printed page.
* Fixed: the catch-up and test email student lists no longer say nobody is enrolled when the enrolled students have opted out of emails.
* Fixed: small links and expandable sections on the Overview and Pending Suggestions screens meet the minimum tap size.

= 1.0.0 =
* Initial public release.

== Upgrade Notice ==

= 1.1.0 =
Adds session plans and notices for trainers, Training Hub session routing and session-linked prompts, send dates on the Weekly Prompts list, and a This Week shortcode for landing pages. Includes a small automatic database update.

= 1.0.1 =
Easier to use on phones: larger tap targets, clearer status labels and more readable guidance text. No settings or data change.

= 1.0.0 =
Initial public release.
