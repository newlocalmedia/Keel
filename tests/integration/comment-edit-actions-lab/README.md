# Comment edit-actions lab

Real-HTTP probes for `docs/review/probes/comment-edit-actions.md`: with comments off, `wp-admin/comment.php` must refuse the action core really runs (a POSTed `deletecomment`, `cdc`, `mac`, `dt=trash`, `dt=spam`) on a hidden comment named by `c`, and must refuse an array `c` or `comment_ID`, which core's `absint()` turns into comment 1. Editing a Note keeps working, and with comments on everything matches a baseline site.

```sh
LAB=/tmp/keel-comment-types WP=wp bash tests/integration/comment-types-lab/setup.sh
LAB=/tmp/keel-comment-types WP=wp bash tests/integration/comment-edit-actions-lab/run.sh
```

- `fixtures.php` makes this run's targets (one per request), a Note on a draft, resets comment 1 to a hidden comment, and prints an admin auth cookie and nonces.
- `requests.php` prints the requests; `run.sh` sends them through `php -S` without following redirects and records each status and whether the body holds the target's marker.
- `read.php` reads the targets back with plain SQL; `grade.php` writes `$LAB/edit-actions/results.txt`.

Each refusal row also needs the baseline to show the hole, so a lab that can't reproduce it fails rather than passes. `CELLS`, `PORT`, `LAB_SIDE`, `SETTING_OFF` and `SETTING_ON` work as in the comment-ajax lab. Two runs at once need separate `LAB` and `PORT` values.
