# Kermis FM management portal

A vanilla PHP portal for managing broadcast streams, channels, days, messages,
parking and push notifications. The portal uses its own MySQL database and
connects separately to the existing broadcast database; it does not create or
modify the broadcast schema.

## Requirements

- PHP 8.1 or newer with PDO MySQL, cURL, JSON and sessions enabled.
- MySQL or MariaDB, with a separate empty database for portal configuration.
- The broadcast database matching the supplied schema (`channels`, `streams`,
  `dayConfiguration`, `messages`, and `parkingData`).
- HTTPS hosting with PHP execution enabled. No build step, Composer or npm is
  required.

## Installation

1. Back up the broadcast database. Create an empty portal database and a MySQL
   user permitted to create and modify tables in it.
2. Upload the files to your PHP hosting. Make the application directory writable
   by PHP temporarily. Restrict access to the site during installation so an
   unauthorized visitor cannot run the first-use wizard.
3. Visit the site and complete the installer with the **portal** database
   credentials and an administrator account. The installer writes `config.php`
   and creates `kfp_` tables. It will not overwrite existing portal users.
4. Remove write access to the application directory after installation and
   restrict access to `config.php`, backups and database credentials. Ensure
   PHP files are executed, not served as source. Back up `config.php` securely
   along with the portal database: losing it does not reset existing users.
5. Sign in, open **Settings**, and enter the existing broadcast database
   connection. Use a separate database account restricted to the required
   tables and operations. Use a local or trusted private connection: the portal
   does not configure MySQL TLS. Configure the push endpoint if needed.
6. Create roles and users. Grant both the relevant **view** permission and the
   specific manage/live/redact/delete permission for each screen a user needs. The
   built-in Administrator role has all permissions and cannot be edited or
   deleted. Passwords must be at least 12 characters. Resetting a password
   invalidates that user's existing sessions.

The portal database stores the broadcast database password and configured API
credentials, including OAuth client secrets. Restrict database and filesystem access, use HTTPS for the portal,
and grant administrator access only to trusted staff. Administrators can
configure outbound connections. Blank credential fields retain existing values;
the accompanying checkboxes clear them. For disaster recovery, restore the
portal database and its corresponding `config.php` together.

## Operations

Each list has a search field, relevant category filters, and ascending/descending
ordering options. Search and filters combine; use **Reset filters** to restore
the default filters and order. Days default to the current year and ascending
day-name order (1, 2, ... 10). Select **All** in the Year filter to see other years.
Lists show 25 records per page, with options for 50 or 100. Use **Previous**
and **Next** to browse; filtering, searching and ordering cover the full list,
not just the current page, and reset pagination to the first page. These controls
require JavaScript; without it, all records remain visible. Pagination is
client-side: records are still loaded from the database together.

On mobile, use **Menu** to open navigation and sign-out controls. Lists become
labeled cards, and **Filters & ordering** expands the search/filter controls.
Desktop layouts retain the full navigation and tables. Filtering, sorting,
selection and modal forms work in both layouts.

Use **Add** or choose a record and press **Edit** above the list to open a
modal form. Row edit links open the same modal. Close with the close button or
Escape; keyboard focus stays inside the modal and returns to its opener on
close. Validation errors preserve the entered values for correction.

Select one or more rows and use the relevant action; the header checkbox
selects only the rows matching the current filters, across **all pages**.
Moving between pages preserves selections. Changing filters clears selections
on records that no longer match, which are excluded from bulk submissions.
Bulk actions support up to 500 records at a time.
Day configuration supports batch add, update and delete. Batch add accepts one
comma-separated day per line in the format shown in the form. Select days and
press **Update selected days** to open the batch-update modal, which changes
only filled fields. Without JavaScript, the update fields remain below the list.
Dates and times are stored as entered, without
timezone conversion. Message redaction edits the `messageText` field; sender
and contact details are not altered.
Use **Delete** on a message row/card or **Delete message** in its edit modal to
delete that message without selecting rows. Bulk deletion remains available.
Message deletion permanently removes messages, including sender
and contact details, after confirmation. Grant **View messages** and the separate
**Delete messages** permission to enable it; **Redact messages** alone does not
permit deletion. Administrators have both permissions automatically. Existing
custom roles must explicitly be granted the new delete permission.

Channel deletion is rejected by MySQL while streams or schedules reference the
channel. Resolve those references in the broadcast system first.

## Push API

Settings accepts an HTTPS endpoint, configurable authentication, an HTTP method
(POST by default, or PUT, PATCH or DELETE), and separate dotted JSON field paths
for the title and message (defaulting to `title` and `message`). For example,
`notification.title` and `notification.message` send
`{"notification":{"message":"...","title":"..."}}`. Paths must be distinct,
must not contain one another, and may share a parent object. All supported
methods send a JSON body with `Content-Type: application/json`.
A 2xx response indicates success.

The push form requires both a title of up to 200 bytes and a message of up to
4000 bytes. Blank or whitespace-only titles and messages are rejected.
Existing installations default to POST without a migration.

Administrators can select:

- **API key:** set the header name (for example `X-API-Key`) and key value.
  The value is sent exactly as entered, without an automatic prefix. Header
  names must be valid HTTP field names; transport and content headers cannot
  be overridden.
- **OAuth 2.0 (client credentials):** configure the HTTPS token endpoint,
  client ID, client secret, scope, and credential placement:
  - **Form body (default):** `grant_type=client_credentials`, `client_id`,
    `client_secret`, and `scope` are sent in an
    `application/x-www-form-urlencoded` POST.
  - **Basic header:** `grant_type=client_credentials` and `scope` remain in the
    form body; the client ID and secret are sent using HTTP Basic
    authentication. Each credential is form-encoded before the pair is
    Base64-encoded, as specified by OAuth 2.0.
  - The token endpoint must return a JSON `access_token` and `token_type` of
    `Bearer`. A fresh token is requested for each push; access tokens are not
    persisted or cached. Token errors prevent sending the notification.
- **Static authorization (Bearer):** retains the original optional static
  credential behavior. Existing installations continue using this mode without
  migration or re-entering their saved credential.
- **None:** send no authentication header.

Leave password/secret inputs blank to keep their saved values. Use the clear
checkbox to remove a secret (switch to another authentication mode first if
that secret is required). Saved keys and client secrets are never displayed in
the form. Both endpoints require HTTPS with certificates trusted by PHP/cURL;
redirects are not followed, and requests have connection and overall timeouts.

The actual Kermis FM API contract has not been supplied. This integration
supports the JSON body and authentication modes described above; endpoints
requiring extra fields, other methods or authentication need further
adaptation. Test against a non-production endpoint before sending real pushes.