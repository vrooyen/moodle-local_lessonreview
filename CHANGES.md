# Changelog

## 1.1.2 (2026120902)


Security and bug-fix release. Upgrade from 1.0 is a normal plugin upgrade; no database changes.

### Security

- **Review page can no longer be opened during a retake.** Previously the buttons were hidden while an attempt was in progress, but `review.php` accepted any `retry` from the URL. A student could open an earlier attempt in another tab mid-retake and see which answers were marked correct. They could also open the attempt they were in the middle of. `review.php` now enforces the same rules as the buttons: no review while an attempt is in progress, and only finished attempts (`0 <= retry < finished attempts`) can be opened. Other requests get a clear error that links back to the lesson.
- **Lesson access rules are now respected.** The review page and buttons honour the lesson's open and close dates (including user and group overrides), its password and its dependency conditions, using core mod_lesson's own checks. If the lesson is restricted, the review page redirects to the lesson, which explains why (or asks for the password). The buttons are also no longer added to the lesson's "not available", password and dependency screens.
  - Behaviour change: after the lesson's close date, review is no longer available. This matches core Lesson.
- **No more SQL built by string joining.** The essay max-score query that concatenated `pageid` into SQL has been removed. The score now comes from answer data already loaded through the database API.
- **Safe JavaScript output.** The button labels and URLs were inserted into inline JavaScript with `addslashes()`, which doesn't protect against line breaks or `</script>`. All values are now passed through `json_encode()` with the HEX_* flags.
- Student-entered text (matching selections, short/numerical answers, essays) is always escaped or cleaned. Teacher-authored content is formatted the same way core mod_lesson formats it.

### Bug fixes

- **Fatal error fixed.** The misspelled `get_strign()` call crashed the review page for lessons with no recorded activity and no first page.
- **Button and review page now agree.** Both use a single shared class, `\local_lessonreview\local\review_access`, for completion, attempt counting and permissions. Before, with completion off, content-only lessons showed the button, but clicking it failed with "You must complete all required conditions". Without activity completion, "completed" now means the student reached the end of the lesson at least once (a grade record or a completed lesson timer).
- **Completion "view" no longer exposes an attempt in progress.** With completion set to "view", a student partway through their first attempt used to get a Review button for that same attempt.
- **Essay grades are always shown once graded.** Before, the score only appeared when the teacher also wrote feedback, so essays graded without comments showed nothing. The "out of" maximum now matches core's essay grading screen (the page score with custom scoring, otherwise 1). The previous "undefined `$maxscore`" warning is gone.
- **Unreadable essay data** is detected (`unserialize_object()` plus a property check) and shows a warning. Before, it fell through to "Your essay will be graded by your teacher".
- **Embedded videos and iframes in lesson pages now display.** Page contents are formatted with the module context and `noclean`/`overflowdiv`, as core does. Before, cleaning stripped them.
- **Works on all supported databases.** The `UNION` query over the `useranswer` text column (which fails on Oracle) has been replaced with simple per-table queries combined in PHP.
- **Matching questions:**
  - Pairs are now read the same way core stores them: all answers with a response, after the two jump records. Distractors keep their position, so later pairs no longer shift by one.
  - Responses that contain a comma are reconstructed correctly.
  - Answer text keeps its formatting (images, maths filters).
- **Multiple-choice and true/false answers** keep their formatting and embedded files. Before, HTML was stripped. Answers are only looked up within the question's own page.
- **Path through the lesson.** Every visit to a content page is now shown, in order. Each question appears once, at its first visit, with the final answer and the number of tries (when more than one). Before, only the last visit per page was shown, so branching paths were out of order.
- **Failed completion is now configurable.** A new admin setting, *Allow review after a failed completion* (off by default, which keeps 1.0 behaviour), lets students whose completion state is "complete, failed" review their attempts.
- **Version requirement fixed.** `requires` now matches the README (Moodle 5.0, `2025041400`). Before, it required 5.2 (`2026042000`), which blocked installs on 5.0 and 5.1.

### Other changes

- Added `classes/local/review_access.php` (access rules) and `classes/local/attempt_formatter.php` (answer rendering). `review.php` and the hook are now thin wrappers around them.
- The hook exits as early as possible on pages that aren't lessons, and for guests or when review is off. It no longer runs its own `UNION` query.
- The "Attempt n" button label is now a language string (`reviewattempt`), so it can be translated.
- Removed `<br/>` from the `youranswer` string. Layout is now done in markup.
- New strings: `allowfailedreview`, `allowfailedreview_desc`, `essaygradedoutof`, `essayunreadable`, `invalidattempt`, `reviewattempt`, `reviewduringattempt`, `triescount`. Removed: `maxgrade`, `review`.
- Buttons use Bootstrap 5 spacing classes (`me-2 mb-2`) instead of inline styles.
- Fixed the copy-pasted "Version details." docblocks, the indentation, and the language string order. Brought all code to a clean pass of the Moodle coding standard (`moodle-extra`, moodle-cs).
- README updated to match the new behaviour and the new setting.

### Testing done

- `php -l` on all files: no syntax errors.
- moodle-cs (`moodle-extra` standard): 0 errors, 0 warnings.
- Stubbed unit checks of the access rules (retake in progress, finished/unfinished/negative retry, content-only lessons, completion "view", failed completion with the setting on and off, lesson restrictions) and of matching-response parsing: 21/21 passed.
- Not yet tested on a live Moodle site. Before release, please run a manual check on Moodle 5.0+, ideally on PostgreSQL and MySQL/MariaDB.
