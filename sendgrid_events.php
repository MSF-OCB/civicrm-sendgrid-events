<?php

require_once 'sendgrid_events.civix.php';

use CRM_SendgridEvents_ExtensionUtil as E;
use Civi\SendgridEvents\Settings;

/**
 * Implements hook_civicrm_config().
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_config/
 */
function sendgrid_events_civicrm_config(&$config): void {
  _sendgrid_events_civix_civicrm_config($config);
}

/**
 * Implements hook_civicrm_install().
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_install
 */
function sendgrid_events_civicrm_install(): void {
  _sendgrid_events_civix_civicrm_install();
}

/**
 * Implements hook_civicrm_postInstall().
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_postInstall
 */
function sendgrid_events_civicrm_postInstall(): void {
  Settings::initToken();
  Settings::ensureSecrets();
}

/**
 * Implements hook_civicrm_enable().
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_enable
 */
function sendgrid_events_civicrm_enable(): void {
  _sendgrid_events_civix_civicrm_enable();
  Settings::ensureSecrets();
}

/**
 * Implements hook_civicrm_alterMailParams().
 *
 * Tags every email sent by CiviCRM with a signed X-SMTPAPI header.
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_alterMailParams/
 */
function sendgrid_events_civicrm_alterMailParams(&$params, $context = NULL): void {
  try {
    $tagger = Settings::tagger();
    if (!$tagger->tag($params, $context) && $tagger->lastSkipReason) {
      \Civi::log('sendgrid_events')->warning('SendGrid Events did not tag an email to {email}: {reason}', [
        'email' => $params['toEmail'] ?? '?',
        'reason' => $tagger->lastSkipReason,
      ]);
    }
  }
  catch (\Throwable $e) {
    // Never block an email because of the tracking header.
    \Civi::log('sendgrid_events')->error('SendGrid Events could not tag an email: {message}', ['message' => $e->getMessage(), 'exception' => $e]);
  }
}

/**
 * Implements hook_civicrm_check().
 *
 * Shows the webhook URL and configuration problems on the System Status page.
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_check/
 */
function sendgrid_events_civicrm_check(&$messages, $statusNames = [], $includeDisabled = FALSE): void {
  if ($statusNames && !array_intersect($statusNames, ['sendgridEventsConfig', 'sendgridEventsErrors'])) {
    return;
  }
  $settingsUrl = CRM_Utils_System::url('civicrm/admin/setting/sendgrid_events', 'reset=1');

  if (Settings::appId() === '' || Settings::secret() === '') {
    $messages[] = new CRM_Utils_Check_Message(
      'sendgridEventsConfig',
      E::ts('Set the application ID in the <a href="%1">SendGrid Events settings</a>. Until then, emails are not tagged and the webhook refuses every request.', [1 => $settingsUrl]),
      E::ts('SendGrid Events: not configured'),
      \Psr\Log\LogLevel::ERROR,
      'fa-envelope'
    );
    return;
  }

  if (Settings::publicKey() === '') {
    $messages[] = new CRM_Utils_Check_Message(
      'sendgridEventsConfig',
      E::ts('The SendGrid Event Webhook is checked with the token of its URL only. Turn on Signature Verification in SendGrid and paste its verification key in the <a href="%1">SendGrid Events settings</a>.', [1 => $settingsUrl])
        . '<br/>' . E::ts('Webhook URL to give to SendGrid: %1', [1 => '<code>' . htmlspecialchars(Settings::webhookUrl()) . '</code>']),
      E::ts('SendGrid Events: webhook signature not checked'),
      \Psr\Log\LogLevel::WARNING,
      'fa-envelope'
    );
  }
  else {
    $messages[] = new CRM_Utils_Check_Message(
      'sendgridEventsConfig',
      E::ts('Application ID: %1', [1 => '<code>' . htmlspecialchars(Settings::appId()) . '</code>'])
        . '<br/>' . E::ts('Webhook URL to give to SendGrid: %1', [1 => '<code>' . htmlspecialchars(Settings::webhookUrl()) . '</code>']),
      E::ts('SendGrid Events'),
      \Psr\Log\LogLevel::INFO,
      'fa-envelope'
    );
  }

  try {
    $errors = (int) CRM_Core_DAO::singleValueQuery("SELECT COUNT(*) FROM civicrm_sendgrid_event WHERE status = 'error' AND attempts >= %1", [
      1 => [\Civi\SendgridEvents\Processor::MAX_ATTEMPTS, 'Integer'],
    ]);
  }
  catch (\Throwable $e) {
    // Table not there yet (during installation).
    $errors = 0;
  }
  if ($errors) {
    $messages[] = new CRM_Utils_Check_Message(
      'sendgridEventsErrors',
      E::ts('%1 SendGrid event(s) could not be processed. Look at the CiviCRM log and at the SendgridEvent records with the status Error (e.g. with SearchKit).', [1 => $errors]),
      E::ts('SendGrid Events: processing errors'),
      \Psr\Log\LogLevel::ERROR,
      'fa-envelope'
    );
  }
}
