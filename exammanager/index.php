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
 * Main exam planning workflow: upload, preview, edit and program a batch of quizzes.
 *
 * @package    local_exammanager
 * @copyright  2026 KAMA <ousmane.kama@unchk.edu.sn>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require('../../config.php');
require_login();

$context = context_system::instance();
require_capability('local/exammanager:manage', $context);

$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/exammanager/index.php'));
$PAGE->set_title(get_string('planning', 'local_exammanager'));
$PAGE->set_heading(get_string('pluginname', 'local_exammanager'));

$PAGE->requires->js_call_amd('local_exammanager/planning_dropzone', 'init');

global $SESSION, $OUTPUT, $USER, $DB;

$userid = $USER->id;
$sessionkey = 'local_exammanager_rows_' . $userid;
$sharedcodeskey = 'local_exammanager_sharedcodes_' . $userid;
$lockkey = 'local_exammanager_locked_' . $userid;
$action = optional_param('action', '', PARAM_ALPHA);

// A per-row "Delete" button posts the index of the row to remove.
$removerowindex = optional_param('removerow', -1, PARAM_INT);
if ($removerowindex >= 0) {
    $action = 'deleterow';
}

// A per-row "Duplicate" button posts the index of the row to copy.
$duplicaterowindex = optional_param('duplicaterow', -1, PARAM_INT);
if ($duplicaterowindex >= 0) {
    $action = 'duplicaterow';
}

// Actions posted from the preview table (they carry the "allow shared codes" checkbox).
$tableactions = ['preview', 'refreshrows', 'program', 'addrow', 'addrows', 'deleterow', 'duplicaterow',
    'selapply', 'selduplicate', 'seldelete'];

// Option to allow shared codes: remembered in session, enabled by default.
if (!isset($SESSION->$sharedcodeskey)) {
    $SESSION->$sharedcodeskey = 1;
}
if (in_array($action, $tableactions, true) && confirm_sesskey()) {
    $SESSION->$sharedcodeskey = optional_param('allow_shared_codes', 0, PARAM_BOOL) ? 1 : 0;
}
$allowsharedcodes = !empty($SESSION->$sharedcodeskey);

$rows = [];
$hasdownloads = false;
$notifications = [];

$applyrowoverrides = function (array $rows, array $postedrows): array {
    foreach ($rows as $idx => &$row) {
        if (!isset($postedrows[$idx]) || !is_array($postedrows[$idx])) {
            continue;
        }

        $editablefields = [
            'course_shortname',
            'quiz_name',
            'open_time',
            'close_time',
            'time_limit',
            'access_code_action',
            'seb_action',
        ];

        foreach ($editablefields as $field) {
            if (array_key_exists($field, $postedrows[$idx])) {
                $value = trim((string)$postedrows[$idx][$field]);

                if (in_array($field, ['open_time', 'close_time'], true)) {
                    if ($value === '' && !empty($row[$field])) {
                        continue;
                    }

                    $normalized = \local_exammanager\util::to_datetime_local_value($value);
                    $row[$field] = $normalized !== '' ? $normalized : $value;
                    continue;
                }

                $row[$field] = $value;
            }
        }
    }
    unset($row);

    return $rows;
};

// Builds an empty planning row for manual entry (no file upload needed).
$blankrow = function (): array {
    return [
        'course_shortname' => '',
        'quiz_name' => '',
        'open_time' => '',
        'close_time' => '',
        'time_limit' => '',
        'access_code_action' => 'generate',
        'seb_action' => 'generate',
        'access_code' => '',
        'seb_exit_code' => '',
        'status' => 'ERROR',
        'message' => get_string('manualrow_fillhint', 'local_exammanager'),
    ];
};

// Tells whether a row has already been programmed (read-only).
$isprogrammed = function (array $row): bool {
    return ($row['status'] ?? '') === 'PROGRAMMED';
};

// Re-validates the rows that are not programmed yet and reassigns the generated codes.
$revalidaterows = function (array $rows) use ($allowsharedcodes, $isprogrammed): array {
    foreach ($rows as &$row) {
        if ($isprogrammed($row)) {
            continue;
        }

        [$valid, $msg] = \local_exammanager\util::validate_row($row);
        if (!$valid) {
            $row['status'] = 'ERROR';
            $row['message'] = $msg;
        } else {
            $row['status'] = 'READY';
            $row['message'] = get_string('previewrefreshedmsg', 'local_exammanager');
        }
    }
    unset($row);

    return \local_exammanager\util::assign_shared_generated_codes($rows, true, $allowsharedcodes);
};

// Returns the indexes of the rows ticked in the preview table (programmed rows excluded).
$getselectedindexes = function (array $rows) use ($isprogrammed): array {
    $selected = optional_param_array('selectedrows', [], PARAM_INT);
    $indexes = [];
    foreach ($selected as $idx) {
        $idx = (int)$idx;
        if (isset($rows[$idx]) && !$isprogrammed($rows[$idx])) {
            $indexes[$idx] = $idx;
        }
    }
    ksort($indexes);

    return array_values($indexes);
};

// Builds a copy of a row, ready to be edited (status and generated codes are recomputed).
$copyrow = function (array $row): array {
    unset($row['status'], $row['message']);
    $row['access_code'] = '';
    $row['seb_exit_code'] = '';

    return $row;
};

// Applies the values posted from the preview table (edited fields and selected quizzes)
// to the session rows, then re-validates them and reassigns the generated codes.
$syncpostedrows = function (array $rows) use ($applyrowoverrides, $revalidaterows, $isprogrammed): array {
    global $DB;

    $editedrows = $_POST['rowedit'] ?? [];
    if (!is_array($editedrows)) {
        $editedrows = [];
    }
    $rows = $applyrowoverrides($rows, $editedrows);

    $selectedquizids = $_POST['selected_quizid'] ?? [];
    if (!is_array($selectedquizids)) {
        $selectedquizids = [];
    }
    foreach ($rows as $idx => &$row) {
        if ($isprogrammed($row)) {
            continue;
        }

        if (isset($selectedquizids[$idx]) && (int)$selectedquizids[$idx] > 0) {
            $row['selected_quizid'] = (int)$selectedquizids[$idx];
            $selectedquiz = $DB->get_record('quiz', ['id' => (int)$selectedquizids[$idx]], 'id, name', IGNORE_MISSING);
            if ($selectedquiz) {
                $row['quiz_name'] = $selectedquiz->name;
            }
        } else {
            unset($row['selected_quizid']);
        }
    }
    unset($row);

    return $revalidaterows($rows);
};

// Removes the export files of the previous operation.
$resetexports = function () use ($USER): void {
    $base = make_temp_directory('local_exammanager/' . $USER->id);
    foreach (['exams.csv', 'exams.xlsx', 'execution.txt'] as $f) {
        if (file_exists($base . '/' . $f)) {
            unlink($base . '/' . $f);
        }
    }
};

// Preview.
if ($action === 'preview' && confirm_sesskey()) {
    if (!isset($_FILES['planningfile']) || empty($_FILES['planningfile']['tmp_name'])) {
        $notifications[] = [get_string('nofile', 'local_exammanager'), 'error'];
    } else {
        try {
            // Reset previous exports.
            $base = make_temp_directory('local_exammanager/' . $USER->id);

            $oldfiles = [
                $base . '/exams.csv',
                $base . '/exams.xlsx',
                $base . '/execution.txt',
            ];

            foreach ($oldfiles as $f) {
                if (file_exists($f)) {
                    unlink($f);
                }
            }

            // File preparation.
            $tmp = $_FILES['planningfile']['tmp_name'];
            $name = $_FILES['planningfile']['name'];

            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

            if (!$ext) {
                throw new moodle_exception('cannotdetectfiletype', 'local_exammanager');
            }

            // Create a temporary file with the correct extension.
            $newfile = $tmp . '.' . $ext;

            if (!copy($tmp, $newfile)) {
                throw new moodle_exception('filecopyerror', 'local_exammanager');
            }

            // File reading.
            $rows = \local_exammanager\reader::read_rows($newfile);

            if (empty($rows)) {
                throw new moodle_exception('fileemptyorinvalid', 'local_exammanager');
            }

            $used = [];

            // Validation + generation.
            foreach ($rows as &$row) {
                [$valid, $msg] = \local_exammanager\util::validate_row($row);

                if (!$valid) {
                    $row['status'] = 'ERROR';
                    $row['message'] = $msg;
                    $row['access_code'] = '';
                    $row['seb_exit_code'] = '';
                    continue;
                }

                $row['status'] = 'READY';
                $row['message'] = get_string('previewok', 'local_exammanager');
                $row['access_code_action'] = \local_exammanager\util::normalize_access_action($row);
                $row['seb_action'] = \local_exammanager\util::normalize_seb_action($row);
            }
            unset($row);

            $rows = \local_exammanager\util::assign_shared_generated_codes($rows, false, $allowsharedcodes);

            // Session storage.
            $SESSION->$sessionkey = $rows;
            $SESSION->$lockkey = 0; // New file uploaded: new operation, unlock.

            $errorcount = count(array_filter($rows, function (array $row): bool {
                return ($row['status'] ?? '') === 'ERROR';
            }));
            $notifications[] = [
                $errorcount > 0
                    ? get_string(
                        'previewwitherrors',
                        'local_exammanager',
                        (object)['errors' => $errorcount, 'total' => count($rows)]
                    )
                    : get_string('previewcompletedmsg', 'local_exammanager'),
                $errorcount > 0 ? 'warning' : 'success',
            ];
        } catch (Throwable $e) {
            // The previous preview must not be shown again: it would look like the content of this file.
            $rows = [];
            unset($SESSION->$sessionkey);
            $SESSION->$lockkey = 0;

            debugging('ExamManager preview error: ' . $e->getMessage(), DEBUG_DEVELOPER);
            $notifications[] = [get_string('previewerrormsg', 'local_exammanager'), 'error'];
        }
    }
}


if ($action === 'refreshrows' && confirm_sesskey()) {
    if (!empty($SESSION->$lockkey)) {
        $notifications[] = [get_string('alreadylockedmsg', 'local_exammanager'), 'warning'];
    } else if (!empty($SESSION->$sessionkey) && is_array($SESSION->$sessionkey)) {
        $rows = $syncpostedrows($SESSION->$sessionkey);
        $SESSION->$sessionkey = $rows;
        $notifications[] = [get_string('previewupdatedmsg', 'local_exammanager'), 'success'];
    }
}

// Manual entry: start / add row / delete row.
if ($action === 'manualstart' && confirm_sesskey()) {
    // New manual planning: same as uploading a new file, the previous operation is closed.
    $resetexports();
    $rows = [];
    $newcount = \local_exammanager\util::get_manual_row_count();
    for ($i = 0; $i < $newcount; $i++) {
        $rows[] = $blankrow();
    }
    $SESSION->$sessionkey = $rows;
    $SESSION->$lockkey = 0;
    $notifications[] = [get_string('manualentry_started', 'local_exammanager'), 'success'];
}

if (in_array($action, ['addrow', 'addrows'], true) && confirm_sesskey()) {
    if (!empty($SESSION->$lockkey)) {
        $notifications[] = [get_string('alreadylockedmsg', 'local_exammanager'), 'warning'];
    } else {
        $rows = (!empty($SESSION->$sessionkey) && is_array($SESSION->$sessionkey))
            ? $syncpostedrows($SESSION->$sessionkey)
            : [];
        // The button "Add a row" adds one row; "Add rows" adds the number typed next to it.
        $newcount = ($action === 'addrows') ? \local_exammanager\util::get_manual_row_count() : 1;
        for ($i = 0; $i < $newcount; $i++) {
            $rows[] = $blankrow();
        }
        $SESSION->$sessionkey = $rows;
        $notifications[] = [
            $newcount > 1
                ? get_string('manualrows_added', 'local_exammanager', $newcount)
                : get_string('manualrow_added', 'local_exammanager'),
            'success',
        ];
    }
}

if ($action === 'deleterow' && confirm_sesskey()) {
    if (!empty($SESSION->$lockkey)) {
        $notifications[] = [get_string('alreadylockedmsg', 'local_exammanager'), 'warning'];
    } else if (!empty($SESSION->$sessionkey) && is_array($SESSION->$sessionkey)) {
        // Keep the edits made on the other rows before removing the selected one.
        $rows = $syncpostedrows($SESSION->$sessionkey);
        $target = $rows[$removerowindex] ?? null;
        if ($target !== null && ($target['status'] ?? '') !== 'PROGRAMMED') {
            unset($rows[$removerowindex]);
            $rows = array_values($rows);
            // Codes are shared per course + date: recompute them without the removed row.
            $rows = \local_exammanager\util::assign_shared_generated_codes($rows, true, $allowsharedcodes);
            $notifications[] = [get_string('manualrow_deleted', 'local_exammanager'), 'success'];
        }
        $SESSION->$sessionkey = $rows;
        if (empty($rows)) {
            unset($SESSION->$sessionkey);
        }
    }
}

// Duplicate one row / operations on the selected rows.
if (in_array($action, ['duplicaterow', 'selapply', 'selduplicate', 'seldelete'], true) && confirm_sesskey()) {
    if (!empty($SESSION->$lockkey)) {
        $notifications[] = [get_string('alreadylockedmsg', 'local_exammanager'), 'warning'];
    } else if (!empty($SESSION->$sessionkey) && is_array($SESSION->$sessionkey)) {
        // Keep the edits made in the table before running the operation.
        $rows = $syncpostedrows($SESSION->$sessionkey);
        $message = '';
        $messagetype = 'success';

        if ($action === 'duplicaterow') {
            if (isset($rows[$duplicaterowindex])) {
                array_splice($rows, $duplicaterowindex + 1, 0, [$copyrow($rows[$duplicaterowindex])]);
                $message = get_string('rowduplicated', 'local_exammanager');
            }
        } else {
            $indexes = $getselectedindexes($rows);

            if (empty($indexes)) {
                $message = get_string('bulk_noselection', 'local_exammanager');
                $messagetype = 'warning';
            } else if ($action === 'selduplicate') {
                // From the last to the first, so that the indexes stay valid.
                foreach (array_reverse($indexes) as $idx) {
                    array_splice($rows, $idx + 1, 0, [$copyrow($rows[$idx])]);
                }
                $message = get_string('bulk_duplicated', 'local_exammanager', count($indexes));
            } else if ($action === 'seldelete') {
                foreach ($indexes as $idx) {
                    unset($rows[$idx]);
                }
                $rows = array_values($rows);
                $message = get_string('bulk_deleted', 'local_exammanager', count($indexes));
            } else {
                // Same values for all the selected rows; empty fields are left unchanged.
                $bulk = $_POST['bulk'] ?? [];
                if (!is_array($bulk)) {
                    $bulk = [];
                }
                $values = [];
                foreach (['open_time', 'close_time'] as $field) {
                    $value = trim((string)($bulk[$field] ?? ''));
                    if ($value !== '') {
                        $normalized = \local_exammanager\util::to_datetime_local_value($value);
                        $values[$field] = $normalized !== '' ? $normalized : $value;
                    }
                }
                // Empty = duration not changed in the selected rows; 0 = no time limit.
                $timelimit = \local_exammanager\util::parse_time_limit_minutes($bulk['time_limit'] ?? '');
                if (is_int($timelimit)) {
                    $values['time_limit'] = (string)$timelimit;
                }
                foreach (['access_code_action', 'seb_action'] as $field) {
                    $value = trim((string)($bulk[$field] ?? ''));
                    if (in_array($value, ['keep', 'generate', 'disable'], true)) {
                        $values[$field] = $value;
                    }
                }

                if (empty($values)) {
                    $message = get_string('bulk_nothingtoapply', 'local_exammanager');
                    $messagetype = 'warning';
                } else {
                    foreach ($indexes as $idx) {
                        foreach ($values as $field => $value) {
                            $rows[$idx][$field] = $value;
                        }
                    }
                    $message = get_string('bulk_applied', 'local_exammanager', count($indexes));
                }
            }
        }

        $rows = $revalidaterows($rows);
        $SESSION->$sessionkey = $rows;
        if (empty($rows)) {
            unset($SESSION->$sessionkey);
        }
        if ($message !== '') {
            $notifications[] = [$message, $messagetype];
        }
    }
}

// Program.
if ($action === 'program' && confirm_sesskey()) {
    if (!empty($SESSION->$lockkey)) {
        $notifications[] = [get_string('alreadylockedmsg', 'local_exammanager'), 'warning'];
    } else if (!empty($SESSION->$sessionkey) && is_array($SESSION->$sessionkey)) {
        $rows = $SESSION->$sessionkey;
        $used = [];

        $editedrows = $_POST['rowedit'] ?? [];
        if (!is_array($editedrows)) {
            $editedrows = [];
        }
        $rows = $applyrowoverrides($rows, $editedrows);

        $selectedquizids = $_POST['selected_quizid'] ?? [];
        if (!is_array($selectedquizids)) {
            $selectedquizids = [];
        }

        foreach ($rows as $idx => &$row) {
            if (isset($selectedquizids[$idx]) && (int)$selectedquizids[$idx] > 0) {
                $row['selected_quizid'] = (int)$selectedquizids[$idx];

                $selectedquiz = $DB->get_record('quiz', ['id' => (int)$selectedquizids[$idx]], 'id, name', IGNORE_MISSING);
                if ($selectedquiz) {
                    $row['quiz_name'] = $selectedquiz->name;
                }
            }

            [$valid, $msg] = \local_exammanager\util::validate_row($row);
            if (!$valid) {
                $row['status'] = 'ERROR';
                $row['message'] = $msg;
                $row['access_code'] = '';
                $row['seb_exit_code'] = '';
            } else if (($row['status'] ?? '') !== 'PROGRAMMED') {
                $row['status'] = 'READY';
                $row['message'] = get_string('readytoprogrammsg', 'local_exammanager');
            }
        }
        unset($row);

        $rows = \local_exammanager\util::assign_shared_generated_codes($rows, true, $allowsharedcodes);

        foreach ($rows as $idx => &$row) {
            if (($row['status'] ?? '') === 'ERROR') {
                continue;
            }

            $out = \local_exammanager\manager::program_row($row, $used);
            $row['status'] = $out['status'] ?? 'ERROR';
            $row['message'] = $out['message'] ?? get_string('unknownerror', 'local_exammanager');
            $row['access_code'] = $out['access_code'] ?? ($row['access_code'] ?? '');
            $row['seb_exit_code'] = $out['seb_exit_code'] ?? ($row['seb_exit_code'] ?? '');
            if (!empty($out['quiz_name'])) {
                $row['quiz_name'] = $out['quiz_name'];
            }
        }
        unset($row);

        $SESSION->$sessionkey = $rows;

        // Export files.
        $base = make_temp_directory('local_exammanager/' . $USER->id);

        $csv = $base . '/exams.csv';
        $excel = $base . '/exams.xlsx';
        $log = $base . '/execution.txt';

        try {
            \local_exammanager\exporter::export_csv($rows, $csv);
        } catch (Throwable $e) {
            // The planning is already programmed: a failed export must not hide the result.
            debugging('ExamManager export error: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }

        try {
            \local_exammanager\exporter::export_excel($rows, $excel);
        } catch (Throwable $e) {
            // The planning is already programmed: a failed export must not hide the result.
            debugging('ExamManager export error: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }

        try {
            \local_exammanager\exporter::export_log($rows, $log);
        } catch (Throwable $e) {
            // The planning is already programmed: a failed export must not hide the result.
            debugging('ExamManager export error: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }

        $hasdownloads = true;

        // Lock: no further editing or reprogramming without uploading a new file.
        $SESSION->$lockkey = 1;

        $notifications[] = [get_string('processingdone', 'local_exammanager'), 'success'];
    }
}

// Load session results.
if (empty($rows) && !empty($SESSION->$sessionkey) && is_array($SESSION->$sessionkey)) {
    $rows = $SESSION->$sessionkey;
}

// Export files already written for this operation.
if (!empty($rows) && !$hasdownloads && $action !== 'preview') {
    $base = make_temp_directory('local_exammanager/' . $USER->id);
    foreach (['exams.csv', 'exams.xlsx', 'execution.txt'] as $exportname) {
        $hasdownloads = $hasdownloads || file_exists($base . '/' . $exportname);
    }
}

$islocked = !empty($SESSION->$lockkey);
if (!empty($rows) && $islocked) {
    $notifications[] = [get_string('lockednoticemsg', 'local_exammanager'), 'info'];
}

$programmingpage = new \local_exammanager\output\programming_page(
    $rows,
    $islocked,
    $allowsharedcodes,
    $notifications,
    $hasdownloads
);

echo $OUTPUT->header();
echo $OUTPUT->render_from_template(
    'local_exammanager/programming',
    $programmingpage->export_for_template($OUTPUT)
);
echo $OUTPUT->footer();
