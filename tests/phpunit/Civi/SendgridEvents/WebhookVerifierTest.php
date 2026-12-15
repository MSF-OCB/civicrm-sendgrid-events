<?php

namespace Civi\SendgridEvents;

use PHPUnit\Framework\TestCase;

class WebhookVerifierTest extends TestCase {

  private static function keyPair(): array {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $pem = openssl_pkey_get_details($key)['key'];
    // SendGrid shows the key as base64 DER, without the PEM armour.
    $base64 = trim(preg_replace('/-----[^-]+-----|\s+/', '', $pem));
    return [$key, $pem, $base64];
  }

  private static function sign($key, string $timestamp, string $payload): string {
    openssl_sign($timestamp . $payload, $signature, $key, OPENSSL_ALGO_SHA256);
    return base64_encode($signature);
  }

  public function testValidSignature(): void {
    [$key, $pem, $base64] = self::keyPair();
    $payload = '[{"event":"bounce","email":"a@example.net"}]';
    $signature = self::sign($key, '1700000000', $payload);

    $this->assertTrue(WebhookVerifier::verify($base64, $signature, '1700000000', $payload));
    $this->assertTrue(WebhookVerifier::verify($pem, $signature, '1700000000', $payload));
    $this->assertTrue(WebhookVerifier::isValidKey($base64));
  }

  public function testInvalidSignatures(): void {
    [$key, , $base64] = self::keyPair();
    [, , $otherKey] = self::keyPair();
    $payload = '[{"event":"bounce"}]';
    $signature = self::sign($key, '1700000000', $payload);

    $this->assertFalse(WebhookVerifier::verify($base64, $signature, '1700000000', $payload . ' '));
    $this->assertFalse(WebhookVerifier::verify($base64, $signature, '1700000001', $payload));
    $this->assertFalse(WebhookVerifier::verify($otherKey, $signature, '1700000000', $payload));
    $this->assertFalse(WebhookVerifier::verify($base64, NULL, '1700000000', $payload));
    $this->assertFalse(WebhookVerifier::verify($base64, 'not base64 !', '1700000000', $payload));
    $this->assertFalse(WebhookVerifier::verify('', $signature, '1700000000', $payload));
    $this->assertFalse(WebhookVerifier::isValidKey('not a key'));
  }

}
