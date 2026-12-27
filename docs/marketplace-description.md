# Moodle Marketplace: English description

Text for the description fields of the plugin page on
https://marketplace.moodle.com (review issue #14). This file is not part of the
installation package.

---

## Short description (summary field, if separate)

Bulk-schedule exam quizzes from a spreadsheet: dates, duration, access
codes and Safe Exam Browser settings for dozens of quizzes in one upload.

## Full description

Soft manager turns exam scheduling from a one-quiz-at-a-time chore into a
single spreadsheet upload. Upload a CSV or Excel planning file, preview and
correct it in an editable table, then apply it in one click to program the
opening/closing dates, duration, access code and Safe Exam Browser exit
code of every quiz listed — across as many courses as the file contains.

**Exam programming**
- Drag-and-drop CSV/XLSX/XLS upload, with a downloadable template.
- Manual entry without a file: add one or several rows directly in the table.
- Row selection to set the same dates, duration or codes on several exams, or
  to duplicate or delete them.
- Optional duration: leave it empty to keep the current time limit of the quiz.
- Editable preview table with live validation before anything is saved.
- Quiz picker limited to the course's own active quizzes (no duplicates,
  no recycle-bin entries).
- Per-row control over the access code and the Safe Exam Browser exit code:
  generate, keep, or disable.
- Optional code sharing: quizzes in the same course opening at the same
  date/time can share one access code and one SEB code, or each get their
  own.
- A post-programming lock keeps a finished batch read-only until a new
  file is uploaded or a new manual entry is started, preventing accidental re-programming.
- Automatically un-hides the quiz activity and its section if needed.
- CSV, Excel and log exports of every programmed batch.

**Dashboard**
Programmed exams, rooms and supervisors in use, exams scheduled today,
total questions across every scheduled quiz, students enrolled in the
targeted courses, average participants and participation rate per test,
and average attempt duration — with a chart.

**Also included**
- A bulk activity/section availability-restriction planner (by date, grade,
  user profile field, or a combined set), with its own CSV/XLSX bulk mode and
  manual entry.
- An interactive calendar of every scheduled exam with room/supervisor
  conflict detection.
- A filterable, paginated scheduling history (access codes are never shown
  in this view).
- A room/supervisor conflict report and a summary of the exam sessions.
- A quick-access link in Moodle's primary navigation for managers and
  administrators.

**Requirements**
Moodle 3.9 or later, with the core Quiz activity. Safe Exam Browser settings
use the core SEB quiz access rule. No external service, account or paid
subscription is needed. The interface is available in English and French.

**Data and privacy**
The plugin only changes the quiz fields it is asked to program, and keeps its
scheduling records in its own database table. It implements Moodle's Privacy
API: the id of the user who last programmed an exam is stored, exported and
deleted on request. No data leaves the Moodle site.

## Suggested tags / categories

Quiz, Assessment, Scheduling, Bulk actions, Safe Exam Browser, Reporting

## Suggested maturity / support text

Actively maintained. Issues and contributions:
https://github.com/kamaous/moodle-local_exammanager
