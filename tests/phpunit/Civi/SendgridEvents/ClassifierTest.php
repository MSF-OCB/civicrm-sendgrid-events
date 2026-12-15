<?php

namespace Civi\SendgridEvents;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ClassifierTest extends TestCase {

  public static function events(): array {
    return [
      'invalid address' => [
        ['event' => 'bounce', 'type' => 'bounce', 'status' => '5.1.1', 'reason' => '550 5.1.1 User unknown', 'bounce_classification' => 'Invalid Address'],
        'bounce', 'Invalid', TRUE,
      ],
      'mailbox full' => [
        ['event' => 'bounce', 'type' => 'bounce', 'status' => '5.2.2', 'reason' => 'Mailbox full', 'bounce_classification' => 'Mailbox Unavailable'],
        'bounce', 'Quota', FALSE,
      ],
      'mailbox disabled' => [
        ['event' => 'bounce', 'type' => 'bounce', 'status' => '5.2.1', 'reason' => 'Account disabled', 'bounce_classification' => 'Mailbox Unavailable'],
        'bounce', 'Inactive', TRUE,
      ],
      'unknown domain' => [
        ['event' => 'bounce', 'type' => 'bounce', 'status' => '5.1.2', 'reason' => 'Domain not found', 'bounce_classification' => 'Technical'],
        'bounce', 'Dns', TRUE,
      ],
      'server error' => [
        ['event' => 'bounce', 'type' => 'bounce', 'status' => '5.0.0', 'reason' => 'Server busy', 'bounce_classification' => 'Technical'],
        'bounce', 'Host', FALSE,
      ],
      'blocked for reputation' => [
        ['event' => 'bounce', 'type' => 'blocked', 'status' => '5.7.1', 'reason' => 'Blocked by policy', 'bounce_classification' => 'Reputation'],
        'none', NULL, FALSE,
      ],
      'refused for content' => [
        ['event' => 'bounce', 'type' => 'bounce', 'status' => '5.7.1', 'reason' => 'Message rejected', 'bounce_classification' => 'Content'],
        'none', NULL, FALSE,
      ],
      'too much volume' => [
        ['event' => 'bounce', 'type' => 'blocked', 'status' => '4.7.0', 'reason' => 'Try later', 'bounce_classification' => 'Frequency or Volume Too High'],
        'none', NULL, FALSE,
      ],
      'blocked, unclassified' => [
        ['event' => 'bounce', 'type' => 'blocked', 'status' => '4.0.0', 'reason' => 'Greylisted'],
        'none', NULL, FALSE,
      ],
      'blocked, but invalid address' => [
        ['event' => 'bounce', 'type' => 'blocked', 'status' => '5.1.1', 'reason' => 'User unknown'],
        'bounce', 'Invalid', TRUE,
      ],
      'unclassified with status' => [
        ['event' => 'bounce', 'status' => '5.1.1', 'reason' => 'No such user'],
        'bounce', 'Invalid', TRUE,
      ],
      'unclassified, unknown' => [
        ['event' => 'bounce', 'status' => '5.0.0', 'reason' => 'Something odd'],
        'bounce', NULL, FALSE,
      ],
      'dropped bounced address' => [
        ['event' => 'dropped', 'reason' => 'Bounced Address'],
        'bounce', 'Invalid', TRUE,
      ],
      'dropped unsubscribed' => [
        ['event' => 'dropped', 'reason' => 'Unsubscribed Address'],
        'suppressed', NULL, FALSE,
      ],
      'dropped spam reporter' => [
        ['event' => 'dropped', 'reason' => 'Spam Reporting Address'],
        'suppressed', NULL, FALSE,
      ],
      'dropped expired' => [
        ['event' => 'dropped', 'reason' => 'Expired'],
        'none', NULL, FALSE,
      ],
      'dropped quota of account' => [
        ['event' => 'dropped', 'reason' => 'Recipient List over Package Quota'],
        'none', NULL, FALSE,
      ],
      'spam report' => [
        ['event' => 'spamreport'],
        'spamreport', NULL, FALSE,
      ],
      'unsubscribe' => [
        ['event' => 'unsubscribe'],
        'unsubscribe', NULL, FALSE,
      ],
      'group unsubscribe' => [
        ['event' => 'group_unsubscribe', 'asm_group_id' => 7],
        'group_unsubscribe', NULL, FALSE,
      ],
      'delivered' => [
        ['event' => 'delivered'],
        'none', NULL, FALSE,
      ],
    ];
  }

  #[DataProvider('events')]
  public function testClassify(array $event, string $action, ?string $bounceType, bool $hard): void {
    $result = Classifier::classify($event);
    $this->assertSame($action, $result['action']);
    $this->assertSame($bounceType, $result['bounce_type']);
    $this->assertSame($hard, $result['hard']);
    $this->assertNotSame('', $result['reason']);
  }

  public function testStoredEvents(): void {
    $this->assertTrue(Classifier::isStored(['event' => 'bounce']));
    $this->assertTrue(Classifier::isStored(['event' => 'spamreport']));
    $this->assertFalse(Classifier::isStored(['event' => 'delivered']));
    $this->assertFalse(Classifier::isStored(['event' => 'open']));
    $this->assertFalse(Classifier::isStored(['event' => 'deferred']));
    $this->assertFalse(Classifier::isStored([]));
  }

  public function testReasonText(): void {
    $this->assertSame(
      '5.1.1 550 5.1.1 User unknown (Invalid Address)',
      Classifier::reasonText(['event' => 'bounce', 'status' => '5.1.1', 'reason' => '550 5.1.1 User unknown', 'bounce_classification' => 'Invalid Address'])
    );
  }

}
