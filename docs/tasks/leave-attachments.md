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
