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

/**
 * Navigation bar shown at the top of every plugin page.
 *
 * @package    local_exammanager
 * @copyright  2026 KAMA <ousmane.kama@unchk.edu.sn>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class navbar {
    /**
     * Prepares the data of the local_exammanager/navbar template.
     *
     * @param string $active Key of the current page.
     * @return array
     */
    public static function export(string $active): array {
        $pages = [
            'dashboard' => [get_string('dashboard', 'local_exammanager'), 'dashboard.php'],
            'programming' => [get_string('planning', 'local_exammanager'), 'index.php'],
            'activities' => [get_string('activitiesplanning', 'local_exammanager'), 'activities.php'],
            'calendar' => [get_string('calendar', 'local_exammanager'), 'calendar.php'],
            'history' => [get_string('history', 'local_exammanager'), 'history.php'],
            'sessions' => [get_string('sessions', 'local_exammanager'), 'sessions.php'],
            'reports' => [get_string('reports', 'local_exammanager'), 'reports.php'],
        ];

        $items = [];
        foreach ($pages as $key => [$label, $script]) {
            $items[] = [
                'url' => (new \moodle_url('/local/exammanager/' . $script))->out(false),
                'label' => $label,
                'active' => $key === $active,
            ];
        }

        return ['items' => $items];
    }
}
