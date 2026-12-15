# Contributing

Thank you for helping. Please read the [code of conduct](CODE_OF_CONDUCT.md)
first.

## Bugs and feature requests

Open an issue on GitHub. For a bug, give:

- the CiviCRM, PHP and extension versions;
- what you did, what you expected and what happened;
- the relevant lines of the CiviCRM log (channel `sendgrid_events`) and, if
  useful, the stored event (API4 entity `SendgridEvent`). **Remove email
  addresses and other personal data first.**

Security problems: see [SECURITY.md](SECURITY.md), not the issue tracker.

## Pull requests

1. Open an issue first for anything larger than a small fix, so we can agree
   on the approach.
2. Keep the extension generic: nothing specific to one organisation or site.
3. Follow the [CiviCRM coding standards](https://docs.civicrm.org/dev/en/latest/standards/php/)
   (Drupal style: two-space indent, `TRUE`/`FALSE`/`NULL` in capitals).
4. Add or update unit tests, and make sure they pass:

   ```sh
   composer install
   vendor/bin/phpunit
   ```

5. If you change behaviour, update the README and CHANGELOG.md.
6. Run the end-to-end test (`tests/e2e/sg-e2e.sh`) on a **test** CiviCRM site
   when you change the webhook or the processing.

By contributing, you agree that your contribution is licensed under the
[BSD 3-Clause License](LICENSE.txt), like the rest of the project.

## Code layout

| Path | Contents |
|---|---|
| `Civi/SendgridEvents/Tagger.php` | Signed X-SMTPAPI header for outgoing emails |
| `Civi/SendgridEvents/WebhookVerifier.php` | SendGrid Signed Event Webhook check |
| `Civi/SendgridEvents/Receiver.php` | Webhook: authentication, filtering, storage |
| `Civi/SendgridEvents/Classifier.php` | What a SendGrid event means for CiviCRM |
| `Civi/SendgridEvents/Processor.php` | Scheduled job: applies the stored events |
| `Civi/SendgridEvents/Settings.php` | Settings, secrets, webhook URL |
| `schema/` | Table `civicrm_sendgrid_event` (API4 entity `SendgridEvent`) |
| `settings/` | Setting definitions (settings page) |
| `tests/phpunit/` | Unit tests, no CiviCRM needed |
| `tests/e2e/` | End-to-end test on a test site |

`Tagger`, `WebhookVerifier` and `Classifier` have no CiviCRM dependency on
purpose, so that they can be unit tested on their own.
