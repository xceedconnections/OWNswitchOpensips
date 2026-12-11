# Ownswitch Operator Guide

Practical reference for the portal options — the same material is available in the UI under **Settings → Documentation**. Every form field with a description also has a **?** popup next to its label.

Portal branding defaults to **ON Switch** (`Settings → switch_name`). Fresh installs seed vendor super-admin `xceedconnections` (see [INSTALL.md](INSTALL.md)).

## Product map

| Area | Menu | Purpose |
|---|---|---|
| Customers | Clients → Users | Billing accounts, balance, tariff assignment |
| SIP peers | Clients → SIP Users | Authentication, CLI, media, CPS/CC |
| Carriers | Routes → Providers / Trunks | Vendor gateways and dial rewrite |
| Routing | Routes → Trunk Groups | Prefix → trunk failover / LCR / ASR |
| Sell rates | Rates → Plans / Tariffs | Customer charging |
| Buy rates | Routes → Provider Rates | Carrier cost |
| CDRs | Reports → CDR | Actual / billable durations, sell, buy, margin |
| Dialer | Web-Dialer | Browser softphone (WSS on install domain) |
| System | Settings | Branding, codecs, failover, kill switch |

## Call path (short)

1. OpenSIPS authenticates the SIP user (directory OpenSIPS DB provisioning).
2. Dialplan authorises balance, tariff, DNC, CLI, CAP.
3. Trunk group builds a failover bridge to one or more trunks.
4. On hangup, OpenSIPS accounting / CDR import → rate sell + buy → ledger.

## Trunk options (summary)

| Field | Does |
|---|---|
| Host / Port / Transport | Vendor SIP endpoint |
| Auth | IP peer, REGISTER, or Invite digest |
| Add / Remove prefix | Dialled-number rewrite toward vendor |
| From user / domain | Force outbound CLI / From |
| CID add/remove / min/max | Digit CLI rewrite and length guards |
| CAP | Skip trunk when buy rate exceeds cap |
| CAP rate type | Intra-R1 / Inter-R2 for buy CAP; leave **—** when CAP is blank |
| DNC group | Block listed destinations before INVITE |
| Max call duration | `max call duration` on gateway leg |
| **Delayed Bye** | Extra seconds OpenSIPS holds BYE toward vendor |
| **Delayed Bye MCD** | Minimum connected duration for hold math |
| **Count Delayed duration in Buying** | When Delayed Bye/MCD is on, extend buy/cost on CDR when checked |
| Codecs | Gateway absolute codec string |

Full Delayed Bye wiring: [features/DELAYED-BYE.md](features/DELAYED-BYE.md). Spy/Whisper/Barge: [features/CALL-MONITOR.md](features/CALL-MONITOR.md).

## SIP user options (summary)

| Field | Does |
|---|---|
| Type (Dynamic / IP) | Digest REGISTER vs fixed IP peer |
| Allowed IP(s) | Dynamic = `dynamic`; IP mode = allowlist |
| CallerID mode / group | Outbound CLI source |
| CLI restrictions | Block listed CLIs (403) |
| Trunk group | Optional routing override |
| Media / record | Direct, relay, or record |
| CC / CPS / Max duration | Concurrent, rate, hard hangup |
| CAP | Block destinations above sell rate |
| CAP rate type | Intra-R1 / Inter-R2 for sell CAP; default on new SIP users is **—** (unset) until CAP is set |

## Billing notes

- Customer charge uses **actual** talk time (then I/S increments).
- Carrier cost uses actual unless Delayed Bye/MCD is on and “Count … Buying” is checked — then buy connected = `actual + max(0, MCD − actual) + Delayed Bye`, rated with the provider rate and I/S (e.g. 12/6 or 6/6).
- Canonical formulas: [`BILLING_RULES.md`](../BILLING_RULES.md).

## Field help in the UI

Click **?** beside any labelled field on create/edit forms (trunks, SIP users, settings, …). The popup is the authoritative short description for that control.
