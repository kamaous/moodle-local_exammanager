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
 * Date parsing, code generation and shared row-normalisation helpers.
 *
 * @package    local_exammanager
 * @copyright  2026 KAMA <ousmane.kama@unchk.edu.sn>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_exammanager;

use core_date;

/**
 * Validation, dates and code generation helpers.
 */
class util {
    /** Maximum number of empty rows that can be added at once in manual entry. */
    const MAX_MANUAL_ROWS = 50;

    /**
     * Returns the localised label of an internal row status.
     *
     * @param string $status Internal status: READY, ERROR, PROGRAMMED or APPLIED.
     * @return string
     */
    public static function get_status_label(string $status): string {
        switch ($status) {
            case 'READY':
                return get_string('rowstatus_ready', 'local_exammanager');
            case 'ERROR':
                return get_string('rowstatus_error', 'local_exammanager');
            case 'PROGRAMMED':
                return get_string('rowstatus_programmed', 'local_exammanager');
            case 'APPLIED':
                return get_string('rowstatus_applied', 'local_exammanager');
            default:
                return $status;
        }
    }

    /**
     * Reads the number of manual rows to add from the request, limited to 1..MAX_MANUAL_ROWS.
     *
     * @param string $param Request parameter name.
     * @return int
     */
    public static function get_manual_row_count(string $param = 'rowcount'): int {
        $count = optional_param($param, 1, PARAM_INT);
        return max(1, min(self::MAX_MANUAL_ROWS, (int)$count));
    }

    /**
     * Reads the duration of an exam, in minutes.
     *
     * @param mixed $value Value typed in the table or read from the planning file.
     * @return int|null|false Minutes (0 = no time limit), null when empty (keep the quiz's current
     *         time limit), false when the value is not a whole number of minutes >= 0.
     */
    public static function parse_time_limit_minutes($value) {
        $value = trim((string)$value);
        if ($value === '') {
            return null;
        }
        // Spreadsheets may give "90.0" or "90,0".
        $value = str_replace(',', '.', $value);
        if (!is_numeric($value) || (float)$value < 0 || floor((float)$value) != (float)$value) {
            return false;
        }

        return (int)$value;
    }

    /**
     * Invalidates the course cache after activities or sections were changed directly in the database.
     *
     * Since Moodle 4.0 the course cache is rebuilt partially: only the activities and sections that were
     * explicitly purged are read again, the others are taken from the previous cache. Bumping the course
     * cache revision alone is therefore not enough (the course page would keep showing the old dates,
     * visibility or restrictions until the activity itself is opened). Same sequence as core
     * update_moduleinfo(): purge each changed activity / section, then rebuild the course cache.
     *
     * @param int $courseid Course id.
     * @param int[] $cmids Course module ids that were changed.
     * @param int[] $sectionids Course section ids (table ids) that were changed.
     */
    public static function purge_course_cache(int $courseid, array $cmids = [], array $sectionids = []): void {
        $modinfoclass = '\course_modinfo';

        if (class_exists($modinfoclass)) {
            if (method_exists($modinfoclass, 'purge_course_module_cache')) {
                foreach (array_unique(array_map('intval', $cmids)) as $cmid) {
                    if ($cmid > 0) {
                        $modinfoclass::purge_course_module_cache($courseid, $cmid);
                    }
                }
            }
            if (method_exists($modinfoclass, 'purge_course_section_cache_by_id')) {
                foreach (array_unique(array_map('intval', $sectionids)) as $sectionid) {
                    if ($sectionid > 0) {
                        $modinfoclass::purge_course_section_cache_by_id($courseid, $sectionid);
                    }
                }
            }
        }

        // Partial rebuild (Moodle 4.0+): the purged items are rebuilt, the rest is reused.
        // On older versions the third argument is simply ignored and the whole cache is cleared.
        rebuild_course_cache($courseid, true, true);
    }

    /**
     * Generates a unique code (5 digits).
     *
     * @param array $used Codes already used (updated).
     * @return string
     */
    public static function generate_code(array &$used): string {

        do {
            $code = (string)random_int(10000, 99999);
        } while (in_array($code, $used, true));

        $used[] = $code;

        return $code;
    }

    /**
     * Parses a date (YYYY-MM-DD HH:MM, DD/MM/YYYY HH:MM or an Excel serial number).
     *
     * @param string $value Value to process.
     * @return int
     */
    public static function parse_datetime(string $value): int {

        $value = trim($value);

        if ($value === '') {
            return 0;
        }

        $tz = core_date::get_server_timezone_object();

        if (is_numeric($value) && (float)$value > 20000 && (float)$value < 70000) {
            $seconds = (int)round(((float)$value) * 86400);
            $dt = new \DateTime('1899-12-30 00:00:00', $tz);
            $dt->modify('+' . $seconds . ' seconds');
            return $dt->getTimestamp();
        }

        $formats = [
            'Y-m-d\TH:i',
            'Y-m-d H:i',
            'Y-m-d\TH:i:s',
            'Y-m-d H:i:s',
            'd/m/Y H:i',
            'd/m/Y H:i:s',
            'd-m-Y H:i',
            'd-m-Y H:i:s',
        ];

        foreach ($formats as $format) {
            $dt = \DateTime::createFromFormat($format, $value, $tz);
            if (!$dt instanceof \DateTime) {
                continue;
            }

            // PHP silently rolls impossible dates over ("month 17 of 2026" becomes May 2027) and only
            // reports a warning: such a date must be refused, never programmed.
            $problems = \DateTime::getLastErrors();
            if (is_array($problems) && ($problems['warning_count'] > 0 || $problems['error_count'] > 0)) {
                continue;
            }

            // Two-digit years ("16/12/26") are read as year 26.
            $year = (int)$dt->format('Y');
            if ($year < 2000 || $year > 2100) {
                continue;
            }

            return $dt->getTimestamp();
        }

        throw new \moodle_exception('dateformatinvalidwithvalue', 'local_exammanager', '', $value);
    }

    /**
     * Converts an Excel date serial number to "YYYY-MM-DD HH:MM", rounded to the minute.
     *
     * @param float $serial Number of days stored by Excel for the date.
     * @param bool $is1904 True for workbooks using the 1904 date system (old Mac files).
     * @return string
     */
    public static function excel_serial_to_datetime(float $serial, bool $is1904 = false): string {
        if ($is1904) {
            $serial += 1462;
        }
        // 25569 = 1970-01-01. The serial is a wall-clock time: it is formatted without any timezone shift.
        return gmdate('Y-m-d H:i', (int)round(($serial - 25569) * 1440) * 60);
    }

    /**
     * Returns the error message for a date that cannot be read, '' when the date is valid.
     *
     * @param string $value Value typed in the table or read from the planning file.
     * @return string
     */
    public static function get_date_error(string $value): string {
        try {
            self::parse_datetime($value);
            return '';
        } catch (\Throwable $e) {
            return get_string('dateformatinvalidwithvalue', 'local_exammanager', $value);
        }
    }

    /**
     * Converts a text date or a timestamp to a datetime-local value.
     *
     * @param mixed $value Value to process.
     * @return string
     */
    public static function to_datetime_local_value($value): string {
        if ($value === null || $value === '') {
            return '';
        }

        $tz = core_date::get_server_timezone_object();

        // Numbers between 20000 and 70000 are Excel dates (handled by parse_datetime), others are timestamps.
        if (is_numeric($value) && !((float)$value > 20000 && (float)$value < 70000)) {
            $dt = new \DateTime('@' . (int)$value);
            $dt->setTimezone($tz);
            return $dt->format('Y-m-d\TH:i');
        }

        try {
            $timestamp = self::parse_datetime((string)$value);
            $dt = new \DateTime('@' . $timestamp);
            $dt->setTimezone($tz);
            return $dt->format('Y-m-d\TH:i');
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Validates one row of the planning.
     *
     * @param array $row Planning row.
     * @return array
     */
    public static function validate_row(array $row): array {

        if (empty($row['course_shortname'])) {
            return [false, get_string('coursemissing', 'local_exammanager')];
        }

        if (empty($row['quiz_name']) && empty($row['selected_quizid'])) {
            return [false, get_string('validation_quiznotselected', 'local_exammanager')];
        }

        if (empty($row['open_time']) || empty($row['close_time'])) {
            return [false, get_string('datesmissing', 'local_exammanager')];
        }

        foreach (['open_time', 'close_time'] as $field) {
            $dateerror = self::get_date_error((string)$row[$field]);
            if ($dateerror !== '') {
                return [false, $dateerror];
            }
        }
        $timeopen = self::parse_datetime((string)$row['open_time']);
        $timeclose = self::parse_datetime((string)$row['close_time']);

        if ($timeclose <= $timeopen) {
            return [false, get_string('validation_closeafteropen', 'local_exammanager')];
        }

        // Duration is optional: empty = keep the current time limit of the quiz, 0 = no time limit.
        if (self::parse_time_limit_minutes($row['time_limit'] ?? '') === false) {
            return [false, get_string('validation_durationinvalid', 'local_exammanager')];
        }

        $accessaction = self::normalize_access_action($row);
        if (!in_array($accessaction, ['keep', 'generate', 'disable'], true)) {
            return [false, get_string('invalidaccessaction', 'local_exammanager')];
        }

        $sebaction = self::normalize_seb_action($row);
        if (!in_array($sebaction, ['keep', 'generate', 'disable'], true)) {
            return [false, get_string('invalidsebaction', 'local_exammanager')];
        }

        return [true, 'OK'];
    }



    /**
     * Code-sharing key based on course + opening date/time.
     *
     * @param array $row Planning row.
     * @return string
     */
    public static function build_code_sharing_key(array $row): string {
        $course = strtolower(trim((string)($row['course_shortname'] ?? '')));
        $open = trim((string)($row['open_time'] ?? ''));

        if ($course === '' || $open === '') {
            return '';
        }

        try {
            $timestamp = self::parse_datetime($open);
        } catch (\Throwable $e) {
            return '';
        }

        $tz = core_date::get_server_timezone_object();
        $dt = new \DateTime('@' . $timestamp);
        $dt->setTimezone($tz);

        return $course . '|' . $dt->format('Y-m-d H:i');
    }

    /**
     * Assigns shared generated codes for a given course_shortname and date/time.
     * Already-programmed rows can be used as a reference if $preserveprogrammed = true.
     * If $allowsharedcodes = false, each row receives its own unique codes.
     *
     * @param array $rows Planning rows.
     * @param bool $preserveprogrammed Keep the codes of the rows already programmed.
     * @param bool $allowsharedcodes Share codes between quizzes of a course opening at the same time.
     * @return array
     */
    public static function assign_shared_generated_codes(
        array $rows,
        bool $preserveprogrammed = false,
        bool $allowsharedcodes = true
    ): array {
        $used = [];
        $accessmap = [];
        $sebmap = [];

        $registerused = function (string $code) use (&$used): void {
            if ($code !== '' && !in_array($code, $used, true)) {
                $used[] = $code;
            }
        };

        if ($preserveprogrammed) {
            foreach ($rows as $row) {
                $status = (string)($row['status'] ?? '');
                if ($status !== 'PROGRAMMED') {
                    continue;
                }

                $key = self::build_code_sharing_key($row);
                if ($key === '') {
                    continue;
                }

                $accessaction = self::normalize_access_action($row);
                $sebaction = self::normalize_seb_action($row);
                $accesscode = trim((string)($row['access_code'] ?? ''));
                $sebcode = trim((string)($row['seb_exit_code'] ?? ''));

                if ($accessaction === 'generate' && $accesscode !== '' && !isset($accessmap[$key])) {
                    $accessmap[$key] = $accesscode;
                    $registerused($accesscode);
                }

                if ($sebaction === 'generate' && $sebcode !== '' && !isset($sebmap[$key])) {
                    $sebmap[$key] = $sebcode;
                    $registerused($sebcode);
                }
            }
        }

        foreach ($rows as &$row) {
            $status = (string)($row['status'] ?? '');
            if ($preserveprogrammed && $status === 'PROGRAMMED') {
                continue;
            }

            if ($status === 'ERROR') {
                $row['access_code'] = '';
                $row['seb_exit_code'] = '';
                continue;
            }

            $row['access_code_action'] = self::normalize_access_action($row);
            $row['seb_action'] = self::normalize_seb_action($row);
            $key = $allowsharedcodes ? self::build_code_sharing_key($row) : '';

            if (($row['access_code_action'] ?? 'generate') === 'generate') {
                if ($key !== '' && isset($accessmap[$key])) {
                    $row['access_code'] = $accessmap[$key];
                } else {
                    $row['access_code'] = self::generate_code($used);
                    if ($key !== '') {
                        $accessmap[$key] = $row['access_code'];
                    }
                }
            } else {
                $row['access_code'] = '';
            }

            if (($row['seb_action'] ?? 'generate') === 'generate') {
                if ($key !== '' && isset($sebmap[$key])) {
                    $row['seb_exit_code'] = $sebmap[$key];
                } else {
                    $row['seb_exit_code'] = self::generate_code($used);
                    if ($key !== '') {
                        $sebmap[$key] = $row['seb_exit_code'];
                    }
                }
            } else {
                $row['seb_exit_code'] = '';
            }
        }
        unset($row);

        return $rows;
    }

    /**
     * Formats a date for display.
     *
     * @param int $timestamp Timestamp.
     * @return string
     */
    public static function format_date(int $timestamp): string {
        return userdate($timestamp, '%Y-%m-%d %H:%M');
    }

    /**
     * Normalises an action name.
     *
     * @param mixed $value Value to process.
     * @return string
     */
    public static function normalize_action_value($value): string {
        $value = strtolower(trim((string)$value));
        $value = preg_replace('/[^a-z]/', '', $value);
        return $value ?? '';
    }

    /**
     * Access code action.
     * Priority is given to the new field, falling back to the old behaviour.
     *
     * @param array $row Planning row.
     * @return string
     */
    public static function normalize_access_action(array $row): string {
        if (array_key_exists('access_code_action', $row) && trim((string)$row['access_code_action']) !== '') {
            $action = self::normalize_action_value($row['access_code_action']);
            if (in_array($action, ['keep', 'generate', 'disable'], true)) {
                return $action;
            }
        }

        if (isset($row['generate_access_code'])) {
            return ((int)$row['generate_access_code'] === 1) ? 'generate' : 'keep';
        }

        return 'generate';
    }

    /**
     * Safe Exam Browser action.
     * Priority is given to the new field, falling back to the old behaviour.
     *
     * @param array $row Planning row.
     * @return string
     */
    public static function normalize_seb_action(array $row): string {
        if (array_key_exists('seb_action', $row) && trim((string)$row['seb_action']) !== '') {
            $action = self::normalize_action_value($row['seb_action']);
            if (in_array($action, ['keep', 'generate', 'disable'], true)) {
                return $action;
            }
        }

        if (isset($row['generate_seb_exit_code'])) {
            return ((int)$row['generate_seb_exit_code'] === 1) ? 'generate' : 'keep';
        }

        return 'generate';
    }
}
