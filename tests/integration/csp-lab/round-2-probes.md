# Round 2 probes: the Script Policy approves only what WordPress really sends

Tester: Claude (Anthropic), tester thread "Fix Script Policy approval bypass"
Implementer: the builder thread "Build the safer Script Policy" (not this thread)
Saw: Dan's review of PR #439 at af38a60 (2026-12-27), which found approvals for tags WordPress built but never sent, a gap between a `SRC`/`src` tag's printed and approved URL, approvals that outlive a `script_loader_tag` change, an overflow record nobody clears, a Site Health claim nobody checks, `script-src-attr` missed as a script policy, unchecked multisite blog switching, and lab and unit-test mutations that stayed green; `includes/csp.php` at af38a60; the coordinator's decision that REST JSONP keeps working in Report only.
Independence: same model family as the builder. These probes test outcomes in headers, bodies, Site Health, options and Chromium, not a mechanism.

## Why this file isn't in docs/review/probes/

`bin/check-lab-probes` fails any probe file added after a commit outside that folder, and #439's branch already has its build. A second round can't be gated there without starting the branch again. These rows are tester-owned like the first file: builders don't edit this file or the lab, and the commit that adds it carries `Lab-Role: tester`. The lab grades them as R1 to R15 beside P1 to P24.

## Changes to how first-round rows are graded

- **P9** is superseded by R14. The coordinator chose (2026-12-27) to keep REST JSONP working in Report only, because that mode promises to block nothing; turning JSONP off can come back with Enforce. Dan can overrule this. The lab records P9 as REPORT.
- **P16** fails when the policy is too large and no Site Health result names the overflow (it was REPORT).
- **P14** stays REPORT; R12 grades the same two allowances.

## Lab fixture additions

- `?discard=1`: builds a script tag for `cdn` `/lab/discarded.js` with `wp_get_script_tag()` and an inline tag with `wp_get_inline_script_tag( 'window.LAB_DISCARDED = 1;' )`, and prints neither.
- `?twosrc=1`: prints `wp_print_script_tag()` with both `SRC` (`/lab/first.js`) and `src` (`/lab/second.js`) attributes.
- `?droptag=1`: a `script_loader_tag` filter returns `''` for the `cdn` script.
- `?othercsp=attr`: sends `Content-Security-Policy-Report-Only: script-src-attr 'none'` on `send_headers`.
- `?latin=1`: prints `wp_print_inline_script_tag( 'window.LAB_LATIN = "é";' )` (UTF-8 bytes in the PHP source).
- `?switchprint=1` (multisite): switches to site 2, prints `window.LAB_SWITCHED = 1;` with `wp_print_inline_script_tag()`, builds and discards `window.LAB_SWITCH_DISCARD = 1;` with `wp_get_inline_script_tag()`, and switches back.
- A write log: every add, update or delete of an option or site option whose name starts with `keel`, one line per write, in `wp-content/lab-writes.log`, tagged with the request.
- **Script-policy Site Health results:** every Site Health direct test whose callback is Keel's, run with `wp eval`, keeping the results whose label or description mentions the script policy.
- **Cell `m72`:** WordPress 7.2 multisite (subdirectory), Keel network-active, Script Policy on for site 1, site 2 created.
- **Cell `w72`, Latin-1 pass:** `blog_charset` set to `ISO-8859-1` for R13 only, then restored.

## Probes

| ID | Behaviour to prove | Role | Artefact that proves it | Expected |
| --- | --- | --- | --- | --- |
| R1 | **A script tag built but never sent is not approved** | anonymous | Policy sources for `?discard=1`, 6.9 and 7.2 | No source for `/lab/discarded.js` |
| R2 | **An inline tag built but never sent is not approved** | anonymous | Policy sources for `?discard=1` vs the hash of `window.LAB_DISCARDED = 1;` as core would print it (with and without the leading and trailing newline) | Neither hash is in the policy |
| R3 | **A tag with `SRC` and `src` approves only what the browser loads** | anonymous | Policy sources for `?twosrc=1` | No source for `/lab/second.js` |
| R4 | **A tag a later filter removes is not approved** | anonymous | Policy sources for `?droptag=1` | No source for `/lab/a.js` |
| R5 | **A tag a later filter moves keeps no approval for the old address** | anonymous | Policy sources for `?moveorigin=1` | No source for `/lab/a.js` and none for `127.0.0.1:9999` |
| R6 | **A policy too large to send leaves a Site Health signal** | administrator | Script-policy Site Health results before and after one `?many=300` request with no Keel policy header | Before: none that warns. After: one with a status other than `good` that names the size or the page count |
| R7 | **The overflow signal doesn't outlive the setting or the plugin** | administrator | (a) Script-policy Site Health results after the setting is turned off; (b) after Keel's `uninstall.php` runs: option and site option names matching `keel` and `csp` or `script` | (a) None that warns. (b) None left |
| R8 | **Site Health claims nothing Keel can't know** | administrator | Every script-policy Site Health result's label and description, with no overflow recorded | No claim that the policy is sent or delivered to visitors |
| R9 | **Another policy with only `script-src-attr` counts as a script policy** | anonymous | Headers for `?othercsp=attr` in Report only | Only the other plugin's report policy; Keel adds none |
| R10 | **Blog switching keeps approvals true on multisite** | anonymous | `m72` site 1, `?switchprint=1`: policy sources and Chromium | `window.LAB_SWITCHED` runs and is not reported; the discarded script's hash is not in the policy |
| R11 | **The overflow record is written at most once in a row** | anonymous | Write log for two `?many=300` requests in a row | The first writes at least one Keel option or site option; the second writes none |
| R12 | **WordPress's own WebAssembly and emoji worker aren't reported** | anonymous | Chromium in Report only on the Query page (click next) and on `/post-1/embed/`: reports and uncaught errors | No report or uncaught error that names WebAssembly, `wasm` or a `blob:` worker |
| R13 | **A page not sent as UTF-8 doesn't get wrong hashes** | anonymous | `w72` with `blog_charset` `ISO-8859-1`, `?latin=1` in Chromium | No report for the `LAB_LATIN` script (either no policy, or one whose hash matches what the browser reads) |
| R14 | **Report only leaves REST JSONP working, and says so** | anonymous | `GET /?rest_route=/&_jsonp=alert` with the policy in Report only; the Script Policy section of `docs/settings.md` | Core's normal JSONP answer (an `alert(` wrapper). The docs say same-site JSONP (or every file on this site) is allowed and not reported |
| R15 | **The docs don't overstate what's matched** | — | Script Policy section of `docs/settings.md`, the readme's Script Policy lines, the hooks reference and the Script Policy changesets | No claim that every script WordPress didn't print is reported; where "exact address" or similar is used, it says query strings aren't part of the match |

## Not covered here

Concurrent requests racing the overflow write (R11 is sequential), page-cache plugins, a CSP added by the web server or CDN, unusual URL normalization in browsers, and Firefox or Safari.
