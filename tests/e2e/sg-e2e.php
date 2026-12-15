<?php

/**
 * @file
 * End-to-end test of the SendGrid Events extension on a test site.
 *
 * Run inside CiviCRM with cv, as the web server user:
 *   cv scr tests/e2e/sg-e2e.php.
 *
 * Environment:
 *   SG_WEBHOOK_BASE  Base URL the webhook is reached at from where the script
 *                    runs (default http://localhost).
 *   SG_HOST          Host header to send (default: host of CIVICRM_UF_BASEURL).
 *
 * What it does:
 *  - creates two test contacts (@example.invalid) and a CiviMail queue row
 *    on the latest mailing job;
 *  - if, and only if, outbound mail is redirected to the database
 *    (outBound_option = 5), sends a transactional email and checks its
 *    X-SMTPAPI header in civicrm_mailing_spool;
 *  - installs a throw-away ECDSA key as the webhook verification key;
 *  - posts signed webhook requests (bad signature, foreign events, own events,
 *    a duplicate);
 *  - runs Job.process_sendgrid_events and checks bounces, holds and opt-outs;
 *  - deletes everything it created and restores the settings.
 *
 * Never run it on a production site: it changes settings for a moment and
 * records a bounce on the latest mailing (removed at the end). It refuses to
 * run unless outbound mail is redirected to the database, or SG_E2E_ALLOW=1.
 * If it is killed half-way, check the webhook verification key setting.
 */

use Civi\SendgridEvents\Processor;
use Civi\Api4\MailingEventQueue;
use Civi\Api4\Email;
use Civi\Api4\Contact;
use Civi\SendgridEvents\Settings;
use Civi\SendgridEvents\Tagger;

$failures = 0;
$check = function (bool $ok, string $label) use (&$failures) {
  echo ($ok ? '  PASS ' : '  FAIL ') . $label . "\n";
  if (!$ok) {
    $failures++;
  }
};

$base = rtrim(getenv('SG_WEBHOOK_BASE') ?: 'http://localhost', '/');
$host = getenv('SG_HOST') ?: parse_url(CIVICRM_UF_BASEURL, PHP_URL_HOST);
$stamp = date('YmdHis');
$created = ['contacts' => [], 'queue' => [], 'spool' => []];
$oldKey = Civi::settings()->get('sendgrid_events_webhook_public_key');

$mailingBackend = Civi::settings()->get('mailing_backend');
$redirectedToDb = (int) ($mailingBackend['outBound_option'] ?? -1) === CRM_Mailing_Config::OUTBOUND_OPTION_REDIRECT_TO_DB;
if (!$redirectedToDb && getenv('SG_E2E_ALLOW') !== '1') {
  echo "Refusing to run: outbound mail is not redirected to the database. Is this a production site? Set SG_E2E_ALLOW=1 to force.\n";
  exit(2);
}

$post = function (string $payload, array $headers, string $token) use ($base, $host): array {
  $url = $base . '/civicrm/sendgrid/webhook?token=' . urlencode($token);
  $lines = ['Content-Type: application/json', 'Host: ' . $host];
  foreach ($headers as $k => $v) {
    $lines[] = "$k: $v";
  }
  $ctx = stream_context_create([
    'http' => [
      'method' => 'POST',
      'header' => implode("\r\n", $lines),
      'content' => $payload,
      'ignore_errors' => TRUE,
      'timeout' => 30,
    ],
  ]);
  $body = @file_get_contents($url, FALSE, $ctx);
  $code = 0;
  foreach ($http_response_header ?? [] as $h) {
    if (preg_match('#^HTTP/\S+ (\d+)#', $h, $m)) {
      $code = (int) $m[1];
    }
  }
  return [$code, json_decode((string) $body, TRUE), $body];
};

try {
  echo "== Configuration\n";
  $check(Settings::secret() !== '', 'signing secret generated');
  $check(Settings::token() !== '', 'webhook token generated');
  echo '  app id: ' . Settings::appId() . "\n";
  echo '  webhook URL: ' . preg_replace('/token=[^&]+/', 'token=***', Settings::webhookUrl()) . "\n";
  $tableOk = (bool) CRM_Core_DAO::singleValueQuery("SHOW TABLES LIKE 'civicrm_sendgrid_event'");
  $check($tableOk, 'table civicrm_sendgrid_event exists');
  $jobOk = (bool) CRM_Core_DAO::singleValueQuery("SELECT id FROM civicrm_job WHERE api_action = 'process_sendgrid_events'");
  $check($jobOk, 'scheduled job exists');

  echo "== Test data\n";
  $mk = function (string $local) use ($stamp, &$created) {
    $email = "sg-e2e-$local-$stamp@example.invalid";
    $c = Contact::create(FALSE)
      ->addValue('contact_type', 'Individual')
      ->addValue('first_name', 'SendGrid E2E')
      ->addValue('last_name', $local)
      ->addChain('email', Email::create(FALSE)->addValue('contact_id', '$id')->addValue('email', $email)->addValue('is_primary', TRUE))
      ->execute()->first();
    $created['contacts'][] = (int) $c['id'];
    return [(int) $c['id'], $email, (int) $c['email'][0]['id']];
  };
  [$cidMail, $emailMail, $emailIdMail] = $mk('civimail');
  [$cidTx, $emailTx] = $mk('transactional');
  [$cidSpam, $emailSpam] = $mk('spam');

  $job = CRM_Core_DAO::executeQuery('SELECT id, mailing_id FROM civicrm_mailing_job ORDER BY id DESC LIMIT 1');
  $haveJob = $job->fetch();
  $queueId = NULL;
  $hash = NULL;
  if ($haveJob) {
    $hash = substr(sha1(random_bytes(16)), 0, 16);
    $q = MailingEventQueue::create(FALSE)
      ->addValue('job_id', $job->id)
      ->addValue('mailing_id', $job->mailing_id)
      ->addValue('email_id', $emailIdMail)
      ->addValue('contact_id', $cidMail)
      ->addValue('hash', $hash)
      ->execute()->first();
    $queueId = (int) $q['id'];
    $created['queue'][] = $queueId;
    echo "  queue row $queueId on job {$job->id}\n";
  }
  else {
    echo "  no mailing job in this database: CiviMail part skipped\n";
  }

  echo "== Tagging\n";
  $tagger = Settings::tagger();
  $params = ['toEmail' => $emailMail, 'X-CiviMail-Bounce' => "b.12.345.0123456789abcdef@example.org"];
  $tagger->tag($params, 'flexmailer');
  $check(!empty($params['X-SMTPAPI']) && $tagger->verify(['email' => $emailMail] + json_decode($params['X-SMTPAPI'], TRUE)['unique_args']), 'flexmailer params get a signed X-SMTPAPI');

  if ($redirectedToDb) {
    $maxSpool = (int) CRM_Core_DAO::singleValueQuery('SELECT MAX(id) FROM civicrm_mailing_spool');
    $sendParams = [
      'from' => 'SendGrid E2E <noreply@example.invalid>',
      'toName' => 'SendGrid E2E',
      'toEmail' => $emailTx,
      'subject' => 'SendGrid Events E2E',
      'text' => 'Test',
      'contactId' => $cidTx,
    ];
    CRM_Utils_Mail::send($sendParams);
    $spool = CRM_Core_DAO::executeQuery('SELECT id, headers FROM civicrm_mailing_spool WHERE id > %1 ORDER BY id DESC LIMIT 1', [1 => [$maxSpool, 'Integer']]);
    if ($spool->fetch()) {
      $created['spool'][] = (int) $spool->id;
      $ok = preg_match('/^X-SMTPAPI:\s*(.+?)\r?\n(?![ \t])/msi', $spool->headers . "\n", $m);
      $args = $ok ? (json_decode(preg_replace('/\r?\n[ \t]+/', ' ', $m[1]), TRUE)['unique_args'] ?? []) : [];
      $check($ok && $tagger->verify(['email' => $emailTx] + $args) && ($args['civi_contact'] ?? '') === (string) $cidTx, 'transactional email spooled with signed X-SMTPAPI (contact ' . ($args['civi_contact'] ?? '?') . ')');
    }
    else {
      $check(FALSE, 'transactional email spooled');
    }
  }
  else {
    echo "  outbound mail is not redirected to the database: no email sent\n";
  }

  echo "== Webhook\n";
  $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
  $publicPem = openssl_pkey_get_details($key)['key'];
  Civi::settings()->set('sendgrid_events_webhook_public_key', trim(preg_replace('/-----[^-]+-----|\s+/', '', $publicPem)));
  $sign = function (string $payload) use ($key): array {
    $ts = (string) time();
    openssl_sign($ts . $payload, $sig, $key, OPENSSL_ALGO_SHA256);
    return ['X-Twilio-Email-Event-Webhook-Signature' => base64_encode($sig), 'X-Twilio-Email-Event-Webhook-Timestamp' => $ts];
  };
  $token = Settings::token();

  $events = [];
  $now = time();
  if ($queueId) {
    $events[] = ['email' => $emailMail, 'event' => 'bounce', 'type' => 'bounce', 'status' => '5.1.1', 'reason' => '550 5.1.1 User unknown', 'bounce_classification' => 'Invalid Address', 'timestamp' => $now, 'sg_event_id' => "e2e-$stamp-1", 'sg_message_id' => 'e2e']
      + $tagger->buildArgs(Tagger::TYPE_CIVIMAIL, $emailMail, (int) $job->id, $queueId, NULL);
  }
  $txArgs = $tagger->buildArgs(Tagger::TYPE_TRANSACTIONAL, $emailTx, NULL, NULL, $cidTx);
  $events[] = ['email' => $emailTx, 'event' => 'dropped', 'reason' => 'Bounced Address', 'timestamp' => $now, 'sg_event_id' => "e2e-$stamp-2"] + $txArgs;
  $events[] = ['email' => $emailSpam, 'event' => 'spamreport', 'timestamp' => $now, 'sg_event_id' => "e2e-$stamp-3"]
    + $tagger->buildArgs(Tagger::TYPE_TRANSACTIONAL, $emailSpam, NULL, NULL, NULL);
  $events[] = ['email' => $emailTx, 'event' => 'delivered', 'timestamp' => $now, 'sg_event_id' => "e2e-$stamp-4"] + $txArgs;
  // Valid arguments of one email, in an event about another address (a Cc
  // recipient, or another application reusing them): refused.
  $events[] = ['email' => $emailSpam, 'event' => 'unsubscribe', 'timestamp' => $now, 'sg_event_id' => "e2e-$stamp-8"] + $txArgs;
  // Older than the retention period: refused (replay protection).
  $events[] = ['email' => $emailTx, 'event' => 'bounce', 'status' => '5.1.1', 'timestamp' => $now - 400 * 86400, 'sg_event_id' => "e2e-$stamp-9"] + $txArgs;
  // Another application on the same account.
  $events[] = ['email' => $emailTx, 'event' => 'bounce', 'timestamp' => $now, 'sg_event_id' => "e2e-$stamp-5", 'civi_app' => 'other-app', 'civi_sig' => 'x'];
  $events[] = ['email' => $emailTx, 'event' => 'bounce', 'timestamp' => $now, 'sg_event_id' => "e2e-$stamp-6"];
  // Our app ID, forged signature.
  $events[] = ['email' => $emailTx, 'event' => 'bounce', 'timestamp' => $now, 'sg_event_id' => "e2e-$stamp-7", 'civi_app' => Settings::appId(), 'civi_type' => 'transactional', 'civi_sig' => str_repeat('0', 32)];
  $payload = json_encode($events);

  [$code] = $post($payload, [], $token);
  $check($code === 401, "unsigned request refused (HTTP $code)");
  [$code] = $post($payload, $sign($payload), 'wrong-token');
  $check($code === 401, "wrong token refused (HTTP $code)");
  $tamperedHeaders = $sign($payload);
  [$code] = $post($payload . ' ', $tamperedHeaders, $token);
  $check($code === 401, "body changed after signing refused (HTTP $code)");

  [$code, $res, $raw] = $post($payload, $sign($payload), $token);
  $expectedStored = $queueId ? 3 : 2;
  $check($code === 200, "signed request accepted (HTTP $code) $raw");
  $check(($res['stored'] ?? NULL) === $expectedStored, "stored $expectedStored own events");
  $check(($res['other_application'] ?? NULL) === 2, 'ignored 2 events of other applications');
  $check(($res['bad_signature'] ?? NULL) === 2, 'ignored 1 forged event and 1 event about another address');
  $check(($res['too_old'] ?? NULL) === (Settings::retentionDays() > 0 && Settings::retentionDays() < 400 ? 1 : 0), 'refused the event older than the retention period');
  $check(($res['not_stored'] ?? NULL) === 1, 'delivered event not stored');

  [$code, $res] = $post($payload, $sign($payload), $token);
  $check($code === 200 && ($res['duplicate'] ?? NULL) === $expectedStored && ($res['stored'] ?? NULL) === 0, 'second delivery deduplicated');

  echo "== Processing\n";
  $actions = civicrm_api3('Job', 'getactions', [])['values'];
  $check(in_array('process_sendgrid_events', $actions, TRUE), 'API Job.process_sendgrid_events exists');
  // Process only the events of this test, not the real pending ones.
  $processor = new Processor();
  $ids = CRM_Core_DAO::executeQuery("SELECT id FROM civicrm_sendgrid_event WHERE sg_event_id LIKE %1 ORDER BY id", [1 => ["e2e-$stamp-%", 'String']])->fetchAll();
  // A stop just before the status of an event is saved: its changes must be
  // rolled back with it, and the next run must apply them only once.
  if ($ids && $queueId) {
    $failing = new class() extends Processor {

      public bool $fail = TRUE;

      protected function saveStatus(int $id, string $status, string $message, int|string|null $contactId = NULL): void {
        if ($this->fail) {
          $this->fail = FALSE;
          throw new \RuntimeException('Simulated stop before the status is saved.');
        }
        parent::saveStatus($id, $status, $message, $contactId);
      }

    };
    $bounces = fn() => (int) CRM_Core_DAO::singleValueQuery('SELECT COUNT(*) FROM civicrm_mailing_event_bounce WHERE event_queue_id = %1', [1 => [$queueId, 'Integer']]);
    $check($failing->processOne((int) $ids[0]['id']) === 'error' && $bounces() === 0, 'stop before the status is saved: the bounce is rolled back too');
  }
  foreach ($ids as $row) {
    $processor->processOne((int) $row['id']);
  }
  // A row changed after reception (here: another address) is not applied.
  if ($ids && $queueId) {
    $firstId = (int) $ids[0]['id'];
    CRM_Core_DAO::executeQuery("UPDATE civicrm_sendgrid_event SET status = 'pending', payload = REPLACE(payload, %1, %2) WHERE id = %3", [
      1 => [$emailMail, 'String'],
      2 => ["victim-$stamp@example.invalid", 'String'],
      3 => [$firstId, 'Integer'],
    ]);
    $check($processor->processOne($firstId) === 'ignored', 'an event changed in the database is not applied');
    CRM_Core_DAO::executeQuery("UPDATE civicrm_sendgrid_event SET status = 'processed' WHERE id = %1", [1 => [$firstId, 'Integer']]);
  }
  $rows = CRM_Core_DAO::executeQuery("SELECT sg_event_id, status, action_taken, contact_id FROM civicrm_sendgrid_event WHERE sg_event_id LIKE %1 ORDER BY id", [1 => ["e2e-$stamp-%", 'String']]);
  while ($rows->fetch()) {
    echo "  {$rows->sg_event_id}: {$rows->status} (contact {$rows->contact_id}) {$rows->action_taken}\n";
    $check($rows->status === 'processed', "{$rows->sg_event_id} processed");
  }

  if ($queueId) {
    $bounce = CRM_Core_DAO::executeQuery('SELECT b.bounce_reason, t.name FROM civicrm_mailing_event_bounce b JOIN civicrm_mailing_bounce_type t ON t.id = b.bounce_type_id WHERE b.event_queue_id = %1', [1 => [$queueId, 'Integer']]);
    $check($bounce->fetch() && $bounce->name === 'Invalid', 'CiviMail bounce recorded with type Invalid');
    $check($bounce->N === 1, 'CiviMail bounce recorded once, after the retry');
    $hold = (int) CRM_Core_DAO::singleValueQuery('SELECT on_hold FROM civicrm_email WHERE id = %1', [1 => [$emailIdMail, 'Integer']]);
    $check($hold === 1, 'CiviMail address on hold (Invalid threshold is 1)');
  }
  $hold = (int) CRM_Core_DAO::singleValueQuery('SELECT on_hold FROM civicrm_email WHERE email = %1', [1 => [$emailTx, 'String']]);
  $check($hold === 1, 'transactional address on hold after drop');
  $hold = (int) CRM_Core_DAO::singleValueQuery('SELECT on_hold FROM civicrm_email WHERE email = %1', [1 => [$emailSpam, 'String']]);
  $optout = (int) CRM_Core_DAO::singleValueQuery('SELECT is_opt_out FROM civicrm_contact WHERE id = %1', [1 => [$cidSpam, 'Integer']]);
  $check($hold === 2 && $optout === 1, 'spam report: contact opted out, address on hold (opt out)');
}
catch (\Throwable $e) {
  $failures++;
  echo '  ERROR ' . get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n";
}
finally {
  echo "== Cleanup\n";
  Civi::settings()->set('sendgrid_events_webhook_public_key', $oldKey);
  CRM_Core_DAO::executeQuery('DELETE FROM civicrm_sendgrid_event WHERE sg_event_id LIKE %1', [1 => ["e2e-$stamp-%", 'String']]);
  foreach ($created['queue'] as $id) {
    foreach (['civicrm_mailing_event_bounce', 'civicrm_mailing_event_unsubscribe'] as $table) {
      CRM_Core_DAO::executeQuery("DELETE FROM $table WHERE event_queue_id = %1", [1 => [$id, 'Integer']]);
    }
    CRM_Core_DAO::executeQuery('DELETE FROM civicrm_mailing_event_queue WHERE id = %1', [1 => [$id, 'Integer']]);
  }
  foreach ($created['spool'] as $id) {
    CRM_Core_DAO::executeQuery('DELETE FROM civicrm_mailing_spool WHERE id = %1', [1 => [$id, 'Integer']]);
  }
  foreach ($created['contacts'] as $id) {
    Contact::delete(FALSE)->addWhere('id', '=', $id)->setUseTrash(FALSE)->execute();
  }
  echo '  removed ' . count($created['contacts']) . ' contacts, ' . count($created['queue']) . ' queue rows, ' . count($created['spool']) . " spooled emails\n";
  echo $failures ? "RESULT: $failures FAILURE(S)\n" : "RESULT: ALL PASSED\n";
}
exit($failures ? 1 : 0);
