# Release notes — 1.0.11

- An import no longer stops with "The restore precheck failed for this backup" when Moodle's
  restore precheck reports only warnings, as it often does for a backup made on another site or
  Moodle version. The import goes ahead, and the result page shows the teacher the warnings. A
  precheck error still stops the import, with the error in the debugging information only.
  Thanks to Loïc Tréhin (@LoicTrehin) for the report and the suggested fix (#5).
- The warnings keep Moodle's own formatting (some contain bold text) and are passed through the
  HTML cleaner, because their values come from the backup file.
- On Moodle 5.3, a failed course import now removes the half-made course again. Moodle 5.3 refuses
  to delete a course while a restore into it looks unfinished, and a failed restore was left
  looking unfinished, so the hidden, partly imported course stayed behind.

No database or capability changes.
