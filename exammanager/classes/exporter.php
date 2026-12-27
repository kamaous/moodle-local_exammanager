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
 * CSV, Excel, log and PDF export helpers for the planning results.
 *
 * @package    local_exammanager
 * @copyright  2026 KAMA <ousmane.kama@unchk.edu.sn>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_exammanager;

/**
 * Exports a programmed planning (CSV, Excel, execution log).
 */
class exporter {
    /**
     * Neutralises CSV/Excel formulas and normalises scalar values.
     *
     * @param mixed $value Value to process.
     * @return string
     */
    private static function sanitize_cell($value): string {
        if (is_bool($value)) {
            $value = $value ? '1' : '0';
        } else if ($value === null) {
            $value = '';
        } else if (is_scalar($value)) {
            $value = (string)$value;
        } else {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
        }

        $value = str_replace(["\r\n", "\r"], "\n", $value);

        if ($value !== '' && preg_match('/^[=+\-@]/', $value)) {
            $value = "'" . $value;
        }

        return $value;
    }

    /**
     * Formats one cell for the exports.
     *
     * @param string $column Column name.
     * @param mixed $value Value to process.
     * @return string
     */
    private static function export_cell(string $column, $value): string {
        if ($column === 'status') {
            $value = util::get_status_label((string)$value);
        }
        $value = self::sanitize_cell($value);

        if (in_array($column, ['open_time', 'close_time'], true)) {
            return str_replace('T', ' ', $value);
        }

        return $value;
    }

    /**
     * Lists the exported columns, in the order expected by the planning template.
     *
     * @return array
     */
    private static function headers(): array {
        return [
            'course_shortname',
            'quiz_name',
            'open_time',
            'close_time',
            'time_limit',
            'access_code',
            'seb_exit_code',
            'access_code_action',
            'seb_action',
            'generate_access_code',
            'generate_seb_exit_code',
            'force_new_codes',
            'status',
            'message',
            'teacher',
            'room',
            'session',
        ];
    }

    /**
     * Writes the planning as a CSV file (UTF-8 with BOM, so that Excel displays accents correctly).
     *
     * @param array $rows Planning rows.
     * @param string $filepath Path of the file to write.
     */
    public static function export_csv(array $rows, string $filepath): void {

        $f = fopen($filepath, 'w');

        // UTF-8 BOM so accented characters display correctly in Excel.
        fprintf($f, chr(0xEF) . chr(0xBB) . chr(0xBF));

        fputcsv($f, self::headers(), ';');

        $previouscourse = null;
        $emptyline = array_fill(0, count(self::headers()), '');

        foreach ($rows as $row) {
            $currentcourse = trim((string)($row['course_shortname'] ?? ''));

            if ($previouscourse !== null && $currentcourse !== $previouscourse) {
                fputcsv($f, $emptyline, ';');
            }

            $line = [];

            foreach (self::headers() as $col) {
                $line[] = self::export_cell($col, $row[$col] ?? '');
            }

            fputcsv($f, $line, ';');

            $previouscourse = $currentcourse;
        }

        fclose($f);
    }

    /**
     * Writes the planning as an Excel file (.xlsx).
     *
     * @param array $rows Planning rows.
     * @param string $filepath Path of the file to write.
     */
    public static function export_excel(array $rows, string $filepath): void {

        $headers = self::headers();

        $matrix = [];

        $previouscourse = null;
        $emptyline = array_fill(0, count($headers), '');

        foreach ($rows as $row) {
            $currentcourse = trim((string)($row['course_shortname'] ?? ''));

            if ($previouscourse !== null && $currentcourse !== $previouscourse) {
                $matrix[] = $emptyline;
            }

            $line = [];

            foreach ($headers as $col) {
                $line[] = self::export_cell($col, $row[$col] ?? '');
            }

            $matrix[] = $line;

            $previouscourse = $currentcourse;
        }

        \local_exammanager\xlsx_writer::write($headers, $matrix, $filepath);
    }

    /**
     * Writes the execution log as a text file.
     *
     * @param array $rows Planning rows.
     * @param string $filepath Path of the file to write.
     */
    public static function export_log(array $rows, string $filepath): void {

        $lines = [];

        foreach ($rows as $row) {
            $lines[] =
                '[' . self::sanitize_cell(util::get_status_label((string)($row['status'] ?? ''))) . '] ' .
                self::sanitize_cell($row['course_shortname'] ?? '') . ' | ' .
                self::sanitize_cell($row['quiz_name'] ?? '') . ' | ' .
                self::export_cell('open_time', $row['open_time'] ?? '') . ' -> ' .
                self::export_cell('close_time', $row['close_time'] ?? '') . ' | ' .
                self::sanitize_cell($row['message'] ?? '');
        }

        file_put_contents($filepath, implode(PHP_EOL, $lines));
    }
}
