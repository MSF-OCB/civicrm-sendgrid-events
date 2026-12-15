# Security policy

This extension handles a public webhook and changes contact data (holds,
opt-outs), so security reports are welcome and taken seriously.

## Reporting a vulnerability

**Do not open a public issue.** Instead, either:

- use GitHub's private reporting: the **Security** tab of this repository,
  then **Report a vulnerability**; or
- write to <ocb-it@brussels.msf.org> with "SendGrid Events security" in the
  subject.

Please include the version, what an attacker can do, and how to reproduce
it. We will acknowledge the report as soon as we can, on a best-effort
basis (see "Support" in the README), and agree with you on a date before
publishing a fix and an advisory. We are happy to credit you.

## Supported versions

Only the latest release receives security fixes.

## Scope

In scope: the webhook endpoint, the signature checks, the processing of
events, the settings and permissions of this extension.

Out of scope: CiviCRM core, SendGrid itself, and the configuration of your
web server (e.g. the webhook token appearing in access logs: use the
SendGrid signature and leave the token empty, as the README explains).
