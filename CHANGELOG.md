# Changelog

## 1.0.0-alpha2 (2026-12-15)

Fix:

- The new status of an event is now saved in the same database transaction
  as its changes (bounce, hold, unsubscribe). Before, a stop between the two
  left an applied event pending, and the next run applied it again: the same
  bounce could be counted twice, which skews mailing reports and can put an
  address on hold too early. Found by an automated review (Codex).

## 1.0.0-alpha1 (2026-12-15)

First version, for testing. Tested on CiviCRM 6.21 with PHP 8.4; the
support of SendGrid's spam report and group unsubscribe events is still to
be confirmed on a live account.

Features:

- Signed `X-SMTPAPI` tagging of CiviMail and transactional emails; the
  signature covers the recipient address, and the CiviMail queue hash is not
  sent.
- SendGrid Event Webhook endpoint with Signed Event Webhook verification
  and/or URL token; events of other applications, about other addresses or
  older than the retention period ignored.
- Event log (`SendgridEvent` API4 entity, read-only for creation) with
  deduplication; IP address, user agent and URL not stored.
- Scheduled job applying bounces, drops, spam reports and unsubscribes, one
  transaction per event, never two runs at once; refusals caused by the
  sender are not recorded as bounces.
- Settings page and System Status checks.

Project:

- BSD 3-Clause license.
- CI on every push and pull request: unit tests (PHP 8.1 to 8.4), coding
  standard (PHPCS), static analysis (PHPStan) and security checks (composer
  audit, gitleaks, Semgrep, zizmor).
- Release workflow publishing the installable zip and its SHA-256.
