<?php

return [
    'task_statuses' => [
        'not_started',
        'in_progress',
        'pending_review',
        'completed',
        'on_hold',
        'delayed',
    ],

    'task_transitions' => [
        'not_started' => ['in_progress', 'on_hold'],
        'in_progress' => ['pending_review', 'on_hold'],
        'pending_review' => ['completed', 'in_progress', 'on_hold'],
        'on_hold' => ['in_progress'],
        'delayed' => ['in_progress', 'pending_review', 'on_hold'],
        'completed' => [],
    ],

    'task_priorities' => ['low', 'normal', 'high', 'urgent'],

    'due_soon_days' => (int) env('PROJECT_TASK_DUE_SOON_DAYS', 3),
];
