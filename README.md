# OVH Sync: read-only WHMCS registrar module for OVHcloud

`ovhsync` keeps WHMCS domain expiry dates, status and nameservers in line with
OVHcloud, so renewal invoices go out on time and the dates never drift from
OVH. Billing stays in WHMCS; renewals stay manual at OVH.

## What it does, and what it does not

The module **only reads** from the OVH API. It makes these calls and no others:

| Call | Used by |
|------|---------|
| `GET /auth/time` (unauthenticated) | every call, to correct clock drift before signing |
| `GET /domain` | Test Connection |
| `GET /domain/{domain}/serviceInfos` | Sync, TransferSync |
| `GET /domain/{domain}/nameServer` | GetNameservers |
| `GET /domain/{domain}/nameServer/{id}` | GetNameservers |

The module code also refuses any HTTP method other than `GET` before it is
sent, as a second guard behind the read-only API key.

| WHMCS function | Behaviour |
|----------------|-----------|
| Test Connection | Signed `GET /domain`; success, or the OVH error with secrets shown as `***` |
| Sync (Domain Sync cron, admin "Sync") | Expiry date from `serviceInfos.expiration`. Status `ok` → active, `expired` → expired, any other status → expiry date only, logged. A 404 returns an error and leaves the domain alone: it **never** marks a domain transferred away, since a 404 can mean a typo, the wrong account or an API problem |
| TransferSync | Completed (with expiry date) once the domain shows `ok` in the account; a 404 or other status is left pending. It never reports a failed transfer, as no OVH signal for that is known |
| GetNameservers | Shows ns1 to ns5 in the client and admin areas, read-only |
| RenewDomain | Returns `Manual renewal required at OVH`. See [Manual renewal](#manual-renewal) |

Not defined, so WHMCS hides these actions: register, transfer, nameserver
changes, contact changes, EPP codes, registrar lock, DNS and every other
registrar write.

## Requirements

- WHMCS 8.x.
- **PHP 7.4 or newer.** The module code is PHP 7.4 compatible. It bundles
  `ovh/ovh` **v3.5.0** (the current release, which supports PHP >= 7.4) with
  Guzzle 7.17.4; the dependency set is resolved for a PHP 7.4.33 platform. The
  bundled `league/oauth2-client` 2.9.1 declares PHP below 8.6.
- PHP extensions: `json`, `curl` (recommended) and `openssl`.
- Outbound HTTPS from the WHMCS server to the OVH API host of your endpoint.

## Install

1. Get `ovhsync.zip`, or build it from this repository with
   `scripts/build-zip.sh` (writes `dist/ovhsync.zip`).
2. Unzip it in the WHMCS root directory. It contains
   `modules/registrars/ovhsync/`, including its `vendor/` folder, so no
   Composer run is needed on the WHMCS server:

   ```bash
   cd /path/to/whmcs
   unzip /path/to/ovhsync.zip
   ```

3. In the WHMCS admin area, open **Configuration > System Settings > Domain
   Registrars**, find **OVH Sync (read-only)**, click **Activate**, then fill
   in the settings below and click **Save Changes**.
4. Click **Test Connection** on the same screen.

To upgrade, unzip a newer package over the old folder.

## Create the OVH API key (read-only)

Create one application and one consumer key for the OVH account that holds the
domains, on the endpoint that account uses. For OVHcloud Canada:

1. Open `https://ca.api.ovh.com/createToken/` while signed in to the account.
   (Europe: `https://eu.api.ovh.com/createToken/`; US:
   `https://api.us.ovhcloud.com/createToken/`.)
2. Give the application a name and description, choose the validity, and add
   **exactly these two rights, and nothing else**:

   | Method | Path |
   |--------|------|
   | `GET` | `/domain` |
   | `GET` | `/domain/*` |

3. Create the keys. OVH shows the Application Key, Application Secret and
   Consumer Key once: put them straight into the WHMCS settings screen.

Do not grant `POST`, `PUT` or `DELETE` rights: the module needs none, and a
read-only key limits the damage if it ever leaks. The secrets are stored in
WHMCS's encrypted password fields.

## Settings screen

| Field | Value |
|-------|-------|
| Endpoint | `ovh-ca` (OVHcloud Canada, the default), `ovh-eu` or `ovh-us`: the API region of the account |
| Application Key | From the OVH application |
| Application Secret | From the OVH application (password field) |
| Consumer Key | The read-only key created above (password field) |
| Debug logging | Off: the module log records each call's method, URL and HTTP status, plus OVH's message on errors. On: it also records full OVH response bodies. Secrets are redacted either way |

Every API call is written with `logModuleCall()` to **Configuration > System
Logs > Module Log** (turn on module logging there to see entries). The
application secret, consumer key and request signature appear as `***`.

### One OVH account per install

The module reads one OVH account on one endpoint per WHMCS install. Domains
held in a second OVH account or another region are not visible to it: their
Sync calls return a 404 error. Keep those domains on another registrar module,
or consolidate them into the one account.

## Domain Sync and the cron

1. In **Configuration > System Settings > Domain Pricing**, set **OVH Sync
   (read-only)** as the registrar for the OVH TLDs, and assign it to existing
   OVH domains (bulk-edit the domains, or edit each domain's registrar).
2. In **Configuration > System Settings > Automation Settings**, turn on
   **Domain Sync** and **Sync Next Due Date**, so Next Due Date moves with the
   expiry date and renewal invoices go out from it as before.
3. WHMCS's daily cron then calls Sync for a batch of active domains and
   TransferSync for pending transfers. Each call makes one `/auth/time` read
   and one or a few signed `GET` calls. Errors stay in the module log and the
   domain is retried on the next run.

Try it on two or three domains first: open each domain in the admin area and
run a manual sync, then check that the expiry date and Next Due Date match the
OVH control panel.

Keep OVH auto-renew **off** for client domains you bill through WHMCS, so OVH
never renews a domain the client has not paid for. The module reads the
setting but never changes it.

## Manual renewal

The module never renews anything at OVH. `RenewDomain` returns the error
`Manual renewal required at OVH`. When a renewal is triggered in WHMCS (a paid
renewal invoice, or the **Renew** button on the admin domain page), WHMCS
records the failed module action and submits a manual renewal task for the
admin instead of renewing.

The routine:

1. The client pays the renewal invoice in WHMCS (or an admin clicks Renew).
2. WHMCS submits the manual renewal task with the message above.
3. Renew the domain by hand in the OVH control panel.
4. The next Sync reads the new expiry date from OVH: no manual date edits in
   WHMCS. Run a manual sync on the domain to update it at once.

This exact WHMCS behaviour has not yet been seen on a live renewal; check it on
the first real one.

## Troubleshooting

All OVH errors appear in the Test Connection result or a domain's sync error,
and in full in the Module Log.

**HTTP 400 `Invalid signature`.** The Application Secret does not match the
Application Key, or the Endpoint is not the one the keys were created on. Paste
the secret again and check the endpoint.

**HTTP 403 `Invalid application key` or `This credential does not exist`.** The
Application Key or Consumer Key is wrong, or the consumer key has expired or
was revoked. Create a new consumer key.

**HTTP 403 `This call has not been granted`.** The consumer key lacks the right
for that call. It needs `GET /domain` and `GET /domain/*`; recreate it with
both.

**HTTP 400 `Query out of time`, or failures after a server clock change.** The
module corrects clock drift by reading `GET /auth/time` before each set of
signed calls, so a slow server clock alone does not break signing. If this
error still appears, outbound access to `/auth/time` may be blocked, or the
clock is jumping between calls; keep the server's time synced with NTP.

**Sync error `OVH has no domain ... (HTTP 404)`.** OVH does not know the domain
in this account. Usually the domain name in WHMCS has a typo, the domain lives
in another OVH account or region (see the one-account limit above), or it was
genuinely moved away. The module deliberately leaves the WHMCS status alone;
check the domain by hand and update WHMCS if it really left. A 404 in
TransferSync just means the transfer has not arrived yet.

**`The module vendor folder is missing`.** The zip was only partly copied:
unzip the whole package again.

**Connection errors or timeouts.** The WHMCS server cannot reach the OVH API
host. The client waits 10 seconds to connect and 20 seconds for a reply.

## Development

```bash
composer install --no-dev        # vendor/ lives in modules/registrars/ovhsync/vendor
bash tests/run.sh                # offline tests: WHMCS stubs + a local mock OVH API
scripts/build-zip.sh             # dist/ovhsync.zip
```

`composer.json` pins the platform to PHP 7.4.33 so dependency updates stay PHP
7.4 compatible, and turns off autoloader prepending so classes WHMCS has
already loaded (such as its own Guzzle) take precedence over the bundled copy.

`tests/run.sh` needs only the PHP CLI. It starts `tests/mock-ovh.php` with
`php -S` on a free local port, with the mock clock an hour ahead to prove the
drift correction, and the mock checks every `X-Ovh-Signature`. The tests use
placeholder keys and reserved `.example` domains only. Never commit real keys,
client domains, nameserver hostnames or module log excerpts.
