## 0.13.4 (2026-12-30)

- Fixed: with comments off, the Edit Comment screen can no longer be tricked into deleting, trashing, spamming or showing a hidden comment by combining a Note's ID with extra request fields or an array-shaped comment ID.

## 0.13.3 (2026-12-30)

- Fixed: with comments off, the quick Reply, Approve and Reply, Quick Edit, Approve, Unapprove, Spam, Trash, Restore and Delete actions behind the Comments screens, and WooCommerce's order-note delete, no longer change a hidden comment when someone sends the request by hand. Notes, reactions, WooCommerce order notes and any comment type a site keeps visible work as before.
- Fixed: with comments off, the Comments and Edit Comment screens no longer open by URL for comments (Notes still open), the WordPress 7.2 comment count and comment link blocks are hidden, and the classic Recent Comments widget no longer leaves an empty heading. WooCommerce product reviews stay hidden with comments, and their Edit screens are closed too; the settings guide, the Comments help and a new Site Health note (only where WooCommerce is active) now say so and explain how to keep reviews.
- Fixed: Site Health no longer names Jetpack as a rival for random post redirects. Its callback can only keep redirects off.

## 0.13.2 (2026-12-28)

- Changed: the Script Policy setting no longer says it “blocks nothing yet.” It reports only, and whether Keel will ever offer a blocking mode is still to be decided.
- Added: the readme says Keel Defaults is not affiliated with Keel Speed & Security or KeelLayer.
- Fixed: on an installation with more than one network, deleting Keel now removes its network options from every network, not only the current one.

## 0.13.1 (2026-12-28)

- Documentation: since 0.13.0, taking `note` off the `keel_allowed_comment_types` filter no longer closes Notes, because that filter only keeps types open. To close Notes and their reactions while comments are off, add `note` and `reaction` to `keel_hidden_comment_types` and take `note` off `keel_allowed_comment_types`.
- Fixed: with the Front-End Admin Bar set to Auto-hide, a sticky header no longer leaves a blank strip above it while the toolbar is hidden. The header moves up to the top of the window, and back down when the toolbar returns.

## 0.13.0 (2026-12-28)

- Added: Script Policy, an opt-in report-only Content-Security-Policy for public pages. It blocks nothing. The browser console lists each script Keel’s policy would not allow; scripts served from this site are allowed and not reported. Off-site scripts are allowed by path and inline scripts by hash, each kept only if that script reaches the page. Pages over 1 MB, or whose policy header would pass 8 KB, get no policy, and Site Health says so. Needs WordPress 6.9.
- Fixed: with comments off, Keel hides only comments, pingbacks, trackbacks and product reviews. WordPress 7.2 Note reactions work again (adding one caused a PHP fatal error), WooCommerce order notes show again, and Export and Erase Personal Data include stored comments. Developers can change the hidden types with the `keel_hidden_comment_types` filter.
- Changed: the plugin page opens with links to the live demo, documentation, settings guide, changelog, support forum, bug tracker, and security policy, and adds short sections on Keel’s light footprint, development, translations, and its name.

## 0.12.1 (2026-12-08)

- Changed: Keel is tested up to WordPress 7.2, and in Site Health → Info, Keel’s update-check disclosure (what WordPress sends to WordPress.org when it checks for updates) now covers stable WordPress 6.4–7.2 instead of marking 7.2 “unverified,” because 7.2 sends the same update requests as 7.1.5. Pre-release versions still show as unverified.

## 0.12.0 (2026-12-03)

- Changed: with the Front-End Admin Bar set to Auto-hide, the toolbar now shows whenever the page is scrolled to the top and slides away as you scroll down. It also comes down as the pointer approaches the top of the window, before the pointer reaches the edge, and keyboard focus still reveals it anywhere. This keeps the toolbar reachable in browser full screen, where Chrome's own toolbar covers the top edge of the page.

## 0.11.0 (2026-12-01)

- Added: a Site Health check, Automatic security releases, warns when something stops WordPress from installing security releases on its own: recommended before a patch is due, critical once the site has fallen behind its release line. It names the cause, such as `WP_AUTO_UPDATE_CORE` in wp-config or the plugin, theme or must-use plugin that filters updates off, and gives hosts that manage updates themselves, such as GoDaddy, WP Engine and Pantheon, information instead of a warning. On multisite it runs on the main site only.
- Security: with Login Answers on, a failed sign-in for an account that doesn't exist now takes about as long as one for a real account, so response time no longer tells visitors which usernames and email addresses have accounts. This also evens out sign-ins through XML-RPC and login forms built on `wp_signon()`, such as WooCommerce My Account. Password reset requests still answer a little faster for accounts that don't exist.
- Changed: the Help tabs are rewritten in plain language. Settings in Detail has one line per setting, each linking to that setting in the settings guide for the version you run. The Overview explains the four switches named for something WordPress does, so that off makes Keel stop it: XML-RPC Pingbacks, XML-RPC Remote Publishing, XML-RPC Multicall and Translations. On multisite, the Login Answers check in Site Health says its result covers only the current site, because every site shares one list of accounts.
- Changed: the plugin's author is now New Local Media, and its links point to its new home, https://github.com/newlocalmedia/Keel.
- Changed: on Dashboard → Updates, the Keel update policy heading is the same size as WordPress's own headings, each row has an icon, and only the number of plugins with auto-updates off is a link.
- Fixed: with the Front-End Admin Bar set to Auto-hide, a blank strip no longer stays at the top of the page when another plugin, such as Jetpack Boost, prints WordPress's toolbar spacing late. The help, and a note on the settings screen, now say that Auto-hide can't show a toolbar someone has turned off in their profile.

