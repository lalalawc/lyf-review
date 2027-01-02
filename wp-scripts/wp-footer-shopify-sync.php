<?php
// 2027-01-02 tan: WP footer identical to Shopify footer menu.
// Shopify footer (GraphQL verified 2027-01-02):
// 브랜드 소개 / 배송 · 교환 · 반품 안내 / 안전 및 관리 안내 /
// 자주 묻는 질문 / 이용약관 / 개인정보 처리방침 / 사업자 정보 / 지식재산권
// This script: (1) creates the missing intellectual-property pages
// (ko/ja/en) from the Shopify cleaned body, (2) rebuilds DB footer
// menus to the same 8 items/order/titles, (3) verifies.
// Run as www-data: wp --path=/var/www/wp-test eval-file wp-footer-shopify-sync.php
// Idempotent. Menu backup: option lyf_footer_backup_20270102.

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

$ip_ids = array();
foreach ($ip_pages as $lang => $cfg) {
    $page = get_page_by_path($cfg['slug']);
    if (!$page) {
        $id = wp_insert_post(array(
            'post_type' => 'page',
            'post_status' => 'publish',
            'post_name' => $cfg['slug'],
            'post_title' => $cfg['title'],
            'post_content' => $cfg['body'],
        ), true);
        if (is_wp_error($id)) { echo "FAIL create {$cfg['slug']}: " . $id->get_error_message() . "\n"; continue; }
        $ip_ids[$lang] = (int) $id;
        echo "CREATED {$cfg['slug']} id=$id\n";
    } else {
        $ip_ids[$lang] = (int) $page->ID;
        if ('publish' !== $page->post_status) {
            wp_update_post(array('ID' => $page->ID, 'post_status' => 'publish'));
            echo "PUBLISHED {$cfg['slug']} id={$page->ID}\n";
        } else {
            echo "EXISTS {$cfg['slug']} id={$page->ID}\n";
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

foreach ($footer as $lang => $items) {
    foreach ($items as $it) {
        $st = $it[0] ? get_post_status($it[0]) : false;
        echo ($st === 'publish' ? 'OK' : 'MISSING') . " $lang {$it[1]} id={$it[0]} status=" . ($st ?: 'none') . "\n";
    }
}

// Rebuild DB footer menus (Astra footer_menu location / Footer* names)
// so any DB-rendered footer matches too. Backup first, once.
$locations = get_nav_menu_locations();
$footer_menu_ids = array();
if (!empty($locations['footer_menu'])) $footer_menu_ids[] = (int) $locations['footer_menu'];
foreach (wp_get_nav_menus() as $menu) {
    if (preg_match('/footer|푸터/i', $menu->name)) $footer_menu_ids[] = (int) $menu->term_id;
}
$footer_menu_ids = array_values(array_unique($footer_menu_ids));
echo 'FOOTER_MENUS=' . implode(',', $footer_menu_ids) . "\n";

if ($footer_menu_ids && !get_option('lyf_footer_backup_20270102')) {
    $backup = array();
    foreach ($footer_menu_ids as $mid) {
        $backup[$mid] = array();
        foreach ((array) wp_get_nav_menu_items($mid) as $item) {
            $backup[$mid][] = array('title' => $item->title, 'url' => $item->url, 'object_id' => $item->object_id);
        }
    }
    update_option('lyf_footer_backup_20270102', $backup, false);
    echo "BACKUP saved option lyf_footer_backup_20270102\n";
}

foreach ($footer_menu_ids as $mid) {
    $menu = wp_get_nav_menu_object($mid);
    $name = $menu ? $menu->name : '';
    $lang = preg_match('/\bJA\b|japanese/i', $name) ? 'ja' : (preg_match('/\bEN\b|english/i', $name) ? 'en' : 'ko');
    foreach ((array) wp_get_nav_menu_items($mid) as $item) {
        wp_delete_post($item->ID, true);
    }
    $pos = 1;
    foreach ($footer[$lang] as $it) {
        if (!$it[0] || 'publish' !== get_post_status($it[0])) { echo "SKIP menu=$name {$it[1]}\n"; continue; }
        $res = wp_update_nav_menu_item($mid, 0, array(
            'menu-item-title' => $it[1],
            'menu-item-object-id' => $it[0],
            'menu-item-object' => 'page',
            'menu-item-type' => 'post_type',
            'menu-item-status' => 'publish',
            'menu-item-position' => $pos++,
        ));
        echo (is_wp_error($res) ? 'FAIL' : 'MENU_OK') . " menu=$name lang=$lang {$it[1]}\n";
    }
    $titles = array();
    foreach ((array) wp_get_nav_menu_items($mid) as $item) $titles[] = $item->title;
    echo "MENU_TITLES $name: " . implode(' | ', $titles) . "\n";
}

echo "WP FOOTER SHOPIFY SYNC DONE\n";
