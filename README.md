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
| Sync (Domain Sync task) | Expiry date from `serviceInfos.expiration`. Status `ok` → active, `expired` → expired, any other status → expiry date only, logged. WHMCS sets Next Due Date from that expiry date when **Sync Next Due Date** is on. A 404 returns an error and leaves the domain alone: it **never** marks a domain transferred away, since a 404 can mean a typo, the wrong account or an API problem |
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
2. In **Configuration > System Settings > Automation Settings**, under **Domain
   Sync Settings**, tick **Domain Sync Enabled** and **Sync Next Due Date**, and
   set the days field to `0` so Next Due Date equals the expiry date. Leave
   **Domain Sync Notify Only** unticked. Renewal invoices then go out from Next
   Due Date as before.
3. WHMCS calls Sync for a rotating batch of up to 50 Active and 50 Pending
   Registration domains plus every Pending Transfer domain, and TransferSync for
   pending transfers. Only domains whose Registrar is **OVH Sync (read-only)**
   are included. Each call makes one `/auth/time` read and one or a few signed
   `GET` calls. Errors stay in the module log and the domain is retried on the
   next run.

Try it on two or three domains first: correct them as described in [Syncing an
existing domain's expiry](#syncing-an-existing-domains-expiry), then check that
the expiry date and Next Due Date match the OVH control panel.

Keep OVH auto-renew **off** for client domains you bill through WHMCS, so OVH
never renews a domain the client has not paid for. The module reads the
setting but never changes it.

## Syncing an existing domain's expiry

A domain switched from another registrar keeps the expiry date and Next Due Date
WHMCS had before the switch until one sync runs. Correct it once, then let the
cron keep it right.

Next Due Date is WHMCS's calculation, not the module's: WHMCS documents no
next-due-date field in the Sync return and does not read one, so it derives Next
Due Date from the expiry date that Sync returns when **Sync Next Due Date** is
on. The module returns the expiry date and status from OVH.

1. **Assign the module and the status.** Open **Clients > View/Search Clients**,
   open the client, choose the **Domains** tab and the domain, set **Registrar**
   to **OVH Sync (read-only)** and **Status** to **Active**, and click **Save
   Changes**. WHMCS only calls the module assigned to the domain; a domain with
   Registrar **None** reports "Sync Not Supported by Registrar Module".
2. **Correct the dates once.** On the same page, set **Expiry Date** and **Next
   Due Date** to the expiry date in the OVH control panel, then click **Save
   Changes**. Moving Next Due Date can cause WHMCS to raise a renewal invoice on
   the next cron run (it generates invoices in advance of Next Due Date), so
   check the client's invoices afterwards.
3. **Enable the sync.** In **Configuration > System Settings > Automation
   Settings**, under **Domain Sync Settings**, tick **Domain Sync Enabled** and
   **Sync Next Due Date** and set the days field to `0` (or the lead time you
   bill at). Leave **Domain Sync Notify Only** unticked and click **Save
   Changes**.
4. **Force a run.** The next domain sync task does it; to run it now on the
   server:

   ```bash
   php -q /path/to/whmcs/crons/cron.php do --DomainStatusSync -vvv
   ```

   `do` forces the task regardless of its hourly schedule, and it processes up to
   50 Active and 50 Pending Registration domains per run, so a large portfolio
   takes several runs. The WHMCS admin domain page has no per-domain Sync button
   (its Module Commands list is fixed, and this module adds no custom button), so
   use the task above or the WHMCS MCP `sync_domain` helper, which triggers the
   same Sync for one domain.

### When the expiry stays wrong

- **Registrar** is **OVH Sync (read-only)**. A domain on another module or on
  **None** is never passed to this module.
- **Status** is **Active**, **Pending Registration** or **Pending Transfer**.
  Expired, Cancelled and Transferred Away domains are not synced.
- **Domain Sync Enabled** is ticked, **Domain Sync Notify Only** is not, and the
  task has run; **Utilities > Automation Status** and the Domain Synchronisation
  report email show each run.
- The module settings hold the **Endpoint** and the keys of the account that
  holds the domain. A 404 in the sync error or the Module Log means OVH does not
  know the domain in this account: check the spelling, or the domain is in
  another OVH account or region (see the one-account limit above). The module
  leaves such a domain unchanged.
- **Configuration > System Logs > Module Log** shows each signed `GET` and OVH's
  answer; **Debug logging** in the module settings adds the response body.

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

## Turning OVH auto-renew off (or back on)

The WHMCS registrar module is **read-only by design**: it has no setting to
change renewal at OVH, and its key is limited to `GET /domain` and
`GET /domain/*`. Auto-renew control is a separate operator CLI,
`scripts/ovh-autorenew.php`, run by hand from a shell where the repository and
its vendored `ovh/ovh` library are available. Keep the module's key read-only
and give the CLI its own write-scoped consumer key.

### Create a second consumer key for the CLI

Create a new consumer key on the same OVH application and endpoint as the
module, signed in to the OVH account that holds the domains, with these rights:

| Method | Path | Why |
|--------|------|-----|
| `GET` | `/domain/*` | read `serviceInfos` for `status` and the post-write read-back |
| `PUT` | `/domain/*/serviceInfos` | the only write route the CLI ever calls |

Grant no other method or path. The CLI refuses any write outside
`PUT /domain/{serviceName}/serviceInfos`, sends `renew` as the only field, and
refuses to write `deleteAtExpiration:true`.

Pass the credentials through the environment only, never through a committed
file or the WHMCS settings:

```bash
export OVH_APPLICATION_KEY="..."
export OVH_APPLICATION_SECRET="..."
export OVH_CONSUMER_KEY="..."
export OVH_ENDPOINT="ovh-ca"   # or ovh-eu / ovh-us
```

The CLI never prints the secret, consumer key or `X-Ovh-Signature`, and it
redacts them from errors. Domain names must be named explicitly on the command
line: there is no wildcard or account-wide sweep.

### The three renewal states

| State | `renew` block | What it means |
|-------|---------------|---------------|
| Auto | `automatic:true`, `manualPayment:false`, `deleteAtExpiration:false` | OVH renews automatically |
| Manual | `automatic:false`, `manualPayment:true`, `deleteAtExpiration:false` | OVH does not renew; renew by hand or turn auto back on |
| Deletion | `automatic:false`, `manualPayment:true`, `deleteAtExpiration:true` | **OVH deletes the domain at expiry** |

`status` reports all three and flags the deletion state as
`will be deleted at expiry`. `apply --manual` sets the Manual state;
`apply --auto` sets the Auto state. The CLI **never writes**
`deleteAtExpiration:true`; it only reports it so you can fix a domain that is
set to delete.

### Commands

```bash
# Read the expiry, renewalType and renew block (writes nothing)
php scripts/ovh-autorenew.php status example.com

# Dry run (the default): prints the current block and the exact JSON body
# that would be sent to PUT /domain/example.com/serviceInfos, writes nothing
php scripts/ovh-autorenew.php apply --manual example.com

# Send the write, then read the block back and print the result
php scripts/ovh-autorenew.php apply --apply --manual example.com

# Turn automatic renewal back on
php scripts/ovh-autorenew.php apply --apply --auto example.com

# Machine-readable output, and several domains in one run
php scripts/ovh-autorenew.php apply --apply --manual --json example.com example.org
```

The exact body sent is:

```json
{"renew":{"automatic":false,"manualPayment":true,"forced":false,"period":12,"deleteAtExpiration":false}}
```

`period` comes from the domain's `possibleRenewPeriod`, keeping the current
period when it is still valid. A domain already in the target state prints
`unchanged` and exits 0 without sending a write. Each named domain is handled
independently: one line per domain, and the exit code is non-zero when any
domain failed (including an HTTP 404, which means a typo, another account or
the wrong `OVH_ENDPOINT` region). `--json` emits one JSON array with the same
per-domain results. The human output is one line per domain, with `--dry-run`
or `--apply` choosing whether a write is sent (both together are refused).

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
bash tests/run.sh                # offline tests: module + auto-renew CLI against a local mock OVH API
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
