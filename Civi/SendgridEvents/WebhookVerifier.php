<?php

namespace Civi\SendgridEvents;

/**
 * Verifies the signature of the SendGrid Signed Event Webhook.
 *
 * SendGrid signs "timestamp + raw body" with ECDSA (P-256, SHA-256) and
 * sends the base64 signature and the timestamp in the headers
 * X-Twilio-Email-Event-Webhook-Signature and
 * X-Twilio-Email-Event-Webhook-Timestamp. The verification key is shown in
 * SendGrid (Settings > Mail Settings > Event Webhook > Signature Verification).
 *
 * This class has no CiviCRM dependency, so it can be unit tested on its own.
 */
class WebhookVerifier {

  public const HEADER_SIGNATURE = 'X-Twilio-Email-Event-Webhook-Signature';
  public const HEADER_TIMESTAMP = 'X-Twilio-Email-Event-Webhook-Timestamp';

  /**
   * Turn the key copied from SendGrid (base64 DER, or PEM) into PEM.
   */
  public static function toPem(string $publicKey): ?string {
    $publicKey = trim($publicKey);
    if ($publicKey === '') {
      return NULL;
    }
    if (str_contains($publicKey, '-----BEGIN')) {
      return $publicKey;
    }
    $der = base64_decode(preg_replace('/\s+/', '', $publicKey), TRUE);
    if ($der === FALSE || $der === '') {
      return NULL;
    }
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
  }

  /**
   * Is the public key usable?
   */
  public static function isValidKey(string $publicKey): bool {
    $pem = self::toPem($publicKey);
    return $pem !== NULL && openssl_pkey_get_public($pem) !== FALSE;
  }

  /**
   * Check the signature of a webhook request.
   *
   * @param string $publicKey
   *   Verification key from SendGrid.
   * @param string|null $signature
   *   Value of the signature header (base64).
   * @param string|null $timestamp
   *   Value of the timestamp header.
   * @param string $payload
   *   Raw request body, exactly as received.
   */
  public static function verify(string $publicKey, ?string $signature, ?string $timestamp, string $payload): bool {
    if ($signature === NULL || $signature === '' || $timestamp === NULL || $timestamp === '') {
      return FALSE;
    }
    $pem = self::toPem($publicKey);
    if ($pem === NULL) {
      return FALSE;
    }
    $key = openssl_pkey_get_public($pem);
    if ($key === FALSE) {
      return FALSE;
    }
    $rawSignature = base64_decode($signature, TRUE);
    if ($rawSignature === FALSE) {
      return FALSE;
    }
    return openssl_verify($timestamp . $payload, $rawSignature, $key, OPENSSL_ALGO_SHA256) === 1;
  }

}
