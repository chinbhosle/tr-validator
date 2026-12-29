<?php

return [
    'max_upload_bytes' => 20 * 1024 * 1024,

    'tr' => [
        'expected_total_marks' => 700,
        'passing_grades' => ['AA', 'AB', 'BA', 'BB', 'CA', 'CB', 'CC'],
        'failing_grades' => ['FF'],
        'sgpa_tolerance' => 0.01,
        'egp_tolerance' => 0.05,
        'grace_max_total_marks' => 3,
        'grace_max_subjects' => 3,
        // Condonation (**) can appear zero or one time per student, up to 7 marks.
        'condonation_max_marks' => 7,
        'condonation_max_subjects' => 1,

        'grade_points' => [
            'AA' => 10.0,
            'AB' => 9.0,
            'BA' => 8.25,
            'BB' => 7.5,
            'CA' => 6.75,
            'CB' => 6.0,
            'CC' => 5.0,
            'FF' => 0.0,
        ],
    ],

    'provisional_tr' => [
        'expected_total_marks' => 700,
        'expected_subjects' => 10,
        'grace_max_total_marks' => 3,
        'grace_max_subjects' => 3,
        'condonation_max_marks' => 7,
        'condonation_max_subjects' => 1,
    ],

    'backlog_tr' => [
        'expected_total_marks' => 700,
        'passing_grades' => ['AA', 'AB', 'BA', 'BB', 'CA', 'CB', 'CC'],
        'failing_grades' => ['FF'],
        'sgpa_tolerance' => 0.01,
        'egp_tolerance' => 0.05,
        'grace_max_total_marks' => 3,
        'grace_max_subjects' => 3,
        'condonation_max_marks' => 7,
        'condonation_max_subjects' => 1,

        'grade_points' => [
            'AA' => 10.0,
            'AB' => 9.0,
            'BA' => 8.25,
            'BB' => 7.5,
            'CA' => 6.75,
            'CB' => 6.0,
            'CC' => 5.0,
            'FF' => 0.0,
        ],
    ],
];
