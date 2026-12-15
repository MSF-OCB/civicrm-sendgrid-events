<?php

namespace Civi\SendgridEvents;

use Civi\Api4\Contact;
use Civi\Api4\Email;

/**
 * Applies the stored SendGrid events to CiviCRM. Run by the scheduled job.
 *
 * CiviMail mailings: delivery failures are recorded as CiviMail bounces,
 * through the same function as CiviCRM's own bounce processing, so the
 * mailing reports and the hold thresholds of the bounce types apply as usual.
 *
 * Transactional emails: there is no mailing to report on, so a permanent
 * failure puts the address on hold directly; temporary failures are only
 * logged.
 */
class Processor {

  /**
   * Attempts per event, the first one included.
   */
  public const MAX_ATTEMPTS = 3;

  public const LOCK_NAME = 'worker.sendgrid_events.process';

  /**
   * @var array<string,int>|null
   */
  private ?array $bounceTypeIds = NULL;

  private ?Tagger $tagger = NULL;

  private function tagger(): Tagger {
    return $this->tagger ??= Settings::tagger();
  }

  /**
   * Process pending events (and retry failed ones).
   *
   * @return array|null
   *   Counts per resulting status; NULL if another run holds the lock.
   */
  public function processPending(int $limit = 1000): ?array {
    $lock = \Civi::lockManager()->acquire(self::LOCK_NAME);
    if (!$lock->isAcquired()) {
      return NULL;
    }
    try {
      $counts = [Meta::STATUS_PROCESSED => 0, Meta::STATUS_IGNORED => 0, Meta::STATUS_ERROR => 0];
      $dao = \CRM_Core_DAO::executeQuery('SELECT id FROM civicrm_sendgrid_event
        WHERE status = %1 OR (status = %2 AND attempts < %3)
        ORDER BY id LIMIT %4', [
          1 => [Meta::STATUS_PENDING, 'String'],
          2 => [Meta::STATUS_ERROR, 'String'],
          3 => [self::MAX_ATTEMPTS, 'Integer'],
          4 => [max(1, $limit), 'Integer'],
        ]);
      $ids = [];
      while ($dao->fetch()) {
        $ids[] = (int) $dao->id;
      }
      foreach ($ids as $id) {
        $status = $this->processOne($id);
        $counts[$status] = ($counts[$status] ?? 0) + 1;
      }
      return $counts;
    }
    finally {
      $lock->release();
    }
  }

  /**
   * Process one stored event.
   *
   * @return string
   *   The new status.
   */
  public function processOne(int $id): string {
    $row = \CRM_Core_DAO::executeQuery('SELECT id, mail_type, payload FROM civicrm_sendgrid_event WHERE id = %1', [1 => [$id, 'Integer']]);
    if (!$row->fetch()) {
      return Meta::STATUS_IGNORED;
    }
    $event = json_decode((string) $row->payload, TRUE);
    $event = is_array($event) ? $event : [];
    $contactId = NULL;
    $saved = FALSE;

    try {
      // Check again: the row may have been changed since it was received.
      if (!$this->tagger()->isOwnEvent($event) || !$this->tagger()->verify($event)) {
        [$status, $message] = [Meta::STATUS_IGNORED, 'Invalid signature: the event was not received from SendGrid as stored.'];
      }
      else {
        // One transaction for the changes and the new status of the event:
        // either both are saved or neither is. Otherwise a stop between the
        // two would leave an applied event pending, and the next run would
        // record the same bounce or unsubscribe again.
        $result = NULL;
        \CRM_Core_Transaction::create(TRUE)->run(function () use ($id, $event, &$result) {
          $classification = Classifier::classify($event);
          $result = ($event[Tagger::ARG_TYPE] ?? '') === Tagger::TYPE_CIVIMAIL
            ? $this->applyCiviMail($event, $classification)
            : $this->applyTransactional($event, $classification);
          $this->saveStatus($id, ...$result);
        });
        [$status, $message, $contactId] = $result;
        $saved = TRUE;
      }
    }
    catch (\Throwable $e) {
      // The transaction was rolled back: nothing of this event was applied.
      $status = Meta::STATUS_ERROR;
      $message = get_class($e) . ': ' . $e->getMessage();
      \Civi::log('sendgrid_events')->error('SendGrid event {id} could not be processed: {message}', ['id' => $id, 'message' => $e->getMessage(), 'exception' => $e]);
    }

    if (!$saved) {
      $this->saveStatus($id, $status, $message, $contactId);
    }
    return $status;
  }

  /**
   * Record the outcome of an event and count the attempt.
   */
  protected function saveStatus(int $id, string $status, string $message, int|string|null $contactId = NULL): void {
    \CRM_Core_DAO::executeQuery('UPDATE civicrm_sendgrid_event
      SET status = %1, action_taken = %2, attempts = attempts + 1, processed_date = NOW(),
          contact_id = COALESCE(NULLIF(%3, 0), contact_id)
      WHERE id = %4', [
        1 => [$status, 'String'],
        2 => [mb_substr($message, 0, 255), 'String'],
        3 => [(int) $contactId, 'Integer'],
        4 => [$id, 'Integer'],
      ]);
  }

  /**
   * @return array
   *   [status, message, contact ID]
   */
  protected function applyCiviMail(array $event, array $classification): array {
    $queueId = (int) ($event[Tagger::ARG_QUEUE] ?? 0);
    $jobId = (int) ($event[Tagger::ARG_JOB] ?? 0);
    $queue = \CRM_Core_DAO::executeQuery('SELECT q.id, q.job_id, q.hash, q.contact_id, q.email_id, e.email
      FROM civicrm_mailing_event_queue q
      LEFT JOIN civicrm_email e ON e.id = q.email_id
      WHERE q.id = %1', [1 => [$queueId, 'Integer']]);
    if (!$queue->fetch() || (int) $queue->job_id !== $jobId) {
      return [Meta::STATUS_IGNORED, 'Mailing recipient not found (queue ' . $queueId . '), maybe deleted.', NULL];
    }
    $contactId = (int) $queue->contact_id ?: NULL;
    if (Tagger::normalizeEmail($queue->email) !== Tagger::normalizeEmail($event['email'] ?? NULL)) {
      return [Meta::STATUS_IGNORED, 'The address of the recipient changed since the mailing; no change.', $contactId];
    }
    $hash = (string) $queue->hash;

    switch ($classification['action']) {
      case Classifier::ACTION_BOUNCE:
        $params = [
          'job_id' => $jobId,
          'event_queue_id' => $queueId,
          'hash' => $hash,
          'bounce_type_id' => $this->bounceTypeId($classification['bounce_type'], $classification['reason']),
          'bounce_reason' => $classification['reason'],
        ];
        if (!\CRM_Mailing_Event_BAO_MailingEventBounce::recordBounce($params)) {
          return [Meta::STATUS_IGNORED, 'CiviCRM refused the bounce (recipient not verified).', $contactId];
        }
        return [Meta::STATUS_PROCESSED, 'CiviMail bounce recorded (' . $this->bounceTypeName($params['bounce_type_id']) . ').', $contactId];

      case Classifier::ACTION_SUPPRESSED:
        $this->holdEmailIds([(int) $queue->email_id], 2);
        return [Meta::STATUS_PROCESSED, 'On a SendGrid suppression list: address on hold (opt out).', $contactId];

      case Classifier::ACTION_SPAM:
        if (!\Civi::settings()->get('sendgrid_events_spamreport_optout')) {
          return [Meta::STATUS_PROCESSED, 'Spam report: no change (opt-out disabled in settings).', $contactId];
        }
        \CRM_Mailing_Event_BAO_MailingEventUnsubscribe::unsub_from_domain(NULL, $queueId, $hash);
        $this->holdEmailIds([(int) $queue->email_id], 2);
        return [Meta::STATUS_PROCESSED, 'Spam report: unsubscribed from all mailings, address on hold (opt out).', $contactId];

      case Classifier::ACTION_UNSUBSCRIBE:
        \CRM_Mailing_Event_BAO_MailingEventUnsubscribe::unsub_from_domain(NULL, $queueId, $hash);
        return [Meta::STATUS_PROCESSED, 'Unsubscribed from all mailings (SendGrid unsubscribe link).', $contactId];

      case Classifier::ACTION_GROUP_UNSUBSCRIBE:
        \CRM_Mailing_Event_BAO_MailingEventUnsubscribe::unsub_from_mailing(NULL, $queueId, $hash);
        return [Meta::STATUS_PROCESSED, 'Unsubscribed from the groups of the mailing.', $contactId];

      default:
        return [Meta::STATUS_IGNORED, 'No action: ' . $classification['reason'], $contactId];
    }
  }

  /**
   * @return array
   *   [status, message, contact ID]
   */
  protected function applyTransactional(array $event, array $classification): array {
    $email = Tagger::normalizeEmail($event['email'] ?? NULL);
    if ($email === '') {
      return [Meta::STATUS_IGNORED, 'No email address in the event.', NULL];
    }
    $contactId = $this->contactIdOwningEmail($event[Tagger::ARG_CONTACT] ?? NULL, $email)
      ?? $this->contactIdByEmail($email);

    switch ($classification['action']) {
      case Classifier::ACTION_BOUNCE:
        $bounceType = $classification['bounce_type'] ?? $this->bounceTypeName($this->bounceTypeId(NULL, $classification['reason']));
        if (!in_array($bounceType, Classifier::HARD_TYPES, TRUE)) {
          return [Meta::STATUS_PROCESSED, 'Temporary failure (' . ($bounceType ?: 'unknown') . '), no change.', $contactId];
        }
        $count = $this->holdEmailAddress($email, 1);
        return [Meta::STATUS_PROCESSED, sprintf('Permanent failure (%s): %d email record(s) put on hold.', $bounceType, $count), $contactId];

      case Classifier::ACTION_SUPPRESSED:
        $count = $this->holdEmailAddress($email, 2);
        return [Meta::STATUS_PROCESSED, sprintf('On a SendGrid suppression list: %d email record(s) on hold (opt out).', $count), $contactId];

      case Classifier::ACTION_SPAM:
        if (!\Civi::settings()->get('sendgrid_events_spamreport_optout')) {
          return [Meta::STATUS_PROCESSED, 'Spam report: no change (opt-out disabled in settings).', $contactId];
        }
        $optedOut = $this->optOutByEmail($email);
        $count = $this->holdEmailAddress($email, 2);
        return [Meta::STATUS_PROCESSED, sprintf('Spam report: %d contact(s) opted out, %d email record(s) on hold.', $optedOut, $count), $contactId];

      case Classifier::ACTION_UNSUBSCRIBE:
        $optedOut = $this->optOutByEmail($email);
        return [Meta::STATUS_PROCESSED, sprintf('Unsubscribe: %d contact(s) opted out.', $optedOut), $contactId];

      case Classifier::ACTION_GROUP_UNSUBSCRIBE:
        return [Meta::STATUS_IGNORED, 'SendGrid group unsubscribe has no CiviCRM equivalent for a transactional email.', $contactId];

      default:
        return [Meta::STATUS_IGNORED, 'No action: ' . $classification['reason'], $contactId];
    }
  }

  /**
   * ID of a CiviCRM bounce type.
   *
   * From its name, or else from the bounce text matched against CiviCRM's
   * bounce patterns.
   */
  protected function bounceTypeId(?string $name, string $reason): ?int {
    $this->loadBounceTypes();
    if ($name !== NULL && isset($this->bounceTypeIds[strtolower($name)])) {
      return $this->bounceTypeIds[strtolower($name)];
    }
    $match = \CRM_Mailing_BAO_BouncePattern::match($reason);
    // NULL lets recordBounce() use its default type (Syntax).
    return empty($match['bounce_type_id']) ? NULL : (int) $match['bounce_type_id'];
  }

  protected function bounceTypeName(?int $id): ?string {
    if (!$id) {
      return 'Syntax';
    }
    $this->loadBounceTypes();
    $name = array_search($id, $this->bounceTypeIds, TRUE);
    return $name === FALSE ? NULL : ucfirst($name);
  }

  private function loadBounceTypes(): void {
    if ($this->bounceTypeIds === NULL) {
      $this->bounceTypeIds = [];
      $dao = \CRM_Core_DAO::executeQuery('SELECT id, name FROM civicrm_mailing_bounce_type');
      while ($dao->fetch()) {
        $this->bounceTypeIds[strtolower($dao->name)] = (int) $dao->id;
      }
    }
  }

  /**
   * Put on hold every email record with this address.
   *
   * @param string $email
   *   Normalised email address.
   * @param int $onHold
   *   Hold type: 1 = bounce, 2 = opt out.
   *
   * @return int
   *   Number of records changed.
   */
  protected function holdEmailAddress(string $email, int $onHold): int {
    $ids = Email::get(FALSE)
      ->addSelect('id')
      ->addWhere('email', '=', $email)
      ->addWhere('on_hold', '!=', $onHold)
      ->execute()
      ->column('id');
    return $this->holdEmailIds($ids, $onHold);
  }

  protected function holdEmailIds(array $ids, int $onHold): int {
    $ids = array_values(array_filter(array_map('intval', $ids)));
    foreach ($ids as $id) {
      Email::update(FALSE)
        ->addWhere('id', '=', $id)
        ->addValue('on_hold', $onHold)
        ->execute();
    }
    return count($ids);
  }

  /**
   * Opt out of bulk email every contact who has this address.
   */
  protected function optOutByEmail(string $email): int {
    $contactIds = Email::get(FALSE)
      ->addSelect('contact_id')
      ->addWhere('email', '=', $email)
      ->addWhere('contact_id.is_opt_out', '=', FALSE)
      ->addWhere('contact_id.is_deleted', '=', FALSE)
      ->execute()
      ->column('contact_id');
    $contactIds = array_values(array_unique(array_filter(array_map('intval', $contactIds))));
    if ($contactIds) {
      Contact::update(FALSE)
        ->addWhere('id', 'IN', $contactIds)
        ->addValue('is_opt_out', TRUE)
        ->execute();
    }
    return count($contactIds);
  }

  /**
   * The contact given in the email, if it still exists and has this address.
   */
  protected function contactIdOwningEmail($contactId, string $email): ?int {
    if (!is_numeric($contactId) || (int) $contactId <= 0) {
      return NULL;
    }
    $id = \CRM_Core_DAO::singleValueQuery('SELECT e.contact_id FROM civicrm_email e
      INNER JOIN civicrm_contact c ON c.id = e.contact_id
      WHERE e.contact_id = %1 AND e.email = %2 LIMIT 1', [
        1 => [(int) $contactId, 'Integer'],
        2 => [$email, 'String'],
      ]);
    return $id ? (int) $id : NULL;
  }

  protected function contactIdByEmail(string $email): ?int {
    $id = \CRM_Core_DAO::singleValueQuery('SELECT e.contact_id FROM civicrm_email e
      INNER JOIN civicrm_contact c ON c.id = e.contact_id AND c.is_deleted = 0
      WHERE e.email = %1 ORDER BY e.is_primary DESC, e.id LIMIT 1', [1 => [$email, 'String']]);
    return $id ? (int) $id : NULL;
  }

  /**
   * Delete events older than the retention period, whatever their status.
   */
  public function purge(int $days): int {
    if ($days <= 0) {
      return 0;
    }
    $dao = \CRM_Core_DAO::executeQuery('DELETE FROM civicrm_sendgrid_event
      WHERE received_date < DATE_SUB(NOW(), INTERVAL %1 DAY)', [
        1 => [$days, 'Integer'],
      ]);
    return $dao->affectedRows();
  }

}
