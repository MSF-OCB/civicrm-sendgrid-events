<?php

/**
 * @file
 * API v3 Job.process_sendgrid_events.
 */

use Civi\SendgridEvents\Processor;
use Civi\SendgridEvents\Settings;
use CRM_SendgridEvents_ExtensionUtil as E;

/**
 * Job.process_sendgrid_events API specification.
 *
 * @param array $spec
 *   Parameters of the action.
 */
function _civicrm_api3_job_process_sendgrid_events_spec(&$spec) {
  $spec['limit'] = [
    'title' => E::ts('Maximum events per run'),
    'type' => CRM_Utils_Type::T_INT,
    'api.default' => 1000,
  ];
}

/**
 * Job.process_sendgrid_events: apply the stored SendGrid events.
 *
 * Then delete the events older than the retention period.
 *
 * @param array $params
 *
 * @return array
 */
function civicrm_api3_job_process_sendgrid_events($params) {
  $processor = new Processor();
  $counts = $processor->processPending(max(1, (int) ($params['limit'] ?? 1000)));
  if ($counts === NULL) {
    $dao = NULL;
    return civicrm_api3_create_success([], $params, 'Job', 'process_sendgrid_events', $dao, ['summary' => E::ts('Another run is processing the SendGrid events; skipped.')]);
  }
  $purged = $processor->purge(Settings::retentionDays());

  $summary = E::ts('Processed: %1, ignored: %2, errors: %3, old events deleted: %4.', [
    1 => $counts['processed'] ?? 0,
    2 => $counts['ignored'] ?? 0,
    3 => $counts['error'] ?? 0,
    4 => $purged,
  ]);
  $dao = NULL;
  return civicrm_api3_create_success($counts + ['purged' => $purged], $params, 'Job', 'process_sendgrid_events', $dao, ['summary' => $summary]);
}
