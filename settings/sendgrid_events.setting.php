<?php

use CRM_SendgridEvents_ExtensionUtil as E;

/*
 * Settings of the SendGrid Events extension.
 *
 * Settings with group "sendgrid_events" appear on the page
 * Administer > System Settings > SendGrid Events Settings
 * (civicrm/admin/setting/sendgrid_events), through the setting-admin mixin.
 */

$base = [
  'group_name' => 'SendGrid Events Preferences',
  'group' => 'sendgrid_events',
  'is_domain' => 1,
  'is_contact' => 0,
  'add' => '1.0',
];

return [
  'sendgrid_events_app_id' => $base + [
    'name' => 'sendgrid_events_app_id',
    'type' => 'String',
    'html_type' => 'text',
    'html_attributes' => ['size' => 40, 'maxlength' => 64],
    'default' => '',
    'title' => E::ts('Application ID'),
    'description' => E::ts('Identifies this CiviCRM among the applications that use the same SendGrid account. It is sent with every email and returned by SendGrid with every event; events with another ID are ignored. Use a different ID on every site, including test sites. Letters, digits, dots, dashes, underscores and @. Set to civicrm@<host name of the site> when the extension is enabled; changing it makes the events of emails already sent ignored.'),
    'validate_callback' => 'Civi\SendgridEvents\Settings::validateAppId',
    'settings_pages' => ['sendgrid_events' => ['weight' => 10]],
  ],
  'sendgrid_events_webhook_public_key' => $base + [
    'name' => 'sendgrid_events_webhook_public_key',
    'type' => 'String',
    'html_type' => 'textarea',
    'html_attributes' => ['rows' => 3, 'cols' => 60],
    'default' => '',
    'title' => E::ts('Webhook verification key'),
    'description' => E::ts('Recommended. In SendGrid, enable Signature Verification on the Event Webhook and paste its verification key here. CiviCRM then rejects every request that SendGrid did not sign.'),
    'validate_callback' => 'Civi\SendgridEvents\Settings::validatePublicKey',
    'settings_pages' => ['sendgrid_events' => ['weight' => 20]],
  ],
  'sendgrid_events_webhook_token' => $base + [
    'name' => 'sendgrid_events_webhook_token',
    'type' => 'String',
    'html_type' => 'text',
    'html_attributes' => ['size' => 40, 'maxlength' => 128],
    'default' => '',
    'title' => E::ts('Webhook token'),
    'description' => E::ts('Secret that must be in the webhook URL (…/civicrm/sendgrid/webhook?token=…). Generated at installation; at least 32 characters. It is checked in addition to the verification key, or alone when there is no key. Leave empty to rely on the verification key only (recommended once it is set: the token appears in web server logs). The full URL is shown in Administer > Administration Console > System Status.'),
    'validate_callback' => 'Civi\SendgridEvents\Settings::validateToken',
    'settings_pages' => ['sendgrid_events' => ['weight' => 30]],
  ],
  'sendgrid_events_tag_transactional' => $base + [
    'name' => 'sendgrid_events_tag_transactional',
    'type' => 'Boolean',
    'html_type' => 'toggle',
    'default' => TRUE,
    'title' => E::ts('Follow transactional emails'),
    'description' => E::ts('Also tag the emails that are not CiviMail mailings (receipts, confirmations, scheduled reminders, emails sent to a contact…), so that their hard bounces put the address on hold.'),
    'settings_pages' => ['sendgrid_events' => ['weight' => 40]],
  ],
  'sendgrid_events_spamreport_optout' => $base + [
    'name' => 'sendgrid_events_spamreport_optout',
    'type' => 'Boolean',
    'html_type' => 'toggle',
    'default' => TRUE,
    'title' => E::ts('Opt out contacts who report spam'),
    'description' => E::ts('When a recipient marks an email as spam, opt the contact out of bulk email and put the address on hold (opt out). When off, spam reports are only logged.'),
    'settings_pages' => ['sendgrid_events' => ['weight' => 50]],
  ],
  'sendgrid_events_categories' => $base + [
    'name' => 'sendgrid_events_categories',
    'type' => 'String',
    'html_type' => 'text',
    'html_attributes' => ['size' => 40, 'maxlength' => 255],
    'default' => '',
    'title' => E::ts('SendGrid categories'),
    'description' => E::ts('Optional, comma-separated. Categories added to every email, to filter the statistics of this CiviCRM in SendGrid.'),
    'settings_pages' => ['sendgrid_events' => ['weight' => 60]],
  ],
  'sendgrid_events_disable_tracking' => $base + [
    'name' => 'sendgrid_events_disable_tracking',
    'type' => 'Boolean',
    'html_type' => 'toggle',
    'default' => FALSE,
    'title' => E::ts('Turn off SendGrid open and click tracking'),
    'description' => E::ts('Ask SendGrid not to rewrite links nor add its tracking pixel in the emails of this CiviCRM. CiviCRM keeps its own open and click tracking.'),
    'settings_pages' => ['sendgrid_events' => ['weight' => 70]],
  ],
  'sendgrid_events_retention_days' => $base + [
    'name' => 'sendgrid_events_retention_days',
    'type' => 'Integer',
    'html_type' => 'text',
    'html_attributes' => ['size' => 6],
    'default' => 180,
    'title' => E::ts('Keep events (days)'),
    'description' => E::ts('Events older than this are deleted by the scheduled job, and the webhook refuses events older than this (they could no longer be recognised as duplicates). 0 keeps them forever.'),
    'settings_pages' => ['sendgrid_events' => ['weight' => 80]],
  ],
  'sendgrid_events_signing_secret' => $base + [
    'name' => 'sendgrid_events_signing_secret',
    'type' => 'String',
    'html_type' => 'text',
    'default' => '',
    'title' => E::ts('Signing secret'),
    'description' => E::ts('Key used to sign the arguments added to each email. Generated at installation. Changing it makes the events of emails already sent invalid.'),
    // Hidden from the settings page.
    'settings_pages' => [],
  ],
];
