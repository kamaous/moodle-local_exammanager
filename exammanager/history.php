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
 * Filterable, paginated history of scheduled exams.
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
$PAGE->set_url(new moodle_url('/local/exammanager/history.php'));
$PAGE->set_title(get_string('history', 'local_exammanager'));
$PAGE->set_heading(get_string('pluginname', 'local_exammanager'));

global $DB, $OUTPUT;

$q = trim(optional_param('q', '', PARAM_TEXT));
$courseidfilter = optional_param('courseid', 0, PARAM_INT);
$shortnamefilter = trim(optional_param('shortname', '', PARAM_TEXT));
$teacherfilter = trim(optional_param('teacher', '', PARAM_TEXT));
$roomfilter = trim(optional_param('room', '', PARAM_TEXT));
$sessionfilter = trim(optional_param('session', '', PARAM_TEXT));
$statusfilter = trim(optional_param('status', '', PARAM_ALPHA));
$datefrom = trim(optional_param('datefrom', '', PARAM_TEXT));
$dateto = trim(optional_param('dateto', '', PARAM_TEXT));
$export = optional_param('export', '', PARAM_ALPHA);
$page = optional_param('page', 0, PARAM_INT);
$perpage = optional_param('perpage', 25, PARAM_INT);
$perpage = min(max($perpage, 10), 100);

$now = time();

$actualcourseid = "CASE WHEN ec.courseid <> 0 THEN ec.courseid ELSE qz.course END";
$actualtimeopen = "CASE WHEN qz.timeopen IS NOT NULL AND qz.timeopen <> 0 THEN qz.timeopen ELSE ec.timeopen END";
$actualtimeclose = "CASE WHEN qz.timeclose IS NOT NULL AND qz.timeclose <> 0 THEN qz.timeclose ELSE ec.timeclose END";
$actualtimelimit = "CASE WHEN qz.timelimit IS NOT NULL THEN qz.timelimit ELSE ec.timelimit END";

$fromsql = "
    FROM {local_exammanager_codes} ec
    LEFT JOIN {quiz} qz ON qz.id = ec.quizid
    LEFT JOIN {course} c ON c.id = $actualcourseid
    LEFT JOIN {modules} md ON md.name = :modulename
    LEFT JOIN {course_modules} cm ON cm.module = md.id AND cm.instance = ec.quizid AND cm.course = c.id
    LEFT JOIN {course_sections} cs ON cs.id = cm.section
";

$where = [];
$params = ['modulename' => 'quiz'];

if ($q !== '') {
    $likesql = $DB->sql_like(
        $DB->sql_concat_join("' '", [
            'ec.quizname',
            'ec.course_shortname',
            'ec.teacher',
            'ec.room',
            'ec.sessionname',
            'c.fullname',
            'c.shortname',
            'qz.name',
        ]),
        ':q',
        false,
        false
    );
    $where[] = $likesql;
    $params['q'] = '%' . $DB->sql_like_escape($q) . '%';
}

if ($courseidfilter > 0) {
    $where[] = "$actualcourseid = :courseidfilter";
    $params['courseidfilter'] = $courseidfilter;
}

if ($shortnamefilter !== '') {
    $where[] = $DB->sql_like('COALESCE(c.shortname, ec.course_shortname)', ':shortnamefilter', false, false);
    $params['shortnamefilter'] = $DB->sql_like_escape($shortnamefilter);
}

if ($teacherfilter !== '') {
    $where[] = 'ec.teacher = :teacherfilter';
    $params['teacherfilter'] = $teacherfilter;
}

if ($roomfilter !== '') {
    $where[] = 'ec.room = :roomfilter';
    $params['roomfilter'] = $roomfilter;
}

if ($sessionfilter !== '') {
    $where[] = 'ec.sessionname = :sessionfilter';
    $params['sessionfilter'] = $sessionfilter;
}

if ($datefrom !== '') {
    $fromts = strtotime($datefrom . ' 00:00:00');
    if ($fromts !== false) {
        $where[] = "$actualtimeopen >= :datefromts";
        $params['datefromts'] = $fromts;
    }
}

if ($dateto !== '') {
    $tots = strtotime($dateto . ' 23:59:59');
    if ($tots !== false) {
        $where[] = "$actualtimeopen <= :datetots";
        $params['datetots'] = $tots;
    }
}

$exists = 'cm.id IS NOT NULL';
$visible = "$exists
    AND COALESCE(c.visible, 1) = 1
    AND COALESCE(cs.visible, 1) = 1
    AND COALESCE(cm.visible, 1) = 1";
$isover = "($actualtimeclose > 0 AND $now > $actualtimeclose)";
$isrunning = "($actualtimeopen > 0 AND $actualtimeclose > 0 AND $now BETWEEN $actualtimeopen AND $actualtimeclose)";
$statusconditions = [
    'error' => 'cm.id IS NULL',
    'hidden' => "($exists AND (COALESCE(c.visible, 1) = 0 OR COALESCE(cs.visible, 1) = 0 OR COALESCE(cm.visible, 1) = 0))",
    'finished' => "($visible AND $isover)",
    'running' => "($visible AND $isrunning)",
    'scheduled' => "($visible AND NOT $isover AND NOT $isrunning)",
];

if ($statusfilter !== '' && isset($statusconditions[$statusfilter])) {
    $where[] = $statusconditions[$statusfilter];
}

$wheresql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

$selectsql = "
    SELECT ec.*,
           c.id AS actualcourseid,
           c.fullname AS coursefullname,
           c.shortname AS courseshortnamecurrent,
           c.visible AS coursevisible,
           qz.name AS quiznamecurrent,
           $actualtimeopen AS actualtimeopen,
           $actualtimeclose AS actualtimeclose,
           $actualtimelimit AS actualtimelimit,
           cm.id AS cmid,
           cm.visible AS cmvisible,
           cs.section AS sectionnum,
           cs.name AS sectionnamecurrent,
           cs.visible AS sectionvisible
    $fromsql
    $wheresql
    ORDER BY ec.timemodified DESC, actualtimeopen DESC, ec.id DESC
";

$countsql = "SELECT COUNT(1) $fromsql $wheresql";
$totalrows = (int)$DB->count_records_sql($countsql, $params);

$statssql = "
    SELECT
        COUNT(1) AS total,
        SUM(CASE WHEN {$statusconditions['running']} THEN 1 ELSE 0 END) AS running,
        SUM(CASE WHEN {$statusconditions['hidden']} THEN 1 ELSE 0 END) AS hidden,
        SUM(CASE WHEN {$statusconditions['finished']} THEN 1 ELSE 0 END) AS finished,
        SUM(CASE WHEN {$statusconditions['error']} THEN 1 ELSE 0 END) AS errors
    $fromsql
    $wheresql
";
$statsrecord = $DB->get_record_sql($statssql, $params);
$stats = [
    'total' => (int)($statsrecord->total ?? 0),
    'running' => (int)($statsrecord->running ?? 0),
    'hidden' => (int)($statsrecord->hidden ?? 0),
    'finished' => (int)($statsrecord->finished ?? 0),
    'errors' => (int)($statsrecord->errors ?? 0),
];

$courseoptions = [0 => get_string('all')];
$courseoptionrecords = $DB->get_records_sql("
    SELECT DISTINCT c.id, c.fullname, c.shortname
      FROM {local_exammanager_codes} ec
      JOIN {quiz} qz ON qz.id = ec.quizid
      JOIN {course} c ON c.id = CASE WHEN ec.courseid <> 0 THEN ec.courseid ELSE qz.course END
     ORDER BY c.fullname ASC
", [], 0, 500);
foreach ($courseoptionrecords as $courseoption) {
    $courseoptions[(int)$courseoption->id] = format_string($courseoption->fullname, true, ['escape' => false])
        . ' (' . $courseoption->shortname . ')';
}


$distinctvalues = function (string $column) use ($DB): array {
    return $DB->get_fieldset_sql(
        "SELECT DISTINCT $column
           FROM {local_exammanager_codes}
          WHERE $column IS NOT NULL AND $column <> ''
       ORDER BY $column ASC"
    );
};
$teachers = $distinctvalues('teacher');
$rooms = $distinctvalues('room');
$sessions = $distinctvalues('sessionname');

$records = ($export === 'csv')
    ? $DB->get_records_sql($selectsql, $params, 0, 10000)
    : $DB->get_records_sql($selectsql, $params, $page * $perpage, $perpage);

$buildrow = function (\stdClass $record): array {
    $quizname = trim((string)($record->quiznamecurrent ?? ''));
    if ($quizname === '') {
        $quizname = trim((string)$record->quizname);
    }
    if ($quizname === '') {
        $quizname = get_string('quiznumber', 'local_exammanager', (int)$record->quizid);
    }

    $coursename = trim((string)($record->coursefullname ?? '')) !== ''
        ? format_string($record->coursefullname, true, ['escape' => false])
        : get_string('coursenumber', 'local_exammanager', (int)$record->courseid);

    $sectionname = '-';
    if (trim((string)($record->sectionnamecurrent ?? '')) !== '') {
        $sectionname = format_string($record->sectionnamecurrent, true, ['escape' => false]);
    } else if (isset($record->sectionnum)) {
        $sectionname = get_string('section') . ' ' . (int)$record->sectionnum;
    }

    $formatdate = function (int $timestamp): string {
        return $timestamp > 0 ? userdate($timestamp, '%Y-%m-%d %H:%M') : '-';
    };
    $shortname = (string)($record->courseshortnamecurrent ?? $record->course_shortname ?? '');

    return [
        'course' => $coursename,
        'courseurl' => !empty($record->actualcourseid)
            ? (new moodle_url('/course/view.php', ['id' => (int)$record->actualcourseid]))->out(false)
            : '',
        'shortname' => $shortname !== '' ? $shortname : '-',
        'quiz' => $quizname,
        'quizurl' => !empty($record->cmid)
            ? (new moodle_url('/course/modedit.php', ['update' => (int)$record->cmid, 'return' => 0]))->out(false)
            : '',
        'section' => $sectionname,
        'open' => $formatdate((int)($record->actualtimeopen ?? 0)),
        'close' => $formatdate((int)($record->actualtimeclose ?? 0)),
        'duration' => get_string('durationminutes', 'local_exammanager', (int)round((int)($record->actualtimelimit ?? 0) / 60)),
        'modified' => $formatdate((int)($record->timemodified ?? 0)),
    ];
};

$rows = [];
foreach ($records as $record) {
    $rows[] = $buildrow($record);
}

$historytableheaders = [
    get_string('course', 'local_exammanager'),
    get_string('shortnamelabel', 'local_exammanager'),
    get_string('historycol_quiztest', 'local_exammanager'),
    get_string('section'),
    get_string('open', 'local_exammanager'),
    get_string('close', 'local_exammanager'),
    get_string('duration', 'local_exammanager'),
    get_string('lastprogrammed', 'local_exammanager'),
];

if ($export === 'csv') {
    require_sesskey();
    $filename = 'exammanager_history_' . date('Ymd_His') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, $historytableheaders, ';', '"', '\\');
    foreach ($rows as $row) {
        // A cell starting with a formula character is neutralised for Excel.
        $line = array_map(function (string $value): string {
            return preg_match('/^[=+@]/', $value) || preg_match('/^-./', $value) ? "'" . $value : $value;
        }, [
            $row['courseurl'] !== '' ? $row['course'] : '-',
            $row['shortname'],
            $row['quiz'],
            $row['section'],
            $row['open'],
            $row['close'],
            $row['duration'],
            $row['modified'],
        ]);
        fputcsv($out, $line, ';', '"', '\\');
    }
    fclose($out);
    exit;
}

$baseparams = [
    'q' => $q,
    'courseid' => $courseidfilter,
    'shortname' => $shortnamefilter,
    'teacher' => $teacherfilter,
    'room' => $roomfilter,
    'session' => $sessionfilter,
    'status' => $statusfilter,
    'datefrom' => $datefrom,
    'dateto' => $dateto,
    'perpage' => $perpage,
];
$pageurl = new moodle_url('/local/exammanager/history.php', $baseparams);
$exporturl = new moodle_url($pageurl, ['sesskey' => sesskey(), 'export' => 'csv']);

$statusoptions = [
    '' => get_string('all'),
    'scheduled' => get_string('historystatusscheduled', 'local_exammanager'),
    'running' => get_string('historystatusrunning', 'local_exammanager'),
    'finished' => get_string('historystatusfinished', 'local_exammanager'),
    'hidden' => get_string('historystatushidden', 'local_exammanager'),
    'error' => get_string('historystatuserror', 'local_exammanager'),
];

$metrics = [];
foreach (
    [
        'total' => 'totlexams',
        'running' => 'historystatsrunning',
        'hidden' => 'historystatshidden',
        'finished' => 'historystatsfinished',
        'errors' => 'rowsinerror',
    ] as $statkey => $stringkey
) {
    $metrics[] = ['label' => get_string($stringkey, 'local_exammanager'), 'value' => (string)$stats[$statkey]];
}

// Options of a filter whose labels are the values themselves.
$valueoptions = function (array $values, string $selected): array {
    $choices = ['' => get_string('all')] + ($values ? array_combine($values, $values) : []);
    return \local_exammanager\output\template_helper::options($choices, $selected);
};
$perpagechoices = [10 => 10, 25 => 25, 50 => 50, 100 => 100];

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_exammanager/history', [
    'nav' => \local_exammanager\output\navbar::export('history'),
    'hero' => [
        'title' => get_string('history', 'local_exammanager'),
        'subtitle' => get_string('history_hero_subtitle', 'local_exammanager'),
        'hasactions' => false,
        'actions' => [],
    ],
    'metrics' => $metrics,
    'actionurl' => (new moodle_url('/local/exammanager/history.php'))->out(false),
    'q' => $q,
    'shortname' => $shortnamefilter,
    'datefrom' => $datefrom,
    'dateto' => $dateto,
    'courseoptions' => \local_exammanager\output\template_helper::options($courseoptions, (string)$courseidfilter),
    'statusoptions' => \local_exammanager\output\template_helper::options($statusoptions, $statusfilter),
    'teacheroptions' => $valueoptions($teachers, $teacherfilter),
    'roomoptions' => $valueoptions($rooms, $roomfilter),
    'sessionoptions' => $valueoptions($sessions, $sessionfilter),
    'perpageoptions' => \local_exammanager\output\template_helper::options($perpagechoices, (string)$perpage),
    'reseturl' => (new moodle_url('/local/exammanager/history.php'))->out(false),
    'exporturl' => $exporturl->out(false),
    'pagingbar' => $OUTPUT->paging_bar($totalrows, $page, $perpage, $pageurl),
    'hasrows' => !empty($rows),
    'headers' => $historytableheaders,
    'rows' => $rows,
]);
echo $OUTPUT->footer();
