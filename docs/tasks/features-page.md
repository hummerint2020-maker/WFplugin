# Feature Configuration: tabs, search and a Save per section (owner, 2026-12-10)

## The problem (owner)
The Feature Configuration page has grown to 36 sections in one form with one Save:
- it is hard to find a feature;
- one Save checks and writes every section: a wrong value in one section stops all the others, saving is slow (some sections
  call outside services when switched on, e.g. WhatsApp), and a small change rewrites settings it did not touch.

## Owner's decisions (cards, 2026-12-10) — binding
- **Layout C:** tabs by topic, with a search across all features above them; a result opens its tab at that feature.
  Mockups: `docs/mockups/features-layout/` (layout-c chosen; A and B kept for reference).
- **A Save per section:** each feature saves and checks only itself. An error in one section saves nothing in that section and
  touches no other.
- **A summary on top:** how many features are on, and what needs attention (e.g. WhatsApp disconnected, offline mode stopped),
  each linking to its section.
- **When:** a separate release (3.31.184) after PR #82 (offline mode) is merged. No feature changes behaviour: only the page and
  the way it saves.

## Tabs (proposal, from the mockups)
Attendance · Requests & approvals · Schedules · The app · People & messages · Reports & AI. Each tab shows "on / total" and a red dot
when one of its features needs attention.

## To design (architect, before implementing)
- Every section's save must be gated by its own `*_present` fields: today some options are written on every Save without a check
  (e.g. tasks, recognition, presence), so a per-section post would turn them off. List each option, its section and its guard.
- Dependencies between sections (offline mode needs the Offline Screen and Corrections; schedule change needs My approvals; week
  lock permissions): a section saved alone must read the others' saved state, not the form.
- Saving a section without a page reload (fetch) or with a reload to the same tab and section (#anchor): choose; keep a no-JS path.
- Audit rows stay as today (one per changed setting).
- Golden: the Features page changes on purpose; the save action traces must write the same options for the same input.
