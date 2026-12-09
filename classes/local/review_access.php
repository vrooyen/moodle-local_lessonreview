<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace local_lessonreview\local;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/completionlib.php');
require_once($CFG->dirroot . '/mod/lesson/locallib.php');

/**
 * Decides whether a user may review a lesson, and which attempts.
 *
 * This is the single source of truth used by both the button hook and review.php,
 * so the button can never be shown for something the page would refuse (or the
 * other way round).
 *
 * @package    local_lessonreview
 * @copyright  2026 Marinda Faasen <faasenmarinda@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class review_access {
    /** @var \stdClass|\cm_info The course module. */
    protected $cm;

    /** @var \stdClass The course record. */
    protected $course;

    /** @var \stdClass The lesson record. */
    protected $lessonrecord;

    /** @var int The user whose attempts are reviewed. */
    protected $userid;

    /** @var bool|null Cached completion result. */
    protected $completed = null;

    /** @var int|null Cached number of finished attempts. */
    protected $completedcount = null;

    /** @var int[]|null Cached list of started retries. */
    protected $startedretries = null;

    /**
     * Constructor.
     *
     * @param \stdClass|\cm_info $cm The lesson course module.
     * @param \stdClass $course The course record.
     * @param \stdClass $lessonrecord The lesson record.
     * @param int $userid The user ID.
     */
    public function __construct($cm, \stdClass $course, \stdClass $lessonrecord, int $userid) {
        $this->cm = $cm;
        $this->course = $course;
        $this->lessonrecord = $lessonrecord;
        $this->userid = $userid;
    }

    /**
     * Whether the teacher has switched on "Allow student review" (Flow control).
     *
     * Core stores this setting in lesson.modattempts. The similarly named
     * lesson.review field is "Provide option to try a question again".
     *
     * @return bool
     */
    public function is_review_enabled(): bool {
        return !empty($this->lessonrecord->modattempts);
    }

    /**
     * Whether core lesson would currently block the current user from the lesson
     * (open/close dates incl. user and group overrides, password, dependencies).
     *
     * The password check relies on the current user's session, so only call this
     * for the logged-in user.
     *
     * @return bool True when the lesson is restricted right now.
     */
    public function has_lesson_restriction(): bool {
        $lesson = new \lesson($this->lessonrecord, $this->cm, $this->course);
        $lesson->update_effective_access($this->userid);

        return $lesson->get_time_restriction_status()
            || $lesson->get_password_restriction_status('')
            || $lesson->get_dependencies_restriction_status();
    }

    /**
     * Whether the user has met the lesson's completion conditions.
     *
     * With activity completion enabled the completion state is used. Without it,
     * the user must have reached the end of the lesson at least once (a grade
     * record or a completed timer).
     *
     * @return bool
     */
    public function is_completed(): bool {
        if ($this->completed !== null) {
            return $this->completed;
        }

        $completion = new \completion_info($this->course);
        if ($completion->is_enabled($this->cm)) {
            $states = [COMPLETION_COMPLETE, COMPLETION_COMPLETE_PASS];
            if (get_config('local_lessonreview', 'allowfailedreview')) {
                $states[] = COMPLETION_COMPLETE_FAIL;
            }
            $cdata = $completion->get_data($this->cm, false, $this->userid);
            $this->completed = in_array((int)$cdata->completionstate, $states, true);
        } else {
            $this->completed = $this->get_completed_count() > 0;
        }

        return $this->completed;
    }

    /**
     * Number of attempts the user has finished (reached the end of).
     *
     * @return int
     */
    public function get_completed_count(): int {
        global $DB;

        if ($this->completedcount === null) {
            $params = ['lessonid' => $this->lessonrecord->id, 'userid' => $this->userid];
            $grades = $DB->count_records('lesson_grades', $params);
            $timers = $DB->count_records('lesson_timer', $params + ['completed' => 1]);
            $this->completedcount = max($grades, $timers);
        }

        return $this->completedcount;
    }

    /**
     * Retry numbers (0-based) for which the user has any recorded activity.
     *
     * Two simple queries merged in PHP rather than a UNION, which keeps this
     * portable across every database Moodle supports.
     *
     * @return int[] Sorted ascending.
     */
    public function get_started_retries(): array {
        global $DB;

        if ($this->startedretries === null) {
            $params = ['lessonid' => $this->lessonrecord->id, 'userid' => $this->userid];
            $attempts = $DB->get_fieldset_select(
                'lesson_attempts',
                'DISTINCT retry',
                'lessonid = :lessonid AND userid = :userid',
                $params
            );
            $branches = $DB->get_fieldset_select(
                'lesson_branch',
                'DISTINCT retry',
                'lessonid = :lessonid AND userid = :userid',
                $params
            );

            $retries = array_unique(array_map('intval', array_merge($attempts, $branches)));
            sort($retries);
            $this->startedretries = $retries;
        }

        return $this->startedretries;
    }

    /**
     * The retry the user is part-way through, if any.
     *
     * An attempt is in progress when the highest retry with recorded activity
     * has not been finished yet.
     *
     * @return int|null 0-based retry number, or null when no attempt is in progress.
     */
    public function get_active_retry(): ?int {
        $started = $this->get_started_retries();
        if (empty($started)) {
            return null;
        }

        $maxretry = max($started);
        return ($maxretry >= $this->get_completed_count()) ? $maxretry : null;
    }

    /**
     * Retries the user may review right now.
     *
     * Empty when review is disabled, the lesson is not completed, or an attempt
     * is in progress (so earlier answers cannot be looked up during a retake).
     *
     * @return int[] 0-based retry numbers.
     */
    public function get_reviewable_retries(): array {
        if (!$this->is_review_enabled() || !$this->is_completed() || $this->get_active_retry() !== null) {
            return [];
        }

        $count = $this->get_completed_count();
        if ($count === 0) {
            // Completed through activity completion alone (e.g. "view") without any
            // recorded activity: allow the single, empty first attempt.
            return [0];
        }

        return range(0, $count - 1);
    }

    /**
     * Whether a specific retry may be reviewed right now.
     *
     * @param int $retry 0-based retry number.
     * @return bool
     */
    public function can_review_retry(int $retry): bool {
        return in_array($retry, $this->get_reviewable_retries(), true);
    }
}
