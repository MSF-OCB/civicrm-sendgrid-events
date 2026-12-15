<?php

use CRM_SendgridEvents_ExtensionUtil as E;

return [
  [
    'name' => 'Job_process_sendgrid_events',
    'entity' => 'Job',
    'cleanup' => 'always',
    'update' => 'unmodified',
    'params' => [
      'version' => 4,
      'values' => [
        'name' => E::ts('Process SendGrid events'),
        'description' => E::ts('Applies the bounces, spam reports and unsubscribes received from SendGrid, then deletes the old processed events.'),
        'run_frequency' => 'Always',
        'api_entity' => 'Job',
        'api_action' => 'process_sendgrid_events',
        'parameters' => 'limit=1000',
        'is_active' => TRUE,
      ],
    ],
  ],
];
