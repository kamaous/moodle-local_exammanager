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
 * Bulk course activity and section availability restriction planner.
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
$PAGE->set_url(new moodle_url('/local/exammanager/activities.php'));
$PAGE->set_title(get_string('activitiesplanning', 'local_exammanager'));
$PAGE->set_heading(get_string('pluginname', 'local_exammanager'));

$PAGE->requires->js_call_amd('local_exammanager/activity_targets', 'init');
$PAGE->requires->js_call_amd('local_exammanager/activity_apply', 'init');

global $OUTPUT;
global $SESSION, $USER;

$shortname = trim(optional_param('shortname', '', PARAM_TEXT));
$action = optional_param('action', '', PARAM_ALPHA);
// A per-row "Delete" button of the bulk preview posts the index of the row to remove.
$removebulkrow = optional_param('removebulkrow', -1, PARAM_INT);
if ($removebulkrow >= 0) {
    $action = 'bulkdeleterow';
}
// A per-row "Duplicate" button of the bulk preview posts the index of the row to copy.
$duplicatebulkrow = optional_param('duplicatebulkrow', -1, PARAM_INT);
if ($duplicatebulkrow >= 0) {
    $action = 'bulkduplicaterow';
}
$sessionkey = 'local_exammanager_activity_import_' . $USER->id;
$course = null;
$applymessage = '';
$applymessagetype = 'success';
$bulkrows = [];

if ($action === 'apply' && confirm_sesskey()) {
    $shortname = trim(optional_param('shortname', '', PARAM_TEXT));
    $course = \local_exammanager\activity_planner::get_course_by_shortname($shortname);

    if (!$course) {
        $applymessage = get_string('shortnamenotfound', 'local_exammanager');
        $applymessagetype = 'error';
    } else {
        $targettype = optional_param('targettype', 'sections', PARAM_ALPHA);
        if (!in_array($targettype, ['sections', 'activities'], true)) {
            $targettype = 'sections';
        }

        $sectionids = optional_param_array('sectionids', [], PARAM_INT);
        $cmids = optional_param_array('cmids', [], PARAM_INT);
        [$restriction, $error] = \local_exammanager\activity_planner::build_restriction_from_form($_POST);
        $showrestriction = !empty($_POST['showrestriction']);
        $removerestriction = $restriction && (string)($restriction->type ?? '') === 'remove';

        if ($targettype === 'sections' && empty($sectionids)) {
            $applymessage = get_string('selectatleastonesection', 'local_exammanager');
            $applymessagetype = 'error';
        } else if ($targettype === 'activities' && empty($cmids)) {
            $applymessage = get_string('selectatleastoneactivity', 'local_exammanager');
            $applymessagetype = 'error';
        } else if ($error !== '') {
            $applymessage = $error;
            $applymessagetype = 'error';
        } else {
            try {
                if ($targettype === 'sections') {
                    $result = \local_exammanager\activity_planner::apply_section_restriction(
                        $course,
                        $sectionids,
                        $restriction,
                        $showrestriction
                    );
                    $applymessage = $removerestriction
                        ? get_string('sectionscleaned', 'local_exammanager', (int)$result['updated'])
                        : get_string('sectionsupdated', 'local_exammanager', (int)$result['updated']);
                } else {
                    $result = \local_exammanager\activity_planner::apply_restriction(
                        $course,
                        $cmids,
                        $restriction,
                        $showrestriction
                    );
                    $applymessage = $removerestriction
                        ? get_string('activitiescleaned', 'local_exammanager', (int)$result['updated'])
                        : get_string('activitiesupdated', 'local_exammanager', (int)$result['updated']);
                }

                if ((int)$result['updated'] === 0) {
                    $applymessagetype = 'error';
                    $applymessage = get_string('nocourseitemupdated', 'local_exammanager');
                }
            } catch (Throwable $e) {
                debugging('ExamManager activity planning error: ' . $e->getMessage(), DEBUG_DEVELOPER);
                $applymessage = get_string('restrictionapplyerror', 'local_exammanager');
                $applymessagetype = 'error';
            }
        }
    }
}

if (!$course && $shortname !== '') {
    $course = \local_exammanager\activity_planner::get_course_by_shortname($shortname);
}

if ($action === 'bulkpreview' && confirm_sesskey()) {
    if (!isset($_FILES['activityfile']) || empty($_FILES['activityfile']['tmp_name'])) {
        $applymessage = get_string('nofile', 'local_exammanager');
        $applymessagetype = 'error';
    } else {
        try {
            $tmp = $_FILES['activityfile']['tmp_name'];
            $name = $_FILES['activityfile']['name'];
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

            if (!$ext) {
                throw new moodle_exception('cannotdetectfiletype', 'local_exammanager');
            }

            $newfile = $tmp . '.' . $ext;
            if (!copy($tmp, $newfile)) {
                throw new moodle_exception('filecopyerror', 'local_exammanager');
            }

            $importrows = \local_exammanager\reader::read_rows($newfile);
            $bulkrows = \local_exammanager\activity_planner::preview_import_rows($importrows, $shortname);
            $SESSION->$sessionkey = $bulkrows;
            $applymessage = get_string('bulkpreviewcompletedmsg', 'local_exammanager');
            $applymessagetype = 'success';
        } catch (Throwable $e) {
            debugging('ExamManager activity import preview error: ' . $e->getMessage(), DEBUG_DEVELOPER);
            $applymessage = get_string('bulkpreviewerrormsg', 'local_exammanager');
            $applymessagetype = 'error';
        }
    }
} else if ($action === 'bulkrefresh' && confirm_sesskey()) {
    if (empty($SESSION->$sessionkey) || !is_array($SESSION->$sessionkey)) {
        $applymessage = get_string('nopreviewtorefresh', 'local_exammanager');
        $applymessagetype = 'error';
    } else {
        $postedrows = $_POST['rowedit'] ?? [];
        if (!is_array($postedrows)) {
            $postedrows = [];
        }

        $bulkrows = \local_exammanager\activity_planner::rebuild_import_preview($SESSION->$sessionkey, $postedrows, $shortname);
        $SESSION->$sessionkey = $bulkrows;
        $applymessage = get_string('bulkpreviewrefreshedmsg', 'local_exammanager');
        $applymessagetype = 'success';
    }
} else if ($action === 'bulkapply' && confirm_sesskey()) {
    if (empty($SESSION->$sessionkey) || !is_array($SESSION->$sessionkey)) {
        $applymessage = get_string('nopreviewtoapply', 'local_exammanager');
        $applymessagetype = 'error';
    } else {
        $postedrows = $_POST['rowedit'] ?? [];
        if (!is_array($postedrows)) {
            $postedrows = [];
        }

        $bulkrows = \local_exammanager\activity_planner::rebuild_import_preview($SESSION->$sessionkey, $postedrows, $shortname);
        $applied = 0;

        foreach ($bulkrows as &$bulkrow) {
            if (($bulkrow['status'] ?? '') !== 'READY') {
                continue;
            }

            $result = \local_exammanager\activity_planner::apply_import_preview_row($bulkrow);
            $bulkrow['status'] = $result['status'];
            $bulkrow['message'] = $result['message'];
            if ($result['status'] === 'APPLIED') {
                $applied++;
            }
        }
        unset($bulkrow);

        $SESSION->$sessionkey = $bulkrows;
        $applymessage = get_string('operationsappliedmsg', 'local_exammanager', $applied);
        $applymessagetype = $applied > 0 ? 'success' : 'error';
    }
} else if ($action === 'bulkmanualstart' && confirm_sesskey()) {
    // Manual entry without file: start a new preview with one empty row.
    $bulkrows = \local_exammanager\activity_planner::add_blank_import_row(
        [],
        [],
        $shortname,
        \local_exammanager\util::get_manual_row_count()
    );
    $SESSION->$sessionkey = $bulkrows;
    $applymessage = get_string('manualentry_started', 'local_exammanager');
    $applymessagetype = 'success';
} else if (in_array($action, ['bulkaddrow', 'bulkaddrows'], true) && confirm_sesskey()) {
    $previous = (!empty($SESSION->$sessionkey) && is_array($SESSION->$sessionkey)) ? $SESSION->$sessionkey : [];
    $postedrows = $_POST['rowedit'] ?? [];
    if (!is_array($postedrows)) {
        $postedrows = [];
    }

    // The button "Add a row" adds one row; "Add rows" adds the number typed next to it.
    $newcount = ($action === 'bulkaddrows') ? \local_exammanager\util::get_manual_row_count() : 1;
    $bulkrows = \local_exammanager\activity_planner::add_blank_import_row($previous, $postedrows, $shortname, $newcount);
    $SESSION->$sessionkey = $bulkrows;
    $applymessage = $newcount > 1
        ? get_string('manualrows_added', 'local_exammanager', $newcount)
        : get_string('manualrow_added', 'local_exammanager');
    $applymessagetype = 'success';
} else if ($action === 'bulkdeleterow' && confirm_sesskey()) {
    if (empty($SESSION->$sessionkey) || !is_array($SESSION->$sessionkey)) {
        $applymessage = get_string('nopreviewtorefresh', 'local_exammanager');
        $applymessagetype = 'error';
    } else {
        $postedrows = $_POST['rowedit'] ?? [];
        if (!is_array($postedrows)) {
            $postedrows = [];
        }

        $bulkrows = \local_exammanager\activity_planner::remove_import_row(
            $SESSION->$sessionkey,
            $postedrows,
            $removebulkrow,
            $shortname
        );
        if (empty($bulkrows)) {
            unset($SESSION->$sessionkey);
        } else {
            $SESSION->$sessionkey = $bulkrows;
        }
        $applymessage = get_string('manualrow_deleted', 'local_exammanager');
        $applymessagetype = 'success';
    }
} else if (
    in_array($action, ['bulkduplicaterow', 'bulkselapply', 'bulkselduplicate', 'bulkseldelete'], true)
        && confirm_sesskey()
) {
    if (empty($SESSION->$sessionkey) || !is_array($SESSION->$sessionkey)) {
        $applymessage = get_string('nopreviewtorefresh', 'local_exammanager');
        $applymessagetype = 'error';
    } else {
        $postedrows = $_POST['rowedit'] ?? [];
        if (!is_array($postedrows)) {
            $postedrows = [];
        }
        $indexes = ($action === 'bulkduplicaterow')
            ? [$duplicatebulkrow]
            : optional_param_array('selectedbulkrows', [], PARAM_INT);
        $applymessagetype = 'success';

        if (empty($indexes)) {
            // Nothing ticked: keep the edits, change nothing else.
            $bulkrows = \local_exammanager\activity_planner::rebuild_import_preview($SESSION->$sessionkey, $postedrows, $shortname);
            $applymessage = get_string('bulk_noselection', 'local_exammanager');
            $applymessagetype = 'warning';
        } else if ($action === 'bulkduplicaterow' || $action === 'bulkselduplicate') {
            $bulkrows = \local_exammanager\activity_planner::duplicate_import_rows(
                $SESSION->$sessionkey,
                $postedrows,
                $indexes,
                $shortname
            );
            $applymessage = ($action === 'bulkduplicaterow')
                ? get_string('rowduplicated', 'local_exammanager')
                : get_string('bulk_duplicated', 'local_exammanager', count($indexes));
        } else if ($action === 'bulkseldelete') {
            $bulkrows = \local_exammanager\activity_planner::remove_import_rows(
                $SESSION->$sessionkey,
                $postedrows,
                $indexes,
                $shortname
            );
            $applymessage = get_string('bulk_deleted', 'local_exammanager', count($indexes));
        } else {
            // Same values for all the selected rows; empty fields are left unchanged.
            $bulk = $_POST['bulk'] ?? [];
            if (!is_array($bulk)) {
                $bulk = [];
            }
            $values = [];
            $restrictiontype = trim((string)($bulk['restriction_type'] ?? ''));
            if (in_array($restrictiontype, ['date', 'grade', 'profile', 'set', 'remove'], true)) {
                $values['restriction_type'] = $restrictiontype;
            }
            $direction = trim((string)($bulk['date_direction'] ?? ''));
            if (in_array($direction, ['from', 'until'], true)) {
                $values['date_direction'] = $direction;
            }
            $datetime = trim((string)($bulk['date_time'] ?? ''));
            if ($datetime !== '') {
                $values['date_time'] = $datetime;
            }
            $show = trim((string)($bulk['show'] ?? ''));
            if ($show === '0' || $show === '1') {
                $values['show'] = $show;
            }

            if (empty($values)) {
                $bulkrows = \local_exammanager\activity_planner::rebuild_import_preview(
                    $SESSION->$sessionkey,
                    $postedrows,
                    $shortname
                );
                $applymessage = get_string('bulk_nothingtoapply', 'local_exammanager');
                $applymessagetype = 'warning';
            } else {
                $bulkrows = \local_exammanager\activity_planner::apply_values_to_import_rows(
                    $SESSION->$sessionkey,
                    $postedrows,
                    $indexes,
                    $values,
                    $shortname
                );
                $applymessage = get_string('bulk_applied', 'local_exammanager', count($indexes));
            }
        }

        if (empty($bulkrows)) {
            unset($SESSION->$sessionkey);
        } else {
            $SESSION->$sessionkey = $bulkrows;
        }
    }
} else if (!empty($SESSION->$sessionkey) && is_array($SESSION->$sessionkey)) {
    $bulkrows = $SESSION->$sessionkey;
}

$notifications = $applymessage !== '' ? [[$applymessage, $applymessagetype]] : [];
$activitiespage = new \local_exammanager\output\activities_page($shortname, $course, $bulkrows, $notifications);

echo $OUTPUT->header();
echo $OUTPUT->render_from_template(
    'local_exammanager/activities',
    $activitiespage->export_for_template($OUTPUT)
);
echo $OUTPUT->footer();
