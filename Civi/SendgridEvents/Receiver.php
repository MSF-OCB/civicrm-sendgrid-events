<?php
namespace Civi\SendgridEvents;

use Civi;

/**
 * Receives a POST of the SendGrid Event Webhook.
 *
 * Checks that the request comes from SendGrid, keeps the events of this
 * application and stores them for the scheduled job. Nothing is done to
 * contacts here: the response must be quick, and SendGrid retries for up to
 * 24 hours when it does not get a 2xx answer.
 */
class Receiver {

  /**
   * Largest request accepted. SendGrid batches are far smaller.
   */
  public const MAX_BODY_BYTES = 8 * 1024 * 1024;

  /**
   * Event fields that are not needed and are personal data.
   */
  private const DROPPED_FIELDS = ['ip', 'useragent', 'url', 'url_offset'];

  /**
   * @param string $payload
   *   Raw request body.
   * @param array $headers
   *   Request headers (any case).
   * @param array $query
   *   Query string parameters.
   *
   * @return array
   *   [HTTP status code, response data]
   */
  public function receive(string $payload, array $headers, array $query): array {
    $headers = array_change_key_case($headers, CASE_LOWER);
    $publicKey = Settings::publicKey();
    $token = Settings::token();
    $secret = Settings::secret();

    // One answer for every authentication failure, so that nothing about the
    // configuration is revealed.
    $denied = [401, ['error' => 'Unauthorized.']];

    if (($publicKey === '' && $token === '') || $secret === '' || Settings::appId() === '') {
      Civi::log('sendgrid_events')->warning('SendGrid webhook called, but the extension is not configured.');
      return $denied;
    }
    $givenToken = $query['token'] ?? '';
    if ($token !== '' && (!is_string($givenToken) || !hash_equals($token, $givenToken))) {
      return $denied;
    }
    if ($publicKey !== '') {
      $signature = $headers[strtolower(WebhookVerifier::HEADER_SIGNATURE)] ?? NULL;
      $timestamp = $headers[strtolower(WebhookVerifier::HEADER_TIMESTAMP)] ?? NULL;
      if (!WebhookVerifier::verify($publicKey, $signature, $timestamp, $payload)) {
        return $denied;
      }
    }

    if (strlen($payload) > self::MAX_BODY_BYTES) {
      return [413, ['error' => 'Request too large.']];
    }
    $events = json_decode($payload, TRUE);
    if (!is_array($events) || !array_is_list($events)) {
      return [400, ['error' => 'Expected a JSON array of events.']];
    }

    $tagger = Settings::tagger();
    $maxAge = Settings::maxEventAgeSeconds();
    $counts = ['received' => count($events), 'stored' => 0, 'duplicate' => 0, 'other_application' => 0, 'not_stored' => 0, 'bad_signature' => 0, 'too_old' => 0, 'failed' => 0];

    foreach ($events as $event) {
      if (!is_array($event) || !$tagger->isOwnEvent($event)) {
        // Sent by another application of the SendGrid account, or not
        // tagged at all (e.g. emails sent by the CMS itself).
        $counts['other_application']++;
        continue;
      }
      if (!$tagger->verify($event)) {
        // Forged, or about another recipient of the email (Cc, Bcc): only
        // the address the arguments were signed for is followed.
        $counts['bad_signature']++;
        continue;
      }
      if (!Classifier::isStored($event)) {
        $counts['not_stored']++;
        continue;
      }
      // Events older than the retention period can no longer be recognised
      // as duplicates: refuse them, so that old requests cannot be replayed.
      $timestamp = isset($event['timestamp']) && is_numeric($event['timestamp']) ? (int) $event['timestamp'] : 0;
      if ($timestamp <= 0 || ($maxAge > 0 && $timestamp < time() - $maxAge)) {
        $counts['too_old']++;
        continue;
      }
      try {
        if ($this->store($event)) {
          $counts['stored']++;
        }
        else {
          $counts['duplicate']++;
        }
      }
      catch (\Throwable $e) {
        // Keep the other events of the batch.
        $counts['failed']++;
        Civi::log('sendgrid_events')->error('SendGrid webhook: could not store event {id}: {message}', [
          'id' => is_scalar($event['sg_event_id'] ?? NULL) ? $event['sg_event_id'] : '?',
          'message' => $e->getMessage(),
        ]);
      }
    }

    if ($counts['bad_signature']) {
      Civi::log('sendgrid_events')->notice('SendGrid webhook: {count} event(s) with this application ID had a signature that does not match (forged, or about a Cc/Bcc recipient) and were ignored.', ['count' => $counts['bad_signature']]);
    }
    if ($counts['failed']) {
      // SendGrid retries the whole batch; stored events are deduplicated.
      return [500, ['error' => 'Some events could not be stored.']];
    }
    return [200, $counts];
  }

  /**
   * Store one event. Returns FALSE if it was already stored.
   */
  protected function store(array $event): bool {
    $isCiviMail = ($event[Tagger::ARG_TYPE] ?? '') === Tagger::TYPE_CIVIMAIL;
    $eventId = is_scalar($event['sg_event_id'] ?? NULL) ? (string) $event['sg_event_id'] : '';
    if ($eventId === '') {
      // Should not happen; build a stable ID so retries are still deduplicated.
      $eventId = 'sha1:' . sha1(json_encode($event));
    }
    foreach (self::DROPPED_FIELDS as $field) {
      unset($event[$field]);
    }
    $text = fn($key, $length) => mb_substr(is_scalar($event[$key] ?? NULL) ? (string) $event[$key] : '', 0, $length);

    $eventId = mb_substr($eventId, 0, 128);
    if ($this->exists($eventId)) {
      return FALSE;
    }
    $sql = 'INSERT INTO civicrm_sendgrid_event
      (sg_event_id, sg_message_id, event, email, event_date, mail_type, job_id, event_queue_id, reason, bounce_classification, status, attempts, payload)
      VALUES (%1, %2, %3, %4, %5, %6, NULLIF(%7, 0), NULLIF(%8, 0), %9, %10, %11, 0, %12)';
    $params = [
      1 => [$eventId, 'String'],
      2 => [$text('sg_message_id', 255), 'String'],
      3 => [$text('event', 32), 'String'],
      4 => [Tagger::normalizeEmail($event['email'] ?? NULL), 'String'],
      5 => [date('YmdHis', (int) $event['timestamp']), 'Timestamp'],
      6 => [$isCiviMail ? Tagger::TYPE_CIVIMAIL : Tagger::TYPE_TRANSACTIONAL, 'String'],
      7 => [$isCiviMail ? (int) ($event[Tagger::ARG_JOB] ?? 0) : 0, 'Integer'],
      8 => [$isCiviMail ? (int) ($event[Tagger::ARG_QUEUE] ?? 0) : 0, 'Integer'],
      9 => [Classifier::reasonText($event), 'String'],
      10 => [$text('bounce_classification', 64), 'String'],
      11 => [Meta::STATUS_PENDING, 'String'],
      // Unicode escaped: pure ASCII, whatever the character set of the table.
      12 => [json_encode($event, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), 'String'],
    ];
    try {
      \CRM_Core_DAO::executeQuery($sql, $params);
    }
    catch (\Throwable $e) {
      // The same event posted twice at the same moment: the unique index
      // on sg_event_id refused the second one.
      if ($this->exists($eventId)) {
        return FALSE;
      }
      throw $e;
    }
    // The contact is filled in by the processor, once it has checked that
    // the contact still exists (a missing contact would break the foreign key).
    return TRUE;
  }

  private function exists(string $eventId): bool {
    return (bool) \CRM_Core_DAO::singleValueQuery('SELECT id FROM civicrm_sendgrid_event WHERE sg_event_id = %1', [1 => [$eventId, 'String']]);
  }

}
