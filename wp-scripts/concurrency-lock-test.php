<?php
// Concurrency lock test (VM CLI, two parallel processes). Does NOT create
// orders or touch real checkout; tests stock-group lock contention only.
// Usage (two terminals/processes at once):
//   sudo -u www-data wp --path=/var/www/wp-test eval-file concurrency-lock-test.php -- A
//   sudo -u www-data wp --path=/var/www/wp-test eval-file concurrency-lock-test.php -- B
// Expected: one prints LOCK ACQUIRED first, the other waits/retries and
// acquires only after release; both end DONE, stock values unchanged.
// True last-item checkout race still needs two browser sessions (README).
$who = $args[0] ?? '?';
$groups = function_exists('lyf_stock_groups') ? lyf_stock_groups() : [];
if (!$groups) { fwrite(STDERR, "no stock groups\n"); exit(1); }
$group = $groups[0];
$before = array_map(fn($id) => lyf_stock_raw($id, true), $group);
echo "[$who] group=" . implode(',', $group) . " stock=" . implode(',', $before) . "\n";
$t0 = microtime(true);
$owner = lyf_stock_lock_acquire($group, 10);
if (!$owner) { echo "[$who] LOCK FAILED after " . round(microtime(true)-$t0,2) . "s\n"; exit(2); }
echo "[$who] LOCK ACQUIRED after " . round(microtime(true)-$t0,2) . "s, holding 3s\n";
sleep(3);
lyf_stock_lock_release($group, $owner);
$after = array_map(fn($id) => lyf_stock_raw($id, true), $group);
echo "[$who] RELEASED stock=" . implode(',', $after) . ($before === $after ? " UNCHANGED\n" : " CHANGED!\n");
exit($before === $after ? 0 : 3);
