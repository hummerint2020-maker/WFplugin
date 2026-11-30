# Leave attachments (a medical report for sick leave)

Status: owner's decisions recorded; design next (read-only architect).

## Owner's request (2026-11-30)
"عايزين في sick leave يبقى في امكانيه لرفع attachment صوره يقدر المدير يشوفها قبل ما يوافق"
(sick leave should allow uploading an attachment, a photo, that the manager can see before approving).

## Owner's decisions (cards, 2026-11-30)
| # | Question | Answer |
|---|---|---|
| 1 | Which leave types | **A setting per leave type**, turned on for Sick leave (and any other type later). |
| 2 | Required? | **Configurable per type:** no attachments, optional, or required. |
| 3 | Who sees the files | **The employee who sent it, everyone on the request's approval path, and HR** (a permission). Nobody else. |
| 4 | Files | **A photo (JPG, PNG or HEIC from the camera or gallery) or a PDF, up to 3 files, 10 MB each.** |
| 5 | Adding later | **Yes, while the request is pending:** the employee can add or remove files until a decision; after approval or rejection they are locked. |
| 6 | Keeping | **Deleted after a period:** files are deleted automatically after a number of months set by the administrator; the request stays (the design proposes the default). |

## Constraints (every feature)
- Switchable and off by default: with it off, nothing changes for the current company.
- HTML mockups before the UI.
- Files are private: stored with the plugin's private files (`includes/trait-private-files.php`), never at a public URL, served only after a permission check, and audited.

## Design (read-only architect, 2026-11-30)

> Based on the owner's decisions 1–6, the house constraints (off by default, private files, audited) and the code as of 3.31.172. Product questions are in §14 and are not settled here. Mockups come before any UI (`docs/mockups/leave-attachments/`).

### 1. Data model and upgrade path
- **Options** (`src/Settings/Options.php`, group `features`, autoload=false):
  - `ews_feature_leave_files` (bool, default off) is the switch.
  - `ews_leave_files` (grouped) is read through the pure `src/Settings/LeaveFileSettings.php::config()` → `{types:{<type_id>:'optional'|'required'}, retention_months:int}`.
  - A type that isn't listed means no files. Keys left at their defaults are not stored.
  - The per-type rule lives in this option, not as a column on `ews_leave_types`. A column would mean an ALTER and a schema bump for every site even with the feature off; types are only deactivated, never deleted, so ids stay valid.
  - Limits are fixed by the owner's decision 4: `LeaveFileRules::MAX_FILES=3`, `MAX_BYTES=10 MB`.
- **New table `{prefix}ews_leave_files`**, created only when the switch is turned on:
  - Columns: `id, leave_request_id, employee_id, file_key VARCHAR(40), kind VARCHAR(8), orig_name VARCHAR(190), size, has_thumb, uploaded_by, uploaded_at, deleted_at NULL, deleted_by NULL, deleted_why VARCHAR(12) NULL`.
  - `file_key` is 32 random characters plus the extension.
  - `kind` is jpeg, png, heic or pdf, taken from sniffing the file, never from the client.
  - `deleted_why` is employee, retention or uninstall.
  - Keys: `leave_live(leave_request_id,deleted_at)`, `purge(deleted_at,uploaded_at)`.
  - A deleted file keeps its row as a tombstone, so the card can say "deleted after N months".
- **Upgrade:** no `ews_schema_target()` bump.
  - `ensure_leave_files_schema()` (dbDelta) runs when the switch is turned on in `features_save()`, which also calls `ensure_roles_permissions()` the first time.
  - Reads return empty while the table is missing.
  - The table goes into the `uninstall.php` drop list and the `leave` module in `modules.json`.

### 2. Files and functions
- **Pure (unit-tested):**
  - `src/Leave/LeaveFileRules.php`:
    - `sniff()`: JPEG, PNG, PDF (`%PDF-` in the first 1 KB), and HEIC/HEIF (`ftyp` brands). Anything else is refused, including SVG, WebP, GIF and HTML.
    - `checkAdd()`: `type_off|not_pending|locked|count|size|kind|pixels`.
    - `checkRemove()`: refuses to remove the last file of a required type.
    - `checkCreate()`: `files_required`.
    - `purgeCutoff()`, `displayName()` (e.g. `leave-123-1.jpg`) and `stripJpegMeta()`.
  - `src/Settings/LeaveFileSettings.php`: `config()` and `fromTypePost()`. Retention months come from a list, e.g. 3/6/12/24/36.
- **Store:** `src/Leave/Data/LeaveFileStore.php` + `WordPressLeaveFileStore.php`.
  - Methods: `liveFor`, `liveForMany` (one query for lists), `countLive`, `insert`, `markDeleted`.
  - `purgeBatch(cutoff, limit)` joins `ews_leave_requests`: requests that are not Pending, with `end_date < cutoff`.
- **Controller:** `includes/trait-leave-files.php` (leave module).
  - `leave_files_on()` and `leave_file_rule($type)`; the rule is always `none` while the switch is off.
  - `leave_files_stage()` validates the uploads, moves them to `private_files_dir('workforce-one-leave-files')` and hardens them. A shutdown callback deletes staged files that were never committed.
  - `leave_files_commit()` runs inside the leave transaction.
  - admin-post handlers:
    - `ews_leave_file_add` and `ews_leave_file_remove`: nonce, owner, transaction + `leave_lock_row`, re-check, write, audit, redirect.
    - `ews_leave_file` (view, `size=thumb`): `auth_redirect`, nonce per file, `leave_file_can_view`, a key regex, `private_files_path`, `Download::private`. It returns 404 when off.
  - `leave_files_for_card()`, `leave_files_purge()`, `leave_files_url()`.
  - The actions are registered in `src/Leave/Hooks.php` and always registered (the house pattern); each handler checks the switch.
- **Approvals API (new):** `approval_on_path($workflow,$entity_type,$id,$uid)` over `ApprovalReads::stepsOf()`.
  - It counts any non-skipped step's approver, acted_by or escalated_from, and the user of `for_employee_id`.
  - The pure helper is `ApprovalReads::userOnPath()`.
- **Existing code touched** (every touch guarded by `leave_files_on()`):
  - `leave_request_create()`:
    - `checkCreate` after `RequestRules::check`, then stage the files, pass them into `leave_request_create_locked()`, and commit after `leave_insert_request()`;
    - a friendly `files_too_big` when the request is larger than `post_max_size`, checked before the nonce, because PHP empties `$_POST`.
  - `leave_approval_card()`: `files` and `files_missing`.
  - `leave_my_requests()` / `leave_my_request_item()`: `files`, `files_editable` and `files_room` (one query a page).
  - `trait-leave-view.php`: manager rows and the employee's own list.
  - `templates/app/new-request.php`, `leave.php`: `enctype` and the field, plus `data-files` on the type options. Only when the switch is on.
  - `templates/app/approvals.php`: a tiles strip after `.wfo-apv-meta`, seen before the buttons, and a warn pill "No file attached".
  - My requests (leave item): tiles with ×, and an "Add a file" form.
  - Requests Hub (`admin_request_rows()`, `templates/admin/requests.php`): a "Files" line in Details.
  - Leave type admin (`admin_leave_type_save()`, `templates/admin/leaves.php`): a "Files" select. A form without the field keeps the saved value.
  - Features: a card with the switch and the retention months; written and audited only on a change.
  - Permissions: a new cap `ews_view_leave_files`, given to `ews_administrator`, hidden on the Roles page while off (Q3).
  - Private files: the folder is added to `private_files_move_legacy()`, the exposed-files notice, and the `SiteScope::nginxRule()` list (plus the missing `letters`).
  - Pending notification text: "· N files attached". Files never go into pushes or emails.
  - `privacy_cleanup_cron()` calls `leave_files_purge()` when the table exists. No new cron hook.
  - `Download::private()`, `uninstall.php`, `assets/js/leave-files.js` (enqueued only when on).

### 3. Upload flow in the app
- **The field** shows when the type's rule is not none and toggles with the type. Labels: "Medical report or other file (optional|required)" and "Photo or PDF · up to 3 files · 10 MB each".
- **Two buttons:**
  - "Take a photo" (`accept="image/*" capture="environment"`);
  - "Choose a file" (`accept="image/*,application/pdf" multiple`, with no capture, so the gallery, Files and Drive all show).
  - Chosen files show as removable chips. JS limits the count and size; the server checks both again.
- **HEIC:**
  - iOS Safari usually converts HEIC to JPEG on upload. A HEIC still arrives from the Files app, from AirDrop, or from some versions of Chrome on iOS.
  - Only Safari shows HEIC in `<img>`.
  - On the server: convert to JPEG when the image editor supports `image/heic` (Imagick with libheif). Otherwise keep the file as it is, as a "HEIC photo" download tile with no thumbnail (T1).
- **Client downscale (progressive):**
  - Images the browser can draw go through a canvas: at most 2000 px, JPEG quality 0.85.
  - This gets under `post_max_size`, uploads faster, and drops EXIF early.
  - The server never relies on it (T2).
- **Adding later:** a pending request shows tiles with ×, and "Add a file" while fewer than 3 are live. Each add or remove is a separate POST.

### 4. Locking
- Add and remove are allowed only while the leave is Pending, and only for the request's own employee.
- Each runs under `leave_lock_row()` in a transaction. A decision updates `status='Pending'` conditionally, so the two serialise, and a late add gets "already decided".
- After Approved, Rejected or Cancelled the files are locked. A cancellation or leave return doesn't touch them.
- Multi-level: open question Q4. The proposal is: add until the final decision; remove only until the first level acts.
- Removing the last file of a required type is refused ("Add the new file first").

### 5. What the approver sees
- **My approvals card:** up to 3 tiles above Approve and Reject.
  - An image is a 72 px thumbnail (a 360 px `_t` copy) that opens the existing `data-wfo-photo` viewer.
  - A PDF is an icon with the name and size.
  - A HEIC kept as is is a download tile.
  - A deleted file is a grey "Deleted after N months" tile.
  - A required type with no file gets a warn pill.
- **Leave page manager rows:** the same partial, `templates/app/leave-files.php`.
- **Requests Hub:** "File 1 · File 2" links that open in a new tab.
- **Notifications:** the count only.

### 6. Serving
- **Who can view** (`leave_file_can_view`), any of:
  1. the request's employee;
  2. `manage_options` (the admin fallback, since an admin can decide any leave in the Hub);
  3. the HR cap `ews_view_leave_files` (Q3);
  4. `approval_can_act()` on the open level (a substitute now, or a manager who is away);
  5. `approval_on_path()` (past and next levels, escalated-from);
  6. a leave without levels (or leave approvals off) and `can('ews_manage_settings')`, which is today's legacy "who decides". That means every EWS Manager (Q6).
- **The response:**
  - no public URL: `admin-post.php?action=ews_leave_file&id=…&_wpnonce=…`, with a nonce per file;
  - a key regex `/^[A-Za-z0-9]{32}(_t)?\.(jpg|png|heic|pdf)$/`;
  - Content-Type from the sniffed kind, never SVG;
  - headers: `nosniff`, `Cache-Control: private, no-store`, `Content-Security-Policy: sandbox; default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'`;
  - inline for JPEG, PNG and PDF (downloads are ignored in the installed app on phones), attachment for HEIC;
  - the file name is `displayName()`, plus `filename*=UTF-8''` with the original name;
  - if a device test shows the sandbox breaks the PDF viewer, PDFs fall back to attachment (T3).

### 7. Image hardening
- **JPEG and PNG:**
  - `getimagesize()` must succeed, at most 40 megapixels (against decompression bombs);
  - re-encode with `wp_get_image_editor`: `maybe_exif_rotate()`, at most 2400 px, quality 85;
  - with Imagick, strip metadata explicitly (GD never writes EXIF);
  - with no image library, `stripJpegMeta()` drops APP1 and APP13, and PNG text and `eXIf` chunks are dropped.
- **HEIC:** converted (§3), or kept as is.
- **PDF:** kept as is; only the magic bytes and the size are checked.
- **Thumbnails:** `_t` copies made on the first view.

### 8. Storage and deletion
- **Folder:** `private_files_dir('workforce-one-leave-files')`, with `.htaccess`, `web.config` and `index.php`. `WFO_PRIVATE_DIR` is honoured, and each site of a network has its own folder.
- **Names:** `wp_generate_password(32,false)` plus the extension. The original name is never used on disk.
- **Retention:** `leave_files_purge()` runs in the daily privacy cleanup.
  - It covers requests that are not Pending, N months after the leave's `end_date` (Q2).
  - It works in batches of 200, at most 10 a run.
  - It removes the file and its `_t`, writes the tombstone, and one audit row a run.
  - It runs whenever the table exists, **even with the switch off** (T4).
- **Request delete:** leave requests are never deleted, so there's nothing to hook.
- **Uninstall:** removes the folder and the table.
- **Switch off:** the files are kept but nothing shows them, the endpoint returns 404, and retention keeps running.

### 9. Audit rows
- `leave_file_added`, `leave_file_removed`, `leave_files_purged`, `leave_files_feature_update`.
- `leave_type_update` gains "· files optional|required".
- `leave_file_viewed`: once per user, file and day (a transient). Thumbnails are not audited.

### 10. Off by default
- **When off:** no table, no option write, no cap on the Roles page, no enctype or field or `data-files`.
  - Cards, My requests, the Hub, Leaves and notification texts are byte-identical.
  - The handlers refuse.
  - The privacy cron's check uses the option `ews_leave_files_table=1`, written when the table is created, so it runs no query.
- **Golden:** only `ews31-features` changes. `hooks_added` gains `admin_post_ews_leave_file_add`, `_remove` and `admin_post_ews_leave_file`.

### 11. Edge cases
- **Rule changes:**
  - none → required: pending requests aren't blocked; the card shows "No file attached" (Q5);
  - required → none: existing files stay visible, and adding is hidden.
- **Multi-day leave:** one set of files per request. Balance, payroll and holidays are untouched.
- **Auto-approved at creation:** the files are saved and locked at once.
- **A failed transaction** (overlap, balance, lock): the staged files are deleted, with no orphans.
- **One bad file of 3:** the whole create is refused.
- **Two tabs:** serialised by the row lock, so never more than 3 files.
- **Deactivated employee:** the files stay, under the same rules.
- **An admin's own leave:** viewable as the owner.
- **Admin-recorded leave:** no files in this release (Q7).
- **A changed `WFO_PRIVATE_DIR`:** `private_files_path()` handles it as before.

### 12. Tests
- **Unit** (`tests/unit/LeaveFilesTest.php`):
  - `sniff` for each type, plus SVG, HTML, a JPEG+script polyglot and an empty file;
  - `checkAdd` / `checkRemove` / `checkCreate`, `purgeCutoff` (month ends, leap year), `displayName`, `stripJpegMeta` (GPS removed);
  - the settings clamps, `ApprovalReads::userOnPath`, `OptionsTest`.
- **E2E** (`tests/e2e_leave_files.py`, with a mu file faking `is_uploaded_file`):
  - off: pages unchanged and the endpoints refuse;
  - on:
    - 0, 1 or 3 files, on optional and required types; a 4th file, an 11 MB file, an over-`post_max_size` request, and the wrong kind (SVG, WebP, a renamed HTML) are refused;
    - add and remove while pending, refused after a decision or a withdrawal, and the last required file can't be removed;
    - viewing allowed: the employee, levels 1 and 2, a substitute, a manager who is away, an admin, the HR cap, legacy managers;
    - viewing refused: another employee, another department, a logged-out user;
    - the headers, EXIF/GPS removed, retention (decided requests only, past the cutoff, a tombstone and an audit row, also when the switch is off), no orphans, uninstall.
  - Update `e2e_private_files.py`, `e2e_leave_requests.py`, `e2e_my_approvals.py` and `e2e_admin_requests.py`.
- **Browser** (`leave_files_browser.js`, at 390×844, 360×800 and 1280):
  - the field toggles with the type, the buttons, chips, limit messages and the downscale;
  - the approvals tiles show before the buttons, the viewer works, the PDF opens, and RTL is right.
- **Manual:** a real iPhone and Android, in the browser and the installed app.
- **Checks:** golden, phpstan, phpcs, modules, layers, translations.

### 13. Risks
1. **Medical data.** Missing an access rule shows up as a "can't see" bug, and too broad a rule (legacy `ews_manage_settings` = every EWS Manager) is a leak (Q3, Q6).
2. **Nginx without the deny rule:** a leaked 32-character name can be opened directly. This is an existing, documented risk, now covering medical files (Q8).
3. **HEIC kept as is** keeps its GPS and can't be previewed on most devices.
4. **PDFs with scripts:** mitigated by the sandbox CSP and nosniff; needs a device test.
5. **Host upload limits:** the UI shows `min(10 MB, ini)`, and the downscale helps.
6. **Re-encoding cost:** limited by the pixel cap and `wp_raise_memory_limit('image')`.
7. **Retention while off:** a deliberate exception that deletes only data the feature created.

### 14. Open questions for the owner
1. Default retention months (proposal: 12, choices 3/6/12/24/36).
2. When retention counts from: the leave's last day (proposal), the decision, or the upload.
3. HR permission: a new "See leave attachments" given to the EWS Administrator (proposal), or an existing cap.
4. Multi-level: after level 1 approves, can the employee still add or remove files? (Proposal: add yes, remove no.)
5. A type made required later: are pending requests without a file blocked, or only marked (proposal)?
6. Leaves without levels: do all Manage Settings holders (EWS Managers) see the files, or only admins and HR?
7. May HR attach files to a leave they record on the Leaves page?
8. Should the switch refuse to turn on while private files can be opened by a direct link?
9. Is the employee told when retention deletes their files? (Proposal: no; a note on the request.)
10. Exports: does the Hub report or CSV show a count only (proposal)?
11. Should a "Sick Leave" type be set to optional automatically when the switch is first turned on?
12. Mobile API: add the attachment endpoints in a later API phase (proposal), or now?

### Technical points (architect's recommendation)
- **T1:** convert HEIC when the server can, and keep it as is otherwise.
- **T2:** client downscale as a progressive enhancement.
- **T3:** PDFs inline under the sandbox CSP, falling back to attachment if a device test fails.
- **T4:** retention keeps running while the switch is off.
- **T5:** the actions are always registered, and the handlers check the switch.

## Owner's answers to the open questions (cards, 2026-11-30) — binding
| # | Answer |
|---|---|
| Q1 | Default retention **12 months** (choices 3/6/12/24/36). |
| Q2 | Counted from the **leave's last day**. |
| Q3 | A **new permission** "See leave attachments" (`ews_view_leave_files`), given to EWS Administrator by default. |
| Q4 | After level 1 acts: the employee may **add, not remove** (until the final decision). |
| Q5 | A type made required later: pending requests are **only marked** "No file attached"; approval is not blocked. |
| Q6 | Leaves without levels: **only administrators and the HR permission** see the files (rule 6 of §6 is dropped; EWS Managers still decide but do not see files unless they have the permission). |
| Q7 | No files on leaves HR records on the Leaves page in this release. |
| Q8 | The switch **refuses to turn on** while private files can be opened by direct link. |
| Q9 | No notification on deletion; the request shows a note. |
| Q10 | Hub report/CSV: **a count only**. |
| Q11 | No automatic preset; the admin chooses per type (the Features card says so). |
| Q12 | Mobile API: in a **later API phase**. |

## Implementation (3.31.174) — where the code differs from the design
- **PDFs are served without the CSP sandbox** (T3, decided in code): a `sandbox` header stops Chrome's own PDF viewer. A PDF is sent
  as HR letters send theirs:
  - inline, with `nosniff`;
  - its type read from its bytes;
  - `no-store`.

  Photos get the sandbox. `Download::privateFile()`.
- **A PDF must start with `%PDF-`** (as `LetterRules::isPdf`), not merely contain it within the first KB: text with `%PDF-` inside
  is not taken for one.
- **HEIC from Android**: the main brand may be the generic `mif1` with `heic` among the other brands. That is accepted. AVIF says
  `mif1` too but never a HEIC brand, so it is refused (unit-tested).
- **Rule 6 of §6 dropped** (owner Q6): a leave without approval levels is opened by administrators and "See leave attachments"
  only.
- **Adding or removing files is on My requests only**. The old Leave page shows the files on the manager's rows and takes files
  with a new request, but has no add or remove.
- **Leave cancellations' cards show no files.** Neither do leaves HR records on the Leaves page (owner Q7).
- **The table is made while the Features form is checked**, so a failure saves nothing; `ews_leave_files_table` tells the daily
  cleanup a table exists.
- **The cleanup runs inside `privacy_cleanup_cron()`**: no new cron hook.
- **Files sent with a type that takes none are ignored**, not refused: the field was hidden.
- **Mobile API**: not in this release (owner Q12).

## Review (read-only, 3.31.174)
Fixed:
1. **CONFIRMED.** The table's key was named `purge`, a reserved word in MySQL 8, so the table could not be made. It is now `purge_due`.
2. **CONFIRMED.** A logged-out person opening a file link got a bare 400. `admin_post_nopriv_ews_leave_file` now sends them to the login page.
3. **CONFIRMED (privacy).** The uploaded file name was shown to people who may not open the file, such as an EWS Manager on a leave without levels. They now see "File 1".
4. **PLAUSIBLE.** A HEIC was decoded with no size check. Its size is now read without decoding it (Imagick `pingImage`) and refused above 40 megapixels, and `wp_raise_memory_limit('image')` was added.
5. **PLAUSIBLE.** An emoji in a file name could fail the save on an older utf8mb3 table. 4-byte characters are now dropped from the name.
6. **CONFIRMED.** A Features save refused by another field could still make the table. The leave attachments check now runs last.
7. **PLAUSIBLE.** Pressing Send while a photo was still being made smaller now waits for it. Without JavaScript the field is shown when the first type takes files.
8. The uploaded name is now sent in `filename*` (§6). The e2e also covers WebP and the headers.

Not fixed, with the reason:
- **Removing a file at the very moment level 1 approves** (PLAUSIBLE, low). Fixing it means locking the leave row in the decision handler, which every leave decision uses with the feature off too. It is left for the owner.
- **Escalated twice, the first person loses access** (`escalated_from` keeps the last one). Accepted: they still see it if they decided a level.
- **The API's account lists the new permission while off** (as the AI permissions did). Harmless: every handler checks the switch.
- **HR has a link only while a leave waits** (the Requests Hub). This is a question for the owner.

## Owner, 2026-11-30 (after testing the review): HR sees the files of decided leaves too
- **Where**: a new wp-admin page, Workforce One → "Leave attachments", shown only to "See leave attachments" (and site administrators),
  only while the feature is on. The Requests Hub is for site administrators only, so HR could not reach the links there.
- **What**: every leave that has files, waiting and decided; files deleted by retention show "Deleted". Filters: employee and month.

## Owner, 2026-11-30: photos load only when tapped
No thumbnail is loaded with the page: a photo tile is a "Show" button that opens the photo over the page (the existing viewer), so a list of requests loads no medical images. The thumbnail code (`size=thumb`) was removed.

## Owner, 2026-11-30: the HR page is a tab of the Leaves page
Leaves → "Leave attachments", next to Types and balances (and Back at work, Changed leave days, Company holidays when on). Its page (`ews31-leave-files`) shows the Leaves tab bar. HR with "See leave attachments" but not Manage Settings cannot open the Leaves page, so for them alone it stays a tab of its own in the Requests section of the menu (`leave_files_alone`).
