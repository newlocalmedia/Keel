# Probes: the comment screens stay closed through bulk actions, Empty Trash, conflicting IDs and the types core ignores, and the Recent Comments widget keeps its sidebar place

Tester: Claude (Anthropic), tester thread "Test Turn Comments Off for Keel matrix"
Implementer: the builder session in thread "Fix leftover comments-off gaps" (not this thread)
Saw: Keel #459 at b637c8a and aad7220 (the builder's fix for `docs/review/probes/comment-leftovers.md`), and Codex's review of it (PR #459 comment 8215409596, findings 1 to 5); core 7.2's `wp-admin/edit-comments.php` (bulk actions and `delete_all` before the list is prepared), `wp-admin/comment.php` (`editedcomment` reads the posted `comment_ID`), `WP_Comments_List_Table::prepare_items()` (drops `note`, `reaction` and `0` as type filters), `retrieve_widgets()` and `wp-admin/widgets-form-blocks.php`. No builder design for these findings was seen before these probes were written.
Independence: tester and implementer are separate sessions on the same model family, so shared blind spots are possible. These probes follow Codex's findings, and grade outcomes against a baseline site, not the mechanism. They add to `comment-leftovers.md`; they don't replace it.

## Lab fixture the probes assume

Same cells, sites, users and request rules as `comment-leftovers.md`, plus:

- **More hidden comments, one per action,** on the published post, each with its own marker text: one approved for each bulk action (approve after unapproving it, unapprove, spam, trash, delete), one already in the trash and one already in spam.
- **Odd stored types.** Three approved comments stored with `comment_type` `Comment`, ` comment ` and `cömment`, written straight to the table, as an import or another plugin can leave them.
- **A sidebar.** A lab must-use plugin registers the sidebar `lab-sidebar`. Before the run, `sidebars_widgets` puts the Recent Comments widget instance `recent-comments-2` in it, and `widget_recent-comments` holds that instance.
- **An admitted type.** "A type the plugin admits" means each `comment_type` value the plugin lets open `edit-comments.php`. The lab tries `note`, `order_note`, `reaction` and `0`, and grades only the ones the plugin site answers with 200.

## Probes

| ID | Behaviour to prove | Role | Artefact that proves it | Expected |
| --- | --- | --- | --- | --- |
| P12 | Bulk actions on the Comments screen can't change a hidden comment, whatever `comment_type` the URL names | admin | `GET edit-comments.php?comment_type=<admitted>&action=<a>&delete_comments[]=<id>` with a valid `bulk-comments` nonce, for `a` in `unapprove`, `approve`, `spam`, `trash`, `delete` (and the same with no `comment_type`) | each target's stored status is unchanged and the row still exists (baseline changes or deletes each) |
| P13 | Empty Trash and Empty Spam can't delete hidden comments | admin | `GET edit-comments.php?comment_type=<admitted>&comment_status=trash&delete_all=1&pagegen_timestamp=<later>` with a valid `bulk-comments` nonce, then the same for `spam` | the trashed and the spam comment still exist (baseline deletes both) |
| P14 | No `comment_type` value opens a list of hidden comments | admin | `GET edit-comments.php?comment_type=<t>` for `t` in `note`, `reaction`, `0`, `order_note`; and `POST edit-comments.php?comment_type=note` with `comment_type=` in the body | no leak of any hidden marker, odd stored types included |
| P15 | A save can't reach a hidden comment by making the URL's `c` and the posted `comment_ID` disagree | admin | `POST comment.php?c=<v>` with `action=editedcomment`, `comment_ID=<hidden comment>` and that comment's valid `update-comment_<id>` nonce, for `v` = the Note's ID, `0`, `abc`, and `c[]=1` | the hidden comment's content is unchanged (baseline changes it) |
| P16 | A Note can still be saved when the URL's `c` names a hidden comment | admin | `POST comment.php?c=<hidden comment>` with `action=editedcomment`, `comment_ID=<note>` and the Note's valid nonce | matches baseline: the Note's content changes |
| P17 | The Recent Comments widget keeps its sidebar place while comments are off, and after they're turned back on | admin | `sidebars_widgets` after `GET /wp-admin/widgets.php` and `GET /wp-json/wp/v2/sidebars?context=edit` with comments off, then after turning the setting off and loading `widgets.php`, then after turning it back on and loading `widgets.php` | `recent-comments-2` is in `lab-sidebar` at all three points, never in `wp_inactive_widgets` |
| P18 | No request in either probe file ends in a PHP fatal | all | the plugin site's `debug.log` lines written during the run | no `PHP Fatal error` (baseline also none) |
