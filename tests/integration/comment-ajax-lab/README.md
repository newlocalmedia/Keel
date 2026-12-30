# Comment-ajax lab

Runs the tester probes in [`docs/review/probes/comment-ajax-moderation.md`](../../../docs/review/probes/comment-ajax-moderation.md) and [`comment-ajax-moderation-review.md`](../../../docs/review/probes/comment-ajax-moderation-review.md) (#460): the admin-ajax comment actions (Reply and Approve and Reply, Quick Edit, Approve and Unapprove, Trash, Spam, Restore, Not Spam, Delete Permanently, the post's Comments box, and WooCommerce's order-note add and delete) with comments off and on.

It reuses the sites that [`comment-types-lab/setup.sh`](../comment-types-lab/setup.sh) builds:

```sh
LAB=/tmp/keel-comment-types WP=wp CELLS="w72-hpos w69-posts" bash tests/integration/comment-types-lab/setup.sh
LAB=/tmp/keel-comment-types WP=wp CELLS="w72-hpos w69-posts" bash tests/integration/comment-ajax-lab/run.sh   # exits 1 on a FAIL
```

For each cell, `run.sh` runs the baseline site, then the plugin site with comments off, then the plugin site again with comments turned on (`SETTING_OFF`), and turns the setting back on (`SETTING_ON`). A lab must-use plugin (`ALLOW_REVIEW`) lets `review` through, so an allowed type is tested. `fixtures.php` makes one target per action and type group, `requests.php` lists the POSTs, `read.php` reads the outcomes with plain SQL, and `grade.php` compares them with the baseline and writes `$LAB/ajax/results.txt`. A row fails when an observation is missing or a request got no answer or a 5xx.

Builders don't edit anything in this folder or the probe file; the tester does.
