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

/**
 * Shows the current user's pages and answers for one finished lesson attempt.
 *
 * @package    local_lessonreview
 * @copyright  2026 Marinda Faasen <faasenmarinda@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_lessonreview\local\attempt_formatter;
use local_lessonreview\local\review_access;

require_once(__DIR__ . '/../../config.php');

$cmid = required_param('cmid', PARAM_INT);
$retry = optional_param('retry', 0, PARAM_INT);

$cm = get_coursemodule_from_id('lesson', $cmid, 0, false, MUST_EXIST);
$course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
$lesson = $DB->get_record('lesson', ['id' => $cm->instance], '*', MUST_EXIST);

$PAGE->set_url('/local/lessonreview/review.php', ['cmid' => $cm->id, 'retry' => $retry]);

require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/lesson:view', $context);

$lessonurl = new moodle_url('/mod/lesson/view.php', ['id' => $cm->id]);
$access = new review_access($cm, $course, $lesson, $USER->id);

// 1. "Allow student review" must be on.
if (!$access->is_review_enabled()) {
    throw new moodle_exception('reviewnotpermitted', 'local_lessonreview', $lessonurl);
}

// 2. Same date, override, password and dependency rules as the lesson itself.
// The lesson page explains the restriction (and asks for the password).
if ($access->has_lesson_restriction()) {
    redirect($lessonurl);
}

// 3. Completion conditions.
if (!$access->is_completed()) {
    throw new moodle_exception('requiredconditions', 'local_lessonreview', $lessonurl);
}

// 4. No reviewing while a new attempt is in progress, and only finished attempts.
if ($access->get_active_retry() !== null) {
    throw new moodle_exception('reviewduringattempt', 'local_lessonreview', $lessonurl);
}
if (!$access->can_review_retry($retry)) {
    throw new moodle_exception('invalidattempt', 'local_lessonreview', $lessonurl);
}

$lessonname = format_string($lesson->name, true, ['context' => $context]);
$PAGE->set_title(get_string('reviewpagetitle', 'local_lessonreview', $lessonname));
$PAGE->set_heading(format_string($course->fullname, true, ['context' => context_course::instance($course->id)]));
$PAGE->add_body_class('limitedwidth');
$PAGE->navbar->add(get_string('reviewattempt', 'local_lessonreview', $retry + 1));

$pages = $DB->get_records('lesson_pages', ['lessonid' => $lesson->id]);
$formatter = new attempt_formatter($context, $lesson, $DB->get_records('lesson_answers', ['lessonid' => $lesson->id]));

// Build the path through the lesson in the order the pages were first seen.
// Every visit to a content page is shown; each question appears once with the
// student's final answer and the number of tries.
$params = ['lessonid' => $lesson->id, 'userid' => $USER->id, 'retry' => $retry];
$attempts = $DB->get_records('lesson_attempts', $params, 'timeseen ASC, id ASC');
$branches = $DB->get_records('lesson_branch', $params, 'timeseen ASC, id ASC');

$lastattempt = [];
$tries = [];
foreach ($attempts as $attempt) {
    $lastattempt[$attempt->pageid] = $attempt;
    $tries[$attempt->pageid] = ($tries[$attempt->pageid] ?? 0) + 1;
}

$events = [];
$seenquestion = [];
foreach ($attempts as $attempt) {
    if (isset($seenquestion[$attempt->pageid])) {
        continue;
    }
    $seenquestion[$attempt->pageid] = true;
    $events[] = (object)['type' => 'attempt', 'timeseen' => (int)$attempt->timeseen, 'id' => (int)$attempt->id,
        'pageid' => $attempt->pageid];
}
foreach ($branches as $branch) {
    $events[] = (object)['type' => 'branch', 'timeseen' => (int)$branch->timeseen, 'id' => (int)$branch->id,
        'pageid' => $branch->pageid];
}
usort($events, fn($a, $b) => [$a->timeseen, $a->type, $a->id] <=> [$b->timeseen, $b->type, $b->id]);

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string(
    'reviewheading',
    'local_lessonreview',
    (object)['lessonname' => $lessonname, 'attempt' => $retry + 1]
));

$printed = 0;
foreach ($events as $event) {
    if (!isset($pages[$event->pageid])) {
        continue; // The page has been deleted since.
    }
    $page = $pages[$event->pageid];
    $printed++;

    echo html_writer::start_div('card mb-4');
    echo html_writer::div(
        html_writer::tag('h3', format_string($page->title, true, ['context' => $context]), ['class' => 'h5 mb-0']),
        'card-header'
    );
    echo html_writer::start_div('card-body');
    echo html_writer::div($formatter->page_contents($page), 'mb-3');

    $isquestion = $event->type === 'attempt' && (int)$page->qtype !== attempt_formatter::QTYPE_BRANCHTABLE;
    if ($isquestion) {
        $attempt = $lastattempt[$page->id];

        if ((int)$page->qtype === attempt_formatter::QTYPE_ESSAY) {
            echo $formatter->essay($page, $attempt);
        } else {
            $answerhtml = $formatter->user_answer($page, $attempt);
            if ($answerhtml === '') {
                $answerhtml = s(get_string('useranswertext', 'local_lessonreview'));
            }
            echo html_writer::tag('h4', get_string('youranswer', 'local_lessonreview'), ['class' => 'h6']);
            echo html_writer::div($answerhtml, 'mb-2');

            $statusclass = $attempt->correct ? 'alert-success' : 'alert-danger';
            $statustext = get_string($attempt->correct ? 'correct' : 'incorrect', 'local_lessonreview');
            echo html_writer::div($statustext, "alert $statusclass py-1 px-2 d-inline-block mb-0");
        }

        if ($tries[$page->id] > 1) {
            echo html_writer::div(
                get_string('triescount', 'local_lessonreview', $tries[$page->id]),
                'small text-muted mt-2'
            );
        }
    }

    echo html_writer::end_div(); // Card body.
    echo html_writer::end_div(); // Card.
}

if ($printed === 0) {
    // Completion was reached (e.g. by viewing) without any recorded navigation,
    // so the student has seen only the first page.
    $firstpage = $DB->get_record('lesson_pages', ['lessonid' => $lesson->id, 'prevpageid' => 0], '*', IGNORE_MULTIPLE);

    if ($firstpage) {
        echo $OUTPUT->notification(get_string('firstpageviewed', 'local_lessonreview'), 'warning', false);
        echo html_writer::start_div('card mb-4');
        echo html_writer::div(
            html_writer::tag(
                'h3',
                format_string($firstpage->title, true, ['context' => $context]),
                ['class' => 'h5 mb-0']
            ),
            'card-header'
        );
        echo html_writer::div(html_writer::div($formatter->page_contents($firstpage), 'mb-3'), 'card-body');
        echo html_writer::end_div();
    } else {
        echo html_writer::tag('p', get_string('noattempts', 'local_lessonreview'));
    }
}

echo html_writer::div(
    html_writer::link($lessonurl, get_string('finishreview', 'local_lessonreview'), ['class' => 'btn btn-primary']),
    'text-center mt-4 mb-4'
);

echo $OUTPUT->footer();
