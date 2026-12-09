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

namespace local_lessonreview;

use core\hook\output\before_standard_head_html_generation;
use local_lessonreview\local\review_access;

/**
 * Hook callbacks for local_lessonreview.
 *
 * @package    local_lessonreview
 * @copyright  2026 Marinda Faasen <faasenmarinda@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class hooks {
    /**
     * Adds "Review (Attempt n)" buttons to the lesson view page.
     *
     * Buttons are only added when review.php would accept them: review enabled,
     * lesson accessible, completion met and no attempt in progress.
     *
     * @param before_standard_head_html_generation $hook The hook instance.
     * @return void
     */
    public static function inject_review_button(before_standard_head_html_generation $hook): void {
        global $PAGE, $USER, $DB;

        // Cheap checks first: this hook runs on every page of the site.
        if ($PAGE->pagetype !== 'mod-lesson-view') {
            return;
        }

        // Read the magic property into a variable first: moodle_page has __get() but no
        // __isset(), so empty($PAGE->cm) or isset($PAGE->cm) is always "empty".
        $cm = $PAGE->cm;
        if (!$cm || $cm->modname !== 'lesson') {
            return;
        }
        if (!isloggedin() || isguestuser()) {
            return;
        }
        $lesson = $DB->get_record('lesson', ['id' => $cm->instance]);
        // The "Allow student review" setting is stored in modattempts (the "review" field is
        // "Provide option to try a question again").
        if (!$lesson || empty($lesson->modattempts)) {
            return;
        }

        $context = \context_module::instance($cm->id);
        if (!has_capability('mod/lesson:view', $context)) {
            return;
        }

        $access = new review_access($cm, get_course($cm->course), $lesson, $USER->id);
        if (!$access->is_completed()) {
            return;
        }

        // Core view.php also prints a page header for "closed", password and
        // dependency screens, so do not add buttons there.
        if ($access->has_lesson_restriction()) {
            return;
        }

        $active = $access->get_active_retry();
        if ($active !== null) {
            $message = get_string('reviewactiveattempt', 'local_lessonreview', $active + 1);
            $PAGE->requires->js_amd_inline('console.info(' . self::js_value($message) . ');');
            return;
        }

        $buttons = [];
        foreach ($access->get_reviewable_retries() as $retry) {
            $url = new \moodle_url('/local/lessonreview/review.php', ['cmid' => $cm->id, 'retry' => $retry]);
            $buttons[] = [
                'url' => $url->out(false),
                'label' => get_string('reviewattempt', 'local_lessonreview', $retry + 1),
            ];
        }
        if (empty($buttons)) {
            return;
        }

        // All dynamic values go through json_encode, never string concatenation.
        $js = "
            (function(buttons) {
                var target = document.querySelector('[role=\"main\"]') || document.querySelector('#region-main');
                if (!target || document.querySelector('.custom-lesson-review-container')) {
                    return;
                }
                var container = document.createElement('div');
                container.className = 'custom-lesson-review-container mt-4 mb-4 d-flex flex-wrap';
                buttons.forEach(function(button) {
                    var link = document.createElement('a');
                    link.href = button.url;
                    link.className = 'btn btn-primary btn-custom-lesson-review me-2 mb-2';
                    link.textContent = button.label;
                    container.appendChild(link);
                });
                target.insertBefore(container, target.firstChild);
            })(" . self::js_value($buttons) . ");";

        $PAGE->requires->js_amd_inline($js);
    }

    /**
     * Encode a value for safe embedding inside an inline script block.
     *
     * @param mixed $value
     * @return string
     */
    protected static function js_value($value): string {
        return json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
    }
}
