<?php
// 2027-01-02 tan: WP footer identical to Shopify footer menu.
// Shopify footer (GraphQL verified 2027-01-02):
// 브랜드 소개 / 배송 · 교환 · 반품 안내 / 안전 및 관리 안내 /
// 자주 묻는 질문 / 이용약관 / 개인정보 처리방침 / 사업자 정보 / 지식재산권
// GPT f7532a3 P1-2 fix: preflight ALL 24 footer page IDs (exist +
// publish + Polylang language matches the menu language when Polylang
// is active) and resolve menu languages BEFORE deleting anything;
// created IP pages get Polylang language + translation group; full
// menu snapshot (title/url/object/type/position) backed up, and any
// rebuild failure restores the snapshot instead of leaving a partial
// or empty footer. Exit code reflects result.
// Run as www-data: wp --path=/var/www/wp-test eval-file wp-footer-shopify-sync.php
// Idempotent. Menu backup: option lyf_footer_backup_20270102 (first
// run) + lyf_footer_backup_latest (every run, full snapshot).
if (!defined('ABSPATH')) { fwrite(STDERR, "run via wp eval-file\n"); exit(1); }

$ip_pages = array(
    'ko' => array(
        'slug' => 'intellectual-property-rights',
        'title' => '지식재산권 안내',
        'body' => '<p>별도 표시가 없는 한 이 웹사이트의 원본 콘텐츠(문구, 제품 사진, 영상, 디자인 등)에 대한 권리는 이야기 속 작은 노란꽃 또는 정당한 권리자에게 있습니다. 사전 서면 허가 없이 복제, 배포, 상업적 이용을 할 수 없습니다.</p><p>권리 침해가 의심되는 경우 주문 정보와 근거 자료를 첨부하여 support@littleyellowflower.com 으로 연락해 주세요. 확인 후 영업일 이내에 답변드리겠습니다.</p>',
    ),
    'ja' => array(
        'slug' => 'intellectual-property-rights-ja',
        'title' => '知的財産権について',
        'body' => '<p>別途表示がない限り、本ウェブサイトのオリジナルコンテンツ（文言、製品写真、動画、デザイン等）に関する権利は、이야기 속 작은 노란꽃または正当な権利者に帰属します。事前の書面による許可なく、複製、配布、商業的利用はできません。</p><p>権利侵害が疑われる場合は、注文情報と根拠資料を添えて support@littleyellowflower.com までご連絡ください。確認後、営業日以内に回答いたします。</p>',
    ),
    'en' => array(
        'slug' => 'intellectual-property-rights-en',
        'title' => 'Intellectual Property',
        'body' => '<p>Unless otherwise indicated, the rights to the original content on this website (text, product photos, videos, designs, etc.) belong to 이야기 속 작은 노란꽃 or the legitimate rights holder. Reproduction, distribution, or commercial use without prior written permission is not allowed.</p><p>If you suspect an infringement, please contact support@littleyellowflower.com with your order information and supporting materials. We will reply within one business day after review.</p>',
    ),
);

// GPT 65c2e91 P1-1/P2-3/P2-8: backups persisted + read-back verified
// before writes; IP page create/publish is transactional (snapshot
// first, rolled back on any later failure); Polylang language must
// be explicitly set and equal to the menu language (empty = fail);
// menu snapshot carries full item metadata for faithful restore.
// GPT 362709e P2-2: a null/empty result can mean "no row" OR "query
// failed". Every direct DB read goes through these helpers: clear
// $wpdb->last_error before the query, report it after; callers must
// treat a non-empty error as failure, never as absence.
function lyf_footer_db_get_var($sql, &$err) {
    global $wpdb;
    $wpdb->last_error = '';
    $v = $wpdb->get_var($sql);
    $err = $wpdb->last_error;
    return $v;
}
function lyf_footer_db_get_row($sql, &$err) {
    global $wpdb;
    $wpdb->last_error = '';
    $v = $wpdb->get_row($sql);
    $err = $wpdb->last_error;
    return $v;
}
function lyf_footer_db_get_results($sql, &$err) {
    global $wpdb;
    $wpdb->last_error = '';
    $v = $wpdb->get_results($sql);
    $err = $wpdb->last_error;
    return $v;
}
function lyf_footer_backup_verified($name, $value) {
    global $wpdb;
    update_option($name, $value, false);
    wp_cache_delete($name, 'options');
    wp_cache_delete('alloptions', 'options');
    $err = '';
    $raw = lyf_footer_db_get_var($wpdb->prepare(
        "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $name), $err);
    if ($err !== '' || $raw === null) return false;
    $back = maybe_unserialize($raw);
    return hash_equals(hash('sha256', serialize($back)),
                       hash('sha256', serialize($value)));
}
function lyf_footer_backup_readable($name) {
    global $wpdb;
    $err = '';
    $raw = lyf_footer_db_get_var($wpdb->prepare(
        "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $name), $err);
    if ($err !== '' || $raw === null || $raw === '') return false;
    $back = maybe_unserialize($raw);
    return $back !== false && $back !== null && $back !== array() && $back !== '';
}

// Snapshot IP pages BEFORE touching them (absent pages recorded too).
$ip_snapshot = array(); $ip_ids = array(); $errors = array();
foreach ($ip_pages as $lang => $cfg) {
    $page = get_page_by_path($cfg['slug']);
    if ($page) {
        $ip_ids[$lang] = (int) $page->ID;
        $ip_snapshot[$lang] = array('existed' => true, 'ID' => (int) $page->ID,
            'title' => $page->post_title, 'content' => $page->post_content,
            'status' => $page->post_status,
            'pll_lang' => function_exists('pll_get_post_language')
                ? pll_get_post_language($page->ID) : null,
            'pll_translations' => function_exists('pll_get_post_translations')
                ? pll_get_post_translations($page->ID) : null);
    } else {
        $ip_snapshot[$lang] = array('existed' => false, 'slug' => $cfg['slug']);
    }
}
if (!lyf_footer_backup_verified('lyf_footer_ip_backup_latest', $ip_snapshot)) {
    fwrite(STDERR, "BACKUP FAIL lyf_footer_ip_backup_latest; aborting, no writes made\n");
    exit(1);
}
echo "BACKUP saved+verified lyf_footer_ip_backup_latest\n";

function lyf_footer_rollback_ip($ip_pages, $ip_snapshot, $ip_ids) {
    $errors = array();
    foreach ($ip_pages as $lang => $cfg) {
        $snap = $ip_snapshot[$lang];
        if (!$snap['existed']) {
            if (!empty($ip_ids[$lang])) {
                if (!wp_delete_post($ip_ids[$lang], true)) {
                    $errors[] = "rollback write failed delete created IP {$cfg['slug']} id={$ip_ids[$lang]}";
                }
                echo "ROLLBACK IP deleted created {$cfg['slug']} id={$ip_ids[$lang]}\n";
            }
        } else {
            $res = wp_update_post(array('ID' => $snap['ID'], 'post_title' => $snap['title'],
                'post_content' => $snap['content'], 'post_status' => $snap['status']), true);
            if (is_wp_error($res)) {
                $errors[] = "rollback write failed restore IP {$cfg['slug']}: " . $res->get_error_message();
            }
            if (function_exists('pll_set_post_language') && $snap['pll_lang']) {
                pll_set_post_language($snap['ID'], $snap['pll_lang']);
            }
            if (function_exists('pll_save_post_translations')) {
                if (is_array($snap['pll_translations']) && $snap['pll_translations']) {
                    pll_save_post_translations($snap['pll_translations']);
                } else {
                    // Originally ungrouped: clear any group created this run.
                    pll_save_post_translations(array($lang => $snap['ID']));
                }
            }
            echo "ROLLBACK IP restored {$cfg['slug']} id={$snap['ID']}\n";
        }
    }
    return $errors;
}

// GPT c8fda98 P2: rollback is only "restored" once caches are
// cleared, rows are re-read directly from DB, and every item
// matches the original snapshot. Menu item IDs legitimately change
// on restore, so parent links are compared through the snapshot
// item order (parent must point at the restored row occupying the
// original parent's position); all other fields compare exactly.
function lyf_footer_verify_ip_rollback($ip_pages, $ip_snapshot, $ip_ids) {
    global $wpdb;
    $errors = array(); $checked = 0;
    foreach ($ip_pages as $lang => $cfg) {
        $snap = $ip_snapshot[$lang];
        if (!$snap['existed']) {
            if (!empty($ip_ids[$lang])) {
                clean_post_cache($ip_ids[$lang]);
                wp_cache_delete($ip_ids[$lang], 'posts');
                $err = '';
                $gone = lyf_footer_db_get_var($wpdb->prepare(
                    "SELECT ID FROM {$wpdb->posts} WHERE ID=%d", $ip_ids[$lang]), $err);
                if ($err !== '') $errors[] = "IP {$cfg['slug']} absence check query failed after rollback: $err";
                elseif ($gone !== null) $errors[] = "IP {$cfg['slug']} created id={$ip_ids[$lang]} still in DB after rollback";
            }
            $err = '';
            $slug_row = lyf_footer_db_get_var($wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_name=%s AND post_type='page' AND post_status NOT IN ('trash','auto-draft')",
                $cfg['slug']), $err);
            if ($err !== '') $errors[] = "IP {$cfg['slug']} slug absence check query failed after rollback: $err";
            elseif ($slug_row !== null) $errors[] = "IP {$cfg['slug']} slug still present id=$slug_row after rollback (originally absent)";
            $checked++;
            continue;
        }
        clean_post_cache($snap['ID']);
        wp_cache_delete($snap['ID'], 'posts');
        $err = '';
        $row = lyf_footer_db_get_row($wpdb->prepare(
            "SELECT ID,post_title,post_content,post_status,post_name,post_type FROM {$wpdb->posts} WHERE ID=%d",
            $snap['ID']), $err);
        if ($err !== '') { $errors[] = "IP {$cfg['slug']} id={$snap['ID']} readback query failed after rollback: $err"; $checked++; continue; }
        if (!$row) { $errors[] = "IP {$cfg['slug']} id={$snap['ID']} missing in DB after rollback"; $checked++; continue; }
        if ($row->post_title !== $snap['title']) $errors[] = "IP {$cfg['slug']} title mismatch after rollback";
        if (!hash_equals(hash('sha256', $row->post_content), hash('sha256', $snap['content'])))
            $errors[] = "IP {$cfg['slug']} content hash mismatch after rollback";
        if ($row->post_status !== $snap['status']) $errors[] = "IP {$cfg['slug']} status mismatch after rollback";
        if ($row->post_name !== $cfg['slug']) $errors[] = "IP {$cfg['slug']} slug mismatch after rollback";
        if ($row->post_type !== 'page') $errors[] = "IP {$cfg['slug']} post_type mismatch after rollback";
        if (function_exists('pll_get_post_language')) {
            $pl = pll_get_post_language($snap['ID']);
            $pl = $pl ? $pl : null;
            $orig_pl = !empty($snap['pll_lang']) ? $snap['pll_lang'] : null;
            if ($pl !== $orig_pl) $errors[] = "IP {$cfg['slug']} polylang language mismatch after rollback";
        }
        if (function_exists('pll_get_post_translations')) {
            $now_tr = pll_get_post_translations($snap['ID']);
            $now_tr = is_array($now_tr) ? array_map('intval', $now_tr) : array();
            $orig_tr = (is_array($snap['pll_translations']) && $snap['pll_translations'])
                ? array_map('intval', $snap['pll_translations'])
                : array($lang => (int) $snap['ID']);
            ksort($now_tr); ksort($orig_tr);
            if ($now_tr !== $orig_tr) $errors[] = "IP {$cfg['slug']} polylang translations mismatch after rollback";
        }
        $checked++;
    }
    return array($checked, $errors);
}
function lyf_footer_verify_menu_rollback($mid, $items) {
    global $wpdb;
    $errors = array();
    if (function_exists('clean_term_cache')) clean_term_cache($mid, 'nav_menu');
    wp_cache_delete($mid, 'terms');
    $err = '';
    $rows = lyf_footer_db_get_results($wpdb->prepare(
        "SELECT p.ID,p.post_title,p.post_excerpt,p.post_content,p.menu_order,p.post_parent,p.post_status"
        . " FROM {$wpdb->posts} p"
        . " INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id=p.ID"
        . " INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id=tr.term_taxonomy_id"
        . " WHERE tt.term_id=%d AND tt.taxonomy='nav_menu' AND p.post_type='nav_menu_item'"
        . " ORDER BY p.menu_order ASC, p.ID ASC", $mid), $err);
    if ($err !== '') {
        $errors[] = "menu $mid items readback query failed after rollback: $err";
        return array(0, $errors);
    }
    $rows = (array) $rows;
    $expected = array_values((array) $items);
    usort($expected, function ($a, $b) {
        $pa = isset($a['position']) ? (int) $a['position'] : 0;
        $pb = isset($b['position']) ? (int) $b['position'] : 0;
        if ($pa !== $pb) return $pa < $pb ? -1 : 1;
        $ia = isset($a['item_id']) ? (int) $a['item_id'] : 0;
        $ib = isset($b['item_id']) ? (int) $b['item_id'] : 0;
        return $ia === $ib ? 0 : ($ia < $ib ? -1 : 1);
    });
    if (count($rows) !== count($expected)) {
        $errors[] = "menu $mid item count mismatch after rollback: DB=" . count($rows)
            . " snapshot=" . count($expected);
        return array(count($rows), $errors);
    }
    // Original item_id -> index, for parent comparison via position.
    $orig_index = array();
    foreach ($expected as $i => $it) {
        if (!empty($it['item_id'])) $orig_index[(int) $it['item_id']] = $i;
    }
    foreach ($expected as $i => $it) {
        $row = $rows[$i];
        clean_post_cache($row->ID);
        $meta = array();
        $err = '';
        $meta_rows = lyf_footer_db_get_results($wpdb->prepare(
            "SELECT meta_key,meta_value FROM {$wpdb->postmeta} WHERE post_id=%d", $row->ID), $err);
        if ($err !== '') {
            $errors[] = "menu $mid item[$i] meta readback query failed after rollback: $err";
            continue;
        }
        foreach ((array) $meta_rows as $m) {
            $meta[$m->meta_key] = $m->meta_value;
        }
        $label = "menu $mid item[$i] {$it['title']}";
        if ($row->post_title !== $it['title']) $errors[] = "$label title mismatch after rollback";
        if ((int) $row->menu_order !== (int) $it['position']) $errors[] = "$label position mismatch after rollback";
        if ($row->post_excerpt !== (isset($it['attr_title']) ? $it['attr_title'] : ''))
            $errors[] = "$label attr_title mismatch after rollback";
        if ($row->post_content !== (isset($it['description']) ? $it['description'] : ''))
            $errors[] = "$label description mismatch after rollback";
        $mtype = isset($meta['_menu_item_type']) ? $meta['_menu_item_type'] : '';
        $mobject = isset($meta['_menu_item_object']) ? $meta['_menu_item_object'] : '';
        $moid = isset($meta['_menu_item_object_id']) ? (int) $meta['_menu_item_object_id'] : 0;
        if ($row->post_status !== 'publish') $errors[] = "$label status mismatch after rollback";
        if ($mtype !== $it['type']) $errors[] = "$label type mismatch after rollback";
        if ($mobject !== $it['object']) $errors[] = "$label object mismatch after rollback";
        // Custom links carry no meaningful object_id (WP may rewrite
        // it); their url below is the exact-compared field instead.
        if ($it['type'] !== 'custom' && $moid !== (int) $it['object_id'])
            $errors[] = "$label object_id mismatch after rollback";
        if ($it['type'] === 'custom') {
            $murl = isset($meta['_menu_item_url']) ? $meta['_menu_item_url'] : '';
            if ($murl !== $it['url']) $errors[] = "$label url mismatch after rollback";
        }
        $mtarget = isset($meta['_menu_item_target']) ? $meta['_menu_item_target'] : '';
        if ($mtarget !== (isset($it['target']) ? $it['target'] : ''))
            $errors[] = "$label target mismatch after rollback";
        $mxfn = isset($meta['_menu_item_xfn']) ? $meta['_menu_item_xfn'] : '';
        if ($mxfn !== (isset($it['xfn']) ? $it['xfn'] : ''))
            $errors[] = "$label xfn mismatch after rollback";
        $mclasses = isset($meta['_menu_item_classes']) ? maybe_unserialize($meta['_menu_item_classes']) : array();
        $mclasses = array_values(array_filter(array_map('strval', (array) $mclasses), 'strlen'));
        $oclasses = array_values(array_filter(array_map('strval',
            isset($it['classes']) ? (array) $it['classes'] : array()), 'strlen'));
        if ($mclasses !== $oclasses) $errors[] = "$label classes mismatch after rollback";
        $orig_parent = isset($it['parent']) ? (int) $it['parent'] : 0;
        $meta_parent = isset($meta['_menu_item_menu_item_parent'])
            ? (int) $meta['_menu_item_menu_item_parent'] : 0;
        if ($orig_parent === 0) {
            if ($meta_parent !== 0) $errors[] = "$label parent mismatch after rollback (expected top-level)";
        } elseif (!isset($orig_index[$orig_parent])) {
            $errors[] = "$label parent id=$orig_parent not in snapshot, cannot verify";
        } elseif ($meta_parent !== (int) $rows[$orig_index[$orig_parent]]->ID) {
            $errors[] = "$label parent mismatch after rollback";
        }
        if ((int) $row->post_parent !== $meta_parent)
            $errors[] = "$label post_parent mismatch after rollback";
    }
    return array(count($rows), $errors);
}
// Roll back IP pages, then verify; prints VERIFIED only when every
// item matches, otherwise alarms on STDERR. Returns bool.
function lyf_footer_rollback_ip_verified($ip_pages, $ip_snapshot, $ip_ids) {
    $write_errors = lyf_footer_rollback_ip($ip_pages, $ip_snapshot, $ip_ids);
    list($checked, $errors) = lyf_footer_verify_ip_rollback($ip_pages, $ip_snapshot, $ip_ids);
    $errors = array_merge((array) $write_errors, $errors);
    if ($errors) {
        foreach ($errors as $e) fwrite(STDERR, "ROLLBACK FAIL ALARM $e\n");
        fwrite(STDERR, "ROLLBACK NOT VERIFIED IP pages checked=$checked/" . count($ip_pages)
            . " errors=" . count($errors) . " manual restore required\n");
        return false;
    }
    echo "ROLLBACK VERIFIED IP pages $checked/" . count($ip_pages)
        . " match original snapshot (cache cleared, DB re-read)\n";
    return true;
}

// Same 8 items/order as Shopify footer menu; JA/EN mirror in translation.
// 2027-01-02 tan caught: brand item hard-coded page id 111/112/113,
// which are the OLD brand-story pages (discontinued 크림 클라우드 /
// 다종 세트 copy), while the synced brand page is slug about-us.
// Resolve every slug-known item by KO slug + Polylang translation
// group; unresolved translation = fail-closed error, NEVER fall back
// to the old brand-story pages. Terms/business keep their known IDs
// (entity dual-track, unchanged this round) but slug/language/publish
// are validated and the slug is logged.
$footer_titles = array(
    'ko' => array('브랜드 소개','배송 · 교환 · 반품 안내','안전 및 관리 안내',
                  '자주 묻는 질문','이용약관','개인정보 처리방침','사업자 정보','지식재산권'),
    'ja' => array('ブランド紹介','配送・交換・返品のご案内','安全・管理のご案内',
                  'よくある質問','利用規約','プライバシーポリシー','特定商取引法に基づく表記','知的財産権'),
    'en' => array('About the Brand','Shipping, Exchanges & Returns','Safety & Care',
                  'FAQ','Terms','Privacy Policy','Business Information','Intellectual Property'),
);
$footer_ko_slugs = array('about-us','shipping-return','safety-notice','faq',
                         null,'privacy-policy',null,null);
$footer_fixed_ids = array(
    'ko' => array(4 => 17, 6 => 18),
    'ja' => array(4 => 54, 6 => 49),
    'en' => array(4 => 52, 6 => 119),
);
$lyf_old_brand_slugs = array('brand-story','brand-story-ja','brand-story-en');
$footer = array('ko' => array(), 'ja' => array(), 'en' => array());
foreach ($footer_titles['ko'] as $idx => $ko_title) {
    $slug = $footer_ko_slugs[$idx];
    if ($idx === 7) { // IP slot, created/verified below
        foreach (array('ko','ja','en') as $lang)
            $footer[$lang][$idx] = array(0, $footer_titles[$lang][$idx]);
        continue;
    }
    if ($slug !== null) {
        $ko_page = get_page_by_path($slug);
        if (!$ko_page) {
            $errors[] = "footer slug=$slug ko page not found by slug; fail-closed, refusing old brand-story fallback";
            foreach (array('ko','ja','en') as $lang)
                $footer[$lang][$idx] = array(0, $footer_titles[$lang][$idx]);
            continue;
        }
        if ($ko_page->post_name !== $slug)
            $errors[] = "footer slug=$slug resolved post_name={$ko_page->post_name} mismatch";
        if ($slug === 'about-us'
            && (strpos($ko_page->post_content, '크림 클라우드') !== false
                || strpos($ko_page->post_content, '다종 세트') !== false))
            $errors[] = "footer about-us content still contains discontinued old-product copy";
        $translations = function_exists('pll_get_post_translations')
            ? (array) pll_get_post_translations($ko_page->ID) : array();
        foreach (array('ko','ja','en') as $lang) {
            $pid = ($lang === 'ko') ? (int) $ko_page->ID
                : (isset($translations[$lang]) ? (int) $translations[$lang] : 0);
            if (!$pid) {
                $hint = ($slug === 'about-us')
                    ? '; run wp-brand-story-redirect.php first to create/link about-us-ja/en translations, then wp-link-footer-translations.php, then flush caches'
                    : '; run wp-link-footer-translations.php first to link/create the JA/EN translations, then flush caches';
                $errors[] = "footer slug=$slug $lang translation unresolved via pll_get_post_translations; fail-closed, no brand-story fallback$hint";
                $footer[$lang][$idx] = array(0, $footer_titles[$lang][$idx]);
                continue;
            }
            $page_slug = get_post_field('post_name', $pid);
            if (in_array($page_slug, $lyf_old_brand_slugs, true))
                $errors[] = "footer slug=$slug $lang resolved to old page slug=$page_slug id=$pid";
            if (function_exists('pll_get_post_language')) {
                $pl = pll_get_post_language($pid);
                if ($pl !== $lang)
                    $errors[] = "footer slug=$slug $lang id=$pid polylang=" . ($pl ?: 'none') . " mismatch";
            }
            $footer[$lang][$idx] = array($pid, $footer_titles[$lang][$idx]);
            echo "RESOLVE footer $lang slug=$slug id=$pid post_name=$page_slug\n";
        }
        continue;
    }
    // Terms/business: known IDs, validate slug/language/publish.
    foreach (array('ko','ja','en') as $lang) {
        $pid = (int) $footer_fixed_ids[$lang][$idx];
        $page_slug = $pid ? get_post_field('post_name', $pid) : '';
        if (!$pid || $page_slug === '' || $page_slug === false)
            $errors[] = "footer fixed $lang {$footer_titles[$lang][$idx]} id=$pid slug unresolved";
        elseif (in_array($page_slug, $lyf_old_brand_slugs, true))
            $errors[] = "footer fixed $lang {$footer_titles[$lang][$idx]} id=$pid points at old slug=$page_slug";
        if ($pid && function_exists('pll_get_post_language')) {
            $pl = pll_get_post_language($pid);
            if ($pl !== $lang)
                $errors[] = "footer fixed $lang {$footer_titles[$lang][$idx]} id=$pid polylang=" . ($pl ?: 'none') . " mismatch";
        }
        $footer[$lang][$idx] = array($pid, $footer_titles[$lang][$idx]);
        echo "RESOLVE footer fixed $lang {$footer_titles[$lang][$idx]} id=$pid slug=$page_slug\n";
    }
}
foreach ($footer as $lang => $items) ksort($footer[$lang]);

// Resolve footer menus + language BEFORE any page/menu write.
$locations = get_nav_menu_locations();
$footer_menu_ids = array();
if (!empty($locations['footer_menu'])) $footer_menu_ids[] = (int) $locations['footer_menu'];
foreach (wp_get_nav_menus() as $menu) {
    if (preg_match('/footer|푸터/i', $menu->name)) $footer_menu_ids[] = (int) $menu->term_id;
}
$footer_menu_ids = array_values(array_unique($footer_menu_ids));
$menu_lang = array();
foreach ($footer_menu_ids as $mid) {
    $menu = wp_get_nav_menu_object($mid);
    $name = $menu ? $menu->name : '';
    $lang = null;
    if (function_exists('pll_get_term_language')) {
        $tl = pll_get_term_language($mid);
        if (in_array($tl, array('ko','ja','en'), true)) $lang = $tl;
    }
    if ($lang === null && preg_match('/\bJA\b|japanese/i', $name)) $lang = 'ja';
    if ($lang === null && preg_match('/\bEN\b|english/i', $name)) $lang = 'en';
    if ($lang === null && isset($locations['footer_menu']) && (int) $locations['footer_menu'] === $mid) $lang = 'ko';
    if ($lang === null) { $errors[] = "menu id=$mid name=$name language ambiguous, refusing to rebuild"; continue; }
    $menu_lang[$mid] = $lang;
    echo "MENU id=$mid name=$name lang=$lang\n";
}

// Preflight non-IP targets first (strict Polylang: empty language
// fails, P2-8). IP slots are created/verified right after; nothing
// has been written yet if this fails.
foreach ($footer as $lang => $items) {
    foreach ($items as $idx => $it) {
        if ($idx === 7) continue; // IP slot, handled below
        $st = $it[0] ? get_post_status($it[0]) : false;
        if ($st !== 'publish') { $errors[] = "$lang {$it[1]} id={$it[0]} status=" . ($st ?: 'none'); continue; }
        if (function_exists('pll_get_post_language')) {
            $pl = pll_get_post_language($it[0]);
            if (!$pl) { $errors[] = "$lang {$it[1]} id={$it[0]} polylang language not set"; continue; }
            if ($pl !== $lang) { $errors[] = "$lang {$it[1]} id={$it[0]} polylang=$pl mismatch"; continue; }
        }
        echo "OK $lang {$it[1]} id={$it[0]}\n";
    }
}
if ($errors) {
    foreach ($errors as $e) fwrite(STDERR, "PREFLIGHT FAIL $e\n");
    fwrite(STDERR, "PREFLIGHT FAIL menus untouched, IP pages untouched\n");
    exit(1);
}
echo 'FOOTER_MENUS=' . implode(',', $footer_menu_ids) . "\n";

// Create/publish IP pages (transactional: rollback on any failure).
foreach ($ip_pages as $lang => $cfg) {
    if (empty($ip_ids[$lang])) {
        $id = wp_insert_post(array(
            'post_type' => 'page', 'post_status' => 'publish',
            'post_name' => $cfg['slug'], 'post_title' => $cfg['title'],
            'post_content' => $cfg['body'],
        ), true);
        if (is_wp_error($id)) { $errors[] = "create {$cfg['slug']}: " . $id->get_error_message(); continue; }
        $ip_ids[$lang] = (int) $id;
        echo "CREATED {$cfg['slug']} id=$id\n";
    } elseif ('publish' !== $ip_snapshot[$lang]['status']) {
        $res = wp_update_post(array('ID' => $ip_ids[$lang], 'post_status' => 'publish'), true);
        if (is_wp_error($res)) { $errors[] = "publish {$cfg['slug']}: " . $res->get_error_message(); continue; }
        echo "PUBLISHED {$cfg['slug']} id={$ip_ids[$lang]}\n";
    } else {
        echo "EXISTS {$cfg['slug']} id={$ip_ids[$lang]}\n";
    }
}
if (function_exists('pll_set_post_language')) {
    foreach ($ip_ids as $lang => $id) {
        pll_set_post_language($id, $lang);
        echo "PLL lang $lang id=$id\n";
    }
    if (count($ip_ids) === 3 && function_exists('pll_save_post_translations')) {
        pll_save_post_translations($ip_ids);
        echo "PLL translations linked ko/ja/en\n";
    }
}
// Verify all 24 targets incl. IP slots, strict language.
$footer['ko'][7][0] = isset($ip_ids['ko']) ? $ip_ids['ko'] : 0;
$footer['ja'][7][0] = isset($ip_ids['ja']) ? $ip_ids['ja'] : 0;
$footer['en'][7][0] = isset($ip_ids['en']) ? $ip_ids['en'] : 0;
foreach ($footer as $lang => $items) {
    $it = $items[7];
    $st = $it[0] ? get_post_status($it[0]) : false;
    if ($st !== 'publish') { $errors[] = "$lang {$it[1]} id={$it[0]} status=" . ($st ?: 'none'); continue; }
    if (function_exists('pll_get_post_language')) {
        $pl = pll_get_post_language($it[0]);
        if (!$pl) { $errors[] = "$lang {$it[1]} id={$it[0]} polylang language not set"; continue; }
        if ($pl !== $lang) { $errors[] = "$lang {$it[1]} id={$it[0]} polylang=$pl mismatch"; continue; }
    }
    echo "OK $lang {$it[1]} id={$it[0]}\n";
}
if ($errors) {
    foreach ($errors as $e) fwrite(STDERR, "PREFLIGHT FAIL $e\n");
    $rb_ok = lyf_footer_rollback_ip_verified($ip_pages, $ip_snapshot, $ip_ids);
    fwrite(STDERR, $rb_ok
        ? "PREFLIGHT FAIL menus untouched, IP pages rolled back and verified\n"
        : "PREFLIGHT FAIL menus untouched, IP ROLLBACK FAIL ALARM see above, manual restore required\n");
    exit(1);
}

// Full menu snapshot (all item metadata) + verified backups.
$snapshot = array();
foreach ($footer_menu_ids as $mid) {
    $snapshot[$mid] = array();
    foreach ((array) wp_get_nav_menu_items($mid) as $item) {
        $snapshot[$mid][] = array(
            'title' => $item->title, 'url' => $item->url,
            'object_id' => (int) $item->object_id, 'object' => $item->object,
            'type' => $item->type, 'position' => (int) $item->menu_order,
            'item_id' => (int) $item->ID, 'parent' => (int) $item->menu_item_parent,
            'attr_title' => isset($item->attr_title) ? $item->attr_title : '',
            'target' => isset($item->target) ? $item->target : '',
            'classes' => isset($item->classes) ? (array) $item->classes : array(),
            'xfn' => isset($item->xfn) ? $item->xfn : '',
            'description' => isset($item->description) ? $item->description : '',
        );
    }
}
$backup_ok = true;
if ($footer_menu_ids && !lyf_footer_backup_readable('lyf_footer_backup_20270102')) {
    $backup_ok = lyf_footer_backup_verified('lyf_footer_backup_20270102', $snapshot);
    if ($backup_ok) echo "BACKUP saved+verified lyf_footer_backup_20270102\n";
}
if ($backup_ok) {
    $backup_ok = lyf_footer_backup_verified('lyf_footer_backup_latest', $snapshot);
    if ($backup_ok) echo "BACKUP saved+verified lyf_footer_backup_latest\n";
}
if (!$backup_ok) {
    $rb_ok = lyf_footer_rollback_ip_verified($ip_pages, $ip_snapshot, $ip_ids);
    fwrite(STDERR, $rb_ok
        ? "BACKUP FAIL footer snapshot; aborting, menus untouched, IP pages rolled back and verified\n"
        : "BACKUP FAIL footer snapshot; aborting, menus untouched, IP ROLLBACK FAIL ALARM see above, manual restore required\n");
    exit(1);
}

function lyf_footer_restore($mid, $items) {
    global $wpdb;
    $errors = array();
    foreach ((array) wp_get_nav_menu_items($mid) as $item) {
        if (!wp_delete_post($item->ID, true)) {
            $errors[] = "rollback write failed delete menu item {$item->ID} menu $mid";
        }
    }
    $pos = 1; $id_map = array(); $created = array();
    foreach ($items as $it) {
        $args = array(
            'menu-item-title' => $it['title'], 'menu-item-status' => 'publish',
            // Preserve original position so rollback verification can
            // compare it exactly against the snapshot.
            'menu-item-position' => (isset($it['position']) && (int) $it['position'] > 0)
                ? (int) $it['position'] : $pos,
            'menu-item-parent-id' => (isset($it['parent']) && isset($id_map[(int) $it['parent']])) ? $id_map[(int) $it['parent']] : 0,
            'menu-item-attr-title' => isset($it['attr_title']) ? $it['attr_title'] : '',
            'menu-item-target' => isset($it['target']) ? $it['target'] : '',
            'menu-item-classes' => isset($it['classes']) ? implode(' ', (array) $it['classes']) : '',
            'menu-item-xfn' => isset($it['xfn']) ? $it['xfn'] : '',
            'menu-item-description' => isset($it['description']) ? $it['description'] : '',
        );
        $pos++;
        if (!empty($it['object_id']) && $it['type'] !== 'custom') {
            $args['menu-item-object-id'] = $it['object_id'];
            $args['menu-item-object'] = $it['object'];
            $args['menu-item-type'] = $it['type'];
        } else {
            $args['menu-item-url'] = $it['url'];
            $args['menu-item-type'] = 'custom';
        }
        $new_id = wp_update_nav_menu_item($mid, 0, $args);
        if ($new_id && !is_wp_error($new_id)) {
            if (!empty($it['item_id'])) $id_map[(int) $it['item_id']] = (int) $new_id;
            $created[] = array($it, (int) $new_id);
        } else {
            $errors[] = "rollback write failed recreate menu item {$it['title']} menu $mid: "
                . (is_wp_error($new_id) ? $new_id->get_error_message() : 'no id returned');
        }
    }
    // Second pass: parent may appear after its child in the snapshot,
    // so re-point every parent link through the completed id map.
    foreach ($created as $pair) {
        list($it, $new_id) = $pair;
        $orig_parent = isset($it['parent']) ? (int) $it['parent'] : 0;
        $new_parent = ($orig_parent && isset($id_map[$orig_parent])) ? $id_map[$orig_parent] : 0;
        update_post_meta($new_id, '_menu_item_menu_item_parent', $new_parent);
        if ((int) get_post_meta($new_id, '_menu_item_menu_item_parent', true) !== $new_parent) {
            $errors[] = "rollback write failed parent meta item $new_id menu $mid";
        }
        $wpdb->last_error = '';
        $upd = $wpdb->update($wpdb->posts, array('post_parent' => $new_parent), array('ID' => $new_id));
        if ($upd === false || $wpdb->last_error !== '') {
            $errors[] = "rollback write failed post_parent item $new_id menu $mid: {$wpdb->last_error}";
        }
        clean_post_cache($new_id);
    }
    if (function_exists('clean_term_cache')) clean_term_cache($mid, 'nav_menu');
    wp_cache_delete($mid, 'terms');
    return $errors;
}

$fail = 0; $restored_mids = array(); $rb_errors = array();
foreach ($footer_menu_ids as $mid) {
    $menu = wp_get_nav_menu_object($mid);
    $name = $menu ? $menu->name : '';
    $lang = $menu_lang[$mid];
    $pos = 1; $menu_fail = 0;
    foreach ((array) wp_get_nav_menu_items($mid) as $item) {
        if (!wp_delete_post($item->ID, true)) { echo "FAIL menu=$name delete old item {$item->ID}\n"; $menu_fail++; }
    }
    foreach ($footer[$lang] as $it) {
        $res = wp_update_nav_menu_item($mid, 0, array(
            'menu-item-title' => $it[1], 'menu-item-object-id' => $it[0],
            'menu-item-object' => 'page', 'menu-item-type' => 'post_type',
            'menu-item-status' => 'publish', 'menu-item-position' => $pos++,
        ));
        if (is_wp_error($res) || !$res) { echo "FAIL menu=$name {$it[1]}\n"; $menu_fail++; }
        else echo "MENU_OK menu=$name lang=$lang {$it[1]}\n";
    }
    $titles = array();
    foreach ((array) wp_get_nav_menu_items($mid) as $item) $titles[] = $item->title;
    $expected = array();
    foreach ($footer[$lang] as $it) $expected[] = $it[1];
    if ($titles !== $expected) $menu_fail++;
    echo "MENU_TITLES $name: " . implode(' | ', $titles) . "\n";
    if ($menu_fail > 0) {
        echo "ROLLBACK menu=$name restoring snapshot\n";
        $restore_errors = lyf_footer_restore($mid, isset($snapshot[$mid]) ? $snapshot[$mid] : array());
        if ($restore_errors) {
            foreach ($restore_errors as $e) fwrite(STDERR, "ROLLBACK FAIL ALARM $e\n");
            $rb_errors = array_merge($rb_errors, $restore_errors);
        }
        $restored_mids[] = $mid;
        list($rb_checked, $rb_menu_errors) = lyf_footer_verify_menu_rollback(
            $mid, isset($snapshot[$mid]) ? $snapshot[$mid] : array());
        if ($rb_menu_errors) {
            foreach ($rb_menu_errors as $e) fwrite(STDERR, "ROLLBACK FAIL ALARM $e\n");
            $rb_errors = array_merge($rb_errors, $rb_menu_errors);
        } else {
            echo "ROLLBACK VERIFIED menu=$name items=$rb_checked match original snapshot (cache cleared, DB re-read)\n";
        }
        $fail += $menu_fail;
    }
}
if ($fail > 0) {
    // Restore menus that rebuilt successfully too, so the whole
    // footer + IP pages return to the original snapshot together;
    // then verify ALL menus item by item before claiming restored.
    foreach ($footer_menu_ids as $mid) {
        if (in_array($mid, $restored_mids, true)) continue;
        echo "ROLLBACK menu id=$mid restoring snapshot (sibling menu failed)\n";
        $restore_errors = lyf_footer_restore($mid, isset($snapshot[$mid]) ? $snapshot[$mid] : array());
        if ($restore_errors) {
            foreach ($restore_errors as $e) fwrite(STDERR, "ROLLBACK FAIL ALARM $e\n");
            $rb_errors = array_merge($rb_errors, $restore_errors);
        }
        $restored_mids[] = $mid;
    }
    $rb_total_items = 0;
    foreach ($footer_menu_ids as $mid) {
        list($rb_checked, $rb_menu_errors) = lyf_footer_verify_menu_rollback(
            $mid, isset($snapshot[$mid]) ? $snapshot[$mid] : array());
        $rb_total_items += $rb_checked;
        if ($rb_menu_errors) {
            foreach ($rb_menu_errors as $e) fwrite(STDERR, "ROLLBACK FAIL ALARM $e\n");
            $rb_errors = array_merge($rb_errors, $rb_menu_errors);
        }
    }
    $rb_ip_ok = lyf_footer_rollback_ip_verified($ip_pages, $ip_snapshot, $ip_ids);
    if ($rb_errors || !$rb_ip_ok) {
        fwrite(STDERR, "WP FOOTER SHOPIFY SYNC FAIL=$fail ROLLBACK NOT VERIFIED menu_items_checked=$rb_total_items"
            . " menu_errors=" . count($rb_errors) . " ip_verified=" . ($rb_ip_ok ? 'yes' : 'no')
            . " manual restore required\n");
        exit(1);
    }
    echo "ROLLBACK VERIFIED all menus items=$rb_total_items + IP pages match original snapshot (cache cleared, DB re-read)\n";
    echo "WP FOOTER SHOPIFY SYNC FAIL=$fail rolled back and verified\n";
    exit(1);
}
echo "WP FOOTER SHOPIFY SYNC DONE\n";
