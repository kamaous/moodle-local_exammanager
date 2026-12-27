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
 * CSV / XLSX planning file reader.
 *
 * @package    local_exammanager
 * @copyright  2026 KAMA <ousmane.kama@unchk.edu.sn>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_exammanager;

/**
 * Reads planning files (CSV, XLS, XLSX).
 */
class reader {
    /** Columns holding a date and time (exam planning and activity restrictions). */
    const DATE_COLUMNS = ['open_time', 'close_time', 'date_time', 'date', 'date_restriction'];

    /**
     * Reads the rows of a CSV or Excel planning file.
     *
     * @param string $filepath Path of the file to write.
     * @return array
     */
    public static function read_rows(string $filepath): array {

        global $CFG;

        $rows = [];
        $ext = strtolower(pathinfo($filepath, PATHINFO_EXTENSION));

        /* ======================
           CSV
        ====================== */
        if ($ext === 'csv') {
            $fh = fopen($filepath, 'r');

            if (!$fh) {
                throw new \moodle_exception('cannotreadcsv', 'local_exammanager');
            }

            $header = fgetcsv($fh, 0, ';');

            if ($header === false || empty($header)) {
                throw new \moodle_exception('csvemptyorinvalidheaders', 'local_exammanager');
            }

            $header = array_map(function ($value) {
                $value = trim((string)$value);
                $value = preg_replace('/^\xEF\xBB\xBF/u', '', $value);
                return $value;
            }, $header);

            // Columns without a title (often left by Excel after the data) are ignored.
            $titles = array_filter($header, 'strlen');
            if (empty($titles) || count($titles) !== count(array_unique($titles))) {
                throw new \moodle_exception('csvduplicatecolumns', 'local_exammanager');
            }

            while (($data = fgetcsv($fh, 0, ';')) !== false) {
                if (count(array_filter($data)) === 0) {
                    continue;
                }

                if (count($data) !== count($header)) {
                    throw new \moodle_exception('csvinconsistentcolumns', 'local_exammanager');
                }

                $combined = array_combine($header, $data);
                if ($combined === false) {
                    throw new \moodle_exception('csvcannotmapcolumns', 'local_exammanager');
                }

                unset($combined['']);
                $rows[] = array_map(function ($value) {
                    return trim((string)$value);
                }, $combined);
            }

            fclose($fh);
            return $rows;
        }

        /* ======================
           XLSX / XLS
        ====================== */
        if ($ext === 'xlsx' || $ext === 'xls') {
            // Load PhpSpreadsheet if available.
            if (file_exists($CFG->dirroot . '/lib/phpspreadsheet/vendor/autoload.php')) {
                require_once($CFG->dirroot . '/lib/phpspreadsheet/vendor/autoload.php');
            } else if (file_exists($CFG->dirroot . '/vendor/autoload.php')) {
                require_once($CFG->dirroot . '/vendor/autoload.php');
            }

            // Check availability.
            if (!class_exists('\PhpOffice\PhpSpreadsheet\IOFactory')) {
                throw new \moodle_exception('phpspreadsheetmissing', 'local_exammanager');
            }

            try {
                $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($filepath);
                $sheet = $spreadsheet->getActiveSheet();
                $data = $sheet->toArray(null, true, true, false);
                // Same cells without display format. A real Excel date is shown according to the cell
                // format (often month/day, depending on the computer): only its stored number is reliable.
                $rawdata = $sheet->toArray(null, true, false, false);
                $calendar = method_exists($spreadsheet, 'getExcelCalendar')
                    ? $spreadsheet->getExcelCalendar()
                    : \PhpOffice\PhpSpreadsheet\Shared\Date::getExcelCalendar();
                $is1904 = (int)$calendar === 1904;

                if (empty($data)) {
                    throw new \moodle_exception('excelfileempty', 'local_exammanager');
                }

                $header = array_map(function ($value) {
                    return trim((string)$value);
                }, $data[0]);

                // Columns without a title (often left by Excel after the data) are ignored.
                $header = array_filter($header, 'strlen');
                if (empty($header) || count($header) !== count(array_unique($header))) {
                    throw new \moodle_exception('excelinvalidheaders', 'local_exammanager');
                }

                for ($i = 1; $i < count($data); $i++) {
                    $row = $data[$i];

                    if (count(array_filter($row)) === 0) {
                        continue;
                    }

                    $assoc = [];

                    foreach ($header as $index => $colname) {
                        $assoc[$colname] = trim((string)($row[$index] ?? ''));

                        $rawvalue = $rawdata[$i][$index] ?? null;
                        if (in_array($colname, self::DATE_COLUMNS, true) && (is_int($rawvalue) || is_float($rawvalue))) {
                            $assoc[$colname] = util::excel_serial_to_datetime((float)$rawvalue, $is1904);
                        }
                    }

                    // Content found only under columns without a title: not a planning row.
                    if (count(array_filter($assoc, 'strlen')) === 0) {
                        continue;
                    }

                    $rows[] = $assoc;
                }

                return $rows;
            } catch (\Throwable $e) {
                debugging('ExamManager Excel read error: ' . $e->getMessage(), DEBUG_DEVELOPER);
                throw new \moodle_exception('excelreaderror', 'local_exammanager');
            }
        }

        /* ======================
           OTHER FORMAT
        ====================== */
        throw new \moodle_exception('unsupportedformat', 'local_exammanager', '', $ext);
    }
}
