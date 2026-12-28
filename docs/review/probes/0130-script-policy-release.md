# Probes: the Script Policy release review (0.13.0)

Tester: Claude (Anthropic), tester thread "Fix Script Policy approval bypass"
Implementer: the builder thread "Build the safer Script Policy" (not this thread)
Saw: Dan's Keel 0.13.0 release review of v0.12.1..d044c16 (PR #440, 2026-12-27), verdict "release after fixes"; `includes/csp.php` on main at 6574170 (#439 merged); the readme at d044c16 and 7dae983; the lab and probes from the earlier rounds (`docs/review/probes/437-script-policy.md`, `tests/integration/csp-lab/round-2-probes.md`).
Independence: tester and implementer are separate sessions on the same model family, so shared blind spots are possible. The probes test outcomes in headers, timings, Site Health and Chromium, not a mechanism: they don't name Keel's functions, and any design that keeps the earlier rows green can pass them. Numbering continues from the first file (P1 to P24) so lab output stays unambiguous; the lab still grades P1 to P24 and R1 to R15.

## Lab fixture additions

All in `tests/integration/csp-lab/` (tester-owned; builders don't edit it). "Rewrites the page" means a `wp_template_enhancement_output_buffer` filter at priority 10, so it runs before anything at a later priority sees the finished page, the way a theme or optimization plugin would.

- `?mapswap=classic`, `?mapswap=module`, `?mapswap=template`: rewrites the page so WordPress's import map tag loses `type="importmap"` (a classic script with the same text), becomes `type="module"` with the same text, or sits inside `<template>…</template>`.
- `?inert=template`, `?inert=noscript`, `?inert=comment`: rewrites the page so the `cdn` script tag (`/lab/a.js`) and the inline `window.LAB_INLINE = 1;` tag WordPress printed sit inside `<template>…</template>`, `<noscript>…</noscript>`, or an HTML comment. A browser never runs a script in any of the three.
- `?port=443`, `?port=443rev`, `?port=80`, `?port=8443`: enqueues a script on `cdn.example.test` and a `script_loader_tag` filter rewrites its URL: `https://cdn.example.test/lab/p.js` to `https://cdn.example.test:443/lab/p.js`; the reverse; `http://cdn.example.test/lab/p.js` to `http://cdn.example.test:80/lab/p.js`; and `https://cdn.example.test/lab/p.js` to `https://cdn.example.test:8443/lab/p.js`. Chromium's requests to `cdn.example.test` are answered by the lab with `window.LAB_PORT = 1;`.
- `?big=N`: prints N KB of ordinary HTML (paragraphs, no scripts) at `wp_footer` priority 5, before the footer scripts.
- `?lab=bare&big=N`: a template that prints N KB of ordinary HTML and no `wp_head()` or `wp_footer()`, so WordPress prints no script at all.
- `?many=N`: now allows up to 10,000 inline scripts (it stopped at 2,000).
- `?ctype=quoted`: sends `Content-Type: text/html; example="a;charset=UTF-8"; charset=ISO-8859-1` on `send_headers`. `?ctype=bare` sends `Content-Type: text/html`.
- `?leaveswitched=1` (multisite): switches to site 2 at the very end of `wp_footer` and never switches back, as a buggy plugin might.
- **Persistent object cache:** a lab `object-cache.php` drop-in, installed only for P32: core's object cache, except that the `keel` group is kept in a file across requests (with expiry), as Redis or Memcached would keep it.
- **Keel's added time:** the median time to fetch a URL with the Script Policy in Report only, minus the median with it off, from 7 alternating requests each, in the same cell, after one warm-up request each.

## Probes

| ID | Behaviour to prove | Role | Artefact that proves it | Expected |
| --- | --- | --- | --- | --- |
| P25 | **An import map's modules keep their approval only while a real import map does** | anonymous | Policy sources for `?mapswap=classic`, `?mapswap=module` and `?mapswap=template`, 6.9 and 7.2; the baseline for comparison | The baseline approves `/lab/dep.js` (P13). None of the three approves `/lab/dep.js` |
| P26 | **A script inside `<template>` or `<noscript>` keeps no approval** | anonymous | Policy sources for `?inert=template`, `?inert=noscript` and `?inert=comment`, 6.9 and 7.2; the hash of the `LAB_INLINE` script's text as the baseline page prints it | For all three: no source for `/lab/a.js`, and the `LAB_INLINE` hash is not in the policy |
| P27 | **An explicit default port is the same address** | anonymous | Chromium in Report only for `?port=443`, `?port=443rev` and `?port=80`; policy sources for `?port=8443` | 443, 443rev and 80: `window.LAB_PORT` is 1 and no report names `/lab/p.js`. 8443: no source with `:8443` |
| P28 | **A page where WordPress printed no script costs almost nothing to check** | anonymous | Keel's added time for `?lab=bare&big=5000` (about 5 MB) | At most 25 ms |
| P29 | **A huge page costs a bounded amount, and gets a whole policy or none** | anonymous | Keel's added time for `?big=5000` and `?big=20000`; policy sources for each vs the baseline | Each adds at most 100 ms. Each gets either no Keel policy or exactly the baseline's sources (no approval for a script WordPress printed is lost to a cut-short check) |
| P30 | **Many inline scripts cost a bounded amount to record** | anonymous | Keel's added time for `?many=10000` | At most 250 ms |
| P31 | **A network-wide toggle clears the old overflow warning too** | super admin | `m72`: Network Policy sets Script Policy to Report only; one `?many=300` request on site 1; Network Policy turns it off, then back on; site 1's script-policy Site Health results | After the overflow, one warns (R6). After the off-and-on, none warns |
| P32 | **With a persistent object cache, a fresh overflow after off-and-on still warns** | administrator | `w72` with the lab object cache: one `?many=300` request; the site setting turned off and back on; more than 2 seconds later another `?many=300` request; script-policy Site Health results after each step | After the first request, one warns. After the off-and-on, none warns. After the second request, one warns again. R11's "at most once in a row" still holds with the cache |
| P33 | **A quoted parameter isn't read as the page's charset** | anonymous | `w72`, `?ctype=quoted&latin=1` in Chromium | No report for the `LAB_LATIN` script (no policy, or one whose hash matches what the browser reads) |
| P34 | **The charset fallback is the page's own site's** | anonymous | `m72` site 1 with `blog_charset` `ISO-8859-1`, `?ctype=bare&latin=1&leaveswitched=1` in Chromium (site 2 stays UTF-8) | No report for the `LAB_LATIN` script |
| P35 | **The readme, upgrade notice and settings guide don't overpromise** | — | The readme's Script Policy feature lines, its 0.13.0 changelog entry and upgrade notice, `docs/readme-en_CA.txt`'s same lines, and the Script Policy section of `docs/settings.md` | None says the setting reports (or lists, or catches) scripts that didn't come through, reach the page through, or get loaded or printed by WordPress. The readme's feature line and the settings guide each say scripts from this site are allowed (not reported). The settings guide doesn't say injected markup can't borrow, keep or preserve an approval, and doesn't say the reports show what a future enforcing policy would stop |

## Not covered here

Browser recovery from malformed markup beyond what the earlier rows test, concurrent overflow writes, a real Redis or Memcached server, page-cache plugins, a policy added by the web server or CDN, minifiers that change inline text, and Firefox or Safari. Timings are from a small cloud sandbox with `php -S`; they bound Keel's own work, not production request times.
