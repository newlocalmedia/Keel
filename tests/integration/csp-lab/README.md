# Script Policy lab

Runs the tester probes in [`docs/review/probes/437-script-policy.md`](../../../docs/review/probes/437-script-policy.md)
and the round 2 probes in [`round-2-probes.md`](round-2-probes.md) on throwaway WordPress 6.8, 6.9, 7.2 and 7.2 multisite sites (SQLite, `php -S`) and in Chromium.

```sh
LAB=/tmp/keel-csp-lab WP=wp bash tests/integration/csp-lab/setup.sh   # build the cells
LAB=/tmp/keel-csp-lab WP=wp bash tests/integration/csp-lab/run.sh     # run; exits 1 on a failed probe
```

Needs PHP with `pdo_sqlite`, WP-CLI, curl, unzip, and Node with Playwright and
Chromium. Results go to `$LAB/results/results.txt` and `results.json`: PASS or
FAIL per probe and cell, REPORT for rows Dan decides, and the evidence for each.
Enforce rows run only while the build still offers Enforce.

`lab-plugin.php` is a must-use plugin with a deliberate HTML-injection bug
(`?inj=`). Never install it on a real site. `origin-router.php` serves the two
other script hosts, `cdn` on :9998 and `evil` on :9999, both with CORS so a module
script fails only for CSP.

Builders don't edit anything in this folder or the probe file; the tester does.
See [`docs/review/probes/README.md`](../../../docs/review/probes/README.md).

Round 3 (docs/review/probes/0130-script-policy-release.md, P25 to P35) runs in the same pass. P32 installs `lab-object-cache.php` plus core's `cache.php` as a temporary `wp-content/object-cache.php` in the 7.2 cell and removes it afterwards. Fixture changes in `lab-plugin.php` only reach a cell through `setup.sh`, so rebuild the cells after editing it.
