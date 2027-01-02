<?php
// 2027-01-02 tan caught: old brand-story pages still visitor-visible
// with discontinued-product copy (크림 클라우드 스퀴시 / 다종 세트),
// while the synced brand page is slug about-us (Shopify-identical).
// Choice: content-sync, not redirect. A redirect needs a persistent
// runtime hook; syncing title+content from the about-us translation
// group into the old slugs is self-contained in this script and fully
// verifiable by DB read-back hash. Old slugs keep working, old copy
// is gone. Footer links themselves are fixed separately
// (wp-footer-shopify-sync.php + lyf-fix runtime footer resolve
// about-us by slug/translation, never brand-story).
//
// 2027-01-02 VM deploy of f3107cb: preflight failed fail-closed
// (zero writes) because KO about-us (id=173) has NO JA/EN Polylang
// translations linked. This version repairs that instead of
// stopping: for JA/EN it creates about-us-ja / about-us-en with a
// faithful translation of the KO page, or links the existing page
// when that slug already exists unlinked (never duplicates, never
// steals a page from another translation group, never overwrites
// an existing page whose content is already correct), then links
// ko/ja/en via pll_set_post_language + pll_save_post_translations.
// Run order on the VM: wp-sync-korean-pages.php first (new KO brand
// sentence), then THIS script, then wp-footer-shopify-sync.php,
// then flush caches (wp cache flush + page cache) so the runtime
// footer re-resolves the JA/EN brand links.
// Run as www-data: wp --path=/var/www/wp-test eval-file wp-brand-story-redirect.php
// Idempotent. Backup: option lyf_brand_story_backup_20270102 (first
// run) + lyf_brand_story_backup_latest (every run), persisted and
// read-back verified BEFORE any write; any failure rolls back
// (created pages deleted, updated/linked pages and the translation
// group restored, old brand-story pages restored) and verifies,
// alarm + exit 1 on mismatch. Query failure is never read as
// "page absent" (last_error helpers).
if (!defined('ABSPATH')) { fwrite(STDERR, "run via wp eval-file\n"); exit(1); }

function lyf_brand_db_get_var($sql, &$err) {
    global $wpdb;
    $wpdb->last_error = '';
    $v = $wpdb->get_var($sql);
    $err = $wpdb->last_error;
    return $v;
}
function lyf_brand_db_get_row($sql, &$err) {
    global $wpdb;
    $wpdb->last_error = '';
    $v = $wpdb->get_row($sql);
    $err = $wpdb->last_error;
    return $v;
}
function lyf_brand_backup_verified($name, $value) {
    global $wpdb;
    update_option($name, $value, false);
    wp_cache_delete($name, 'options');
    wp_cache_delete('alloptions', 'options');
    $err = '';
    $raw = lyf_brand_db_get_var($wpdb->prepare(
        "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $name), $err);
    if ($err !== '' || $raw === null) return false;
    $back = maybe_unserialize($raw);
    return hash_equals(hash('sha256', serialize($back)),
                       hash('sha256', serialize($value)));
}
function lyf_brand_backup_readable($name) {
    global $wpdb;
    $err = '';
    $raw = lyf_brand_db_get_var($wpdb->prepare(
        "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $name), $err);
    if ($err !== '' || $raw === null || $raw === '') return false;
    $back = maybe_unserialize($raw);
    return $back !== false && $back !== null && $back !== array() && $back !== '';
}
// DB-confirmed page lookup by slug: returns post row, or null only
// when the DB confirms absence. Query failure sets $err.
function lyf_brand_page_row_by_slug($slug, &$err) {
    global $wpdb;
    return lyf_brand_db_get_row($wpdb->prepare(
        "SELECT ID, post_title, post_content, post_status, post_name"
        . " FROM {$wpdb->posts} WHERE post_name=%s AND post_type='page'"
        . " ORDER BY ID ASC LIMIT 1", $slug), $err);
}

// Canonical JA/EN brand pages: faithful translation of KO about-us
// (cleaned.json), same inline styles. Brand sentence per tan:
// JA 大人向けシリコンもちもち玩具ブランド /
// EN adult silicone squishy toy brand (never "slow rebound" brand).
$lyf_brand_canonical = array(
    'ja' => array(
        'slug' => 'about-us-ja',
        'title' => 'ブランドストーリー',
        'brand_sentence' => '大人向けシリコンもちもち玩具ブランド',
        'body' => '<p style="font-size:15px;line-height:1.9;color:#5C5147;margin:16px 0">'
            . '物語の中の小さな黄色い花は、日々の疲れやストレスをやさしく和らげる大人向けシリコンもちもち玩具ブランドです。'
            . 'もちもちした触感と心地よいASMRの音で、忙しい一日に小さな休息をお届けします。'
            . 'すべての製品は大人向けに作られ、くつろげる感性を中心にデザインされています。</p>' . "\n"
            . '<p style="font-size:15px;line-height:1.9;color:#5C5147">'
            . '一日の終わりに、指先から始まる小さな休息。デスクの上やベッドのそばで、短い3〜5分、押して離して体の力を抜いてみてください。</p>' . "\n"
            . '<div style="background:#EFF3E9;border:1px solid #DFE6D4;border-radius:12px;padding:16px;margin:20px 0">' . "\n"
            . '  <div style="font-size:13.5px;color:#4E6042;font-weight:700">製品のご案内</div>' . "\n"
            . '  <p style="font-size:13.5px;line-height:1.85;color:#4E5A45;margin:6px 0 0">'
            . '本ブランドのすべての製品は、満14歳以上の大人向けストレス解消用品であり、14歳未満の方は使用対象ではありません。</p>' . "\n"
            . '</div>',
    ),
    'en' => array(
        'slug' => 'about-us-en',
        'title' => 'Brand Story',
        'brand_sentence' => 'adult silicone squishy toy brand',
        'body' => '<p style="font-size:15px;line-height:1.9;color:#5C5147;margin:16px 0">'
            . 'Little Yellow Flower in the Story is an adult silicone squishy toy brand that gently soothes everyday fatigue and stress. '
            . 'Its soft, squishy feel and pleasant ASMR sounds bring a small moment of rest to a busy day. '
            . 'Every product is made for adults and designed around a comfortable, calming sensibility.</p>' . "\n"
            . '<p style="font-size:15px;line-height:1.9;color:#5C5147">'
            . 'At the end of the day, a small rest that begins at your fingertips. '
            . 'At your desk or beside your bed, press and release for a short 3-5 minutes and let the tension leave your body.</p>' . "\n"
            . '<div style="background:#EFF3E9;border:1px solid #DFE6D4;border-radius:12px;padding:16px;margin:20px 0">' . "\n"
            . '  <div style="font-size:13.5px;color:#4E6042;font-weight:700">Product information</div>' . "\n"
            . '  <p style="font-size:13.5px;line-height:1.85;color:#4E5A45;margin:6px 0 0">'
            . 'All products from this brand are stress-relief items for adults aged 14 and over; they are not intended for anyone under 14.</p>' . "\n"
            . '</div>',
    ),
);
$old_slugs = array('ko' => 'brand-story', 'ja' => 'brand-story-ja',
                   'en' => 'brand-story-en');
$old_markers = array('크림 클라우드', '다종 세트', 'Cream Cloud');
$errors = array();

// Polylang is required: without it translations cannot be linked.
foreach (array('pll_get_post_translations', 'pll_get_post_language',
               'pll_set_post_language', 'pll_save_post_translations') as $fn) {
    if (!function_exists($fn))
        $errors[] = "polylang function missing: $fn; cannot link about-us translations";
}
$ko_source = get_page_by_path('about-us');
if (!$ko_source) {
    $errors[] = 'about-us source page not found';
} else {
    if ($ko_source->post_status !== 'publish')
        $errors[] = "ko about-us id={$ko_source->ID} not published";
    if (function_exists('pll_get_post_language')) {
        $pl = pll_get_post_language($ko_source->ID);
        if ($pl !== 'ko')
            $errors[] = "ko about-us id={$ko_source->ID} polylang=" . ($pl ?: 'none') . ' mismatch';
    }
    if (strpos($ko_source->post_content, '성인용 실리콘 말랑이 브랜드') === false)
        $errors[] = 'ko about-us missing new brand sentence; run wp-sync-korean-pages.php first';
    foreach ($old_markers as $m) {
        if (strpos($ko_source->post_content, $m) !== false)
            $errors[] = "ko about-us still contains discontinued copy marker: $m";
    }
}
if ($errors) {
    foreach ($errors as $e) fwrite(STDERR, "PREFLIGHT FAIL $e\n");
    fwrite(STDERR, "PREFLIGHT FAIL no writes made\n");
    exit(1);
}
$ko_id = (int) $ko_source->ID;
$orig_group = (array) pll_get_post_translations($ko_id);
echo "SOURCE ko about-us id=$ko_id slug={$ko_source->post_name} group="
    . json_encode($orig_group) . "\n";

// Plan JA/EN repair BEFORE any write.
// action: keep (linked + content correct) | update (linked or slug
// exists, content stale) | link (slug exists unlinked, content
// correct) | create (nothing exists, DB-confirmed).
$plan = array(); $snapshot = array('about' => array(), 'old' => array());
$snapshot['about']['ko'] = array('existed' => true, 'ID' => $ko_id,
    'group' => $orig_group);
foreach (array('ja', 'en') as $lang) {
    $cfg = $lyf_brand_canonical[$lang];
    $linked_id = isset($orig_group[$lang]) ? (int) $orig_group[$lang] : 0;
    $row = null; $action = null;
    if ($linked_id) {
        $err = '';
        $row = lyf_brand_db_get_row($GLOBALS['wpdb']->prepare(
            "SELECT ID, post_title, post_content, post_status, post_name"
            . " FROM {$GLOBALS['wpdb']->posts} WHERE ID=%d AND post_type='page'",
            $linked_id), $err);
        if ($err !== '') { $errors[] = "$lang linked about-us id=$linked_id read query failed: $err"; continue; }
        if (!$row) { $errors[] = "$lang linked about-us id=$linked_id missing in DB"; continue; }
    } else {
        $err = '';
        $row = lyf_brand_page_row_by_slug($cfg['slug'], $err);
        if ($err !== '') { $errors[] = "$lang {$cfg['slug']} lookup query failed: $err"; continue; }
    }
    if (!$row) {
        $action = 'create';
        $snapshot['about'][$lang] = array('existed' => false, 'slug' => $cfg['slug']);
        echo "PLAN $lang create {$cfg['slug']} (translation missing, slug DB-confirmed absent)\n";
    } else {
        $pid = (int) $row->ID;
        if (in_array($row->post_name, $old_slugs, true)) {
            $errors[] = "$lang about-us candidate id=$pid is old slug {$row->post_name}; refusing";
            continue;
        }
        $pl = pll_get_post_language($pid);
        if ($pl && $pl !== $lang) {
            $errors[] = "$lang about-us candidate id=$pid slug={$row->post_name} polylang=$pl mismatch; refusing to relabel";
            continue;
        }
        if (!$linked_id) {
            $other = (array) pll_get_post_translations($pid);
            if (!empty($other['ko']) && (int) $other['ko'] !== $ko_id) {
                $errors[] = "$lang {$cfg['slug']} id=$pid already in another translation group ko={$other['ko']}; refusing to steal";
                continue;
            }
        }
        $content_ok = $row->post_status === 'publish'
            && strpos($row->post_content, $cfg['brand_sentence']) !== false;
        foreach ($old_markers as $m) {
            if (strpos($row->post_content, $m) !== false) $content_ok = false;
        }
        if ($linked_id && $content_ok && $pl === $lang) $action = 'keep';
        elseif ($content_ok && $pl === $lang) $action = 'link';
        else $action = 'update';
        $snapshot['about'][$lang] = array('existed' => true, 'ID' => $pid,
            'slug' => $row->post_name, 'title' => $row->post_title,
            'content' => $row->post_content, 'status' => $row->post_status,
            'language' => $pl ?: '', 'linked' => (bool) $linked_id);
        echo "PLAN $lang $action id=$pid slug={$row->post_name} status={$row->post_status}"
            . ' polylang=' . ($pl ?: 'none') . ' linked=' . ($linked_id ? 'yes' : 'no') . "\n";
    }
    $plan[$lang] = array('action' => $action,
        'id' => $row ? (int) $row->ID : 0);
}

// Old brand-story targets snapshot (absent only when DB confirms).
$targets = array();
foreach (array('ko', 'ja', 'en') as $lang) {
    $err = '';
    $row = lyf_brand_page_row_by_slug($old_slugs[$lang], $err);
    if ($err !== '') { $errors[] = "$lang {$old_slugs[$lang]} lookup query failed: $err"; continue; }
    if (!$row) {
        echo "ABSENT $lang {$old_slugs[$lang]} confirmed in DB, nothing to sync\n";
        $snapshot['old'][$lang] = array('existed' => false, 'slug' => $old_slugs[$lang]);
        continue;
    }
    $targets[$lang] = $row;
    $snapshot['old'][$lang] = array('existed' => true, 'ID' => (int) $row->ID,
        'slug' => $row->post_name, 'title' => $row->post_title,
        'content' => $row->post_content, 'status' => $row->post_status);
    echo "TARGET $lang {$old_slugs[$lang]} id={$row->ID}\n";
}
if ($errors) {
    foreach ($errors as $e) fwrite(STDERR, "PREFLIGHT FAIL $e\n");
    fwrite(STDERR, "PREFLIGHT FAIL no writes made\n");
    exit(1);
}

// Verified backup before writes.
$backup_ok = true;
if (!lyf_brand_backup_readable('lyf_brand_story_backup_20270102')) {
    $backup_ok = lyf_brand_backup_verified('lyf_brand_story_backup_20270102', $snapshot);
    if ($backup_ok) echo "BACKUP saved+verified lyf_brand_story_backup_20270102\n";
}
if ($backup_ok) {
    $backup_ok = lyf_brand_backup_verified('lyf_brand_story_backup_latest', $snapshot);
    if ($backup_ok) echo "BACKUP saved+verified lyf_brand_story_backup_latest\n";
}
if (!$backup_ok) {
    fwrite(STDERR, "BACKUP FAIL brand-story snapshot; aborting, no writes made\n");
    exit(1);
}

function lyf_brand_rollback($snapshot, $created_ids) {
    global $wpdb;
    $errors = array();
    // Delete pages this run created; DB-verify absence.
    foreach ($created_ids as $lang => $pid) {
        if (!$pid) continue;
        if (!wp_delete_post($pid, true))
            $errors[] = "rollback delete created $lang about-us id=$pid failed";
        clean_post_cache($pid);
        $err = '';
        $row = lyf_brand_db_get_var($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE ID=%d", $pid), $err);
        if ($err !== '') $errors[] = "rollback created-page absence check query failed $lang id=$pid: $err";
        elseif ($row !== null) $errors[] = "rollback created $lang about-us id=$pid still in DB";
    }
    // Restore pre-existing JA/EN about pages + language.
    foreach (array('ja', 'en') as $lang) {
        $snap = isset($snapshot['about'][$lang]) ? $snapshot['about'][$lang] : null;
        if (!$snap || empty($snap['existed'])) continue;
        $res = wp_update_post(array('ID' => $snap['ID'],
            'post_title' => $snap['title'], 'post_content' => $snap['content'],
            'post_status' => $snap['status'], 'post_name' => $snap['slug']), true);
        if (is_wp_error($res) || !$res)
            $errors[] = "rollback write failed $lang about-us id={$snap['ID']}";
        if ($snap['language'] !== '')
            pll_set_post_language($snap['ID'], $snap['language']);
        clean_post_cache($snap['ID']);
    }
    // Restore original translation group.
    $orig = isset($snapshot['about']['ko']['group'])
        ? (array) $snapshot['about']['ko']['group'] : array();
    if (empty($orig['ko']))
        $orig = array('ko' => (int) $snapshot['about']['ko']['ID']);
    pll_save_post_translations($orig);
    $now_group = (array) pll_get_post_translations((int) $snapshot['about']['ko']['ID']);
    foreach ($orig as $l => $pid) {
        if (!isset($now_group[$l]) || (int) $now_group[$l] !== (int) $pid)
            $errors[] = "rollback translation group mismatch $l expected id=$pid";
    }
    foreach (array('ja', 'en') as $lang) {
        if (!isset($orig[$lang]) && isset($now_group[$lang]))
            $errors[] = "rollback translation group still links $lang id={$now_group[$lang]}";
    }
    // Restore old brand-story pages.
    foreach ($snapshot['old'] as $lang => $snap) {
        if (empty($snap['existed'])) continue;
        $res = wp_update_post(array('ID' => $snap['ID'],
            'post_title' => $snap['title'], 'post_content' => $snap['content'],
            'post_status' => $snap['status'], 'post_name' => $snap['slug']), true);
        if (is_wp_error($res) || !$res)
            $errors[] = "rollback write failed $lang {$snap['slug']} id={$snap['ID']}";
        clean_post_cache($snap['ID']);
    }
    // DB read-back verification of everything restored.
    foreach (array('about', 'old') as $kind) {
        foreach ($snapshot[$kind] as $lang => $snap) {
            if (empty($snap['existed']) || $lang === 'ko' && $kind === 'about') continue;
            $err = '';
            $row = lyf_brand_db_get_row($wpdb->prepare(
                "SELECT post_title, post_content, post_status, post_name FROM {$wpdb->posts} WHERE ID=%d",
                $snap['ID']), $err);
            if ($err !== '') { $errors[] = "rollback readback query failed $lang {$snap['slug']}: $err"; continue; }
            if (!$row) { $errors[] = "rollback readback missing $lang {$snap['slug']} id={$snap['ID']}"; continue; }
            if ($row->post_title !== $snap['title']
                || !hash_equals(hash('sha256', $row->post_content), hash('sha256', $snap['content']))
                || $row->post_status !== $snap['status']
                || $row->post_name !== $snap['slug'])
                $errors[] = "rollback readback mismatch $lang {$snap['slug']} id={$snap['ID']}";
        }
    }
    if (function_exists('wp_cache_flush')) wp_cache_flush();
    return $errors;
}

// Apply JA/EN repair: create / update / link, then link the group.
$fail = array(); $created_ids = array(); $source_ids = array('ko' => $ko_id);
foreach (array('ja', 'en') as $lang) {
    $cfg = $lyf_brand_canonical[$lang];
    $action = $plan[$lang]['action'];
    $pid = $plan[$lang]['id'];
    if ($action === 'create') {
        $res = wp_insert_post(array('post_type' => 'page',
            'post_status' => 'publish', 'post_name' => $cfg['slug'],
            'post_title' => $cfg['title'], 'post_content' => $cfg['body']), true);
        if (is_wp_error($res) || !$res) {
            $fail[] = "create $lang {$cfg['slug']} failed: "
                . (is_wp_error($res) ? $res->get_error_message() : 'no id');
            continue;
        }
        $pid = (int) $res;
        $created_ids[$lang] = $pid;
        echo "CREATED $lang {$cfg['slug']} id=$pid title={$cfg['title']}\n";
    } elseif ($action === 'update') {
        $res = wp_update_post(array('ID' => $pid, 'post_status' => 'publish',
            'post_title' => $cfg['title'], 'post_content' => $cfg['body']), true);
        if (is_wp_error($res) || !$res) {
            $fail[] = "update $lang about-us id=$pid failed: "
                . (is_wp_error($res) ? $res->get_error_message() : 'no id');
            continue;
        }
        echo "UPDATED $lang about-us id=$pid title={$cfg['title']}\n";
    } elseif ($action === 'link') {
        echo "LINK $lang existing about-us id=$pid slug={$cfg['slug']} content already correct, not overwritten\n";
    } else {
        echo "KEEP $lang about-us id=$pid already linked with correct content, not overwritten\n";
    }
    if ($pid) {
        pll_set_post_language($pid, $lang);
        clean_post_cache($pid);
        $source_ids[$lang] = $pid;
    }
}
if (!$fail) {
    pll_save_post_translations($source_ids);
    clean_post_cache($ko_id);
    echo 'LINKED about-us translation group ' . json_encode($source_ids) . "\n";
    // Verify group + language + publish + content by DB read-back.
    $now_group = (array) pll_get_post_translations($ko_id);
    foreach (array('ko', 'ja', 'en') as $lang) {
        if (!isset($now_group[$lang]) || (int) $now_group[$lang] !== $source_ids[$lang])
            $fail[] = "verify translation group $lang unresolved after link";
    }
    foreach (array('ja', 'en') as $lang) {
        $cfg = $lyf_brand_canonical[$lang];
        $pid = $source_ids[$lang];
        if (pll_get_post_language($pid) !== $lang)
            $fail[] = "verify $lang about-us id=$pid polylang mismatch after link";
        $err = '';
        $row = lyf_brand_db_get_row($GLOBALS['wpdb']->prepare(
            "SELECT post_title, post_content, post_status, post_name FROM {$GLOBALS['wpdb']->posts} WHERE ID=%d",
            $pid), $err);
        if ($err !== '') { $fail[] = "verify $lang about-us readback query failed: $err"; continue; }
        if (!$row) { $fail[] = "verify $lang about-us id=$pid missing in DB"; continue; }
        if ($row->post_status !== 'publish')
            $fail[] = "verify $lang about-us id=$pid not published";
        if (in_array($row->post_name, $old_slugs, true))
            $fail[] = "verify $lang about-us id=$pid slug is old {$row->post_name}";
        if (strpos($row->post_content, $cfg['brand_sentence']) === false)
            $fail[] = "verify $lang about-us id=$pid missing brand sentence: {$cfg['brand_sentence']}";
        foreach ($old_markers as $m) {
            if (strpos($row->post_content, $m) !== false)
                $fail[] = "verify $lang about-us id=$pid still contains marker: $m";
        }
        if ($plan[$lang]['action'] === 'create' || $plan[$lang]['action'] === 'update') {
            if ($row->post_title !== $cfg['title']
                || !hash_equals(hash('sha256', $row->post_content), hash('sha256', $cfg['body'])))
                $fail[] = "verify $lang about-us id=$pid title/content hash != canonical";
            if ($plan[$lang]['action'] === 'create' && $row->post_name !== $cfg['slug'])
                $fail[] = "verify $lang created slug {$row->post_name} != {$cfg['slug']}";
        }
        echo "VERIFIED $lang about-us id=$pid slug={$row->post_name} title={$row->post_title}\n";
    }
}

// Sync old brand-story slugs from the (now complete) group.
$sources = array();
if (!$fail) {
    foreach (array('ko', 'ja', 'en') as $lang)
        $sources[$lang] = get_post($source_ids[$lang]);
    foreach ($targets as $lang => $old) {
        $src = $sources[$lang];
        $res = wp_update_post(array('ID' => (int) $old->ID,
            'post_title' => $src->post_title,
            'post_content' => $src->post_content), true);
        if (is_wp_error($res) || !$res) {
            $fail[] = "write failed $lang {$old_slugs[$lang]} id={$old->ID}";
            continue;
        }
        clean_post_cache((int) $old->ID);
        echo "SYNCED $lang {$old_slugs[$lang]} id={$old->ID} <- about-us id={$src->ID}\n";
    }
}
if (!$fail) {
    foreach ($targets as $lang => $old) {
        $src = $sources[$lang];
        $err = '';
        $row = lyf_brand_db_get_row($GLOBALS['wpdb']->prepare(
            "SELECT post_title, post_content, post_name FROM {$GLOBALS['wpdb']->posts} WHERE ID=%d",
            (int) $old->ID), $err);
        if ($err !== '') { $fail[] = "verify readback query failed $lang {$old_slugs[$lang]}: $err"; continue; }
        if (!$row) { $fail[] = "verify readback missing $lang {$old_slugs[$lang]} id={$old->ID}"; continue; }
        if ($row->post_title !== $src->post_title)
            $fail[] = "verify title mismatch $lang {$old_slugs[$lang]}";
        if (!hash_equals(hash('sha256', $row->post_content), hash('sha256', $src->post_content)))
            $fail[] = "verify content hash mismatch $lang {$old_slugs[$lang]}";
        if ($row->post_name !== $old_slugs[$lang])
            $fail[] = "verify slug changed $lang {$row->post_name} != {$old_slugs[$lang]}";
        foreach ($old_markers as $m) {
            if (strpos($row->post_content, $m) !== false)
                $fail[] = "verify discontinued marker still present $lang {$old_slugs[$lang]}: $m";
        }
    }
}
if ($fail) {
    foreach ($fail as $e) fwrite(STDERR, "FAIL $e\n");
    $rb_errors = lyf_brand_rollback($snapshot, $created_ids);
    if ($rb_errors) {
        foreach ($rb_errors as $e) fwrite(STDERR, "ROLLBACK FAIL ALARM $e\n");
        fwrite(STDERR, "ROLLBACK NOT VERIFIED brand pages, manual restore required\n");
    } else {
        fwrite(STDERR, "ROLLED BACK brand pages to snapshot, verified by DB read-back\n");
    }
    exit(1);
}
if (function_exists('wp_cache_flush')) wp_cache_flush();
echo 'OK about-us translation group complete ' . json_encode($source_ids)
    . '; brand-story pages synced and verified ' . count($targets)
    . "/3 targets (absent slugs DB-confirmed); flush page cache before visitor check\n";
