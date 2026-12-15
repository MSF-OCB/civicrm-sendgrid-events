<?php

/**
 * @file
 * Bootstrap for the unit tests, which need neither CiviCRM nor a database.
 *
 * Run: phpunit --testsuite unit.
 */

foreach (['Tagger', 'WebhookVerifier', 'Classifier'] as $class) {
  require_once dirname(__DIR__, 2) . "/Civi/SendgridEvents/$class.php";
}
