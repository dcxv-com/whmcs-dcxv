# DCXV Cloud VPS for WHMCS

Resell DCXV cloud VPS from your own WHMCS. Each WHMCS service is one cloud server on your DCXV account, paid from your DCXV balance. Your customers pay you in WHMCS. DCXV bills you.

Requirements: WHMCS 8 or newer with PHP 7.4 or newer and curl (WHMCS 7.x stops at PHP 7.3), a DCXV account with an API key, and enough balance on that account.

## Install

1. Download `dcxv-whmcs-<version>.zip` from the [latest release](https://github.com/dcxv-com/whmcs-dcxv/releases/latest) and unpack it into your WHMCS root, so the file sits at `<whmcs>/modules/servers/dcxv/dcxv.php`.
2. Open https://dcxv.com/my/api and create a key with the scopes **read**, **write** and **billing**. Add your WHMCS server's IP to the key's IP list (recommended).
3. In WHMCS, go to **System Settings > Servers > Add New Server**:
   - Module: **DCXV Cloud VPS**
   - Hostname: `dcxv.com` (leave it empty for the same)
   - Password: the API key. You can use the Access Hash field instead.
   - Click **Test Connection**.
4. Create a server group that holds this server.

### API key scopes

| Scope | Needed | Why |
|---|---|---|
| read | yes | status, OS list, price check, balance check |
| write | yes | order, suspend, power, reinstall, rDNS, console, upgrade, remove |
| billing | yes | ordering a server (Create) and Change Package spend your DCXV balance. The module never makes payments, top-ups or invoices |

A key created before scopes existed has all three scopes. Without billing, everything except Create and Change Package still works.

## Product setup

Create a product with the module **DCXV Cloud VPS** and fill in the Module Settings tab:

| Option | Meaning |
|---|---|
| Cluster | Cloud cluster id. Currently 19 and 32 (Czechia) and 16 (Portugal). The live list: `dcxv clusters`, or the DCXV order page |
| vCPU, RAM GB, Disk GB | Server size. DCXV checks each value against the cluster's limits when you order |
| IPv4 | IPv4 addresses, 1 to 5 |
| Backups | Weekly backup copies kept, 0 to 30, 0 for none |
| OS | Default OS image id. The live list: `dcxv os` |

To let customers pick a value at order time, add a **Configurable Option** with exactly the same name (`vCPU`, `RAM GB`, `Disk GB`, `IPv4`, `Backups`, `OS`, `Cluster`). Each sub-option's value is the number, for example `4|4 vCPU` or `101|Ubuntu 24.04`. When set, the configurable option overrides the product setting.

The module saves three custom fields on each service: **DCXV Server ID**, **DCXV Link** (a signature that proves the module wrote the id) and **DCXV Order Key** (a retry key). WHMCS creates them the first time a value is saved, and Create marks them Admin Only. Customers must never be able to see or edit them: check that all three are Admin Only (Products > Custom Fields), or create them yourself as admin-only text fields before the first order. **The three fields should exist, admin-only, on every DCXV product** before you upgrade a service from one product to another. The module behaves the same whether or not WHMCS carries the values over to the new product: it still finds the service's server id and order key on the old product, so Create does not order a second server, and Suspend and Terminate keep working.

The signing secret is stored in WHMCS as the setting `DcxvLinkSecret`. If it is ever lost (a restored database without it), Create and every action stop with an error naming it. To recover, put any 64-character hex value into `DcxvLinkSecret` (tblconfiguration), then press Re-link on each DCXV service.

The module refuses to act on a server id it did not save itself. To fix a broken link by hand, type the right id into **DCXV Server ID** and press **Re-link DCXV server**. The module checks that the id is a server on your account and is not saved on another WHMCS service, then signs it. The signature does not depend on the API key, so changing the key needs no Re-link.

## What each action does

| Action | WHMCS | DCXV |
|---|---|---|
| Create | Order a server | Checks the price, checks your balance can pay it, then orders. Saves the server id, the IP, the login and the root password (the password and IP appear once the VM is deployed, usually within minutes). A retry of a failed Create reuses the same order key, so it gets back the order DCXV may already have placed instead of buying a second server. A retry skips the balance check (the first try may have been charged already) |
| Suspend | Suspend | Locks the server (`client_lock`), which also shuts it down. Suspend and Unsuspend report success only when DCXV confirms the new lock state |
| Unsuspend | Unsuspend | Unlocks the server and starts it |
| Terminate | Terminate | Removes the server on DCXV. If the module suspended it, it unlocks it first, because DCXV does not remove a locked server. Unlocking starts the VM, so if the unlock or the removal fails, the module locks it again (also on a retry of a Suspended service) and the error says whether that worked |
| Change Package | Upgrade / downgrade | Changes Disk, vCPU, RAM and IPv4 to the new product's values, in that order, one at a time. A smaller disk or a different Backups value is refused before anything changes (change backups in DCXV). DCXV charges the difference for the prepaid period |
| Start / Stop / Reset | Admin buttons and client area | Power on / hard power off / hard reset. Success only when DCXV confirms (`STARTED`, `STOPPED`, `RESTARTED`) |
| Refresh from DCXV | Admin button | Copies the IP, login and root password into the service again. Fails while DCXV itself keeps the server blocked (unpaid, admin), since DCXV hides those details then |
| Re-link DCXV server | Admin button | Signs the id in **DCXV Server ID** after checking it is a server on your account |
| Reinstall OS | Client area | Reinstalls with the OS the customer picks from the live list. Erases all data, and the customer must tick a box to confirm. The root password normally stays the same. For Windows, DCXV may replace a password that fails Windows' rules: press Refresh from DCXV once the reinstall is done |
| Set rDNS | Client area | Sets the PTR of one of the server's IPv4 addresses |
| Open console | Client area | Gives a one-time console link that works for about 60 seconds |

Customers see a generic message when DCXV refuses an action. The full DCXV answer is in the WHMCS module log (System Logs > Module Log), with the API key, root passwords and console links masked.

The admin services tab shows the DCXV server id, power state, job progress, lock reason and paid-until date.

## Billing

- DCXV charges your balance the first month when the order is placed, then renews monthly from the balance. If your balance runs out, DCXV suspends your servers, and the module can no longer control them until you top up.
- Create refuses to order when your balance cannot pay the first month. If DCXV still places the order unpaid, Create checks it again (a top-up meanwhile may have paid it: then the server is kept and Create succeeds); if it is still unpaid, Create removes it and reports "balance too low, nothing ordered". If that removal fails, Create keeps the server id and reports that an unpaid order exists: terminate the service, or top up and the server deploys (DCXV charges a pending order on a top-up only within 7 days of the order).
- If Create reports "outcome unknown" (no answer, a timeout, or an API key without the write + billing scopes), the order key is kept: press Create again to get the same order back, not a second one.
- If the admin tab or an action says "an order may exist under key ...", a Create lost its answer before it saved the server id: press Create again to recover the order, or check your DCXV order list.

## Known limitations

- **Console link**: the customer must copy the link into a new tab. The DCXV console gate refuses a click from another website. The console opens on a dcxv.com page, not your own brand. There is no admin console button.
- **Suspend and the customer's own actions**: DCXV still accepts power commands on a server you suspended. The module blocks every client-area action unless the WHMCS service is Active.
- **Suspend / unsuspend timing**: DCXV refuses the same lock, unlock or power command on one server twice within about 60 seconds (`rate limit`). Wait a minute and retry.
- **DCXV limits**: at most 5 orders a minute per DCXV account (`rate limit`), and one change at a time per server and per account (`another change of this server is in progress, please retry`). Bulk provisioning should be spaced out.
- **Retry window**: DCXV keeps each order key for good, so a retry of a failed Create returns the first order however late it comes.
- **Create twice at once**: a second Create of the same service while one runs is refused. Still, do not press Create while auto-setup runs.
- **Failed retry**: if a retried Create fails with an error that says an earlier attempt may have placed an order, check your DCXV order list. If the server is there, type its id into **DCXV Server ID** and press Re-link.
- **Suspend of a server DCXV blocked for non-payment**: DCXV refuses it while its own `unpaid` block is on. Top up first; a server you suspended keeps its lock through an unpaid month.
- **Terminate under a minimum term**: DCXV refuses the removal. For a suspended service the module has already unlocked the server (which starts the VM), so it locks it again and the error says so.
- **Change Package** does not change the cluster, the OS or the backups. Disks can grow but cannot shrink. If one step fails, the steps before it stay applied, and the error lists them.
- **rDNS**: IPv4 only from the client area.
- **Reinstall OS**: the customer can pick any OS of the live DCXV catalogue, not only the one the product sells (Linux to Windows included). If you charge extra for an OS, hide the Reinstall button or watch for it.
- **Unpaid order and a top-up at the same moment**: if the DCXV balance is topped up in the split second between Create's re-read of an unpaid order and its removal, the order can be paid and then removed. Contact DCXV support for a refund.
- **Not included**: Kubernetes presets, snapshots, backup restore, ISO mounting, extra disks, root password reset, server sync / import of existing DCXV servers, usage metrics, and reseller sub-accounts.
- If a server was already removed on DCXV, Terminate fails until you clear **DCXV Server ID** and **DCXV Link** by hand. If Terminate gets no answer to the removal, it says "outcome unknown, check DCXV" and what DCXV shows now. Terminate of a service that never got a server or an order succeeds.
- If Create fails after it saved the server id, the error says "already provisioned: mark the service Active": set the service Active in WHMCS, do not run Create again.

## Support

Questions and bugs: [GitHub issues](https://github.com/dcxv-com/whmcs-dcxv/issues) or https://dcxv.com/support.

## License

MIT, see [LICENSE](LICENSE).
