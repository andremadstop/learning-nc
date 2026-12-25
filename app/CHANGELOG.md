# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased]

## [5.26.1] - 2026-12-25 — Skipped exam questions, readable profiles

### Fixed
- **Exam: a skipped question comes back.** Once every question had been seen, skipping the last one or
  answering it submitted the exam at once, with the skipped questions unanswered. Now the exam goes
  back to them. If only one is left and it is skipped again, the learner is asked whether to end the
  exam. An exam without open questions is still submitted by itself.
- **Class register, vCard and own-data export show the short bio and the learning profile as readable
  text** instead of the encrypted form.
- **VirtuProf:** while an exam is running, the chat context treats the last wrong question like the
  other questions of that exam.
- **Duel and gameshow:** translated questions carry the same fields as untranslated ones.
- **A certificate that the retention period has anonymised is not issued a second time** from the exams
  it covered. If no certificate is known for a learner, only exams within the retention period
  (`retention_years`, default 3) count, and after an expired certificate only those since it ran out.
  Older attempts no longer use up the attempt limit either.
- **Class register: a co-instructor with a private profile** is listed with name, role and kudos only.
  Bio, help offers, superpower, level and online status stay hidden from others.
- **Exam: "End the exam now?" no longer stops the countdown.** It is a dialog in the page now, and the
  exam is submitted at the deadline even while it is open.

### Removed
- **The API route `POST /api/courses/{courseId}/enroll`.** The app has no self-enrolment and never
  called it; instructors enrol people, as before.

## [5.26.0] - 2026-12-25 — Notice reports, fairer deadlines, a complete data export

> **Administrators:** one migration, a new table `learning_notice_periods`.

### Added
- **Report of a notice: tick several statuses.** The status filter is a list of checkboxes, so two
  clicks hide, for example, disabled accounts and everyone who confirmed on time. CSV and PDF follow
  the same selection. A person is listed with all their documents as soon as one of them matches.
- **A notice shows who is assigned but still has no access,** as a number in the notice and by name in
  the assignment list. Every sync tries again.

### Changed
- **Report of a notice: the status badge says what the filter says.** People with a disabled account
  show "Account disabled" and people who left show "Left", instead of "Open" or "Overdue". The date
  of an earlier confirmation stays. CSV and PDF keep the state of the document itself, next to the note
  that the account is disabled or the day the person left.
- **The course summary counts only what belongs to the course.** An attempt taken in another course that
  shares a question pool no longer counts in the sessions, accuracy and trouble spots of this course,
  nor in the class summary CSV. Practice without a course still counts.
- **The retention period counts for each assignment period of a notice from its own end.** Until now an
  old period stayed as long as the person was assigned again. It now goes with its due dates and
  reminders, and the current period stays.
- **`occ learning:merge-course` copies learning progress only between questions that are really the
  same:** text, type, scenario, answers and solution. It used to compare the text alone. Questions with
  several matches or with a picture that cannot be compared are listed in the dry run and left out.
- `occ learning:notices:verify` accepts a round that starts later than the publication, if it starts at
  the moment it was created (access set up afterwards).
- **The class summary CSV of a large course loads faster.** The number of database queries no longer
  grows with every learner.
- **Exams and training start with less load on large pools.** Every start read all questions of the pool
  in full, twice. Now only the drawn questions are read in full; how questions are drawn has not
  changed.

### Fixed
- **The deadline of a notice starts only when the person can open it.** If access could not be set up
  while publishing, the days without it no longer count, and a new version starts no deadline for
  someone who still waits. Deadlines already running stay as they are.
- **An upload no longer overwrites a change made to the document in Files.** Learning first saves that
  change as a version of its own and says so; uploading again replaces it. If that upload fails, the
  changed file comes back, not an older version. An upload that stops half-way no longer leaves half a
  document behind.
- **Your own data export lists every assignment period of a notice.** If someone left a notice and came
  back, the end and the reason of the earlier period were lost. The export now has a block
  `notice_periods` with start, end, reason and status of each period. Earlier periods are taken over
  during the update as far as the stored events show them; an end that cannot be determined is marked
  `end_unknown`.
- **The data export no longer hides read errors.** If part of the data could not be read, the file used
  to contain an empty list. Now no file is created, and a page says so and asks to try again later.
- **XP, streak and badges are in the data export even when gamification is switched off.** The export
  used to say 0 points and no badges. The new field `stored_at` gives the last update of the stored
  values.
- **The CSV export of a pool no longer makes up a solution.** A question without a marked correct answer
  was exported with answer 1 as the correct one. The field stays empty now, and the CSV import and its
  preview refuse such a row instead of reading a number from the explanation.
- **The weekly note comes every week, also with many learners.** The job took at most 200 accounts per
  run and ran once in seven days. It now runs hourly in small portions, and every learner who qualifies
  gets one note per calendar week. A failed attempt waits for the next week, so data goes to the AI
  provider at most once a week, as the consent text says. Disabled accounts get no note, and nothing of
  theirs goes to the AI provider.
- **A new study plan no longer wipes the old one.** Ticked boxes and own text in `Lernplan.md` were lost
  when a new plan was made. A plan you changed is now kept as `Lernplan-bearbeitet-<date>.md`; an
  untouched one is replaced as before.
- **A certificate kept over an uninstall no longer counts for a different course.** After `occ
  learning:uninstall --execute --keep-certificates` and a reinstall, new courses started at number 1
  again. An old certificate could then show a learner as certified in an unrelated course and block the
  new certificate there. New courses now get numbers above those of all kept certificates, which still
  verify.
- **Two people revoking the same certificate at the same moment** now make one revocation: the first
  date stays, with one entry in the audit trail and one notification to the learner.
- On a phone, the file field for a new version of a notice document no longer sticks out of its box.

## [5.25.0] - 2026-12-23 — Fairer exam results, disabled accounts, a clearer start

> **Administrators:** no migration. Exam results are now rounded down, so a result just below the pass
> mark no longer passes; certificates already issued stay valid. Disabled accounts are counted apart
> and get no automatic reminders.

### Added
- **The course card shows who is done.** For courses with certification, instructors see how many
  learners hold a valid certificate ("Valid certificate: 3 of 12"). A click opens the completion
  status, which lists who is still missing.

### Changed
- **A course with valid certificates can no longer be deleted, only archived.** Without the course,
  nobody could revoke a certificate any more. For courses deleted earlier, the server administrator
  revokes one with `occ learning:cert:revoke <certificate ID>`.
- **Disabled accounts are counted apart in courses too,** as in the report of a notice.
  The figures of the course card, dashboard and class profile leave them out. The member list, progress
  table, coverage list and team lead report list them last, with their status; the at-risk list leaves
  them out. The coverage and class summary CSV get a last column "Account status".
- **Disabled accounts get no automatic reminders any more:** due cards, streak, exam date and expiring
  certificates. They start again once the account is enabled.
- A late reminder about an expiring certificate names the days really left and comes only once.
- **The JSON import skips choice questions without a marked correct answer** and lists them. It used
  to make the first answer the correct one.
- An AI summary of a pool has the pool number in its file name. Existing notes stay where they are.
- **Instructors no longer take part in the league** and do not count towards the minimum of four
  participants. Earlier matches against them stay readable but no longer count in the table.
- The league tab explains who plays and who sees which names.
- **Pass mark: what a change means.** A note at the minimum score says that issued certificates
  stay valid, that earlier exams are judged by the new value, and that lowering it can give
  learners a certificate from an earlier exam. The coverage list and its CSV now call the column
  "Required pools passed by the current rule".
- **Adventure campaigns: only playable ones to choose.** The course settings listed 24 campaigns,
  but learners could only play four. The list, the recommendation and the preselection of new
  courses now contain playable campaigns only, and a warning appears when none of the saved
  campaigns can be played.
- The training result shows how the XP add up: for correct answers, for finishing, and the sum.
- A training round in which every question was skipped no longer brings XP. XP already earned
  stay.
- The "Practitioner" badge says what counts: three co-op adventures played together to the end.
- **The JSON export says what it leaves out.** Images and audio are not part of a pool's JSON
  export. After **Export JSON** the page now says how many images and audio tracks are missing,
  the file carries the numbers (`_meta.omitted_images`, `_meta.omitted_audio`), and every import
  names them in a warning; **Import pools** does so before anything is saved. Older files import
  as before.
- **Import pools warns about a second pool of the same name.** The preview says when you already
  own a pool with that name; you can still import. Warnings are now shown above the table instead
  of only collapsed inside it.
- The menu of a notice names the action "Close (archive)".
- Pool cards show the time of creation as well as the date, so pools imported on the same day can
  be told apart.
- **Coverage report: "No certificate" instead of "Never passed".** The status says whether there
  is a valid certificate, also for someone who passed before certificates were switched on.
- The hint for the reminder days of a notice names the default from the admin settings instead
  of always "3 days before".
- **Report of a notice: disabled accounts are counted apart.** Someone assigned (for example
  through a group) whose Nextcloud account is disabled stays assigned, but no longer counts as
  open or overdue. This also applies to someone who had already confirmed: they leave the main
  numbers, and their row keeps the confirmation. The summary names them separately, the list shows them last with a note, and
  there is a filter for them; the same in the CSV (new last column "Account status") and the PDF.
  Once the account is enabled again, the person is back in the numbers with the original due date.

### Fixed
- **A result just below the pass mark no longer counts as passed.** Exam results are rounded down:
  79.6 % is 79 %, not 80 %. Certificates already issued stay valid.
- The member list of a course shows names right away. It used to show login names until someone was
  added or removed.
- A league with too few learners says so next to the start button. The button used to end in an
  English error message.
- Accounts whose login name is only digits get the reminder for due cards.
- An answer and its point are stored together; a failed write can no longer leave one without the other.
- Correcting a question keeps the unchanged answers, so earlier results and translations still match.
- The notice report shows an error when it cannot be read. It used to look like an empty report, also
  in the CSV and PDF export.
- "Open document" is underlined, so it reads as a link whatever accent colour a person has chosen.
- When the admin settings cannot be loaded, they can no longer be saved. Default values could overwrite
  what was stored.
- Two pools with similar names no longer overwrite each other's AI summary, and a summary you edited is
  kept as a separate file when a new one is written.
- Deleting an account also removes its saved course summaries and its entries in course archives. For
  accounts deleted earlier: `occ learning:snapshots:clean` lists them, `--apply` removes them.
- Certificates no longer claim that lucky guesses were excluded.
- The AI review of a course receives the learner's real weak spots; it was always told there were none.
- The class summary CSV counts earned badges only, not all badges there are.
- README and store page name the OpenAI-compatible AI service and external videos, and PHP 8.2 as the
  minimum.
- Course rules now link straight to each visible section. The tool list folds up and shows how many tools are active.
- In personal settings, the learning profile folds up to bring AI consent and calendar sync closer. Links to the profile open it for editing.
- On phones, “Create pool” stays in view. Starter pools, question generation and import are under “More actions”.
- **The exam starts at its question.** Clock, attempt and progress share one line, and a started exam
  scrolls to them; on a desktop the first question was below the screen while the time was running.
- **An exam result says what it is a result of.** It names the pool and, in a course with several
  required exams, how many are passed ("1 of 2 required exams passed"). The main button leads
  straight to the next exam that can be started. An exam that unlocks another pool now does so without
  a page reload.
- The learning space lists the pools first and the simulators below them.
- In the league, the button to challenge someone comes right after the name, so a phone shows it
  without sideways scrolling.
- On a phone, the field for adding people to a course no longer has a large gap around its label, and
  a course title no longer breaks inside a word.
- VirtuProf's help for the completion tab speaks of the certificate instead of streaks and badges.
- **Training and review start each question at the top of the screen.** Below the course header, the
  feedback, the self-rating and "Next question" were out of view after every answer. After a right
  answer the solution is no longer repeated below the options, and the review says "Question 1 of 5"
  like the training.
- Training during a running exam on the same pool no longer calls every answer "Incorrect"; it says that
  the result is hidden until the exam is over.
- The settings no longer claim that a new character applies at once: you see it immediately, but only
  "Save settings" keeps it.
- Course rules: the switch for the completion tab says when certification shows the tab anyway. Number,
  date and selection fields in the course, league and admin pages have a frame you can see.
- The sub-tabs in Administration and Communication look like those of the other course areas, removing
  a member or a pool is a labelled button instead of a cross, the league marks your own row with "You",
  and the question list of a pool shows how many questions it has.
- **One introduction instead of two.** Learners who skipped the introduction, or had not set up a
  learning profile, got a second tour from VirtuProf right after it and again on every visit. That
  tour is gone; the profile can still be set up through VirtuProf and the settings. The
  introduction now ends with the next step for your role, and choosing a starter pool leads to it.
  Learners are no longer told to join courses or create pools themselves, and instructors no longer
  that they manage the global settings.
- **"End Exam" stays reachable.** On a phone, and in exams with many questions on any screen, the
  button was cut off at the edge. The question numbers now scroll on their own.
- After a page reload during the last allowed attempt, the Exam tab no longer says that there are no
  attempts left while the exam can still be continued.
- The report of a notice keeps the person's name in view when it is scrolled sideways.
- The open tab in the simulators stands out from the others.
- The league shows its states, and Today its daily missions, in the interface language. Counted days
  use the right form ("1 day"), and similar pool names stay distinguishable on the skill map.
- The hint about creating pools names the instructor group only if there is exactly one.
- **The league and duels show names by the same rule as the leaderboard.** Learners saw the full
  name of everyone in the league, and login names in challenges, in the Champions League, in
  duels and in the list of opponents. They now see the full name of others only if the class
  register is switched on and that person's profile is visible there, otherwise the initials.
  Login names are no longer handed out there at all; instructors still see full names. API
  clients: challenges and duel invitations take the new `participant_ref`, not a login name
  (`inviteeRef` instead of `inviteeUid`).
- **"Learn now" on Today starts the review.** This button, "10 min maintenance" and the trouble
  spots did nothing when clicked on Today. They now open the due cards, and going back leads to
  Today again.
- **Course rules keep what you have not saved.** Saving one section, or using a switch that saves
  at once (LinkedIn, digital credential, Leitner sprint, maintenance card), no longer resets the
  certification, practice exam and other entries still open on the page.
- Adventure: a campaign in progress can be continued where you left it, with your character,
  score, items and reputation. Starting over is a separate choice that says the saved progress is
  lost.
- The league can no longer be reached through the API when it is switched off in the course.
- **Your own courses stay in the course list.** Someone who was taken out of the instructor
  groups no longer saw the courses they had created, although they could still manage them. The
  courses and their action menu are now always listed, and the admin settings say that existing
  courses stay with their instructors.
- An empty learning space says that the instructor has not released anything yet, instead of
  showing a blank page. A failed load is reported as such, with a button to try again.
- Going back from a pool returns to the tab it was opened from, for example "Shared with me".
- The chosen simulator is part of the address, so reloading the page or opening a bookmark shows
  the same tool again.
- "Tools" on Today opens the tools directly when exactly one course offers them. Otherwise the
  button says that you choose a course first.
- The title on a course card is no longer broken into fragments; the badges move below it when
  there is no room.
- **Maintenance card described correctly.** The hint now says that its button starts a short
  review of at most 10 due cards, not the normal review queue.
- Adventure: a campaign you have finished stays marked as finished while you play it again.
- Adventure: a time limit that ran out during a longer break starts again once when you continue.
  Reloading the page does not give you more time.
- Duel, gameshow and co-op: if you reload or sign in again, you can return to the running game
  with its code. The first player back no longer wins just because everyone was away.
- Co-op: reloading the page leads back into the running session.
- Duel, gameshow and co-op: refusals such as a full or already running game are now shown in your
  language.
- Duel and gameshow: the waiting note is a line below the question and no longer covers it.
- Learning buddies: the course owner is now suggested too when their topics match and their
  profile is not private.
- Network simulators (NAT, firewall, routing, port scanner) check addresses, masks and ports
  before calculating: a message at the field instead of a result for a packet that cannot exist.
  The routing table also accepts masks written as /24.
- VLAN simulator: an invalid subnet, an invalid or duplicate gateway and a gateway outside the
  VLAN's own subnet are reported, and routing is no longer shown as possible for that VLAN.
- Guided practice in the simulators is readable in light and dark mode.
- The first correct training answer of a new learner is now credited to the account.
- **Import preview wording.** The summary no longer reads "in 1 pools".
- **Manual corrected.** A pool export was described as coming back "without losses"; it does not
  carry images or audio, and neither does the snapshot of an archived course. Question images are
  kept in the Nextcloud files of the person who uploaded them (`Learning/images`).
- **Reloading the page during an exam no longer loses the answers.** They were held only in the
  open tab until the exam was handed in. They are now also kept in this browser after every
  change and come back when the exam is resumed there; they are removed once the exam is handed
  in or aborted. A reloaded page is also no longer read-only for some seconds. The answers still
  reach the server only with the submission, so an exam cannot be continued on another device.
- **A running exam can be resumed at once after a reload.** The waiting time between two attempts
  also closed the start button of the exam that was still running.
- **The SHA-256 of the CSV in the PDF report of a notice matches the downloaded file.** It left
  out the three bytes (UTF-8 BOM) at the start of the file. PDFs exported before this version
  keep the old number: it is the hash of the CSV from its fourth byte on.
- Practice exams are called "Practice exam" in the list of recent sessions, no longer "Exam".
- The review of an exam no longer shows an empty "Model answer:" for a skipped open question.
- "&" in a course title showed as "&amp;" in the pool list.

## [5.24.0] - 2026-12-18 — Admin switches, phones, formatted questions

> **Administrators:** no migration. Two new switches under Administration → Learning, both on
> by default, so nothing changes until you turn one off.

### Added
- **Admin switch "Assistant VirtuProf"** (#104). Off hides the assistant for everyone, also for
  people who had turned it on themselves; the server refuses chat and interview. What needs the
  assistant goes with it: the AI chat, "Explain via VirtuProf", direct duel challenges (duel
  codes still work) and technical problem reports. Each person's own choice is kept for when it
  is switched on again.
- **Admin switch "Introduction on first start"** (#104). Off: no first-run introduction for
  learners and instructors.
- **"Show the introduction again"** in the personal settings, also on Nextcloud's own settings
  page. It replays the tour and the privacy note; learning profile, courses and AI consent stay
  as they are.
- The VirtuProf chat history can be deleted in the personal settings, also while the assistant
  is switched off.
- **Question texts and explanations show their Markdown as formatting** for learners (bold,
  italic, code, code blocks, links, headings) in training, exam and its review, Leitner, Smart
  Queue, daily challenge, adventure, duel, gameshow, cheat sheet and the question list.
  IT content stays exact: shell commands, globs like `/tmp/*conf*`, root prompts and `---` are
  not read as formatting. Links open only for http(s) and mail addresses.

### Changed
- The introduction no longer asks for a role (#104). The question granted no rights; the tour
  now follows the role Nextcloud knows (admins get the admin tour). The introduction is a
  proper dialog for keyboard and screen readers.

### Fixed
- **Phones (iPhone and iPhone SE):** toolbars and headers wrap instead of cutting off buttons;
  wide tables scroll inside their own area; text fields no longer make iOS zoom; the course
  menu closes after a choice and no longer covers the archive dialog; a long pool name leaves
  no empty band under the title; the VirtuProf status line wraps.

## [5.23.1] - 2026-12-16 — Fixes: exams, games, practice and notices

> **Administrators:** no migration. A review of answer and score leaks; nothing to do after the
> update.

### Fixed
- **Nothing reveals answers or the score during a running graded exam.** While a learner has a
  graded exam running on a pool, training, Leitner, duel, gameshow, the bot modes and practice
  attempts on that pool no longer tell right from wrong, and completing or reading such a
  session withholds its score, pass verdict, XP and level change. The learner's history and
  per-pool statistics leave those sessions out until the exam ends; the result screen says the
  result follows after the running exam instead of showing "null %". The review of an earlier
  graded exam is not handed out again while another exam runs on its pool.
- **Access is checked on every pool a session touches**, also for practice attempts that span
  several pools, for Leitner cards that already exist, and for joining, accepting and rematching
  a duel or gameshow. A practice attempt whose pool left the course is replaced by a new one
  instead of blocking further attempts.
- **The personal data export** withholds correctness and score for questions on a pool with a
  running graded exam, and for graded exams whose course shows the score only. It now includes
  the learner's own multiple-choice, open and PBQ answers.
- **Multiple choice is graded as a whole:** a multiple-choice question answered with a single
  option no longer counts as correct.
- **Games use single-choice questions only.** Duel, gameshow and league draw only questions with
  exactly one correct option, so open questions no longer show their model answer as a button
  and questions with several correct options no longer appear where they cannot be answered.
- **Exam submit:** exams with more than 200 answers are sent in parts. A failed submission keeps
  the answers and offers to try again instead of an invented result; answers the server refuses
  are shown. Answers that could not be sent are kept in the browser for that exam and come back
  when it is opened again, also in another tab; if the browser cannot keep them, the error
  screen says that going back loses them.
- The model answer of an open question and hidden instructor notes no longer reach learners
  through the question and translation reads.
- Notices: the activity email carries a short excerpt of the notice text in its subject; the
  course list reads the notice states with a fixed number of queries; a confirmation in the
  same second as "ask everyone to confirm again" no longer counts.
- Smaller fixes: the dashboard timeline of enrolled courses appears again; a partial save of the
  mode settings keeps the other modes; the CSV pool export has a header row; the course list
  shows the instructor's display name; text direction follows the content in questions,
  answers and explanations; percentages in the heatmap are localised.

## [5.23.0] - 2026-12-15 — Notices: documents to read and confirm

> **Administrators:** three migrations (six new tables for notices, new columns on courses, course
> documents, notice groups, and the version number on document opens and confirmations). Existing
> courses stay courses. A new background job syncs notices every 15 minutes.

### Added
- **Notices: documents to read and confirm.** A new course type for documents that people must
  read and confirm by a deadline, without lessons or an exam. Instructors upload PDF or Markdown
  files, write an optional explanation, set a deadline (1 to 365 days) and assign people
  directly or through groups, which stay in sync. After publishing, every person has a due date
  per document; a new version of a document asks everyone to open and confirm it again. The
  report shows who confirmed on time, late, or not yet, and who is no longer assigned, and
  exports as CSV or PDF. Learners see how many days are left, get a notification with the
  beginning of the text, and reminders before the deadline; instructors can also remind by
  hand and add co-instructors. The privacy notice in a notice lists what it stores and for how
  long. See the manual, 4.1.
- Each open and confirmation of a notice document records the version it was for, and the
  download serves the stored copy of that version, so the report says exactly which version
  someone read and confirmed. A change made in Files becomes a new version at the next sync
  (every 15 minutes, or "Sync now").
- `occ learning:notices:verify <course id>` checks a notice against the audit trail and the
  stored copies of its documents: every assignment and confirmation is logged, every due date
  follows from its record, and every version still has the bytes it was published with.
  Entries older than the retention period, whose audit events no longer name the person, are
  matched by count and reported as a warning.

## [5.22.0] - 2026-12-15 — How much the review shows after an exam

> **Administrators:** one migration. It adds the column for the new review setting; existing
> courses keep today's full review.

### Added
- **Review after a graded exam, in three levels:** a course setting decides what a learner sees
  after an exam that counts: the full review as before, only which questions were wrong
  (without the correct answers), or the score only. It is enforced on the server: for the two
  stricter levels the correct answers are never sent to the browser, and no automatic weakness
  note is written from them. Practice exams keep their full review. Training, practice exams and
  the assistant on the same questions still show solutions; the setting says so.

### Fixed
- The exam result no longer fails to build its review when an entry carries no correct answers.
- **Open questions in a graded exam:** the question sent at the start of the exam carried its
  model answer (hidden from view, but readable in the browser). It no longer does.
- **CSV exports:** a cell starting with a tab or a carriage return is now protected against
  formula injection too, like cells starting with = + - @. This covers every CSV export.
- **First question images uploaded at the same moment:** the second upload failed while the
  images folder was being created. It now goes on.

### Changed
- **Smaller download for the browser:** the main script shrank from 4.8 MB to 3.5 MB (one
  component imported the whole component library). The build now has a size budget per file.
- Build tooling updated (Vite 8, Vue 3.5.46, Pinia 4, vue-router 5); no visible change intended.

## [5.21.0] - 2026-11-27 — The certificate PDF carries its proof, and Chinese content

> **Administrators:** one migration. On PostgreSQL instances upgraded through 3.2 it widens the
> language check of the translation tables to include Chinese; elsewhere it does nothing.

### Added
- **Signed credential inside the certificate PDF** (#103): the downloaded PDF now carries the
  signed credential (the same JSON file as "Download credential") as an attachment, so the
  certificate and its machine-checkable proof travel as one file. A line on the sheet says so.
  PDFs without a credential section are unchanged.
- **Chinese as a content language** (#111, by @justemu in #122): questions and answers can be
  translated into Chinese, learners can pick it as their content language, and the AI features
  name it in their prompts.

### Fixed
- **Large Markdown materials** (#119, by @justemu in #120): manuals with embedded screenshots
  above 2 MiB were refused by the reading view after downloading; the limit is now 16 MiB.
- **French, Russian and Arabic** showed English for many texts since May (for example
  "← Back to courses" in Arabic). About 2,500 strings are now translated. No native speaker has
  read them yet; corrections are welcome (#83 for Russian).

## [5.20.2] - 2026-11-26 — The wait after an exam attempt stays visible

> **Administrators:** no migration.

### Fixed
- **Coming back during the wait** (#92): after a failed attempt the result page counted down to
  the next possible start, but a learner who left and came back to the Exam tab saw nothing, and
  the exam's setup screen offered an active "Start Exam" that the server then refused. Now the
  pool list counts down per pool, and the setup screen shows the wait in the exam card and keeps
  "Start Exam" disabled until it is over, also after "Retake" on the result page. The practice run
  keeps its own limits. Applies to courses that issue certificates, like the result page.

## [5.20.1] - 2026-11-26 — OpenAI-compatible AI is usable

> **Administrators:** no migration, existing AI consents stay valid.

### Fixed
- **OpenAI-compatible AI stayed switched off** (#115, fix by @justemu in #116): with an
  OpenAI-compatible endpoint configured, Learning still reported AI as unavailable, so VirtuProf
  showed no chat input and the consent dialog could never open. A `custom` endpoint now counts as
  available without a key; every other preset needs a key for its endpoint, as when sending.
- **Pool generator:** names an OpenAI-compatible provider instead of showing its internal id, and
  no longer tells users to ask for "Gemini or Ollama".

## [5.20.0] - 2026-11-25 — OpenAI-compatible AI and readable Markdown materials

Two requests from @justemu: VirtuProf can answer through any OpenAI-compatible endpoint, and
Markdown course materials are shown formatted instead of as raw text.

> **Administrators:** no migration, existing AI consents stay valid. An OpenAI-compatible endpoint
> must use https. For a gateway in your own network, or one that only speaks http, turn on
> *Endpoint is in the internal network* below the model field.

### Added
- **OpenAI-compatible AI provider** (#108, implementation by @justemu in #109): DeepSeek, MiMo,
  OpenAI or a self-hosted gateway can be selected in the admin settings, with endpoint, model and
  API key, and tested from there. Users consent to that endpoint before their first message; the
  consent dialog names its host. The API key is bound to the endpoint and never follows a changed
  URL.
- **Markdown materials are readable** (#110): a click on a Markdown material opens it formatted
  inside Learning, with headings, tables, lists, code, links and embedded screenshots
  (`data:image/png|jpeg|gif|webp;base64`). Raw HTML in a file stays text. Remote and relative
  images are shown as their description, so opening a material contacts no other server. A middle
  click or "open in new tab" still shows the plain text, and opening a required document still
  counts as opened.

### Fixed
- **Admin AI settings:** the shared key field is cleared when the provider changes, so a key typed
  for one provider is never saved for another. "Key saved" is only shown for the endpoint the key
  belongs to. A refused AI connection no longer leaves the instructor and tool lists saved without
  the rest of the page, and the error says what to fix.

## [5.19.0] - 2026-11-24 — Simplified Chinese

Learning now speaks Simplified Chinese. On a Nextcloud whose interface language is `zh_CN`, the app,
VirtuProf and the AI consent text are shown in Chinese. Thanks to @justemu for the catalogue
(4,171 strings, #106) and the request (#105).

> **Administrators:** no migration. Existing AI consents stay valid: the consent text gained a
> language, its version did not change.

### Added
- **Simplified Chinese (`zh_CN`)** as the seventh interface language (#105, #106). The admin
  setting *Default language* offers Chinese, and with AI on the assistant answers in Chinese.
- **AI consent text in Chinese:** the consent dialog and the AI notice on the privacy page no
  longer fall back to English for Chinese readers.

### Fixed
- **VirtuProf language:** a stored Chinese VirtuProf language was silently discarded on the server.
  `zh`, `zh_CN` and `zh-CN` are accepted and load the `zh_CN` catalogue.
- **Course-material search for Chinese questions:** the AI context search split questions at spaces
  and dropped words shorter than three characters, so a Chinese question found almost no course
  material. Han text is now searched as overlapping character pairs. Other languages are searched
  exactly as before.

### Not included
- Chinese is an interface language only. Questions are not offered for translation into Chinese;
  Chinese courses are written in Chinese directly.

## [5.18.1] - 2026-11-22 — Update to 5.18 completes on PostgreSQL

The update to 5.18.0 from the app store or with `occ app:update` stopped on PostgreSQL with PHP 8.2
or 8.3 with "Cannot access private constant OCA\Learning\Service\TranslationService::ALLOWED_LANGS",
and Nextcloud then asked for an upgrade. 5.18.1 updates in one step. MySQL and MariaDB were not
affected; with PHP 8.4 or later Nextcloud usually loads the class too late for the error to occur.

> **Administrators, please read:**
> - **If the update to 5.18.0 stopped with that message,** run `occ upgrade` or open Nextcloud in
>   the browser and start the upgrade there. Nothing was lost: the migration stopped before its
>   first statement, and the upgrade runs it again. Afterwards the instance runs 5.18.0 and
>   updates to 5.18.1 as usual.
> - No new migration. `Version011600Date20261121140000` keeps its name; instances that already
>   recorded it skip it.

### Fixed
- **Update on PostgreSQL:** the migration of 5.18.0 read the translation languages from an app
  class. The update loads the installed version of that class first, and in 5.17.0 the list was
  private. The migration now carries its own copy of the list.

### Tests
- New release check `scripts/inprocess-update-probe.sh`: updates the way the app store does, in
  one PHP process, on a throwaway Nextcloud with PostgreSQL or MariaDB. It fails on 5.17.0 → 5.18.0
  with the reported error.
- A unit test keeps migrations from reading app classes outside the migration namespace.

## [5.18.0] - 2026-11-21 — Achievements on Today, lossless pool export, safe certificate libraries

Today lists a learner's achievements, and the activity and notification "Achievement unlocked"
open exactly that section (#101). A pool export now comes back field for field, with the pool's
metadata, instructor notes and all translations, and French and Ukrainian join the translation
languages. The certificate logo and background libraries keep every change when several
administrators work at once (#102). The CSV import no longer misreads three kinds of files
(#65), and on PostgreSQL a Leitner answer is no longer lost once "Mastermind" is earned.

> **Administrators, please read:**
> - **One migration, PostgreSQL only.** `Version011600Date20261121140000` widens the language
>   check of the translation tables to de, en, fr, ru, ar, uk on instances that still carry it
>   from 3.2; anywhere else it does nothing. No tables or columns are added (65 tables, 660
>   columns).
> - **Pool export format.** `occ learning:export-pool --format=json` and **Export JSON** write one
>   pool document (`_meta.format` `learning-pool/2`) instead of a plain list of questions. Scripts
>   that read the old list need to read `questions` from it. Older exports still import.
> - **Certificate libraries.** Changes now take Nextcloud's file lock per library; without file
>   locking (`'filelocking.enabled' => false`) only the revision check below guards renames and
>   deletes.
> - **API contract.** The library answers of `/api/settings/admin/cert-logos` and
>   `/cert-backgrounds` add `revision`; `PUT …/{id}` needs it in the body and `DELETE …/{id}` in
>   the query string, otherwise HTTP 409 `library_changed`; a change waiting longer than 5
>   seconds answers 409 `library_busy`. Other routes and fields are unchanged.
> - **Known issue:** `npm audit` still reports 6 moderate findings from one advisory for
>   `minimatch` under `webdav` through `@nextcloud/dialogs` (since 5.15.0); the only fix npm
>   offers is a breaking downgrade.

### Added
- **Achievements on Today** (#101). With gamification on, Today has an achievements section: the
  unlocked achievements, most recently unlocked first, six at a time with "Show all achievements"
  to unfold the rest right there (there is no app-wide achievement gallery to link to; the one in
  a pool's statistics belongs to that pool), and a friendly line while there are none yet. If the
  user state cannot be loaded, the section says so instead of claiming there are no achievements;
  the other widgets of Today stay optional as before. The activity "Achievement
  unlocked" (stream and email) now opens exactly this section (`/dashboard?section=achievements`):
  Today scrolls there and moves the keyboard focus to its heading. The list comes from the user
  state Today already loads, so the section costs no extra request; with gamification off it is
  not shown. Section heading and list are announced as such, the layout follows the reading
  direction in Arabic, and the texts are in all six languages. Each achievement shows what it
  was for in small text under its name, readable with keyboard, touch and screen reader alike
  (it was only a tooltip before).

### Fixed
- **Certificate logo and background libraries keep every change when several administrators work
  at once** (#102). Adding, renaming or deleting an image is now done under a lock per library,
  and the list is read again from the database under that lock: before, a change made while
  another one was in progress could write back an old list, so an image vanished from the list
  while its file stayed in the app data. Two images added at the same moment now both stay. A
  rename or delete on a list that has changed since the page loaded it is refused with HTTP 409
  `library_changed` and changes nothing; the page shows the list as it is now and says so only
  once the list has been loaded again (if that fails too, it asks to reload the page instead). A
  change that finds another one still running after 5 seconds is refused with 409
  `library_busy`. If the list cannot be saved after an upload, the file just written is deleted
  again. Without Nextcloud's file locking (`'filelocking.enabled' => false`) the lock does not
  hold; then only the revision check guards renames and deletes.
  API: the library answers (`GET`/`POST /api/settings/admin/cert-logos` and
  `/cert-backgrounds`, and their `PUT`/`DELETE` on `{id}`) add `revision`; `PUT …/{id}` reads
  `revision` from the body and `DELETE …/{id}` from the query string, and both answer 409 without
  it or with an outdated one. Uploads take no revision.
- **A pool export comes back without losses.** `occ learning:export-pool --format=json` and
  **Export JSON** now write one pool document in format `learning-pool/2` (`_meta.format`) with
  the pool's name, description and chapter fields, and per question also the instructor note
  (with "visible to learners"), the translations of question, explanation, scenario and
  feedback texts, and the translations of the answers. Imported through occ or **Import pools**,
  it is the same pool field for field; before, the pool's metadata, all translations and the
  instructor notes were lost, and a question without difficulty came back as `medium`. Older exports (a plain list of questions) import as
  before. Not part of a pool export, as documented in `docs/import-pool-workflow.md` (Round trip):
  attached images, the audio bundle (`--media-dir`), review state and course settings.
  A translation the app cannot store (another language than de, en, fr, ru, ar, uk, or no
  text) is reported in the import and left out; the question is imported.
- **Importing an export into an existing pool keeps notes and translations.** **Manage** →
  **Import** read a `learning-pool/2` export but silently dropped the instructor notes (with
  "visible to learners") and all question and answer translations; it now stores them, checked
  and stored as in **Import pools** (a translation that cannot be stored is a warning, the
  question stays imported). The pool's own name, description and chapter fields are not applied
  to the open pool — the result says so and names them, instead of dropping them without a word.
  Nor are they filled into the questions: a question of such a file keeps exactly its own
  chapter, handbook, exam key and difficulty, as in **Import pools**, and the preview shows the
  same.
- **Translations in French and Ukrainian.** Questions and answers could be translated into
  German, English, Russian and Arabic only, although the app speaks six languages: the
  translation dialog, the personal content language and the pool languages in a course now
  offer French and Ukrainian as well. On PostgreSQL instances that were upgraded through 3.2,
  the database's language check on the translation tables is widened to the six languages by
  the update. The new messages of this release address the user informally in French, Russian
  and Ukrainian, like the certificate library messages of this release (the note on pool fields
  not applied, the CSV ambiguity warning); older messages are unchanged.
- **A new achievement shows at once** (Pre-existing). The user state behind Today and the
  achievement gallery is cached for 30 seconds and was only cleared when XP changed. An
  achievement that comes without XP (a RAG contribution, a finished coop simulator) stayed
  invisible until the cache ran out, so the activity link could open Today without it. Awarding
  an achievement now clears the same cache entries as an XP change. An achievement awarded inside
  a Leitner answer (Mastermind) clears them again after that answer is saved, so a page loaded
  in between cannot keep the old state for 30 seconds.
- **The notification "Achievement unlocked" opens the achievements on Today** (Pre-existing), like
  the activity for the same event; before, it opened the start page of the app.
- **CSV import: three misreadings found by the property tests** (#65), in the import and in its
  preview alike. (1) A first question that mentions "question" and "answer" (or "Frage" and
  "Antwort") is no longer dropped as a header: a header is a first row that names the columns
  and does not itself import as a question. Real header rows, English and German, are still
  skipped, also one in the open-question form whose first field is a column name (at most four
  words, no `?` `.` `!` `:`): `question,model_answer,open`, `Question text,Model answer,open`,
  `Fragen,Antworten,open`. (2) An unquoted `;` in an answer (`cd;ls;pwd`, as the CSV export writes it) no longer
  switches the file to the `;` separator: the separator is the one under which more rows import
  as questions; only on a tie does the old rule decide (more fields in the first question, comma
  on a tie). (3) An explanation that is a number is no longer read as the number of the correct
  answer when that reading cannot import (eight answers and an explanation `2`: the old reading
  made nine answers and refused the row); then the row is read as answers, number, explanation.
  Without a header that names the correct column, every row that imported before is read
  exactly as before: when the last field can be the number of the correct answer and that
  reading imports, it wins, as in every earlier version.
  When the other reading would import too (`Q,a,b,1,2`: answers a, b, 1 with number 2, or
  answers a, b with number 1 and explanation `2`), the import and its preview now **warn**
  ("Ambiguous numbers — read as correct answer … without explanation"); a header row with a
  correct column decides. With a header that names the correct column (whole names only:
  `correct`, `correct_answer`, `correct_number`, `right answer`, `richtig`, `richtige Antwort`,
  `korrekt`, `korrekte Antwort`, `solution`, `Lösung`; not `Lösungsweg` or `Solution notes`)
  as its last or second-last column, the number is read from that column for every row as wide
  as the header; that is the one deliberate change for rows that imported before (`correct` as
  the second-last column and a numeric explanation used to be read as one answer more). The shipped examples have a header and are read as before.
- **CSV import: a question text or an explanation `0` is text** (pre-existing), in the import and
  in its preview alike. The readers used PHP `empty()`, which treats `"0"` as empty: a question
  `0` was refused with "Empty question text" and an explanation `0` was dropped. Only an empty or
  blank field is empty now.
- **A card reaching box 5 is saved again once "Mastermind" is earned** (Pre-existing). On
  PostgreSQL, every further Leitner card that reached box 5 after the "Mastermind" achievement
  failed with an error: the achievement check found "already earned" by a failing insert inside
  the answer's transaction, which PostgreSQL then refuses to continue, so the box change and the
  XP of that answer were rolled back. The achievement is now inserted with
  `IDBConnection::insertIgnoreConflict()` (`ON CONFLICT DO NOTHING` on PostgreSQL, `INSERT IGNORE`
  on MySQL/MariaDB), which reports an existing row without an error.
- **The same for a learner's first stats row** (Pre-existing). When two requests of a learner
  without a stats row ran at once (a Leitner answer, a claimed daily mission), the second one
  failed on PostgreSQL in the same way, because the row was created by a failing insert inside
  its transaction. It is now created the same way as an achievement.

### Tests
- A round-trip test checks every column of pools, questions, answers and both translation
  tables: carried by the export or excluded with a reason, so a new column cannot go missing
  silently; one question per type including two interactive subtypes. The same round trip runs
  against a real Nextcloud in the integration suite, where it compares not only the two exports
  but the rows stored for the copy with the rows stored for the source, column by column — a
  field the export never writes would be missing from both exports alike. Both tests also fail
  when a compared column is empty everywhere in the source.
- A shared fixture records how both CSV readers read the shipped examples and 31 hand-written
  files before the fix; the preview and `ImportController::importCsv` read all of them as
  before. The three `it.fails` pins became normal tests, the property test no longer excludes
  the header and separator cases and asserts the ambiguity warning instead of skipping that case, and PHPUnit covers each finding on the server. A differential run against the 5.17.0 preview reader (120,000 generated files without a header, a `;` or the header words, about 216,000 records) found no record that imported before and is read differently now; the only records that import now and did not are rows with eight answers and a numeric explanation.
- An integration test brings the 50th Leitner card to box 5 for a learner who already has
  "Mastermind" and checks on PostgreSQL and MySQL that box, XP and mastered count are stored; a
  unit test models PostgreSQL's aborted transaction and fails on the old failing insert.
- **Manage** → **Import** and its preview are tested with a `learning-pool/2` file in the
  `pools` wrapper whose pool has chapter, handbook and exam-key prefix: none of them reaches the
  question; without the format marker they still do.

## [5.17.0] - 2026-11-21 — Certificate presentation: backgrounds, PDF download, links in activities

Certificates get a presentation layer: a background library with three built-in backgrounds and a
strength per course (#93), a PDF download made in the browser (#94), and the JSON credential
behind "Technical details" (#95). Learning's activities now link the course, pool and
announcement, also in the digest email (#85); "exam attempts used up" reaches the course's
instructors as an activity (#87); and the Pools search follows up on the last points from #98.
Thanks to @alphalib-g for the reports and follow-ups in #85, #87 and #98 and for testing each
step again.

> **Administrators, please read:**
> - **No migrations, no repair step.** The database schema is unchanged (65 tables, 660 columns).
>   New certificate design keys are stored in the existing course layout; a course without a
>   background keeps exactly the layout it had.
> - **Background library:** uploaded backgrounds are stored in the app data folder
>   `cert-backgrounds/` (at most 20, PNG, JPEG or WebP, up to 2 MB and 4000 pixels per side,
>   re-encoded on upload). `occ learning:uninstall` names the folder among those it leaves in
>   place.
> - **Logo uploads are re-encoded too.** A logo added to the certificate logo library from now on
>   is decoded and encoded again before it is stored, like a background: EXIF and GPS data,
>   comments and anything appended to the file are removed. A file the server's image library
>   cannot decode (for example an animated WebP) is now refused with `unsupported_type`. Logos
>   already in the library stay as they are; a course that picks one of them gets a re-encoded
>   copy. Copies a course already has and certificates already issued are not changed.
> - **New activity setting** "Exam attempts used up (for the course’s instructors)" under
>   Personal settings → Notifications, with stream and email on by default. Activity emails
>   need what Nextcloud needs for any activity email (background jobs via cron, activity emails
>   enabled, an email address on the account).
> - **API contract.** New routes: `GET`/`POST /api/settings/admin/cert-backgrounds`,
>   `PUT`/`DELETE /api/settings/admin/cert-backgrounds/{id}`,
>   `GET /api/settings/admin/cert-backgrounds/{id}/image` (administrators only),
>   `GET /api/courses/{courseId}/cert-layout/backgrounds`,
>   `GET /api/courses/{courseId}/cert-layout/backgrounds/{backgroundId}` and
>   `PUT /api/courses/{courseId}/cert-layout/background` (the course's instructors). The
>   learner's certificate response adds `credential_download_allowed`; the certificate
>   presentation adds `background`, `background_builtin` and `background_intensity`; the
>   course's mode configuration accepts `credential_download`. Existing routes and fields are
>   unchanged.
> - **Known issue:** `npm audit` reports 6 moderate findings, all from one advisory for
>   `minimatch` pulled in by `webdav` through `@nextcloud/dialogs`. They were already in 5.15.0
>   and 5.16.0. The only fix npm offers is a breaking downgrade of `@nextcloud/dialogs`, so it
>   waits for an upstream update. The new dependency `modern-screenshot` 4.7.0 (MIT, exact
>   version, no dependencies of its own) adds no finding.

### Added
- **Certificate backgrounds** (#93). Administration → Learning has a background library below
  the logo library: upload PNG, JPEG or WebP (the type is checked by content; SVG is refused,
  also when renamed to `.png`), name, rename and delete them; the list says how many courses use
  each one, and before a background in use is deleted the dialog says how many courses will lose
  it. Every upload is re-encoded on the server: camera and location metadata are removed, a
  photo taken upright on a phone stays upright, and a JPEG or WebP that would grow past the limit
  is written at a lower quality instead of being refused. Three backgrounds ship with the app,
  drawn in the instance's primary colour: **Double frame**, **Corner ornaments** and **Fine line
  pattern**; **No background** stays the default. Under Course rules → Certificate design each
  course picks a background and its strength (10–100 %) with a live preview. The text always sits
  on a light paper area and the QR code on white, so both keep their contrast in light and dark
  mode. Issued certificates keep the background they were issued with, also after it is deleted
  from the library. The background is printed and is part of the PDF. The public verification
  page does not show it (#100).
- **Download a certificate as PDF** (#94). "Download as PDF" sits next to "Print" wherever a
  certificate is shown: for learners in Completion & certificate and after the exam, for
  instructors on the copy in the compliance report. The PDF is made in the browser, without any
  server-side tool or external service: one A4 landscape page that looks like the printed
  certificate, with background, logo, stamp, signature and a QR code that opens the verification
  page; right-to-left and Cyrillic text come out as on screen. A line in the bottom margin marks
  it as a presentation copy and says how to check it; the paper print does not carry it. The file
  is named after the course and the issue date. If the browser cannot make the PDF, the page says
  so and points to "Print". The PDF is an image: its text cannot be searched or selected; the
  certificate on screen and the verification page are the accessible versions.
- **"Technical details" for the JSON credential** (#95). The JSON button moved into a closed
  "Technical details" section below the actions, with "Digital credential for IT systems (JSON)",
  one sentence on what it is for and "Download credential (JSON)". Under Course rules →
  Certification a new switch, "Show learners the digital credential (JSON)", is on by default
  (also for new mandatory-training courses) and saves at once; switched off, learners no longer
  see the section. Instructors always see it on their copy. The download itself, the verification
  page and the personal data export are unchanged.
- **Links in Learning's activities** (#85), in the activity stream and in the digest email. The
  course name opens the course; in the certificate activities (issued, expiring, expired,
  revoked) and in "new certification cycle" it opens the course's Completion & certificate
  tab. A new pool's name opens the pool, an announcement's title the course feed, an achievement
  the Today page. Activities from before the update get the links too, because they are added
  when an activity is shown or mailed. A course that was deleted, or that the reader no longer
  leads or belongs to, keeps its name without a link.
- **"Exam attempts used up" as an activity** (#87) for the course's owner and co-instructors,
  not the learner, with its own row in the notification settings (email on by default). The
  learner's name and the course name link to the course's member list, where "Open a new
  certification cycle" resets the attempts. It comes together with the bell notification, once
  per learner, pool and certification cycle, and only for attempts used up after the update.
  Someone who no longer leads the course sees it without the learner's name and without links.
- An expired or revoked certificate now says so on the learner's own card too, on screen, on
  paper and in the PDF.

### Changed
- **Pools search** (#98): a learner, or an instructor in the student view, who clicks a question
  hit from a course they are enrolled in now lands on that pool's Training instead of "Could not
  find the pool for the selected question". As before, learners do not get "View questions" with
  its answer key. The × that clears the search is a 28 px square inside the field (it was taller
  than the field) and gives the keyboard focus back to the field.
- **Right-to-left** (#98): the magnifier and the × of the Pools search, and the × of the question
  search in a pool's View questions and Manage, follow the reading direction.
- The topic tags on the Adventure campaign cards read as words in the user's language instead of
  internal ids.
- The three App Store pictures `screenshots/08-en-dashboard.png`, `09-en-certificate.png` and
  `11-en-pools.png` (referenced by no `info.xml` since 5.14.0) were removed from the repository.
  They were never part of the app package.

### Fixed
- **Printing inside Nextcloud** gives one A4 landscape page again. Two of Nextcloud's own page
  rules took the printed certificate out of the page flow, so the browser printed on its default
  paper in portrait; this was the case since certificates got their own print layout, up to and
  including 5.16.0.
- An announcement activity no longer shows the announcement's current title to a reader who has
  left the course or whose course was deleted; the activity is shown without the title (since
  5.16.0).
- The magnifier icon in the Pools search field is visible; it had no size and never showed
  (since 2.7.0).
- In Weak questions, a wrong rate between 50 and 69 % uses the theme's warning colour, readable
  in light and dark mode (the old yellow had 2.1 : 1 on white).
- Accessibility: the hits of the question search in a pool are buttons in a plain box instead of
  list items that screen readers announced as an empty list (#98); the × of that search has a
  name and fits the field (#98); "Back to pools" is translated in French, Russian and Arabic, so
  its visible text matches its name.

### Tests
- A print gate for certificates with backgrounds (contrast measured behind every text box, QR code
  decoded from screen and paper) and a print test that reproduces Nextcloud's page rules.
- A PDF gate (`npm run test:pdf`, also run before every push): one page 842 × 595 pt, one image at
  about 200 dpi, the QR code decoded back to the verification address, no request to another
  host, Arabic and Russian compared with the browser's own rendering; on desktop Chromium and in
  the phone layout in Chromium and WebKit.
- Integration tests on PostgreSQL and MariaDB for a large library background through issue,
  deletion and the asset sweep, the JSON switch (download unchanged), the activity links in the
  stream and in the digest HTML, and the "exam attempts used up" activity.
- Persona stations for backgrounds, the PDF, technical details, activity links, the learner search
  hit, right-to-left search fields, "exam attempts used up" and a photo logo with EXIF.
- The uninstall probe runs again against the current configuration stub.

## [5.16.0] - 2026-11-19 — Questions as a short slideshow, course and pool fixes

Mandatory training in everyday use: a new certification cycle after a revoke, a limit on exam
attempts, confirming a document only after opening it, Nextcloud activities with email, tidier
learning materials and one clear next step through a course (#84–#92). Then the pool and course
points that followed (#79, #96–#99), and questions with spoken media that play like a short
slideshow (#66). Thanks to @alphalib-g for the reports (#79, #84–#92, #96–#99) and for testing
each step again.

> **Administrators, please read:**
> - **Migrations.** `Version011200Date20261118090000` adds `exam_attempt_limit` to the courses and
>   `reopen_reason` to the assignments. `Version011300Date20261118150000` adds the table
>   `learning_doc_opens` (when a learner last opened a required document) and the course column
>   `open_before_confirm`. `Version011400Date20261118170000` adds `removed_at` to the course
>   documents. `Version011500Date20261118190000` adds `exam_attempt_limit_since` to the courses.
>   No existing data is changed: existing courses keep unlimited exam attempts, confirming
>   without opening and their exam lock as they are.
> - **Activity emails** (#85) need what Nextcloud needs for any activity email: background jobs
>   via cron, activity emails enabled by the administrator and an email address on the account.
>   Emails come as a digest at each user's chosen interval.
> - **New settings for new mandatory-training courses only.** The "Mandatory training with
>   certificate" profile now starts a course with 3 exam attempts per pool and certification
>   cycle, "Exam only after all required content is completed" on, and "Confirm required
>   documents only after opening them" on. A profile is not applied to existing courses; set the
>   switches there by hand if wanted.
> - **API contract.** Learners no longer receive `material_folder` and `nc_group_id` with a course
>   or from `GET /material-folder` (only `linked`); instructors and administrators keep them.
>   `POST /api/courses/{id}/pools` answers with `pool_view_only` (403), `pool_not_found` (404),
>   `no_permission` (403), `course_not_found` (404) or `already_added` (409) instead of a plain
>   400. New routes: `GET /api/courses/{courseId}/certification-cycles`,
>   `POST /api/courses/{courseId}/members/{memberId}/new-cycle`,
>   `DELETE /api/courses/{courseId}/documents/{documentId}`,
>   `PUT /api/settings/personal/archive-confirm` and `PUT /api/settings/personal/question-media`.
> - **Media bundles** (#66): the format `learning-question-media/2` adds a spoken explanation per
>   answer option. `/1` bundles import as before and leave option voices alone.
>   `occ learning:export-pool <poolId> --media-dir=<new or empty dir>` writes a pool's media back
>   out as a bundle.
> - **Known issue:** `npm audit` reports 6 moderate findings, all from one advisory for
>   `minimatch` pulled in by `webdav` through `@nextcloud/dialogs`. They were already in 5.15.0.
>   The only fix npm offers is a breaking downgrade of `@nextcloud/dialogs`, so it waits for an
>   upstream update.

### Added
- **A new certification cycle** (#84). After a revoke, the course's member list shows a
  "Certificate revoked" badge and "Open a new certification cycle" next to it. The dialog says what
  it resets: after a revoke, earlier exam passes stop counting, the attempts start again and the
  required documents have to be confirmed again. Nothing is deleted; the revoked certificate,
  earlier confirmations and exams stay as evidence, and the new cycle is recorded in the compliance
  chain. The learner is notified on the revoke and when the new cycle opens.
- **Exam attempts per pool and certification cycle** (#87), in Course rules of courses that issue
  certificates. Empty means unlimited, as before. Every started attempt counts, also an abandoned
  or timed-out one; counting starts when the limit is switched on or when the learner's current
  cycle started, whichever is later. Instructors are not limited. When the attempts on a pool the
  certificate needs are used up, further starts are refused, the learner is told why, and the
  course's instructors get one notification. "Open a new certification cycle" in the member list
  starts the count again; the failed attempts stay as evidence.
- **Confirm only after opening** (#86): with "Confirm required documents only after opening them"
  (Learning materials → Required content), "Confirm I have read this" stays disabled until the
  learner has opened the current version of the document, and the server refuses a confirmation
  without it. Only the last open per learner and document is kept, only while the switch is on, and
  nobody in the course is shown it. It is deleted with the account, when the learner leaves the
  course, when the switch is turned off and after the instance's retention period. The privacy
  notice of the mandatory training names it.
- **Nextcloud activities with email** (#85) for enrolment, certificates (issued, expiring,
  expired, revoked, new cycle), the reminders a team lead sends, the course feed (new pool,
  announcement) and unlocked achievements, each with its own row under Personal settings →
  Notifications. Email is on by default for enrolment, certificates and reminders, off for the
  feed and achievements. Every reminder a lead sends now reaches the learner's email.
- **One clear next step** (#92) in certifying courses: after the required materials "Go to the
  exam", after a pass "Go to my certificate", after a fail the attempts left, a countdown to the
  next possible start and "Back to the learning materials", with no attempts left a question to
  the instructors. Courses without a certificate look as before. An empty course offers "Add
  pools" right under "No pools assigned" to instructors.
- **Questions with spoken media play like a short slideshow** (#66). When a question has a spoken
  intro, Training, Leitner and Smart Queue show the intro first – line by line, with the speaker and
  progress dots – and keep the scenario, the question and the answers covered until the intro
  ends. Tap the covered area, move the keyboard focus onto it, or rest the pointer on it for half a
  second to see the question at once. After answering, a short tone says right or wrong, the right
  option is marked, and the spoken explanation of the chosen option(s) plays before the dialog. Two
  switches in the player, **"Play automatically"** and **"Sounds"**, are stored per user and are
  off by default; tones follow autoplay unless set on their own. "Calm display" and reduced motion
  are respected; exam mode is unchanged. For authors: the media bundle format
  `learning-question-media/2` adds a spoken explanation per answer option
  (`occ learning:import-question-media`), voices follow their answers when an editor reorders
  them, and `occ learning:export-pool <poolId> --media-dir=<new or empty dir>` writes a pool's
  media back out as a bundle.
- **Archiving explained** (#99): "Archive" opens a short dialog that says what archiving changes
  and what it does not: learners keep the course, training, materials, exams and certificates;
  only the exam date reminder and the Dashboard countdown stop. An archived course shows the same
  explanation to instructors, and learners get a short note. "Don't show again" skips the dialog;
  "Explain before archiving" in Learning's personal settings brings it back.
- The data export lists the read confirmations of required documents.

### Changed
- **Mandatory-training profile** (#89): new courses start with "Exam only after all required
  content is completed" on. If documents are ticked Required while the switch is off, a note above
  the materials table says so, with a button to the switch.
- **Learning materials** (#90): "Scan folder" takes entries whose file was deleted or left the
  linked folder out of the list, and instructors get a × to remove such an entry by hand. Read
  confirmations are kept; if the file comes back, its entry and its confirmations count again, and
  a required mark rests while the file is gone. Both steps are recorded in the compliance chain. A
  file that cannot be opened (for example a view-only share) says why to instructors; learners see
  a short "cannot be opened right now". Learners only see files that are actually in the folder.
- **"Add pool to course"** (#97) shows pools you cannot add greyed out with the "View only" tag and
  the reason, and a refusal names the pool and says why.
- **Pools search** (#98): a question hit reads "Question ID 304" (the ID Pool rules expects), and
  clicking it opens that question: in an editable pool in its editor, in a view-only pool under
  View questions, also for pools reached through a course you lead. Inside a pool, a number finds
  the question with that ID first, also IDs 1 to 9.
- The member list shows each learner's display name, with the user ID beside it when it differs.
- "Learning achievements" in the notification settings is now called "Gamification: unlocked
  achievements"; the stored choice is kept.
- **Bundled content no longer names third-party certification vendors.** The three vendor-branded
  starter pools are no longer shipped; pools you already imported stay as they are. Placeholders,
  simulator headings, the app description and AI prompts use neutral examples. Two adventure
  campaigns have new ids (`unsichtbare_bedrohung`, `erster_tag`); the upgrade moves saved games,
  co-op sessions and course campaign selections to them, so no progress is lost. The adventure
  focus tags are neutral too (`threat_analysis`, `it_fundamentals`, `network_fundamentals`,
  `security_fundamentals`, `linux_fundamentals`); saved games do not store them.

### Fixed
- **Right and wrong after answering** (since 2.7): after answering in Training, Leitner or Smart
  Queue, a right answer was shown red and the right option was never marked green. The review now
  marks the right option.
- **Search hits** show their pool's name again instead of `{pool}` (#98).
- Course and pool titles on the Dashboard, in the pool lists and in a course's Pools tab show no
  square block on hover or focus (#79).
- The class summary CSV of a course without gamification leaves out the game columns (#79).
- "Specific question IDs" and the selects in Pool rules span the full width (#88).
- The public certificate verification page scrolls and keeps its contrast with any theme (#91).
- **Weak questions** (#96): the question text wraps in its column, the table scrolls sideways on a
  narrow screen, and a question cut at 120 characters ends with "…".
- "Certificate issued" after an exam only for a certificate this exam issued; with a valid earlier
  certificate the result says it stays valid.
- The compliance reminder notification names its course again.
- Pool names and area names with `&` or quotes are shown as written in the next-step texts, the
  locked-pools note and the remove dialog.
- Two instructors opening a new certification cycle for the same learner at the same moment get
  one cycle; the second request is refused with 409 `concurrent_change` and writes nothing, also
  on MySQL and MariaDB.
- Starting an exam twice at the same moment, for example from two tabs, starts one exam; the
  second start continues it. This also holds at the last allowed attempt.
- Accessibility: Escape closes a dialog also from a checkbox or radio; dialogs put
  `aria-describedby` on the element Nextcloud renders as the dialog (also the AI consent dialog);
  the Pools search and the question editor name their controls; the question position in Training
  and paused weak questions keep their contrast; the jump to a question honours "Calm display".
- Arabic names the certification cycle جولة اعتماد, no longer like the course.

### Tests
- Integration tests for Nextcloud 33, 34 and 35 build the security middleware alike (#65).
- Several processes start the same exam at once on a real database; two reopens of the same
  certification cycle on PostgreSQL and MariaDB.
- Persona stations for the new cycle, confirm after opening, used-up attempts, stale materials,
  next steps, view-only pools, the pool search, archiving, long weak questions and the question
  card with intro.

## [5.15.0] - 2026-11-18 — Dead links explained, calendar feed limits, build and API fixes

Links that lead nowhere now say why and offer a way on (#82), the public calendar feeds have a
limit per address, and the second wave of quality checks (#65) found and fixed several things the
production bundle and the API did differently from the tests.

> **Administrators, please read:**
> - **No migration.** The database schema is the same as in 5.14.1.
> - **Calendar feeds are limited** to 120 requests per 10 minutes per IP address and route. That
>   leaves room for many subscribers behind one address (a school network, Google's shared
>   fetchers). If an instance needs more, raise it with Nextcloud's `ratelimit_overwrite` system
>   setting, for example
>   `'ratelimit_overwrite' => ['learning.ics.feed' => ['anon' => ['limit' => 300, 'period' => 600]], 'learning.export.exporticspublic' => ['anon' => ['limit' => 300, 'period' => 600]]]`
>   (route names in lower case; the second one is the old feed address from 2.7.0).
> - **Before an update**, `scripts/schema-drift.sh` in the repository compares the schema of an
>   instance with a fresh one and with the entities of the new version, and names columns or
>   tables that would break it. How to dump the live schema: TESTING.md, "Before every release".

### Added
- **Dead links explained** (#82). A course that was deleted, is not shared with you or never
  existed, a pool or question link to a pool that is gone, an archived course, a course area you
  cannot open, an adventure link while gamification is off and an unknown address inside the app
  each get a short explanation and a way on, in all six languages and announced to screen
  readers. "Deleted" and "no access" look the same, so the page never reveals a course you may
  not see.
- **Schema check for administrators**: `scripts/schema-drift.sh` (see above), with a self-test.

### Changed
- **Public calendar feeds** are limited to 120 requests per 10 minutes per IP address, with the
  `ratelimit_overwrite` escape hatch above. Before, they had no limit.
- **Support tickets**: the author of a ticket no longer receives its AI triage through the API.
  The interface shows the same as before; administrators keep the triage in their inbox.
- **Route security is declared with PHP attributes** (`#[NoAdminRequired]`, `#[NoCSRFRequired]`,
  `#[PublicPage]`) instead of PHPDoc annotations. No route changes its behaviour.
- **ESLint 10 with a flat config** (#71), with the same strictness as before. Development only;
  nothing of it ships in the app.
- **API contract**: course pool and member rows are sent with all their fields instead of
  `{"id": N}`.

### Fixed
- **Classes and attributes dropped in nine components.** The production bundle kept template
  comments, which turned these components into fragments, so classes and attributes passed by
  the parent were lost without a warning. The bundle has no template comments any more.
- **Responses that held only `{"id": N}`** carry all their fields again.
- **PBQ grading in exams**: a native `change` event from a dropdown or the cable, diagnosis or
  CLI simulators was saved as the answer and graded the question wrongly.
- **Question language switcher**: the DE/EN buttons in training, exam, Leitner, smart queue, duel
  and game show switch the question language again.
- **Deep links through `index.php`** (`/index.php/apps/learning/...`, older links and bookmarks)
  keep their route instead of ending on the start view.
- **VirtuProf panel**: every touch ran its touch handlers twice.

## [5.14.1] - 2026-11-17 — Pools on long-running installs, app icon caches

A hotfix for two things alphalib-g ran into after 5.14.0 (#81, #83), and for pools on installs
that started on 1.x or 2.x. Thanks to @alphalib-g for checking again and reporting back.

> **Administrators, please read:**
> - **No migration.** A new repair step (`ClearStaleThemingIcons`, "Clear cached Learning icons in
>   theming") runs after the update and deletes only this app's icons cached by Theming
>   (favicon, touch icon, app icon); Theming renders them again on the next request. It never
>   fails an update.
> - The app icon now also ships as `img/learning.svg` and `img/learning-dark.svg`, which Nextcloud
>   prefers over `app.svg`. Browsers that cached the old icon for months load the new file name.

### Fixed
- **Pools on installs that started on 1.x or 2.x.** These still have the old column
  `learning_pools.visibility`. Since 5.11.0 every full pool read failed there with
  "visibility is not a valid attribute": the own pool list, opening a pool, export, merge and
  `occ learning:import-question-media`. The column is read and ignored again; nothing is dropped
  or changed.
- **App icon** (#81): the new icon from 5.14.0 now reaches the Apps list, the favicon, the touch
  icon and the settings sidebar after an update. Browser caches kept `app-dark.svg` for up to six
  months and Theming kept its rendered icons forever; the icon has new file names, and the repair
  step above clears Theming's cache.
- **Russian** (#83): "certificate" is "сертификат" everywhere; two strings used "свидетельство".

## [5.14.0] - 2026-11-17 — Rich feedback and audio per question, required content per renewal, certificate branding and print, security hardening

Rich feedback per question (#66), an example course and the second wave of quality checks (#65),
then everything alphalib-g reported after 5.13.0 (#59, #72–#81). Thanks to @alphalib-g for the
reports, the screenshots and the patience in testing each step.

> **Administrators, please read:**
> - **Migrations.** `Version010900Date20261116090000` adds `hint`, `background_fact`,
>   `key_takeaway` and `option_feedback` to the questions and their translations.
>   `Version011000Date20261116120000` adds the tables `learning_qmedia_tracks` and
>   `learning_qmedia_cues` (audio per question). `Version011100Date20261116150000` adds the table
>   `learning_doc_confirms` (read confirmations, one row per confirmation) and the columns
>   `document_id` (course videos), `file_id` and `confirm_after` (course documents) and
>   `reconfirm_per_cycle` (courses). Existing read confirmations are taken over and keep counting;
>   duplicate required-document rows are merged without losing progress. A new repair step
>   (`RemoveOrphanedQuestionMedia`) and the daily consistency job remove audio files whose question
>   or pool is gone.
> - **New command** `occ learning:import-question-media <poolId> <bundle-dir> [--dry-run]` imports
>   audio, timelines and keywords per question (format `learning-question-media/1`). Files are kept
>   in the app data folder, not in anyone's Files. Anything unknown or refused is listed and the
>   command exits with 1. `occ learning:uninstall` removes the tables and names the app data folder,
>   which it leaves in place.
> - **Example course** `examples/app-tour` is in the repository only, not in the App Store package.
>   The full audio is attached to the 5.14.0 GitHub release as `app-tour-media-full.zip`.
> - **Who issues a certificate** (#77). The issuer name of new certificates comes from the course's
>   new field "Organisation name", else from the **operator name** in Administration → Learning
>   (operator details), else from the Theming name. On an instance with operator details, new
>   certificates therefore name the operator instead of the Theming name. Issued certificates do not
>   change. The public verification page now also shows "Signed by" with the host of the Nextcloud
>   that signed the certificate.
> - **Certificate logos** (#78). Administration → Learning → "Certificate logos" holds up to 20
>   logos (PNG, JPEG or WebP, up to 1 MB, checked by content). **SVG is refused**, with a hint on how
>   to get a PNG. A course picks one in its certificate design, or keeps the Theming logo. Deleting a
>   logo that courses use sets them back to the Theming logo. Certificates issued from 5.14.0 keep
>   the logo of their issuance, also the Theming logo. An SVG Theming logo is never converted by the
>   app; it is kept through the PNG copy Nextcloud makes of it, and without that copy those
>   certificates, like all issued before 5.14.0, follow the current Theming logo.
> - **Technical tickets** (#59). Administration → Learning names the administrators who are
>   notified of a new technical ticket. Only administrators can be chosen, because the notice links
>   to the admin inbox and names the ticket's subject; an empty list means nobody is notified.
>   Administrators archive, restore and delete technical tickets. `GET
>   /api/settings/admin/support-tickets` now returns `{tickets, open_count}` instead of `{tickets}`.
> - **Required content moved** (#75) from Course management into the "Learning materials" tab. A
>   course can ask for every required document to be confirmed again in each certification cycle,
>   and a changed file asks for a new confirmation. Certificate validity can be set in days, months
>   or years; existing values in days stay as they are.
> - **Required documents from before 5.10** (#75). "Confirm I have read this" needs the link that
>   opens the document. Required rows added before 5.10 that only name a path and have no link
>   cannot be confirmed; in a course whose exam waits for the required content, learners stay
>   locked until an instructor ticks the file again under "Required" in Learning materials. Please
>   check such courses after the update.
> - **Rate limits** on the app's endpoints now take effect. Every limit was reviewed against real
>   use and raised where it would have slowed normal work; polling and heartbeat endpoints are no
>   longer limited. Administrators can adjust a single limit with Nextcloud's
>   `ratelimit_overwrite` setting in `config.php`
>   (`'learning.<controller>.<method>' => ['user' => ['limit' => …, 'period' => …]]`).

### Added
- **Rich feedback per question** (#66): an optional hint before answering (Training, Leitner and
  the Smart Queue; never in counting or practice exams, and without effect on points or
  scheduling), feedback per answer option with the misconception behind a distractor, a background
  fact and a key takeaway. Learners see them only with the answer response; after a wrong answer
  they see the feedback for their choice and for the right option. Pool JSON export and import
  carry the new fields without loss.
- **Audio per question with a player** (#66): a spoken intro before answering, a short dialog after
  it, with subtitles, speakers, highlighted keywords and the misconception crossed out. No autoplay;
  it can be stepped line by line without sound, and screen readers hear the line counter. The dialog
  is only served after an answer, through a short-lived link, and during a counting exam learners
  get no media.
- **Example course** `examples/app-tour` (#66): a short course about the app itself in English and
  German, with hints, feedback per option and audio for four questions.
- **Certificate logo library** and a logo choice per course (#78), see above.
- **Organisation name per course** on the certificate, with a switch to hide it beside the logo
  (#77). A change of the name is recorded in the compliance chain.
- **Notifications for technical tickets** to chosen administrators, and archive and delete in the
  admin inbox (#59).
- **Read confirmations per certification cycle and file version** (#75): "Confirm I have read this"
  counts for the current cycle and the current file; "Updated since you confirmed it" asks again
  after a change, a pure rename does not. Instructors can "Ask everyone to confirm again" per file;
  the request is recorded in the compliance chain.

### Changed
- **Learning materials** (#75): instructors tick required files in a "Required" column, with a
  header checkbox for all or none, and the switch "Exam only after all required content…" sits in
  the same tab. Learners get one tab: required content to confirm or watch first, optional files
  below. Making a file optional asks first and is recorded; ticking it again later keeps the
  earlier confirmations, as long as file and certification cycle still match.
- The privacy notice of the mandatory training folds to a short line with "Show details" once it
  has been seen (#75).
- **Certificate design** (#73): fields sit below their labels and use the width of the section, up
  to 640 px; hints look like the other course-rule hints.
- **Printing a certificate** (#80) fills an A4 landscape page, and the frame takes the instance's
  primary colour.
- **App icon** (#81) redrawn as plain paths, so the favicon, the touch icon and the Apps list show
  it again (checked on Nextcloud 33 and 35).
- README, screenshot gallery and the mandatory-training guide with pictures of each step (#74).

### Fixed
- **"File is too large"** for a stamp or signature is shown at the field, names the 1 MB limit up
  front and is announced again on a second try (#72). A tab's error at the top of the course page
  can be closed and keeps the focus on its tab; in Course rules it is also cleared on the next
  attempt.
- **Contrast** (#76): "Reset profile", the primary buttons on hover and focus, the extraction status
  in Learning materials and the active tool in the course Tools tab are readable in every theme.
- The course title shows no square block on hover (#79).
- An instructor in the student view no longer records read confirmations or video progress (#75).
- Required-content rows reached the browser as `{"id": N}` only, so the instructor list showed
  them without type or reference (#75).
- **Compliance chain:** adding or deleting a required document through the older course-videos
  endpoints (`POST /api/courses/{id}/videos`, `PUT`/`DELETE /api/course-videos/{id}`) wrote no
  `course.content.required_changed` event; it does now, and such a row stays on its document (#75).
- The exam-lock switch keeps the keyboard focus while it saves (#75).
- A required file that cannot be read at the moment is not confirmed without a version; the
  confirmation is refused, the learner is told why, and no compliance event is written (#75).
- "Confirm I have read this" is only offered together with the link that opens the document; without
  it the button is off and names whom to ask (#75).
- Renaming a file onto the name of a deleted one moves the right required-document row; the row of
  the deleted file no longer serves the other file, and duplicate rows from before 5.10 keep serving
  their file (#75).
- The organisation name, the free-text fields of the certificate design and logo names lose
  direction overrides and other invisible characters, on saving and on reading (#77).
- The proof text of the verification page refers to "Signed by" only when that line is shown (#77).
- An empty admin answer to a ticket is not sent, and a refused answer no longer replaces the ticket
  list (#59).
- During a running counting exam the Smart Queue and the remediation queue hold back explanation and
  PBQ solution of that pool, as the regular due queue already did (#66).
- Question counts use the plural forms of each language (#36); a pool without answers is grey in
  the Skill-Map, and the Skill-Map guide names the grey dots (#36).
- No "Explain via VirtuProf" after a wrong answer when AI is off (#70).
- View-only pools, pools without answers and the compliance report say what is true (#36).
- "Richtig" and "Falsch" are translated in French, Russian and Arabic (#66).

### Tests
- `app/openapi.json` is generated from the controllers and checked to be current; every frontend
  request and download is checked against it (#65).
- Property-based round trips and fuzzing for the pool import readers, JS and PHP coverage reports
  without a threshold, and a visual comparison of two Persona-Gate runs (#65).
- The Persona-Gate counts a 429 as a finding; rate limits are checked against Nextcloud's own
  middleware on PostgreSQL and MariaDB.
- A print test checks the A4 landscape certificate on every push; the pre-push hook needs Chromium
  and poppler for it (#80).

## [5.13.0] - 2026-11-16 — Course profile for mandatory training, coverage report, required content and accessibility

The larger parts left for later in 5.12.0 (#43, #46, #59, #35/#42), plus what the automated run of
alphalib-g's scenario (gamification, AI and Leitner off) found since (#36, #62–#64, #66–#70). Thanks
to @alphalib-g, whose reports this run replays.

> **Administrators, please read:**
> - **Course profile when a course is created** (#67). The create dialog offers "IT exam
>   preparation" (preselected, the defaults so far) and "Mandatory training with certificate":
>   Training, Exam and Certification on; Leitner, the simulator tools, Class register, Learning
>   partner, the game modes and "Add to LinkedIn" off. The server applies the profile, so API
>   callers get the same defaults; an unknown `profile` is refused with 400. It is a preselection
>   only, not stored, and every switch stays changeable. Existing courses are not changed.
> - **New course switch "Add to LinkedIn"** (#67) in the certification settings, on by default, so
>   existing courses keep the button.
> - **Exam results instead of Leitner in courses without Leitner** (#68). The Progress tab shows the
>   best counting exam per required pool and whether it passed, the hit rate for other pools, and
>   passed/not passed overall; a valid certificate in its renewal window reads "Certificate valid ·
>   renewal open". The at-risk list follows deadlines, expiry, open renewals and inactivity; a
>   learner who passed is never at risk. The pool's Statistics tab shows answer statistics instead
>   of empty boxes, counted only over learners of the viewer's own courses.
> - **Gamification and AI off also for instructors** (#70). With gamification off, the Competition
>   area and the leaderboard are gone for every role, instructors included (this changes the #36
>   rule of 5.12.0): the leaderboard API returns an empty list, league reads hand out no standings,
>   league writes and kudos are refused. With AI off there is no "Generate questions" button, no
>   voice or character settings and no empty consent question; revoking an existing consent stays
>   possible.
> - **Required content can lock the exam** (#35). Course administration → "Required content" holds
>   documents from the course's material folder and videos. The switch "Exam only after all
>   required content is completed" locks only the exam that counts for the certificate; Training,
>   Leitner and practice exams stay open. A document row is now always a material-folder document
>   and a YouTube/Vimeo row a provider id; the API refuses free paths and URLs with 400. Rows from
>   before 5.13.0 that name a URL are marked in the settings ("not in the material folder") and
>   should be replaced by the file from the material folder.
> - **Learner questions can be archived and deleted** (#59). Instructors of the course archive,
>   restore and delete questions in Communication → Questions from learners; deleting removes the
>   answer and every notification about it. Learners withdraw their own unanswered questions.
> - **Migrations**: one migration (`Version010800Date20261115120000`) adds `cert_layout` to the
>   courses, `layout_json` to the certificates and the table `learning_cert_assets` (stamp and
>   signature images, #43). A new daily background job (`CertAssetCleanupJob`) removes stamp and
>   signature images that no course and no certificate uses, one hour after the last change.

### Added
- **Certificate design per course** (#43): an introduction text with placeholders (`{student.name}`,
  `{course.title}`, `{course.elements}`, `{score}`, `{valid_until}`, `{issuer}` and more), switches
  for logo, score, minimum score, course elements and validity date, a stamp and a signature as
  PNG from Nextcloud Files (up to 1 MB and 3000 px) with signer name and position, and a preview.
  QR code and verification link always stay. Each certificate keeps the design it was issued with;
  certificates from 5.12.0 and earlier look as before. The signed credential and the verification
  page are unchanged. A file shared view-only (download disabled) cannot become a stamp or
  signature.
- **Coverage in the compliance report** (#42, #35): "Coverage: all enrolled learners" lists every
  enrolled learner, also those who never passed, with status (Current, Renewal open, Expired in
  grace period, Overdue, Never passed), last certificate, valid until, required pools passed and,
  where the course has required content, the confirmed items. Filter by status; "Export CSV"
  downloads the list shown, in the exporter's language.
- **Required content with read confirmation** (#35): instructors add material-folder documents and
  videos (own files or YouTube/Vimeo; a pasted address is reduced to the video id); learners open
  each document in the learning area and click "Confirm I have read this", videos count once
  watched.
- **"Pools in my courses"** (#69): a tab in the pool list with the pools of every course the user
  leads, also when a colleague owns them; opened by default when the user owns no pools.
- **Pool answer statistics** (#68): questions, learners with answers, attempts, hit rate and the
  five hardest questions, without naming anyone.
- **Archive, restore, delete and withdraw learner questions** (#59), and a count of unanswered
  questions on the Communication tab and on "Questions from learners".
- **Course profile** "Mandatory training with certificate" and the LinkedIn switch (#67), see
  above.

### Changed
- **Pool window for editors** (#46): whoever may edit a pool opens it on Manage, with Statistics
  next to it. A "Practise as learner" switch brings back Training, Leitner, Exam (and Arena with
  gamification on); it is remembered per Nextcloud account in this browser. Links into a learner
  mode turn it on. Learners, read-only shares and the student view are unchanged. With
  gamification off the Statistics tab hides XP, streak, missions and achievements.
- **Admin inbox** (#59) moved to the top of Course management, with an open count, translated
  statuses and a note that course questions are in the course.
- **No game parts with gamification off** (#36): no confetti after the counting exam, no daily
  goal, bonus XP, speed tile or kudos.
- **AI-only parts follow the AI switch** (#36, #70): ExplainBot is not offered with AI off, the
  instructor's onboarding step says why there is nothing to choose, the VirtuProf context panel
  names areas instead of internal keys.
- The instructor dashboard counts co-instructed courses (#36). Every back button in a pool opened
  from a course returns to the course; a view-only pool tells an instructor how to get the edit
  right (#69). The exam heading names the pool (#36).
- The learner's certificate button reads "Download (JSON)"; the operator settings say that the
  certificate names the Nextcloud (Theming → Name) as issuer; the exam guide of a certificate course
  no longer calls the exam a simulated test run (#35).
- Explanations keep their paragraphs in every view (#66).

### Fixed
- **Accessibility** (#64): tab bars follow the ARIA tab pattern with arrow keys, sortable column
  headers use `aria-sort` with a real button, course and pool cards have no nested buttons, the
  flagged form fields have names, and status, kicker and simulator text keeps 4.5:1 contrast in
  light and dark mode (also the remaining badges from #37 outside the compliance flow and the
  due-cards count on the Smart Queue button). Stamp and signature buttons name their image (#43).
  The automated run checks every screen with axe-core.
- **Duel and gameshow streams** were refused with 412 for every user and fell back to polling; they
  now send the request token (#63). The student view shows a note instead of a learner-record
  error in My Progress and Completion (#63).
- **LLM budget**: a database deadlock while reserving the budget is retried up to three times
  instead of failing the request (MariaDB/MySQL 1213, PostgreSQL 40P01/40001) (#62).
- A valid certificate in its renewal window no longer shows as "not passed" in the progress table
  and the at-risk list (#68).
- Pools nobody answered are no longer listed as a "weakest topic" (#36).
- Leaderboard medals go only to a figure sorted in descending order, not to the first row of any
  sort (#36).
- A stamp or signature taken over without saving stays visible and removable; a later swap can no
  longer remove the image a just-issued certificate refers to (#43).
- Translations: English left in French, Russian and Arabic in the new screens is translated, and a
  new i18n check fails on it; counts read right for 0 and 1; French names the subnet field
  "Sous-réseau" (#64, #68).

## [5.12.0] - 2026-11-15 — Mandatory training: certificates, exam scope and a cleaner UI without gamification

Reported by alphalib-g in GitHub #36–#61: an organisation running an annual mandatory training
with certificates, without gamification and without AI, walked the whole path from course to
certificate to audit evidence. Thanks to @alphalib-g for 26 detailed reports.

> **Administrators, please read:**
> - **Instructors are several Nextcloud groups and individual people** (#60). Administration →
>   Learning → "Instructors (groups and people)" replaces the single group field and picks from
>   the instance's own groups and accounts. The existing group stays in force and is preselected;
>   with nothing selected, `learning-instructors` applies; Nextcloud admins always count. A
>   deleted account leaves the list, so a new account reusing the user name (LDAP, SSO) does not
>   become an instructor. A client that still sends `instructor_group` replaces all instructor
>   groups with that one group (the people stay).
> - **Exam attempts count per course** (#47). The daily attempt limit and the cooldown count per
>   user, pool **and course** ("Exam attempts per 24h (per user, pool and course)"). A try in the
>   pool window or in another course sharing the pool no longer blocks the counting exam. A
>   running exam still locks the pool's other sessions.
> - **Exam scope per pool and course** (#47). Pool rules have "Exam in this course" (Questions per
>   exam, Time limit (minutes)), Course rules a default "Exam scope (default for all pools)". The
>   server enforces both and draws the questions at random on every attempt; a question count
>   without a time limit gets 90 s per drawn question. A configured question count may be below
>   the old minimum of 45. Leave everything empty and the exam behaves as before. A course exam
>   without a pass mark shows a percentage, not the 720/900 scale.
> - **Course tabs look different, in every course** (#46): the main tabs use the app's filled tab
>   look, and every tab bar is only as wide as its labels. This also applies with gamification on.
> - **Game modes follow gamification** (#36, #51, #53). With gamification off, League, Arena and
>   Adventure are hidden for everyone, instructors included, learners get no leaderboard (also not
>   from the API), and the pool window has no Arena. New courses created while gamification is
>   off start with Duel, Gameshow and League off; existing courses are not changed. Instructors
>   keep a leaderboard sorted by mastered cards.
> - **Course switches are enforced by the server** (#39). With Training, Leitner or the exam off
>   in Course rules, the server refuses that mode to a learner who reaches the pool only through
>   such courses. With Leitner off, the pool also leaves the Smart Queue, the due reminders and the
>   calendar feed. Instructors, pool owners and people the pool is shared with are not affected.
> - **New course switches: Class register and Learning partner** (#36, #40), both on by default.
>   Participants opens on My Progress and disappears for learners when nothing is left in it.
> - **Privacy information 1.3** (#38): the rights and data categories are translated, and the
>   withdrawal of consent and the complaint right are listed. Only the version badge changes;
>   nobody is asked to confirm again.
> - **CSV exports use the exporter's language** (#45, #48): the certificate report, at-risk and
>   class summary CSVs translate their column names, statuses and reasons and are UTF-8 with a
>   byte-order mark. Anything that parses them by column name needs adjusting. The pool CSV keeps
>   its column names.

### Added
- **Course elements on the certificate** (#43): new certificates list the course's required pools
  under "Course elements", signed into the credential as Open Badges alignments, on screen, in
  print, in the instructor copies and on the public verification page. Earlier certificates stay
  unchanged.
- **Certificate copies for instructors** (#42): the compliance report has View and Download (JSON)
  per certificate and "Download all as JSON (ZIP)" for the filtered list; every access is written
  to the audit log. The PDF is View → Print.
- **"Ask a question"** in the course's Communication area (#59): learners reach the course's
  instructors without VirtuProf. Instructors are notified of new questions, learners of answers
  and changed answers.
- **Exam scope** per pool rule with a course default (#47), see above.
- **Instructor picker** with groups and people (#60), see above.
- Instructors edit announcements in the feed; an edited announcement is marked "edited" (#40).
- **Completion & certificate** is a top-level tab for learners in courses with a certificate or a
  released summary, with the recent sessions and, where My Progress is gone, the accuracy per pool
  (#36).
- Course switches for the Class register and Learning partner (#36, #40); Learning partner has an
  empty state that leads to the learning profile.

### Changed
- **Gamification off means no game parts for learners** (#36): no XP, levels, streaks, badges or
  daily challenge in My Progress, Completion, Class register, Today, the onboarding, the VirtuProf
  help, the personal settings and the guides; the server no longer sends XP and level to learners.
  My Progress is hidden when gamification and Leitner are off and the Completion tab exists. Game
  modes sit in a collapsed "Game modes" area in Course rules. "Last active" and the at-risk
  warnings work with gamification off.
- **Leaderboard names** (#49): no more guessed first names. Instructors and the learner see the
  full display name; other learners see it only for a visible Class register profile in a course
  with the Class register on, otherwise initials. Greetings use the whole display name.
- **Exam tab** (#39): shows the pass mark and, per required pool, the best result and whether it
  is passed; no Smart Queue inside a course and no "Required" badge on the Exam tab.
- **Communication** (#40): Announcements holds only the form, published announcements live in the
  Feed; "Requests" is now "Questions from learners" and course questions reach the course's
  instructors, also from a pool opened from the course.
- **Pool window** (#46): Arena only with gamification on; the exam names questions and minutes and
  shows a percentage; "Simulators only" only for pools that hold simulations.
- **Settings pages** (#55–#58): Nextcloud's page margin, full-width inputs, switches next to their
  labels with accessible names; the "Virtual assistant" switch heads the VirtuProf section and
  hides its settings while off; the learning profile texts say who sees what; the new-skins hint
  shows only with the assistant on, leads to the character selection and can be closed.
- **Privacy information** (#38, #61): "Your rights" and the data categories in all six languages,
  the categories in one column with compact facts, collapsed in the personal settings, without the
  unexplained count badge.
- **"Show worst questions"** (#44) lists, per chapter or per pool, the five questions answered
  wrong most often from 2 answers on, and says why a row is empty.
- **Adventure** (#52): characters, fallback campaigns and the abort dialog are translated; outside
  German the tab says that the campaign stories are German-only.
- "Save certificate" and the certificate card are gone in courses without certification (#54).

### Fixed
- **"CSRF check failed"** on the certificate download, the compliance report and at-risk CSVs, the
  class register vCard, "Download my data" and the pool CSV/JSON export (#41, #45). The report CSV
  follows the applied filter, like the table and the ZIP.
- **Certificate print** puts the whole certificate on one A4 page, also with Ctrl+P and in dark
  mode; the print style no longer blanks other prints (#41).
- **Contrast**: status badges in the compliance flow, the learner progress, the question list and
  learner questions reach WCAG AA in light and dark mode; the Instructor pill in the class register
  is readable in dark mode (#37, #40).
- Old "new pool" feed entries show in the reader's language (#48).
- "Make visible in course" is offered only to enrolled learners and sets the state it names (#50).
- An empty Arena tab no longer shows for admins and instructors (#51, #53).
- The Skill Map no longer lets its circles fall out of view (#36).
- Instructors who are not administrators no longer land on the admin settings; "Back to courses"
  leaves the course's address; celebrations no longer start a Web Worker that the CSP forbids (#36).
- Right-to-left layouts: dashboard bars, feed times, import rows and the tab arrow keys follow the
  reading direction (#37, #38, #46).
- Translations in the class register, communication, progress, summary, leaderboard, exam scope
  and CSV texts in French, Russian, Arabic and Ukrainian (#40, #44, #47, #48, #50).
- Screen readers no longer read the category triangle aloud, and the pool, import and generator
  tab lists have a name (#46, #61).
- A deleted announcement leaves the feed; an upgrade removes entries left by earlier deletions
  (repair step) (#40).

## [5.11.0] - 2026-11-14 — Renewal window and audit follow-up

### Changed
- **Renewal opens with the first reminder** (GitHub #35). The reminders 30 and 7 days before
  expiry invited an exam that did not count: in 5.10.0 a recertification only counted exams of
  the new period, and that period opened only after the expiry plus the grace days. Now, from the
  first reminder on (the largest of `recert_reminder_thresholds`, default 30 days before expiry)
  and until the daily job closes the period after the grace days, passing the exam(s) renews the
  current certificate. Only exams taken in that window count, never the one that earned the
  current certificate.
- **Renewing early costs no validity.** The new certificate's validity continues from the old
  expiry (when that is still ahead), not from the day of the renewal exam; after the expiry it
  starts on the renewal day. The old certificate is superseded, not withdrawn: it stays valid
  until its own expiry and gets no further reminders. The new `cert.issued` audit event names the
  certificate it renews (`renews`).
- The reminder notification and the completion tab now say that an exam renews the certificate,
  and the tab shows the day renewal opens.
- The exam result for an expired certificate no longer promises that a retake counts after the
  grace days: renewal now covers that time, so the note only remains for a certificate whose
  period was closed without a new one open, and asks the learner to contact the instructor.
- The course certificate report filtered by expiry no longer lists a certificate that was
  already renewed or replaced; the unfiltered history still lists every certificate.
- The pool rules dialog says that only **Required pools** in the course's certification
  settings decide about the certificate; "Show this pool as required" and "Exam relevant" do not.
- **Requires PHP 8.2** (`info.xml`), as Nextcloud 33 already does. Static analysis now checks
  PHP 8.2–8.5.
- `occ learning:import-vault` no longer skips `Eigene-Notizen/`, `Bilder/` and `tools/` (only
  `.obsidian/` and `.venv/`). Whatever is imported is reachable for every course member through
  the AI tutor; to keep the old behaviour pass
  `--exclude='**/Eigene-Notizen/**,**/Bilder/**,**/tools/**'`. `occ learning:import-pool-json`
  exits 1 when no pool was imported or none is importable, also with `--dry-run`.
- `occ learning:archive-course` and `occ learning:merge-course` no longer need a user called
  `admin`; occ acts as the server administrator and records `occ` as the snapshot's creator. A
  merge archives its source course inside the merge transaction, so a failed merge leaves it
  active. `occ learning:import-users` reports a failing row and goes on with the next one, and
  sets the e-mail column.
- Course figures (dashboard, chapter heatmap, weak questions, CSV) count only the course's own
  students: no learners of other courses that share a pool, no instructors. The course CSV's
  `total_mastered` now counts the course's pools only.
- Streak days, the calendar feed and the daily figures use UTC days whatever the database's time
  zone; the calendar feed dates cards by their next review.
- CSV exports and the user import follow RFC 4180 (no backslash escape) and guard every field
  against spreadsheet formulas.
- Gameshow: the next question is hidden and refused (`400 Question has not started yet`) during
  the reveal, so no player gets a head start; creating a game lists and accepts only the live
  modes (the retired board-game modes answer 400). Duel speed uses the server's receipt time.
- Background jobs are declared in `info.xml` instead of being checked on every request; the
  retired notification job is removed by a repair step. The footer legal links are written when
  the operator details are saved, not on every request.
- German at-risk labels and some game commentary are worded without plural forms; feed labels,
  relative times, at-risk reasons, legal pages, onboarding, dock labels, avatar names and game
  texts are translated into all six languages.

### Fixed
- **Exams:** an opened but untouched ranking PBQ is no longer graded; a second tab stays
  read-only until the result and cannot end the exam; the countdown follows server time; an
  expired timed exam no longer locks its pool for training, cheat sheets or story skill checks;
  aborting a counting exam keeps the attempt; a refused start keeps training open.
- **Certificates:** the course report marks expired certificates; the pass date survives
  retention.
- **PBQs and simulators** grade what the learner sees; the question form creates and edits PBQs
  as PBQs; the Smart Queue shows PBQ cards and the maintenance queue, with the remediation limit.
- **Leitner:** retry after a failed AI explanation; the level-up shows on the result screen; the
  translated model answer of an open question stays hidden in the queues.
- **Daily challenge:** one answerable question the learner can access, pinned for the day.
- **Adventure:** no silent fallbacks, real progress badges, verdicts from the server; every
  campaign loads under one ID, the featured campaigns load as graphs again, and the linear
  "Der große Ausfall" has its own title. Ended co-op sessions no longer earn the simulator badge.
- **VirtuProf:** chat answers learning questions instead of filing tickets for every question
  about errors; ticket confirmations are visible and translated; the summary chip works in every
  language; course tickets go only to courses the author can see.
- **Materials and knowledge:** sources with `/` in the name can be deleted; dead chunking runs
  are retried; failed uploads are rejected; replaced images are cleaned up; one save per click;
  the pool search finds the right page; video seek ends where playback was; non-Latin pool names
  get distinct note files.
- **Course administration:** failed chapter, sprint, Talk and schedule saves are reported; the
  Talk token and course description can be cleared; the schedule save is atomic; course deletion
  removes the course's rows in one transaction; archives and learners' summaries are told apart.
- **Settings and UI:** a failed settings load shows a retry button and never saves defaults;
  avatar glow, Talk link, timers and delayed tones work again.
- Reminders survive cron drift; the weekly note job continues after the last batch instead of
  restarting with the same 200 users.
- Release tarball (`make release`) ships `l10n/` and `data/`.

### Security & privacy
- Deleting an account removes the remaining personal rows (kudos, video progress, pool shares,
  oversight rows) and pseudonymises assignments; inherited rights end with it.
- Hidden notes, private profiles and the search follow their owners' settings.
- Only the course owner registers Nextcloud-files videos, and only video files are streamed.
- Unreadable pools answer 404.

### Removed
- Unused components, mapper and service methods, the unused analytics stack, the retired
  notification job, the per-user UI language setting (the Nextcloud language applies) and dead
  one-off scripts.

## [5.10.0] - 2026-11-13 — Certification, enrollment and course materials

Reported by alphalib-g in GitHub #35: a small organisation that certifies its people every year
found that learners passed and never got a certificate, that learners enrolled by typed user
name could not see the course, and that learners could not open the course materials.

> **Administrators, please read: certification follows a new rule.**
> - **The certificate is issued right after a counting exam.** Before, it was only issued when
>   the learner opened the completion tab, and that tab was hidden unless the course summary
>   was released.
> - **Every required pool needs its own passed exam.** With required pools, each of them needs
>   an exam started in this course's exam mode at or above the course's **Minimum score (%)**;
>   the best attempt per pool counts. Without required pools, the best exam of the course
>   decides. **Leitner mastery no longer counts** towards the certificate.
> - **Exams taken before the update count under the new rule**, including the former
>   45-question "Practice exam" card, which always counted as an exam. A learner who already
>   passed but lacked Leitner mastery receives the certificate the next time they open the
>   course's completion tab.
> - **Practice exams and the new pool practice runs never count.**
> - **Instructors of a course get no certificate in it** (owner and co-instructors), also not
>   through the student view.
> - **A recertification counts only the exams of the new period.** The period opens once the
>   certificate has expired and the grace days (default 14) have passed. Before, last year's
>   exams renewed the certificate without a new exam.
> - **Every PDF and Markdown file directly in a linked material folder can now be opened by all
>   course members.** Link a folder that holds only course material; the home folder is refused.
> - **Exam slots are removed** (Administration → Exam Slot). The setting said learners could
>   only take the exam during a slot, but nothing on the learner side ever checked it.
> - **A repair step corrects member ids.** Course members and pool shares stored with the wrong
>   letter case (for example "Alice" for the account "alice") are rewritten to the real user id.
>   A row that would then duplicate an existing one, or that names the course or pool owner, is
>   deleted instead. Rows of deleted accounts are left alone.

### Certification
- **Issued right after the exam.** The exam result screen judges a counting exam by the course
  pass mark and says "Certificate issued" with a button to open it, "Pool passed — still
  required: …", that the pool is not required for the certificate, or the pass mark and the
  retake rules. If the certificate check fails, the result is still saved and the screen points
  to the completion tab.
- **Pass rule per required pool** (see the note above). Only required pools that are still
  attached to the course count; if none is left, any counting exam of the course decides.
- **The completion tab ("Completion & certificate") is always shown in a certifying course.**
  The course summary switch now only releases the statistics. The tab shows the pass and
  certificate state (issued, expired, revoked or issuance failed), the required pools with the
  best score, the pass mark, the validity, which exams count, and the retake rules, and offers
  a retry instead of a blank tab when loading fails.
- **A failed issuance is reported, not shown as success.** Without a usable signing key the
  learner reads "contact your administrator". Under **Participants → Completion &
  certificate**, instructors see who passed without receiving a certificate and whether
  certificates can be signed at all.
- **Recertification counts only exams of its own period** (see the note above). The same
  applied after revoking a certificate: exams from before the revocation reissued it at once.
- **Instructors are never certified in their own course.** The rule is still checked and shown,
  but nothing is issued or written to the audit trail; the completion tab and the result screen
  say why.
- **An expired certificate is named on the result screen,** with the date and the note that a
  retake counts once the renewal period has opened after the grace period.
- **The certificate settings warn when the course's Exam mode is off,** because then nobody can
  be certified.
- The certificate notification opens the course's completion page.

### Enrollment
- **Enrol people and groups by search.** Under **Participants**, search for people or groups
  (Nextcloud's sharing rules apply, at most 25 results), choose the role and add several at
  once. Choosing a group enrols everyone who is in it right now; people who join the group later
  are not added. The result names who was added, who was already in the course, who was not
  found and which group was not available. Existing members keep their role, and a different
  role picked for them is reported as not changed. One step enrols at most 200 people, 20 groups
  and 1,000 accounts in total.
- **Members are stored under their real user id.** Typing "Alice" for the account "alice"
  stored "Alice", and on PostgreSQL that learner never saw the course. Pool shares had the same
  problem. Existing rows are corrected by the repair step (see the note above).
- **Clear messages instead of "Failed to add member":** unknown account, already a member, not
  an instructor of this course.
- **Group privacy:** when sharing is limited to own groups or user enumeration is restricted, a
  non-administrator can only enrol groups they belong to, and a typed account outside their
  groups looks like a missing one.
- **Enrolled people get a notification** that links to the course (not when you enrol
  yourself).
- **The course form's group field works.** "Enrol all current members of this group" enrols the
  group's members when the group is set or changed. The group is checked before saving (it must
  exist, be allowed for you and have at most 1,000 members); otherwise the course is not saved.
  Saving the course again enrols nobody, so people removed by hand stay removed. Before, the
  field did nothing.

### Exams
- **Exam cards follow the pool and the course.** The exam has up to 90 questions from the pool
  (all of them if it has fewer), 1.5 minutes per question and at most 120 minutes; it is
  disabled on an empty pool. Before, every course offered fixed certification-style cards (90 questions,
  90 minutes, 720 of 900) and a 45-question "Practice exam" that in fact counted.
- **The 720/900 scale is only used in courses without certification.** In a certifying
  course the result is a percentage against the course's **Minimum score (%)**, the same rule as
  the certificate.
- **New "Practice run" card per pool,** shown only when the course offers practice exams. It
  uses the course's practice settings (questions, time limit, pass mark, attempt limit,
  cooldown), ends with a review with explanations and never counts towards a certificate.
- **An exam started from a course is composed by the server:** at least 45 questions (or all
  eligible ones if the pool has fewer), without a question-type filter. Before, a shortened
  request could turn a single correct answer into a pass.
- The exam setup names the pass mark when the exam counts; texts no longer promise a
  simulation of a real certification exam in every course.
- **Exam slots are removed** (see the note above). The exam date only drives the learners'
  countdown and reminders, and its help text now says so.

### Course administration
- **Learners see the course schedule** as a timeline on their dashboard. Before, they got
  "no schedule" because the schedule was readable by instructors only. The timeline matches
  entries to pools by the pool's chapter key or name and shows a load error with a retry.
- **Schedule editor:** a chapter ID column with suggestions from the pools' chapter keys; a
  repeated ID is named before saving, and a refused save shows the server's reason.
- **Every learning mode switch says what it does.** The Leitner sprint setting only shows while
  Leitner is on, the adventure campaigns only while Adventure is on. A note explains that
  gamification is a server-wide setting.
- **New switch "Show simulator tools in this course"** (on by default, so existing courses keep
  their tools).
- Saving the tools, the sprint setting or the Talk room no longer stores a mode switch that was
  changed elsewhere without its own save.
- **The student view shows the course the way learners see it,** without the instructor tabs.
  An instructor enrolled as a learner in a colleague's course no longer gets the Pools, Topics
  and Knowledge tabs there.
- Help texts for maintenance mode, topics and chapter keys describe what the app actually does.

### Materials
- **Learners can open the material files:** file names are links. Only files directly in the
  course's current material folder are served, and files of a view-only share are not.
- **The extracted text is no longer sent to learners.** The document list used to hand every
  course member the full extracted text of each PDF and the extraction errors; status, errors
  and paths now go only to the course's instructors.
- **The owner picks the material folder** with a Nextcloud folder picker; the page says that
  course members can open every PDF and Markdown file in it, and the home folder is refused.
  Re-picking a folder that was typed in no longer registers its files twice.
- **Extraction is explained:** with AI off, extraction status and buttons, the Knowledge tab and
  the learners' Swarm tab are hidden; with AI on, the page says that extraction only feeds
  VirtuProf. Without `pdftotext` the page and the admin settings say so, and "Extract all" leaves
  PDFs alone instead of failing them.
- Learners get their own empty state, and "Learning materials" comes first in the learning
  space when a folder is set.

### Fixes
- **Database errors when starting a training or exam** were sent to the browser with the raw
  driver message (table and column names, SQL); they are now logged and answered with a fixed
  text.
- **A running exam resumes only in the course it was started in.** Before, an exam started
  outside a course or in another course sharing the pool was resumed here and counted for the
  wrong course or none. Now the learner is told to finish it where it was started.
- **Practice attempts are no exam scores:** they no longer appear as a pool's exam score in the
  learning profile and earn no exam badges (quick thinker, exam ready).
- **A schedule that failed to load can no longer be overwritten** from an empty editor.
- **Course materials that failed to load** show an error with a retry instead of "no learning
  materials", and no folder, scan or extract controls.
- **The dashboard exam countdown** skipped every exam date saved with a time.
- **Translations:** the exam-mode hint was English in French, Russian and Arabic; French showed
  "Group" instead of "Groupe".

## [5.9.0] - 2026-11-13 — Audit fixes: security, exams, team leads, videos

> **Administrators, please act after the update: enter your operator details.** The imprint
> and privacy pages no longer name a fixed operator. Enter name, postal address and contact
> email under **Administration settings → Learning → Operator details (imprint and privacy
> notice)**. Until you do, both pages show a neutral note instead of an operator, and Learning
> no longer sets the Nextcloud imprint and privacy links (Theming). Links that already point to
> Learning's pages are kept and lead to that note until the details are entered.

Fixes from a full code audit of the app.

### Security
- **Learners no longer receive the answer key with the questions.** Correct-answer flags,
  explanations and interactive (PBQ) solutions in question lists, search results and
  translations now go only to the pool's owner, users it was shared with as **Can edit**, and
  the course's instructors. Learners and read-only shares no longer get them. Practice modes
  (training, spaced repetition, bot games) still show the correct answer after each answer, as
  before.
- **Exams no longer leak solutions through side paths.** During a graded exam the question
  APIs withhold the solution of every PBQ type, including the grading data of command-line and
  multi-panel PBQs, and the cheat sheet leaves out pools with an open graded exam.
- **Adventure skill checks only use questions the player may see.** They draw only from
  published pools the player has access to, accept only the questions they offered, and
  neither draw from nor reveal answers for a pool with a running graded exam.
- **Duel and Gameshow accept only answers to the current question**, and the Gameshow sprint
  time bonus is measured on the server clock and capped at 500 points.
- **Course archiving** and reading archive snapshots are limited to the course's instructors
  and Nextcloud administrators.
- **CSV exports** of at-risk learners and the class summary neutralise cell contents that a
  spreadsheet program would run as a formula.

### Changed
- **Operator details are an admin setting** (see the note above). The imprint and privacy
  pages use only what the administrator entered.
- **Bot mode in Duel and Gameshow grades your answer on the server**, because the browser no
  longer knows the correct answer.
- **Exams:** answers that arrive with the automatic submission up to 30 seconds after the time
  limit are still accepted, and the exam submits itself 5 seconds before the end. Before, all
  answers of a timed-out exam could be lost (0 %).
- **Gameshow:** when the 15 seconds run out, a missing answer counts as wrong and the game moves
  on for everyone. Before, Sprint and Elimination could stop on a question nobody answered.
- **Required Vimeo and YouTube videos report their progress.** After the learner's consent the
  page loads the provider's player script, which tells Learning which parts were watched, so
  such a video can be completed and unlocks the course quiz. Before, it could never be
  completed. Nothing is loaded from the provider before consent; the privacy page lists the
  new category.
- **The nightly XP consistency check never lowers XP or the level.** It used to reset XP from
  single training questions, streak bonuses, Leitner reviews, missions, goals and Gameshows
  overnight. XP already lost this way cannot be restored.

### Fixed
- **Team lead dashboard:** members with a valid certificate (without expiry or expiring in
  more than 30 days) are no longer listed as missing; expired certificates show as expired,
  with a reminder button; the newest certificate counts. Due and expiry dates show as dates.
- **Exam mode:** Enter on a focused button or navigation dot activates it instead of skipping
  the question, and keeps its hotkey meaning after a mouse click; the next PBQ in an exam starts
  with its own empty answer; pool editors keep the solutions and their explanation translations
  during their own exam.
- **Required videos from Nextcloud Files** send only the newly watched seconds, so they can
  reach completion.
- **Unified search** works on PostgreSQL.
- **Course material search (RAG)** keeps Cyrillic, Arabic and accented keywords and keeps the
  text directly under a Markdown heading; a sub-heading directly under a heading names the
  chunk.
- **Imports:** `pool_name` is read as the pool's name; question type `multiple_choice` becomes
  single or multiple choice by the number of correct answers; the occ dry run counts only what
  the import would store.
- **Adventure mode:** skill-check questions work on MySQL/MariaDB; a new skill check starts
  with an empty answer batch; bot-correction scenes no longer list the correct option first.
- **Games and leagues:** a duel forfeit goes to the player who stayed; co-op players who were
  ready first leave the lobby when the game starts; ranking PBQs are scored in the
  spaced-repetition queue.
- **Leitner:** switching the language during a review keeps the queue and the current card.
- **Course feed:** "Load more" loads the next entries.
- **Exam reminders** find exam dates saved with a time.
- **Maintenance mode** can be switched by co-instructors.
- **Material scan** detects duplicates per course instead of across all courses.
- **PBQ builder:** applying an existing PBQ keeps the fields the builder does not edit.
- **Navigation:** a pool opened from a course keeps its course context; the app works when
  Nextcloud runs in a subdirectory or with `index.php` in its URLs.
- **Calm display:** the switch shows ON when animations are off, and the setting applies after
  every page load.
- **Learning profile:** the history trend reads sessions newest first.
- **Onboarding:** "Skip" on the Jumpstart screen declines the selected starter pool.
- **VirtuProf:** auto-read and chat scrolling react to new messages.
- **AI errors** of the note generator and the weekly plan are reported by cause (not
  configured, rate limit, temporarily unavailable) instead of a generic server error.
- **Admin settings:** an exam cooldown of 0 minutes is shown and saved as 0.
- **Tools:** the subnet trainer accepts IPv6 answers in any valid notation; the VLAN frame
  preview puts the 802.1Q tag after the source MAC.

## [5.8.0] - 2026-11-12 — Question import and pool import for self-hosters

Reported on GitHub #34 by a self-hosting administrator who could not find where questions are
added and whose JSON file did not import.

### Fixed
- **Pasted JSON was read as CSV.** Pasted text that is valid JSON now switches the import dialog
  to JSON by itself; broken JSON stays on the CSV tab with a note that quotes the JSON error.
  Uploaded files are read by their extension (`.json`/`.csv`) first, so a `.csv` starting with
  `[Network] …` no longer goes to the JSON reader.
- **Many common JSON shapes were refused or crashed the import.** The import now also reads
  answers as plain strings (`options`, `choices`) with the correct one named on the question
  (`answer`, `correct`, `correct_index` counting from 0, `correct_number` counting from 1, a letter
  or the answer text), the documented pool file with one pool, and numbers where text was
  expected. A marker that names no answer skips the question with the reason in the import report.
- **The pool format lost its metadata in the interface.** The pool's chapter fields,
  `exam_key_prefix` and the `_meta` defaults now apply to the questions in the order
  question > pool > `_meta`, the same rule as `occ learning:import-pool-json`.
- **CSV with line breaks inside quoted fields** (as spreadsheet programs write it) was torn apart.
  Quoted fields may now contain line breaks, the separator and `""`.
- **An export did not come back complete.** The JSON export now carries difficulty, chapter,
  handbook and exam key, and the subtype and configuration of interactive questions (PBQ), so it
  re-imports without losses through the interface or occ; `ranking` PBQs can now be imported. An
  exported `multi` question with one correct answer stays multiple choice. The CSV export (also the
  course statistics export) is plain RFC 4180 now, the format the import reads, so a backslash
  before a quote no longer breaks the re-import.
- **An empty pool was a dead end.** It now opens in **Manage** for everyone who may edit it, and
  Training offers **Add questions**.
- **Wrong answers could be marked correct.** A correct answer after the eighth was cut off before
  it was looked up, so the first answer was marked instead; a correct-answer list naming the same
  answer twice (such as `[1, 0, 1, 0]` or `["B", 1]`) was silently merged. Such questions are now
  skipped with the reason, as are questions with more than 50 answers and correct-answer lists
  longer than the question's answers.
- **An unknown question type failed the whole pool.** In `occ learning:import-pool-json` and the
  pool import, the dry run counted a type such as `multiple_choice_extended` as importable, then
  the real import refused the entire pool, valid questions included. Only `single`, `multi`,
  `open` and `pbq` are accepted now (any letter case; `true_false` reads as `single`, the
  historical `multiple` as `multi`). Any other type skips that one question with the reason, in
  the dry run, the import and the question import of the interface. Creating or editing a
  question refuses an unknown type; a question that already carries one can still be saved
  unchanged.
- **Out-of-range values.** A `difficulty` longer than 20 characters failed the whole import with a
  server error; it is now cut to 20 characters. A `chapter_order` outside 1–9999 is dropped, in
  the interface and in occ alike. Answer texts over 2,000 characters are still cut, but the import
  report now warns. A CSV header row no longer counts towards the 500-question limit.
- **`_meta.default_question_type: "pbq"`** no longer turns a question with several correct answers
  into an interactive question. Interactive questions accept `text`, `question` and `frage` as the
  question text, not only `question_text`.
- Import errors from the server are shown in the reader's language.

### Changed
- **The Manage tab follows the pool's edit rights.** The pool's owner and users it was shared with
  as **Can edit** see it, also without the instructor role. Creating a pool still needs the
  instructor role.
- **The student view is visible.** While it is on, a banner on every page says so and offers
  **Leave student view**; a role that could not be loaded is reported instead of silently showing
  the learner view.
- **The import shows a preview**, for JSON and CSV, of how many questions can be imported, and why
  the others cannot, before anything is saved.
- **`occ learning:import-pool-json` reads an export directly**: a plain question list, or
  `{"name", "description", "_meta", "questions"}`, becomes one new pool, named by the new option
  `--pool-name`, else by the file's `name`, else by the file name. The command now also imports
  PBQs, and a question's own chapter wins over the pool's.
- Manual and import guide describe who sees **Manage**, all accepted import formats and the round
  trip export → import.

### Added
- **Import pools in the Pools tab.** Instructors can import a JSON file with one or more pools
  (the format of `occ learning:import-pool-json`, also a plain question list or an export, which
  becomes one pool named after the file) in one step, each pool owned by them. A preview from a
  server-side dry run lists every pool with how many questions can be imported and why the others
  cannot, before anything is saved. Each pool is saved on its own: a refused question is skipped,
  a pool that cannot be saved is rolled back completely, and the other pools stay. Up to 50 pools
  and 5,000 questions per file, with the same file-size setting and rate limit as the question
  import. New endpoint `POST /api/pools/import` (instructors only, `dry_run` for the check run).
- `occ learning:import-pool-json` and the new import share one implementation, so a file gives
  the same pools either way. The occ dry run now checks every question and lists the ones that
  would be skipped, and a pool that cannot be saved is rolled back as a whole, with the technical
  reason written to the Nextcloud log instead of the output.

## [5.7.1] - 2026-11-06 — Neutral texts, SQLite, tooling

### Fixed
- **"DevCloud" no longer appears in the interface.** The name of the author's own server was hard-coded
  in the onboarding ("Welcome to DevCloud!"), the imprint and privacy pages, the personal settings and
  the VirtuProf privacy hint, in all six languages. The texts are neutral now ("this server", "the
  learning platform"); the PWA guide no longer names a fixed server address.
- **The streak and user state failed on SQLite** (`/api/v1/user/state` answered 500): the query used
  MySQL's `FROM_UNIXTIME`. SQLite now uses its own date function. PostgreSQL and MariaDB were not
  affected.
- **Audit checkpoint anchoring had a default host.** Without a configured Forgejo URL it fell back to
  the author's server. It now skips the anchor instead. Anchoring stays off by default.

### Changed
- Notifications (toasts) come from @nextcloud/dialogs 8: accessible, and shown at the bottom start of
  the page.
- Development tooling: PHPStan 2, PHPUnit 13 (tests only; the app still runs on PHP 8.1+).

## [5.7.0] - 2026-11-04 — AI consent that names its recipient

The AI features (VirtuProf, weekly study note, learning plan, course narrative, story narrator,
pool generator) work as before, with Gemini or a local Ollama server. What changed is how
consent works and how a request leaves the server. No new AI providers yet; they follow later.

### Changed
- **Consent names the recipient.** A learner's consent now covers the current consent text and
  the AI recipient the admin has configured (Gemini or a named Ollama server). If the admin
  switches the recipient or the consent text changes, each learner is asked once more before
  anything is sent; the dialog says what changed. After the upgrade every learner who used AI
  sees the dialog once, headed "revised".
- **One way out.** Every AI request goes through a single gateway. Right before sending it
  checks again that AI is switched on, that the learner's consent still holds for this exact
  recipient and that the limits allow it. Consent revoked or recipient changed in the meantime:
  nothing is sent, also not by the weekly job that may already be running.
- **Real revocation.** Learners can withdraw consent in their settings. It takes effect at once.
- **Limits per learner** (10 requests a minute, 100 a day, 3 at the same time) and a daily total
  for the server, counted in the database so parallel requests cannot slip past them.

### Added
- **Accessible consent dialog** in all six languages, with keyboard focus kept inside the
  dialog and right-to-left layout for Arabic. It is the only place where consent is written.
- **Connection test for admins**: sends one fixed test message to Gemini or Ollama, nothing
  from any learner.
- **Data export** lists the AI consent and the stored chat summaries. The public privacy page
  names the configured recipient.

### Security and privacy
- The Gemini key is stored encrypted; the upgrade moves an existing plain-text key over.
- Requests go only to the configured address: no redirects, no automatic retries, the address
  is resolved once and pinned. Link-local addresses (such as the cloud metadata address
  169.254.169.254) are refused for every provider, also for an Ollama server in the local network.
- Frontend dependencies updated for known vulnerabilities (Vue, axios, DOMPurify via
  @nextcloud/vue, PostCSS, nanoid, form-data, among others).
- Prompts, answers, keys and provider error texts no longer reach `nextcloud.log` or the audit
  table. The upgrade removes such content from older audit rows.
- Contributions of other learners are only put into a prompt when the recipient is a local
  server.
- Account deletion also removes the learner's AI limit counters.

### Upgrade
- AI tasks left over from 5.5 are cleaned up; old task IDs report as expired. The upgrade stops
  with an error instead of continuing half done, and resumes after a crash.

## [5.6.1] - 2026-11-04 — Pool export round trip, search wildcards

### Fixed
- **An exported pool lost its multiple-choice and open questions when imported again.**
  `occ learning:export-pool` writes the question type as `type`, but
  `occ learning:import-pool-json` only read `question_type`. Every question without that key was
  treated as single choice, so multiple-choice questions (more than one correct answer) and
  open questions (one model answer) were rejected and skipped with a warning. The command now
  reads `question_type`, `type` and `typ`, like the pool import in the interface. Without any
  type, several correct answers make the question multiple choice, as the import documentation
  always said.
- **`%` and `_` in a search word for course material matched too much.** The keyword search
  behind the AI assistant's course material passed them to the database as wildcards, so a
  search for `50%` also found `500`. They are now matched as plain characters, like in every
  other search of the app.

## [5.6.0] - 2026-10-09 — Scenario / info text before a question

### Added
- **Scenario / info text before a question** (Codeberg #10). Every question has a new optional
  field "Scenario / info" for the case, situation or background a learner should read before
  answering. It is shown above the question in training, exam and exam review, Leitner, the
  smart queue, the daily challenge, duel, gameshow and adventure skill checks, and in the
  question list of the pool. It is plain text with
  line breaks kept, up to 10 000 characters, and it can be translated together with the
  question. Because questions are shuffled in every mode, the scenario belongs to the question
  it introduces: for a case with several questions, give each of them the same scenario.
- JSON import reads the scenario from `scenario` (also `szenario`, `context` or `info`), JSON
  export writes it, and `occ learning:import-pool-json` accepts `scenario` per question. A
  scenario longer than 10 000 characters is never cut off: the import skips that question and
  names it in the error list. CSV import and export keep their fixed columns.

### Fixed
- **An existing question with two answers could not be saved.** The edit form adds empty
  answer slots up to four, and all of them were mandatory, so the browser refused to save
  until they were filled or removed. Only the first two answers are mandatory now; empty slots
  are dropped on save as before.

## [5.5.3] - 2026-09-25 — Fresh installs work again

### Fixed
- **Passing a course and issuing certificates failed on fresh installs.** Every compliance
  event is chained to the one before it, and the chain starts from a first entry that the
  database update was supposed to create. Nextcloud skips that part of an update when an app is
  installed for the first time, so on every fresh install since 5.2 the chain had no start:
  "course passed", issuing or revoking a certificate and completing a mandatory training ended
  with a server error. The first entry is now created on install and on update. Where the chain
  already holds entries but its start record is missing, nothing is created automatically,
  because a new start would hide the gap; the admin log says so instead.
- **Question translations did not work on fresh installs.** The translation tables were renamed
  in 3.5, but the rename also ran only on updates, so fresh installs kept the old names and every
  translated question failed to load. The tables are now created where they are missing.

Instances that were updated from an older version, rather than installed fresh, were not
affected.

## [5.5.2] - 2026-09-25 — AI features only with current consent

### Security
- **The weekly study note was sent to the AI provider without consent.** A background job runs
  once a week for everyone who studied in the last 60 days. It sent their weakest topic and the
  questions they got wrong to the configured AI provider to write a summary note, and it never
  checked whether the learner had agreed to AI processing. It now skips anyone without valid
  consent before reading their learning data, and the note generator refuses on its own so no
  other path can bypass it. This only affected instances with AI enabled.
- **Outdated consent counted as consent.** The server accepted any stored consent version; only
  the VirtuProf chat window compared it with the current consent text. The server now requires
  the current version on every AI path, and the VirtuProf chat and the course summary narrative
  no longer use their own weaker check. The course summary narrative is also rate limited now.
- **A failed consent save was treated as consent.** If saving the consent failed, VirtuProf
  closed the dialog and sent the waiting message anyway, although the server had no consent on
  record. The dialog now stays open with an error message and nothing is sent until the save
  succeeds.
- **Follow-up requests are checked too.** Chat-memory compression and the pool generator send
  further requests after the first one; each now checks consent right before sending. If the
  server reports missing consent, VirtuProf asks again instead of showing a generic error.

A larger rework of AI consent follows in 5.7.0 (planned for 5.6.0 at the time): consent will name the actual AI provider,
the consent text will describe exactly what is sent, and everyone will be asked once to confirm
the corrected text.

### Fixed
- **The app icon stood out in the app menu.** Learning used a coloured icon where Nextcloud
  expects the same monochrome glyph as every other app. The coloured logo is still used on
  certificates when the instance has no logo of its own.

## [5.5.1] - 2026-09-24 — Tool selections that apply, practice exams from required pools

### Fixed
- **Tool selections were saved but never applied.** Reported again on
  [#7](https://codeberg.org/andremadstop/learning-nc/issues/7) after 5.4.6: "regardless of the
  selection, all tools remain visible". 5.4.6 fixed the settings form, but nothing read the
  setting where tools actually appear. The course's learning space ignored the admin's global
  selection entirely, and an empty course selection ("every tool off") was read as "no
  selection" and showed all eight. Both levels now apply: the admin's selection, narrowed by the
  course's. With nothing left, the *Tools* tab disappears, and the dashboard drops its tools link
  when the admin has switched every tool off. After saving in the course administration the
  learning space updates without a reload. The unit tests for the learning space had carried
  their own copy of the old logic instead of calling the component, which is why they stayed
  green; they now test the component, and a rendering test counts the tools a learner sees.
  Verified in a browser on Nextcloud 33.0.9 with MariaDB 10.11, before and after.
- **The pool rules dialog showed every pool as required.** The server sends the flag as 0/1,
  and the dialog read 0 as "required", so the checkbox was ticked for supplementary pools too —
  and saving any other rule in that dialog marked the pool required again. Found while adding the
  option below, which depends on that flag being right.

### Added
- **Practice exams from required pools only.** Follow-up on
  [#9](https://codeberg.org/andremadstop/learning-nc/issues/9): a course may hold supplementary
  pools for self-study that should stay out of the exam simulation. The practice exam settings
  have a new option, *Use required pools only*, which draws questions only from pools marked
  *Required* in the pool rules. If the option is on but no pool is marked, instructors see a
  warning in the settings and learners get a clear message instead of "no questions". Tested on a
  fresh install and on upgrades from 5.5.0, on MariaDB 10.11 and PostgreSQL 16.

## [5.5.0] - 2026-09-23 — Practice exams for any subject

Requested on [#9](https://codeberg.org/andremadstop/learning-nc/issues/9) by a team preparing
aviation radio courses: until now the exam mode assumed an IT certification.

### Added
- **Practice exams per course.** Requested on
  [#9](https://codeberg.org/andremadstop/learning-nc/issues/9) for training outside IT
  certification: the exam mode only knew the fixed certification presets (90 questions/90 minutes and
  45/45, pass at 720/900). Instructors can now offer a practice exam in a course's
  *Administration* tab and set the number of questions, a time limit or none, and the pass mark
  in percent. Learners start it themselves from its own tab — no pool to pick first — and every
  attempt draws a fresh random set from all of the course's pools. Afterwards they get a review
  with the explanations. The certification presets stay as they were; the practice exam tab shows even
  where the preset exam is switched off.

  Practice exams never count towards a certificate: they are marked separately, and the pass
  evaluation reads only the other exams. For the same reason they are left out of the locks that
  keep an exam from being used as an answer key — an untimed one left open would otherwise block
  training and explanations on its pools indefinitely. The reverse direction is guarded: while a
  certificate-relevant exam runs in the course, a practice exam cannot start, and an old one
  withholds its review.

  The pass verdict is decided on the server against the threshold stored when the attempt
  began, in integer arithmetic (74.6 % does not pass 75 %), so a later change by the instructor
  does not rewrite past attempts. Tested on fresh installs and on upgrades from 5.4.6, on
  MariaDB 10.11 and PostgreSQL 16.

## [5.4.6] - 2026-09-23 — Managed hosting without occ

Both reports came from the same install on Hetzner Storage Share: no shell, no `occ`, and
MariaDB. [#7](https://codeberg.org/andremadstop/learning-nc/issues/7) found a course view that
failed and tool selectors that never showed their state;
[#8](https://codeberg.org/andremadstop/learning-nc/issues/8) found a false audit alarm and a
certificate setup that required a command the host does not offer.

### Added
- **Certificates can be activated from the admin page.** Signed certificates need an issuer
  signing key, and until now the only way to create it was `occ learning:cert:init-issuer` —
  unreachable on managed hosting without shell access, where certificates could therefore
  never be enabled. Reported on [#8](https://codeberg.org/andremadstop/learning-nc/issues/8)
  from Hetzner Storage Share. The certificates notice now has a *Generate signing key* button.

  It only ever creates the first key: if one exists it refuses with 409, because an existing
  key may already have signed certificates. Rotation stays `occ`-only. Creation runs under an
  exclusive lock, so a double-click cannot leave two active keys — a guard the `occ` path now
  shares.

### Fixed
- **"Checkpoint overdue" on installs with nothing to checkpoint.** Reported on
  [#8](https://codeberg.org/andremadstop/learning-nc/issues/8): the warning appeared next to
  "No checkpoint yet" and "Events since last checkpoint: 0". Overdue was measured from the
  last checkpoint, and a missing one counts as timestamp 0, so every fresh install was
  overdue from the start. The same false alarm followed every quiet week, because the
  weekly job deliberately skips when no new audit events exist. Overdue now means an audit
  event has waited more than 8 days for a checkpoint — which still catches a job that is not
  running.

  The warning also pointed to `occ learning:audit:verify`, which checks the chain but creates
  no checkpoint. It now names the actual cause: a missing signing key (checkpoints are signed
  with it), or background jobs that are not running.
- **Tool selections appeared not to save.** The selectors bound `:model-value` on native
  `<input type="checkbox">` elements, which have no such prop — Vue rendered it as an inert
  attribute, so the boxes never showed the stored state. Every tool looked unchecked,
  clicking an already-enabled one changed nothing, and saving wrote all eight back. Reported
  on [#7](https://codeberg.org/andremadstop/learning-nc/issues/7); four occurrences fixed.
- **Fresh installs never received three course tables.** `Version009900` does its work in
  `postSchemaChange()`, but a fresh install executes only `changeSchema()` and then records
  every migration as done — so it never ran and could never be revisited. `Version010100`
  creates the tables in `changeSchema()` and copies any legacy rows afterwards. This is the
  likely reason a course view failed on the reporter's install, and why reinstalling the app
  reproduced the problem instead of fixing it.
- **The certification toggle always saved the previous value.** It listened for
  `@update:checked`, which `@nextcloud/vue` 9 components no longer emit.
- **The active exam slot never displayed.** The view read `res.data.slot`; the controller
  returns `exam_slot`.
- **Two buttons missed by 5.4.5.** Both passed a styling value through a *dynamic* `:type`
  binding, which the new guard did not yet check. It now covers dynamic bindings too.
- **A missing database table no longer takes down an entire course view.** Reported on
  [#7](https://codeberg.org/andremadstop/learning-nc/issues/7) from an install on managed
  hosting, where `oc_learning_course_curriculum_scopes` did not exist. That table comes from
  a rename migration (`Version009900`) which deliberately aborts rather than creating an empty
  table over existing data — so an install can legitimately end up without it, and the app
  treated that as fatal. Curriculum scoping, paused-question overrides and announcements now
  fall back to "nothing configured" and log a warning naming the migration and the `occ`
  command that repairs it.

  Writes are deliberately left throwing: reporting success for a save that stored nothing is
  the worse failure, and the caller has to be able to tell the user it failed.

  The "is this table missing" check moved into `Db\DbErrors` rather than being copied —
  `UninstallCommand` has needed the same predicate since v5.3.0. It stays narrow on purpose:
  anything not positively identified as a missing table is rethrown, so a genuine database
  outage cannot turn into silently empty results.

  This limits the damage. Why the table was absent is the "three course tables" entry above.

## [5.4.5] - 2026-09-22 — Every button in a form was a submit button

Reported in [#7](https://codeberg.org/andremadstop/learning-nc/issues/7) by an external user on
macOS, reproducible in both Safari and Chrome. The report was precise and its diagnosis correct —
it just described one button out of 244.

### Fixed
- **"Upload image" saved the question before a file was picked.** The Vue 3 migration
  (`380dd9a`, 2026-04-03) moved the app from `@nextcloud/vue` 8 to 9, which swapped the meaning
  of two NcButton props: styling moved from `type` to `variant`, and `type` became the native
  `<button type>` attribute. `native-type` was dropped entirely. The v8 spelling was never
  migrated, so every button passed a styling value such as `"secondary"` to the native attribute —
  and HTML's invalid-value-default turns an unknown button type into `submit`. Inside a `<form>`,
  every one of those buttons submitted.
- **"Cancel" in the question editor saved the question instead of discarding it.** Same cause
  (`type="tertiary"`), not in the report, arguably worse than the reported symptom.
- **The three save buttons only worked by accident.** They carried `type="primary"` plus a
  `native-type="submit"` that v9 ignores; they submitted because the styling value was invalid,
  not because they asked to. They now say `type="submit"` explicitly.
- **All 244 NcButton instances were migrated to `variant`** (the 222 outside forms were a
  visual-only defect: with `variant` never set, every button in the app had been rendering in
  the default `secondary` style for 5.5 months).

### Added
- `tests/unit/NcButtonTypeProp.test.js` — pins the v9 prop contract against a real NcButton
  render, and scans every `.vue` file so the v8 spelling cannot return. The four existing gates
  could not see this class of defect: it is valid Vue, valid JS and valid HTML.
- `tests/unit/QuestionFormSubmit.test.js` — mounts the real form with real buttons and clicks
  them, asserting which ones reach a `submit`. Reverting the fix turns it red, on the submit
  count rather than on an attribute. Note the precondition the report already implied with
  "open an existing question for editing": while the required fields are empty, constraint
  validation suppresses submission on its own and hides the defect entirely.

## [5.4.4] - 2026-09-11 — Three questions from the Vinnytsia pilot

Reported in [#6](https://codeberg.org/andremadstop/learning-nc/issues/6) by the administrator
piloting Learning in Vinnytsia. Two of the three questions turned out to describe real defects
rather than gaps in understanding.

### Fixed
- **The assistant rendered German text inside a Ukrainian interface.** VirtuProf does not
  translate through Nextcloud's `t()`; it resolves against its own bundled catalogue, and 161 of
  its 343 reachable strings had drifted out of that catalogue — including every FAQ answer body.
  `translateVirtuProf()` then fell back to the raw source string, which is German for most of
  them. 63 of the 161 were already translated in `l10n/uk.json` and simply never made it into the
  catalogue; the remaining 105 are new and now exist in all six languages.
- **The AI assistant was told to answer Ukrainian and French users in English.** The system
  prompt's language map only knew German, English, Russian and Arabic, so anything else produced
  the instruction "If unsure, default to English". It now covers all six languages.
- **The assistant ignored the Nextcloud interface language.** It derived the response language
  from the opt-in content-language setting alone, with a hard English fallback. It now falls back
  to the user's Nextcloud interface language, then the instance default.
- **Choosing Arabic as content language did nothing.** The dropdown has offered it for months and
  the request sent it, but the server's whitelist did not include `ar`, so the value was silently
  replaced with the empty string and the request still answered 200.
- **"Create summary" wrote an English note for a Ukrainian user.** `NoteGeneratorService`,
  which the assistant reaches through its file-intent path, carried its own copy of both the
  language lookup and the language-name map — and its copy was missing French and Ukrainian in
  exactly the same way. Both now come from one shared resolver.
- **The assistant panel header rendered three empty strings.** Its translate helper passed the
  key where the function expects the language, so the panel label was blank and both the minimise
  and close buttons had an empty accessible name — in every language, German included.

### Added
- **An instructor group setting in the administration page.** Members of that Nextcloud group may
  create courses and question pools without Nextcloud administrator rights. The mechanism is not
  new — it has been `learning-instructors` all along — but nothing named it: the admin page
  referred to "the configured instructor group" without saying which, and the manual claimed the
  instructor role was per-course only, which is wrong for creating a course in the first place.
- **The five textbook fields in the pool dialog now explain themselves.** They are optional and
  only pay off when a pool mirrors one chapter of a book; the dialog says so, and each field
  describes what belongs in it.
- **A fifth i18n gate** (`scripts/gen-virtuprof-strings.mjs --check`). The VirtuProf catalogue is
  now generated from `l10n/*.json` rather than hand-maintained, and the gate fails when the two
  disagree or when a reachable assistant string exists in no language file. Verified: removing a
  VirtuProf key from all six language files leaves gates 1–4 green and turns this one red.
  The catalogue grew from 252 to 429 keys and lost none — keys reached through
  `vt(<expression>)`, which no literal scan can resolve, are carried forward until they leave
  `l10n/de.json`. `--list-indirect` names the 22 call sites this protects.

### Documentation
- New manual section 2.3 on letting teachers create courses and pools, a corrected role
  description in section 1, a field-by-field table with a worked example for the pool dialog in
  3.1, and two new troubleshooting entries.

### Internal
- `deploy-prod.sh --stage-gate` now copies `appinfo/` into the analysis copy. Without it
  `ClassResolutionTest` — the regression test written after the `AIController`/`AiController`
  outage — errored out instead of running.

## [5.4.3] - 2026-09-01 — You could not leave the wizard

Found by clicking through the 5.4.2 deployment: the wizard's "Skip" button sat at `top: 16px`,
directly underneath the Nextcloud header, whose avatar button swallowed every click. The splash
screen carries its own skip link at the bottom, so the first step looked fine — but from step two
onwards there was no reachable way out of the introduction at all.

This is not new in 5.4.2; it has been there as long as the redesigned wizard. It is the sharper
half of what [#5](https://codeberg.org/andremadstop/learning-nc/issues/5) describes: users could
not get rid of the introduction even when they tried.

### Fixed
- The wizard's skip button clears the Nextcloud header and can actually be clicked from every
  step. Verified in the browser: a click on the button's own centre used to be delivered to the
  header's avatar.

### Added
- Two browser tests that would have caught this: one walks a new account through the introduction
  and asserts it stays gone after clearing site data, the other asserts the skip button — not the
  header — receives a click aimed at it.

## [5.4.2] - 2026-09-01 — The introduction kept coming back

Reported by the same administrator piloting Learning in Vinnytsia
([#5](https://codeberg.org/andremadstop/learning-nc/issues/5)): the help wizard reappeared for
users who had already been through it, and its introductory questions ("How many bits are in one
byte?") were beside the point for staff in occupational safety or HR.

The reappearance turned out to be three separate defects, not a missing setting.

### Fixed
- **The assistant's introduction never honoured "no thanks".** It read that setting from a
  response which does not contain it — `/api/profile/telos/status` returns the completion flag and
  nothing else — so the check was always false and the introduction started again on every single
  page load. The setting had been saved correctly the whole time.
- **Whether the wizard had been seen lived in browser storage alone.** That is scoped to one
  browser on one machine, so a second computer, a different browser, a private window or cleared
  site data all brought it back. The server is authoritative now; browser storage remains only as
  an offline fallback.
- **Skipping the wizard recorded nothing on the server.** It counts as a decision now, like
  completing it.
- **Instructors were shown two introductions in a row** — the wizard, and the slide tour the
  moment it closed. One introduction, one decision.
- **Existing users are marked as done during the upgrade**, so the update itself does not send a
  whole instance back through the introduction.

### Changed
- Instructors now see the full nine-slide tour inside the wizard. It used to follow the wizard as
  a second, separate introduction; folding it in keeps the content while removing the duplication.
  `OnboardingIntro` is unreachable for now and becomes the voluntary tour in 5.5.0.
- Declining the assistant's introduction now puts the assistant in its reduced mode instead of
  leaving it in an undetermined state.

The introductory content itself is being reworked for 5.5.0.

## [5.4.1] - 2026-08-28 — The onboarding wizard never saved anything

Reported by the same administrator piloting Learning in Vinnytsia
([#4](https://codeberg.org/andremadstop/learning-nc/issues/4)): one error and one warning
in the Nextcloud log. The warning was what it looked like. The error was the visible edge of
a defect that had been silently discarding onboarding results since **v4.2.0 (4 April 2026)** —
seventeen releases.

### Fixed
- **The onboarding wizard could not save a profile, and lost two more things while failing.**
  `OnboardingRedesign.vue` built its own request body instead of using the shared payload
  builder, and posted `''` for the list fields where every other caller posts an array.
  `TelosController::saveTelos()` declared those parameters `?array`, so PHP raised a
  `TypeError` inside Nextcloud's `Dispatcher` — *before* the controller body ran, which is why
  the controller's own `try`/`catch` never saw it and the user got a bare 500.

  The damage was three times the reported symptom, because `finalize()` ran three steps inside
  one `try` with an empty `catch`:
  1. the learning profile was never stored — `onboarding_completed` stayed `false`, so
     VirtuProf kept asking for a profile the user had already filled in;
  2. **the AI consent was never stored**, even for users who explicitly opted in. Since the
     universal consent gate in v5.2.1, that locks every AI feature behind
     `consent_required` for them;
  3. **the selected starter pool was never imported** — the wizard offers a pool, the user
     picks one, and nothing arrives.

  None of it was logged. Three fixes, at three different levels:
  - `OnboardingRedesign.vue` now builds its payload with `createTelosForm()` /
    `buildTelosPayload()` — the same util `PersonalSettings.vue` and `VirtuProf.vue` use, so
    there is one payload shape in the app instead of two that can drift apart again.
  - `finalize()` settles each step independently and logs a failure to the console instead of
    swallowing it, so one failing step can never cancel the other two.
  - `saveTelos()` / `updateTelos()` accept `array|string|null` for the list fields and split a
    string on the same separators as the frontend (`,` `;` newline). A malformed `telos`
    payload now answers **400** instead of raising an uncatchable dispatcher `TypeError`.

  **No migration is needed and no data was corrupted** — nothing was written, rather than
  something wrong being written. Affected users recover on their own: the profile can be
  filled in under *Settings → Personal* or through VirtuProf, the consent dialog reappears
  when an AI feature is used, and a starter pool can be imported from the pool list.

- **`Activity\Provider::parse()` threw the deprecated `\InvalidArgumentException`.** Nextcloud
  replaced that contract with `\OCP\Activity\Exceptions\UnknownActivityException` in NC 30;
  until then every activity-stream load logged a deprecation warning, and from NC 39 it will be
  logged as an error. Both throw sites migrated.

  `Notification\Notifier` had already been moved to `UnknownNotificationException` — the same
  NC 30 cohort — and this provider was simply missed. Each throw site now has a test, so the
  pair cannot drift apart again.

### Tests
- `tests/Unit/Activity/ProviderTest.php` (new), `tests/unit/onboardingTelosPayload.test.js`
  (new, covering both the payload shape and the step isolation in `finalize()`), and seven
  cases added to `tests/Unit/Controller/TelosControllerTest.php`.
- Every one of them was verified to fail against the pre-fix code before being kept — the
  controller cases reproduce the reporter's exact `TypeError`, and the `finalize()` case
  fails with `expected [ 'telos' ] to deeply equal [ 'telos', 'consent', 'pool' ]`.
- `tests/Support/PhpUnitStubs.php` gained `OCP\Activity\IEvent`, `IProvider` and
  `UnknownActivityException`; the PHPUnit bootstrap deliberately does not load Composer's
  autoloader, so OCP types live there.

### Also fixed — found by auditing for the same bug class

Codeberg #4 was one instance of a pattern: a frontend that posts a body the controller does
not read. Nextcloud's dispatcher does not reject unknown keys and fills the missing parameter
with its default, so the request succeeds and the app quietly does the wrong thing. PHPStan
cannot see across the HTTP boundary and service tests start after it, so nothing caught these.
An adversarial audit of every such call site turned up four more.

- **Saving a course schedule deleted it.** `CourseController::setSchedule()` takes `entries`;
  the curriculum tab sent `schedule`. `$entries` stayed at its `[]` default, and
  `ScheduleService` reads that as "replace the schedule with nothing" — it deleted every row,
  inserted none, and answered 200, which the UI reported as saved. An instructor editing a
  curriculum schedule lost it, with a success message.
- **Reported questions lost their identity.** `SupportTicketController::create()` reads
  `questionId`/`poolId`/`courseId` out of `context`; VirtuProf's "report this question" sent
  them at the top level, so the ticket's structured columns were stored as `NULL` and the
  question was identifiable only through the subject line. The same component already built the
  correct shape for its other ticket call.
- **"Explain the question I just got wrong" did not load that question.** The chat request sent
  `questionId`; the controller declares `lastWrongQuestionId`. The value was dropped, so the
  retrieval context never included it. The richer `questionContext` usually masked the defect.
- **Two icon URLs were relative where Nextcloud requires absolute** —
  `Activity\Provider::setIcon()` and `Dashboard\LearningWidget::getIconUrl()` (whose interface
  says so explicitly). Desktop and mobile clients do not share the web root, so those icons did
  not render there. `Notification\Notifier` had already been doing this correctly.

Each of these is now pinned by a request-boundary test in
`tests/unit/requestPayloadContracts.test.js`, verified to fail against the pre-fix components.

### Also fixed — in the profile endpoint itself

- **An emptied help-topics list was silently preserved.** `saveTelos()` forwarded the list only
  when it was non-empty, so `[]` and `''` both meant "omit" rather than "clear". Emptying the
  textarea and saving kept the old value — and since help topics are published to classmates
  through the classbook at course or public visibility, a user could not withdraw a topic once
  shared. An omitted field (`null`) still means "leave as is"; a supplied empty one now clears,
  matching what `updateTelos()` already did.
- **A malformed `updateTelos()` payload could half-save.** Skipping a non-array `telos` and
  carrying on meant `{"telos": "oops", "bio": "changed"}` stored the bio and answered 200 — a
  worse outcome than the `TypeError` it replaced. It is now rejected before any other field is
  touched.

### Known limitations

- List values are not round-trip safe: a topic containing a comma, semicolon or newline is split
  on reload, because the frontend has always joined and split on those characters and there is
  no escaping scheme. The string path added above follows the same convention rather than
  introducing a second one.
- Users whose onboarding failed before this release keep a local "onboarding seen" flag while
  the server has no profile. They can fill the profile at any time, and the assistant prompts
  students who have it enabled, but there is no automatic reconciliation for instructors or for
  users with the assistant switched off.

## [5.4.0] - 2026-08-24 — Ukrainian, and the strings that were never translatable

Prompted by a report from a system administrator piloting Learning at a manufacturing
company in Vinnytsia, Ukraine ([#3](https://codeberg.org/andremadstop/learning-nc/issues/3)),
who raised two problems: parts of the interface appear only in English or German, and there
is no manual. Both turned out to be real defects, and the first one was considerably larger
than the report suggested.

### Added
- **Ukrainian interface language (`uk`)** — the sixth language, complete at 2,940 keys in
  the main catalogue plus 252 in the VirtuProf runtime catalogue. Plural form is the
  three-form Slavic rule, not the two-form default.
  - This is a first pass and has not been reviewed by a native speaker. It is labelled as
    such in the manual, with instructions for submitting corrections without touching code.
- **`docs/MANUAL.md`** — a user and administrator manual covering the chain the reporter
  asked for: course → learning materials → pool → questions → students → test attempt →
  results → completion, plus admin setup, the `occ` commands, mandatory training and
  compliance, the AI consent model, and how to add or fix a translation.
  - Linked from `README.md` and from a new `<documentation>` element in `info.xml`. That
    element was absent, so the App Store listing offered no documentation link at all —
    the direct reason the reporter could not find any.
- **Two new i18n gates**, both wired into `check-i18n-parity.sh`:
  - `scripts/check-i18n-coverage.py` compares the **source** against the catalogue. Gates
    1–3 all compare the language files against *each other*, so a string missing from all
    of them at once passes every one of them. Verified by reconstructing the defect:
    removing a key from all six files leaves gates 1–3 green and turns this one red. It
    covers JS/Vue `t()`/`n()`, PHP `$l->t()` and the indirect `toolCatalog.js` keys.
  - `scripts/check-i18n-placeholders.py` asserts that every translated value carries the
    same placeholders (`{n}`, `%1$s`, …) as its German source, and that no value is
    written in the wrong script. With six languages and machine-assisted translation, a
    dropped placeholder became the likeliest remaining defect.

### Fixed
- **635 interface strings were absent from the translation catalogue entirely.** They were
  passed through `t()` but had no entry in `de.json`, so Nextcloud's l10n fell back to the
  source string and rendered them **in German in every language, including English**.
  - 618 came from JS/Vue, 10 from PHP `$l->t()` calls (notification subjects, the legal
    notice and privacy links), and 7 from `toolCatalog.js`, which reaches `t()` through a
    variable and is invisible to any literal scan.
  - The most-used casualties: the course materials tab almost in full, parts of course
    administration, and the answer-type selector in the question form —
    `Einzelauswahl` / `Mehrfachauswahl` / `Freitext`, the three options every author picks
    between when writing a question.
  - All 635 are now in the catalogue and translated into all six languages.
- **VirtuProf keeps its own 252-key runtime catalogue** (`src/l10n/virtuprof-strings.js`)
  which is separate from `l10n/*.json` and was not covered by any gate. A language added
  to the main catalogue alone would leave the assistant speaking German or English. It now
  carries a `uk` dictionary, and `virtuprof-i18n.js` lists it.
- **VirtuProf's backend language allow-list silently discarded valid choices.**
  `VirtuProfController::ALLOWED_INTERFACE_LANGUAGES` did not contain `fr`, although the
  frontend has offered French all along; `normalizeInterfaceLanguage()` coerces anything
  unlisted to `''` and returns no error, so a French user's choice was dropped without a
  trace. Both `fr` and `uk` are now listed, with a comment naming the three places that
  must stay in sync.
- **`scripts/deploy-prod.sh` synced a hard-coded five-language list.** A new language would
  have been generated, guarded and committed — and then never copied to the server.
  Now six, alongside `l10n_js_sync.py` and `check-i18n-parity.sh`.

### Known limits
- Some strings still reach `t()` through variables that the coverage gate cannot enumerate
  (onboarding slide definitions, dashboard tiles, a few config objects). Run
  `python3 scripts/check-i18n-coverage.py --list-indirect` to see the remaining call sites.
  Those were not audited in this pass.
- The **content language** layer — optional parallel translations of question text, held in
  `learning_q_translations` / `learning_a_translations` — still accepts only `de`, `en`,
  `ru`, `ar`. Adding `uk` means a DB migration against a CHECK constraint and a re-test on
  both PostgreSQL and MariaDB, so it is deliberately out of scope here. It is not a blocker
  for Ukrainian use: questions authored directly in Ukrainian are stored and displayed
  unchanged, because the base question row has no language constraint.

## [5.3.1] - 2026-08-22 — Broken endpoints, broken queries, broken gates

### Fixed
- **Every AI endpoint returned HTTP 500 instead of working** ([#3](https://codeberg.org/andremadstop/learning-nc/issues/3)). Nextcloud derives the controller class from the route name, so `'name' => 'ai#available'` resolves to `OCA\Learning\Controller\AiController`. The file was named `AIController.php` and declared `class AIController`; because PSR-4 autoloading is case-sensitive, the class was never found and the App Framework threw `QueryNotFoundException` before the request reached any of our code. All five `ai#*` routes — `available`, `generate`, `status`, `import` and `explain` — have been broken this way since they were introduced in v2.7.0.
  - Visible effect was mostly log noise: the callers in `QuestionList.vue`, `LeitnerMode.vue` and `TrainingMode.vue` swallow the failure and fall back to `aiAvailable = false`, so the AI buttons simply never appeared. Nothing was lost, but nothing worked either, and every page that asked wrote a stack trace to `nextcloud.log`.
  - The class-resolution failure happens *before* the authentication middleware, which is why the endpoint answered 500 to anonymous callers where every healthy route answers 401. That difference is what pinned the diagnosis.

- **Four SQL queries referenced columns that do not exist**, each failing with SQLSTATE 42703 every
  time it ran. All four were invisible to PHPStan — the defect lives in a string — and each sat
  behind a `catch (\Throwable)` that turned the error into a 500 or an empty result.
  - `LernprofilService`: `c.name` on `learning_courses`, which has `title`. In
    `enrichPoolsWithCourseData` this broke `/api/profile/skill-map` outright (since 2026-04-09);
    the identical mistake in the cheat-sheet query hit only users who actually had wrong answers
    to report, so it stayed hidden behind an empty-result early return on fresh accounts.
  - `RagContextService` and `CourseSummaryService`: `ua.user_id` on `learning_user_answers`, which
    has no user column at all — the user hangs off the session. Both now join
    `learning_sessions` the way `NoteGeneratorService` already did. User weaknesses and trouble
    spots never loaded; they threw.
  - `CourseSummaryService` additionally compared the boolean `is_correct` against the integer `1`,
    a type error on PostgreSQL. It now tests the column directly, which is portable across
    PostgreSQL and MariaDB.
  - `NoteGeneratorService`: `chapter_ref` on `learning_pools`, a column that never existed (the
    chapter columns are `chapter_key` / `chapter_title` / `chapter_order`). Every authorised
    `POST /api/notes/generate` died in this query, before reaching the model at all.
  - `RagContextService`: `name` on `learning_courses`. This is the first query `buildContext()`
    runs once a course is set, and a shared `catch` aborted the whole build after it — so
    VirtuProf answered without *any* course context (no chunks, pool questions, Leitner stats or
    weaknesses) and without reporting an error.
  - `CourseSummaryService`: `winner_uid` on `learning_duel_sessions`. That column only exists on
    the league tables; a duel's winner follows from the scores. This query is on the ordinary
    course-summary path, so it took summaries, snapshots, narratives and CSV exports down with it.
    Wins are now counted from the scores of finished duels — and so is the total, because a duel
    that is still waiting for an opponent or expired unplayed has no winner and would otherwise
    sit in the denominator of `win_rate`.
- **`FeedController` reported no course names.** It called `getName()` on the course entity, which
  only has `getTitle()`; the surrounding `catch` turned that into `course_name: null` for every
  feed item rather than an error.
- **Skill map and cheat sheet exposed courses the user is not in.** `enrichPoolsWithCourseData`
  accepted a user id and then ignored it, so it returned every course any accessible pool had
  been added to. An instructor can attach a pool that was merely edit-shared with them, which
  handed the pool's owner the id and title of a course they are not a member of. Both queries now
  apply the same membership test the rest of the service already used, and both order their
  results — a pool can belong to several courses and the mapping keeps the first row, which
  without an explicit order was whatever the database happened to return first.
- **`LernprofilController` logged nothing when it failed.** All five `catch (\Throwable)` blocks
  returned a 500 without touching the logger, which is why `nextcloud.log` held no trace of an
  endpoint that had been broken since April 2026. They now log the exception before returning.

### Security
- **Duels and gameshows could be started on any pool.** `DuelService::createDuel` and
  `GameshowService::createSession` only checked pool access when a `courseId` was supplied, and
  both endpoints accept none — so two cooperating users could start a session on an arbitrary
  pool id and read its questions, its answer options, and after answering the correct answer id.
  `TrainingService` has always gated its equivalent path. Both now call the same check, which is
  made public on `QuestionService` rather than copied a sixth time. Verified live in both
  directions: a pool the caller cannot reach is refused, one they can reach still works.
  - The Wissensturm category endpoint had the same hole from a different angle: it took any pool
    id as the chosen category and read a question from it. It is now authorised against the
    *session* — the pool the session was created with, or any pool of its course — rather than
    against the caller's own pool access, because players who join a session legitimately are not
    required to have access to its pool.
- **`POST /api/courses/{id}/summary/snapshot` did not check course access.** Every other endpoint
  in `SummaryController` passes through `CourseService::findById()` first; this one called the
  service directly, so any logged-in user could snapshot an arbitrary course id and read the
  result back through their own snapshot. It now applies the same gate and answers 403.

### Added
- **`scripts/check-sql-columns.py`** — resolves every alias-qualified column reference in
  `app/lib` against the live database schema. It found all four SQL defects above in one run.
- **`ClassResolutionTest`** — walks both places where Nextcloud builds a class name from a string (`appinfo/routes.php` route names and the FQCNs in `appinfo/info.xml`) and asserts each one resolves to a file whose name matches exactly, plus that the file declares the class name the router will ask for. Neither PHPStan nor the controllers' own unit tests can catch this: those tests `use` the real class name, so they load and pass while HTTP is broken.

### Changed
- `.githooks/pre-push` now runs PHPUnit and the SQL column check. Neither the PHP test suite nor
  any schema check ran in a mandatory gate before, which is the reason both classes of defect
  survived for months. Note that the versioned hook was not the active one — `core.hooksPath`
  pointed at a stale copy in `.git/hooks`.
- The API test for `/api/profile/skill-map` asserts `200` and a payload shape; it accepted `500`
  before, and so reported a hard SQL error as passing for four months.
- The API test for `/api/ai/available` asserts `200` and a boolean payload. It previously accepted `200` **or** `500`, which is what let a total outage ship through 23 tagged releases over five months — the endpoint always answers 200 with `{available:bool}`, including when no API key is configured, so a 500 was never an acceptable outcome.

## [5.3.0] - 2026-08-18 — Clean Uninstall

### Added
- **`occ learning:uninstall`** — removes everything this app leaves in the database, so the app can be uninstalled cleanly ([#1](https://codeberg.org/andremadstop/learning-nc/issues/1)). Dry run by default; `--execute` is required to change anything.
  - Drops all `learning_*` tables, including the legacy names from both historical rename waves, and clears the rows left in `migrations`, `appconfig`, `preferences`, `jobs`, `notifications`, `activity` and `activity_mq`.
  - Deletes the metadata rows **before** dropping the tables. Leaving the `oc_migrations` rows behind makes a later reinstall skip every migration and boot broken, so if a run dies between the two phases, this order leaves the recoverable state.
  - Refuses to run when issuer/certificate data exists unless `--keep-certificates` or `--drop-certificates` is chosen: the Ed25519 issuer key is unrecoverable, and losing it makes every certificate ever issued permanently unverifiable.
  - Refuses to run when any table cannot be read. An unreadable table is never mistaken for an empty one — every guess here is destructive.
  - Reports rather than touches what it cannot safely change: the `theming` legal links (rewritten by `Application::boot()` on every request, so they can only be cleared after `app:remove` — the command prints the statement), the Dashboard layout row, and the files the app created under `/Learning/` in users' homes.
  - Tables carrying the `learning_` prefix that this version does not know about are reported, not dropped.
- **`scripts/db-uninstall-probe.php`** — runs the real command against a throwaway MariaDB and PostgreSQL, covering platform behaviour no unit test or PostgreSQL-only dev instance can reach.

### Fixed
- **`occ learning:import-pool-json` no longer drops valid open questions.** The pre-check demanded at least two answers for every question, which is right for multiple choice but wrong for open (fill-in) questions — those carry exactly one model answer and were skipped silently. The check now mirrors what `QuestionService::create` already enforced.

### Changed
- The privacy and imprint pages name the operating company, with the registration details an imprint requires, instead of a private individual.

### Notes
- No repair step is used for uninstall. Nextcloud executes `<repair-steps><uninstall>` from `AppManager::disableApp()`, so it also fires when an admin merely disables the app — a drop there would let one mis-click destroy every course, pool and certificate. The reasoning, including why a marker-armed variant was rejected, is recorded in `UninstallCommand`'s class docblock.

## [5.2.1] - 2026-07-04 — Security Hardening

> A whole-app security audit (8 review lanes) followed by an adversarial multi-model pre-live review. Every finding was verified against the actual code before fixing; fixes shipping to the public App Store were themselves re-reviewed. No functional/feature changes — hardening only.

### Security — Access control (IDOR)
- Course-scoped authorization on RAG import/list/delete/moderate endpoints (an instructor of course A could previously touch course B's shared RAG pool); course-membership gates on RAG contribution and on listing one's own contributions.
- Answer-key exports (CSV/JSON) require export-level access (owner, edit-share, or the instructor of a course the pool is attached to) — not plain read access; enrolled students can no longer pull answer keys.
- Course-access gates on document index/material-folder and course feed endpoints (previously cross-course content/PII could leak).

### Security — Exam integrity (oracle prevention)
- During an active exam, explanations, correct answers, PBQ solution config and translated explanations are withheld across all surfaces that emit question-derived data (training/exam payloads, translation endpoints, the spaced-repetition due-queue, and VirtuProf's RAG + client-supplied question context).
- Starting an exam no longer auto-completes an existing exam by switching course context; correct PBQ answers now increment the exam score even when per-question feedback is suppressed.

### Security — AI / GDPR
- **Per-user AI consent is now enforced on every user-triggered LLM path** (VirtuProf chat/interview, course summary, AI question generation, note generation, AI explanations) — the admin `ai_enabled` toggle alone is no longer sufficient. The frontend catches the consent-required response and points the user to the in-app consent dialog.
- Stored chat memory is NFKC-normalized and injection-filtered before re-entering the system prompt (a payload stripped on turn 1 could previously reappear on turn 2); the injection sanitizer now covers the same role-change / prompt-leak / jailbreak markers as the detector.
- File-intent note generation and chat-memory compression now count against the shared AI rate limit.

### Security — Data-layer robustness
- Repair migration for course-feature table-name drift (curriculum scopes, question overrides, announcements) — cross-DB safe (PostgreSQL 16 / MariaDB / SQLite), identifier-quoted, fail-fast on platform-detection error, and it aborts rather than orphaning legacy data if a rename fails.
- Prefix-agnostic insert ids (exam slots, announcements) instead of a hardcoded `oc_` sequence name; entity model aligned with the shipped schema.

### Database
- `Version009900`: idempotent, data-preserving repair of legacy `learning_curriculum_scopes` / `learning_q_overrides` / `learning_announcements` → `learning_course_*`. Verified on PostgreSQL 16.

## [5.2.0] - 2026-07-03 — Pflichtschulung (Mandatory Compliance Training)

> Versions 5.2.0.1–5.2.0.5 were internal migration-vehicle bumps and were never released; this entry covers everything since 5.0.0. Built for organizations running recurring mandatory trainings (works safety, data protection, …) — triggered by a real-world AWO deployment scenario (#20).

### Added
- **Tamper-evident audit trail.** Compliance-critical events (course passed, certificate issued/revoked, period closed, video completed) are chained via SHA-256 hash links with weekly Ed25519-signed checkpoints and an `occ learning:audit:verify` integrity command. Manipulation of any historical record is detectable.
- **Assignments.** Instructors/admins assign courses to users or NC groups with due dates; per-user obligation periods track assigned → in progress → passed/overdue. Deadline extensions are audit-logged.
- **Video gating.** Courses can require watching course videos before the exam unlocks. Native NC-MP4 playback is tracked via transient watch segments (data-minimizing: no permanent fine-grained watch log), Vimeo/YouTube embeds best-effort. Server-side enforcement.
- **Team-lead dashboard (RBAC).** Team leads see their groups' compliance status (who is due, overdue, missing) without exposing member emails (opaque member refs), can send mandatory reminders, and export DSGVO Art. 20 data. Double IDOR-guarded.
- **Recertification.** Certificates now expire on a per-course schedule (`cert_validity_months`, months-based, DST-safe calendar math with end-of-month clamping; legacy `cert_validity_days` still honored). T-30/T-7 expiry reminders fire exactly once per threshold (outbox-pattern delivery guarantee, storm-proof). A daily job closes expired periods (grace window) and opens the next obligation period — students re-certify and receive a NEW certificate while the old verify URL keeps resolving as "expired" (never "withdrawn").
- **Retention / crypto-erasure (DSGVO Art. 5(1)(e)).** After a configurable retention window (default 3 years) superseded certificates are anonymized: recipient identity removed, signed credential scrubbed, audit rows pseudonymized — while the audit hash-chain stays verifiable. The public verify page shows a defined neutral "record no longer available" state for erased records.
- **Username hygiene.** `occ learning:import-users` CSV command; email-shaped user ids never leak into certificates, reports or notifications.

### Changed
- Certificate issuance is now atomic end-to-end: the certificate row, its audit event, the COURSE_PASSED compliance event and the assignment status advance commit or roll back together (no orphan states under concurrency or crashes).
- The public verify page adds a fifth status banner (`anonymized`) alongside valid/withdrawn/expired/unknown.
- All new UI strings ship in all five languages (de/en/fr/ru/ar; 2298 keys each, parity-gated).

### Compliance notes
- The verify URL is permanent only within the retention window (documented in README → *Cert lifecycle & compliance*).
- Organizations with a works council must conclude a **Betriebsvereinbarung (BetrVG §87 Abs. 1 Nr. 6)** before rolling out reminders/monitoring in production. The retention default (3 years) is flagged for confirmation with your DPO.

### Database
- `Version009300`–`Version009800`: audit chain state + checkpoints, assignments, video progress, reminder outbox, `cert_validity_months`/`anonymized_at`/`delivered_at` columns, nullable `user_id`/`subject_id` for crypto-erasure. Verified on PostgreSQL 16.

## [5.0.0] - 2026-06-28 — Certification-as-a-Service

> Versions 4.4.8 and 4.4.9 were internal migration-vehicle bumps and were never released; this entry covers everything since 4.4.7.

### Added
- **Signed completion certificates.** A course can define pass criteria (score threshold, validity period). When a learner passes, the app mints a cryptographically signed certificate — a W3C Verifiable Credential (Ed25519 / VC-JWT) bound to the learner and the course.
- **did:web issuer identity.** Each instance is its own credential issuer via a path-based `did:web` derived from the server URL; the public key is published at the app's `did.json`. Issuer keys are generated with `occ learning:cert:init-issuer`, stored encrypted at rest (ICrypto), and can be rotated without invalidating previously issued certificates.
- **Public verification portal.** Anyone can verify a certificate by its ID / QR code on a public page. Signature, key status, claim binding, revocation and expiry are checked as an AND-chain; unknown IDs leak no personal data. Course owners can revoke certificates.
- **Compliance report.** Per-course completion/compliance report for instructors and admins (who passed, when, certificate status).
- **Certificate view.** A printable, A4-ready certificate with QR code, a prominent Certificate ID and a verification link.

### Changed
- **Avatars overhauled.** The default assistant **Nova** is now a full chibi character with emotion-aware expressions (neutral / happy / sad / surprised / sleep / celebrate) instead of an abstract shape. The three scholar skins (Theoretiker / Kosmologe / Astrophysik-Popularisierer) were polished — gradient shading, larger eyes, brighter signature accents.

### Setup
- **Certificates need a one-time key.** Run `occ learning:cert:init-issuer` once per server to generate the issuer signing key. Until it exists, the admin settings page shows a reminder and no certificate is minted when a learner passes. See README → Installation → *Certificates setup*.

### Database
- `Version009100` creates `learning_cert_keys` and `learning_certificates`; `Version009200` adds `revoked_at`. Verified on PostgreSQL 16 and MariaDB (the `credential_json` / `secret_key_enc` TEXT columns are intentionally unindexed to avoid the utf8mb4 key-length limit).

## [4.4.7] - 2026-06-19 — DB: primary key for `learning_user_stats` (Issue #24)

### Fixed
- **`learning_user_stats` had no primary key (#24).** Reported by @haecks on a fresh NC 33.0.5 install: Nextcloud logged *"Table 'oc_learning_user_stats' has no primary key and therefore will not behave sane in clustered setups. This will throw an exception and not be installable in a future version of Nextcloud."* The table was created back in `Version001200` with only a unique index (`learn_ustats_user_uniq`) on `user_id`, never a primary key. Since there is exactly one stats row per user and every access path addresses the table by `user_id`, `user_id` is the natural primary key. A new migration (`Version008000`) drops the now-redundant unique index and promotes `user_id` to the primary key. The migration is idempotent (guards for missing table/column and an already-present primary key) so it is safe on existing installs and re-runs. Verified live on PostgreSQL 16 and independently on MariaDB 11.4 with `utf8mb4` (the `varchar(64)` key stays well under InnoDB's index-length limit).

### Fixed
- **v4.4.5 shipped without the `data/` directory** (starter pools, campaigns, simulator scenarios, `privacy-info.json`, PWA guide, course materials — 77 files). The release build followed a `cp` file-list that omitted `data/`, so on a clean v4.4.5 install the "Add starter pool" feature, campaigns, the practicum/simulator scenarios and the privacy page had no backing data. v4.4.6 restores `data/` (verified: tarball file-set now matches the last-known-good v4.4.4 manifest). The i18n content of v4.4.5 (#21 + #19) is unchanged and included.

## [4.4.5] - 2026-06-15 — i18n: course-detail in English/French (Issue #21 + #19)

### Fixed
- **English UI regression in the course-detail view (#21).** Reported by @KannoNyatsume: with the UI language set to English, the course sub-tabs ("Lernraum", "Teilnehmer", "Wettbewerb", "Kommunikation", "Verwaltung") and the Lernraum pills ("Werkzeuge", "Themen", "Materialien", "Wissen") stayed German, along with the in-app FAQ, the Arena/league copy and ~125 strings in total. Root cause: the **frontend** loads `l10n/<lang>.js` (`OC.L10N.register`), but the v4.4.4 (#18) pass only touched `en.json` — `en.js` was never regenerated, so the browser kept serving the stale German identity-mappings. Two tab keys ("Kommunikation", "Verwaltung") were also missing from every catalog, so `t()` fell back to the German source string. All genuinely-German identity strings in `en.json` now carry real English, the two missing keys were added to all five catalogs, and **every `l10n/<lang>.js` is regenerated from its `.json`** so the frontend matches. Legitimately identical terms (Pool, XP, VirtuProf, VLAN, Dashboard, Leaderboard, Sprint …) were left untouched.
- **French catalog completion (#19).** `fr.json` still carried 143 untranslated German identity strings (same surface as #21). They are now translated to proper French (vous form) and `fr.js` regenerated. The remaining English-fallback strings in fr/ru/ar are unchanged and tracked as a separate localization follow-up.

Parity check (`scripts/check-i18n-parity.sh`) passes with 2202 keys per language.

## [4.4.4] - 2026-05-08 — i18n hotfix: 548 untranslated German strings (Issue #18)

### Fixed
- **English locale now actually shows English throughout the UI.** Reported by @Kerasit: when a student set their default language to English, the introduction/demo stayed German, and many labels remained German across `/courses` (top tabs "Kurse" / "Pool" / "Einstellungen", button "Kursliste") and the Pools tab (headline "Fragenpools", buttons "Starter-Pool hinzufügen" / "Fragen generieren" / "+ Pool erstellen"). Root cause: the app uses German source strings as i18n keys in `t('learning', '…')` calls (a deviation from the Nextcloud convention of English-as-source), but `en.json` either had those keys identity-mapped (`"Kurse": "Kurse"`) or missing entirely. An automated audit found **455 affected strings**; 548 keys (including missing entries in fr/ru/ar) now have real English translations. Additionally, the VirtuProf onboarding intro (`vt()` system in `src/l10n/virtuprof-strings.js`) had **53 German identity-mappings in its `en` dictionary** which now also contain real English text — this fixes the "introduction/demo enforced upon you as a student" complaint. fr/ru/ar got the same key-set with the English translation as a fallback (proper localization for those languages remains a follow-up). Parity check (`scripts/check-i18n-parity.sh`) passes with 2200 keys per language.

## [4.4.3] - 2026-05-02 — Pool-Tab visibility fix (Issue #15)

### Fixed
- **Instructors and admins can now see the "Pools" top-tab without enabling the student-view toggle (#15).** Since v4.0.0 the Pools-Tab in the top navigation was gated on `effectiveUserRole === 'student'`, hiding it from instructors/admins entirely. The "+ Pool erstellen" / "Starter-Pool hinzufügen" / "Fragen generieren" buttons live inside that tab and are gated on the *real* role (`userRole === 'instructor'`), so instructors had no native path to the pool editor — they had to discover the v4.4.1 "Show student view" workaround. The Pools-Tab is now visible whenever the user has student permissions OR is an instructor. Switching the student-view toggle off no longer redirects an instructor away from `/pools`. The toggle remains as the route to the genuinely student-only tabs (Today / Erklärbot / Skill-Map). Reported by @autopilot01tr on a fresh v4.4.2 install.

## [4.4.2] - 2026-04-30 — Hotfix for Issue #9 migration crash

### Fixed
- **Migration `Version007900` is now self-healing.** v4.4.1 attempted a simple `ALTER TABLE … RENAME TO …`, which crashed with `1146 Table 'oc_learning_q_translations' doesn't exist` on installs where `Version000350` had silently failed and the legacy table was never created in the first place — blocking the upgrade entirely. The migration now checks the real DB state via `information_schema` (not the Doctrine schema cache) and handles three states: new table already exists → no-op; legacy table exists → `ALTER TABLE` rename inside try/catch; neither exists → `CREATE TABLE` from scratch as recovery. MariaDB / MySQL, PostgreSQL and SQLite all supported.
- Reported by @BrdrTck on the v4.4.1 upgrade attempt.

## [4.4.1] - 2026-04-30 — Bugfixes (Issue #9 + #10)

### Fixed
- **Course detail no longer 500s when a pool is attached on fresh installs (#9).** Commit `7016ddd` (v3.5.0) renamed `learning_q_translations` → `learning_qst_translations` and `learning_a_translations` → `learning_ans_translations` in the Mapper classes but never shipped a schema migration. New migration `Version007900` performs the rename idempotently. Reported by @BrdrTck on MariaDB 10.11 / NC 33.0.2.
- **Defensive try/catch in `CourseService::findById`.** Pool enrichment failures (missing translations table, broken filter JSON, schema drift) now degrade gracefully to safe defaults instead of taking down the whole course detail endpoint. Replaced raw SQL in `hasPoolQuestionTranslations` with QueryBuilder.

### Added
- **"Show student view" toggle for instructors/admins (#10).** NC admins are auto-classified as instructors and therefore lose the four student-only top tabs (Today / Pools / Erklärbot / Skill-Map). Self-hosters who want to use the app as a learner can now enable the student view in Personal Settings. Per-browser, persisted in localStorage. Reported by @BrdrTck.

## [4.4.0] - 2026-04-27 — Character & Personality

### Added
- **Skin-Picker in PersonalSettings** — Users können das Erscheinungsbild von VirtuProf anpassen. Wählbar sind NOVA, Prof. Lern Classic und drei neue Archetypen.
- **Prof. Lern Classic** — Die ursprüngliche VirtuProf-Figur ist als Skin zurück und wird der Default für **neu registrierte** User.
- **Drei Archetype-Presets** (stilisierte Figuren, inhaltlich unabhängig von realen Personen):
  - **Der Theoretiker** — Archetyp mit wildem Haar, Schnurrbart und Cardigan-Palette (warme Brauntöne).
  - **Der Kosmologe** — Archetyp im Rollstuhl, mit Brille, blaue Palette. Rollstuhl wird statisch dargestellt (siehe Accessibility).
  - **Der Astrophysik-Popularisierer** — Archetyp mit Kinnbart, Weste und magenta-violettem Sternen-Glow.
- **Animation Engine** — 3 Mikro-Animationen pro Character (Blink, Wave, Celebrate), GPU-composited (`transform` + `opacity` only), `prefers-reduced-motion`-aware, IntersectionObserver-gepaused, wenn der Avatar off-screen ist.
- **„Ruhige Darstellung"** — Manueller Toggle in PersonalSettings, unabhängig von OS-Settings. Deaktiviert alle Character-Animationen und Partikel-Effekte.

### Changed
- **Zero-Change-Default für Bestandsuser** — Alle bestehenden User bleiben auf NOVA. Der neue Skin-Picker ist rein additiv und muss explizit geöffnet werden, um andere Skins zu wählen. Das ist eine bewusste Entscheidung nach dem Feedback zum Nova-Rework in früheren Versionen: keine stillschweigenden Persönlichkeits-Wechsel.

### Accessibility
- WCAG 2.3.3 (Animation from Interactions) wird für alle neuen Animationen respektiert — `prefers-reduced-motion` pausiert sämtliche Mikro-Animationen, der Character bleibt in einer statischen Pose.
- Screen-Reader-Spam vermieden — `aria-label` bleibt statisch über den gesamten Animations-Zyklus, keine DOM-Updates pro Frame.
- RTL-Layout: Character wird **nicht** horizontal gespiegelt (kein `scaleX(-1)`), Rollstuhl und Händigkeit behalten ihre ursprüngliche Semantik.
- Rollstuhl-Darstellung folgt dem Art-Style-Guide (siehe `app/docs/ART_STYLE_GUIDE.md`): kein „rolling comedy", kein animiertes Rad, keine isolierenden Posen.

### Internationalization
- Alle Picker-Strings und Skin-Beschreibungen sind in den 5 unterstützten Sprachen verfügbar: DE, EN, FR, RU, AR.
- Archetype-Labels bleiben in allen Sprachen als Konzept-Label erhalten (z. B. „The Theorist", „The Cosmologist", „The Astrophysics Populariser" im EN), Transliterationen für RU/AR wurden sprach-sensitiv gewählt.

## [4.2.2] - 2026-04-13

### Added
- **Complete Russian translation** — 250 → 1613 keys, formal вы for UI, informal ты for VirtuProf
- **Complete Arabic translation** — 250 → 1613 keys, Modern Standard Arabic (فصحى)
- **VirtuProf RU/AR support** — 252 chat strings each, fully translated

### Changed
- All 5 languages now at 100% coverage: DE, EN, FR, RU, AR

## [4.2.1] - 2026-04-12

### Added
- **Complete English translation** — 510 → 1613 keys, all UI strings now properly translated
- **Complete French translation** — 1613 keys, formal (vous) for UI, informal (tu) for VirtuProf chat
- **VirtuProf French support** — 252 chat strings translated, language auto-detection enabled

## [4.2.0] - 2026-04-12

### Added
- **Lehrplan-Timeline** — Course schedule with weekly topics, instructor editor, student progress view
- **OCC Export Commands** — `export-pool`, `export-course`, `archive-course`, `merge-course` for CLI data management
- **Course Archival** — Snapshot courses before resetting, restore from snapshots
- **Yearly Merge** — Merge courses across semesters preserving FSRS learning state
- **Admin Dashboard CSV Export** — Batch and per-course CSV export for analytics
- **Maintenance Mode** — Post-course 10-minute retention training
- **Trouble-Spot Cheat-Sheet** — Printable weak-question export for exam prep
- **FSRS Guessed Button** — Rate answers as "guessed" (keeps XP, resets FSRS interval to 1)
- **Keep Learning Button** — Continue learning after review session without returning to dashboard
- **Report Error Button** — Creates support ticket instead of chat message
- **CLI Simulator Feedback** — Inline feedback for CLI simulator exercises
- **Question Search** — Full-text + number search in Training and Manage views

### Fixed
- **MySQL/MariaDB compatibility** — Foreign key constraint error on install (signed/unsigned mismatch on pool_id)
- **Admin instructor role** — Nextcloud admins are now automatically recognized as instructors
- **VirtuProf output validator** — Was too aggressive, blocking valid responses
- **PHPStan errors** — Resolved 2 errors in PoolGeneratorService

### Changed
- **Deploy consolidated** — Single `deploy-prod.sh` for Relay, removed staging dependency
- **Oldschool modes removed** — Lernwürfel and Wissensturm removed (-3698 lines)
- **154 labels translated** — EN→DE across 16 components
- **Exam datetime-local** — Exam slots now use datetime-local input

## [4.1.0] - 2026-04-04

### Added
- **Klassenbuch / Squad Identity** — Opt-in student profiles within courses with kudos system (max 3/day), squad grid, and buddy matching based on Telos help_offer fields
- **Predictive Exam Readiness** — FSRS-based pass probability widget shows per-course readiness percentage when exam date is set
- **Simulators embedded in courses** — 9 IT simulators moved from global Tools tab into course Lernraum, filterable per course via tool_config
- **Full data export (GDPR Art. 20)** — Users can download all personal data (stats, telos, badges, answers, sessions, pools, courses) as JSON
- **PII filter for Schwarm contributions** — Automatic detection of email addresses, phone numbers, and name patterns during RAG moderation with non-blocking warnings
- **Unified Search** — Flashcard questions and pools are now searchable via Nextcloud's global search bar
- **Local-First AI (Ollama)** — VirtuProf and question generation can now use a local LLM via Ollama as alternative to Gemini API. Configurable in admin settings (gemini/ollama/disabled)
- **Starter content pools** — 5 pre-built question pools (IT fundamentals, networking, security, Cisco CCNA, AWS Cloud Practitioner) importable with one click
- **TypeScript** — Migrated 5 core utility files (fsrsScheduler, simulatorShellLogic, cliStateMachine, questMapEngine, subnetExplainer) to TypeScript with type definitions

### Fixed
- **NcNoteCard visual hierarchy** — Explanations, due-count banners, privacy notices changed from warning (brown) to info (blue) to reduce "amber overload" in dark mode
- **Badge display order** — Added missing quick_thinker to ACTIVE_BADGE_ORDER
- **Language consistency** — Unified DE/EN label mix (Speichern→Save) across 4 components
- **Oldschool modes hidden** — Lernwürfel/Wissensturm removed from ArenaSelector and mode config UI

## [4.0.0] - 2026-04-03

### Breaking Changes
- **Requires Nextcloud 33+**: The frontend runtime now targets the current Vue-3-compatible Nextcloud stack and drops NC 29-31.
- **Frontend Runtime Upgrade**: Vue 2.7, `@nextcloud/vue@8`, `vue-router@3`, and Pinia 2 are replaced by their Vue-3-compatible counterparts.

### Changed
- **Bootstrap Migration**: Main app, admin settings, personal settings, privacy page, and imprint page now mount via `createApp()` with `vue-router@4` and Pinia 3.
- **Build Stack Modernized**: Frontend bundling moved from webpack to Vite with five classic Nextcloud-compatible entry bundles and explicit per-entry stylesheet loading in templates.
- **Nextcloud UI Imports Updated**: Components now import from `@nextcloud/vue/components/*`, aligning the app with `@nextcloud/vue@9`.

### Fixed
- **Vue 3 Compatibility Cleanup**: Removed legacy `this.$set` / `this.$delete`, `.native`, `.sync`, `$listeners`, and renamed old lifecycle hooks (`beforeDestroy` / `destroyed`) to Vue-3 equivalents.
- **Template Parser Compliance**: `template v-for` keys were moved to fragment roots, avoiding Vue-3 SFC compiler failures in calculator and context UIs.
- **Transition Semantics**: Onboarding and VirtuProf transition classes were updated from old `*-enter` rules to Vue-3-compatible `*-enter-from` variants.

## [3.9.0] - 2026-04-02

### Added
- **FSRS Precision Scheduling**: Leitner items now store stability, difficulty, and last rating. Smart Queue and due-card ordering prioritize the lowest retrievability first instead of rigid box timing.
- **Confidence-Based Review UI**: Learners now rate cards by confidence (`Nochmal`, `War schwer`, `War einfach`) with an optional detailed stats mode for interval previews and FSRS internals.
- **Critical Card Analytics**: Instructor dashboards expose students' critical cards via indexed FSRS aggregation, making weak retrieval states visible at a glance.

### Changed
- **Router-View App Shell**: `App.vue` now resolves top-level views through `vue-router`, completing the deep-link/back-forward migration for the main shell.
- **API Smoke Harness**: `test-api.sh` targets cookie-based Nextcloud sessions and exercises modern endpoints including FSRS ratings, course exam dates, campaign selection, and duel SSE.

### Fixed
- **A11Y Polish**: Timers announce warning phases in text, dialogs keep focus correctly trapped, and FSRS rating controls expose accessible labels and group semantics.
- **FSRS Dev Schema Drift**: The development environment schema was brought back in sync with the Phase-125 FSRS columns so final review submissions no longer fail on missing `stability` fields.

## [3.8.0] - 2026-04-02

### Added
- **SSE Real-Time Engine**: Duel and Gameshow now use Server-Sent Events by default via dedicated streaming endpoints and a shared `sse-client.js` wrapper. Existing `/state` polling remains as a fallback for compatibility.
- **Push Reminders**: Nextcloud-native reminder notifications for due cards, streak expiry, and exam dates (7/3/1 days before) are now sent through a dedicated timed background job.
- **Deep-Link Navigation**: `vue-router@3` adds real URLs for dashboard, courses, mega-tabs, tools, skill map, settings, and VirtuProf, enabling reload-safe views and browser back/forward navigation.

### Changed
- **State Management with Pinia**: The root Vue event bus has been removed from `app/src/`. Course navigation state and VirtuProf UI state now flow through Pinia stores for clearer cross-component coordination.
- **Reminder Preferences**: The existing personal setting `notifications_enabled` now controls the new learning reminder notifications as well, instead of living as an unused preference.
- **Background Job Registration**: Reminder delivery moved off the older generic `NotificationJob` path onto a dedicated `SendRemindersJob`, with explicit registration in app bootstrap and `info.xml`.

### Fixed
- **Redis / Distributed Cache Consistency**: Cache keys were normalized to `user_state_*` and `profile_*`, with XP recalculation now invalidating those caches directly so Redis-backed Nextcloud installs see fresh state immediately.
- **Notification API Compatibility**: The Learning notifier now throws `UnknownNotificationException` for unknown subjects, aligning with current Nextcloud expectations and avoiding deprecated notifier behavior.
- **Realtime Traffic Volume**: SSE streams hash state payloads and only emit when duel/gameshow state actually changes, reducing redundant client updates compared to naive short-polling.

## [3.7.0] - 2026-04-02

### Added
- **Exam Date Countdown Widget**: Instructors set exam dates per course. Students see a live countdown on the NC Dashboard ("Prüfung in X Tagen"). Widget hidden when no exam date is set.
- **Metacognition Hints**: Leitner mode shows "Box 2 · Fällig seit 3 Tagen" or "Letzte Antwort falsch" beneath each card, helping learners understand why a card appears.
- **Campaign Selection per Course**: Instructors can select which adventure campaigns are available (PATCH API + UI). "Top 5 empfohlen" button for curated scenarios (SolarWinds, WannaCry, Log4Shell, Phishing Friday, Ransomware).
- **Placement SVG Topologies**: 4 reusable network topology backgrounds (basic, server, wan, dmz) for PBQ placement questions. Selectable via `config.scenario_type`.
- **CLI Terminal Feedback**: PBQ CLI simulator now responds to commands with domain-aware error messages (Cisco IOS: "% Unrecognized command", Linux: "command not found", Windows, SQL, generic). Powered by `cliStateMachine.js`.

### Changed
- **Smart Queue as Lernraum Entry**: Smart Queue hero card is the primary entry point in student Lernraum view, showing due card count across all courses.
- **Mode Visibility per Role**: Training mode tab hidden for students. Instructors can toggle individual modes on/off via `mode_config` panel.
- **True/False → Single Choice**: All `true_false` pool types migrated to `single` with two options. Editor no longer offers Wahr/Falsch as a distinct type. Idempotent DB migration.
- **Badge streak_30 → streak_14**: Renamed for 4-week bootcamp compatibility. DB migration renames existing awards.

### Fixed
- **Accessibility**: ArenaSelector uses ARIA radiogroup pattern with `aria-checked` states. PBQ components (CLI, Placement) have keyboard navigation (Tab, Enter, Escape). ExamMode timer has `aria-live` announcements for phase changes (safe → warning → danger → expired).
- **E2E Tests**: Onboarding dismiss helper supports German labels ("Tour überspringen", "Loslegen") and waits for splash phase (6s timeout).
- **Umlaut Cleanup**: 17 ASCII umlaut occurrences fixed across 12 Vue components and 2 l10n files.

### Removed
- **Zeitreise/HackThroughTime**: Dead code removed — 8 API routes, HackThroughTimeController, HackThroughTimeService, epoch-tokens.css (1,230 lines). DB table `learning_epoch_progress` preserved for data safety.

### Security
- **DSGVO Help Page**: NC Help & Privacy link wired to app's Datenschutzerklärung with 7 GDPR categories. Impressum accessible via NC settings.

## [3.6.0] - 2026-03-30

### Added
- **VirtuProf Fullscreen**: Dedicated fullscreen learning assistant with top-level navigation entry, dismissal UX (X-button, ESC, swipe-down), and synchronized chat state between bubble, sidebar, and fullscreen view.
- **Course Narrative Portfolio**: AI-generated personalized course-end reflection using Gemini, with snapshot caching and graceful fallback when AI is not configured.
- **ICS Calendar Feed**: Token-based public endpoint serving Leitner repetition VEVENTs for Box 3-5 due dates. Subscribe via webcal:// or copy URL.
- **EncryptionService & AuditService**: Reusable backend services for encrypted profile storage (AES-256-CBC) and moderation audit logging.
- **Vault Import Command**: `occ learning:import-vault` rewritten for idempotent imports with `--dry-run`, `--pattern`, `--exclude`, and Obsidian syntax cleanup.
- **New Badge Triggers**: Five new trigger-based badges for simulator practice, weekend learning, swarm contributions, trouble fixing, and quick exam completion.

### Changed
- **Mega-Tab Navigation**: Course navigation consolidated from 16 individual tabs into 5 mega-tabs (Lernraum, Teilnehmer, Wettbewerb, Kommunikation, Verwaltung). CourseDetail.vue reduced from 3874 to 759 lines.
- **Badge System Simplified**: 10 active badges with 25 legacy badges preserved via is_legacy flag (not deleted, not awarded going forward).
- **Privacy Model Expanded**: Privacy metadata now covers 7 GDPR-mandated categories (learning, ai, social, audit, gamification, assessment, external).
- **Course Summary Expanded**: Completion view combines mastery, badges, trouble spots, snapshot state, narrative reflection, and ICS subscription.

### Fixed
- **Umlaut Cleanup in UI Strings**: t() strings normalized from ASCII fallbacks to proper German umlauts.
- **Navigation Wiring**: View-key mismatches during mega-tab conversion corrected.

### Security
- **Gemini Prompt Hardening**: NFKC normalization, multi-turn system prompt refresh, and 26 injection-pattern filters.
- **Encrypted Telos Storage**: Sensitive profile fields encrypted at rest via Nextcloud ICrypto.
- **Moderation Audit Trail**: Every swarm contribution approval/rejection logged with full attribution.

## [3.4.0] - 2026-03-28

### Changed — UX-Navigation Struktur
- **Instructor Tab Groups**: 17 instructor tabs organized into 5 logical groups (Lernraum, Teilnehmer, Kommunikation, Wettbewerb, Verwaltung) with visual separators.
- **Abenteuer Standalone**: Adventure mode promoted from Arena sub-mode to its own CourseDetail tab, independently gatable via mode_config.
- **Arena Submode Gating**: Each Arena mode (Duel, Gameshow, Oldschool) individually hideable per course rules. Arena tab disappears when all sub-modes disabled.

### Changed — Code-Hygiene & Settings
- **Settings Split**: Instructors now see two sub-tabs in Settings: "Kurs-Verwaltung" (admin) and "Meine Einstellungen" (personal). Students see only personal settings.
- **Zeitreise Removed**: Removed 1270+ lines of dead Zeitreise/HackThroughTime frontend code (component, characters, navigation, mode_config key).
- **German Labels**: All UI-visible labels now go through t() translation. ModeIdentityBanner labels localized.

### Added — Simulator-Praxis-Sessions
- **Practicum Engine**: Pure-JS state machine for guided session management with localStorage persistence and browser-reload recovery.
- **11 Practicum Sessions**: Real-world IT scenarios across all 7 simulators (42 steps total). Firewall, DNS, and Routing get 2 sessions each.
- **PracticumRunner UI**: New "Praxis" tab in every simulator with step-by-step instructions, context explanations, progress bar ("Schritt X von Y"), and score summary.

### Added — Student Dashboard
- **Heute Screen**: New default landing page for students with SmartQueue widget (due cards count + "Jetzt lernen"), Daily Challenge card, streak display, and daily progress.
- **Global Feed**: Aggregates announcements from all enrolled courses chronologically with course-name badges and pagination.
- **Pools Navigation**: Direct "Pools" tab in student main navigation — one click to PoolList.

### Added — DevCloud Integration & Leitner
- **Talk Room Link**: Instructors can set a Talk room token per course. Clickable link appears in course header, opens NC Talk in new tab.
- **Materials for Students**: Students now see the Materialien tab (read-only) when a course has a material folder set.
- **Buddy Matching**: New "Lernpartner" tab shows who can help with your topics and whom you can help, based on Telos help_offer/help_wanted data.
- **Course-Aware Tools**: Werkzeuge tab filters simulators based on active course's enabled_tools. No course active = all tools visible.
- **Sprint Intervals**: Instructors can activate sprint mode per course (4h/12h/1d/2d instead of 1d/3d/7d/14d Leitner intervals) for intensive courses.

### Fixed
- **Badge Duplicate Crash**: Session completion no longer fails with 400 when badge already exists. Fixed catch to use OCP\DB\Exception (NC 30 wraps Doctrine exceptions).

## [3.0.0] - 2026-03-24

### Added — Story RPG "Abenteuer" Mode
- **Story Engine**: Full campaign-based RPG learning mode with branching narratives, skill checks, and character classes (Architect, Security, SysAdmin, Helpdesk). 20 campaigns across networking, security, security analysis, Linux and IT fundamentals.
- **KI-Erzähler**: Gemini-powered dynamic narrator with freetext player actions, NPC dialog generation, and role-based prompts. Fallback to static text when AI unavailable.
- **Skill Checks**: In-story quiz phases with 3 questions per check, batch submission, pass/fail branching to different scenes.
- **20 Campaigns**: Real-world IT incident scenarios — SolarWinds, WannaCry, Log4Shell, Colonial Pipeline, Equifax, plus 6 security-certification-oriented campaigns (Phishing, Zero Trust, Crypto, Compliance, IR, Cloud) and an AI Security campaign.
- **Coop Mode**: Infrastructure for multiplayer campaign sessions (UI placeholder, backend ready).

### Added — "Zeitreise" Hack Through Time
- **7 Epoch Campaign System**: Phone Phreaking (1960s), WarGames (1980s), The Worm (1990s), Bobby Tables (2000s), Shadow Brokers (2010s), Supply Chain (2020s), Quantum Dawn (Future).
- **Period-Accurate CSS Themes**: Each epoch has its own visual theme (terminal-green, amber-on-black, retro-web, etc.).
- **CHRONOS Guide**: AI narrator character that guides players through hacking history.
- **Museum Facts**: Historical sidebars with real dates, events, and technical details.
- **Character Classes**: Epoch-specific roles (Phreaker, Hacker, Script Kiddie, Analyst, etc.).

### Added — Visual Identity System
- **Design Tokens**: CSS custom property layer (`--lnc-*`) with dark/light scopes and motion utilities.
- **13 Character Registry**: SVG silhouette avatars with emotion states (idle, celebrate, alert) for all NPCs.
- **Campaign Intro Animation**: Full-screen intro with title, difficulty badge, and character reveal.
- **Dialogue Stage**: NPC dialog component with portrait, speech bubble, and emotion tags.
- **Paper & Circuits Narrative Skin**: Dark theme for adventure mode with subtle circuit-board patterns.

### Added — RAG & Document Intelligence (v4.1)
- **Document Upload & Extraction**: Instructors can link Nextcloud folders as course material, scan for files, and extract text from PDF/Markdown.
- **Chunking Pipeline**: Automatic text chunking with keyword extraction for semantic search.
- **Multi-Source RAG Context**: VirtuProf answers now cite course materials with `[Quelle: filename, Kap. X]` format.
- **4000-Token Budget**: Smart context window management prioritizing relevant chunks.

### Added — Oldschool Board Games (v5.0)
- **Lernwürfel**: "Mensch ärgere dich nicht" inspired board game with dice rolls and question challenges.
- **Wissensturm**: Trivial Pursuit tower game with category-based progression.

### Added — Personal Learning Bot (v4.0)
- **GeminiService**: 5-layer security stack (API key isolation, input sanitization, output filtering, rate limiting, audit logging).
- **VirtuProf Chat**: AI-powered learning assistant with chat-first UI, language auto-detection, and chat memory.
- **Note Generator**: Gemini-based topic summaries saved to Nextcloud Files.
- **Lernprofil**: Passive user learning profile with weekly study plan generation.
- **Auto-Triggers**: Exam auto-notes, wrong-answer threshold alerts, weekly plan background job.
- **Ticket Triage**: AI-powered support ticket classification and draft FAQ responses.
- **AI Consent**: Opt-in consent overlay before first AI interaction, GDPR-compliant.

### Added — Tools
- **Subnet Calculator**: Browser-based IPv4 subnet calculator with CIDR/mask input, binary display, and VLSM planner.
- **Subnetting Question Pool**: 50+ subnet calculation practice questions.

### Added — Quality & Testing
- **ESLint**: Vue/JS linting with `no-v-html` error rule, 0 errors enforced.
- **Pre-Push Hook**: 4-gate quality check (Security scan, ESLint, Vitest 67 tests, PHPStan Level 5).
- **Playwright Browser Tests**: 67 automated checks covering navigation, campaigns, time travel, tools, VirtuProf, security. 52 PASS / 11 FAIL / 4 SKIP.
- **PHPUnit**: 12 service-level unit tests (Training, Leitner, Analytics, Course).
- **Test Strategy**: 4-gate pyramid documented in CLAUDE.md.

### Fixed
- Campaign skill-checks now always use pre-loaded questions from scene response (no separate API call).
- Campaign start always creates fresh session (no stale resume from previous play).
- Missing Abenteuer/Oldschool/Zeitreise toggles in course mode settings.
- WannaCry campaign: corrected from email dropper to SMB worm narrative.
- PBQ subtype auto-detection from config structure when `pbq_subtype` not set.
- Empty skill-check pools handled gracefully (skip to next scene instead of crash).
- Narrative garbage fallback when Gemini returns malformed text.
- AI rate-limits on VirtuProf available()/status() endpoints.
- ESLint: empty catch blocks, v-if with v-for separation, escaped quotes in templates.

### Security
- Gemini language mirroring prevention (no prompt echo).
- Story mode injection guards on freetext actions.
- Story mode rate-limits (10 starts/min, 60 scenes/min).
- Pre-push security scan for hardcoded secrets.

## [2.7.0] - 2026-03-21

### Added
- **Gameshow Sprint Mode**: 2-5 players compete simultaneously — fastest correct answer scores highest (500 + time bonus). Live leaderboard with crown icon after each question. 15 questions per round with podium animation (gold/silver/bronze).
- **Gameshow Elimination Mode**: 3-5 players start with 3 lives. Wrong answer costs 1 life (heart-break animation). Last player standing wins. Sudden death when 2 players remain.
- **N-Player Session Backend**: New `gameshow_sessions`, `gameshow_players`, `gameshow_answers` tables. Supports 2-5 simultaneous players with 500ms short-polling.
- **Arena Tab**: Duell and Gameshow merged into a single "Arena" tab with mode selection cards (Duell 1v1, Sprint 2-5, Elimination 2-5).
- **Spectacle Animations**: Spotlight effect, dramatic 2s reveal pause, screen shake on wrong answers, pulsing borders on tension, confetti on victories. All respect `prefers-reduced-motion`.
- **VirtuProf Showmaster**: 6 gameshow trigger scripts — round announcements, standings commentary, answer reactions, elimination farewells.
- **Training + Wahr/Falsch Merge**: TrainingMode now supports both Multiple-Choice and True/False with swipe animations. SwipeMode.vue removed.
- **Session Robustness**: Abort button during play, disconnect detection (30s), localStorage session recovery on page reload, stale session cleanup (5min all-inactive → expired).
- **Gameshow XP Integration**: Full XP from gameshow scores like other learning modes. Session history viewable.
- **Course Lobby**: Instructors can start gameshow sessions visible to all course members.

### Fixed
- **Duel auto-start**: Duel starts immediately when opponent joins — no "Ready" click needed.
- **Duel invite self-destruct**: Fixed feedback loop where `presetDuelCode` clearing reset the duel to join screen.
- **Duel poll timeout**: Reset poll timestamps on session activation to prevent premature expiry.
- **Gameshow lobby expiry**: Timeout check now only runs during active games, not waiting lobby.
- **Select text visibility**: `color: !important` + `line-height` fix for NC theme overrides in Chrome/Firefox.
- **Empty pool duel**: Reject duel creation when pool has 0 questions (was silently creating broken session).
- **Boolean migration**: Changed `notnull: true` to `notnull: false` for boolean columns (NC migration framework incompatibility).

## [2.6.1] - 2026-03-20

### Added
- **VirtuProf Avatar Rework**: Redesigned professor avatar — reads behind a book with hover gaze effect, wave arm on click (auto-hides after 1.2s), and celebratory particles. Question mark on body improves discoverability. Particles and wave arm hidden by default.
- **Per-Question Language Switcher**: `QuestionLanguageSwitcher.vue` — inline language selector on each question card in all learning modes; switches between available translation languages without leaving the mode.
- **Arabic Content Language**: Arabic (`ar`) added as a supported content language. Translation rows allowed, RTL supported via logical CSS properties across all learning modes.
- **Pool Content Language Display**: Pool cards in PoolList now show available content languages as badges.

### Fixed
- **DB Audit (v003600)**: Added missing indices on `oc_learning_duel_answers`; fixed column type mismatch on `duel_answers.answer` (was TEXT, now consistent with schema).
- **Duel select visibility**: Selected text in pool/question dropdowns in DuelMode now visible via `appearance:none` override.
- **Duel invite null poolId**: `poolId` now resolved from course context when null on duel invite; translation chunk query and avatar badge also fixed.
- **German translation "Training"**: Was incorrectly translated as "Ausbildung" — corrected to "Training".
- **RTL/Arabic layout**: Replaced physical CSS properties (`margin-left`, `padding-right`, etc.) with logical equivalents (`margin-inline-start`, `padding-inline-end`) in all learning mode components.
- **PoolService cleanup**: Typed class fields, removed duplicate `NotFoundException` import.
- **LeitnerService**: Documented intentionally empty catch block to suppress false-positive static-analysis warnings.
- **Controller hardening**: Added missing `?string $userId` nullable declarations, `#[UserRateLimit]` on write endpoints, removed deprecated NC API calls.
- **getTablePrefix migrations**: All migrations updated to use `$this->db->getPrefix()` instead of hardcoded `oc_`.
- **i18n**: Added missing German translations for `LeagueTab`, `CourseDetail`, and VirtuProf UI strings. Fixed "Saving..." translation key.

### Changed
- VirtuProf FAQ labels wrap correctly on long strings.
- Question language switcher chrome reduced in size for better inline display.
- Translation import deduplicates answer rows to prevent constraint violations on re-import.
- Pool language visibility threshold relaxed (minimum pool count reduced from 5 to 1).

---

## [2.6.0] - 2026-03-19

### Added

#### Liga-System
- **LeagueTab.vue**: New league standings tab in CourseDetail. Students see their tier, XP, and rank within the course league. Instructors see full standings with promotion/relegation zones.
- **LeagueService.php + LeagueController.php**: Backend for season creation, XP-based ranking, automatic promotion/relegation at season end.
- **2 new DB tables**: `oc_learning_league_seasons` and `oc_learning_league_results` (Migrations 002700 + 002800).
- **League API**: `GET /api/courses/{courseId}/league`, `GET /api/courses/{courseId}/league/season`, season end trigger.

#### VirtuProf — AI Tutor Avatar
- **VirtuProf.vue + VirtuProfAvatar.vue + VirtuProfBubble.vue**: Interactive tutor avatar integrated into all learning modes and App.vue. Provides contextual hints, FAQ answers, and support ticket submission. State managed via `VirtuProfController.php` + `GET/POST /api/virtuprof/state`.
- **Support Tickets**: Students submit support tickets through VirtuProf (Migration 003100, `SupportTicketController.php`). Admin inbox in AdminSettings.vue.
- **VirtuProf Ticket-Routing**: Tickets can be routed to course instructors (subject questions) or admins (technical issues). Category selector in ticket form; `category`, `routing_target_type`, `routing_course_id` stored per ticket.
- **Instructor Requests Tab**: Course instructors see a new "Anfragen" tab in CourseDetail showing tickets routed to them, with inline answer form.
- **Admin Ticket Filter**: Admin support ticket list shows only admin-routed tickets (technical/usage), not course-instructor tickets.
- **VirtuProf Language Toggle**: Switch VirtuProf language independently of the UI locale.

#### Performance-Based Questions (PBQ)
- **4 interactive PBQ subtypes**: `PbqDropdown.vue` (inline dropdown on topology diagram), `PbqPlacement.vue` (drag-to-place), `PbqCli.vue` (simulated CLI), `PbqCable.vue` (cable patching).
- **PbqRenderer.vue**: Orchestrator component routing to the correct subtype, with submit/skip actions.
- **CLI State Machine** (`cliStateMachine.js`): Pure ES module with `DOMAIN_SCHEMAS` and dynamic `getPrompt()` — drives realistic CLI simulation in PbqCli.
- **SVG Topology Renderer** (`NetworkTopologySvg.vue` + `networkTopologyIcons.js`): Renders network diagrams from `topology-config` JSON with DEVICE_ICONS library.
- **Multi-Panel Layout** (`PbqMultiPanel.vue`): Split-panel PBQ layout combining scenario text, topology diagram, and interactive question panel.
- **PbqAuthorTool.vue**: Visual editor for instructors to author PBQ configurations. Live preview via PbqRenderer, clipboard-as-bridge to QuestionForm.
- **DB migration**: `pbq_subtype` (VARCHAR 50) and `pbq_config` (TEXT JSON) columns added to `oc_learning_questions`.
- **ExamMode PBQ support**: PBQ questions sorted first, `PbqRenderer` integrated, `pbqAnswers` state managed, batch submit handles PBQ scoring.
- **JSON import**: `importPbqItem()` handles `pbq` question type in `ImportController`.

#### Instructor Notes
- **Instructor note fields**: `instructor_note` (TEXT) and `note_visible` (BOOLEAN) added to questions (Migration 003200). Instructors toggle note visibility per question.
- **NcNoteCard display**: Instructor notes shown in TrainingMode, LeitnerMode, SwipeMode, and ExamMode when `note_visible` is true.
- **QuestionForm editor**: Textarea for `instructor_note` with `note_visible` toggle checkbox.

#### Mehrsprachigkeit (Content Language)
- **Content language setting**: `content_language` app-level setting to define the default question language.
- **TranslationDialog.vue** (enhanced): Translation workflow now integrated into Training, Leitner, Swipe, Exam, Duel, and SmartQueue — language switcher triggers on-the-fly question/answer translation.
- **Russian translations**: `l10n/ru.js` + `l10n/ru.json` added.

#### Pool & Question Metadata
- **Pool metadata**: `chapter_ref` and `exam_ref` fields added to `oc_learning_pools`. Searchable from PoolList.
- **Question metadata v1**: `difficulty`, `exam_objective` fields added to `oc_learning_questions` (Migration 002900). Used for exam blueprint sampling (30/40/30 difficulty buckets).

#### Instructor Course Controls
- **Dozentensteuerung**: `required` and `enforced` flags + chapter-filter in CourseService (Migration 003000). Instructors restrict which pools/chapters are active per course.
- **`resolveCoursePoolContext()`**: New helper applying chapter-level curriculum scope and per-question pause overrides across all learning modes (Training, Leitner, Swipe, Exam, Duel).
- **Kursregeln Tab**: Instructors enable/disable individual learning modes (Leitner, Swipe, Exam, Duell, Liga) per course; disabled modes hidden from student tab bar.
- **Chapter Heatmap**: Instructor tab showing per-chapter correct-answer rate with color-coded quality badges.
- **Weak Questions Tab**: Instructor tab listing lowest-accuracy questions with per-question pause toggle.
- **Announcements Tab**: Instructors post time-limited course announcements; students see active announcements in their pools tab.
- **Live Prüfungs-Slot**: Instructor opens a supervised exam window (duration + scope mode); students see countdown banner.
- **CourseDetail student tabs**: Replaced generic "Pools" tab with Training|Leitner|Wahr/Falsch|Exam tabs for students.

#### Live-Duell
- **Live-Duell**: Two authenticated users challenge each other to a real-time True/False quiz using short polling (500ms interval).
- **DuelMode.vue**: Join → lobby → question → feedback → results phases; 30-second inactivity timeout (inactive player forfeits).
- **"Duell" navigation tab**: In App.vue for all authenticated users — back button returns to Pools (instructor) or Courses (student).
- **Duel Invites**: Instructors and students invite course members to duels; invite list with accept/decline/cancel actions.
- **6 new API endpoints**: `POST /api/duels`, join, ready, state, answer, rematch.
- **2 new DB tables**: `oc_learning_duel_sessions` and `oc_learning_duel_answers` with scoring matrix (correct+first=+4, both correct=+3/+2, both wrong=−1).

#### ICS Calendar Integration
- **Calendar Token**: Per-user ICS subscription token. `GET /api/v1/user/calendar-token` returns token + URL; `POST /api/v1/user/calendar-token/regenerate` invalidates old token. Stored in NC preferences.
- **Public ICS Feed**: `GET /api/v1/calendar/{token}.ics` — unauthenticated endpoint for calendar subscriptions; token-to-user reverse lookup via `oc_preferences`.
- **Calendar Sync in Personal Settings**: ICS URL field with one-click copy and regenerate button.
- **ICS UID domain fix**: `UID` fields use actual NC hostname instead of literal `@nextcloud`.

#### AI Enhancements
- **AI Explain button**: `POST /api/ai/explain` schedules a text2text task explaining why an answer is correct/incorrect. "Explain this" button appears after answering in LeitnerMode and TrainingMode (only when AI is configured).
- **At-Risk CSV Export**: `GET /api/courses/{courseId}/at-risk/export/csv` — CSV download of at-risk students (Name, Risk Level, Reasons, Accuracy, Last Active). Export button in course progress tab.

#### Other
- **Batch Pool Assignment**: Add-pool modal in CourseDetail supports multi-select (checkboxes) — add multiple pools in one click.

### Fixed
- **Ticket authorization**: `instructorList` endpoint now enforces instructor-of-course check; previously any authenticated user could read course tickets.
- **Instructor ticket answers**: Non-admin instructors can now answer tickets routed to them (previously admin-only).
- **Duel blinking buttons + broken rematch**: UI state machine fix for duel phase transitions.
- **CourseService heatmap/dashboard**: Corrected column names and join order in heatmap and instructor dashboard queries.
- **PostgreSQL selectDistinct bug**: Fixed in CourseService for enrolled-student queries.

### Changed
- **ExportController**: Replaced anonymous class with `DataDownloadResponse` for ICS responses. `buildIcsBody()` shared between authenticated and token-based endpoints.
- **AIService::getTaskStatus()**: Now includes `output` (raw text) alongside `questions` array — needed for explain results.
- **ICS token security**: Token switched from plaintext to HMAC-SHA256 (`base64url(userId).HMAC`); validated with `hash_equals()`.
- **CourseController**: `#[UserRateLimit]` added to all 8 write endpoints (update, destroy, addPool, updatePool, removePool, addMember, removeMember, enroll).
- **DB tables**: Now 17 total (added league_seasons, league_results, duel_sessions, duel_answers, support_tickets, instructor_note columns, PBQ columns, pool/question metadata columns).

---

## [2.5.2] - 2026-03-16

### Added
- **ICS Calendar Feed**: `GET /api/leitner/schedule.ics` — iCal export of all due Leitner items, grouped by pool, for the next 30 days. Compatible with any calendar app (Apple Calendar, Thunderbird, Google Calendar via URL). Overdue items appear as today's events.

### Fixed
- **Dashboard unique student count**: `GET /api/instructor/dashboard` now returns `unique_student_count` via `COUNT(DISTINCT user_id)` — prevents multi-enrollment double-counting.
- **Notification icon absolute URL**: `Notifier.php` wraps `imagePath()` with `getAbsoluteURL()` — fixes icon display in mobile/desktop clients.
- **LeitnerController null safety**: `stats` and `due` endpoints return `{"error":"poolId is required"}` instead of HTTP 500 when called without `poolId`.

## [2.5.1] - 2026-03-12

### Added
- **Exam hotkeys**: In Exam mode, `1-8` selects answer options and `Enter` confirms/advances depending on question type.

### Changed
- **Swipe mode UX**: Improved mobile touch targets (larger answer buttons), clearer start/retry/submission states, and improved next-action button behavior on small screens.
- **Daily Challenge refresh behavior**: Pool list now auto-refreshes completed challenges when the UTC reset countdown reaches zero to avoid stale post-midnight UI state.

## [2.5.0] - 2026-03-11

### Added
- **Daily missions**: mission progress model plus claim endpoint (`GET /api/v1/missions`, `POST /api/v1/missions/{missionKey}/claim`).
- **Mission XP claims table**: Migration `Version002000` adds `learning_user_mission_claims` with one-claim-per-mission-per-day guarantee.
- **Streak freeze tokens**: weekly reset token support in streak calculation (`streak_freeze_tokens`, `last_freeze_reset_week` in `learning_user_stats`).
- **Badge tiers**: new bronze/silver/gold/platinum tiers for session count, mastery count, and streak milestones.
- **Analytics UI updates**: Daily mission cards with claim action and freeze-token visibility.

### Changed
- **Streak handling**: streak computation can bridge one missed day when freeze token is available; token is consumed on activity-side calls.
- **App version**: bumped to `2.5.0`.

## [2.4.0] - 2026-03-11

### Added
- **Exam status endpoint**: `GET /api/training/session/{sessionId}` for authoritative remaining-time/completion state polling.
- **Admin Audit API + UI**: `GET /api/settings/admin/audit` and "Recent Audit Events" block in admin settings.
- **Review workflow API**: `PUT /api/pools/{id}/review` and `PUT /api/questions/{id}/review` with review states `draft|reviewed|published`.
- **Blueprint exam selection**: Exam mode now samples by difficulty buckets (target 30/40/30 easy/medium/hard) with fallback fill.
- **Migration V001900**: New `learning_audit_events` table, review columns on pools/questions, and additional query indexes.
- **Deploy verification helper**: `examples/verify_deploy_integrity.sh` for migration/route integrity checks.
- **E2E scaffold**: Playwright config and initial exam-mode smoke test.
- **Parallel-tab soft-lock (frontend)**: Secondary tabs become read-only while an exam is active in another tab.

### Fixed
- **Duplicate answer race guard**: Added max-result constraints in duplicate-answer checks to reduce write contention under retries.
- **Exam synchronization robustness**: UI now polls server status and transitions cleanly when session is completed remotely.

### Changed
- **App version**: bumped to `2.4.0`.

## [2.3.0] - 2026-03-10

### Added
- **Admin Settings Page**: NC-native settings under Administration > Learning — toggle Daily Challenge globally, set default language, configure max import size (1-10 MB), toggle Gamification (XP/Badges/Streaks)
- **Personal Settings Page**: NC-native settings under Personal > Learning — toggle Daily Challenge per user, set UI language (System/DE/EN), toggle notifications
- **Settings API**: `GET/PUT /api/settings/admin` and `GET/PUT /api/settings/personal` endpoints
- **Gamification Toggle**: XpService, BadgeService, StreakService respect `gamification_enabled` app config
- **Configurable Import Size**: ImportController reads `max_import_size_mb` from app config instead of hardcoded 2 MB

### Fixed
- **i18n Consistency**: Translated all remaining hardcoded English strings — pool creation dates, training question counter, difficulty badges (Easy/Medium/Hard), Leitner box indicator, search result pool names
- **Daily Challenge Global/User Toggle**: UserStateController checks both global (`daily_challenge_enabled`) and per-user (`daily_challenge`) setting before showing challenges

### Changed
- **Webpack**: Multi-entry build with separate bundles for admin-settings and personal-settings
- **info.xml**: Registered AdminSettings, AdminSection, PersonalSettings via `<settings>` block

## [2.2.0] - 2026-03-09

### Fixed
- **Course Pool Access**: Course members and instructors can now access pools assigned to their courses. Previously only pool owners and explicitly shared users had access, causing "Pool not found" errors for enrolled students.

### Changed
- **PoolService**: Extracted `findPoolRow()` helper, added `hasCoursePoolAccess()` fallback in `find()` method
- **5 Services updated**: LeitnerService, PoolService, QuestionService, TrainingService, TranslationService — all `hasPoolAccess()` methods now check course membership as a third access path

### Technical
- 5 changed files, 165 insertions, 12 deletions
- No database migration needed — uses existing `learning_course_pools` and `learning_course_members` tables
- Course pool access grants read-only permission (`permission: 'read'`)

## [2.1.0] - 2026-02-26

### Added
- **Free Text Questions**: New `open` question type — users type free-text answers instead of selecting from choices. Fuzzy matching (case-insensitive, Levenshtein distance ≤2 for short answers, substring matching for long answers)
- **CSV/JSON Export**: Download question pools as CSV or JSON files. Roundtrip-compatible with import — export then re-import produces identical questions
- **ExportController.php**: New controller with `exportCsv()` and `exportJson()` endpoints, `DataDownloadResponse` for browser download
- **XP Streak Multipliers**: Tier-based XP bonuses replace old linear formula — 1.5x at 3-day streak, 2x at 7-day, 3x at 30-day streak
- **XP Multiplier Badge**: Visible multiplier indicator (1.5x / 2x / 3x) in Pool List when streak bonus is active
- **Open Question Import**: CSV format `question,model_answer,open` and JSON `"type": "open"` with single model answer
- **Open Question in all modes**: Training, Leitner, Smart Queue, Exam (textarea + batch submit), Daily Challenge — SwipeMode filters out open questions

### Changed
- **XpService**: `getStreakMultiplier()` and `applyMultiplier()` replace linear `1.0 + (streak * 0.01)` formula
- **LeitnerService**: All XP awards (correct answer, mastery bonus, daily goal) now use streak multiplier via XpService
- **UserStateController**: `state()` response includes `xp_multiplier` field; `answerChallenge()` applies streak multiplier to challenge XP
- **QuestionForm.vue**: New "Free text" answer type option with model answer textarea
- **QuestionList.vue**: "Freitext" badge for open questions, model answer display, Export CSV/JSON dropdown
- **ImportDialog.vue**: Help text updated with open-question format examples for both CSV and JSON
- **SwipeMode.vue**: Filters out open questions (not compatible with swipe/tap interaction)
- **routes.php**: 2 new export routes (71 total)

### Technical
- 1 new file (`ExportController.php`), 22 changed files
- No database migration needed — `question_type` VARCHAR(20) already supports `open`, `answer_ids` TEXT stores JSON
- `QuestionService::isOpenAnswerCorrect()` static helper used by TrainingService, LeitnerService, and UserStateController
- Rate limit on export endpoints: 10 requests per 60 seconds

## [2.0.0] - 2026-02-26

### Added
- **Role-Based Navigation**: Students start at Courses view (no Pools tab), instructors keep both tabs. App title simplified to "Lernen" for students
- **Onboarding Hint System**: 7 dismissible info cards (localStorage-based) explaining Smart Queue, Leitner boxes, Daily Goal, Daily Challenge, and welcome messages for both roles
- **hintMixin.js**: Reusable Vue mixin for localStorage-backed hint dismiss/check across all components
- **Mode Descriptions**: One-line explanation shown below the active mode selector (Training, Leitner, Wahr/Falsch, Exam, Stats, Manage)
- **Pool-from-Course Navigation**: "Back to Course" button when opening a pool from course context (instead of losing context by switching to Pools view)

### Changed
- **App.vue**: Mode selector filtered by role — students see only Train/Leitner/Wahr-Falsch/Exam (no Stats, no Manage)
- **PoolList.vue**: Create Pool button, Share/Edit/Delete actions hidden for students. Better empty state text
- **CourseList.vue**: Student empty state now explains that the instructor enrolls them
- **LeitnerMode.vue**: Box labels improved — "Neu — taeglich wiederholen", "Lernphase — nach 1 Tag", "Bekannt — nach 3 Tagen", "Gut — nach 7 Tagen", "Gemeistert — nach 14 Tagen"
- **SmartQueue.vue**: Better empty state ("Open a pool and start the Leitner system"), ready state shows priority sorting info
- **PoolList.vue**: "Jetzt Lernen" → "Start learning", "Trouble Spots" → "Trouble spots" (consistency)
- **de.json**: ~60 new German translation keys for all hints, mode descriptions, empty states, and v1.8/v1.9 UI strings

## [1.9.0] - 2026-02-26

### Added
- **AI Question Generator**: Paste text (lecture notes, textbook excerpts) and let AI generate multiple-choice questions. Three-step workflow: input → AI generation → editable preview → bulk import into pool
- **AIService.php**: NC TaskProcessing API (NC 30+) with TextProcessing fallback (NC 29) — runtime detection, no app-level API key management
- **AIController.php**: 4 new endpoints — `GET /api/ai/available`, `POST /api/ai/generate`, `GET /api/ai/status/{taskId}`, `POST /api/ai/import/{taskId}`
- **AIGenerator.vue**: Full wizard with textarea input, question count slider (5-30), language selector, polling progress, editable preview with select/deselect all, inline editing of questions and answers
- **At-Risk Early Warning**: Instructors see which students are falling behind on the Course Progress tab. Rule-based risk scoring with 5 weighted signals (inactivity >7d, accuracy <50%, box-1 stall >60%, lost streak, <3 sessions in 14d)
- **At-Risk API**: `GET /api/courses/{courseId}/at-risk` — returns students with risk_level (high/medium), risk_reasons array, last_active, accuracy
- **Remediation Queue**: Focused practice on hardest questions (≥3 wrong answers, <30% accuracy, box ≤2). "Trouble Spots" button on Pool List with item count
- **Remediation API**: `GET /api/leitner/remediation` (items), `GET /api/leitner/remediation/count` (lightweight count)
- **Daily Challenge**: One random question per day from user's pools with +15 XP bonus for correct answers. Deterministic selection via `crc32(userId + date)` — same question per user per day
- **Daily Challenge API**: `GET /api/v1/daily-challenge`, `POST /api/v1/daily-challenge/answer`
- **Migration V001600**: Adds `last_challenge_date` (VARCHAR 10) and `last_challenge_correct` (BOOLEAN) to `learning_user_stats`

### Changed
- **QuestionList.vue**: "Generate with AI" button visible when AI provider is configured (checks `/api/ai/available`)
- **PoolList.vue**: "Trouble Spots" button (orange, warning style) and inline Daily Challenge card with answer submission
- **SmartQueue.vue**: New `mode` prop (`queue` | `remediation`) with conditional API endpoint, titles, and empty states
- **App.vue**: Wires `openRemediation` event from PoolList to SmartQueue with `mode="remediation"`, new `smartQueueMode` state
- **CourseDetail.vue**: At-Risk section on Progress tab — collapsible card grid with risk badges and reason tags
- **routes.php**: 9 new routes (ai: 4, leitner: 2, user_state: 2, course: 1) — 69 total

### Security
- **AI Rate Limits**: `generate` endpoint limited to 5/min, `import` limited to 10/min
- **AI Input Validation**: Text length 50-50000 chars, word count capped at 3000 for LLM input
- **AI User Isolation**: Task status checks verify `userId` matches task owner
- **At-Risk Access Control**: Endpoint restricted to course instructors via `validateInstructor()`

## [1.8.0] - 2026-02-26

### Added
- **Smart Queue**: Cross-pool "Jetzt Lernen" button — fetches all due Leitner cards across every pool, sorted by box (lowest first) then overdue time. One click to review everything
- **Smart Queue API**: `GET /api/leitner/queue` (items) and `GET /api/leitner/queue/count` (lightweight count for button badge)
- **SmartQueue.vue**: New review component with pool name badges, progress bar, per-pool result breakdown
- **Daily Goal**: Configurable daily review target (default: 20 cards) with circular SVG progress ring on Pool list
- **Daily Goal API**: `PUT /api/v1/user/settings` for persistent goal setting (5-200 range), `daily_progress` block in user state endpoint
- **Daily Goal XP Bonus**: +10 XP awarded when daily goal is reached for the first time each day
- **Level-Up Celebration**: Animated overlay when user levels up — star zoom, golden glow, auto-dismiss after 2.5s
- **LevelUpOverlay.vue**: New component with `prefers-reduced-motion` support, integrated into TrainingMode, LeitnerMode, SmartQueue
- **Level detection in responses**: `level_before`/`level_after` returned by `answerQuestion()` and `completeSession()`
- **Migration V001500**: Adds `daily_goal` column to `learning_user_stats`

### Changed
- **PoolList.vue**: Smart Queue button and Daily Goal ring displayed above search bar
- **UserStateController**: `state()` now includes `daily_progress` with `cards_reviewed_today`, `daily_goal`, `goal_reached`, `sessions_today`
- **routes.php**: 3 new routes (queue, queueCount, updateSettings) — 57 total

## [1.7.0] - 2026-02-26

### Added
- **Instructor Intelligence**: Three new features that make the instructor view useful
- **Progress Table Enhancement**: XP, Level, Last Active columns with sortable headers and display names — replaces N+1 queries with batch aggregation
- **Course Leaderboard**: New `GET /api/courses/{courseId}/leaderboard` endpoint with privacy-aware responses (students see limited fields, instructors see full data)
- **Student Detail View**: New `GET /api/courses/{courseId}/students/{studentId}` endpoint — XP, badges, streak, Leitner boxes per pool, recent sessions (instructor-only)
- **StudentDetail.vue**: New component with XP bar, badge grid, Leitner box visualization, session history
- **Leaderboard Tab**: Visible for both instructors and students; ranked by XP with medal indicators for top 3
- **Display Names**: All course views now show Nextcloud display names instead of raw user IDs (privacy improvement)
- **Composite DB Indices**: Migration V001400 adds `(user_id, pool_id, box)`, `(user_id, pool_id, completed_at)`, `(course_id, role)` for new query patterns
- **Utility functions**: `src/format.js` with `formatXp()` and `formatRelativeDateString()` used across all course components

### Changed
- **CourseService**: Refactored `getCourseProgress()` from N×4 queries per student per pool to 4 batch queries total — O(students × pools) → O(4)
- **CourseDetail.vue**: Tab selector now visible for students too (Pools + Leaderboard); instructor tabs expanded to 4 (+ Leaderboard)
- **App.vue**: Added `selectedStudent` state for drill-down navigation from leaderboard/progress to student detail

### Security
- **IDOR Protection**: `studentDetail()` explicitly verifies requesting user is instructor of the specific course
- **Privacy**: Student leaderboard view strips sensitive fields (streak, sessions, last_activity_date)
- **Rate Limits**: New endpoints have `UserRateLimit(30/60s)` to prevent scraping

## [1.6.0] - 2026-02-26

### Added
- **ConsistencyCheckJob**: Daily background job that reconciles `learning_user_stats` against source-of-truth tables — self-healing for XP, level, sessions, mastered counts, and streaks
- **Composite Leitner indices**: `(user_id, box)` and `(user_id, next_review)` on `learning_leitner_items` for faster aggregations and due-question queries (Migration Version001300)

### Fixed
- **HIGH**: `LeitnerService::answerQuestion()` now wraps box update, stats update, XP increment, and badge award in a single DB transaction — prevents partial writes on crashes
- **HIGH**: Optimistic concurrency control on Leitner item update (`WHERE box = :oldBox AND correct_count = :old AND incorrect_count = :old`) — detects and rejects concurrent modifications including Box-5→5 lost updates
- **HIGH**: Box-5 mastery bonus (+25 XP, +1 mastered, badge check) now only awarded on actual promotion (Box <5→5), not on repeated correct answers in Box 5 — prevents XP/stats inflation
- **HIGH**: Badge notifications and Activity events now dispatched after transaction commit — prevents ghost notifications on rollback
- **MEDIUM**: Demotion fallback (`updateUserStats()`) moved after Leitner item update — recalc now sees correct box value instead of overcounting
- **MEDIUM**: `syncLevel()` deferred to after transaction commit — eliminates lock contention under concurrent reviews
- **MEDIUM**: Cache invalidation moved after transaction commit (was inside write sequence, could serve stale data on rollback)
- **LOW**: Multi-select answer validation uses batch `IN` query instead of N+1 per-answer queries

### Performance
- Leitner box aggregations (stats, mastery counts) use composite index instead of full table scan
- Due-question queries benefit from `(user_id, next_review)` index — faster Leitner review loading
- ConsistencyCheckJob processes max 500 users per run, oldest-updated first — all users eventually reconciled
- ConsistencyCheckJob logs progress and catches per-user errors without aborting the batch

## [1.5.0] - 2026-02-26

### Added
- **Consolidated User State API**: `GET /api/v1/user/state` — single endpoint replaces 4 separate calls (XP, streak, badges, progress)
- **Denormalized `learning_user_stats` table**: O(1) reads for XP, level, streak, sessions, mastered counts (Migration Version001200)
- **Background Notification Job**: `NotificationJob` (TimedJob every 4h) replaces widget-triggered notifications
- **Activity-App Integration**: Badge unlock events appear in Nextcloud Activity stream with toggle in Activity settings
- **Timezone-aware badges**: Night Owl and Early Bird badges respect user's Nextcloud timezone setting
- **XpService**: Dedicated service for XP calculation, session XP increment, level computation
- **Response caching**: User state endpoint cached for 30s per user via ICacheFactory
- **Composite index** on `learning_sessions(user_id, completed_at)` for faster XP/streak queries
- **`time_limit_seconds` column** on `learning_sessions` for Speed Demon badge support

### Changed
- **BadgeService** refactored from 430 to ~200 lines — XP/streak methods extracted to XpService
- **Dashboard Widget** is now pure read-only (~140 lines) — no longer sends notifications as side-effect
- **AnalyticsDashboard.vue**: 4 API calls consolidated to 1, with fallback to legacy endpoints for rolling deploys
- **countUp.js**: Respects `prefers-reduced-motion` — immediately shows final value without animation
- **BadgeUnlock.vue**: Added `aria-live="polite"` region for screenreader announcements
- **LeitnerService**: Box-5 promotion updates denormalized `total_mastered` counter
- **TrainingService**: Session completion updates denormalized stats via XpService

### Fixed
- **HIGH**: Leitner XP now synced to `learning_user_stats` — correct answers award 5 XP, Box-5 mastery awards 25 XP bonus
- **HIGH**: Race condition in stats UPSERT — all INSERT paths wrapped in `UniqueConstraintViolationException` catch with UPDATE retry
- **HIGH**: SQL injection in `incrementSessionXp` — `$currentStreak` now uses `createNamedParameter()` instead of string concatenation
- **HIGH**: NotificationJob memory exhaustion — `fetchAll()` replaced with streaming `fetch()` loop; N+1 due-count queries replaced with single batch query
- **HIGH**: Level-race in XpService — stale `getTotalXpFromStats()` read eliminated; `syncLevel()` is monotonic (`AND current_level < :newLevel`) to prevent concurrent stale-level overwrites
- **HIGH**: Stats INSERT fallback uses `updateUserStats()` full recalc — preserves historical XP, sessions, and mastered counts for first-write users
- **HIGH**: `total_mastered` demotion — Box 5→1 transition now decrements `total_mastered` counter with `updateUserStats()` fallback for missing stats rows
- **MEDIUM**: User state cache invalidated on every Leitner answer (not just correct), after share-badge awards, and at END of `completeSession()` (after all badge/streak writes)
- **MEDIUM**: Migration backfill is per-step idempotent — each INSERT...SELECT skips existing users via `NOT IN` clause (safe for partial re-runs)
- **MEDIUM**: Migration backfill includes Leitner-only users (no completed sessions but have reviewed cards)
- **MEDIUM**: Frontend fallback triggers on any error (not just 404) for rolling-deploy resilience
- **LOW**: Removed dead `$totalMastered` variable in LeitnerService (computed but never used)

### Performance
- Dashboard load: 4 XHR → 1 XHR for gamification data
- XP calculation: O(n) SQL aggregate → O(1) stats table read
- Notifications: synchronous widget side-effect → async background job
- NotificationJob: filters to users active in last 30 days (skips dormant accounts on large instances)

## [1.4.0] - 2026-02-25

### Added
- **Achievements / Badges**: 14 badges across 6 categories (sessions, performance, mastery, streak, social, fun)
- **XP & Levels**: Experience points calculated from sessions, Leitner reviews, accuracy bonuses, and streak multiplier
- **Badge Unlock Overlay**: Animated full-screen overlay with confetti when earning a badge
- **Analytics Dashboard**: Achievements grid with earned/locked status, badge progress bars, XP level bar
- **Session Juice**: Animated score count-up (countUp.js), Personal Best detection, improvement vs. average display
- **XP display**: "+X XP" shown on all results screens (Training, Exam, Swipe, Leitner)
- **Nextcloud Notifications**: Badge unlock notifications, streak-at-risk warnings, due card reminders
- **Badge progress tracking**: API endpoint showing progress towards unearned badges
- New DB table `learning_user_badges` (Migration Version001100)
- 2 new API endpoints: `GET /api/badges`, `GET /api/badges/progress`

### Changed
- Training complete response now includes `newly_earned_badges`, `xp_earned`, `is_personal_best`, `improvement`, `average_accuracy`
- Leitner answer response now includes `newly_earned_badges` when card reaches Box 5
- Share creation now triggers badge check for "Sharing is Caring"
- Streak endpoint now triggers streak badge checks
- Dashboard widget sends streak warning and due reminder notifications

## [1.3.4] - 2026-02-19

### Security
- **CRITICAL**: Close training-session oracle — startSession(exam) auto-completes open training sessions on same pool
- **CRITICAL**: Defense-in-depth in submitAnswer/submitBatch — suppress correct_answer fields via cross-session check
- **HIGH**: Strip explanation field from Question API during active exam to prevent indirect answer leakage
- Rate-limits on ShareController and TranslationController write endpoints

### Fixed
- Leitner feedback shows hint when correct answers are suppressed during active exam

## [1.3.3] - 2026-02-19

### Fixed
- **MEDIUM**: Two-step confirmation when adding pools to courses — select then confirm to prevent accidental bulk-adds
- Highlighted pool selection in CourseDetail pool-add modal

## [1.3.2] - 2026-02-19

### Security
- **CRITICAL**: Strip `is_correct` from Question read APIs during active exam session (hasActiveExamOnPool guard)
- **HIGH**: Suppress Leitner correct answer details during active exam
- Rate-limits on Pool, Question, Image, Course create endpoints

### Fixed
- **MEDIUM**: answer_id nullable migration for multi-select on fresh install
- **MEDIUM**: getSessionReview ArgumentCountError on idempotent exam completion
- **MEDIUM**: Pool delete IDOR — ownership check before deleting related course_pools
- **MEDIUM**: is_correct boolean coercion using `filter_var`
- **LOW**: TrainingMode progress divide-by-zero guard

### Removed
- Pool.visibility dead code from jsonSerialize()

## [1.3.1] - 2026-02-19

### Security
- **CRITICAL**: Exam answer oracle prevention — session mode system blocks cheating via training API
- **HIGH**: Rate-limits on all write endpoints (Pool 30/60s, Question 60/60s, Import 5/60s, Training 120/60s, Leitner 120/60s, Share 20/60s)
- **HIGH**: Hard cap of 200 answers per submitBatch with session validation
- **MEDIUM**: Share user existence check and self-share prevention
- **MEDIUM**: Import body size limit (2 MB) and strict boolean coercion

### Added
- Multi-select question support across all training modes (Training, Leitner, Exam, Swipe)
- Dynamic answer fields (2-8) in QuestionForm with add/remove buttons

### UX/A11y
- Keyboard-accessible exam cards with tabindex, role=button, keydown handlers
- Keyboard support and 40px touch targets on exam nav-dots
- Replace native confirm/alert with NcDialog + NcNoteCard patterns
- Leitner due banner replaced with explicit NcButton

## [1.2.5] - 2026-02-18

### Fixed
- **HIGH**: PostgreSQL boolean cast in TrainingService — `filter_var` instead of `(bool)` cast
- **HIGH**: Leitner server-side answer validation instead of trusting client `is_correct`
- **MEDIUM**: FK constraints migration for course_pools/course_members with ON DELETE CASCADE
- **MEDIUM**: JSON import enforces exactly 1 correct answer per question
- **MEDIUM**: CourseDetail handles progress response format correctly
- **MEDIUM**: QuestionList pagination (50/page) with backend support
- **LOW**: Delete endpoints return 204 No Content consistently

### Added
- Snake timer SVG border animation in ExamMode with 3 color phases and pulse effect

## [1.2.4] - 2026-02-16

### Fixed
- **HIGH**: ExamMode batch submit — new `/api/training/submitBatch` endpoint replaces sequential per-question HTTP requests with a single batch request
- **MEDIUM**: Question validation enforces exactly one correct answer (was: allowed multiple)
- **MEDIUM**: UNIQUE constraint on `pool_shares(pool_id, shared_with, share_type)` prevents duplicate shares
- **MEDIUM**: Pool deletion now cleans up orphan `course_pools` records
- **LOW**: Analytics `recorded_at` timestamp now set on record creation

### Technical
- 52 API endpoints (up from 51), new migration V600

## [1.2.3] - 2026-02-16

### Fixed
- **HIGH**: JSON import orphan questions — answers validated before question creation (no more orphan questions on empty answer text)
- **HIGH**: Course deletion cleanup — `course_pools` and `course_members` now explicitly deleted before course record
- **HIGH**: Student progress access — students can now view their own course progress (not just instructors)
- **MEDIUM**: N+1 query in QuestionService — batch-loads answers with `WHERE question_id IN (...)` instead of per-question queries
- **MEDIUM**: CSV import false positive correct-index — numeric values now checked against actual answer count range
- **MEDIUM**: addMember user validation — `IUserManager::userExists()` check prevents adding non-existent users to courses

## [1.2.2] - 2026-02-16

### Fixed
- **HIGH**: Schema drift — `image_path` and `lang` columns missing from questions table in Migration V200
- **HIGH**: Instructor Dashboard unreachable — added Course List / Dashboard sub-navigation for instructors
- **MEDIUM**: CSV import rejected correct_answer index 7-8 (limit was 6, now matches max 8 answers)
- **MEDIUM**: JSON import accepted empty answer texts — now validates and rejects
- **MEDIUM**: Course-to-Pool navigation assumed owner permissions on error — now defaults to read-only
- **MEDIUM**: ShareController leaked exception messages to client — now returns generic errors
- **LOW**: QuestionForm only loaded questions with exactly 4 answers — now handles 2-8 answers
- **LOW**: DELETE endpoints returned 204 with response body — changed to 200
- **LOW**: Added `@nextcloud/l10n` as explicit dependency in package.json

## [1.2.1] - 2026-02-16

### Fixed
- **CRITICAL**: Schema drift — 4 tables missing from migrations (pool_shares, question_translations, answer_translations, analytics). New migration V350 created
- **CRITICAL**: Migration 400 hardcoded `oc_` table prefix — now uses dynamic `$this->db->getPrefix()`
- **CRITICAL**: Migration 400 index name mismatch (`learn_ua_session_question_uniq` → `learn_ua_sq_uniq`)
- **HIGH**: ExamMode scoring — server-side question limiting instead of client-side slicing
- **HIGH**: addPool IDOR — ownership/share check before adding pool to course
- **HIGH**: Course progress frontend/backend data format mismatch
- **HIGH**: "Add Pool" modal empty — merges own + shared pools
- **MEDIUM**: setImagePath now allows shared-pool editors (not just owner)
- **MEDIUM**: QuestionList poolId watcher — reloads on prop change
- **MEDIUM**: Pool search includes shared pools
- **MEDIUM**: ShareService rejects group shares (not yet implemented)
- **MEDIUM**: ImageController delete order — DB reference cleared before file deletion
- **MEDIUM**: Enroll group-check reordered — membership check first
- **LOW**: Enroll returns 403 for group authorization errors (was 400)
- **LOW**: LeitnerService N+1 — batch query for answers
- **LOW**: CourseService.findAll N+1 — batch pool/member counts

## [1.2.0] - 2026-02-15

### Added
- **Course Management** — Instructors can create courses, assign question pools, enroll students, and track progress (15 new API endpoints)
- **Instructor Dashboard** — Overview of all courses with enrollment stats and student progress
- **Role System** — Automatic instructor/student detection based on Nextcloud group membership
- **Exam Mode** — Timed exams with configurable question count and strict scoring
- **Swipe Mode** — Touch-friendly swipe-based flashcard review (mobile-optimized)
- **Analytics Dashboard** — Detailed per-pool statistics with accuracy trends and study history
- **Question Search** — Full-text search across all question pools
- **Multi-Language Support** — Translate questions and answers into any language (6 translation endpoints)
- **Language Filter** — Filter questions by translation language during training

### Changed
- **UI Overhaul** — Centered layout, wider grids, consistent spacing, @nextcloud/vue components throughout
- **PoolList** — Redesigned with card layout, search bar, and better empty states
- **TrainingMode** — Streamlined answer flow, clearer score display
- **LeitnerMode** — Simplified box visualization, improved due-card handling
- **ImportDialog** — Cleaner preview table, better error messages
- **ShareDialog** — Autocomplete user search, permission badges
- **QuestionForm** — Inline answer editing, drag reorder

### Fixed
- Training sessions now include answers per question (not just question IDs)
- Image upload service handles missing files gracefully
- Leitner answer endpoint validates pool access

### Security
- 12 Codex audit findings resolved (input validation, access control, error handling)
- All course endpoints enforce ownership/enrollment checks
- Translation endpoints verify pool access before allowing modifications

### Technical
- 51 API endpoints (up from 35), 13 database tables (up from 10)
- 2 new database migrations (course tables, question search index)
- 6 new Vue components: CourseList, CourseDetail, InstructorDashboard, ExamMode, SwipeMode, AnalyticsDashboard
- 4 new PHP services: CourseService, RoleService + enhanced QuestionService, TrainingService

## [1.0.0] - 2026-02-13

### Added
- **Pool Management** — Create, edit, delete question pools with descriptions
- **Multiple Choice Questions** — Questions with 2-6 answer options, explanations, difficulty levels
- **Training Mode** — Quiz sessions with immediate feedback, score tracking
- **Leitner Spaced Repetition** — 5-box system with intervals (instant, 1 day, 3 days, 7 days, 14 days)
- **Leitner Dashboard** — Box visualization, due question counts, mastery stats, accuracy tracking
- **Pool Sharing** — Share pools with users (read or edit permissions)
- **CSV Import** — Bulk import questions from CSV (flexible format, header detection)
- **JSON Import** — Bulk import questions from JSON files
- **Dashboard Widget** — Nextcloud Dashboard widget showing due questions per pool
- **Mobile Responsive** — Touch-friendly design with responsive breakpoints
- **Error Handling** — Error banners with retry, loading/empty states throughout
- **Session History** — Training session tracking with completion stats
- **Analytics** — Per-pool analytics with JSON metrics

### Security
- All queries parameterized (QBMapper)
- Share-aware access control on all endpoints
- Session ownership verification on training submissions
- Pool access checks on Leitner operations
- Translation endpoint access control

### Technical
- Nextcloud 29-31 compatible
- PHP 8.1+ required
- PostgreSQL 13+ or MySQL 8+
- Vue 2.7 frontend with @nextcloud/vue components
- 35 API endpoints, 10 database tables
- 3 database migrations
