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

use html_writer;

/**
 * Turns stored lesson attempt data back into readable HTML.
 *
 * Teacher-authored content (page contents, answers) is formatted the way core
 * mod_lesson formats it (noclean, because editing lessons carries the XSS risk
 * flag). Anything the student typed is always cleaned or escaped.
 *
 * @package    local_lessonreview
 * @copyright  2026 Marinda Faasen <faasenmarinda@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class attempt_formatter {
    /** Short answer page type. */
    public const QTYPE_SHORTANSWER = 1;
    /** True/false page type. */
    public const QTYPE_TRUEFALSE = 2;
    /** Multichoice page type. */
    public const QTYPE_MULTICHOICE = 3;
    /** Matching page type. */
    public const QTYPE_MATCHING = 5;
    /** Numerical page type. */
    public const QTYPE_NUMERICAL = 8;
    /** Essay page type. */
    public const QTYPE_ESSAY = 10;
    /** Content page (branch table) type. */
    public const QTYPE_BRANCHTABLE = 20;

    /** @var \context_module */
    protected $context;

    /** @var \stdClass The lesson record. */
    protected $lesson;

    /** @var array Answers grouped by page id, each group ordered by id. */
    protected $answersbypage = [];

    /**
     * Constructor.
     *
     * @param \context_module $context Lesson module context.
     * @param \stdClass $lesson Lesson record.
     * @param \stdClass[] $answers All lesson_answers records of the lesson.
     */
    public function __construct(\context_module $context, \stdClass $lesson, array $answers) {
        $this->context = $context;
        $this->lesson = $lesson;

        uasort($answers, fn($a, $b) => $a->id <=> $b->id);
        foreach ($answers as $answer) {
            $this->answersbypage[$answer->pageid][$answer->id] = $answer;
        }
    }

    /**
     * Format a lesson page's contents (images, video embeds and filters included).
     *
     * @param \stdClass $page lesson_pages record.
     * @return string HTML.
     */
    public function page_contents(\stdClass $page): string {
        $contents = file_rewrite_pluginfile_urls(
            $page->contents,
            'pluginfile.php',
            $this->context->id,
            'mod_lesson',
            'page_contents',
            $page->id
        );
        return format_text(
            $contents,
            $page->contentsformat,
            ['context' => $this->context, 'noclean' => true, 'overflowdiv' => true]
        );
    }

    /**
     * Format a teacher-authored answer option.
     *
     * @param \stdClass $answer lesson_answers record.
     * @return string HTML.
     */
    protected function answer_option(\stdClass $answer): string {
        $text = file_rewrite_pluginfile_urls(
            $answer->answer,
            'pluginfile.php',
            $this->context->id,
            'mod_lesson',
            'page_answers',
            $answer->id
        );
        return format_text(
            $text,
            $answer->answerformat,
            ['context' => $this->context, 'noclean' => true, 'para' => false]
        );
    }

    /**
     * Render the student's answer for a non-essay question page.
     *
     * @param \stdClass $page lesson_pages record.
     * @param \stdClass $attempt The last lesson_attempts record for this page.
     * @return string HTML (empty when nothing could be recovered).
     */
    public function user_answer(\stdClass $page, \stdClass $attempt): string {
        $pageanswers = $this->answersbypage[$page->id] ?? [];
        $qtype = (int)$page->qtype;

        if ($qtype === self::QTYPE_SHORTANSWER || $qtype === self::QTYPE_NUMERICAL) {
            return s($attempt->useranswer);
        }

        if ($qtype === self::QTYPE_MULTICHOICE && !empty($page->qoption)) {
            // Multiple selections are stored as comma-separated answer ids.
            $items = [];
            foreach (explode(',', (string)$attempt->useranswer) as $id) {
                $id = (int)trim($id);
                if (isset($pageanswers[$id])) {
                    $items[] = html_writer::tag('li', $this->answer_option($pageanswers[$id]));
                }
            }
            return $items ? html_writer::tag('ul', implode('', $items), ['class' => 'mb-0']) : '';
        }

        if ($qtype === self::QTYPE_MATCHING) {
            return $this->matching_answer($page, $attempt);
        }

        // True/false and single-choice multichoice reference the chosen answer.
        if (!empty($attempt->answerid) && isset($pageanswers[$attempt->answerid])) {
            return $this->answer_option($pageanswers[$attempt->answerid]);
        }

        return '';
    }

    /**
     * Render a matching question answer.
     *
     * Core stores the chosen response texts, comma-joined, in the order of the
     * answer records that have a response (skipping the first two jump records).
     *
     * @param \stdClass $page lesson_pages record.
     * @param \stdClass $attempt lesson_attempts record.
     * @return string HTML.
     */
    protected function matching_answer(\stdClass $page, \stdClass $attempt): string {
        $pairs = array_values(array_filter(
            array_slice($this->answersbypage[$page->id] ?? [], 2),
            fn($answer) => $answer->response != null
        ));

        $known = [];
        foreach ($pairs as $pair) {
            $known[trim($pair->response)] = true;
            $known[trim(clean_param($pair->response, PARAM_TEXT))] = true;
        }

        $values = self::split_matching_response((string)$attempt->useranswer, $known, count($pairs));

        $items = [];
        foreach ($pairs as $i => $pair) {
            if (trim((string)$pair->answer) === '') {
                // Distractor: it still occupies a position in the stored list.
                continue;
            }
            $chosen = isset($values[$i]) ? trim($values[$i]) : '';
            $chosenhtml = ($chosen === '') ? '-' :
                format_text($chosen, FORMAT_MOODLE, ['context' => $this->context, 'para' => false]);
            $items[] = html_writer::tag(
                'li',
                html_writer::tag('strong', $this->answer_option($pair) . ':') . ' ' . $chosenhtml
            );
        }

        return $items ? html_writer::tag('ul', implode('', $items), ['class' => 'mb-0']) : '';
    }

    /**
     * Split a stored matching response back into its parts.
     *
     * Responses are comma-joined by core, so a response that itself contains a
     * comma would be split in two. When there are more pieces than expected,
     * neighbouring pieces are re-joined wherever they form a known response.
     *
     * @param string $raw The stored useranswer.
     * @param array $known Known response texts as array keys.
     * @param int $expected Number of responses expected.
     * @return string[]
     */
    public static function split_matching_response(string $raw, array $known, int $expected): array {
        $tokens = explode(',', $raw);
        $count = count($tokens);
        if ($count <= $expected) {
            return $tokens;
        }

        $result = [];
        $i = 0;
        while ($i < $count) {
            $next = $i + 1;
            // Prefer the longest run of pieces that matches a known response.
            for ($j = $count; $j > $i + 1; $j--) {
                $candidate = implode(',', array_slice($tokens, $i, $j - $i));
                if (isset($known[trim($candidate)])) {
                    $next = $j;
                    break;
                }
            }
            $result[] = implode(',', array_slice($tokens, $i, $next - $i));
            $i = $next;
        }

        return $result;
    }

    /**
     * Render an essay answer, its grade and the teacher's feedback.
     *
     * @param \stdClass $page lesson_pages record.
     * @param \stdClass $attempt lesson_attempts record.
     * @return string HTML.
     */
    public function essay(\stdClass $page, \stdClass $attempt): string {
        global $OUTPUT;

        $raw = (string)$attempt->useranswer;
        $info = ($raw !== '' && strpos($raw, 'O:') === 0) ? unserialize_object($raw) : null;
        if (!$info || (!isset($info->answer) && !isset($info->graded))) {
            return $OUTPUT->notification(get_string('essayunreadable', 'local_lessonreview'), 'warning', false);
        }

        $out = '';

        if (isset($info->answer) && $info->answer !== '') {
            $answer = file_rewrite_pluginfile_urls(
                $info->answer,
                'pluginfile.php',
                $this->context->id,
                'mod_lesson',
                'essay_answers',
                $attempt->id
            );
            $format = $info->answerformat ?? FORMAT_MOODLE;
            $out .= html_writer::tag('h4', get_string('youranswer', 'local_lessonreview'), ['class' => 'h6']);
            $out .= $OUTPUT->box(format_text($answer, $format, ['context' => $this->context]), 'generalbox');
        }

        if (empty($info->graded)) {
            $out .= $OUTPUT->notification(get_string('essaynotgraded', 'local_lessonreview'), 'info', false);
            return $out;
        }

        // Same maximum as core's essay grading screen.
        $maxscore = 1;
        if (!empty($this->lesson->custom)) {
            $pageanswers = $this->answersbypage[$page->id] ?? [];
            $first = reset($pageanswers);
            $maxscore = $first ? $first->score : null;
        }

        $a = (object)['score' => $info->score ?? 0, 'max' => $maxscore];
        $scoretext = ($maxscore === null) ? get_string('essaygraded', 'local_lessonreview', $a->score)
            : get_string('essaygradedoutof', 'local_lessonreview', $a);

        if (!empty($info->response)) {
            $response = file_rewrite_pluginfile_urls(
                $info->response,
                'pluginfile.php',
                $this->context->id,
                'mod_lesson',
                'essay_responses',
                $attempt->id
            );
            $format = $info->responseformat ?? FORMAT_MOODLE;
            $out .= html_writer::tag('h4', get_string('teacherfeedback', 'local_lessonreview'), ['class' => 'h6']);
            $out .= $OUTPUT->box(format_text($response, $format, ['context' => $this->context]), 'generalbox');
        }

        $out .= $OUTPUT->notification(s($scoretext), 'success', false);
        return $out;
    }
}
