Keel 0.13.3 was prepared but never published. Codex found two gaps in its Edit Comment guard after it merged, so 0.13.4 ships everything in 0.13.3 plus that fix. The 0.13.3 changes: with comments off, the admin-ajax Reply, Approve and Reply, Quick Edit and moderation actions no longer change a hidden comment (#461); the Comments and Edit Comment screens, the WordPress 7.2 comment count and comment link blocks, and the empty Recent Comments widget stay closed, and WooCommerce product reviews are documented (#459); Site Health no longer names Jetpack as a rival for random redirects (#458).

No settings change. Saved settings carry over, and nothing new is sent off the site.

**Upgrade notice:** Carries all of 0.13.3, which was not published. With comments off, hidden comments stay closed on every comment screen and to hand-sent requests, while Notes and WooCommerce order notes keep working. Saved settings carry over.

## Changelog

**0.13.4**

* Fixed: with comments off, the Edit Comment screen can no longer be tricked into deleting, trashing, spamming or showing a hidden comment by combining a Note’s ID with extra request fields or an array-shaped comment ID.

**0.13.3** (not published separately; ships in 0.13.4)

* Fixed: with comments off, the quick Reply, Approve and Reply, Quick Edit, Approve, Unapprove, Spam, Trash, Restore and Delete actions behind the Comments screens, and WooCommerce’s order-note delete, no longer change a hidden comment when someone sends the request by hand. Notes, reactions, WooCommerce order notes and any comment type a site keeps visible work as before.
* Fixed: with comments off, the Comments and Edit Comment screens no longer open by URL for comments (Notes still open), the WordPress 7.2 comment count and comment link blocks are hidden, and the classic Recent Comments widget no longer leaves an empty heading. WooCommerce product reviews stay hidden with comments, and their Edit screens are closed too; the settings guide, the Comments help and a new Site Health note (only where WooCommerce is active) now say so and explain how to keep reviews.
* Fixed: Site Health no longer names Jetpack as a rival for random post redirects. Its callback can only keep redirects off.

Requires WordPress 6.4+ and PHP 8.1+, tested up to WordPress 7.2.

Download `keel.zip` below to install by hand, or update from **Plugins** in wp-admin. `SHA256SUMS` verifies that exact zip.

## Pull requests

* Don't name Jetpack as a rival for random post redirects (#458)
* Close the comment screens, two 7.2 blocks and the Recent Comments widget when comments are off (#459)
* Refuse admin-ajax reply, Quick Edit and moderation for hidden comments when comments are off (#461)
* Release 0.13.3 (#462)
* Release 0.13.4 (#463)
* Follow core's effective action and refuse array IDs on the Edit Comment screen when comments are off (#464)

**Full diff:** https://github.com/newlocalmedia/Keel/compare/v0.13.2...v0.13.4
