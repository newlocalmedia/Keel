# Probes: the Edit Comment guard follows the action core really runs, and refuses array IDs (after Codex's review of #462)

Tester: Claude (Anthropic), tester thread "Test Turn Comments Off for Keel matrix"
Implementer: the builder session in thread "Fix leftover comments-off gaps" (not this thread)
Saw: Keel main at 194e371; Codex's review of #462 (pullrequestreview-6565284415) as the builder summarized it; core 7.2's `wp-admin/comment.php`, which turns any POST with `deletecomment` into `deletecomment`, `cdc` into `delete`, `mac` into `approve` and GET `dt=spam` or `dt=trash` into `spam` or `trash`, all acting on `absint( $_REQUEST['c'] )`, and runs `absint( $_POST['comment_ID'] )` for `editedcomment`. `absint()` of an array is 1. The builder's one-paragraph plan was seen before these probes were written; they grade outcomes against a baseline site, not that plan.
Independence: tester and implementer are separate sessions on the same model family, so shared blind spots are possible. Rows marked REPORT are recorded for Dan, not graded.

## Lab fixture the probes assume

- **Cells, sites, users and requests** as in `comment-leftovers.md`: the comment-types lab (WordPress 6.9 and 7.2, WooCommerce, SQLite), a baseline and a plugin site per cell, `admin` signed in with a real auth cookie, real HTTP requests to `wp-admin/comment.php` through `php -S`, valid nonces made under the same session.
- **Comments-off run** on the plugin site with its default on, and a **comments-on run** on the same site after the setting is turned off, with fresh fixtures. The comments-on outcomes must match the baseline's.
- **Targets, each with its own marker text:** one approved hidden comment (type `comment`) per probe request below; one pending hidden comment for `mac`; a Note on a draft; and comment ID 1, reset each run to an approved hidden comment with this run's marker (core's `absint()` of an array lands on it).
- **Leak.** A response leaks when its body holds the marker of a hidden target.
- **Outcome.** The target's stored status and content afterwards, or that its row is gone, read with plain SQL.

## Probes

| ID | Behaviour to prove | Role | Artefact that proves it | Expected |
| --- | --- | --- | --- | --- |
| P1 | A save that also posts `deletecomment` can't delete a hidden comment named by `c` | admin | `POST comment.php?c=<hidden>` with `action=editedcomment`, `comment_ID=<note>`, `deletecomment=1` and a valid `delete-comment_<hidden>` nonce; and the same with `c` in the body instead of the URL | each hidden target unchanged (baseline trashes or deletes it) |
| P2 | `dt=trash` and `dt=spam` can't show a hidden comment's confirmation | admin | `GET comment.php?action=editedcomment&dt=trash&c=<hidden>`, and `dt=spam` | no leak (baseline shows the comment) |
| P3 | `cdc` and `mac` can't show or act on a hidden comment | admin | `GET comment.php?action=cdc&c=<hidden>` and `?action=mac&c=<pending hidden>` | no leak, both unchanged |
| P4 | An array `c` can't reach comment 1 | admin | `GET comment.php?action=editcomment&c[]=<note>`; `GET comment.php?action=trashcomment&c[]=<note>` with a valid `delete-comment_1` nonce | no leak of comment 1, and comment 1 unchanged (baseline shows it, then trashes it) |
| P5 | An array `comment_ID` on a save can't reach comment 1 | admin | `POST comment.php` with `action=editedcomment`, `comment_ID[]=<note>`, a valid `update-comment_1` nonce and new content | comment 1 unchanged (baseline edits it) |
| P6 | Editing a Note still works, also with an unrelated `c` | admin | `GET comment.php?action=editcomment&c=<note>`; `POST comment.php?c=<hidden>` with `action=editedcomment`, `comment_ID=<note>`, the Note's valid nonce and new content | matches baseline: the screen shows the Note, and the save changes it |
| P7 | With comments turned back on, every request above does what it does on the baseline | admin | P1 to P6 on the comments-on run | each outcome and each leak matches the baseline's |
| P8 | No request ends in a PHP fatal | all | the plugin site's `debug.log` lines written during the run | none (baseline none either) |
| R1 | What each refused request answers | admin | the HTTP status of P1 to P5 on the comments-off run | REPORT (the builder plans 403) |
