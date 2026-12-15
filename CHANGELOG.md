# Changelog

## 1.0.0-alpha1 (unreleased)

First version:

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
