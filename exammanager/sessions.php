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
 * Exam sessions page.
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
$PAGE->set_url(new moodle_url('/local/exammanager/sessions.php'));
$PAGE->set_title(get_string('sessions', 'local_exammanager'));
$PAGE->set_heading(get_string('pluginname', 'local_exammanager'));

// Programmed exams, grouped by the session given in the planning.
$sessions = $DB->get_records_sql(
    "SELECT sessionname, COUNT(*) AS total, MIN(timeopen) AS firstopen, MAX(timeclose) AS lastclose
       FROM {local_exammanager_codes}
      WHERE sessionname <> ''
   GROUP BY sessionname
   ORDER BY MIN(timeopen) ASC"
);
$rows = [];
foreach ($sessions as $session) {
    $rows[] = ['cells' => [
        $session->sessionname,
        (string)$session->total,
        userdate($session->firstopen, '%Y-%m-%d %H:%M'),
        userdate($session->lastclose, '%Y-%m-%d %H:%M'),
    ]];
}

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_exammanager/sessions', [
    'nav' => \local_exammanager\output\navbar::export('sessions'),
    'hero' => [
        'title' => get_string('sessiontitle', 'local_exammanager'),
        'subtitle' => get_string('sessions_hero_subtitle', 'local_exammanager'),
        'hasactions' => false,
        'actions' => [],
    ],
    'table' => [
        'hasrows' => !empty($rows),
        'headers' => [
            get_string('sessionlabel', 'local_exammanager'),
            get_string('totlexams', 'local_exammanager'),
            get_string('sessionfirstopen', 'local_exammanager'),
            get_string('sessionlastclose', 'local_exammanager'),
        ],
        'rows' => $rows,
        'emptymessage' => get_string('nosessions', 'local_exammanager'),
    ],
]);
echo $OUTPUT->footer();
