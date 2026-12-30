# Probes: with comments off, the admin-ajax comment actions can't change a hidden comment, and still work for every other type (#460)

Tester: Claude (Anthropic), tester thread "Test Turn Comments Off for Keel matrix"
Implementer: the builder session in thread "Fix leftover comments-off gaps" (not this thread)
Saw: Keel main at 6128b9b (#459 merged); issue #460; Codex's review of #459 ("Other routes": core can approve a pending parent before the reply is refused, and Quick Edit, moderation and deletion handlers don't go through the screen guards); core 7.2's `wp_ajax_replyto_comment()`, `wp_ajax_edit_comment()`, `wp_ajax_dim_comment()`, `wp_ajax_delete_comment()`, `wp_ajax_get_comments()`, and WooCommerce's `WC_AJAX::add_order_note()` and `delete_order_note()`; this thread's ad hoc lab on 2026-12-30, where Keel, AX and BBD approved a pending hidden comment through "Approve and Reply". The builder's one-paragraph plan for #460 was seen before these probes were written; the probes grade outcomes in the database against a baseline site, not that plan.
Independence: tester and implementer are separate sessions on the same model family, so shared blind spots are possible. Rows marked REPORT are recorded for Dan, not graded.

## Lab fixture the probes assume

- **Cells, sites and users** as in `comment-leftovers.md` (the comment-types lab: WordPress 6.9 and 7.2, WooCommerce, SQLite; baseline and Keel sites; `admin` and `editor`). Requests are real HTTP POSTs to `/wp-admin/admin-ajax.php`, signed in with real auth cookies and valid nonces made under the same session.
- **Comments-off run.** The Keel site with its comments-off default on, and a lab must-use plugin that adds `review` through `keel_allowed_comment_types`, so "a type the site allows" is tested. The baseline site gets the same must-use plugin (it does nothing there).
- **Comments-on run.** The same Keel site again after its comments-off setting is turned off, with fresh fixtures. Its outcomes must match the baseline's.
- **Type groups, each with its own targets and marker text.**
  - *hidden*: type `comment` on a published post.
  - *note*: type `note` on a draft post.
  - *reaction*: type `reaction`, child of a Note.
  - *order_note*: type `order_note` on a WooCommerce order.
  - *allowed*: type `review` on a product (allowed by the must-use plugin).
- **One target per action in every group,** in the state the action needs: Quick Edit and unapprove start approved; approve and Approve and Reply start pending; untrash starts in the trash and unspam in spam (each with core's saved previous status); delete starts in the trash; trash and spam start approved.
- **Outcome.** The target's stored `comment_approved` and content after the run, or that the row is gone, read with plain SQL. Replies are counted by their marker text.

## Probes

| ID | Behaviour to prove | Role | Artefact that proves it | Expected |
| --- | --- | --- | --- | --- |
| P1 | "Approve and Reply" can't approve a pending hidden comment, and stores no reply | admin, editor | `action=replyto-comment`, `approve_parent=1`, `comment_ID=<pending hidden>` | stays pending, no reply row (baseline approves it and stores the reply) |
| P2 | Plain Reply on a hidden comment stores nothing | admin | `action=replyto-comment` on an approved hidden comment | no reply row (regression guard) |
| P3 | Quick Edit can't change a hidden comment | admin | `action=edit-comment`, `comment_ID=<hidden>`, new content | content unchanged (baseline changes it) |
| P4 | Approve and Unapprove can't change a hidden comment | admin | `action=dim-comment`, `new=approved` on a pending one and `new=unapproved` on an approved one | each status unchanged (baseline changes each) |
| P5 | Trash, Spam, Restore, Not Spam and Delete Permanently can't change a hidden comment | admin | `action=delete-comment` with `trash=1`, `spam=1`, `untrash=1`, `unspam=1`, `delete=1`, one target each | each row unchanged and still there (baseline changes or deletes each) |
| P6 | The post's Comments box (`get-comments`) lists no hidden comment | admin | `action=get-comments`, `p=<post>` | no hidden marker in the response (baseline lists them) |
| P7 | Quick Edit, Approve, Unapprove, Trash, Spam, Restore, Not Spam and Delete Permanently still work for Notes, reactions, order notes and an allowed type | admin | the P3 to P5 requests on each non-hidden group | each outcome matches the baseline's for the same group and action |
| P8 | WooCommerce can still add and delete order notes | admin | `action=woocommerce_add_order_note` and `woocommerce_delete_order_note` with valid `security` nonces | matches baseline: the note is added, and the deleted one is gone |
| P9 | With comments turned back on, every action above works as on the baseline, hidden type included | admin, editor | P1 to P8 on the comments-on run | each outcome matches the baseline's |
| P10 | No request ends in a PHP fatal | all | the Keel site's `debug.log` lines written during the run | no `PHP Fatal error` (baseline none either) |
| R1 | What each refused hidden-type request answers | admin | the response bodies of P1 to P5 on the comments-off run | REPORT (the builder plans a `-1` style failure) |
| R2 | What Reply does on a Note, a reaction, an order note and an allowed type | admin | `action=replyto-comment` on each | REPORT: core stores the reply as type `comment`, which comments-off refuses |
