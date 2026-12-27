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

namespace local_exammanager\output;

use local_exammanager\util;
use moodle_url;
use renderer_base;

/**
 * Exam programming page: upload form, manual entry and preview table.
 *
 * @package    local_exammanager
 * @copyright  2026 KAMA <ousmane.kama@unchk.edu.sn>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class programming_page implements \renderable, \templatable {
    /** @var array Planning rows. */
    protected $rows;

    /** @var bool Whether the operation is finished (read-only results). */
    protected $locked;

    /** @var bool Whether quizzes of a course opening at the same time share their codes. */
    protected $allowsharedcodes;

    /** @var array Notifications to display: list of [message, type]. */
    protected $notifications;

    /** @var bool Whether the export files are available. */
    protected $hasdownloads;

    /** @var array Quizzes by course shortname (false when the course does not exist). */
    protected $quizcache = [];

    /**
     * Constructor.
     *
     * @param array $rows Planning rows.
     * @param bool $locked Whether the operation is finished.
     * @param bool $allowsharedcodes Value of the "allow shared codes" option.
     * @param array $notifications List of [message, type].
     * @param bool $hasdownloads Whether the export files are available.
     */
    public function __construct(
        array $rows,
        bool $locked,
        bool $allowsharedcodes,
        array $notifications,
        bool $hasdownloads
    ) {
        $this->rows = $rows;
        $this->locked = $locked;
        $this->allowsharedcodes = $allowsharedcodes;
        $this->notifications = $notifications;
        $this->hasdownloads = $hasdownloads;
    }

    /**
     * Exports the data for the local_exammanager/programming template.
     *
     * @param renderer_base $output Renderer.
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $canprogram = false;
        $rows = [];
        foreach ($this->rows as $index => $row) {
            $canprogram = $canprogram || ($row['status'] ?? '') === 'READY';
            $rows[] = $this->export_row((int)$index, $row);
        }

        return [
            'nav' => navbar::export('programming'),
            'hero' => [
                'title' => get_string('index_hero_title', 'local_exammanager'),
                'subtitle' => get_string('index_hero_subtitle', 'local_exammanager'),
                'hasactions' => false,
                'actions' => [],
            ],
            'sesskey' => sesskey(),
            'templateurl' => (new moodle_url(
                '/local/exammanager/download_template.php',
                ['sesskey' => sesskey()]
            ))->out(false),
            'allowsharedcodes' => $this->allowsharedcodes,
            'maxrows' => util::MAX_MANUAL_ROWS,
            'manualentry' => [
                'startaction' => 'manualstart',
                'inputid' => 'exammanager-manual-rowcount',
                'help' => get_string('manualentry_help', 'local_exammanager'),
                'hasshortname' => false,
                'shortname' => '',
            ],
            'notifications' => template_helper::notifications($output, $this->notifications),
            'hasrows' => !empty($rows),
            'locked' => $this->locked,
            'canprogram' => $canprogram && !$this->locked,
            'bulkactions' => template_helper::options(
                ['' => get_string('bulk_nochange', 'local_exammanager')] + $this->action_labels(),
                ''
            ),
            'rows' => $rows,
            'hasdownloads' => $this->hasdownloads,
            'downloads' => $this->hasdownloads ? $this->export_downloads() : [],
        ];
    }

    /**
     * Lists the labels of the actions available for the access code and for SEB.
     *
     * @return array
     */
    protected function action_labels(): array {
        return [
            'keep' => get_string('action_keep', 'local_exammanager'),
            'generate' => get_string('action_generate', 'local_exammanager'),
            'disable' => get_string('action_disable', 'local_exammanager'),
        ];
    }

    /**
     * Lists the links to the export files.
     *
     * @return array
     */
    protected function export_downloads(): array {
        $downloads = [];
        foreach (['csv' => 'downloadcsv', 'excel' => 'downloadexcel', 'log' => 'downloadlog'] as $type => $label) {
            $downloads[] = [
                'url' => (new moodle_url(
                    '/local/exammanager/download.php',
                    ['type' => $type, 'sesskey' => sesskey()]
                ))->out(false),
                'label' => get_string($label, 'local_exammanager'),
            ];
        }

        return $downloads;
    }

    /**
     * Prepares one row of the preview table.
     *
     * @param int $index Row index.
     * @param array $row Planning row.
     * @return array
     */
    protected function export_row(int $index, array $row): array {
        $status = (string)($row['status'] ?? '');
        $actionlabels = $this->action_labels();
        $accessaction = util::normalize_access_action($row);
        $sebaction = util::normalize_seb_action($row);

        $data = [
            'index' => $index,
            'rowlocked' => $this->locked || $status === 'PROGRAMMED',
            'course' => trim((string)($row['course_shortname'] ?? '')),
            'quizname' => (string)($row['quiz_name'] ?? ''),
            'accesscode' => (string)($row['access_code'] ?? ''),
            'sebcode' => (string)($row['seb_exit_code'] ?? ''),
            'statuslabel' => util::get_status_label($status),
            'message' => (string)($row['message'] ?? ''),
        ];

        if ($data['rowlocked']) {
            // Operation finished, or exam already programmed: read-only row.
            return $data + [
                'open' => $this->display_date($row['open_time'] ?? ''),
                'close' => $this->display_date($row['close_time'] ?? ''),
                'duration' => $this->display_duration($row['time_limit'] ?? ''),
                'accessaction' => $actionlabels[$accessaction],
                'sebaction' => $actionlabels[$sebaction],
            ];
        }

        return $data + [
            'selectlabel' => get_string('bulk_selectrow', 'local_exammanager', $index + 1),
            'open' => util::to_datetime_local_value($row['open_time'] ?? ''),
            'openrefused' => $this->refused_date($row['open_time'] ?? ''),
            'close' => util::to_datetime_local_value($row['close_time'] ?? ''),
            'closerefused' => $this->refused_date($row['close_time'] ?? ''),
            'timelimit' => (string)($row['time_limit'] ?? ''),
            'accessoptions' => template_helper::options($actionlabels, $accessaction),
            'seboptions' => template_helper::options($actionlabels, $sebaction),
        ] + $this->export_quiz_selector($data['course'], $row);
    }

    /**
     * Formats a date of a read-only row.
     *
     * @param mixed $value Date of the row.
     * @return string
     */
    protected function display_date($value): string {
        $display = str_replace('T', ' ', util::to_datetime_local_value($value));

        return $display !== '' ? $display : (string)$value;
    }

    /**
     * Formats the duration of a read-only row.
     *
     * @param mixed $value Duration in minutes, '' when unchanged.
     * @return string
     */
    protected function display_duration($value): string {
        $value = trim((string)$value);
        if ($value === '') {
            return get_string('duration_unchanged', 'local_exammanager');
        }

        return $value === '0' ? get_string('duration_nolimit', 'local_exammanager') : $value;
    }

    /**
     * Returns the note shown under a date field when the date is impossible.
     *
     * The browser leaves the field empty in that case: the user must see what was read.
     *
     * @param mixed $value Date of the row.
     * @return string Empty when the date is valid or missing.
     */
    protected function refused_date($value): string {
        $value = trim((string)$value);
        if ($value === '' || util::to_datetime_local_value($value) !== '') {
            return '';
        }

        return get_string('daterefused', 'local_exammanager', $value);
    }

    /**
     * Prepares the quiz selector of a row.
     *
     * @param string $shortname Course shortname.
     * @param array $row Planning row.
     * @return array
     */
    protected function export_quiz_selector(string $shortname, array $row): array {
        $data = [
            'coursevalid' => 'missing',
            'quizrequired' => '1',
            'hasquizzes' => false,
            'quizoptions' => [],
            'noquiz' => false,
            'nocourse' => false,
        ];
        if ($shortname === '') {
            return $data;
        }

        $quizzes = $this->get_course_quizzes($shortname);
        if ($quizzes === false) {
            return ['coursevalid' => 'invalid', 'nocourse' => true] + $data;
        }
        if (!$quizzes) {
            return ['coursevalid' => 'valid', 'quizrequired' => '0', 'noquiz' => true] + $data;
        }

        $selectedid = (int)($row['selected_quizid'] ?? 0);
        $wantedname = \core_text::strtolower(trim((string)($row['quiz_name'] ?? '')));
        $options = [[
            'value' => '',
            'label' => get_string('choosecorrectquiz', 'local_exammanager'),
            'selected' => false,
        ]];
        foreach ($quizzes as $quiz) {
            $options[] = [
                'value' => (int)$quiz->id,
                'label' => format_string($quiz->name, true, ['escape' => false]),
                'selected' => $selectedid > 0
                    ? $selectedid === (int)$quiz->id
                    : \core_text::strtolower(trim((string)$quiz->name)) === $wantedname,
            ];
        }

        return ['coursevalid' => 'valid', 'hasquizzes' => true, 'quizoptions' => $options] + $data;
    }

    /**
     * Lists the active quizzes of a course.
     *
     * @param string $shortname Course shortname.
     * @return array|false False when the course does not exist.
     */
    protected function get_course_quizzes(string $shortname) {
        global $DB;

        if (array_key_exists($shortname, $this->quizcache)) {
            return $this->quizcache[$shortname];
        }

        $course = \local_exammanager\activity_planner::get_course_by_shortname($shortname);
        $this->quizcache[$shortname] = !$course ? false : $DB->get_records_sql(
            "SELECT DISTINCT q.id, q.name
               FROM {quiz} q
               JOIN {modules} m ON m.name = 'quiz'
               JOIN {course_modules} cm ON cm.instance = q.id
                    AND cm.module = m.id
                    AND cm.course = q.course
                    AND cm.deletioninprogress = 0
              WHERE q.course = ?
           ORDER BY q.name ASC, q.id DESC",
            [$course->id]
        );

        return $this->quizcache[$shortname];
    }
}
