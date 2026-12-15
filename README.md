# SendGrid Events for CiviCRM

[![CI](https://github.com/MSF-OCB/civicrm-sendgrid-events/actions/workflows/tests.yml/badge.svg)](https://github.com/MSF-OCB/civicrm-sendgrid-events/actions/workflows/tests.yml)
[![License: BSD-3-Clause](https://img.shields.io/badge/license-BSD--3--Clause-blue.svg)](LICENSE.txt)
[![Security policy](https://img.shields.io/badge/security-policy-red.svg)](SECURITY.md)

> **Found a security issue?** Please do not open a public issue: report it
> privately as explained in the [security policy](SECURITY.md).

Records in CiviCRM what happens to the emails it sends through SendGrid:
bounces, drops, spam reports and unsubscribes. Works for CiviMail mailings
and for transactional emails (receipts, confirmations, reminders, emails to
a contact…).

It is built for a **SendGrid account shared by several applications**: each
email sent by CiviCRM carries a signed identifier of the site, and the
webhook ignores every event that does not carry it.

## About MSF

(This work is being sponsored by MSF, aka Doctors Without Borders, to keep the
email addresses of the people it writes to accurate, and to respect their
choice when they unsubscribe or report an email as spam. MSF is an
international, independent medical humanitarian organisation that provides
medical assistance to people affected by conflict, epidemics, disasters, or
exclusion from healthcare.)

The extension was written by the Operational Centre Brussels (MSF-OCB) for
its own CiviCRM site, and published so that other organisations using
CiviCRM and SendGrid can use and improve it.

## Why

When CiviCRM sends through SendGrid, SendGrid replaces the envelope sender
(Return-Path) with its own bounce address. The bounces never reach CiviCRM's
bounce mailbox, so CiviCRM never learns that an address is invalid, and
keeps sending to it. SendGrid reports the bounces through its
[Event Webhook](https://www.twilio.com/docs/sendgrid/for-developers/tracking-events/getting-started-event-webhook)
instead. This extension receives that webhook.

## How it works

1. **Tagging.** Every email sent by CiviCRM gets an `X-SMTPAPI` header with
   `unique_args`, which SendGrid copies into each event about that email:

   | Argument | Value |
   |---|---|
   | `civi_app` | Application ID of this site |
   | `civi_type` | `civimail` or `transactional` |
   | `civi_job`, `civi_queue` | CiviMail job and recipient (mailings only) |
   | `civi_contact` | Contact, when CiviCRM knows it (transactional emails) |
   | `civi_sig` | HMAC-SHA256 of the above **and of the recipient address**, with a secret generated at installation |

2. **Receiving.** SendGrid posts the events to `civicrm/sendgrid/webhook`.
   The request is accepted only with a valid SendGrid signature (Signed Event
   Webhook) and/or the secret token in the URL. Then, for each event:
   - no or another `civi_app`: event of another application, ignored;
   - `civi_sig` does not match the arguments and the address of the event:
     ignored (forged, or about a Cc/Bcc recipient);
   - older than the retention period: ignored (replay protection);
   - delivery, open, click…: not stored.

   The other events are stored in the table `civicrm_sendgrid_event`, once
   each (`sg_event_id` is unique, so SendGrid retries create no duplicates),
   without the IP address, user agent and URL that SendGrid sends with some
   events. The webhook answers at once.

3. **Processing.** The scheduled job *Process SendGrid events* (every cron
   run) checks the signature of each stored event again and applies it:

   | SendGrid event | CiviMail mailing | Transactional email |
   |---|---|---|
   | `bounce` (invalid address, mailbox unavailable, technical) | CiviMail bounce of the matching type; CiviCRM puts the address on hold when the bounce type's threshold is reached | Permanent failure (Invalid, Inactive, Dns): address put on hold. Temporary failure: logged only |
   | `bounce` caused by the sender (classification Content, Reputation, Frequency or Volume Too High; unclassified blocks) | Logged only: it says nothing about the address | Logged only |
   | `dropped`: Bounced Address, Invalid | CiviMail bounce (Invalid) | Address put on hold |
   | `dropped`: Unsubscribed Address, Spam Reporting Address (SendGrid suppression lists, shared by the whole account) | Address on hold (opt out) | Address on hold (opt out) |
   | `dropped`: other reasons (Expired, account quota…) | Logged only | Logged only |
   | `spamreport` | If enabled: unsubscribed from all mailings, address on hold (opt out). Otherwise logged only | If enabled: contacts with this address opted out, address on hold (opt out). Otherwise logged only |
   | `unsubscribe` | Unsubscribed from all mailings (as CiviMail's opt-out link) | Contacts with this address opted out |
   | `group_unsubscribe` | Unsubscribed from the mailing's groups | Logged only |

   Bounce types come from SendGrid's `bounce_classification` and the SMTP
   status code; when they say nothing useful, CiviCRM's own bounce patterns
   are used. Each event is applied in one database transaction. Two runs of
   the job never work at the same time. Events older than the retention
   period are deleted (180 days by default).

Opens and clicks are not taken from SendGrid: CiviCRM tracks them itself.

## Requirements

- CiviCRM 6.0 or later (tested on 6.21), PHP 8.1 or later.
- CiviCRM must send through the **SendGrid SMTP relay** (`smtp.sendgrid.net`):
  the `X-SMTPAPI` header is read by the relay only.
- Cron must run CiviCRM's scheduled jobs.

## Installation

1. Download `sendgrid_events-<version>.zip` from the
   [releases](https://github.com/MSF-OCB/civicrm-sendgrid-events/releases),
   unzip it in CiviCRM's extensions folder (it contains the folder
   `sendgrid_events`), and enable it (Administer > System Settings > Extensions,
   or `cv en sendgrid_events`).
2. Open **Administer > System Settings > SendGrid Events Settings**
   (`civicrm/admin/setting/sendgrid_events`) and check the **Application ID**.
   It is set to `civicrm@<host name>` when the extension is enabled. It must
   differ on every site that uses the SendGrid account, test sites included.
3. Copy the **webhook URL** shown in **Administer > Administration Console >
   System Status** (it contains the token).
4. In SendGrid, **Settings > Mail Settings > Event Webhooks**:
   - Post URL: the webhook URL.
   - Events: at least Dropped, Bounced (and Blocked), Spam Reports,
     Unsubscribes and Group Unsubscribes. Others are accepted and ignored.
   - Turn on **Signature Verification**, copy the **verification key** and
     paste it in the extension's settings.
   - Save, then use SendGrid's "Test Integration": the test events are not
     tagged, so the webhook answers 200 and counts them as
     `other_application`.
5. Once the signature works, you may empty the token setting and remove it
   from the URL in SendGrid: the token ends up in web server logs.

### Several applications on one SendGrid account

- The cleanest setup is one SendGrid **subuser** per application: each has
  its own API key, webhook, statistics and sender reputation.
- If the applications share one account, give the webhook URL of each
  CiviCRM to SendGrid. If SendGrid lets you create several Event Webhooks,
  give each application its own webhook. Otherwise one webhook must receive
  the events and pass them on to every application. In either case, each
  CiviCRM keeps only the events that carry its own application ID and a
  valid signature.
- SendGrid's suppression lists (bounces, spam reports, unsubscribes) are
  shared by the whole account: an address that bounced for one application
  is dropped for all. The extension records these drops so that CiviCRM
  stops sending to the address too.

## Settings

| Setting | Default | |
|---|---|---|
| Application ID | `civicrm@<host name>`, set when enabled | Must differ between sites using the same account |
| Webhook verification key | empty | Public key of the SendGrid Signed Event Webhook. Strongly recommended |
| Webhook token | random, at least 32 characters | Required in the URL (`?token=`). Empty = signature only |
| Follow transactional emails | on | Tag emails that are not mailings |
| Opt out contacts who report spam | on | Off: spam reports are only logged |
| SendGrid categories | empty | Added to every email (10 at most), for SendGrid's statistics |
| Turn off SendGrid open and click tracking | off | SendGrid then leaves links and content untouched |
| Keep events (days) | 180 | Also the maximum age of an accepted event. 0 = forever, no age limit |

The stored events are the API4 entity **SendgridEvent**: build a SearchKit
listing to see them, filter on the status *Error*, or link them to contacts.
They can be read, updated and deleted with the permission *SendGrid Events:
Administer settings*, but not created. An event that fails is tried 3 times
in all; after that it is reported on the System Status page.

## Security

To report a vulnerability, see the [security policy](SECURITY.md).

- **Webhook authentication**: SendGrid's ECDSA signature over the timestamp
  and the raw body, and/or a token compared in constant time. Every failure
  gets the same 401 answer.
- **Event authentication**: an event acts only on the address its email was
  sent to, for this site. The HMAC covers the application ID, the type, the
  CiviMail job and recipient, the contact and the recipient address. The
  arguments are not secret (other applications on the account may see them
  in their events), but they cannot be changed nor used for another address.
  The CiviMail queue hash, which would allow building unsubscribe links, is
  not sent.
- **Replay**: events are deduplicated on `sg_event_id`, and events older than
  the retention period are refused.
- **Test sites copied from production** keep the production secret and token.
  Give them another application ID and new secrets:

  ```sh
  cv api4 Setting.set +v sendgrid_events_app_id=civicrm-test
  cv php:eval 'Civi\SendgridEvents\Settings::rotateSecrets();'
  ```

  `rotateSecrets()` also makes the events of emails sent before ignored.
- **Personal data**: stored events hold an email address and, for CiviMail,
  the recipient. They are deleted after the retention period.

## Limitations

- Only emails sent by CiviCRM are tagged. Emails sent directly by the CMS
  (Drupal, WordPress… user accounts, forms) are not, and their events are
  ignored.
- Only the main recipient (To) of an email is followed, not Cc/Bcc.
- Sending through the SendGrid Web API (v3 `mail/send`) instead of SMTP is
  not supported.
- A spam report or unsubscribe on a transactional email opts out every
  contact who has this address.
- Settings, including the signing secret, are kept when the extension is
  uninstalled, so that a reinstall still recognises the events of emails sent
  before.

## Migrating from AirMail

AirMail (`com.aghstrategies.airmail`) offers a SendGrid backend too. Note
that up to version 2.2.4 its SendGrid backend decodes the events as arrays
and then reads them as objects, so it skips every event. To switch:

1. Install and configure this extension (steps above).
2. In SendGrid, change the Event Webhook URL to the new one (or add the new
   webhook and remove AirMail's).
3. Disable and uninstall AirMail. Both extensions would add an `X-SMTPAPI`
   header; this one merges with an existing header, but there is no reason
   to keep both.

## Development

See [CONTRIBUTING.md](CONTRIBUTING.md) for the code layout.

Unit tests (no CiviCRM needed, PHPUnit 10 or later) for the tagging, the
signature checks and the classification of events:

```sh
composer install
vendor/bin/phpunit
```

End-to-end test on a **test** site (refuses to run unless outbound mail is
redirected to the database): see `tests/e2e/sg-e2e.sh`.

## Roadmap

- Automated tests of the processing inside CiviCRM (headless tests).
- Confirm on a live account the exact fields of every SendGrid event type.
- Publication in the CiviCRM extensions directory once the extension has
  run in production for some time.
- Maybe: follow emails sent directly by the CMS, and sending through the
  SendGrid Web API.

## Support

MSF-OCB maintains this extension for its own use and shares it as is.
There is **no guaranteed support and no service level**: we answer issues
and review pull requests on a best-effort basis, when time allows. Please
test the extension on a test site before using it in production.

## Reporting bugs, feature requests and security issues

- Bugs and feature requests: [GitHub issues](https://github.com/MSF-OCB/civicrm-sendgrid-events/issues).
- Security issues: **not** in public issues; see [SECURITY.md](SECURITY.md).
- Contributions: see [CONTRIBUTING.md](CONTRIBUTING.md) and the
  [code of conduct](CODE_OF_CONDUCT.md).

## Contact

Médecins Sans Frontières - Operational Centre Brussels (MSF-OCB):
<ocb-it@brussels.msf.org>. See [AUTHORS](AUTHORS) for the people who
worked on it.

## License

Copyright (c) 2026 Médecins Sans Frontières - Operational Centre Brussels
(MSF-OCB) and contributors.

Released under the [BSD 3-Clause License](LICENSE.txt). In particular, the
name of MSF and of the contributors may not be used to endorse or promote
products derived from this software without specific prior written
permission.

This extension runs inside CiviCRM, which is licensed separately under the
GNU AGPL-3.0; that license still applies to CiviCRM itself.
