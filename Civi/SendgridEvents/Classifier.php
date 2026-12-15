<?php

namespace Civi\SendgridEvents;

/**
 * Decides what a SendGrid event means for CiviCRM.
 *
 * The result names a CiviCRM bounce type (as in civicrm_mailing_bounce_type)
 * and says whether the failure is permanent. A NULL bounce type means
 * "unknown": the processor then falls back to CiviCRM's bounce patterns.
 *
 * Refusals caused by the sender (content filtering, reputation, volume, a
 * full SendGrid account...) are not recorded as bounces: they say nothing
 * about the address, and bounces put addresses on hold.
 *
 * This class has no CiviCRM dependency, so it can be unit tested on its own.
 *
 * @see https://www.twilio.com/docs/sendgrid/for-developers/tracking-events/event
 */
class Classifier {

  /**
   * Delivery failure: record a bounce.
   */
  public const ACTION_BOUNCE = 'bounce';

  /**
   * The address is on a SendGrid suppression list: put it on hold (opt out).
   *
   * SendGrid will not send to this address any more because it is on the
   * account's unsubscribe or spam report suppression list, shared by every
   * application of the account.
   */
  public const ACTION_SUPPRESSED = 'suppressed';

  public const ACTION_SPAM = 'spamreport';
  public const ACTION_UNSUBSCRIBE = 'unsubscribe';
  public const ACTION_GROUP_UNSUBSCRIBE = 'group_unsubscribe';
  public const ACTION_NONE = 'none';

  /**
   * Events worth storing.
   *
   * Delivery, open and click events are not: CiviCRM tracks opens and clicks
   * itself, and storing every delivery would only
   * fill the table. (A SendGrid "blocked" is a bounce with type=blocked.)
   */
  public const STORED_EVENTS = ['bounce', 'dropped', 'spamreport', 'unsubscribe', 'group_unsubscribe'];

  /**
   * Bounce types that mean the address will not work again.
   */
  public const HARD_TYPES = ['Invalid', 'Inactive', 'Dns'];

  public static function isStored(array $event): bool {
    return in_array($event['event'] ?? '', self::STORED_EVENTS, TRUE);
  }

  /**
   * @return array
   *   - action: one of the ACTION_* constants
   *   - bounce_type: CiviCRM bounce type name, or NULL if unknown
   *   - hard: TRUE when the address should be put on hold at once
   *   - reason: text to keep as bounce reason
   */
  public static function classify(array $event): array {
    $type = $event['event'] ?? '';
    $reason = self::reasonText($event);

    switch ($type) {
      case 'bounce':
        if (self::isSenderSide($event)) {
          return self::result(self::ACTION_NONE, NULL, FALSE, 'Refused because of the sender, not the address: ' . $reason);
        }
        $bounceType = self::bounceTypeOf($event);
        return self::result(self::ACTION_BOUNCE, $bounceType, in_array($bounceType, self::HARD_TYPES, TRUE), $reason);

      case 'dropped':
        return self::classifyDropped($event, $reason);

      case 'spamreport':
        return self::result(self::ACTION_SPAM, NULL, FALSE, 'Spam report');

      case 'unsubscribe':
        return self::result(self::ACTION_UNSUBSCRIBE, NULL, FALSE, 'Unsubscribed through SendGrid');

      case 'group_unsubscribe':
        $group = $event['asm_group_id'] ?? '?';
        return self::result(self::ACTION_GROUP_UNSUBSCRIBE, NULL, FALSE, 'Unsubscribed from SendGrid group ' . (is_scalar($group) ? $group : '?'));

      default:
        return self::result(self::ACTION_NONE, NULL, FALSE, $reason);
    }
  }

  private static function result(string $action, ?string $bounceType, bool $hard, string $reason): array {
    return ['action' => $action, 'bounce_type' => $bounceType, 'hard' => $hard, 'reason' => $reason];
  }

  /**
   * Blocks and refusals caused by the sender's reputation, volume or content.
   */
  public static function isSenderSide(array $event): bool {
    $classification = strtolower(trim((string) ($event['bounce_classification'] ?? '')));
    if (in_array($classification, ['content', 'reputation', 'frequency or volume too high'], TRUE)) {
      return TRUE;
    }
    // An unclassified block: a temporary or policy refusal, not a bad address.
    return ($event['type'] ?? '') === 'blocked' && self::bounceTypeOf($event) === NULL;
  }

  /**
   * What a SendGrid drop means for CiviCRM.
   *
   * SendGrid drops an email without trying to deliver it, mostly because the
   * address is on one of the account's suppression lists. These lists are
   * shared by every application of the account.
   */
  private static function classifyDropped(array $event, string $reason): array {
    $dropReason = strtolower(trim((string) ($event['reason'] ?? '')));
    switch ($dropReason) {
      case 'bounced address':
      case 'invalid':
      case 'invalid address':
        // Every later email to this address will be dropped too.
        return self::result(self::ACTION_BOUNCE, 'Invalid', TRUE, 'Dropped by SendGrid: ' . $reason);

      case 'unsubscribed address':
      case 'spam reporting address':
        return self::result(self::ACTION_SUPPRESSED, NULL, FALSE, 'Dropped by SendGrid: ' . $reason);

      default:
        // Expired (deferred too long), account quota, invalid SMTPAPI
        // header...: problems of the sender or temporary ones.
        return self::result(self::ACTION_NONE, NULL, FALSE, 'Dropped by SendGrid: ' . $reason);
    }
  }

  /**
   * Map a bounce to a CiviCRM bounce type.
   */
  public static function bounceTypeOf(array $event): ?string {
    $classification = strtolower(trim((string) ($event['bounce_classification'] ?? '')));
    $status = trim((string) ($event['status'] ?? ''));
    $text = strtolower((string) ($event['reason'] ?? ''));

    switch ($classification) {
      case 'invalid address':
        return 'Invalid';

      case 'mailbox unavailable':
        return preg_match('/^[45]\.2\.2/', $status) || str_contains($text, 'quota') || str_contains($text, 'full') ? 'Quota' : 'Inactive';

      case 'technical':
        return preg_match('/dns|domain not found|host not found|no mx|name or service not known/', $text) || str_starts_with($status, '5.1.2') || str_starts_with($status, '5.4.4') ? 'Dns' : 'Host';
    }

    // Unclassified, or an older event without classification: use the
    // enhanced status code (RFC 3463).
    if (preg_match('/^5\.1\.(0|1|10)\b/', $status)) {
      return 'Invalid';
    }
    if (preg_match('/^5\.1\.2\b|^5\.4\.4\b/', $status)) {
      return 'Dns';
    }
    if (preg_match('/^[45]\.2\.2\b/', $status)) {
      return 'Quota';
    }
    if (preg_match('/^5\.2\.1\b/', $status)) {
      return 'Inactive';
    }
    return NULL;
  }

  /**
   * One line of text describing the failure.
   */
  public static function reasonText(array $event): string {
    $parts = [];
    foreach (['status', 'reason', 'response'] as $key) {
      if (isset($event[$key]) && is_scalar($event[$key]) && trim((string) $event[$key]) !== '') {
        $parts[] = trim((string) $event[$key]);
      }
    }
    if (!empty($event['bounce_classification']) && is_scalar($event['bounce_classification'])) {
      $parts[] = '(' . $event['bounce_classification'] . ')';
    }
    $text = implode(' ', array_unique($parts));
    $text = $text === '' ? (string) (is_scalar($event['event'] ?? NULL) ? $event['event'] : '') : $text;
    return mb_substr($text, 0, 1000);
  }

}
