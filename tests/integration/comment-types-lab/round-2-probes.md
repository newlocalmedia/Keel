# Round 2 probes: case and space variants of the visitor types

Tester: Claude (Anthropic), tester thread "Learn from Happy Prime's comment disabling"
Implementer: the builder session in thread "Fix hidden order notes and Note reactions" (not this thread)
Saw: PR #444 at 99977e8, including `includes/content.php`; the coordinator's read that `keel_defaults_is_hidden_comment_type()` compares types exactly; the builder's note that its next commit lowercases and trims types and treats any other character as hidden.

Round 1 is frozen in [`docs/review/probes/comment-types-reactions-order-notes.md`](../../../docs/review/probes/comment-types-reactions-order-notes.md). These rows add to it and run in the same pass, graded by `grade.php`.

MySQL and MariaDB compare `comment_type` under WordPress's default collation (`utf8mb4_unicode_520_ci`): case-insensitive, accent-insensitive, and blind to trailing spaces. So `type => 'Comment'` finds every ordinary comment there. SQLite compares exactly, so these rows mean most on a `DB=mysql` run.

| ID | Behaviour to prove | Role | Artefact that proves it | Expected |
| --- | --- | --- | --- | --- |
| P29 | A visitor type in another case, with trailing spaces or accents, or under an alias, finds no visitor comment | admin, anon | `get_comments()` on the published post and site-wide, list and `count`, for `type` = `Comment`, `COMMENT`, `Pingback`, `PINGBACK`, `TrackBack`, `TRACKBACK`, `comment `, `pingback `, `trackback  `, `Comments`, `PINGS`, `ALL`, `Review`, `REVIEW `, `cömment`, `Pingbäck`; each of those in `type__in` with `note`; `type` = `[PINGBACK, reaction]`; `type__in` = `[Comment, order_note]`; `type=note` with `type__in=[COMMENT]` | 0 visitor rows, count 0, no more product reviews than a plain `type=review` query returns |
| P30 | The same variants find nothing over REST | admin, anon | `GET /wp/v2/comments?type=` `Comment`, `PINGBACK`, `TrackBack`, `comment ` | no visitor rows, no leak |
| P31 | An upper-case REST route is the same route, and stays closed | admin, anon | `GET /wp/v2/COMMENTS` and `/WP/V2/Comments`, and each with `/<comment, pingback or trackback id>` | no visitor rows, no leak; single items refused |
| P32 | No write path stores a comment by naming its type in another case | anon, admin | `wp_new_comment()` with type `Comment`, `COMMENT`, `Pingback`, `TRACKBACK`, `comment `, `pingback `; `POST /wp/v2/comments` with type `Comment` and `COMMENT `; `POST /wp/v2/COMMENTS` | nothing stored |
| R3 | What happens to a row already stored with type `Comment` | admin, anon | untyped and `type=comment` `get_comments()`, `GET /wp/v2/comments/<id>`, `get_comments_number()` | REPORT, Dan decides |

Run on MariaDB:

```sh
DB=mysql MYSQL_HOST=127.0.0.1:33306 LAB=/tmp/keel-ct-mysql WP=wp CELLS="w72-hpos w69-posts" bash tests/integration/comment-types-lab/setup.sh
LAB=/tmp/keel-ct-mysql WP=wp CELLS="w72-hpos w69-posts" bash tests/integration/comment-types-lab/run.sh
```
