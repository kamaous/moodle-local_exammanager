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

use local_exammanager\activity_planner;
use local_exammanager\util;
use moodle_url;
use renderer_base;

/**
 * Access restrictions page: grouped restrictions and content of a course.
 *
 * @package    local_exammanager
 * @copyright  2026 KAMA <ousmane.kama@unchk.edu.sn>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class activities_page implements \renderable, \templatable {
    /** @var string Course shortname searched by the user. */
    protected $shortname;

    /** @var \stdClass|null Course found. */
    protected $course;

    /** @var array Rows of the grouped restrictions preview. */
    protected $bulkrows;

    /** @var array Notifications to display: list of [message, type]. */
    protected $notifications;

    /** @var array Sections and activities, by course shortname. */
    protected $targetcache = [];

    /**
     * Constructor.
     *
     * @param string $shortname Course shortname searched by the user.
     * @param \stdClass|null $course Course found.
     * @param array $bulkrows Rows of the grouped restrictions preview.
     * @param array $notifications List of [message, type].
     */
    public function __construct(string $shortname, ?\stdClass $course, array $bulkrows, array $notifications) {
        $this->shortname = $shortname;
        $this->course = $course;
        $this->bulkrows = $bulkrows;
        $this->notifications = $notifications;
    }

    /**
     * Exports the data for the local_exammanager/activities template.
     *
     * @param renderer_base $output Renderer.
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        return [
            'nav' => navbar::export('activities'),
            'hero' => [
                'title' => get_string('activitiesplanning', 'local_exammanager'),
                'subtitle' => get_string('activities_hero_subtitle', 'local_exammanager'),
                'hasactions' => false,
                'actions' => [],
            ],
            'notifications' => template_helper::notifications($output, $this->notifications),
            'sesskey' => sesskey(),
            'shortname' => $this->shortname,
            'maxrows' => util::MAX_MANUAL_ROWS,
            'templateurl' => (new moodle_url(
                '/local/exammanager/download_activity_template.php',
                ['sesskey' => sesskey()]
            ))->out(false),
            'manualentry' => [
                'startaction' => 'bulkmanualstart',
                'inputid' => 'exammanager-bulk-manual-rowcount',
                'help' => get_string('manualentry_activities_help', 'local_exammanager'),
                'hasshortname' => true,
            ],
            'hasbulk' => !empty($this->bulkrows),
            'bulk' => $this->export_bulk(),
            'coursenotfound' => $this->shortname !== '' && !$this->course,
            'hascourse' => !empty($this->course),
            'course' => $this->course ? $this->export_course() : [],
        ];
    }

    /**
     * Lists the restriction types.
     *
     * @return array
     */
    protected function kinds(): array {
        $kinds = [];
        foreach (['date', 'grade', 'profile', 'set', 'remove'] as $kind) {
            $kinds[$kind] = get_string('restrictionkind_' . $kind, 'local_exammanager');
        }

        return $kinds;
    }

    /**
     * Lists the types of items a restriction can be applied to.
     *
     * @return array
     */
    protected function target_types(): array {
        return [
            'sections' => get_string('targettype_sections', 'local_exammanager'),
            'activities' => get_string('targettype_activities', 'local_exammanager'),
        ];
    }

    /**
     * Lists the comparison operators of a profile restriction.
     *
     * @return array
     */
    protected function profile_operators(): array {
        $operators = [];
        foreach (['isequalto', 'contains', 'doesnotcontain', 'startswith', 'endswith', 'isempty', 'isnotempty'] as $operator) {
            $operators[$operator] = get_string('profileop_' . $operator, 'local_exammanager');
        }

        return $operators;
    }

    /**
     * Prepares the grouped restrictions preview.
     *
     * @return array
     */
    protected function export_bulk(): array {
        $nochange = ['' => get_string('bulk_nochange', 'local_exammanager')];
        $readycount = 0;
        $rows = [];
        foreach ($this->bulkrows as $index => $bulkrow) {
            if (($bulkrow['status'] ?? '') === 'READY') {
                $readycount++;
            }
            $rows[] = $this->export_bulk_row((int)$index, $bulkrow);
        }

        return [
            'linescount' => get_string('linescount', 'local_exammanager', count($rows)),
            'readycount' => get_string('readycountlabel', 'local_exammanager', $readycount),
            'canapply' => $readycount > 0,
            'bulkkindoptions' => template_helper::options($nochange + $this->kinds(), ''),
            'bulkdirectionoptions' => template_helper::options($nochange + [
                'from' => get_string('direction_from', 'local_exammanager'),
                'until' => get_string('direction_until', 'local_exammanager'),
            ], ''),
            'bulkdisplayoptions' => template_helper::options($nochange + [
                '1' => get_string('yeslabel', 'local_exammanager'),
                '0' => get_string('nolabel', 'local_exammanager'),
            ], ''),
            'bulkrows' => $rows,
        ];
    }

    /**
     * Prepares one row of the grouped restrictions preview.
     *
     * @param int $index Row index.
     * @param array $bulkrow Preview row.
     * @return array
     */
    protected function export_bulk_row(int $index, array $bulkrow): array {
        $source = isset($bulkrow['source_row']) && is_array($bulkrow['source_row']) ? $bulkrow['source_row'] : [];
        $status = (string)($bulkrow['status'] ?? '');
        $kind = (string)($source['restriction_type'] ?? 'date');
        $isset = $kind === 'set';
        $targets = $this->get_targets((string)($source['course_shortname'] ?? ''));
        $yesno = [
            '' => get_string('nolabel', 'local_exammanager'),
            '1' => get_string('yeslabel', 'local_exammanager'),
        ];

        return [
            'index' => $index,
            'rownum' => (string)($bulkrow['rownum'] ?? ''),
            'selectlabel' => get_string('bulk_selectrow', 'local_exammanager', $index + 1),
            'course' => (string)($source['course_shortname'] ?? ''),
            'targetoptions' => template_helper::options($this->target_types(), (string)($source['target_type'] ?? '')),
            'sectioncurrent' => (string)($source['section'] ?? ''),
            'sectionoptions' => $this->options_with_imported(
                ['' => get_string('activitytargets_choosesection', 'local_exammanager')] + $targets['sections'],
                $this->resolve_section((string)($source['section'] ?? ''), $targets['sections'])
            ),
            'activitycurrent' => (string)($source['activity'] ?? ''),
            'activityoptions' => $this->options_with_imported(
                ['' => get_string('activitytargets_chooseactivity', 'local_exammanager')] + $targets['activities'],
                (string)($source['activity'] ?? '')
            ),
            'activitydisabled' => (string)($source['target_type'] ?? '') !== 'activities',
            'kindoptions' => template_helper::options($this->kinds(), $kind),
            'displayoptions' => template_helper::options([
                '1' => get_string('yeslabel', 'local_exammanager'),
                '0' => get_string('nolabel', 'local_exammanager'),
            ], (string)($source['show'] ?? '')),
            'showdate' => $kind === 'date' || ($isset && !empty($source['set_date'])),
            'showgrade' => $kind === 'grade' || ($isset && !empty($source['set_grade'])),
            'showprofile' => $kind === 'profile' || ($isset && !empty($source['set_profile'])),
            'showset' => $isset,
            'showremove' => $kind === 'remove',
            'directionoptions' => template_helper::options([
                'from' => get_string('direction_from', 'local_exammanager'),
                'until' => get_string('direction_until', 'local_exammanager'),
            ], (string)($source['date_direction'] ?? '')),
            'datetime' => (string)($source['date_time'] ?? ''),
            'gradeitem' => (string)($source['grade_item'] ?? ''),
            'grademin' => (string)($source['grade_min'] ?? ''),
            'grademax' => (string)($source['grade_max'] ?? ''),
            'profilefield' => (string)($source['profile_field'] ?? ''),
            'operatoroptions' => template_helper::options(
                $this->profile_operators(),
                (string)($source['profile_operator'] ?? '')
            ),
            'profilevalue' => (string)($source['profile_value'] ?? ''),
            'setoperatoroptions' => template_helper::options([
                '&' => get_string('andlabel', 'local_exammanager'),
                '|' => get_string('orlabel', 'local_exammanager'),
            ], (string)($source['set_operator'] ?? '')),
            'setdateoptions' => template_helper::options($yesno, (string)($source['set_date'] ?? '')),
            'setgradeoptions' => template_helper::options($yesno, (string)($source['set_grade'] ?? '')),
            'setprofileoptions' => template_helper::options($yesno, (string)($source['set_profile'] ?? '')),
            'targetlabel' => (string)($bulkrow['target_label'] ?? ''),
            'restrictionlabel' => (string)($bulkrow['restriction_label'] ?? ''),
            'statuslabel' => util::get_status_label($status),
            'statusok' => in_array($status, ['READY', 'APPLIED'], true),
            'message' => (string)($bulkrow['message'] ?? ''),
        ];
    }

    /**
     * Builds the options of a select, keeping the imported value even when it does not match any choice.
     *
     * @param array $choices Labels, by value.
     * @param string $selected Selected value.
     * @return array
     */
    protected function options_with_imported(array $choices, string $selected): array {
        if ($selected !== '' && !array_key_exists($selected, $choices)) {
            $choices = [$selected => get_string('importedvalue', 'local_exammanager', $selected)] + $choices;
        }

        return template_helper::options($choices, $selected);
    }

    /**
     * Finds the section number matching the value read from the file (number or label).
     *
     * @param string $value Value read from the file.
     * @param array $sections Section labels, by number.
     * @return string The section number, or the value itself when nothing matches.
     */
    protected function resolve_section(string $value, array $sections): string {
        if ($value === '' || array_key_exists($value, $sections)) {
            return $value;
        }

        $needle = \core_text::strtolower(trim($value));
        foreach ($sections as $number => $label) {
            if (\core_text::strtolower(trim($label)) === $needle) {
                return (string)$number;
            }
        }

        return $value;
    }

    /**
     * Lists the sections and the activities of a course.
     *
     * @param string $shortname Course shortname.
     * @return array
     */
    protected function get_targets(string $shortname): array {
        $shortname = trim($shortname);
        if (isset($this->targetcache[$shortname])) {
            return $this->targetcache[$shortname];
        }

        $targets = ['sections' => [], 'activities' => []];
        $course = $shortname !== '' ? activity_planner::get_course_by_shortname($shortname) : null;
        if ($course) {
            foreach (activity_planner::get_course_sections($course) as $section) {
                $targets['sections'][(string)$section['sectionnum']] = (string)$section['label'];
            }
            foreach (activity_planner::get_course_activities($course) as $activity) {
                $name = (string)$activity['name'];
                if (!isset($targets['activities'][$name])) {
                    $targets['activities'][$name] = $activity['sectionlabel'] . ' - ' . $name;
                }
            }
        }

        $this->targetcache[$shortname] = $targets;
        return $targets;
    }

    /**
     * Prepares the content of the course and the restriction form.
     *
     * @return array
     */
    protected function export_course(): array {
        $sections = [];
        foreach (activity_planner::get_course_sections($this->course) as $section) {
            $sections[] = [
                'id' => (int)$section['id'],
                'label' => $section['label'],
                'activitycount' => (int)$section['activitycount'],
                'visible' => (bool)$section['visible'],
                'restricted' => $section['availability'] !== '',
            ];
        }

        $activities = activity_planner::get_course_activities($this->course);
        $groups = [];
        foreach ($activities as $activity) {
            $key = 'section-' . (int)$activity['sectionnum'];
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'sectionkey' => $key,
                    'sectionlabel' => (string)$activity['sectionlabel'],
                    'activities' => [],
                ];
            }
            $groups[$key]['activities'][] = [
                'id' => (int)$activity['id'],
                'name' => $activity['name'],
                'url' => $activity['url'] !== '' ? (new moodle_url($activity['url']))->out(false) : '',
                'modname' => $activity['modname'],
                'visible' => (bool)$activity['visible'],
                'restricted' => $activity['availability'] !== '',
            ];
        }

        $gradeoptions = ['' => get_string('choosegradeitem', 'local_exammanager')];
        foreach (activity_planner::get_grade_items((int)$this->course->id) as $item) {
            $gradeoptions[(string)$item['id']] = $item['label'];
        }

        $profileoptions = ['' => get_string('choosefield', 'local_exammanager')];
        foreach (activity_planner::get_profile_fields() as $field) {
            $profileoptions[$field['value']] = $field['label'];
        }

        return [
            'fullname' => format_string($this->course->fullname, true, ['escape' => false]),
            'courseshortname' => $this->course->shortname,
            'sectionscount' => get_string('sectionscount', 'local_exammanager', count($sections)),
            'activitiescount' => get_string('activitiescount', 'local_exammanager', count($activities)),
            'targetoptions' => template_helper::options($this->target_types(), 'sections'),
            'hassections' => !empty($sections),
            'sections' => $sections,
            'hasactivities' => !empty($groups),
            'activitygroups' => array_values($groups),
            'kindoptions' => template_helper::options($this->kinds(), 'date'),
            'hasgradeitems' => count($gradeoptions) > 1,
            'directionoptions' => template_helper::options([
                'from' => get_string('direction_from_long', 'local_exammanager'),
                'until' => get_string('direction_until_long', 'local_exammanager'),
            ], 'from'),
            'gradeoptions' => template_helper::options($gradeoptions, ''),
            'profileoptions' => template_helper::options($profileoptions, ''),
            'operatoroptions' => template_helper::options($this->profile_operators(), 'isequalto'),
            'setoperatoroptions' => template_helper::options([
                '&' => get_string('alllogic_and', 'local_exammanager'),
                '|' => get_string('anylogic_or', 'local_exammanager'),
            ], '&'),
            'simplefields' => ['prefix' => ''],
            'setfields' => ['prefix' => 'set_'],
        ];
    }
}
