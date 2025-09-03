<?php
// local/institutionreports/index.php
// Institution users listing with A–Z filters, per-page pagination,
// institution/department restrictions per user, and "View courses" actions.

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/moodlelib.php');
require_once(__DIR__ . '/lib.php');

require_login();
$sysctx = context_system::instance();
require_capability('local/institutionreports:view', $sysctx);

// Params (stable defaults)
$institution  = (string)optional_param('inst', '', PARAM_TEXT);
$dept         = (string)optional_param('dept', '', PARAM_TEXT);
$finitial     = (string)optional_param('fi', 'all', PARAM_ALPHA);
$linitial     = (string)optional_param('li', 'all', PARAM_ALPHA);
$page         = optional_param('page', 0, PARAM_INT);   // 0-based
$perpage      = optional_param('perpage', 10, PARAM_INT);

// Allowed institutions for current user.
$allowedinsts = local_institutionreports_get_user_allowed_institutions();
if (empty($allowedinsts)) {
    echo $OUTPUT->header();
    echo $OUTPUT->notification('You do not have any assigned institutions to view. Ask an administrator to add you to cohorts named "IR:&lt;Institution&gt;" or set your profile Institution.', 'notifyproblem');
    echo $OUTPUT->footer();
    exit;
}
if ($institution === '' || !in_array($institution, $allowedinsts, true)) {
    $institution = $allowedinsts[0];
}

// Per-page options.
$allowedpp = [5, 10, 20];
if (!in_array($perpage, $allowedpp, true)) {
    $perpage = 10;
}

// Departments (allowed for this user).
$alldepts    = local_institutionreports_get_departments_for_institution($institution);
$alloweddepts = local_institutionreports_get_user_allowed_departments_for_institution($institution);
// If user has specific IRD cohorts, enforce them; otherwise they can see all depts in institution.
$enforceddeptlist = !empty($alloweddepts) ? $alloweddepts : []; // empty means “all depts allowed”

// If a dept is chosen but not in the allowed list, reset to '' (all allowed).
if ($dept !== '' && !empty($enforceddeptlist) && !in_array($dept, $enforceddeptlist, true)) {
    $dept = '';
}

// Page setup
$PAGE->set_context($sysctx);
$PAGE->set_pagelayout('report');
$PAGE->set_url(new moodle_url('/local/institutionreports/index.php', [
    'inst' => $institution,
    'dept' => $dept,
    'fi' => $finitial,
    'li' => $linitial,
    'page' => $page,
    'perpage' => $perpage
]));
$PAGE->set_title('Institution users');

echo $OUTPUT->header();
$PAGE->set_heading($institution . ' — Users');

// Utilities
$format_lastaccess = function ($ts) {
    if (empty($ts)) {
        return null;
    }
    return userdate((int)$ts, get_string('strftimedatetime', 'langconfig'));
};

// A–Z renderer
$render_alpha_bar = function (string $label, string $param, string $current, string $institution, string $dept, int $perpage) {
    $letters = range('A', 'Z');
    $out = html_writer::start_div('mb-2');
    $out .= html_writer::span($label . ' ', 'me-2 fw-semibold');

    $base = new moodle_url('/local/institutionreports/index.php', [
        'inst' => $institution,
        'dept' => $dept,
        'fi'   => ($param === 'fi' ? $current : 'all'),
        'li'   => ($param === 'li' ? $current : 'all'),
        'page' => 0,
        'perpage' => $perpage,
    ]);

    $active = function ($val) use ($current) {
        return (strtolower($val) === strtolower($current)) ? 'btn-primary' : 'btn-light';
    };

    // "All"
    $u = clone $base;
    $u->param($param, 'all');
    $out .= html_writer::link($u, 'All', ['class' => 'btn btn-sm ' . $active('all') . ' me-1']);
    foreach ($letters as $L) {
        $u = clone $base;
        $u->param($param, $L);
        $out .= html_writer::link($u, $L, ['class' => 'btn btn-sm ' . $active($L) . ' me-1']);
    }
    $out .= html_writer::end_div();
    return $out;
};

// Controls
echo $OUTPUT->heading('Institution users', 2);
echo html_writer::start_div('ir-controls card card-body mb-3');

// Filters form (auto submit)
echo html_writer::start_tag('form', [
    'method' => 'get',
    'action' => (new moodle_url('/local/institutionreports/index.php'))->out(false),
    'class'  => 'm-0'
]);
// Keep initials; reset page on change
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'fi', 'value' => $finitial ?: 'all']);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'li', 'value' => $linitial ?: 'all']);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'page', 'value' => 0]);

echo html_writer::start_div('d-flex flex-wrap align-items-end gap-2');

// Institution selector (allowed only)
$instopts = [];
foreach ($allowedinsts as $inst) {
    $instopts[$inst] = $inst;
}
echo html_writer::div(
    html_writer::label('Institution', 'ir-inst', ['class' => 'form-label fw-semibold']) .
        html_writer::select($instopts, 'inst', $institution, null, [
            'class' => 'form-select',
            'id' => 'ir-inst',
            'onchange' => 'this.form.submit()'
        ]),
    'ir-field'
);

// Department selector (restricted to allowed depts if enforced)
$deptopts = ['' => empty($enforceddeptlist) ? 'All departments' : 'All allowed departments'];
$deptsource = !empty($enforceddeptlist) ? $enforceddeptlist : $alldepts;
foreach ($deptsource as $d) {
    $deptopts[$d] = $d;
}

echo html_writer::div(
    html_writer::label('Department', 'ir-dept', ['class' => 'form-label fw-semibold']) .
        html_writer::select($deptopts, 'dept', $dept, null, [
            'class' => 'form-select',
            'id' => 'ir-dept',
            'onchange' => 'this.form.submit()'
        ]),
    'ir-field'
);

// Per-page
$ppopts = [5 => '5', 10 => '10', 20 => '20'];
echo html_writer::div(
    html_writer::label('Per page', 'ir-perpage', ['class' => 'form-label fw-semibold']) .
        html_writer::select($ppopts, 'perpage', $perpage, null, [
            'class' => 'form-select',
            'id' => 'ir-perpage',
            'onchange' => 'this.form.submit()'
        ]),
    'ir-field'
);

echo html_writer::end_div(); // row
echo html_writer::end_tag('form');

// A–Z
echo html_writer::div(
    $render_alpha_bar('First name', 'fi', $finitial ?: 'all', $institution, $dept, $perpage) .
        $render_alpha_bar('Last name',  'li', $linitial ?: 'all',  $institution, $dept, $perpage),
    'mt-3'
);

echo html_writer::end_div(); // card

// Count & fetch page (respect enforced allowed departments)
$total = local_institutionreports_count_institution_users(
    $institution,
    ($dept ?: null),
    $finitial ?: 'all',
    $linitial ?: 'all',
    (!empty($enforceddeptlist) ? $enforceddeptlist : null)
);
$maxpage = ($perpage > 0) ? max(ceil($total / $perpage) - 1, 0) : 0;
if ($page < 0) {
    $page = 0;
}
if ($page > $maxpage) {
    $page = $maxpage;
}
$offset = $page * $perpage;

$users = local_institutionreports_get_institution_users_paged(
    $institution,
    ($dept ?: null),
    $finitial ?: 'all',
    $linitial ?: 'all',
    $perpage,
    $offset,
    (!empty($enforceddeptlist) ? $enforceddeptlist : null)
);

// Last access for displayed users
$userids = array_map(static fn($u) => (int)$u->id, $users);
$lastmap = local_institutionreports_lastaccess_for_userids($userids);

// Table
$table = new html_table();
$table->head = ['Name', 'Email', 'Department', 'Last access', 'Action'];
$table->attributes['class'] = 'generaltable w-100';

foreach ($users as $u) {
    $name       = fullname($u);
    $email      = s($u->email);
    $department = s((string)($u->department ?? ''));
    $lastts     = $lastmap[(int)$u->id] ?? null;
    $laststr    = $lastts ? $format_lastaccess($lastts) : null;

    $viewurl = new moodle_url('/local/institutionreports/user.php', [
        'id'               => $u->id,
        'inst'             => $institution,
        'backinst'         => $institution,
        'backdept'         => $dept,
        'backq'            => '',
        'backonlywithdept' => 0,
        'fi'               => $finitial ?: 'all',
        'li'               => $linitial ?: 'all',
    ]);

    $table->data[] = [
        $name,
        html_writer::link('mailto:' . $email, $email),
        $department !== '' ? $department : html_writer::span('—', 'text-muted'),
        $laststr ? s($laststr) : html_writer::span('—', 'text-muted'),
        html_writer::link($viewurl, 'View courses', ['class' => 'btn btn-sm btn-outline-primary']),
    ];
}

echo $OUTPUT->heading('Institution: ' . format_string($institution), 3);
echo html_writer::table($table);

// Paging bar
$baseurl = new moodle_url('/local/institutionreports/index.php', [
    'inst' => $institution,
    'dept' => $dept,
    'fi'   => $finitial ?: 'all',
    'li'   => $linitial ?: 'all',
    'perpage' => $perpage,
]);
echo $OUTPUT->paging_bar($total, $page, $perpage, $baseurl);

echo $OUTPUT->footer();
