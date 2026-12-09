<?php

return [
    'default' => env('LOG_CHANNEL', 'stack'),

    'channels' => [
        'stack' => [
            'driver' => 'stack',
            'channels' => array_filter(array_map('trim', explode(',', (string) env('LOG_STACK', 'daily,stderr')))),
            'ignore_exceptions' => false,
        ],

        'daily' => [
            'driver' => 'daily',
            'path' => storage_path('logs/lumen.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'days' => (int) env('LOG_DAYS', 14),
        ],

        // OldErpLoanSyncJob: storage/logs/old-erp-loan-sync-YYYY-MM-DD.log
        'old_erp_loan_sync' => [
            'driver' => 'daily',
            'path' => storage_path('logs/old-erp-loan-sync.log'),
            'level' => 'debug',
            'days' => 90,
        ],

        // OldErpLateConsiderSyncJob: storage/logs/old-erp-late-consider-sync-YYYY-MM-DD.log
        'old_erp_late_consider_sync' => [
            'driver' => 'daily',
            'path' => storage_path('logs/old-erp-late-consider-sync.log'),
            'level' => 'debug',
            'days' => 90,
        ],

        // OldErpHolidaySyncJob: storage/logs/old-erp-holiday-sync-YYYY-MM-DD.log
        'old_erp_holiday_sync' => [
            'driver' => 'daily',
            'path' => storage_path('logs/old-erp-holiday-sync.log'),
            'level' => 'debug',
            'days' => 90,
        ],

        // EmployeeDeactivation old ERP resign approve: storage/logs/old-erp-resign-sync-YYYY-MM-DD.log
        'old_erp_resign_sync' => [
            'driver' => 'daily',
            'path' => storage_path('logs/old-erp-resign-sync.log'),
            'level' => 'debug',
            'days' => 90,
        ],

        // OldErpAttendanceSyncJob: storage/logs/old-erp-attendance-sync-YYYY-MM-DD.log
        'old_erp_attendance_sync' => [
            'driver' => 'daily',
            'path' => storage_path('logs/old-erp-attendance-sync.log'),
            'level' => 'debug',
            'days' => 90,
        ],

        // OldErpSalarySetupSyncJob: storage/logs/old-erp-salary-setup-sync-YYYY-MM-DD.log
        'old_erp_salary_setup_sync' => [
            'driver' => 'daily',
            'path' => storage_path('logs/old-erp-salary-setup-sync.log'),
            'level' => 'debug',
            'days' => 90,
        ],

        // OldErpSalaryJournalSyncJob: storage/logs/old-erp-salary-journal-sync-YYYY-MM-DD.log
        'old_erp_salary_journal_sync' => [
            'driver' => 'daily',
            'path' => storage_path('logs/old-erp-salary-journal-sync.log'),
            'level' => 'debug',
            'days' => 90,
        ],

        'stderr' => [
            'driver' => 'monolog',
            'handler' => Monolog\Handler\StreamHandler::class,
            'with' => [
                'stream' => 'php://stderr',
            ],
            'level' => env('LOG_LEVEL', 'debug'),
        ],

        'errorlog' => [
            'driver' => 'errorlog',
            'level' => env('LOG_LEVEL', 'debug'),
        ],
    ],
];

