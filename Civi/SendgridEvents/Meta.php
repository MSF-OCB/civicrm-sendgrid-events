<?php

namespace Civi\SendgridEvents;

use CRM_SendgridEvents_ExtensionUtil as E;

/**
 * Option lists for the SendgridEvent entity.
 */
class Meta {

  public const STATUS_PENDING = 'pending';
  public const STATUS_PROCESSED = 'processed';
  public const STATUS_IGNORED = 'ignored';
  public const STATUS_ERROR = 'error';

  public static function getStatuses(): array {
    return [
      self::STATUS_PENDING => E::ts('Pending'),
      self::STATUS_PROCESSED => E::ts('Processed'),
      self::STATUS_IGNORED => E::ts('Ignored'),
      self::STATUS_ERROR => E::ts('Error'),
    ];
  }

  public static function getMailTypes(): array {
    return [
      Tagger::TYPE_CIVIMAIL => E::ts('CiviMail mailing'),
      Tagger::TYPE_TRANSACTIONAL => E::ts('Transactional email'),
    ];
  }

}
