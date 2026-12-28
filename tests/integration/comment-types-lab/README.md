# Comment-types lab

Runs the tester probes in [`docs/review/probes/comment-types-reactions-order-notes.md`](../../../docs/review/probes/comment-types-reactions-order-notes.md)
on throwaway sites: WordPress 6.9 (WooCommerce 11.0.2) and 7.2 (WooCommerce 11.4.1), each with HPOS and with posts order storage, each as a baseline site (no Keel) and a Keel site built the same way.

```sh
LAB=/tmp/keel-comment-types WP=wp bash tests/integration/comment-types-lab/setup.sh   # build 8 sites from HEAD
LAB=/tmp/keel-comment-types WP=wp bash tests/integration/comment-types-lab/run.sh     # observe and grade; exits 1 on a FAIL
```

Needs PHP 8.3 with `pdo_sqlite`, WP-CLI, curl and unzip. `KEEL_REF` picks the
Keel commit to test (default `HEAD`; only committed code is exported), and
`CELLS` limits the run, for example `CELLS=w72-hpos`. Rebuild the sites with
`setup.sh` after each Keel change.

`observe.php` records what one site answers and decides nothing. `grade.php`
compares each Keel site with its baseline and writes `$LAB/results/results.txt`
and `results.json`: PASS, FAIL or N/A per probe and cell, REPORT for the rows
Dan decides, and the evidence for each.

Two SQLite traps the setup works around: WooCommerce's installer does not
create the HPOS tables, and its first-load install switches a new site to HPOS.
`setup.sh` creates the tables, sets the storage last and checks it took.

Builders don't edit anything in this folder or the probe file; the tester does.
See [`docs/review/probes/README.md`](../../../docs/review/probes/README.md).
