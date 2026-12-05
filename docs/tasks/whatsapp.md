# WhatsApp: notifications and approvals

## Owner's request (2026-12-05)
"I want to add an unlimited WhatsApp message API, so some notifications reach me on WhatsApp, and so I can approve some requests."

## Owner's decisions (cards, 2026-12-05) — binding
| # | Decision |
|---|---|
| 1 | **Provider: an unofficial WhatsApp gateway the owner names** (not Meta's Cloud API). The owner was told the risks: the number can be banned at any time, messages pass through a third party, buttons and signed replies are not guaranteed. The app and My approvals keep working whatever happens to WhatsApp. |
| 2 | **Everyone** may receive WhatsApp messages: each person opts in and confirms their own number. |
| 3 | **Notifications and approvals in one release.** Approvals from WhatsApp: leave (and leave cancellation), attendance corrections, shift swaps. |
| 4 | Off by default; nothing changes for the current company until it is turned on (standing rule). |

## Open (waiting for the owner)
- The gateway's name and API documentation: how to send, whether it has buttons, and whether its webhook calls are signed or carry a shared secret. Without a way to know a reply came from the gateway, approving from WhatsApp is weak; the design must say what protects it then.
