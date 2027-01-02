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
function lyf_footer_backup_verified($name, $value) {
    global $wpdb;
    update_option($name, $value, false);
    wp_cache_delete($name, 'options');
    wp_cache_delete('alloptions', 'options');
    $raw = $wpdb->get_var($wpdb->prepare(
        "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $name));
    if ($raw === null) return false;
    $back = maybe_unserialize($raw);
    return hash_equals(hash('sha256', serialize($back)),
                       hash('sha256', serialize($value)));
}
function lyf_footer_backup_readable($name) {
    global $wpdb;
    $raw = $wpdb->get_var($wpdb->prepare(
        "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $name));
    if ($raw === null || $raw === '') return false;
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
    foreach ($ip_pages as $lang => $cfg) {
        $snap = $ip_snapshot[$lang];
        if (!$snap['existed']) {
            if (!empty($ip_ids[$lang])) {
                wp_delete_post($ip_ids[$lang], true);
                echo "ROLLBACK IP deleted created {$cfg['slug']} id={$ip_ids[$lang]}\n";
            }
        } else {
            wp_update_post(array('ID' => $snap['ID'], 'post_title' => $snap['title'],
                'post_content' => $snap['content'], 'post_status' => $snap['status']));
            if (function_exists('pll_set_post_language') && $snap['pll_lang']) {
                pll_set_post_language($snap['ID'], $snap['pll_lang']);
            }
            if (function_exists('pll_save_post_translations')
                && is_array($snap['pll_translations']) && $snap['pll_translations']) {
                pll_save_post_translations($snap['pll_translations']);
            }
            echo "ROLLBACK IP restored {$cfg['slug']} id={$snap['ID']}\n";
        }
    }
}

// Same 8 items/order as Shopify footer menu; JA/EN mirror in translation.
$footer = array(
    'ko' => array(
        array(111, '브랜드 소개'), array(15, '배송 · 교환 · 반품 안내'),
        array(114, '안전 및 관리 안내'), array(19, '자주 묻는 질문'),
        array(17, '이용약관'), array(3, '개인정보 처리방침'),
        array(18, '사업자 정보'), array(isset($ip_ids['ko']) ? $ip_ids['ko'] : 0, '지식재산권'),
    ),
    'ja' => array(
        array(112, 'ブランド紹介'), array(50, '配送・交換・返品のご案内'),
        array(115, '安全・管理のご案内'), array(117, 'よくある質問'),
        array(54, '利用規約'), array(55, 'プライバシーポリシー'),
        array(49, '特定商取引法に基づく表記'), array(isset($ip_ids['ja']) ? $ip_ids['ja'] : 0, '知的財産権'),
    ),
    'en' => array(
        array(113, 'About the Brand'), array(51, 'Shipping, Exchanges & Returns'),
        array(116, 'Safety & Care'), array(118, 'FAQ'),
        array(52, 'Terms'), array(53, 'Privacy Policy'),
        array(119, 'Business Information'), array(isset($ip_ids['en']) ? $ip_ids['en'] : 0, 'Intellectual Property'),
    ),
);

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
    lyf_footer_rollback_ip($ip_pages, $ip_snapshot, $ip_ids);
    fwrite(STDERR, "PREFLIGHT FAIL menus untouched, IP pages rolled back\n");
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
    lyf_footer_rollback_ip($ip_pages, $ip_snapshot, $ip_ids);
    fwrite(STDERR, "BACKUP FAIL footer snapshot; aborting, menus untouched, IP pages rolled back\n");
    exit(1);
}

function lyf_footer_restore($mid, $items) {
    foreach ((array) wp_get_nav_menu_items($mid) as $item) wp_delete_post($item->ID, true);
    $pos = 1; $id_map = array();
    foreach ($items as $it) {
        $args = array(
            'menu-item-title' => $it['title'], 'menu-item-status' => 'publish',
            'menu-item-position' => $pos++,
            'menu-item-parent-id' => (isset($it['parent']) && isset($id_map[(int) $it['parent']])) ? $id_map[(int) $it['parent']] : 0,
            'menu-item-attr-title' => isset($it['attr_title']) ? $it['attr_title'] : '',
            'menu-item-target' => isset($it['target']) ? $it['target'] : '',
            'menu-item-classes' => isset($it['classes']) ? implode(' ', (array) $it['classes']) : '',
            'menu-item-xfn' => isset($it['xfn']) ? $it['xfn'] : '',
            'menu-item-description' => isset($it['description']) ? $it['description'] : '',
        );
        if (!empty($it['object_id']) && $it['type'] === 'post_type') {
            $args['menu-item-object-id'] = $it['object_id'];
            $args['menu-item-object'] = $it['object'];
            $args['menu-item-type'] = 'post_type';
        } else {
            $args['menu-item-url'] = $it['url'];
            $args['menu-item-type'] = 'custom';
        }
        $new_id = wp_update_nav_menu_item($mid, 0, $args);
        if ($new_id && !is_wp_error($new_id) && !empty($it['item_id'])) {
            $id_map[(int) $it['item_id']] = (int) $new_id;
        }
    }
}

$fail = 0;
foreach ($footer_menu_ids as $mid) {
    $menu = wp_get_nav_menu_object($mid);
    $name = $menu ? $menu->name : '';
    $lang = $menu_lang[$mid];
    foreach ((array) wp_get_nav_menu_items($mid) as $item) wp_delete_post($item->ID, true);
    $pos = 1; $menu_fail = 0;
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
        lyf_footer_restore($mid, isset($snapshot[$mid]) ? $snapshot[$mid] : array());
        $fail += $menu_fail;
    }
}
if ($fail > 0) {
    lyf_footer_rollback_ip($ip_pages, $ip_snapshot, $ip_ids);
    echo "WP FOOTER SHOPIFY SYNC FAIL=$fail rolled back\n";
    exit(1);
}
echo "WP FOOTER SHOPIFY SYNC DONE\n";
