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
 * Business logic for the bulk course activity/section restriction planner.
 *
 * @package    local_exammanager
 * @copyright  2026 KAMA <ousmane.kama@unchk.edu.sn>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_exammanager;

defined('MOODLE_INTERNAL') || die();

require_once($GLOBALS['CFG']->dirroot . '/course/lib.php');

/**
 * Bulk planning of access restrictions on activities and sections.
 */
class activity_planner {
    /**
     * Finds a course by its shortname (case and surrounding spaces ignored).
     *
     * @param string $shortname Course shortname.
     * @return \stdClass|null
     */
    public static function get_course_by_shortname(string $shortname): ?\stdClass {
        global $DB;

        $shortname = trim($shortname);
        if ($shortname === '') {
            return null;
        }

        return $DB->get_record_sql(
            "SELECT *
               FROM {course}
              WHERE LOWER(TRIM(shortname)) = LOWER(TRIM(?))",
            [$shortname],
            IGNORE_MISSING
        ) ?: null;
    }

    /**
     * Lists the activities of a course, ordered by section then by name.
     *
     * @param \stdClass $course Course record.
     * @return array
     */
    public static function get_course_activities(\stdClass $course): array {
        global $DB;

        $modinfo = get_fast_modinfo($course);
        $cmrecords = $DB->get_records('course_modules', ['course' => (int)$course->id], '', 'id, availability');
        $sectioninfos = $modinfo->get_section_info_all();
        $activities = [];

        foreach ($modinfo->get_cms() as $cm) {
            if (!empty($cm->deletioninprogress)) {
                continue;
            }

            $sectionnum = (int)$cm->sectionnum;
            $sectioninfo = $sectioninfos[$sectionnum] ?? null;

            $activities[] = [
                'id' => (int)$cm->id,
                'name' => format_string($cm->name, true, ['escape' => false]),
                'modname' => (string)$cm->modname,
                'sectionnum' => $sectionnum,
                'sectionlabel' => self::get_section_label($course, $sectionnum, $sectioninfo),
                'visible' => !empty($cm->visible),
                'availability' => isset($cmrecords[$cm->id]) ? trim((string)$cmrecords[$cm->id]->availability) : '',
                'url' => !empty($cm->url) ? $cm->url->out(false) : '',
            ];
        }

        usort($activities, function (array $a, array $b): int {
            if ($a['sectionnum'] !== $b['sectionnum']) {
                return $a['sectionnum'] <=> $b['sectionnum'];
            }

            $namecompare = strcasecmp($a['name'], $b['name']);
            if ($namecompare !== 0) {
                return $namecompare;
            }

            return $a['id'] <=> $b['id'];
        });

        return $activities;
    }

    /**
     * Lists the sections of a course that contain at least one activity (and the general section).
     *
     * @param \stdClass $course Course record.
     * @return array
     */
    public static function get_course_sections(\stdClass $course): array {
        global $DB;

        $modinfo = get_fast_modinfo($course);
        $sectionrecords = $DB->get_records(
            'course_sections',
            ['course' => (int)$course->id],
            '',
            'id, section, availability, visible'
        );
        $activitycounts = [];

        foreach ($modinfo->get_cms() as $cm) {
            if (!empty($cm->deletioninprogress)) {
                continue;
            }

            $sectionnum = (int)$cm->sectionnum;
            if (!isset($activitycounts[$sectionnum])) {
                $activitycounts[$sectionnum] = 0;
            }
            $activitycounts[$sectionnum]++;
        }

        $sections = [];
        foreach ($modinfo->get_section_info_all() as $sectionnum => $sectioninfo) {
            $sectionnum = (int)$sectionnum;
            $sectionrecord = $sectionrecords[$sectioninfo->id] ?? null;
            $activitycount = (int)($activitycounts[$sectionnum] ?? 0);

            if ($sectionnum !== 0 && $activitycount === 0) {
                continue;
            }

            $sections[] = [
                'id' => (int)$sectioninfo->id,
                'sectionnum' => $sectionnum,
                'label' => self::get_section_label($course, $sectionnum, $sectioninfo),
                'visible' => $sectionrecord ? !empty($sectionrecord->visible) : !empty($sectioninfo->visible),
                'availability' => $sectionrecord ? trim((string)$sectionrecord->availability) : '',
                'activitycount' => $activitycount,
            ];
        }

        usort($sections, function (array $a, array $b): int {
            return $a['sectionnum'] <=> $b['sectionnum'];
        });

        return $sections;
    }

    /**
     * Builds the label of a section, or of a tile for the "tiles" course format.
     *
     * @param \stdClass $course Course record.
     * @param int $sectionnum Section number.
     * @param mixed $sectioninfo Section information (section_info) or null.
     * @return string
     */
    private static function get_section_label(\stdClass $course, int $sectionnum, $sectioninfo): string {
        if ($sectionnum === 0) {
            return get_string('generalsectionlabel', 'local_exammanager');
        }

        $base = ((string)($course->format ?? '') === 'tiles')
            ? get_string('tilelabel', 'local_exammanager') . ' ' . $sectionnum
            : get_string('section') . ' ' . $sectionnum;
        $sectionname = '';

        if (function_exists('get_section_name')) {
            try {
                $sectionname = trim(\core_text::entities_to_utf8(
                    (string)get_section_name($course, $sectioninfo ?: $sectionnum)
                ));
            } catch (\Throwable $e) {
                $sectionname = '';
            }
        }

        if ($sectionname === '' && $sectioninfo && !empty($sectioninfo->name)) {
            $sectionname = trim(format_string($sectioninfo->name, true, ['escape' => false]));
        }

        if ($sectionname === '' || $sectionname === (string)$sectionnum || strcasecmp($sectionname, $base) === 0) {
            return $base;
        }

        return $base . ' - ' . $sectionname;
    }

    /**
     * Lists the grade items of a course.
     *
     * @param int $courseid Course id.
     * @return array
     */
    public static function get_grade_items(int $courseid): array {
        global $DB;

        $items = $DB->get_records_sql(
            "SELECT id, itemname, itemtype, itemmodule, iteminstance, grademax
               FROM {grade_items}
              WHERE courseid = ?
                AND gradetype <> 0
           ORDER BY sortorder ASC, id ASC",
            [$courseid]
        );

        $options = [];
        foreach ($items as $item) {
            if ((string)$item->itemtype === 'course') {
                $label = get_string('coursetotallabel', 'local_exammanager');
            } else if (trim((string)$item->itemname) !== '') {
                $label = format_string($item->itemname, true, ['escape' => false]);
            } else {
                $label = trim((string)$item->itemmodule) !== ''
                    ? ucfirst((string)$item->itemmodule) . ' #' . (int)$item->iteminstance
                    : get_string('gradeitemnumber', 'local_exammanager', (int)$item->id);
            }

            $options[] = [
                'id' => (int)$item->id,
                'label' => $label,
                'grademax' => (float)$item->grademax,
            ];
        }

        return $options;
    }

    /**
     * Lists the standard and custom user profile fields usable in a restriction.
     *
     * @return array
     */
    public static function get_profile_fields(): array {
        global $DB;

        $columns = $DB->get_columns('user');
        $standardfields = [
            'firstname',
            'lastname',
            'email',
            'city',
            'country',
            'institution',
            'department',
            'idnumber',
            'phone1',
            'phone2',
            'address',
            'lang',
            'timezone',
        ];

        $options = [];
        foreach ($standardfields as $field) {
            if (!isset($columns[$field])) {
                continue;
            }

            $options[] = [
                'value' => 'sf_' . $field,
                'label' => get_string($field === 'lang' ? 'language' : $field),
            ];
        }

        $manager = $DB->get_manager();
        $table = new \xmldb_table('user_info_field');
        if ($manager->table_exists($table)) {
            $customfields = $DB->get_records(
                'user_info_field',
                null,
                'sortorder ASC, name ASC',
                'id, shortname, name'
            );

            foreach ($customfields as $field) {
                $shortname = trim((string)$field->shortname);
                if ($shortname === '') {
                    continue;
                }

                $options[] = [
                    'value' => 'cf_' . $shortname,
                    'label' => format_string($field->name, true, ['escape' => false]) . ' (' . $shortname . ')',
                ];
            }
        }

        return $options;
    }

    /**
     * Builds the availability condition described by the submitted form values.
     *
     * @param array $data Submitted values.
     * @return array
     */
    public static function build_restriction_from_form(array $data): array {
        $kind = self::scalar($data, 'restrictionkind');
        if ($kind === 'remove') {
            return [(object)['type' => 'remove'], ''];
        }

        if (!in_array($kind, ['date', 'grade', 'profile', 'set'], true)) {
            return [null, get_string('invalidrestrictiontype', 'local_exammanager')];
        }

        if ($kind !== 'set') {
            return self::build_condition($kind, $data, '');
        }

        $children = [];
        foreach (['date', 'grade', 'profile'] as $childkind) {
            if (empty($data['set_' . $childkind])) {
                continue;
            }

            [$condition, $error] = self::build_condition($childkind, $data, 'set_');
            if ($error !== '') {
                return [null, $error];
            }
            $children[] = $condition;
        }

        if (empty($children)) {
            return [null, get_string('restrictionsetneedsatleastone', 'local_exammanager')];
        }

        $operator = self::scalar($data, 'set_operator') === '|' ? '|' : '&';
        return [self::make_nested_tree($children, $operator), ''];
    }

    /**
     * Adds a restriction to activities, or removes all their restrictions.
     *
     * @param \stdClass $course Course record.
     * @param array $cmids Course module ids.
     * @param \stdClass $restriction Availability condition.
     * @param bool $show Whether the item stays visible, greyed out, when the restriction is not met.
     * @return array
     */
    public static function apply_restriction(\stdClass $course, array $cmids, \stdClass $restriction, bool $show = true): array {
        global $DB;

        $cmids = array_values(array_unique(array_filter(array_map('intval', $cmids))));
        if (empty($cmids)) {
            return ['updated' => 0, 'requested' => 0];
        }

        [$insql, $params] = $DB->get_in_or_equal($cmids, SQL_PARAMS_NAMED, 'cmid');
        $params['courseid'] = (int)$course->id;

        $cms = $DB->get_records_sql(
            "SELECT cm.id, cm.course, cm.availability, m.name AS modname
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module
              WHERE cm.course = :courseid
                AND cm.id $insql",
            $params
        );

        if (!$cms) {
            return ['updated' => 0, 'requested' => count($cmids)];
        }

        $tx = $DB->start_delegated_transaction();
        $updated = 0;
        $remove = self::is_remove_restriction($restriction);

        foreach ($cms as $cm) {
            $availability = $remove ? null : self::append_to_availability((string)$cm->availability, $restriction, $show);
            $DB->set_field('course_modules', 'availability', $availability, ['id' => (int)$cm->id]);
            $updated++;
        }

        $tx->allow_commit();

        // After the commit: the changed activities are read again (not taken from the old cache).
        util::purge_course_cache((int)$course->id, array_keys($cms));

        self::log_restrictions_updated($course, 'activities', array_keys($cms), $remove);

        return ['updated' => $updated, 'requested' => count($cmids)];
    }

    /**
     * Traceability: logs the restriction change in the course logs.
     *
     * @param \stdClass $course Course.
     * @param string $targettype sections|activities
     * @param int[] $ids Ids of the updated sections / course modules.
     * @param bool $remove True when the restrictions were removed.
     */
    private static function log_restrictions_updated(\stdClass $course, string $targettype, array $ids, bool $remove): void {
        try {
            \local_exammanager\event\restrictions_updated::create([
                'context' => \context_course::instance((int)$course->id),
                'courseid' => (int)$course->id,
                'other' => [
                    'targettype' => $targettype,
                    'targetids' => implode(',', array_map('intval', $ids)),
                    'restrictiontype' => $remove ? 'remove' : 'add',
                ],
            ])->trigger();
        } catch (\Throwable $e) {
            // The change is already committed: a logging failure must not report it as failed.
            debugging('ExamManager event logging error: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Adds a restriction to sections, or removes all their restrictions.
     *
     * @param \stdClass $course Course record.
     * @param array $sectionids Section ids.
     * @param \stdClass $restriction Availability condition.
     * @param bool $show Whether the item stays visible, greyed out, when the restriction is not met.
     * @return array
     */
    public static function apply_section_restriction(
        \stdClass $course,
        array $sectionids,
        \stdClass $restriction,
        bool $show = true
    ): array {
        global $DB;

        $sectionids = array_values(array_unique(array_filter(array_map('intval', $sectionids))));
        if (empty($sectionids)) {
            return ['updated' => 0, 'requested' => 0];
        }

        [$insql, $params] = $DB->get_in_or_equal($sectionids, SQL_PARAMS_NAMED, 'sectionid');
        $params['courseid'] = (int)$course->id;

        $sections = $DB->get_records_sql(
            "SELECT id, course, section, availability
               FROM {course_sections}
              WHERE course = :courseid
                AND id $insql",
            $params
        );

        if (!$sections) {
            return ['updated' => 0, 'requested' => count($sectionids)];
        }

        $tx = $DB->start_delegated_transaction();
        $updated = 0;
        $remove = self::is_remove_restriction($restriction);

        foreach ($sections as $section) {
            $availability = $remove ? null : self::append_to_availability((string)$section->availability, $restriction, $show);
            $DB->set_field('course_sections', 'availability', $availability, ['id' => (int)$section->id]);
            $updated++;
        }

        $tx->allow_commit();

        // After the commit: the changed sections are read again (not taken from the old cache).
        util::purge_course_cache((int)$course->id, [], array_keys($sections));

        self::log_restrictions_updated($course, 'sections', array_keys($sections), $remove);

        return ['updated' => $updated, 'requested' => count($sectionids)];
    }

    /**
     * Checks every row read from the file and prepares the preview.
     *
     * @param array $rows Planning rows.
     * @param string $defaultshortname Course shortname used when the row has none.
     * @return array
     */
    public static function preview_import_rows(array $rows, string $defaultshortname = ''): array {
        $preview = [];
        $rownum = 1;

        foreach ($rows as $row) {
            $rownum++;
            $preview[] = self::preview_import_row($row, $rownum, $defaultshortname);
        }

        return $preview;
    }

    /**
     * Applies the edits posted from the preview table and checks the rows again.
     *
     * @param array $previewrows Current preview rows.
     * @param array $postedrows Rows posted from the preview table.
     * @param string $defaultshortname Course shortname used when the row has none.
     * @return array
     */
    public static function rebuild_import_preview(array $previewrows, array $postedrows, string $defaultshortname = ''): array {
        $rows = [];

        foreach ($previewrows as $idx => $previewrow) {
            $row = isset($previewrow['source_row']) && is_array($previewrow['source_row'])
                ? $previewrow['source_row']
                : self::legacy_preview_to_source_row($previewrow);

            if (isset($postedrows[$idx]) && is_array($postedrows[$idx])) {
                foreach (self::import_editable_fields() as $field) {
                    if (array_key_exists($field, $postedrows[$idx])) {
                        $row[$field] = trim((string)$postedrows[$idx][$field]);
                    }
                }
            }

            $rows[] = $row;
        }

        $preview = self::preview_import_rows($rows, $defaultshortname);
        foreach ($preview as $idx => &$previewrow) {
            $previousrow = $previewrows[$idx] ?? [];
            $previoussource = (isset($previousrow['source_row']) && is_array($previousrow['source_row']))
                ? $previousrow['source_row']
                : [];

            if (
                self::lower((string)($previousrow['status'] ?? '')) === 'applied' &&
                self::source_rows_equal($previoussource, $previewrow['source_row'] ?? [])
            ) {
                $previewrow['status'] = (string)$previousrow['status'];
                $previewrow['message'] = (string)($previousrow['message']
                    ?? get_string('restrictionalreadyapplied', 'local_exammanager'));
            }
        }
        unset($previewrow);

        return $preview;
    }

    /**
     * Appends one or several empty rows (manual entry, without file upload) to the bulk preview.
     * The edits posted for the existing rows are kept.
     *
     * @param array $previewrows Current preview rows (from the session).
     * @param array $postedrows Rows posted from the preview table.
     * @param string $defaultshortname Course shortname used to prefill the new rows.
     * @param int $count Number of empty rows to add.
     * @return array
     */
    public static function add_blank_import_row(
        array $previewrows,
        array $postedrows,
        string $defaultshortname = '',
        int $count = 1
    ): array {
        $preview = empty($previewrows) ? [] : self::rebuild_import_preview($previewrows, $postedrows, $defaultshortname);
        for ($i = 0; $i < max(1, $count); $i++) {
            $rownum = count($preview) + 2;
            $preview[] = self::preview_import_row([], $rownum, $defaultshortname);
        }

        return $preview;
    }

    /**
     * Removes one row from the bulk preview, keeping the edits posted for the other rows.
     *
     * @param array $previewrows Current preview rows (from the session).
     * @param array $postedrows Rows posted from the preview table.
     * @param int $index Index of the row to remove.
     * @param string $defaultshortname Default course shortname.
     * @return array
     */
    public static function remove_import_row(
        array $previewrows,
        array $postedrows,
        int $index,
        string $defaultshortname = ''
    ): array {
        $preview = self::rebuild_import_preview($previewrows, $postedrows, $defaultshortname);
        unset($preview[$index]);

        return array_values($preview);
    }

    /**
     * Duplicates rows of the bulk preview: each copy is inserted right after its source row.
     *
     * @param array $previewrows Current preview rows (from the session).
     * @param array $postedrows Rows posted from the preview table.
     * @param int[] $indexes Indexes of the rows to duplicate.
     * @param string $defaultshortname Default course shortname.
     * @return array
     */
    public static function duplicate_import_rows(
        array $previewrows,
        array $postedrows,
        array $indexes,
        string $defaultshortname = ''
    ): array {
        $preview = self::rebuild_import_preview($previewrows, $postedrows, $defaultshortname);
        $indexes = self::valid_indexes($preview, $indexes);

        // From the last to the first, so that the indexes stay valid.
        foreach (array_reverse($indexes) as $idx) {
            $source = (array)($preview[$idx]['source_row'] ?? []);
            array_splice($preview, $idx + 1, 0, [self::preview_import_row($source, 0, $defaultshortname)]);
        }

        return self::renumber_import_rows($preview);
    }

    /**
     * Removes several rows from the bulk preview.
     *
     * @param array $previewrows Current preview rows (from the session).
     * @param array $postedrows Rows posted from the preview table.
     * @param int[] $indexes Indexes of the rows to remove.
     * @param string $defaultshortname Default course shortname.
     * @return array
     */
    public static function remove_import_rows(
        array $previewrows,
        array $postedrows,
        array $indexes,
        string $defaultshortname = ''
    ): array {
        $preview = self::rebuild_import_preview($previewrows, $postedrows, $defaultshortname);
        foreach (self::valid_indexes($preview, $indexes) as $idx) {
            unset($preview[$idx]);
        }

        return self::renumber_import_rows(array_values($preview));
    }

    /**
     * Gives the same values (restriction type, date, display) to several rows of the bulk preview.
     * Only the fields present in $values are changed; the rows are then checked again.
     *
     * @param array $previewrows Current preview rows (from the session).
     * @param array $postedrows Rows posted from the preview table.
     * @param int[] $indexes Indexes of the rows to change.
     * @param array $values Field => value (restriction_type, date_direction, date_time, show).
     * @param string $defaultshortname Default course shortname.
     * @return array
     */
    public static function apply_values_to_import_rows(
        array $previewrows,
        array $postedrows,
        array $indexes,
        array $values,
        string $defaultshortname = ''
    ): array {
        $preview = self::rebuild_import_preview($previewrows, $postedrows, $defaultshortname);
        $allowed = array_flip(['restriction_type', 'date_direction', 'date_time', 'show']);
        $values = array_intersect_key($values, $allowed);

        foreach (self::valid_indexes($preview, $indexes) as $idx) {
            $source = (array)($preview[$idx]['source_row'] ?? []);
            foreach ($values as $field => $value) {
                $source[$field] = (string)$value;
            }
            $preview[$idx] = self::preview_import_row($source, 0, $defaultshortname);
        }

        return self::renumber_import_rows($preview);
    }

    /**
     * Keeps the existing, distinct indexes, in ascending order.
     *
     * @param array $preview Preview rows.
     * @param array $indexes Requested indexes.
     * @return int[]
     */
    private static function valid_indexes(array $preview, array $indexes): array {
        $valid = [];
        foreach ($indexes as $idx) {
            $idx = (int)$idx;
            if (isset($preview[$idx])) {
                $valid[$idx] = $idx;
            }
        }
        ksort($valid);

        return array_values($valid);
    }

    /**
     * Renumbers the "Line" column after rows were added, duplicated or removed.
     *
     * @param array $preview Preview rows.
     * @return array
     */
    private static function renumber_import_rows(array $preview): array {
        $preview = array_values($preview);
        foreach ($preview as $idx => &$row) {
            $row['rownum'] = $idx + 2;
        }
        unset($row);

        return $preview;
    }

    /**
     * Applies the restriction of one checked preview row.
     *
     * @param array $row Planning row.
     * @return array
     */
    public static function apply_import_preview_row(array $row): array {
        $status = (string)($row['status'] ?? '');
        if ($status !== 'READY') {
            return [
                'status' => 'ERROR',
                'message' => (string)($row['message'] ?? get_string('rownotready', 'local_exammanager')),
            ];
        }

        $course = self::get_course_by_shortname((string)($row['course_shortname'] ?? ''));
        if (!$course) {
            return [
                'status' => 'ERROR',
                'message' => get_string('shortnamenotfound', 'local_exammanager'),
            ];
        }

        $restriction = json_decode((string)($row['restriction_json'] ?? ''));
        if (!$restriction) {
            return [
                'status' => 'ERROR',
                'message' => get_string('invalidrestriction', 'local_exammanager'),
            ];
        }

        $show = !empty($row['showrestriction']);
        $targetid = (int)($row['target_id'] ?? 0);
        $remove = self::is_remove_restriction($restriction);

        if (($row['target_type'] ?? '') === 'sections') {
            $result = self::apply_section_restriction($course, [$targetid], $restriction, $show);
            return [
                'status' => ((int)$result['updated'] > 0) ? 'APPLIED' : 'ERROR',
                'message' => ((int)$result['updated'] > 0)
                    ? get_string($remove ? 'sectionrestrictionscleared' : 'sectiontileupdated', 'local_exammanager')
                    : get_string('nosectiontileupdated', 'local_exammanager'),
            ];
        }

        $result = self::apply_restriction($course, [$targetid], $restriction, $show);
        return [
            'status' => ((int)$result['updated'] > 0) ? 'APPLIED' : 'ERROR',
            'message' => ((int)$result['updated'] > 0)
                ? get_string($remove ? 'activityrestrictionscleared' : 'activityupdated', 'local_exammanager')
                : get_string('noactivityupdated', 'local_exammanager'),
        ];
    }

    /**
     * Checks one row and prepares its preview.
     *
     * @param array $row Planning row.
     * @param int $rownum Row number displayed to the user.
     * @param string $defaultshortname Course shortname used when the row has none.
     * @return array
     */
    private static function preview_import_row(array $row, int $rownum, string $defaultshortname): array {
        $source = self::canonical_import_source_row($row, $defaultshortname);
        $courseshortname = $source['course_shortname'];
        $targettype = self::normalize_target_type($source['target_type']);
        $sectionvalue = $source['section'];
        $activityvalue = $source['activity'];

        $base = [
            'rownum' => $rownum,
            'source_row' => $source,
            'course_shortname' => $courseshortname,
            'target_type' => $targettype,
            'target_id' => 0,
            'target_label' => '',
            'restriction_type' => self::normalize_restriction_type($source['restriction_type']),
            'restriction_label' => '',
            'showrestriction' => self::to_bool($source['show']),
            'restriction_json' => '',
            'status' => 'ERROR',
            'message' => '',
        ];

        if ($courseshortname === '') {
            $base['message'] = get_string('coursemissing', 'local_exammanager');
            return $base;
        }

        $course = self::get_course_by_shortname($courseshortname);
        if (!$course) {
            $base['message'] = get_string('shortnamenotfound', 'local_exammanager');
            return $base;
        }

        [$targetid, $targetlabel, $targeterror] = self::resolve_import_target($course, $targettype, $sectionvalue, $activityvalue);
        if ($targeterror !== '') {
            $base['message'] = $targeterror;
            return $base;
        }

        [$formdata, $restrictionlabel] = self::build_import_form_data($source, $course, $base['restriction_type']);
        [$restriction, $error] = self::build_restriction_from_form($formdata);
        if ($error !== '') {
            $base['message'] = $error;
            return $base;
        }

        $restrictionjson = json_encode($restriction);
        if ($restrictionjson === false) {
            $base['message'] = get_string('cannotpreparerestriction', 'local_exammanager');
            return $base;
        }

        $base['target_id'] = $targetid;
        $base['target_label'] = $targetlabel;
        $base['restriction_label'] = $restrictionlabel;
        $base['restriction_json'] = $restrictionjson;
        $base['status'] = 'READY';
        $base['message'] = get_string('previewok', 'local_exammanager');

        return $base;
    }

    /**
     * Maps the accepted column names of a row to the canonical field names.
     *
     * @param array $row Planning row.
     * @param string $defaultshortname Course shortname used when the row has none.
     * @return array
     */
    private static function canonical_import_source_row(array $row, string $defaultshortname = ''): array {
        $source = [
            'course_shortname' => self::first_non_empty($row, ['course_shortname', 'shortname', 'cours'], $defaultshortname),
            'target_type' => self::first_non_empty($row, ['target_type', 'cible', 'type_cible'], 'sections'),
            'section' => self::first_non_empty($row, ['section', 'tuile', 'tile', 'section_or_tile'], ''),
            'activity' => self::first_non_empty($row, ['activity', 'activite', 'activité', 'activity_name'], ''),
            'restriction_type' => self::first_non_empty($row, ['restriction_type', 'type_restriction', 'restriction'], 'date'),
            'date_direction' => self::first_non_empty($row, ['date_direction', 'sens_date'], 'from'),
            'date_time' => self::first_non_empty($row, ['date_time', 'date', 'date_restriction'], ''),
            'grade_item' => self::first_non_empty($row, ['grade_item', 'note', 'grade_itemid'], ''),
            'grade_min' => self::first_non_empty($row, ['grade_min', 'note_min', 'min'], ''),
            'grade_max' => self::first_non_empty($row, ['grade_max', 'note_max', 'max'], ''),
            'profile_field' => self::first_non_empty($row, ['profile_field', 'champ_profil'], ''),
            'profile_operator' => self::first_non_empty($row, ['profile_operator', 'condition_profil'], 'isequalto'),
            'profile_value' => self::first_non_empty($row, ['profile_value', 'valeur_profil'], ''),
            'set_operator' => self::first_non_empty($row, ['set_operator', 'logique'], '&'),
            'set_date' => self::first_non_empty($row, ['set_date'], ''),
            'set_grade' => self::first_non_empty($row, ['set_grade'], ''),
            'set_profile' => self::first_non_empty($row, ['set_profile'], ''),
            'show' => self::first_non_empty($row, ['show', 'visible_when_restricted', 'afficher'], '1'),
        ];

        $source['target_type'] = self::normalize_target_type($source['target_type']);
        $source['restriction_type'] = self::normalize_restriction_type($source['restriction_type']);
        $source['date_direction'] = self::normalize_date_direction($source['date_direction']);
        $source['date_time'] = self::normalize_import_datetime_value($source['date_time']);
        $source['profile_field'] = self::normalize_profile_field($source['profile_field']);
        $source['profile_operator'] = self::normalize_profile_operator($source['profile_operator']);
        $source['set_operator'] = self::normalize_set_operator($source['set_operator']);

        foreach (['set_date', 'set_grade', 'set_profile'] as $field) {
            $source[$field] = self::to_bool($source[$field]) ? '1' : '';
        }

        $source['show'] = self::to_bool($source['show']) ? '1' : '0';

        return $source;
    }

    /**
     * Rebuilds the source fields of a preview row stored without them.
     *
     * @param array $previewrow Previewrow.
     * @return array
     */
    private static function legacy_preview_to_source_row(array $previewrow): array {
        return [
            'course_shortname' => (string)($previewrow['course_shortname'] ?? ''),
            'target_type' => ((string)($previewrow['target_type'] ?? '') === 'activities') ? 'activities' : 'sections',
            'section' => (string)($previewrow['target_label'] ?? ''),
            'activity' => '',
            'restriction_type' => (string)($previewrow['restriction_type'] ?? 'date'),
            'date_direction' => 'from',
            'date_time' => '',
            'grade_item' => '',
            'grade_min' => '',
            'grade_max' => '',
            'profile_field' => '',
            'profile_operator' => 'isequalto',
            'profile_value' => '',
            'set_operator' => '&',
            'set_date' => '',
            'set_grade' => '',
            'set_profile' => '',
            'show' => !empty($previewrow['showrestriction']) ? '1' : '0',
        ];
    }

    /**
     * Lists the fields that can be edited in the preview table.
     *
     * @return array
     */
    private static function import_editable_fields(): array {
        return [
            'course_shortname',
            'target_type',
            'section',
            'activity',
            'restriction_type',
            'date_direction',
            'date_time',
            'grade_item',
            'grade_min',
            'grade_max',
            'profile_field',
            'profile_operator',
            'profile_value',
            'set_operator',
            'set_date',
            'set_grade',
            'set_profile',
            'show',
        ];
    }

    /**
     * Tells whether two source rows hold the same values.
     *
     * @param array $left Left.
     * @param array $right Right.
     * @return bool
     */
    private static function source_rows_equal(array $left, array $right): bool {
        foreach (self::import_editable_fields() as $field) {
            if ((string)($left[$field] ?? '') !== (string)($right[$field] ?? '')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Tells whether the restriction means "remove all restrictions".
     *
     * @param \stdClass $restriction Availability condition.
     * @return bool
     */
    private static function is_remove_restriction(\stdClass $restriction): bool {
        return (string)($restriction->type ?? '') === 'remove';
    }

    /**
     * Finds the section or the activity targeted by a row.
     *
     * @param \stdClass $course Course record.
     * @param string $targettype Targettype.
     * @param string $sectionvalue Sectionvalue.
     * @param string $activityvalue Activityvalue.
     * @return array
     */
    private static function resolve_import_target(
        \stdClass $course,
        string $targettype,
        string $sectionvalue,
        string $activityvalue
    ): array {
        if ($targettype === 'sections') {
            if ($sectionvalue === '') {
                return [0, '', get_string('sectiontilemissing', 'local_exammanager')];
            }

            $section = self::find_section($course, $sectionvalue);
            if (!$section) {
                return [0, '', get_string('sectiontilenotfoundwithvalue', 'local_exammanager', $sectionvalue)];
            }

            return [(int)$section['id'], (string)$section['label'], ''];
        }

        if ($activityvalue === '') {
            return [0, '', get_string('activitymissing', 'local_exammanager')];
        }

        $activities = self::get_course_activities($course);
        $matches = [];

        foreach ($activities as $activity) {
            if (self::lower((string)$activity['name']) !== self::lower($activityvalue)) {
                continue;
            }

            if ($sectionvalue !== '' && !self::section_matches($activity, $sectionvalue)) {
                continue;
            }

            $matches[] = $activity;
        }

        if (empty($matches)) {
            return [0, '', get_string('activitynotfoundwithvalue', 'local_exammanager', $activityvalue)];
        }

        if (count($matches) > 1) {
            return [0, '', get_string('activityambiguouswithvalue', 'local_exammanager', $activityvalue)];
        }

        $activity = $matches[0];
        return [(int)$activity['id'], (string)$activity['sectionlabel'] . ' - ' . (string)$activity['name'], ''];
    }

    /**
     * Converts a source row to the values expected by build_restriction_from_form().
     *
     * @param array $row Planning row.
     * @param \stdClass $course Course record.
     * @param string $restrictiontype Restrictiontype.
     * @return array
     */
    private static function build_import_form_data(array $row, \stdClass $course, string $restrictiontype): array {
        $restrictiontype = self::normalize_restriction_type($restrictiontype);
        $data = [
            'restrictionkind' => $restrictiontype,
            'date_direction' => self::normalize_date_direction(
                self::first_non_empty($row, ['date_direction', 'sens_date'], 'from')
            ),
            'date_time' => self::first_non_empty($row, ['date_time', 'date', 'date_restriction'], ''),
            'grade_itemid' => (string)self::resolve_grade_item_id(
                $course,
                self::first_non_empty($row, ['grade_item', 'note', 'grade_itemid'], '')
            ),
            'grade_min' => self::first_non_empty($row, ['grade_min', 'note_min', 'min'], ''),
            'grade_max' => self::first_non_empty($row, ['grade_max', 'note_max', 'max'], ''),
            'profile_field' => self::normalize_profile_field(self::first_non_empty($row, ['profile_field', 'champ_profil'], '')),
            'profile_operator' => self::normalize_profile_operator(
                self::first_non_empty($row, ['profile_operator', 'condition_profil'], 'isequalto')
            ),
            'profile_value' => self::first_non_empty($row, ['profile_value', 'valeur_profil'], ''),
            'set_operator' => self::normalize_set_operator(self::first_non_empty($row, ['set_operator', 'logique'], '&')),
        ];

        foreach (['date', 'grade', 'profile'] as $kind) {
            $data['set_' . $kind] = self::to_bool(self::first_non_empty($row, ['set_' . $kind], '')) ? '1' : '';
        }

        $data['set_date_direction'] = $data['date_direction'];
        $data['set_date_time'] = $data['date_time'];
        $data['set_grade_itemid'] = $data['grade_itemid'];
        $data['set_grade_min'] = $data['grade_min'];
        $data['set_grade_max'] = $data['grade_max'];
        $data['set_profile_field'] = $data['profile_field'];
        $data['set_profile_operator'] = $data['profile_operator'];
        $data['set_profile_value'] = $data['profile_value'];

        return [$data, self::restriction_label($data)];
    }

    /**
     * Finds a section by its number or its label.
     *
     * @param \stdClass $course Course record.
     * @param string $sectionvalue Sectionvalue.
     * @return array|null
     */
    private static function find_section(\stdClass $course, string $sectionvalue): ?array {
        $needle = self::lower($sectionvalue);

        foreach (self::get_course_sections($course) as $section) {
            $number = (string)$section['sectionnum'];
            $label = (string)$section['label'];
            $candidates = [
                $number,
                $label,
                'section ' . $number,
                'tuile ' . $number,
                'tile ' . $number,
            ];

            foreach ($candidates as $candidate) {
                if (self::lower($candidate) === $needle) {
                    return $section;
                }
            }
        }

        return null;
    }

    /**
     * Tells whether a section matches the value read from the file.
     *
     * @param array $activity Activity.
     * @param string $sectionvalue Sectionvalue.
     * @return bool
     */
    private static function section_matches(array $activity, string $sectionvalue): bool {
        $needle = self::lower($sectionvalue);
        $number = (string)($activity['sectionnum'] ?? '');
        $label = (string)($activity['sectionlabel'] ?? '');

        return in_array($needle, [
            self::lower($number),
            self::lower($label),
            self::lower('section ' . $number),
            self::lower('tuile ' . $number),
            self::lower('tile ' . $number),
        ], true);
    }

    /**
     * Normalises the target type.
     *
     * @param string $value Value to process.
     * @return string
     */
    private static function normalize_target_type(string $value): string {
        $value = self::lower($value);
        if (in_array($value, ['activity', 'activite', 'activité', 'activities', 'activites', 'activités'], true)) {
            return 'activities';
        }
        return 'sections';
    }

    /**
     * Normalises the restriction type.
     *
     * @param string $value Value to process.
     * @return string
     */
    private static function normalize_restriction_type(string $value): string {
        $value = self::lower($value);
        if (in_array($value, ['remove', 'clear', 'delete', 'supprimer', 'enlever', 'retirer', 'aucune'], true)) {
            return 'remove';
        }
        if (in_array($value, ['note', 'grade'], true)) {
            return 'grade';
        }
        if (in_array($value, ['profil', 'profile', 'utilisateur'], true)) {
            return 'profile';
        }
        if (in_array($value, ['set', 'jeu', 'jeu de restrictions', 'restrictions'], true)) {
            return 'set';
        }
        return 'date';
    }

    /**
     * Normalises the direction of a date restriction.
     *
     * @param string $value Value to process.
     * @return string
     */
    private static function normalize_date_direction(string $value): string {
        $value = self::lower($value);
        if (in_array($value, ['until', 'avant', 'jusqua', 'jusqu a', 'jusqu’à', 'jusqu\'a'], true)) {
            return 'until';
        }
        if (in_array($value, ['from', 'apres', 'après', 'partir', 'a partir', 'à partir'], true)) {
            return 'from';
        }
        return $value === 'until' ? 'until' : 'from';
    }

    /**
     * Converts a date read from the file to the datetime-local format.
     *
     * @param string $value Value to process.
     * @return string
     */
    private static function normalize_import_datetime_value(string $value): string {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        // An unreadable date is kept as it is, so that the error message can show it.
        $normalized = util::to_datetime_local_value($value);
        return $normalized !== '' ? $normalized : $value;
    }

    /**
     * Finds a grade item by its id or its name.
     *
     * @param \stdClass $course Course record.
     * @param string $value Value to process.
     * @return int
     */
    private static function resolve_grade_item_id(\stdClass $course, string $value): int {
        $value = trim($value);
        if ($value === '') {
            return 0;
        }

        if (ctype_digit($value)) {
            return (int)$value;
        }

        $needle = self::lower($value);
        foreach (self::get_grade_items((int)$course->id) as $item) {
            if (self::lower((string)$item['label']) === $needle) {
                return (int)$item['id'];
            }
        }

        return 0;
    }

    /**
     * Normalises the name of a profile field (sf_ or cf_ prefix).
     *
     * @param string $value Value to process.
     * @return string
     */
    private static function normalize_profile_field(string $value): string {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        if (preg_match('/^(sf|cf)_/i', $value)) {
            return $value;
        }

        return 'sf_' . $value;
    }

    /**
     * Normalises the comparison operator of a profile restriction.
     *
     * @param string $value Value to process.
     * @return string
     */
    private static function normalize_profile_operator(string $value): string {
        $value = self::lower($value);
        $map = [
            '=' => 'isequalto',
            'egal' => 'isequalto',
            'égal' => 'isequalto',
            'contient' => 'contains',
            'ne contient pas' => 'doesnotcontain',
            'commence par' => 'startswith',
            'termine par' => 'endswith',
            'vide' => 'isempty',
            'non vide' => 'isnotempty',
        ];

        return $map[$value] ?? ($value !== '' ? $value : 'isequalto');
    }

    /**
     * Normalises the logical operator of a restriction set.
     *
     * @param string $value Value to process.
     * @return string
     */
    private static function normalize_set_operator(string $value): string {
        $value = self::lower($value);
        return in_array($value, ['|', 'ou', 'or'], true) ? '|' : '&';
    }

    /**
     * Returns the localised label of a restriction type.
     *
     * @param array $data Submitted values.
     * @return string
     */
    private static function restriction_label(array $data): string {
        $kind = (string)($data['restrictionkind'] ?? '');
        $details = [
            'date' => str_replace('T', ' ', (string)($data['date_time'] ?? '')),
            'grade' => (string)($data['grade_min'] ?? '') !== '' ? '>= ' . $data['grade_min'] . '%' : '',
            'profile' => (string)($data['profile_field'] ?? ''),
        ];
        if (!in_array($kind, ['date', 'grade', 'profile', 'remove'], true)) {
            $kind = 'set';
        }

        return trim(get_string('restrictionkind_' . $kind, 'local_exammanager') . ' ' . ($details[$kind] ?? ''));
    }

    /**
     * Returns the first non-empty value among several columns.
     *
     * @param array $row Planning row.
     * @param array $keys Accepted column names, by priority.
     * @param string $default Default value.
     * @return string
     */
    private static function first_non_empty(array $row, array $keys, string $default = ''): string {
        foreach ($keys as $key) {
            if (isset($row[$key]) && trim((string)$row[$key]) !== '') {
                return trim((string)$row[$key]);
            }
        }

        return $default;
    }

    /**
     * Converts a value read from the file to a boolean.
     *
     * @param string $value Value to process.
     * @return bool
     */
    private static function to_bool(string $value): bool {
        $value = self::lower($value);
        return in_array($value, ['1', 'yes', 'oui', 'true', 'vrai', 'x'], true);
    }

    /**
     * Lowercases a value and removes its accents, for comparisons.
     *
     * @param string $value Value to process.
     * @return string
     */
    private static function lower(string $value): string {
        $value = trim($value);
        if (class_exists('\\core_text')) {
            $value = \core_text::strtolower($value);
        } else {
            $value = strtolower($value);
        }

        $value = strtr($value, [
            'à' => 'a',
            'á' => 'a',
            'â' => 'a',
            'ä' => 'a',
            'ç' => 'c',
            'è' => 'e',
            'é' => 'e',
            'ê' => 'e',
            'ë' => 'e',
            'î' => 'i',
            'ï' => 'i',
            'ô' => 'o',
            'ö' => 'o',
            'ù' => 'u',
            'û' => 'u',
            'ü' => 'u',
            '’' => "'",
            '–' => '-',
            '—' => '-',
        ]);

        $value = preg_replace('/\s+/', ' ', $value);
        return $value ?? '';
    }

    /**
     * Builds one availability condition from the form values.
     *
     * @param string $kind Condition type.
     * @param array $data Submitted values.
     * @param string $prefix Prefix of the form field names.
     * @return array
     */
    private static function build_condition(string $kind, array $data, string $prefix): array {
        if ($kind === 'date') {
            return self::build_date_condition($data, $prefix);
        }
        if ($kind === 'grade') {
            return self::build_grade_condition($data, $prefix);
        }
        if ($kind === 'profile') {
            return self::build_profile_condition($data, $prefix);
        }
        return [null, get_string('invalidrestrictiontype', 'local_exammanager')];
    }

    /**
     * Builds a date condition.
     *
     * @param array $data Submitted values.
     * @param string $prefix Prefix of the form field names.
     * @return array
     */
    private static function build_date_condition(array $data, string $prefix): array {
        $directionkey = self::scalar($data, $prefix . 'date_direction');
        $datetime = self::scalar($data, $prefix . 'date_time');

        if ($datetime === '') {
            return [null, get_string('daterestrictionrequired', 'local_exammanager')];
        }

        try {
            $timestamp = util::parse_datetime($datetime);
        } catch (\Throwable $e) {
            return [null, util::get_date_error($datetime)];
        }

        $direction = $directionkey === 'until' ? '<' : '>=';
        if (class_exists('\\availability_date\\condition')) {
            return [\availability_date\condition::get_json($direction, $timestamp), ''];
        }

        return [(object)['type' => 'date', 'd' => $direction, 't' => (int)$timestamp], ''];
    }

    /**
     * Builds a grade condition.
     *
     * @param array $data Submitted values.
     * @param string $prefix Prefix of the form field names.
     * @return array
     */
    private static function build_grade_condition(array $data, string $prefix): array {
        $gradeitemid = (int)self::scalar($data, $prefix . 'grade_itemid');
        $minraw = self::scalar($data, $prefix . 'grade_min');
        $maxraw = self::scalar($data, $prefix . 'grade_max');

        if ($gradeitemid <= 0) {
            return [null, get_string('gradereferencerequired', 'local_exammanager')];
        }

        if ($minraw === '' && $maxraw === '') {
            return [null, get_string('grademinmaxrequired', 'local_exammanager')];
        }

        $min = null;
        $max = null;
        if ($minraw !== '') {
            if (!is_numeric($minraw)) {
                return [null, get_string('grademinnotnumeric', 'local_exammanager')];
            }
            $min = (float)$minraw;
        }
        if ($maxraw !== '') {
            if (!is_numeric($maxraw)) {
                return [null, get_string('grademaxnotnumeric', 'local_exammanager')];
            }
            $max = (float)$maxraw;
        }

        if (($min !== null && ($min < 0 || $min > 100)) || ($max !== null && ($max < 0 || $max > 100))) {
            return [null, get_string('gradesmustbepercent', 'local_exammanager')];
        }
        if ($min !== null && $max !== null && $max <= $min) {
            return [null, get_string('grademaxmustexceedmin', 'local_exammanager')];
        }

        if (class_exists('\\availability_grade\\condition')) {
            return [\availability_grade\condition::get_json($gradeitemid, $min, $max), ''];
        }

        $condition = (object)['type' => 'grade', 'id' => $gradeitemid];
        if ($min !== null) {
            $condition->min = $min;
        }
        if ($max !== null) {
            $condition->max = $max;
        }
        return [$condition, ''];
    }

    /**
     * Builds a user profile condition.
     *
     * @param array $data Submitted values.
     * @param string $prefix Prefix of the form field names.
     * @return array
     */
    private static function build_profile_condition(array $data, string $prefix): array {
        $field = self::scalar($data, $prefix . 'profile_field');
        $operator = self::scalar($data, $prefix . 'profile_operator');
        $value = self::scalar($data, $prefix . 'profile_value');
        $allowedoperators = ['isequalto', 'contains', 'doesnotcontain', 'startswith', 'endswith', 'isempty', 'isnotempty'];

        if (!preg_match('/^(sf|cf)_[A-Za-z0-9_-]+$/', $field)) {
            return [null, get_string('invalidprofilefield', 'local_exammanager')];
        }
        if (!in_array($operator, $allowedoperators, true)) {
            return [null, get_string('invalidprofileoperator', 'local_exammanager')];
        }

        $needsvalue = !in_array($operator, ['isempty', 'isnotempty'], true);
        if ($needsvalue && $value === '') {
            return [null, get_string('profilevaluerequired', 'local_exammanager')];
        }

        $iscustomfield = strpos($field, 'cf_') === 0;
        $fieldname = substr($field, 3);
        $conditionvalue = $needsvalue ? $value : null;

        if (class_exists('\\availability_profile\\condition')) {
            return [\availability_profile\condition::get_json($iscustomfield, $fieldname, $operator, $conditionvalue), ''];
        }

        $condition = (object)['type' => 'profile', 'op' => $operator];
        if ($iscustomfield) {
            $condition->cf = $fieldname;
        } else {
            $condition->sf = $fieldname;
        }
        if ($needsvalue) {
            $condition->v = $value;
        }

        return [$condition, ''];
    }

    /**
     * Adds a condition to an existing availability tree.
     *
     * @param string $current Current.
     * @param \stdClass $restriction Availability condition.
     * @param bool $show Whether the item stays visible, greyed out, when the restriction is not met.
     * @return string
     */
    private static function append_to_availability(string $current, \stdClass $restriction, bool $show): string {
        $current = trim($current);
        if ($current === '') {
            return self::encode_availability(self::make_root_tree([$restriction], '&', [$show]));
        }

        $existing = json_decode($current);
        if (!$existing || !isset($existing->op) || !isset($existing->c) || !is_array($existing->c)) {
            throw new \moodle_exception('invalidexistingavailabilitystructure', 'local_exammanager');
        }

        if ((string)$existing->op === '&') {
            $previouscount = count($existing->c);
            $existing->c[] = $restriction;

            $showc = (isset($existing->showc) && is_array($existing->showc))
                ? array_values($existing->showc)
                : array_fill(0, $previouscount, true);

            if (count($showc) < $previouscount) {
                $showc = array_pad($showc, $previouscount, true);
            } else if (count($showc) > $previouscount) {
                $showc = array_slice($showc, 0, $previouscount);
            }

            $showc[] = $show;
            $existing->showc = $showc;
            unset($existing->show);

            return self::encode_availability($existing);
        }

        $existingshow = self::root_show_value($existing);
        $nestedexisting = clone $existing;
        unset($nestedexisting->show, $nestedexisting->showc);

        return self::encode_availability(self::make_root_tree([$nestedexisting, $restriction], '&', [$existingshow, $show]));
    }

    /**
     * Reads the "show when not available" value of an availability tree.
     *
     * @param \stdClass $root Root.
     * @return bool
     */
    private static function root_show_value(\stdClass $root): bool {
        if (isset($root->show)) {
            return (bool)$root->show;
        }

        if (isset($root->showc) && is_array($root->showc)) {
            foreach ($root->showc as $childshow) {
                if (!$childshow) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Builds a nested availability tree.
     *
     * @param array $children Nested conditions.
     * @param string $operator Logical operator.
     * @return \stdClass
     */
    private static function make_nested_tree(array $children, string $operator): \stdClass {
        return (object)['op' => $operator, 'c' => array_values($children)];
    }

    /**
     * Builds a root availability tree.
     *
     * @param array $children Nested conditions.
     * @param string $operator Logical operator.
     * @param mixed $show Whether the item stays visible, greyed out, when the restriction is not met.
     * @return \stdClass
     */
    private static function make_root_tree(array $children, string $operator, $show): \stdClass {
        $root = self::make_nested_tree($children, $operator);
        if (in_array($operator, ['&', '!|'], true)) {
            if (is_array($show)) {
                $root->showc = array_values($show);
            } else {
                $root->showc = array_fill(0, count($children), (bool)$show);
            }
        } else {
            $root->show = is_array($show) ? (bool)reset($show) : (bool)$show;
        }
        return $root;
    }

    /**
     * Encodes an availability tree as JSON.
     *
     * @param \stdClass $availability Availability.
     * @return string
     */
    private static function encode_availability(\stdClass $availability): string {
        $json = json_encode($availability);
        if ($json === false) {
            throw new \moodle_exception('cannotgeneraterestriction', 'local_exammanager');
        }
        return $json;
    }

    /**
     * Reads a trimmed scalar value from the submitted data.
     *
     * @param array $data Submitted values.
     * @param string $key Field name.
     * @return string
     */
    private static function scalar(array $data, string $key): string {
        if (!isset($data[$key]) || is_array($data[$key])) {
            return '';
        }
        return trim((string)$data[$key]);
    }
}
