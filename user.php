<?php
// local/institutionreports/user.php
// Per-user course list with progress bar, compact columns, last login,
// Google-like search, aligned sort+export, and pagination.
// FIX: Excel export now runs BEFORE any output to avoid corrupt downloads.

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/moodlelib.php');
require_once($CFG->libdir . '/weblib.php');
require_once(__DIR__ . '/lib.php');

require_login();
$sysctx = context_system::instance();
require_capability('local/institutionreports:view', $sysctx);

// ---------- Params ----------
$userid         = required_param('id', PARAM_INT);
$inst           = optional_param('inst', '', PARAM_TEXT);
$backinst       = optional_param('backinst', '', PARAM_TEXT);
$backdept       = optional_param('backdept', '', PARAM_TEXT);
$fi             = optional_param('fi', 'all', PARAM_ALPHA);
$li             = optional_param('li', 'all', PARAM_ALPHA);

$q              = optional_param('q', '', PARAM_RAW_TRIMMED);
$sort           = optional_param('sort', 'name', PARAM_ALPHA);     // name|progress|lastaccess
$exportxlsx     = optional_param('exportxlsx', 0, PARAM_BOOL);

// Pagination for courses
$cpage          = optional_param('cpage', 0, PARAM_INT);           // 0-based
$perpage        = 10;                                              // fixed

// ---------- User record ----------
$user = core_user::get_user($userid, '*', MUST_EXIST);
$context = context_user::instance($user->id);
require_capability('moodle/user:viewdetails', $context);

// ---------- Load and prepare data (do this BEFORE any output so export can run cleanly) ----------
$courses = local_institutionreports_get_user_courses_progress($user->id);

// Filter by search
$needle = core_text::strtolower($q ?? '');
$filtered = [];
foreach ($courses as $c) {
    if ($needle !== '') {
        $hay = core_text::strtolower(($c->fullname ?? '') . ' ' . ($c->shortname ?? ''));
        if (mb_strpos($hay, $needle) === false) {
            continue;
        }
    }
    // progress %
    $progress  = null;
    $trackable = (int)($c->trackable ?? 0);
    $done      = (int)($c->done ?? 0);
    if ($trackable > 0) {
        $progress = (int)round(($done / $trackable) * 100);
    }
    $c->__progress = $progress; // null => N/A
    $filtered[] = $c;
}

// Sort
usort($filtered, function ($a, $b) use ($sort) {
    switch ($sort) {
        case 'progress':
            $pa = $a->__progress ?? -1; // N/A last
            $pb = $b->__progress ?? -1;
            return $pb <=> $pa; // desc
        case 'lastaccess':
            $la = (int)($a->lastaccess ?? 0);
            $lb = (int)($b->lastaccess ?? 0);
            return $lb <=> $la; // desc
        case 'name':
        default:
            $na = core_text::strtolower($a->fullname ?? '');
            $nb = core_text::strtolower($b->fullname ?? '');
            return strcmp($na, $nb);
    }
});

// ---------- EARLY EXPORT (no output before this block!) ----------
if ($exportxlsx) {
    require_once($CFG->libdir . '/excellib.class.php');

    // Build filename and start workbook stream (sends correct headers).
    $filename = clean_filename("user_courses_{$user->id}.xlsx");
    $workbook = new MoodleExcelWorkbook("-");
    $workbook->send($filename);
    $sheet    = $workbook->add_worksheet('Courses');

    // Header row.
    $row = 0;
    $col = 0;
    $headers = ['Course', 'Short name', 'Progress', 'Last course access'];
    foreach ($headers as $h) {
        $sheet->write_string($row, $col++, $h);
    }
    $row++;

    // Data rows.
    foreach ($filtered as $c) {
        $col = 0;
        $progresslabel = ($c->__progress === null) ? 'N/A' : $c->__progress . '%';
        $last = !empty($c->lastaccess)
            ? userdate($c->lastaccess, get_string('strftimedatetime', 'langconfig'))
            : '—';

        $sheet->write_string($row, $col++, (string)$c->fullname);
        $sheet->write_string($row, $col++, (string)($c->shortname ?? ''));
        $sheet->write_string($row, $col++, $progresslabel);
        $sheet->write_string($row, $col++, $last);
        $row++;
    }

    // Finalize and stop execution so nothing else is printed.
    $workbook->close();
    exit;
}

// ---------- Page setup (safe to print HTML after export block) ----------
$PAGE->set_context($sysctx);
$PAGE->set_pagelayout('report');
$PAGE->set_url(new moodle_url('/local/institutionreports/user.php', [
    'id' => $userid,
    'inst' => $inst,
    'backinst' => $backinst,
    'backdept' => $backdept,
    'fi' => $fi,
    'li' => $li,
    'q' => $q,
    'sort' => $sort,
    'cpage' => $cpage
]));
$PAGE->set_title("User courses");

// Tiny inline styles for the Google-like search & header bar.
echo html_writer::tag('style', '
.ir-searchwrap{max-width:720px;margin:0 auto 1rem auto;}
.ir-searchbox{border-radius:9999px;padding:.9rem 1.25rem;box-shadow:0 1px 3px rgba(0,0,0,.1);}
.ir-searchrow{display:flex;gap:.5rem;justify-content:center;}
@media (max-width:576px){ .ir-searchrow{flex-direction:column;align-items:stretch;} }
.ir-topbar{display:flex;align-items:center;justify-content:space-between;gap:1rem;margin-bottom:.5rem;}
.ir-topbar .right{display:flex;align-items:center;gap:.5rem;}
');

echo $OUTPUT->header();

// ---------- Back button ----------
$backurl = new moodle_url('/local/institutionreports/index.php', [
    'inst' => $backinst ?: $inst,
    'dept' => $backdept,
    'fi'   => $fi ?: 'all',
    'li'   => $li ?: 'all'
]);
echo html_writer::div(
    html_writer::link($backurl, '&larr; Back to institution users', [
        'class' => 'btn btn-link p-0 mb-3',
        'title' => 'Back'
    ])
);

// ---------- Heading + Last site login ----------
$userfullname = fullname($user);
$deptlabel    = trim((string)$user->department) !== '' ? s($user->department) : '—';
$instlabel    = trim((string)$user->institution) !== '' ? s($user->institution) : ($inst ?: '—');
$lastlogin    = !empty($user->lastlogin) ? userdate($user->lastlogin, get_string('strftimedatetime', 'langconfig')) : '—';

echo html_writer::tag(
    'h2',
    format_string($userfullname) . " – " . format_string($instlabel),
    ['class' => 'mb-1 text-center']
);
echo html_writer::div(
    html_writer::span("Department: ", 'text-muted me-1') . html_writer::span($deptlabel, 'fw-semibold') .
        html_writer::span(' • ', 'text-muted mx-2') .
        html_writer::span("Last site login: ", 'text-muted me-1') . html_writer::span($lastlogin, 'fw-semibold'),
    'mb-4 text-center'
);

// ---------- Google-like centered SEARCH (top) ----------
$searchurl = new moodle_url('/local/institutionreports/user.php', [
    'id' => $user->id,
    'inst' => $inst,
    'backinst' => $backinst,
    'backdept' => $backdept,
    'fi' => $fi,
    'li' => $li,
    'sort' => $sort,
    'cpage' => 0 // reset page on submit
]);

echo html_writer::start_div('text-center mb-3');
echo html_writer::start_tag('form', ['method' => 'get', 'action' => $searchurl->out(false), 'class' => 'ir-searchwrap']);

// Keep context
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'id', 'value' => $user->id]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'inst', 'value' => $inst]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'backinst', 'value' => $backinst]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'backdept', 'value' => $backdept]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'fi', 'value' => $fi ?: 'all']);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'li', 'value' => $li ?: 'all']);

// Search input
echo html_writer::div(
    html_writer::empty_tag('input', [
        'type' => 'text',
        'name' => 'q',
        'value' => $q,
        'class' => 'form-control form-control-lg ir-searchbox',
        'placeholder' => 'Search courses'
    ]),
    'mb-2'
);

// Buttons row (Search / Reset)
$reseturl = new moodle_url('/local/institutionreports/user.php', [
    'id' => $user->id,
    'inst' => $inst,
    'backinst' => $backinst,
    'backdept' => $backdept,
    'fi' => $fi,
    'li' => $li,
    'q' => '',
    'sort' => 'name',
    'cpage' => 0
]);
echo html_writer::start_div('ir-searchrow');
echo html_writer::tag('button', 'Search courses', ['type' => 'submit', 'class' => 'btn btn-primary']);
echo html_writer::link($reseturl, 'Reset', ['class' => 'btn btn-light']);
echo html_writer::end_div();

echo html_writer::end_tag('form');
echo html_writer::end_div();

// ---------- Header bar: Sort + Export aligned (top-right) ----------
$exporturl = new moodle_url('/local/institutionreports/user.php', [
    'id' => $user->id,
    'inst' => $inst,
    'backinst' => $backinst,
    'backdept' => $backdept,
    'fi' => $fi,
    'li' => $li,
    'q' => $q,
    'sort' => $sort,
    'exportxlsx' => 1
]);

echo html_writer::start_div('ir-topbar');
echo html_writer::div('', 'left'); // keep spacing symmetric

echo html_writer::start_div('right d-flex align-items-center gap-2');

// Sort (inline form, autosubmit, resets cpage)
$sorturl = new moodle_url('/local/institutionreports/user.php');
echo html_writer::start_tag('form', ['method' => 'get', 'action' => $sorturl->out(false), 'class' => 'm-0']);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'id', 'value' => $user->id]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'inst', 'value' => $inst]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'backinst', 'value' => $backinst]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'backdept', 'value' => $backdept]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'fi', 'value' => $fi ?: 'all']);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'li', 'value' => $li ?: 'all']);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'q', 'value' => $q]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'cpage', 'value' => 0]);

echo html_writer::select(
    [
        'name'      => 'Course name (A–Z)',
        'progress'  => 'Progress (high → low)',
        'lastaccess' => 'Last course access (newest)'
    ],
    'sort',
    $sort,
    null,
    ['class' => 'form-select', 'onchange' => 'this.form.submit()']
);
echo html_writer::end_tag('form');

// Export button
echo html_writer::link($exporturl, 'Export to Excel', ['class' => 'btn btn-success']);
echo html_writer::end_div(); // right
echo html_writer::end_div(); // topbar

// ---------- Pagination slice ----------
$total   = count($filtered);
$maxpage = $total > 0 ? max(ceil($total / $perpage) - 1, 0) : 0;
if ($cpage < 0) {
    $cpage = 0;
}
if ($cpage > $maxpage) {
    $cpage = $maxpage;
}
$offset  = $cpage * $perpage;
$rows    = array_slice($filtered, $offset, $perpage);

// ---------- Helpers ----------
$progress_bar = function (?int $pct): string {
    if ($pct === null) {
        return html_writer::span('N/A', 'text-muted');
    }
    $pct = max(0, min(100, (int)$pct));
    $inner = html_writer::div('', 'progress-bar bg-success', [
        'role' => 'progressbar',
        'style' => "width: {$pct}%;",
        'aria-valuenow' => $pct,
        'aria-valuemin' => 0,
        'aria-valuemax' => 100,
        'title' => $pct . '%'
    ]);
    return html_writer::tag('div', $inner, ['class' => 'progress', 'style' => 'height:10px;']);
};

$badge_tracking = function (bool $enabled): string {
    return $enabled
        ? html_writer::span('Enabled', 'badge bg-success')
        : html_writer::span('Disabled', 'badge bg-secondary');
};

// ---------- Table (NO short name) ----------
$table = new html_table();
$table->head = ['Course', 'Progress', 'Tracking', 'Last access', 'Action'];
$table->align = ['left', 'left', 'left', 'left', 'left'];
$table->attributes['class'] = 'generaltable w-100';

// Column widths
$colstyles = [
    0 => 'min-width:360px;',   // Course (wide)
    1 => 'width:180px;',       // Progress
    2 => 'width:120px;',       // Tracking badge
    3 => 'width:180px;',       // Last access
    4 => 'width:120px;',       // Action
];

foreach ($rows as $c) {
    $progresshtml = $progress_bar($c->__progress);
    $trackinghtml = $badge_tracking(!empty($c->enablecompletion));
    $last = !empty($c->lastaccess)
        ? userdate($c->lastaccess, get_string('strftimedatetime', 'langconfig'))
        : html_writer::span('—', 'text-muted');

    $courseurl = new moodle_url('/course/view.php', ['id' => $c->courseid]);
    $openbtn = html_writer::link($courseurl, 'Open course', [
        'class' => 'btn btn-sm btn-outline-primary',
        'target' => '_blank',
        'rel' => 'noopener'
    ]);

    $cells = [
        new html_table_cell(format_string($c->fullname)),
        new html_table_cell($progresshtml),
        new html_table_cell($trackinghtml),
        new html_table_cell($last),
        new html_table_cell($openbtn),
    ];
    foreach ($cells as $i => $cell) {
        $cell->style = $colstyles[$i] ?? '';
    }
    $table->data[] = new html_table_row($cells);
}

echo $OUTPUT->heading('User courses', 3);
echo html_writer::table($table);

// Paging bar for courses
$baseurl = new moodle_url('/local/institutionreports/user.php', [
    'id' => $user->id,
    'inst' => $inst,
    'backinst' => $backinst,
    'backdept' => $backdept,
    'fi' => $fi,
    'li' => $li,
    'q' => $q,
    'sort' => $sort
]);
echo $OUTPUT->paging_bar($total, $cpage, $perpage, $baseurl, 'cpage');

echo $OUTPUT->footer();
