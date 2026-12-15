<?php

namespace Civi\SendgridEvents;

use PHPUnit\Framework\TestCase;

class TaggerTest extends TestCase {

  private function tagger(array $categories = [], bool $disableTracking = FALSE, bool $transactional = TRUE): Tagger {
    return new Tagger('crm.example.org', 'secret-1', '.', $categories, $disableTracking, $transactional);
  }

  private function civimailParams(): array {
    return [
      'toName' => 'Ann',
      'toEmail' => 'Ann@Example.net',
      'Return-Path' => 'bounces@example.org',
      'X-CiviMail-Bounce' => 'civimail+b.12.345.0123456789abcdef@example.org',
      'job_id' => 12,
    ];
  }

  private static function argsOf(string $header): array {
    return json_decode($header, TRUE)['unique_args'];
  }

  public function testParseVerp(): void {
    $this->assertSame(
      ['job_id' => 12, 'event_queue_id' => 345, 'hash' => '0123456789abcdef'],
      Tagger::parseVerp('civimail+b.12.345.0123456789abcdef@example.org')
    );
    $this->assertSame(
      ['job_id' => 1, 'event_queue_id' => 2, 'hash' => 'abc'],
      Tagger::parseVerp('<b-1-2-abc@example.org>', '-')
    );
    $this->assertNull(Tagger::parseVerp('bounces@example.org'));
    $this->assertNull(Tagger::parseVerp('civimail+u.12.345.0123456789abcdef@example.org'));
  }

  public function testTagsCiviMailWithSignedArgs(): void {
    $params = $this->civimailParams();
    $this->assertTrue($this->tagger()->tag($params, 'flexmailer'));

    $args = self::argsOf($params['X-SMTPAPI']);
    $this->assertSame('crm.example.org', $args['civi_app']);
    $this->assertSame('civimail', $args['civi_type']);
    $this->assertSame('12', $args['civi_job']);
    $this->assertSame('345', $args['civi_queue']);
    // The queue hash would let readers of the event build unsubscribe links.
    $this->assertArrayNotHasKey('civi_hash', $args);
    $this->assertStringNotContainsString('0123456789abcdef', $params['X-SMTPAPI']);

    // SendGrid returns the unique_args as top-level keys of each event.
    $event = ['event' => 'bounce', 'email' => 'ann@example.net'] + $args;
    $this->assertTrue($this->tagger()->isOwnEvent($event));
    $this->assertTrue($this->tagger()->verify($event));
    $this->assertTrue($this->tagger()->verify(['email' => ' ANN@example.NET '] + $event));
  }

  public function testSignatureIsBoundToTheRecipient(): void {
    $params = $this->civimailParams();
    $this->tagger()->tag($params, 'flexmailer');
    $args = self::argsOf($params['X-SMTPAPI']);

    // The same arguments in an event about another address (another
    // application reusing them, or a Cc recipient) are refused.
    $this->assertFalse($this->tagger()->verify(['event' => 'unsubscribe', 'email' => 'victim@example.net'] + $args));
    $this->assertFalse($this->tagger()->verify(['event' => 'unsubscribe'] + $args));
  }

  public function testHeaderIsAsciiAndShort(): void {
    $params = $this->civimailParams();
    (new Tagger('crm.example.org', 's', '.', ['Lettre d’été'], TRUE))->tag($params, 'flexmailer');
    $this->assertMatchesRegularExpression('/^[\x20-\x7e]+$/', $params['X-SMTPAPI']);
    $this->assertLessThanOrEqual(Tagger::MAX_HEADER_LENGTH, strlen($params['X-SMTPAPI']));
    $header = json_decode($params['X-SMTPAPI'], TRUE);
    $this->assertSame(['Lettre d’été'], $header['category']);
    $this->assertSame(0, $header['filters']['clicktrack']['settings']['enable']);
    $this->assertSame(0, $header['filters']['opentrack']['settings']['enable']);
  }

  public function testCategoriesAreCapped(): void {
    $params = $this->civimailParams();
    (new Tagger('crm.example.org', 's', '.', array_map(fn($i) => "c$i", range(1, 15))))->tag($params, 'flexmailer');
    $this->assertCount(Tagger::MAX_CATEGORIES, json_decode($params['X-SMTPAPI'], TRUE)['category']);
  }

  public function testTooLongHeaderIsNotSent(): void {
    $params = $this->civimailParams();
    $params['X-SMTPAPI'] = json_encode(['unique_args' => ['other' => str_repeat('x', 1000)]]);
    $tagger = $this->tagger();
    $this->assertFalse($tagger->tag($params, 'flexmailer'));
    $this->assertNotNull($tagger->lastSkipReason);
    // The header set by the other extension is left as it was.
    $this->assertSame(1000, strlen(json_decode($params['X-SMTPAPI'], TRUE)['unique_args']['other']));
  }

  public function testTamperedOrForeignEventsAreRejected(): void {
    $params = $this->civimailParams();
    $this->tagger()->tag($params, 'flexmailer');
    $event = ['email' => 'ann@example.net'] + self::argsOf($params['X-SMTPAPI']);

    $this->assertFalse($this->tagger()->verify(['civi_queue' => '346'] + $event));
    $this->assertFalse($this->tagger()->verify(['civi_type' => 'transactional'] + $event));
    $this->assertFalse((new Tagger('crm.example.org', 'secret-2'))->verify($event));
    $this->assertFalse((new Tagger('other.example.org', 'secret-1'))->isOwnEvent($event));
    $this->assertFalse($this->tagger()->isOwnEvent(['event' => 'bounce']));
    $this->assertFalse($this->tagger()->verify(['event' => 'bounce', 'email' => 'ann@example.net']));
    $this->assertFalse($this->tagger()->verify(['civi_sig' => ['array']] + $event));
  }

  public function testTransactionalEmailGoesInHeaders(): void {
    $params = ['toEmail' => 'bob@example.net', 'contactId' => '42', 'headers' => ['X-Foo' => 'bar']];
    $this->assertTrue($this->tagger()->tag($params, 'singleEmail'));
    $this->assertSame('bar', $params['headers']['X-Foo']);
    $args = self::argsOf($params['headers']['X-SMTPAPI']);
    $this->assertSame('transactional', $args['civi_type']);
    $this->assertSame('42', $args['civi_contact']);
    $this->assertArrayNotHasKey('civi_queue', $args);
    $this->assertTrue($this->tagger()->verify(['email' => 'bob@example.net'] + $args));
    $this->assertFalse($this->tagger()->verify(['email' => 'cc@example.net'] + $args));
  }

  public function testSkippedContexts(): void {
    $params = ['toEmail' => 'bob@example.net'];
    $this->assertFalse($this->tagger()->tag($params, 'messageTemplate'));
    $this->assertFalse($this->tagger(transactional: FALSE)->tag($params, 'singleEmail'));
    $this->assertArrayNotHasKey('headers', $params);

    // No usable recipient address.
    $params = ['toEmail' => 'Bob <bob@example.net>'];
    $this->assertFalse($this->tagger()->tag($params, 'singleEmail'));

    // SMS sent by CiviMail: no VERP address, no email.
    $sms = ['toEmail' => NULL, 'Return-Path' => NULL];
    $this->assertFalse($this->tagger()->tag($sms, 'civimail'));
    $this->assertArrayNotHasKey('X-SMTPAPI', $sms);

    // Not configured.
    $params = $this->civimailParams();
    $this->assertFalse((new Tagger('', 'x'))->tag($params, 'flexmailer'));
    $this->assertFalse((new Tagger('a', ''))->tag($params, 'flexmailer'));
  }

  public function testMergesExistingHeader(): void {
    $params = $this->civimailParams();
    $params['X-SMTPAPI'] = "{\"category\":[\"x\"],\r\n \"unique_args\":{\"other\":\"1\"}}";
    $this->tagger(['y'])->tag($params, 'flexmailer');
    $header = json_decode($params['X-SMTPAPI'], TRUE);
    $this->assertSame(['x', 'y'], $header['category']);
    $this->assertSame('1', $header['unique_args']['other']);
    $this->assertSame('crm.example.org', $header['unique_args']['civi_app']);
  }

}
