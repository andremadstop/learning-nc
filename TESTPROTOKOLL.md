# Test protocol: manual checks

Checks that no automated gate covers, run by hand before a release on a throwaway instance
(`scripts/screenshots/run.sh up`, the URL and passwords are in `scripts/screenshots/out/instance.env`)
and, where marked, on NC 35 as well. The automated gates are described in [TESTING.md](TESTING.md).
Fill in the result column per release (✓ / ✗ with a note / – not run).

## Notices (course type "notice")

Setup: one instructor, three learners (A, B, C), a group G with B and C. Gamification, AI and
Leitner off. One run in German, one in Arabic (right to left), one at 390 px width.

| # | Step | Expected | Result |
|---|---|---|---|
| N1 | **+ Create Course**, type **Notice**, deadline 10 days | The dialog shows "Due for people assigned today" with the date in 10 days. The new course has the **Notice** badge and only the tabs **Notice** and **Assignment & report** (learners: **Notice** only). Under Assignment & report the co-instructor block offers no role choice and no group, and lists no learners. | |
| N2 | Upload a PDF and a Markdown file; upload a `.docx`; upload a file named like an existing one | PDF and Markdown appear as version 1. `.docx` and the duplicate name are refused with a message, nothing is stored. | |
| N3 | Assign A directly and group G, before publishing | The report says "Not published yet". A, B and C do not see the notice. | |
| N4 | **Publish** | A, B and C see the notice with "Please confirm by …" and get a notification with the beginning of the text. The activity e-mail (NC 33 and NC 35) shows the title and the due date (the text excerpt is only in the bell and the activity stream). | |
| N5 | As A: try to confirm before opening; then **Open document**, confirm | Confirm stays locked with the hint until the document was opened; after confirming, the report shows A as "Confirmed on time". | |
| N6 | `occ group:removeuser G C` | Within 15 minutes (or at once after **Sync now**) C is "Left" with "left the group". C's open and confirmation stay in the report. | |
| N7 | **Upload new version** of the PDF; then upload the same bytes again | A is open again with a new deadline and must open and confirm again. The same bytes offer "ask everyone to confirm again". | |
| N8 | Edit the Markdown file directly in Files | After the next sync the version list shows a new version "changed in Files"; learners must confirm again. | |
| N9 | **Remind** twice in a row | The first sends reminders to people with something open; the second says when reminding is possible again. | |
| N10 | **Export as CSV** and **Export as PDF** with the status filter "Open" and "Overdue" ticked | Both contain only the filtered rows; the PDF names both states. The CSV opens in a spreadsheet without formulas being run. The PDF footer shows the CSV's sha256 and the audit chain head. Arabic and Chinese names are readable in the PDF. | |
| N11 | As learner A: open the export URL of the report | 403, no file. | |
| N12 | `occ learning:notices:verify <id>` | Exit 0, "is consistent". After N8 before the sync: exit 0 with a warning about the changed file. | |
| N13 | In the database, add one second to a `due_at` of `learning_notice_dues`, run N12 again, then undo it | Exit 1 naming that round; after undoing, exit 0. | |
| N14 | Delete learner A's account | A's rows disappear from the report; `occ learning:audit:verify` still says the chain is intact. | |
| N15 | 390 px width and Arabic | The notice, the report table and the assignment search can be used without horizontal scrolling of the page; texts run right to left. | |
| N16 | Disable learner B's account, then open the report with every status ticked; untick "Account disabled" and "Left" | First B has the badge "Account disabled" and C (left in N6) "Left"; after the two clicks both are gone and the button says "4 of 6 selected". Enable B again afterwards. | |
