<?php
// local/institutionreports/lib.php
defined('MOODLE_INTERNAL') || die();

/* ============================================================================
 * Navigation (Site nav and Course "More ▾")
 * ========================================================================== */

/**
 * Show a link in the left navigation / Site home for authorised users.
 */
function local_institutionreports_extend_navigation(global_navigation $nav): void
{
    if (!isloggedin() || isguestuser()) {
        return;
    }
    $sys = context_system::instance();
    if (!has_capability('local/institutionreports:view', $sys)) {
        return;
    }

    $url  = new moodle_url('/local/institutionreports/index.php');
    $node = navigation_node::create(
        'Institution reports',
        $url,
        navigation_node::TYPE_CUSTOM,
        'Institution reports',
        'institutionreports',
        new pix_icon('i/report', '')
    );
    $nav->add_node($node);
}

/**
 * Put a link in the course header “More ▾” menu for authorised users.
 */
function local_institutionreports_extend_navigation_course(navigation_node $coursenode, stdClass $course, context_course $context): void
{
    if (!isloggedin() || isguestuser()) {
        return;
    }
    $sys = context_system::instance();
    if (!has_capability('local/institutionreports:view', $sys)) {
        return;
    }

    $url = new moodle_url('/local/institutionreports/index.php', ['fromcourse' => $course->id]);
    $coursenode->add(
        'Institution reports',
        $url,
        navigation_node::TYPE_SETTING,
        null,
        'local_institutionreports_course_link',
        new pix_icon('i/report', '')
    );
}

/* ============================================================================
 * Data helpers
 * ========================================================================== */

/** All distinct institutions in the site. */
function local_institutionreports_get_institutions(): array
{
    global $DB;
    $sql = "SELECT DISTINCT TRIM(institution) AS inst
              FROM {user}
             WHERE institution IS NOT NULL AND TRIM(institution) <> ''
          ORDER BY inst";
    $recs = $DB->get_records_sql($sql);
    $out = [];
    foreach ($recs as $r) {
        $out[] = $r->inst;
    }
    return $out;
}

/** Distinct departments for a given institution. */
function local_institutionreports_get_departments_for_institution(string $institution): array
{
    global $DB;
    $sql = "SELECT DISTINCT TRIM(department) AS dept
              FROM {user}
             WHERE institution = :inst
               AND department IS NOT NULL
               AND TRIM(department) <> ''
          ORDER BY dept";
    $recs = $DB->get_records_sql($sql, ['inst' => $institution]);
    $out = [];
    foreach ($recs as $r) {
        $out[] = $r->dept;
    }
    return $out;
}

/**
 * Institutions the current user is allowed to see.
 * - If has local/institutionreports:manage ⇒ all institutions.
 * - Else: profile field 'institution' (single) + cohorts named IR:<Institution>.
 */
function local_institutionreports_get_user_allowed_institutions(): array
{
    global $DB, $USER;

    $sys = context_system::instance();
    if (has_capability('local/institutionreports:manage', $sys)) {
        return local_institutionreports_get_institutions();
    }

    $allowed = [];
    if (!empty($USER->institution)) {
        $allowed[] = trim($USER->institution);
    }

    $sql = "SELECT c.name
              FROM {cohort} c
              JOIN {cohort_members} m ON m.cohortid = c.id
             WHERE m.userid = :uid";
    $rows = $DB->get_records_sql($sql, ['uid' => $USER->id]);
    foreach ($rows as $r) {
        $name = trim($r->name ?? '');
        if (stripos($name, 'IR:') === 0) {
            $inst = trim(substr($name, 3));
            if ($inst !== '') {
                $allowed[] = $inst;
            }
        }
    }

    $allowed = array_values(array_unique(array_filter($allowed)));
    if (empty($allowed)) {
        return [];
    }

    // Keep only institutions that exist in the site.
    $existing = array_fill_keys(local_institutionreports_get_institutions(), true);
    return array_values(array_filter($allowed, fn($i) => isset($existing[$i])));
}

/**
 * Departments the user can see in a given institution.
 * - If manage ⇒ all.
 * - If user has any IRD:<Institution>:<Department> cohorts ⇒ only those depts.
 * - Else if user has access to the institution (IR: or profile) ⇒ all depts in it.
 */
function local_institutionreports_get_user_allowed_departments_for_institution(string $institution): array
{
    global $DB, $USER;

    $alldepts = local_institutionreports_get_departments_for_institution($institution);
    $sys = context_system::instance();
    if (has_capability('local/institutionreports:manage', $sys)) {
        return $alldepts;
    }

    $specific = [];
    $sql = "SELECT c.name
              FROM {cohort} c
              JOIN {cohort_members} m ON m.cohortid = c.id
             WHERE m.userid = :uid";
    foreach ($DB->get_records_sql($sql, ['uid' => $USER->id]) as $r) {
        $name = trim($r->name ?? '');
        if (stripos($name, 'IRD:') === 0) {
            // IRD:<Institution>:<Department>
            $parts = explode(':', $name, 3);
            if (count($parts) === 3) {
                [, $inst, $dept] = $parts;
                if (trim($inst) === $institution && trim($dept) !== '') {
                    $specific[] = trim($dept);
                }
            }
        }
    }

    $specific = array_values(array_unique($specific));
    if ($specific) {
        $existing = array_fill_keys($alldepts, true);
        return array_values(array_filter($specific, fn($d) => isset($existing[$d])));
    }

    // If user can see the institution (via IR: or profile), allow all depts.
    $allowedinsts = local_institutionreports_get_user_allowed_institutions();
    if (in_array($institution, $allowedinsts, true)) {
        return $alldepts;
    }
    return [];
}

/** WHERE clause helper for initial filters. */
function local_institutionreports_initial_where(string $col, string $initial, string $paramname, array &$params): string
{
    global $DB;
    $initial = (string)$initial;
    if ($initial === '' || strtolower($initial) === 'all') {
        return '';
    }
    $initial = strtoupper(substr($initial, 0, 1));
    if ($initial < 'A' || $initial > 'Z') {
        return '';
    }
    $params[$paramname] = $initial;
    return " AND UPPER(" . $DB->sql_substr($col, 1, 1) . ") = :{$paramname} ";
}

/**
 * Count users for institution (+dept, initials) with optional allowed department list.
 * @param array<string> $deptin If non-empty and $dept empty, restrict to these departments.
 */
function local_institutionreports_count_institution_users(
    string $institution,
    ?string $dept = null,
    string $finitial = 'all',
    string $linitial = 'all',
    ?array $deptin = null
): int {
    global $DB;
    $params = ['inst' => $institution];
    $where = "u.institution = :inst";
    if (!empty($dept)) {
        $where .= " AND u.department = :dept";
        $params['dept'] = $dept;
    } elseif (!empty($deptin)) {
        list($insql, $inparams) = $DB->get_in_or_equal($deptin, SQL_PARAMS_NAMED, 'd');
        $where .= " AND u.department $insql";
        $params = array_merge($params, $inparams);
    }
    $where .= local_institutionreports_initial_where('u.firstname', $finitial, 'fi', $params);
    $where .= local_institutionreports_initial_where('u.lastname',  $linitial, 'li', $params);
    $sql = "SELECT COUNT(1) FROM {user} u WHERE $where";
    return (int)$DB->get_field_sql($sql, $params);
}

/**
 * Paged users (+dept, initials) with optional allowed department list.
 */
function local_institutionreports_get_institution_users_paged(
    string $institution,
    ?string $dept = null,
    string $finitial = 'all',
    string $linitial = 'all',
    int $limit = 10,
    int $offset = 0,
    ?array $deptin = null
): array {
    global $DB;
    $params = ['inst' => $institution];
    $where = "u.institution = :inst";
    if (!empty($dept)) {
        $where .= " AND u.department = :dept";
        $params['dept'] = $dept;
    } elseif (!empty($deptin)) {
        list($insql, $inparams) = $DB->get_in_or_equal($deptin, SQL_PARAMS_NAMED, 'd');
        $where .= " AND u.department $insql";
        $params = array_merge($params, $inparams);
    }
    $where .= local_institutionreports_initial_where('u.firstname', $finitial, 'fi', $params);
    $where .= local_institutionreports_initial_where('u.lastname',  $linitial, 'li', $params);

    $sql = "SELECT u.id, u.firstname, u.lastname, u.email, u.institution, u.department
              FROM {user} u
             WHERE $where
          ORDER BY u.lastname, u.firstname";
    return array_values($DB->get_records_sql($sql, $params, $offset, $limit));
}

/**
 * Last course access across all enrolled courses for a set of users.
 * @return array<int,int|null> userid => timestamp|null
 */
function local_institutionreports_lastaccess_for_userids(array $userids): array
{
    global $DB;
    if (empty($userids)) {
        return [];
    }
    list($insql, $inparams) = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
    $sql = "SELECT u.id AS userid, MAX(ula.timeaccess) AS lastaccess
              FROM {user} u
              LEFT JOIN {user_enrolments} ue ON ue.userid = u.id AND ue.status = 0
              LEFT JOIN {enrol} e            ON e.id = ue.enrolid AND e.status = 0
              LEFT JOIN {course} c           ON c.id = e.courseid
              LEFT JOIN {user_lastaccess} ula ON ula.userid = u.id AND ula.courseid = c.id
             WHERE u.id $insql
          GROUP BY u.id";
    $rows = $DB->get_records_sql($sql, $inparams);
    $out = [];
    foreach ($rows as $r) {
        $out[(int)$r->userid] = $r->lastaccess ? (int)$r->lastaccess : null;
    }
    return $out;
}

/* Re-used by user.php (unchanged) */
function local_institutionreports_get_user_courses_progress(int $userid): array
{
    global $DB;
    $sql = "
        SELECT
            c.id               AS courseid,
            c.fullname         AS fullname,
            c.shortname        AS shortname,
            c.enablecompletion AS enablecompletion,
            SUM(CASE WHEN cm.id IS NOT NULL AND cm.completion <> 0 THEN 1 ELSE 0 END) AS trackable,
            SUM(CASE WHEN cm.id IS NOT NULL AND cm.completion <> 0
                     AND cmc.completionstate IN (1,2) THEN 1 ELSE 0 END)            AS done,
            MAX(ula.timeaccess) AS lastaccess
        FROM {user_enrolments} ue
        JOIN {enrol} e   ON e.id = ue.enrolid
        JOIN {course} c  ON c.id = e.courseid
        LEFT JOIN {course_modules} cm
               ON cm.course = c.id AND cm.deletioninprogress = 0
        LEFT JOIN {course_modules_completion} cmc
               ON cmc.coursemoduleid = cm.id AND cmc.userid = :uid2
        LEFT JOIN {user_lastaccess} ula
               ON ula.userid = :uid3 AND ula.courseid = c.id
        WHERE ue.userid = :uid1
          AND ue.status = 0
          AND e.status  = 0
        GROUP BY c.id, c.fullname, c.shortname, c.enablecompletion
        ORDER BY c.fullname ASC
    ";
    $rows = $DB->get_records_sql($sql, ['uid1' => $userid, 'uid2' => $userid, 'uid3' => $userid]);
    $byid = [];
    foreach ($rows as $r) {
        $byid[(int)$r->courseid] = $r;
    }
    return $byid;
}
