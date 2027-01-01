<?php
/**
 * LYF cart drawer trash/zero sync — SUPERSEDED 2027-01-01.
 * Drawer quantity/trash is now handled once, by data-key, in
 * wp-mu-plugins/lyf-cart-drawer.php (server-rendered trash button)
 * + lyf-quantity.php (single ajax handler, per-key busy dedupe).
 * This snippet intentionally registers nothing: its old Store-API
 * handler matched drawer rows by product-name heuristics and raced
 * the mu-plugin handler (double updates, wrong line on duplicate
 * names). Disable/delete snippet #8 on deploy; importing this inert
 * version is also safe.
 */
