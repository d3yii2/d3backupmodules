# Company delete: what is deleted, what stays and why

Decisions behind `yii company-delete` (how it works: README, "Company delete"). The rules are in the host config;
the table names below are of irekini (`vendor/ea/app/config/component_companyBackup.php`). Another project makes
its own choices. Change this file together with the config.

## Principle

Everything of the company is deleted from the live database. The archive is the company backup
(`delSysCompany<id><Ymd>/*.zip`) and the full database backups - not rows left in the live tables. A row stays only
when another company uses it or when it can not be assigned to the company.

## Deleted, in the backup

| Data | Tables | Why it does not stay |
|---|---|---|
| Accounting firm - customer relations | `aud_client`, `aud_company`, `aud_auditor` | Not an audit log: which accounting firm serves which customer (status, contract number, dates, notes). |
| Subscription orders | `irplan_order`, `irplan_order_details` | The accounting document stays: the provider's outgoing invoice (`inv_invoice`) belongs to the provider and to its own partner card of the customer. Lost in the live system: order status, notes, unfinished and cancelled orders. |

Why these rows are not kept in the live database (decided 2026-12-29):

- `aud_client.client_company_id`, `aud_company.company_id` and `irplan_order.customer_company_id` are NOT NULL foreign
  keys to `d3c_company`: the company row would have to stay too, so most customers with an accounting firm would never
  be deleted completely.
- The accounting firm would still see an active client without data, unless the rows are also marked as deleted.
- `irplan_order.customer_invoice_id` references the customer's incoming invoice, which is deleted. The link would have
  to be cleared; `CompanyDeletePlan` does not change rows that stay.

An `aud_auditor` row stays (and the `d3c_company` row with it) when the deleted company is an accounting firm that
still has other clients.

Reconsider for `aud_*` if accounting firms need the contract history of former customers in the system.

## Deleted, not in the backup

| Table | Why |
|---|---|
| `token` | login and confirmation codes |
| `d3backup_module` | backup requests, no value after the delete |

Written without the secret values: password hashes, auth keys, social login data, mailbox secrets, QR codes, hashes of
shared file links.

## Stays

| Data | Why |
|---|---|
| `tbl_audit_trail` | the real change history; it has no company id |
| `d3pop3_actions` | mailbox reading log, a table without transactions |
| `d3c_company` row of a company that is a partner of another company | the other company's data |
| document plans and types, bank accounts and other shared rows used by another company | the other company's data |
| users with a role in another company or with a global role (e.g. `SystemAdmin`) | the account is still needed |
| label definitions without a company | common for all companies |
| attachments of partners and persons shared with another company | not in the backup either; the backup output shows their count |

## Refused

- a globally authorised company (role `Authorised`);
- a deal of another company is linked to an invoice or contract of this company: remove the link first, then create a
  new backup.

## Retention

- `delSysCompany*` directories are not removed automatically. They contain personal data: agree how long they are kept
  and delete them by hand.
- When the full database backups are rotated sooner than the data may be needed, the `delSysCompany*` directory is the
  only archive. Check this before the first real delete.
- To look something up: read `data.sql` from the zip, or load it into an **empty** database.
