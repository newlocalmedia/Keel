# Comment-leftovers lab

Runs the tester probes in [`docs/review/probes/comment-leftovers.md`](../../../docs/review/probes/comment-leftovers.md) and [`comment-leftovers-review.md`](../../../docs/review/probes/comment-leftovers-review.md): the comment admin screens, WordPress 7.2's post comments count and link blocks, and the classic Recent Comments widget, with comments off.

It reuses the sites that [`comment-types-lab/setup.sh`](../comment-types-lab/setup.sh) builds, one baseline and one Keel site per cell:

```sh
LAB=/tmp/keel-comment-types WP=wp CELLS="w72-hpos w69-posts" bash tests/integration/comment-types-lab/setup.sh
LAB=/tmp/keel-comment-types WP=wp CELLS="w72-hpos w69-posts" bash tests/integration/comment-leftovers-lab/run.sh   # exits 1 on a FAIL
```

`run.sh` serves each site with `php -S` on 127.0.0.1 (from `PORT`, default 9530) and signs in `admin` and `editor` with real auth cookies, so the admin-screen rows go through WordPress as a browser would. `fixtures.php` makes fresh fixtures with a run marker, `read.php` reads the database with plain SQL and renders the blocks and widget, and `grade.php` compares each Keel site with its baseline and writes `$LAB/leftovers/results.txt`. A row fails when a request it needs is missing, got no answer or a 5xx, or redirected back into a comment screen. `grade-selftest.php` then breaks one cell's observations one way at a time and checks that each broken row fails; `run.sh` exits 1 if it doesn't. P17 turns comments off and on again with `SETTING_OFF` and `SETTING_ON` (PHP for `wp eval`; Keel's defaults are built in). Rebuild the sites after each Keel change; only committed code is exported.

Builders don't edit anything in this folder or the probe file; the tester does.
