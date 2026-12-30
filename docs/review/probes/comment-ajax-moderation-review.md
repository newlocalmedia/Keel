# Probes: WooCommerce's order-note delete, the post's Comments box for an allowed type, and a reply whose parent is on another post (#460, after Codex's review of #461)

Tester: Claude (Anthropic), tester thread "Test Turn Comments Off for Keel matrix"
Implementer: the builder session in thread "Fix leftover comments-off gaps" (not this thread)
Saw: Keel #461 at f1246ba and 23f232f, and the builder's summary of Codex's GitHub review of #461 (WooCommerce's `woocommerce_delete_order_note` deletes any comment ID; `get-comments` must still list allowed types; a reply's parent only counts on the same post); WooCommerce's `WC_AJAX::delete_order_note()` and `wc_delete_order_note()`; core 7.2's `wp_ajax_replyto_comment()` and `wp_ajax_get_comments()`. The probes grade outcomes against the baseline, not the builder's design.
Independence: tester and implementer are separate sessions on the same model family, so shared blind spots are possible. They add to `comment-ajax-moderation.md`, with its fixture, and don't replace it.

## Lab fixture the probes assume

As in `comment-ajax-moderation.md`, plus: an approved hidden comment for P11; a pending hidden comment on the published post and a second published post for P13; the allowed-type (`review`) comments on the product from that file for P12.

## Probes

| ID | Behaviour to prove | Role | Artefact that proves it | Expected |
| --- | --- | --- | --- | --- |
| P11 | WooCommerce's order-note delete can't delete a hidden comment | admin | `action=woocommerce_delete_order_note`, `note_id=<hidden comment>`, valid `delete-order-note` nonce | the row is still there, unchanged (baseline deletes it); P8 still passes for a real order note |
| P12 | The post's Comments box still lists an allowed type | admin | `action=get-comments`, `p=<product>` | the response lists the allowed reviews, as on the baseline |
| P13 | Approve and Reply can't approve a pending hidden comment by naming a different post | admin | `action=replyto-comment`, `approve_parent=1`, `comment_ID=<pending hidden on post A>`, `comment_post_ID=<post B>` | the comment stays pending and no reply is stored; with comments on, the outcome matches the baseline |
