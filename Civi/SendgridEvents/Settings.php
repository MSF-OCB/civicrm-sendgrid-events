<?php

namespace Civi\SendgridEvents;

use Civi;
use CRM_SendgridEvents_ExtensionUtil as E;

/**
 * Access to the settings of the extension.
 */
class Settings {

  /**
   * The application ID.
   *
   * Set at enable time (from the host name of the site) when empty, so that
   * web requests and cron always agree on it.
   */
  public static function appId(): string {
    return trim((string) Civi::settings()->get('sendgrid_events_app_id'));
  }

  /**
   * Default application ID, from the host name of the site.
   */
  public static function defaultAppId(): string {
    $host = parse_url((string) (defined('CIVICRM_UF_BASEURL') ? CIVICRM_UF_BASEURL : ''), PHP_URL_HOST);
    $appId = $host ? ('civicrm@' . strtolower($host)) : '';
    return preg_replace('/[^A-Za-z0-9._@-]/', '', mb_substr($appId, 0, 64));
  }

  public static function secret(): string {
    return (string) Civi::settings()->get('sendgrid_events_signing_secret');
  }

  public static function token(): string {
    return trim((string) Civi::settings()->get('sendgrid_events_webhook_token'));
  }

  public static function publicKey(): string {
    return trim((string) Civi::settings()->get('sendgrid_events_webhook_public_key'));
  }

  public static function retentionDays(): int {
    return max(0, (int) Civi::settings()->get('sendgrid_events_retention_days'));
  }

  /**
   * Events older than this are refused by the webhook (0 = no limit).
   *
   * Processed events are deleted after the retention period; an older event
   * could then no longer be recognised as a duplicate.
   */
  public static function maxEventAgeSeconds(): int {
    return self::retentionDays() * 86400;
  }

  public static function tagger(): Tagger {
    $categories = explode(',', (string) Civi::settings()->get('sendgrid_events_categories'));
    return new Tagger(
      self::appId(),
      self::secret(),
      (string) (Civi::settings()->get('verpSeparator') ?: '.'),
      $categories,
      (bool) Civi::settings()->get('sendgrid_events_disable_tracking'),
      (bool) Civi::settings()->get('sendgrid_events_tag_transactional')
    );
  }

  /**
   * At installation: generate the webhook token.
   *
   * Only here, so that a token emptied on purpose (signature only) is not
   * brought back by disabling and enabling the extension.
   */
  public static function initToken(): void {
    if (self::token() === '') {
      Civi::settings()->set('sendgrid_events_webhook_token', bin2hex(random_bytes(20)));
    }
  }

  /**
   * Generate the signing secret and fix the application ID, when empty.
   *
   * Called at installation and enable.
   */
  public static function ensureSecrets(): void {
    if (self::secret() === '') {
      Civi::settings()->set('sendgrid_events_signing_secret', bin2hex(random_bytes(32)));
    }
    if (self::appId() === '' && self::defaultAppId() !== '') {
      Civi::settings()->set('sendgrid_events_app_id', self::defaultAppId());
    }
  }

  /**
   * Replace the signing secret and the token.
   *
   * For example on a test site copied from production. Events of emails sent
   * before are then refused.
   */
  public static function rotateSecrets(): void {
    Civi::settings()->set('sendgrid_events_signing_secret', bin2hex(random_bytes(32)));
    Civi::settings()->set('sendgrid_events_webhook_token', bin2hex(random_bytes(20)));
  }

  /**
   * The URL to give to SendGrid.
   */
  public static function webhookUrl(): string {
    $query = self::token() === '' ? NULL : 'token=' . urlencode(self::token());
    return \CRM_Utils_System::url('civicrm/sendgrid/webhook', $query, TRUE, NULL, FALSE, TRUE);
  }

  public static function validateAppId($value): bool {
    $value = trim((string) $value);
    if ($value !== '' && !preg_match('/^[A-Za-z0-9._@-]{1,64}$/', $value)) {
      throw new \CRM_Core_Exception(E::ts('The application ID may only contain letters, digits, dots, dashes, underscores and @, up to 64 characters.'));
    }
    return TRUE;
  }

  public static function validateToken($value): bool {
    $value = trim((string) $value);
    if ($value !== '' && !preg_match('/^[A-Za-z0-9_-]{32,128}$/', $value)) {
      throw new \CRM_Core_Exception(E::ts('The webhook token must have at least 32 letters, digits, dashes or underscores. Leave it empty to rely on the signature only.'));
    }
    return TRUE;
  }

  public static function validatePublicKey($value): bool {
    $value = trim((string) $value);
    if ($value !== '' && !WebhookVerifier::isValidKey($value)) {
      throw new \CRM_Core_Exception(E::ts('This is not a valid verification key. Copy the whole key shown by SendGrid.'));
    }
    return TRUE;
  }

}
