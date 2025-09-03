<?php
defined('MOODLE_INTERNAL') || die();

$capabilities = [
    // Open the Institution Reports UI.
    'local/institutionreports:view' => [
        'riskbitmask'  => RISK_PERSONAL,
        'captype'      => 'read',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes'   => [
            // Leave empty by default. You will grant via a custom role (non-admin).
        ],
    ],

    // (Optional) See all institutions (ignores per-user restrictions).
    'local/institutionreports:manage' => [
        'riskbitmask'  => RISK_PERSONAL,
        'captype'      => 'read',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes'   => [
            'manager' => CAP_ALLOW, // Managers see everything by default.
        ],
    ],
];
