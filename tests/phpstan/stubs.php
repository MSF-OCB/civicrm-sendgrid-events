<?php

/**
 * @file
 * Classes PHPStan cannot find in civicrm-core alone.
 */

/**
 * From civicrm-packages (PEAR), parent of CRM_Core_Exception.
 */
class PEAR_Exception extends Exception {}

/**
 * Alias created at run time by sendgrid_events.civix.php.
 */
abstract class CRM_SendgridEvents_DAO_Base extends CRM_Core_DAO_Base {}
