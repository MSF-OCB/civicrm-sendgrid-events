<?php

namespace Civi\SendgridEvents;

/**
 * Tags outgoing emails with a signed X-SMTPAPI header.
 *
 * SendGrid copies the `unique_args` of the X-SMTPAPI header into every event
 * it posts to the Event Webhook. These arguments tell the webhook which
 * application sent the email (so the events of other applications sharing the
 * SendGrid account can be ignored) and which CiviMail recipient it was for.
 *
 * The HMAC signature covers the arguments and the recipient address. The
 * arguments are not secret (other applications of the account may see them),
 * but they cannot be changed, nor reused for another address: an event is only
 * accepted for the address the email was sent to.
 *
 * This class has no CiviCRM dependency, so it can be unit tested on its own.
 */
class Tagger {

  public const TYPE_CIVIMAIL = 'civimail';
  public const TYPE_TRANSACTIONAL = 'transactional';

  public const ARG_APP = 'civi_app';
  public const ARG_TYPE = 'civi_type';
  public const ARG_JOB = 'civi_job';
  public const ARG_QUEUE = 'civi_queue';
  public const ARG_CONTACT = 'civi_contact';
  public const ARG_SIG = 'civi_sig';

  /**
   * Maximum length of the X-SMTPAPI header value.
   *
   * SMTP lines are limited to 998 characters and PEAR Mail_mime hard-wraps
   * longer headers, which would break the JSON. Stay well under.
   */
  public const MAX_HEADER_LENGTH = 900;

  /**
   * SendGrid accepts at most 10 categories per email.
   */
  public const MAX_CATEGORIES = 10;

  private string $appId;

  private string $secret;

  private string $verpSeparator;

  private array $categories;

  private bool $disableTracking;

  private bool $tagTransactional;

  /**
   * Why the last call to tag() did not tag, for logging.
   */
  public ?string $lastSkipReason = NULL;

  public function __construct(string $appId, string $secret, string $verpSeparator = '.', array $categories = [], bool $disableTracking = FALSE, bool $tagTransactional = TRUE) {
    $this->appId = $appId;
    $this->secret = $secret;
    $this->verpSeparator = $verpSeparator === '' ? '.' : $verpSeparator;
    $categories = array_values(array_unique(array_filter(array_map('trim', $categories), fn(string $c): bool => $c !== '')));
    $this->categories = array_slice($categories, 0, self::MAX_CATEGORIES);
    $this->disableTracking = $disableTracking;
    $this->tagTransactional = $tagTransactional;
  }

  /**
   * Add the X-SMTPAPI header to the mail params of hook_civicrm_alterMailParams.
   *
   * @param array $params
   *   Mail params, changed in place.
   * @param string|null $context
   *   Context given to hook_civicrm_alterMailParams.
   *
   * @return bool
   *   TRUE if the email was tagged.
   */
  public function tag(array &$params, ?string $context): bool {
    $this->lastSkipReason = NULL;
    if ($this->appId === '' || $this->secret === '') {
      return FALSE;
    }
    $email = self::normalizeEmail($params['toEmail'] ?? NULL);

    switch ($context) {
      case 'flexmailer':
      case 'civimail':
        // FlexMailer always sets X-CiviMail-Bounce to the VERP address, even
        // when Return-Path is a fixed default return path.
        $verp = NULL;
        foreach (['X-CiviMail-Bounce', 'Return-Path'] as $key) {
          if (!empty($params[$key]) && is_string($params[$key])) {
            $verp = self::parseVerp($params[$key], $this->verpSeparator);
            if ($verp) {
              break;
            }
          }
        }
        if (!$verp || $email === '') {
          // SMS, previews and anything else that is not an email to one recipient.
          return FALSE;
        }
        $args = $this->buildArgs(self::TYPE_CIVIMAIL, $email, $verp['job_id'], $verp['event_queue_id'], NULL);
        $header = $this->buildHeader($params['X-SMTPAPI'] ?? NULL, $args);
        if ($header === NULL) {
          return FALSE;
        }
        $params['X-SMTPAPI'] = $header;
        return TRUE;

      case 'singleEmail':
      case 'testEmail':
        if (!$this->tagTransactional || !empty($params['abortMailSend']) || $email === '') {
          return FALSE;
        }
        $contactId = $params['contactId'] ?? $params['contact_id'] ?? NULL;
        $contactId = is_numeric($contactId) ? (int) $contactId : NULL;
        $args = $this->buildArgs(self::TYPE_TRANSACTIONAL, $email, NULL, NULL, $contactId);
        if (!isset($params['headers']) || !is_array($params['headers'])) {
          $params['headers'] = [];
        }
        $header = $this->buildHeader($params['headers']['X-SMTPAPI'] ?? NULL, $args);
        if ($header === NULL) {
          return FALSE;
        }
        $params['headers']['X-SMTPAPI'] = $header;
        return TRUE;

      default:
        // 'messageTemplate' is followed by 'singleEmail' for the same email.
        return FALSE;
    }
  }

  /**
   * Parse a CiviMail VERP address, e.g. "civimail+b.12.345.0123456789abcdef@example.org".
   *
   * @return array|null
   *   Keys job_id, event_queue_id, hash; NULL if the address is not a bounce VERP.
   */
  public static function parseVerp(string $address, string $separator = '.'): ?array {
    $sep = preg_quote($separator === '' ? '.' : $separator, '/');
    if (preg_match('/b' . $sep . '(\d+)' . $sep . '(\d+)' . $sep . '([0-9a-z]+)@[^@\s>]+/i', $address, $m)) {
      return [
        'job_id' => (int) $m[1],
        'event_queue_id' => (int) $m[2],
        'hash' => $m[3],
      ];
    }
    return NULL;
  }

  /**
   * Lowercase, trimmed address, or '' when it is not a plain address.
   */
  public static function normalizeEmail($email): string {
    if (!is_string($email)) {
      return '';
    }
    $email = strtolower(trim($email));
    return (str_contains($email, '@') && !preg_match('/[\s<>,;]/', $email)) ? $email : '';
  }

  /**
   * Build the signed unique_args for one email.
   *
   * The CiviMail queue hash is not sent: the signature already proves the
   * queue ID, and the hash would let anyone who sees the event build the
   * recipient's unsubscribe links.
   */
  public function buildArgs(string $type, string $email, ?int $jobId, ?int $queueId, ?int $contactId): array {
    $args = [
      self::ARG_APP => $this->appId,
      self::ARG_TYPE => $type,
    ];
    if ($jobId) {
      $args[self::ARG_JOB] = (string) $jobId;
    }
    if ($queueId) {
      $args[self::ARG_QUEUE] = (string) $queueId;
    }
    if ($contactId) {
      $args[self::ARG_CONTACT] = (string) $contactId;
    }
    $args[self::ARG_SIG] = self::sign($args, self::normalizeEmail($email), $this->secret);
    return $args;
  }

  /**
   * Compute the signature of the unique_args and the recipient address.
   */
  public static function sign(array $args, string $email, string $secret): string {
    $parts = ['v1'];
    foreach ([self::ARG_APP, self::ARG_TYPE, self::ARG_JOB, self::ARG_QUEUE, self::ARG_CONTACT] as $key) {
      $value = $args[$key] ?? '';
      $parts[] = is_scalar($value) ? (string) $value : '';
    }
    $parts[] = $email;
    return substr(hash_hmac('sha256', implode('|', $parts), $secret), 0, 32);
  }

  /**
   * Does this SendGrid event belong to this application?
   */
  public function isOwnEvent(array $event): bool {
    return isset($event[self::ARG_APP]) && is_string($event[self::ARG_APP]) && hash_equals($this->appId, $event[self::ARG_APP]);
  }

  /**
   * Is the signature of the event valid, for the address of the event?
   */
  public function verify(array $event): bool {
    if ($this->secret === '' || empty($event[self::ARG_SIG]) || !is_string($event[self::ARG_SIG])) {
      return FALSE;
    }
    $email = self::normalizeEmail($event['email'] ?? NULL);
    if ($email === '') {
      return FALSE;
    }
    return hash_equals(self::sign($event, $email, $this->secret), $event[self::ARG_SIG]);
  }

  /**
   * Build the X-SMTPAPI header value.
   *
   * Merges any value already set by another extension.
   *
   * @return string|null
   *   NULL when the header would be too long to be sent safely.
   */
  public function buildHeader($existing, array $args): ?string {
    $header = [];
    if (is_string($existing) && $existing !== '') {
      $decoded = json_decode(preg_replace('/\r?\n[ \t]+/', ' ', $existing), TRUE);
      if (is_array($decoded)) {
        $header = $decoded;
      }
    }

    $header['unique_args'] = array_merge(is_array($header['unique_args'] ?? NULL) ? $header['unique_args'] : [], $args);

    if ($this->disableTracking) {
      $header['filters']['clicktrack']['settings']['enable'] = 0;
      $header['filters']['opentrack']['settings']['enable'] = 0;
    }

    if ($this->categories) {
      $existingCategories = isset($header['category']) ? array_filter((array) $header['category'], 'is_string') : [];
      $header['category'] = array_slice(array_values(array_unique(array_merge($existingCategories, $this->categories))), 0, self::MAX_CATEGORIES);
    }

    // Unicode is escaped, so the header is pure ASCII.
    $json = json_encode($header, JSON_UNESCAPED_SLASHES);
    if ($json !== FALSE && strlen($json) > self::MAX_HEADER_LENGTH && isset($header['category'])) {
      // Categories are nice to have; the unique_args are not.
      unset($header['category']);
      $json = json_encode($header, JSON_UNESCAPED_SLASHES);
    }
    if ($json === FALSE || strlen($json) > self::MAX_HEADER_LENGTH) {
      $this->lastSkipReason = 'X-SMTPAPI header would be longer than ' . self::MAX_HEADER_LENGTH . ' characters';
      return NULL;
    }
    return $json;
  }

}
