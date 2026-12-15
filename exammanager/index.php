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

// "Allow shared codes" option: remembered in session, enabled by default.
if (!isset($SESSION->$sharedcodeskey)) {
    $SESSION->$sharedcodeskey = 1;
}
if (in_array($action, $tableactions, true) && confirm_sesskey()) {
    $SESSION->$sharedcodeskey = optional_param('allow_shared_codes', 0, PARAM_BOOL) ? 1 : 0;
}
$allowsharedcodes = !empty($SESSION->$sharedcodeskey);

$rows = [];
$downloads = [];

$apply_row_overrides = function(array $rows, array $postedrows): array {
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
            'seb_action'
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

/**
 * Builds an empty planning row for manual entry (no file upload needed).
 */
$blank_row = function(): array {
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

/**
 * Tells whether a row has already been programmed (read-only).
 */
$is_programmed = function(array $row): bool {
    return in_array(($row['status'] ?? ''), ['PROGRAMMÉ', 'PROGRAMMED'], true);
};

/**
 * Re-validates the rows that are not programmed yet and reassigns the generated codes.
 */
$revalidate_rows = function(array $rows) use ($allowsharedcodes, $is_programmed): array {
    foreach ($rows as &$row) {
        if ($is_programmed($row)) {
            continue;
        }

        list($valid, $msg) = \local_exammanager\util::validate_row($row);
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

/**
 * Returns the indexes of the rows ticked in the preview table (programmed rows excluded).
 */
$get_selected_indexes = function(array $rows) use ($is_programmed): array {
    $selected = optional_param_array('selectedrows', [], PARAM_INT);
    $indexes = [];
    foreach ($selected as $idx) {
        $idx = (int)$idx;
        if (isset($rows[$idx]) && !$is_programmed($rows[$idx])) {
            $indexes[$idx] = $idx;
        }
    }
    ksort($indexes);

    return array_values($indexes);
};

/**
 * Builds a copy of a row, ready to be edited (status and generated codes are recomputed).
 */
$copy_row = function(array $row): array {
    unset($row['status'], $row['message']);
    $row['access_code'] = '';
    $row['seb_exit_code'] = '';

    return $row;
};

/**
 * Applies the values posted from the preview table (edited fields and selected quizzes)
 * to the session rows, then re-validates them and reassigns the generated codes.
 */
$sync_posted_rows = function(array $rows) use ($apply_row_overrides, $revalidate_rows, $is_programmed): array {
    global $DB;

    $editedrows = $_POST['rowedit'] ?? [];
    if (!is_array($editedrows)) {
        $editedrows = [];
    }
    $rows = $apply_row_overrides($rows, $editedrows);

    $selectedquizids = $_POST['selected_quizid'] ?? [];
    if (!is_array($selectedquizids)) {
        $selectedquizids = [];
    }
    foreach ($rows as $idx => &$row) {
        if ($is_programmed($row)) {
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

    return $revalidate_rows($rows);
};

/**
 * Removes the export files of the previous operation.
 */
$reset_exports = function() use ($USER): void {
    $base = make_temp_directory('local_exammanager/' . $USER->id);
    foreach (['examens.csv', 'examens.xlsx', 'execution.txt'] as $f) {
        if (file_exists($base . '/' . $f)) {
            unlink($base . '/' . $f);
        }
    }
};

echo $OUTPUT->header();
echo html_writer::start_div('local-exammanager-app');
echo \local_exammanager\output\navbar::render('programming');

echo $OUTPUT->render_from_template('local_exammanager/hero', [
    'title' => get_string('index_hero_title', 'local_exammanager'),
    'subtitle' => get_string('index_hero_subtitle', 'local_exammanager'),
]);

echo '<div class="local-exammanager-panel">';

/* ========================
UPLOAD FORM
======================== */
echo '<br><br>';
echo '<a href="' . new moodle_url('/local/exammanager/download_template.php', ['sesskey' => sesskey()]) . '" class="btn btn-secondary">';
echo get_string('downloadexceltemplate', 'local_exammanager');
echo '</a>';

echo '<form method="post" enctype="multipart/form-data">';
echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
echo '<input type="hidden" name="action" value="preview">';

echo '<div class="local-exammanager-dropzone">';
echo '<div><strong>' . get_string('dropzonelabel', 'local_exammanager') . '</strong></div>';
echo '<div class="local-exammanager-muted small">' . get_string('dateformathint', 'local_exammanager') . '</div>';
echo '<input type="file" name="planningfile" accept=".csv,.xlsx,.xls" required>';
echo '</div>';

echo '<div class="form-check" style="margin-top:10px;">';
echo '<input type="checkbox" class="form-check-input" id="allow-shared-codes-upload" name="allow_shared_codes" value="1"' . ($allowsharedcodes ? ' checked' : '') . '>';
echo '<label class="form-check-label" for="allow-shared-codes-upload">' . get_string('allowsharedcodes', 'local_exammanager') . '</label>';
echo '<div class="local-exammanager-muted small">' . get_string('allowsharedcodes_help', 'local_exammanager') . '</div>';
echo '</div>';

echo '<br>';
echo '<button class="btn btn-primary">' . get_string('previewplanning', 'local_exammanager') . '</button>';
echo '</form>';

/* ========================
MANUAL ENTRY (no file)
======================== */
echo '<div class="local-exammanager-manualentry">';
echo '<h4>' . get_string('manualentry_title', 'local_exammanager') . '</h4>';
echo '<div class="local-exammanager-muted small">' . get_string('manualentry_help', 'local_exammanager') . '</div>';
echo '<form method="post" style="margin-top:8px;">';
echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
echo '<input type="hidden" name="action" value="manualstart">';
echo '<div class="local-exammanager-rowcount">';
echo '<label for="exammanager-manual-rowcount">' . get_string('manualrow_count', 'local_exammanager') . '</label>';
echo html_writer::empty_tag('input', [
    'type' => 'number',
    'id' => 'exammanager-manual-rowcount',
    'name' => 'rowcount',
    'value' => '1',
    'min' => '1',
    'max' => (string)\local_exammanager\util::MAX_MANUAL_ROWS,
    'step' => '1',
    'class' => 'form-control',
]);
echo '<button class="btn btn-outline-primary" type="submit">' . get_string('manualentry_start', 'local_exammanager') . '</button>';
echo '</div>';
echo '</form>';
echo '</div>';


/* ========================
PREVIEW
======================== */
if ($action === 'preview' && confirm_sesskey()) {

    if (!isset($_FILES['planningfile']) || empty($_FILES['planningfile']['tmp_name'])) {
        echo $OUTPUT->notification(get_string('nofile', 'local_exammanager'), 'notifyproblem');
    } else {

        try {

            // =======================
            // RESET PREVIOUS EXPORTS
            // =======================
            $base = make_temp_directory('local_exammanager/' . $USER->id);

            $oldfiles = [
                $base . '/examens.csv',
                $base . '/examens.xlsx',
                $base . '/execution.txt'
            ];

            foreach ($oldfiles as $f) {
                if (file_exists($f)) {
                    unlink($f);
                }
            }

            // =======================
            // FILE PREPARATION
            // =======================
            $tmp = $_FILES['planningfile']['tmp_name'];
            $name = $_FILES['planningfile']['name'];

            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

            if (!$ext) {
                throw new moodle_exception(get_string('cannotdetectfiletype', 'local_exammanager'));
            }

            // Create a temporary file with the correct extension.
            $newfile = $tmp . '.' . $ext;

            if (!copy($tmp, $newfile)) {
                throw new moodle_exception(get_string('filecopyerror', 'local_exammanager'));
            }

            // =======================
            // FILE READING
            // =======================
            $rows = \local_exammanager\reader::read_rows($newfile);

            if (empty($rows)) {
                throw new moodle_exception(get_string('fileemptyorinvalid', 'local_exammanager'));
            }

            $used = [];

            // =======================
            // VALIDATION + GENERATION
            // =======================
            foreach ($rows as &$row) {

                list($valid, $msg) = \local_exammanager\util::validate_row($row);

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

            // =======================
            // SESSION STORAGE
            // =======================
            $SESSION->$sessionkey = $rows;
            $SESSION->$lockkey = 0; // New file uploaded: new operation, unlock.

            $errorcount = count(array_filter($rows, function(array $row): bool {
                return ($row['status'] ?? '') === 'ERROR';
            }));
            echo $OUTPUT->notification(
                $errorcount > 0
                    ? get_string('previewwitherrors', 'local_exammanager',
                        (object)['errors' => $errorcount, 'total' => count($rows)])
                    : get_string('previewcompletedmsg', 'local_exammanager'),
                $errorcount > 0 ? 'notifywarning' : 'notifysuccess'
            );

        } catch (Throwable $e) {

            // The previous preview must not be shown again: it would look like the content of this file.
            $rows = [];
            unset($SESSION->$sessionkey);
            $SESSION->$lockkey = 0;

            debugging('ExamManager preview error: ' . $e->getMessage(), DEBUG_DEVELOPER);
            echo $OUTPUT->notification(get_string('previewerrormsg', 'local_exammanager'), 'notifyproblem');
        }
    }
}


if ($action === 'refreshrows' && confirm_sesskey()) {

    if (!empty($SESSION->$lockkey)) {
        echo $OUTPUT->notification(get_string('alreadylockedmsg', 'local_exammanager'), 'notifywarning');
    } else if (!empty($SESSION->$sessionkey) && is_array($SESSION->$sessionkey)) {
        $rows = $sync_posted_rows($SESSION->$sessionkey);
        $SESSION->$sessionkey = $rows;
        echo $OUTPUT->notification(get_string('previewupdatedmsg', 'local_exammanager'), 'notifysuccess');
    }
}

/* ========================
MANUAL ENTRY: START / ADD ROW / DELETE ROW
======================== */
if ($action === 'manualstart' && confirm_sesskey()) {
    // New manual planning: same as uploading a new file, the previous operation is closed.
    $reset_exports();
    $rows = [];
    $newcount = \local_exammanager\util::get_manual_row_count();
    for ($i = 0; $i < $newcount; $i++) {
        $rows[] = $blank_row();
    }
    $SESSION->$sessionkey = $rows;
    $SESSION->$lockkey = 0;
    echo $OUTPUT->notification(get_string('manualentry_started', 'local_exammanager'), 'notifysuccess');
}

if (in_array($action, ['addrow', 'addrows'], true) && confirm_sesskey()) {
    if (!empty($SESSION->$lockkey)) {
        echo $OUTPUT->notification(get_string('alreadylockedmsg', 'local_exammanager'), 'notifywarning');
    } else {
        $rows = (!empty($SESSION->$sessionkey) && is_array($SESSION->$sessionkey))
            ? $sync_posted_rows($SESSION->$sessionkey)
            : [];
        // "Add a row" adds one row; "Add rows" adds the number typed next to it.
        $newcount = ($action === 'addrows') ? \local_exammanager\util::get_manual_row_count() : 1;
        for ($i = 0; $i < $newcount; $i++) {
            $rows[] = $blank_row();
        }
        $SESSION->$sessionkey = $rows;
        echo $OUTPUT->notification(
            $newcount > 1
                ? get_string('manualrows_added', 'local_exammanager', $newcount)
                : get_string('manualrow_added', 'local_exammanager'),
            'notifysuccess'
        );
    }
}

if ($action === 'deleterow' && confirm_sesskey()) {
    if (!empty($SESSION->$lockkey)) {
        echo $OUTPUT->notification(get_string('alreadylockedmsg', 'local_exammanager'), 'notifywarning');
    } else if (!empty($SESSION->$sessionkey) && is_array($SESSION->$sessionkey)) {
        // Keep the edits made on the other rows before removing the selected one.
        $rows = $sync_posted_rows($SESSION->$sessionkey);
        $target = $rows[$removerowindex] ?? null;
        if ($target !== null && !in_array(($target['status'] ?? ''), ['PROGRAMMÉ', 'PROGRAMMED'], true)) {
            unset($rows[$removerowindex]);
            $rows = array_values($rows);
            // Codes are shared per course + date: recompute them without the removed row.
            $rows = \local_exammanager\util::assign_shared_generated_codes($rows, true, $allowsharedcodes);
            echo $OUTPUT->notification(get_string('manualrow_deleted', 'local_exammanager'), 'notifysuccess');
        }
        $SESSION->$sessionkey = $rows;
        if (empty($rows)) {
            unset($SESSION->$sessionkey);
        }
    }
}

/* ========================
DUPLICATE ONE ROW / OPERATIONS ON THE SELECTED ROWS
======================== */
if (in_array($action, ['duplicaterow', 'selapply', 'selduplicate', 'seldelete'], true) && confirm_sesskey()) {
    if (!empty($SESSION->$lockkey)) {
        echo $OUTPUT->notification(get_string('alreadylockedmsg', 'local_exammanager'), 'notifywarning');
    } else if (!empty($SESSION->$sessionkey) && is_array($SESSION->$sessionkey)) {
        // Keep the edits made in the table before running the operation.
        $rows = $sync_posted_rows($SESSION->$sessionkey);
        $message = '';
        $messagetype = 'notifysuccess';

        if ($action === 'duplicaterow') {
            if (isset($rows[$duplicaterowindex])) {
                array_splice($rows, $duplicaterowindex + 1, 0, [$copy_row($rows[$duplicaterowindex])]);
                $message = get_string('rowduplicated', 'local_exammanager');
            }
        } else {
            $indexes = $get_selected_indexes($rows);

            if (empty($indexes)) {
                $message = get_string('bulk_noselection', 'local_exammanager');
                $messagetype = 'notifywarning';
            } else if ($action === 'selduplicate') {
                // From the last to the first, so that the indexes stay valid.
                foreach (array_reverse($indexes) as $idx) {
                    array_splice($rows, $idx + 1, 0, [$copy_row($rows[$idx])]);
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
                    $messagetype = 'notifywarning';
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

        $rows = $revalidate_rows($rows);
        $SESSION->$sessionkey = $rows;
        if (empty($rows)) {
            unset($SESSION->$sessionkey);
        }
        if ($message !== '') {
            echo $OUTPUT->notification($message, $messagetype);
        }
    }
}

/* ========================
PROGRAM
======================== */
if ($action === 'program' && confirm_sesskey()) {

    if (!empty($SESSION->$lockkey)) {
        echo $OUTPUT->notification(get_string('alreadylockedmsg', 'local_exammanager'), 'notifywarning');
    } else if (!empty($SESSION->$sessionkey) && is_array($SESSION->$sessionkey)) {

        $rows = $SESSION->$sessionkey;
        $used = [];

        $editedrows = $_POST['rowedit'] ?? [];
        if (!is_array($editedrows)) {
            $editedrows = [];
        }
        $rows = $apply_row_overrides($rows, $editedrows);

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

            list($valid, $msg) = \local_exammanager\util::validate_row($row);
            if (!$valid) {
                $row['status'] = 'ERROR';
                $row['message'] = $msg;
                $row['access_code'] = '';
                $row['seb_exit_code'] = '';
            } else if (($row['status'] ?? '') !== 'PROGRAMMÉ') {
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

        /* =======================
        EXPORT FILES
        ======================= */
        $base = make_temp_directory('local_exammanager/' . $USER->id);

        $csv = $base . '/examens.csv';
        $excel = $base . '/examens.xlsx';
        $log = $base . '/execution.txt';

        try {
            \local_exammanager\exporter::export_csv($rows, $csv);
        } catch (Throwable $e) {
        }

        try {
            \local_exammanager\exporter::export_excel($rows, $excel);
        } catch (Throwable $e) {
        }

        try {
            \local_exammanager\exporter::export_log($rows, $log);
        } catch (Throwable $e) {
        }

        $downloads = [
            'csv' => new moodle_url('/local/exammanager/download.php', ['type' => 'csv', 'sesskey' => sesskey()]),
            'excel' => new moodle_url('/local/exammanager/download.php', ['type' => 'excel', 'sesskey' => sesskey()]),
            'log' => new moodle_url('/local/exammanager/download.php', ['type' => 'log', 'sesskey' => sesskey()]),
        ];

        // Lock: no further editing or reprogramming without uploading a new file.
        $SESSION->$lockkey = 1;

        echo $OUTPUT->notification(get_string('processingdone', 'local_exammanager'), 'notifysuccess');
    }
}

/* ========================
LOAD SESSION RESULTS
======================== */
if (empty($rows) && !empty($SESSION->$sessionkey) && is_array($SESSION->$sessionkey)) {
    $rows = $SESSION->$sessionkey;
}

/* ========================
DISPLAY RESULTS
======================== */
if (!empty($rows)) {

    echo '<h3>' . get_string('results', 'local_exammanager') . '</h3>';

    $islocked = !empty($SESSION->$lockkey);

    $isprogrammode = !$islocked && ($canprogram = array_reduce($rows, function($carry, $row) {
        return $carry || (($row['status'] ?? '') === 'READY');
    }, false));

    echo '<form method="post" id="exammanager-preview-form">';
    echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
    if (!$islocked) {
        // Default button for implicit submission (Enter key): refresh, never a row deletion.
        echo '<button type="submit" name="action" value="refreshrows" tabindex="-1" aria-hidden="true"'
            . ' style="position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden;"></button>';

        // Operations on the selected rows.
        $bulkactionoptions = [
            '' => get_string('bulk_nochange', 'local_exammanager'),
            'keep' => get_string('action_keep', 'local_exammanager'),
            'generate' => get_string('action_generate', 'local_exammanager'),
            'disable' => get_string('action_disable', 'local_exammanager'),
        ];
        echo '<div class="local-exammanager-bulkbar" data-region="exammanager-bulkbar">';
        echo '<div class="local-exammanager-bulkbar-head">';
        echo '<strong>' . get_string('bulk_title', 'local_exammanager') . '</strong>';
        echo '<span class="local-exammanager-muted small" data-region="selection-count"></span>';
        echo '</div>';
        echo '<div class="local-exammanager-bulkbar-fields">';
        echo '<label>' . get_string('open', 'local_exammanager')
            . html_writer::empty_tag('input', ['type' => 'datetime-local', 'name' => 'bulk[open_time]', 'class' => 'form-control'])
            . '</label>';
        echo '<label>' . get_string('close', 'local_exammanager')
            . html_writer::empty_tag('input', ['type' => 'datetime-local', 'name' => 'bulk[close_time]', 'class' => 'form-control'])
            . '</label>';
        echo '<label>' . get_string('col_durationminutes', 'local_exammanager')
            . html_writer::empty_tag('input', ['type' => 'number', 'name' => 'bulk[time_limit]', 'min' => '0', 'step' => '1',
                'class' => 'form-control', 'placeholder' => get_string('duration_nolimit_hint', 'local_exammanager')])
            . '</label>';
        echo '<label>' . get_string('col_accessaction', 'local_exammanager')
            . html_writer::select($bulkactionoptions, 'bulk[access_code_action]', '', false, ['class' => 'form-select custom-select'])
            . '</label>';
        echo '<label>' . get_string('col_sebaction', 'local_exammanager')
            . html_writer::select($bulkactionoptions, 'bulk[seb_action]', '', false, ['class' => 'form-select custom-select'])
            . '</label>';
        echo '</div>';
        echo '<div class="local-exammanager-bulkbar-buttons">';
        echo '<button class="btn btn-primary" type="submit" name="action" value="selapply" data-needs-selection="1">'
            . get_string('bulk_apply', 'local_exammanager') . '</button>';
        echo '<button class="btn btn-outline-primary" type="submit" name="action" value="selduplicate" data-needs-selection="1">'
            . get_string('bulk_duplicate', 'local_exammanager') . '</button>';
        echo '<button class="btn btn-outline-danger" type="submit" name="action" value="seldelete" data-needs-selection="1"'
            . ' data-confirm-delete="1">' . get_string('bulk_delete', 'local_exammanager') . '</button>';
        echo '</div>';
        echo '<div class="local-exammanager-muted small">' . get_string('bulk_help', 'local_exammanager') . '</div>';
        echo '</div>';
    }

    echo '<div class="local-exammanager-preview-wrap">';
    echo '<table class="generaltable local-exammanager-preview-table">';
    echo '<thead><tr>';
    $previewheadings = [
        [get_string('course', 'local_exammanager'), 'col-course'],
        [get_string('col_quizdetected', 'local_exammanager'), 'col-quizname'],
        [get_string('col_quiztoprogram', 'local_exammanager'), 'col-quizselect'],
        [get_string('open', 'local_exammanager'), 'col-open'],
        [get_string('close', 'local_exammanager'), 'col-close'],
        [get_string('col_durationminutes', 'local_exammanager'), 'col-duration'],
        [get_string('col_accessaction', 'local_exammanager'), 'col-accessaction'],
        [get_string('col_sebaction', 'local_exammanager'), 'col-sebaction'],
        [get_string('accesscode', 'local_exammanager'), 'col-accesscode'],
        [get_string('sebexitcode', 'local_exammanager'), 'col-sebcode'],
        [get_string('message', 'local_exammanager'), 'col-message'],
    ];
    if (!$islocked) {
        $previewheadings[] = [get_string('manualrow_actions', 'local_exammanager'), 'col-rowactions'];
    }
    if (!$islocked) {
        echo html_writer::tag('th', html_writer::empty_tag('input', [
            'type' => 'checkbox',
            'class' => 'exammanager-select-all',
            'title' => get_string('bulk_selectall', 'local_exammanager'),
            'aria-label' => get_string('bulk_selectall', 'local_exammanager'),
        ]), ['class' => 'col-select']);
    }
    foreach ($previewheadings as [$heading, $class]) {
        echo html_writer::tag('th', s($heading), ['class' => $class]);
    }
    echo '</tr></thead><tbody>';

    $actionlabels = [
        'keep' => get_string('action_keep', 'local_exammanager'),
        'generate' => get_string('action_generate', 'local_exammanager'),
        'disable' => get_string('action_disable', 'local_exammanager'),
    ];

    foreach ($rows as $idx => $r) {
        $coursevalue = trim((string)($r['course_shortname'] ?? ''));
        $selectedquizid = !empty($r['selected_quizid']) ? (int)$r['selected_quizid'] : 0;
        $quizselector = '-';
        $coursevalidity = 'missing';
        $quizrequired = '1';
        $datesvalid = '1';
        $prestatus = (string)($r['status'] ?? '');
        $premessage = (string)($r['message'] ?? '');

        // Locked row: operation finished, or this exam is already programmed -> read-only.
        $rowlocked = $islocked || in_array($prestatus, ['PROGRAMMÉ', 'PROGRAMMED'], true);
        if ($rowlocked) {
            $lockedaccess = \local_exammanager\util::normalize_access_action($r);
            $lockedseb = \local_exammanager\util::normalize_seb_action($r);
            $opendisplay = str_replace('T', ' ', \local_exammanager\util::to_datetime_local_value($r['open_time'] ?? ''));
            $opendisplay = $opendisplay !== '' ? $opendisplay : (string)($r['open_time'] ?? '');
            $closedisplay = str_replace('T', ' ', \local_exammanager\util::to_datetime_local_value($r['close_time'] ?? ''));
            $closedisplay = $closedisplay !== '' ? $closedisplay : (string)($r['close_time'] ?? '');

            echo '<tr class="exammanager-locked-row" data-row-index="' . $idx . '">';
            if (!$islocked) {
                echo html_writer::tag('td', '', ['class' => 'col-select']);
            }
            echo html_writer::tag('td', s($coursevalue), ['class' => 'col-course']);
            echo html_writer::tag('td', s((string)($r['quiz_name'] ?? '')), ['class' => 'col-quizname']);
            echo html_writer::tag('td', s((string)($r['quiz_name'] ?? '')), ['class' => 'col-quizselect']);
            echo html_writer::tag('td', s($opendisplay), ['class' => 'col-open']);
            echo html_writer::tag('td', s($closedisplay), ['class' => 'col-close']);
            $lockedduration = trim((string)($r['time_limit'] ?? ''));
            if ($lockedduration === '') {
                $lockedduration = get_string('duration_unchanged', 'local_exammanager');
            } else if ($lockedduration === '0') {
                $lockedduration = get_string('duration_nolimit', 'local_exammanager');
            }
            echo html_writer::tag('td', s($lockedduration), ['class' => 'col-duration']);
            echo html_writer::tag('td', s($actionlabels[$lockedaccess] ?? $lockedaccess), ['class' => 'col-accessaction']);
            echo html_writer::tag('td', s($actionlabels[$lockedseb] ?? $lockedseb), ['class' => 'col-sebaction']);
            echo html_writer::tag('td', s($r['access_code'] ?? ''), ['class' => 'col-accesscode']);
            echo html_writer::tag('td', s($r['seb_exit_code'] ?? ''), ['class' => 'col-sebcode']);
            echo html_writer::tag('td', '<strong>' . s($prestatus) . '</strong> ' . s($premessage), ['class' => 'col-message']);
            if (!$islocked) {
                echo html_writer::tag('td', '', ['class' => 'col-rowactions']);
            }
            echo '</tr>';
            continue;
        }

        $courseinput = html_writer::empty_tag('input', [
            'type' => 'text',
            'name' => 'rowedit[' . $idx . '][course_shortname]',
            'value' => $coursevalue,
            'class' => 'form-control exammanager-course-input',
            'style' => 'min-width:180px;'
        ]);

        $quiznameinput = html_writer::empty_tag('input', [
            'type' => 'text',
            'name' => 'rowedit[' . $idx . '][quiz_name]',
            'value' => (string)($r['quiz_name'] ?? ''),
            'class' => 'form-control exammanager-quizname-input',
            'style' => 'min-width:220px;'
        ]);

        $openinput = html_writer::empty_tag('input', [
            'type' => 'datetime-local',
            'name' => 'rowedit[' . $idx . '][open_time]',
            'value' => \local_exammanager\util::to_datetime_local_value($r['open_time'] ?? ''),
            'class' => 'form-control exammanager-open-input',
            'style' => 'min-width:210px;'
        ]);

        $closeinput = html_writer::empty_tag('input', [
            'type' => 'datetime-local',
            'name' => 'rowedit[' . $idx . '][close_time]',
            'value' => \local_exammanager\util::to_datetime_local_value($r['close_time'] ?? ''),
            'class' => 'form-control exammanager-close-input',
            'style' => 'min-width:210px;'
        ]);

        $timelimitinput = html_writer::empty_tag('input', [
            'type' => 'number',
            'name' => 'rowedit[' . $idx . '][time_limit]',
            'value' => (string)($r['time_limit'] ?? ''),
            'class' => 'form-control exammanager-duration-input',
            'min' => '0',
            'step' => '1',
            'placeholder' => get_string('duration_unchanged', 'local_exammanager'),
            'title' => get_string('duration_help', 'local_exammanager'),
            'style' => 'width:110px;'
        ]);

        $accessaction = (string)($r['access_code_action'] ?? \local_exammanager\util::normalize_access_action($r));
        $accessoptions = [];
        foreach ($actionlabels as $value => $label) {
            $attrs = ['value' => $value];
            if ($accessaction === $value) {
                $attrs['selected'] = 'selected';
            }
            $accessoptions[] = html_writer::tag('option', $label, $attrs);
        }
        $accessselect = html_writer::tag('select', implode('', $accessoptions), [
            'name' => 'rowedit[' . $idx . '][access_code_action]',
            'class' => 'form-select custom-select',
            'style' => 'min-width:120px;'
        ]);

        $sebaction = (string)($r['seb_action'] ?? \local_exammanager\util::normalize_seb_action($r));
        $seboptions = [];
        foreach ($actionlabels as $value => $label) {
            $attrs = ['value' => $value];
            if ($sebaction === $value) {
                $attrs['selected'] = 'selected';
            }
            $seboptions[] = html_writer::tag('option', $label, $attrs);
        }
        $sebselect = html_writer::tag('select', implode('', $seboptions), [
            'name' => 'rowedit[' . $idx . '][seb_action]',
            'class' => 'form-select custom-select',
            'style' => 'min-width:120px;'
        ]);

        if ($coursevalue !== '') {
            $course = $DB->get_record_sql(
                "SELECT id, shortname FROM {course} WHERE LOWER(TRIM(shortname)) = LOWER(TRIM(?))",
                [$coursevalue]
            );
            if ($course) {
                $coursevalidity = 'valid';
                $quizzes = $DB->get_records_sql(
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
                if ($quizzes) {
                    $options = [];
                    $options[] = html_writer::tag('option', get_string('choosecorrectquiz', 'local_exammanager'), ['value' => '']);
                    foreach ($quizzes as $quiz) {
                        $attrs = ['value' => (int)$quiz->id];
                        if ($selectedquizid > 0 && $selectedquizid === (int)$quiz->id) {
                            $attrs['selected'] = 'selected';
                        } else if ($selectedquizid <= 0 && core_text::strtolower(trim((string)$quiz->name)) === core_text::strtolower(trim((string)($r['quiz_name'] ?? '')))) {
                            $attrs['selected'] = 'selected';
                        }
                        $options[] = html_writer::tag('option', format_string($quiz->name), $attrs);
                    }
                    $quizselector = html_writer::tag('select', implode('', $options), [
                        'name' => 'selected_quizid[' . $idx . ']',
                        'class' => 'form-select custom-select exammanager-quiz-select',
                        'style' => 'min-width:260px;'
                    ]);
                } else {
                    $quizrequired = '0';
                    $quizselector = html_writer::span(get_string('noquizfoundincourse', 'local_exammanager'), 'text-muted');
                }
            } else {
                $coursevalidity = 'invalid';
                $quizselector = html_writer::span(get_string('shortnamenotfound', 'local_exammanager'), 'text-danger');
            }
        }

        echo '<tr class="exammanager-preview-row" data-row-index="' . $idx . '" data-course-valid="' . s($coursevalidity) . '" data-quiz-required="' . s($quizrequired) . '">';
        echo html_writer::tag('td', html_writer::empty_tag('input', [
            'type' => 'checkbox',
            'name' => 'selectedrows[]',
            'value' => (string)$idx,
            'class' => 'exammanager-row-select',
            'aria-label' => get_string('bulk_selectrow', 'local_exammanager', $idx + 1),
        ]), ['class' => 'col-select']);
        echo html_writer::tag('td', $courseinput, ['class' => 'col-course']);
        echo html_writer::tag('td', $quiznameinput, ['class' => 'col-quizname']);
        echo html_writer::tag('td', $quizselector, ['class' => 'col-quizselect']);
        $datenotes = [];
        foreach (['open_time', 'close_time'] as $datefield) {
            // The browser leaves the field empty when the date is impossible: show what was read.
            $readvalue = trim((string)($r[$datefield] ?? ''));
            $datenotes[$datefield] = '';
            if ($readvalue !== '' && \local_exammanager\util::to_datetime_local_value($readvalue) === '') {
                $datenotes[$datefield] = html_writer::div(
                    s(get_string('daterefused', 'local_exammanager', $readvalue)), 'text-danger small');
            }
        }
        echo html_writer::tag('td', $openinput . $datenotes['open_time'], ['class' => 'col-open']);
        echo html_writer::tag('td', $closeinput . $datenotes['close_time'], ['class' => 'col-close']);
        echo html_writer::tag('td', $timelimitinput, ['class' => 'col-duration']);
        echo html_writer::tag('td', $accessselect, ['class' => 'col-accessaction']);
        echo html_writer::tag('td', $sebselect, ['class' => 'col-sebaction']);
        echo html_writer::tag('td', s($r['access_code'] ?? ''), ['class' => 'col-accesscode']);
        echo html_writer::tag('td', s($r['seb_exit_code'] ?? ''), ['class' => 'col-sebcode']);
        echo html_writer::tag('td', '<span class="exammanager-status-text" style="display:none;">' . s($prestatus) . '</span><span class="exammanager-message-text">' . s($premessage) . '</span><div class="exammanager-inline-errors text-danger small" style="margin-top:4px;"></div>', ['class' => 'col-message']);
        $deletebutton = html_writer::tag('button', get_string('manualrow_delete', 'local_exammanager'), [
            'type' => 'submit',
            'name' => 'removerow',
            'value' => (string)$idx,
            'class' => 'btn btn-sm btn-outline-danger',
            'formnovalidate' => 'formnovalidate',
        ]);
        $duplicatebutton = html_writer::tag('button', get_string('rowduplicate', 'local_exammanager'), [
            'type' => 'submit',
            'name' => 'duplicaterow',
            'value' => (string)$idx,
            'class' => 'btn btn-sm btn-outline-secondary',
            'formnovalidate' => 'formnovalidate',
        ]);
        echo html_writer::tag('td', $duplicatebutton . ' ' . $deletebutton, ['class' => 'col-rowactions']);
        echo '</tr>';
    }

    echo '</tbody></table>';
    echo '</div>';


    if ($islocked) {
        echo $OUTPUT->notification(get_string('lockednoticemsg', 'local_exammanager'), 'notifymessage');
    } else {
        echo '<div class="form-check" style="margin-top:12px;">';
        echo '<input type="checkbox" class="form-check-input" id="allow-shared-codes-preview" name="allow_shared_codes" value="1"' . ($allowsharedcodes ? ' checked' : '') . '>';
        echo '<label class="form-check-label" for="allow-shared-codes-preview">' . get_string('allowsharedcodes', 'local_exammanager') . '</label>';
        echo '<div class="local-exammanager-muted small">' . get_string('allowsharedcodes_help', 'local_exammanager') . '</div>';
        echo '</div>';

        echo '<div style="margin-top:12px; display:flex; gap:12px; flex-wrap:wrap;">';
        echo '<button class="btn btn-outline-primary" type="submit" name="action" value="addrow">' . get_string('manualrow_add', 'local_exammanager') . '</button>';
        echo '<span class="local-exammanager-rowcount">';
        echo html_writer::empty_tag('input', [
            'type' => 'number',
            'name' => 'rowcount',
            'value' => '5',
            'min' => '1',
            'max' => (string)\local_exammanager\util::MAX_MANUAL_ROWS,
            'step' => '1',
            'class' => 'form-control',
            'aria-label' => get_string('manualrow_count', 'local_exammanager'),
        ]);
        echo '<button class="btn btn-outline-primary" type="submit" name="action" value="addrows">' . get_string('manualrows_add', 'local_exammanager') . '</button>';
        echo '</span>';
        echo '<button class="btn btn-outline-secondary" type="submit" name="action" value="refreshrows">' . get_string('refreshpreview', 'local_exammanager') . '</button>';
        echo '<button class="btn btn-success" type="submit" name="action" value="program" id="exammanager-program-btn" ' . ($isprogrammode ? '' : 'disabled') . '>' . get_string('programexams', 'local_exammanager') . '</button>';
        echo '</div>';
        echo '<div class="local-exammanager-muted small" style="margin-top:8px;">' . get_string('manualrow_refreshhint', 'local_exammanager') . '</div>';
        echo '<div class="local-exammanager-muted small">' . get_string('duration_help', 'local_exammanager') . '</div>';

        $PAGE->requires->js_call_amd('local_exammanager/preview_validation', 'init');
        $PAGE->requires->js_call_amd('local_exammanager/row_selection', 'init', ['#exammanager-preview-form']);
    }

    echo '</form>';

    /* Also show the download links if the files already exist. */
    if (empty($downloads) && $action !== 'preview') {
        $base = make_temp_directory('local_exammanager/' . $USER->id);

        if (file_exists($base . '/examens.csv') || file_exists($base . '/examens.xlsx') || file_exists($base . '/execution.txt')) {
            $downloads = [
                'csv' => new moodle_url('/local/exammanager/download.php', ['type' => 'csv', 'sesskey' => sesskey()]),
                'excel' => new moodle_url('/local/exammanager/download.php', ['type' => 'excel', 'sesskey' => sesskey()]),
                'log' => new moodle_url('/local/exammanager/download.php', ['type' => 'log', 'sesskey' => sesskey()]),
            ];
        }
    }

    if (!empty($downloads)) {
        echo '<br><h3>' . get_string('downloadssection', 'local_exammanager') . '</h3>';
        echo html_writer::link($downloads['csv'], get_string('downloadcsv', 'local_exammanager')) . '<br>';
        echo html_writer::link($downloads['excel'], get_string('downloadexcel', 'local_exammanager')) . '<br>';
        echo html_writer::link($downloads['log'], get_string('downloadlog', 'local_exammanager')) . '<br>';
    }
}

echo '</div>';
echo html_writer::end_div();
echo $OUTPUT->footer();
