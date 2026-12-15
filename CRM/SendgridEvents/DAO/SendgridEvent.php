<?php

/**
 * DAOs provide an OOP-style facade for reading and writing database records.
 *
 * This stub provides compatibility. The schema lives in
 * schema/SendgridEvent.entityType.php.
 *
 * @property int|string|null $id
 * @property string|null $sg_event_id
 * @property string|null $sg_message_id
 * @property string|null $event
 * @property string|null $email
 * @property string|null $event_date
 * @property string|null $mail_type
 * @property int|string|null $job_id
 * @property int|string|null $event_queue_id
 * @property int|string|null $contact_id
 * @property string|null $reason
 * @property string|null $bounce_classification
 * @property string|null $status
 * @property string|null $action_taken
 * @property int|string|null $attempts
 * @property string|null $payload
 * @property string|null $received_date
 * @property string|null $processed_date
 */
class CRM_SendgridEvents_DAO_SendgridEvent extends CRM_SendgridEvents_DAO_Base {

  /**
   * Required by older versions of CiviCRM (<5.74).
   *
   * @var string
   */
  // phpcs:ignore Drupal.NamingConventions.ValidVariableName.LowerCamelName
  public static $_tableName = 'civicrm_sendgrid_event';

}
