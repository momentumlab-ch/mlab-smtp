# SMTP Pro and sender domains

Since release 1.5.3, delivery is independent of licensing. Main and backup routes each
have their own sender identity, DNS report, selector and recheck control. Empty
backup identity fields inherit primary settings for existing installations.
An explicit backup Reply-To overrides contact-form replies; leaving it empty
preserves message replies. The backup envelope sender uses its effective From.

DNS reports never alter setup completion, test success, or fallback activation.
A current successful test remains required to activate a backup. DNS cache
rechecks cannot bypass upstream resolver/authoritative propagation delays.
SPF presence is not a full SPF evaluation. DKIM requires a selector and checks
key presence only, not actual message signing. DMARC organizational-domain
fallback uses the bundled Public Suffix List. Resend SPF/DKIM status is obtained
with the key belonging to the route; sending-only keys produce unknown status.

## License

Since 1.6.1 SMTP Pro uses `lib/mlab-license-client`, the library that all MomentumLab
plugins share. There is one license key per website:

- With MomentumLab Core the key is managed on its page, SMTP only links there.
- Without Core the key is entered in the settings under «SMTP Pro». Plugins
  installed later use the same key.

On the license server the plugin needs the slug `mlab-smtp` with «Pro available»
switched on. That creates the unlock `mlab-smtp-pro`, which a license or a package
grants. `mlab_smtp_has_pro()` reads the stored answer and never makes a request.

The client asks when a key is saved, on «Check again», twice a day and when the
license server reports a change. During an outage the last good answer counts for
seven days. A 401 or 403 without an error code of the license server (`mlab_ls_…`),
for example from a firewall, counts as an outage too. No license calls occur during email delivery.

The former own key (up to 1.6.0) is taken over once on the first admin page view,
unless the website already has a shared key. Values that are not a MomentumLab key,
and keys for another license server, are dropped without sending them. The former
constants `MLAB_SMTP_LICENSE_KEY` and `MLAB_SMTP_LICENSE_URL` are taken over as well.
Replace them by `MLAB_LICENSE_KEY`: as long as they exist, a removed key comes back.

Deleting the plugin removes the shared key only if no other installed MomentumLab
plugin bundles the library. If SMTP is the only MomentumLab plugin and no key
is stored, the background check of the library is skipped, so nothing is sent.

Without Pro the section links to `MLAB_SMTP_PRO_URL` (momentumlab.ch) until there is a
page to buy it.

Pro shows the technical DNS records and adds the three functions below. Basic DNS
warnings, help, rechecks and the independent backup sender remain available without Pro.

Update the library with `bin/sync-to.sh` of the repository mlab-license-client and
adjust `docs/licenses.md`. Never edit the copy: the newest copy on a website serves
all MomentumLab plugins.

## Monitoring and proof (1.7.0)

All three run only with `mlab_smtp_has_pro()`. The background parts also need a finished
setup and no active staging protection (`mlab_smtp_pro_active()`). Without Pro they stop,
their settings stay. None of them touches delivery.

- **Daily domain check** (`inc/pro-monitor.php`, cron `mlab_smtp_daily`, priority 15, after the log is trimmed):
  checks the main route and an active backup route. A record must have been fine before and be
  wrong on two daily checks in a row, at least 20 hours apart. «unknown» (DNS did not answer) neither counts nor resets. An
  all-clear follows a warning once. Another provider, domain or selector starts over, a
  new password does not. The check never asks Resend to verify a domain again. State: option `mlab_smtp_monitor`. Mails need the switch «Bei Fehlern benachrichtigen».
- **Monthly report** (`inc/pro-report.php`): option `mlab_smtp_days` holds sums per day (sent, problems, sent by the backup route) for 62 days,
  without recipients or subjects, because the log may be kept for 7 days only. They are
  taken at priority 6, before the log is trimmed, and before it is cleared by hand. A day
  without mail counts only if the log was on all day (`mlab_smtp_days_state`). The report says how
  many days it covers. Settings: `report_enabled` (default off), `report_email`.
  The first report follows in the month after switching it on.
- **Log as CSV** (`inc/admin/log-export.php`): current filter and search, semicolon and
  UTF-8 mark for Excel. Needs the settings permission and a nonce. Cells that a
  spreadsheet would run as a formula get a leading apostrophe, also after a separator inside the cell.

## Signals for MomentumLab Monitor (1.8.0)

Only with the separate plugin MomentumLab Monitor. SMTP adds its current problems to
the filter `mlab_mon_signals` as code => count and fires `mlab_mon_signals_changed`
when the set of codes changes. Nothing else is handed over. Sending is not changed.
Four of the six codes work without Pro.

| Code | Meaning | Count | Pro |
|---|---|---|---|
| `smtp_send_failing` | The main route is disturbed and the backup route does not deliver. | Failures of the main route since its last accepted email | no |
| `smtp_fallback_active` | The main route is disturbed, the backup route delivers. | Failures of the main route since its last accepted email | no |
| `smtp_queue_stalled` | An email is overdue (same limit and filter as the alert webhook), or at least 3 have waited for more than an hour. The second rule does not apply while the main route is disturbed. | Waiting emails | no |
| `smtp_inactive` | Setup is not finished, or staging protection blocks or redirects. Nothing else is reported then. | 1 | no |
| `smtp_domain_record` | An SPF, DKIM or DMARC record failed the daily domain check on two days. Independent of the switch for notification mails. | Faulty records, each domain and type once | yes |
| `smtp_volume_high` | Unusually many emails. Needs the log. | Emails of the last 24 hours, held back ones left out | yes |

The health of the main route is kept in option `mlab_smtp_route_health` and updated after
each email, also with the log switched off. Connection and sign-in errors, HTTP 401, 403,
408, 425, 429 and 5xx count from the first failure, or after 30 minutes while a retry is
still planned. Other failures count after three refused emails without an accepted one in
between and are forgotten seven days after the last one. Only an accepted email clears a
fault.

The Pro codes need `mlab_smtp_pro_active()`, like the other background parts of Pro.

The hourly cron job `mlab_smtp_hourly` is scheduled only while MomentumLab Monitor is there
and removes itself otherwise. It stores the codes of the last run and whether the volume
warning is active in option `mlab_smtp_signals` (not autoloaded). Deactivation removes the
job, deleting the plugin also removes both options.

The filter `mlab_smtp_volume_limits` changes the rule for `smtp_volume_high`:

| Key | Default | Meaning |
|---|---|---|
| `days` | 35 | Calendar days before today used as comparison |
| `learn_days` | 14 | Days with numbers needed before the comparison counts |
| `learn_max` | 200 | Until then: warning from this many emails in 24 hours, ends below it |
| `day_min` | 50 | 24 hours must reach this minimum, |
| `day_median` | 5 | this multiple of the median |
| `day_peak` | 1.5 | and exceed this multiple of the busiest day |
| `hour_min` | 30 | Or: 60 minutes reach this number and exceed the busiest day |
| `clear_below` | 30 | An active warning can end below this number in 24 hours |
| `clear_median` | 2 | or at this multiple of the median. Either way, the warning ends only once neither rule above applies any more |
