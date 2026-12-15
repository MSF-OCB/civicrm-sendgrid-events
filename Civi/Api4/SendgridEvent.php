<?php

namespace Civi\Api4;

use Civi\Api4\Generic\DAOEntity;

/**
 * SendgridEvent entity: the log of SendGrid webhook events received by CiviCRM.
 *
 * Provided by the SendGrid Events extension. Can be listed with SearchKit.
 *
 * @searchable secondary
 * @package Civi\Api4
 */
class SendgridEvent extends DAOEntity {

  public static function permissions() {
    return [
      'meta' => ['access CiviCRM'],
      'default' => ['administer sendgrid_events'],
      // Events only come from the webhook. (The processor also checks the
      // signature of each stored event again.)
      'create' => [\CRM_Core_Permission::ALWAYS_DENY_PERMISSION],
      'save' => [\CRM_Core_Permission::ALWAYS_DENY_PERMISSION],
    ];
  }

}
