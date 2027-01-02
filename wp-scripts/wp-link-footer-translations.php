<?php
// 2027-01-02 VM deploy of 5334176: deploy.sh DEPLOY OK, Korean pages
// sync 8/8, brand script exit 0 (created about-us-ja id=377 /
// about-us-en id=378 linked to ko about-us id=173, brand-story
// trilingual synced), but wp-footer-shopify-sync.php preflight
// failed fail-closed (menus untouched): shipping-return and
// safety-notice JA/EN translations unresolved. The old footer
// hard-coded JA shipping id=50 / safety id=115 and EN shipping
// id=51 / safety id=116; those pages likely exist but were never
// linked into the KO pages' Polylang translation groups.
// faq/privacy groups resolve fine.
//
// This script repairs footer translation groups BEFORE the footer
// script runs, for every slug-resolved footer page: about-us,
// shipping-return, safety-notice, faq, privacy-policy and the IP
// page. Per JA/EN slot the candidate resolution order is:
//   1. already linked in the KO page's translation group -> keep
//   2. slug page <slug>-ja / <slug>-en
//   3. known old footer page id (shipping ja50/en51, safety
//      ja115/en116, faq ja117/en118, privacy ja55/en53)
//   4. create with a faithful JA/EN translation (shipping, safety
//      and IP have canonical bodies below; about-us is repaired by
//      wp-brand-story-redirect.php, faq/privacy have no canonical
//      body here and fail closed with a clear error instead of
//      inventing a partial translation)
// A candidate is only linked after validation: page type, publish
// (a draft with correct identity is repaired to publish via the
// update action), Polylang language matches the target (empty may
// be set, conflict is rejected, never relabelled), not already in
// another translation group (never stolen), slug is not an old
// brand-story slug, and content sanity for that page kind
// (shipping: shipping markers + an accepted fee pair -- Korea
// 5,000/49,900, or the JA store 990/6,000, or the EN store
// 6.99/$50, so linking the existing JA/EN pages never overwrites
// their local-currency shipping terms; safety: 14 + silicone word;
// faq/privacy/about/IP: their identity markers). Identity sanity
// failure rejects the candidate; identity-correct but stale
// shipping/safety/IP content is updated to the canonical body.
// Newly created shipping/safety pages carry the Korea terms
// (KRW 5,000 / free over KRW 49,900 / dispatch 1-2 business days /
// delivery 5-10 business days / USD 150 customs note / PCCC),
// faithful to the KO page.
// VM run order: wp-sync-korean-pages.php -> wp-brand-story-redirect.php
// -> THIS script -> wp-footer-shopify-sync.php -> flush caches
// (wp cache flush + page cache + php-fpm reload) -> visitor check.
// Run as www-data: wp --path=/var/www/wp-test eval-file wp-link-footer-translations.php
// Idempotent: correctly linked slots are kept untouched and logged.
// Backup: option lyf_link_footer_translations_backup_20270102
// (first run) + lyf_link_footer_translations_backup_latest (every
// run), persisted and read-back verified BEFORE any write; any
// failure rolls back every slug (created pages deleted, existing
// pages and original translation groups restored) with DB
// read-back verification, alarm + exit 1 on mismatch. Query
// failure is never read as "page absent" (last_error helpers).
if (!defined('ABSPATH')) { fwrite(STDERR, "run via wp eval-file\n"); exit(1); }

function lyf_link_db_get_var($sql, &$err) {
    global $wpdb;
    $wpdb->last_error = '';
    $v = $wpdb->get_var($sql);
    $err = $wpdb->last_error;
    return $v;
}
function lyf_link_db_get_row($sql, &$err) {
    global $wpdb;
    $wpdb->last_error = '';
    $v = $wpdb->get_row($sql);
    $err = $wpdb->last_error;
    return $v;
}
function lyf_link_backup_verified($name, $value) {
    global $wpdb;
    update_option($name, $value, false);
    wp_cache_delete($name, 'options');
    wp_cache_delete('alloptions', 'options');
    $err = '';
    $raw = lyf_link_db_get_var($wpdb->prepare(
        "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $name), $err);
    if ($err !== '' || $raw === null) return false;
    $back = maybe_unserialize($raw);
    return hash_equals(hash('sha256', serialize($back)),
                       hash('sha256', serialize($value)));
}
function lyf_link_backup_readable($name) {
    global $wpdb;
    $err = '';
    $raw = lyf_link_db_get_var($wpdb->prepare(
        "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $name), $err);
    if ($err !== '' || $raw === null || $raw === '') return false;
    $back = maybe_unserialize($raw);
    return $back !== false && $back !== null && $back !== array() && $back !== '';
}
// DB-confirmed page lookup by slug: row, or null only when the DB
// confirms absence. Query failure sets $err.
function lyf_link_page_row_by_slug($slug, &$err) {
    global $wpdb;
    return lyf_link_db_get_row($wpdb->prepare(
        "SELECT ID, post_title, post_content, post_status, post_name"
        . " FROM {$wpdb->posts} WHERE post_name=%s AND post_type='page'"
        . " ORDER BY ID ASC LIMIT 1", $slug), $err);
}
function lyf_link_page_row_by_id($pid, &$err) {
    global $wpdb;
    return lyf_link_db_get_row($wpdb->prepare(
        "SELECT ID, post_title, post_content, post_status, post_name"
        . " FROM {$wpdb->posts} WHERE ID=%d AND post_type='page'", $pid), $err);
}

// Canonical JA/EN bodies, faithful translations of the KO pages in
// cleaned.json (shipping-return / safety-notice) and of the IP page
// (same text the footer script creates). Only used when a page is
// created, or when an identity-correct existing page carries stale
// numbers/content; a content-correct page is never overwritten.
$lyf_link_canonical = array(
    'shipping-return' => array(
        'ja' => array(
            'title' => '配送・交換・返品のご案内',
            'body' => '<div style="background:#FFF7E8;border:1px solid #F0D9A8;border-radius:12px;padding:16px 18px;margin:0 0 20px"><p style="font-size:15px;line-height:1.7;margin:0"><strong>150米ドル以下のご注文は、一般に関税・付加価値税なしでお受け取りいただけます</strong><br>個人使用目的のご注文で、課税価格が150米ドル以下の場合は、一般に関税と付加価値税が免除されます。2〜4個程度のご注文の多くはこの基準内に入ります。ただし最終的な免税の可否は、韓国税関の通関基準や適用為替レートにより変わる場合があります。150米ドルを超えるご注文は、課税価格全体を基準に関税と付加価値税（10%）が課される場合があり、その場合の税金は受取人様のご負担となります。</p></div>' . "\n"
                . '<h3>配送のご案内</h3>' . "\n"
                . '<p>本ストアの商品は中国から韓国へ配送されます。</p>' . "\n"
                . '<ul>' . "\n"
                . '<li>基本配送料：₩5,000</li>' . "\n"
                . '<li>₩49,900以上のご注文で配送料無料</li>' . "\n"
                . '<li>配送方法：中国から韓国への国際配送</li>' . "\n"
                . '<li>配送期間：お支払い後1〜2営業日以内に出荷し、出荷後5〜10営業日以内にお届けします</li>' . "\n"
                . '<li>韓国内の配送は、通関後に現地配送会社を通じて行われます。</li>' . "\n"
                . '<li>済州・離島地域では追加配送料が発生する場合があり、別途ご案内いたします。詳しくは support@littleyellowflower.com までお問い合わせください。</li>' . "\n"
                . '<li>個人通関固有符号（PCCC）が必要です。ご注文時に正確にご入力ください。150米ドル以下のご注文には別途関税は課されません。</li>' . "\n"
                . '<li>1回のご注文金額が150米ドルを超えると、関税および付加価値税が発生する場合があります。その場合、税金は超過分ではなく注文全体の金額（CIF基準）に課される場合がありますので、お支払い前にご注文金額をご確認ください。</li>' . "\n"
                . '</ul>' . "\n"
                . '<h3>交換・返品・返金のご案内</h3>' . "\n"
                . '<ul>' . "\n"
                . '<li>商品お受け取り後7日以内であれば、申込みの撤回が可能です。</li>' . "\n"
                . '<li>破損、誤配送、欠品がある場合は、お受け取り後7日以内にご連絡のうえ、ご注文番号、商品および包装の写真と、開封過程を最初から最後まで撮影した全体開封動画（最も重要な証拠）を一緒にお送りください。この場合、商品をご返品いただく必要はなく、確認後に返金または再発送で対応いたします。</li>' . "\n"
                . '<li>単なる心変わりによる返品は未開封の商品に限られ、往復配送料は購入者様のご負担となります。</li>' . "\n"
                . '<li>返品住所：中国河南省鄭州市航空港区凌霜街45号2号楼1単元8層804号、郵便番号451162 (Zhengzhou Mianyu Trading Co., Ltd.)</li>' . "\n"
                . '<li>ご返品前に必ず support@littleyellowflower.com まで先にご連絡ください。</li>' . "\n"
                . '<li>品質問題による返金は、確認後、営業日基準3日以内に元の決済手段で処理されます。心変わりによる返品の返金は、返品商品の確認後、同じ基準で処理されます。</li>' . "\n"
                . '</ul><p>PCCCの発行・更新方法は <a href="/pccc-guide/">個人通関固有符号（PCCC）のご案内</a> をご参照ください。</p>',
        ),
        'en' => array(
            'title' => 'Shipping, Exchanges &amp; Returns',
            'body' => '<div style="background:#FFF7E8;border:1px solid #F0D9A8;border-radius:12px;padding:16px 18px;margin:0 0 20px"><p style="font-size:15px;line-height:1.7;margin:0"><strong>Orders of USD 150 or less can generally be received without customs duty or VAT</strong><br>For orders for personal use, if the taxable value is USD 150 or less, customs duty and VAT are generally exempt. Most orders of 2-4 items fall within this threshold. However, final exemption may vary depending on Korean customs clearance standards and the applicable exchange rate. Orders over USD 150 may be charged customs duty and VAT (10%) on the full taxable value, and in that case the taxes are borne by the recipient.</p></div>' . "\n"
                . '<h3>Shipping information</h3>' . "\n"
                . '<p>Products from this store are shipped from China to Korea.</p>' . "\n"
                . '<ul>' . "\n"
                . '<li>Standard shipping fee: ₩5,000</li>' . "\n"
                . '<li>Free shipping on orders of ₩49,900 or more</li>' . "\n"
                . '<li>Shipping method: international delivery from China to Korea</li>' . "\n"
                . '<li>Delivery time: dispatched within 1-2 business days after payment, delivered within 5-10 business days after dispatch</li>' . "\n"
                . '<li>Delivery within Korea is made through a local carrier after customs clearance.</li>' . "\n"
                . '<li>Additional shipping fees may apply to Jeju and island/mountain areas and will be notified separately. For details, please contact support@littleyellowflower.com.</li>' . "\n"
                . '<li>A Personal Customs Clearance Code (PCCC) is required. Please enter it accurately when ordering. No separate customs duty is charged on orders of USD 150 or less.</li>' . "\n"
                . '<li>If a single order exceeds USD 150, customs duty and VAT may apply. In that case, taxes may be charged on the full order amount (CIF basis), not only on the excess, so please check your order amount before payment.</li>' . "\n"
                . '</ul>' . "\n"
                . '<h3>Exchanges, returns and refunds</h3>' . "\n"
                . '<ul>' . "\n"
                . '<li>You may withdraw your order within 7 days of receiving the product.</li>' . "\n"
                . '<li>If the product is damaged, misdelivered, or missing, please contact us within 7 days of receipt and provide your order number, photos of the product and packaging, and a full unboxing video showing the entire opening process (the most important evidence). In this case you do not need to return the product; after confirmation we will refund or reship it.</li>' . "\n"
                . '<li>Returns due to a simple change of mind are limited to unopened products, and round-trip shipping is borne by the buyer.</li>' . "\n"
                . '<li>Return address: Room 804, 8F, Unit 1, Building 2, No. 45 Lingshuang Street, Zhengzhou Airport Economy Zone, Henan, China, Postal Code 451162 (Zhengzhou Mianyu Trading Co., Ltd.)</li>' . "\n"
                . '<li>Please always contact support@littleyellowflower.com before returning anything.</li>' . "\n"
                . '<li>Refunds for quality issues are processed to the original payment method within 3 business days after confirmation. Refunds for change-of-mind returns are processed on the same basis after the returned product is confirmed.</li>' . "\n"
                . '</ul><p>For how to issue or renew a PCCC, please see the <a href="/pccc-guide/">Personal Customs Clearance Code (PCCC) guide</a>.</p>',
        ),
    ),
    'safety-notice' => array(
        'ja' => array(
            'title' => '安全・管理のご案内',
            'body' => '<div style="background:#EFF3E9;border:1px solid #DFE6D4;border-radius:12px;padding:16px;margin:16px 0">' . "\n"
                . '  <div style="font-size:13.5px;color:#4E6042;font-weight:700">素材・製品情報</div>' . "\n"
                . '  <ul style="font-size:13px;line-height:1.85;color:#4E5A45;padding-left:16px;margin:6px 0 0">' . "\n"
                . '    <li>材質 — シリコン</li>' . "\n"
                . '    <li>製品区分 — 満14歳以上の大人向けストレス解消用品</li>' . "\n"
                . '    <li>対象年齢 — 満14歳以上使用可能であり、14歳未満の方は使用対象ではありません。</li>' . "\n"
                . '    <li>製造国 — 中国</li>' . "\n"
                . '    <li>販売者（中国） — 郑州绵愈商贸有限公司 (Zhengzhou Mianyu Trading Co., Ltd.)</li>' . "\n"
                . '    <li>材質・成分情報は商品ページに案内されています。</li>' . "\n"
                . '  </ul>' . "\n"
                . '</div>' . "\n\n"
                . '<div style="background:#FBEEE7;border:1px solid #F1D9CC;border-radius:12px;padding:16px;margin:16px 0">' . "\n"
                . '  <div style="font-size:13.5px;color:#A64E2C;font-weight:700">ご使用前に必ずご確認ください</div>' . "\n"
                . '  <div style="font-size:11.5px;color:#BC8A73;margin:4px 0 6px">満14歳以上の大人向け・ストレス解消用品</div>' . "\n"
                . '  <ul style="font-size:13px;line-height:1.85;color:#5F4A42;padding-left:16px;margin:0">' . "\n"
                . '    <li>本製品は満14歳以上の大人向けストレス解消用品であり、14歳未満の方は使用対象ではありません。</li>' . "\n"
                . '    <li>口に入れたり飲み込んだりしないでください。食品ではありません。</li>' . "\n"
                . '    <li>表面が破れて中身が見えた場合は、直ちに使用を中止し、カスタマーセンターまでご連絡ください。</li>' . "\n"
                . '    <li>火気および高温の環境に置かないでください。電子レンジなどで加熱しないでください。乳幼児の手の届かない場所に保管してください。</li>' . "\n"
                . '  </ul>' . "\n"
                . '</div>' . "\n\n"
                . '<div style="background:#FBF6EA;border:1px solid #F1E4C8;border-radius:12px;padding:16px;margin:16px 0">' . "\n"
                . '  <div style="font-size:13.5px;color:#8A6418;font-weight:700">保管方法</div>' . "\n"
                . '  <ul style="font-size:13px;line-height:1.85;color:#5A4E3E;padding-left:16px;margin:0">' . "\n"
                . '    <li>直射日光と40°C以上の熱を避け、涼しい場所に保管してください。</li>' . "\n"
                . '    <li>水洗いはしないでください。汚れた場合は乾いた布で軽く拭いてください。</li>' . "\n"
                . '    <li>鋭利な物やペットの歯に触れないようご注意ください。</li>' . "\n"
                . '    <li>強く引っ張ったりねじったりすると、表面が破れる場合があります。</li>' . "\n"
                . '  </ul>' . "\n"
                . '</div>',
        ),
        'en' => array(
            'title' => 'Safety &amp; Care',
            'body' => '<div style="background:#EFF3E9;border:1px solid #DFE6D4;border-radius:12px;padding:16px;margin:16px 0">' . "\n"
                . '  <div style="font-size:13.5px;color:#4E6042;font-weight:700">Material and product information</div>' . "\n"
                . '  <ul style="font-size:13px;line-height:1.85;color:#4E5A45;padding-left:16px;margin:6px 0 0">' . "\n"
                . '    <li>Material — silicone</li>' . "\n"
                . '    <li>Product category — stress-relief item for adults aged 14 and over</li>' . "\n"
                . '    <li>Age range — for ages 14 and over; not intended for anyone under 14.</li>' . "\n"
                . '    <li>Country of manufacture — China</li>' . "\n"
                . '    <li>Seller (China) — 郑州绵愈商贸有限公司 (Zhengzhou Mianyu Trading Co., Ltd.)</li>' . "\n"
                . '    <li>Material and ingredient information is provided on each product page.</li>' . "\n"
                . '  </ul>' . "\n"
                . '</div>' . "\n\n"
                . '<div style="background:#FBEEE7;border:1px solid #F1D9CC;border-radius:12px;padding:16px;margin:16px 0">' . "\n"
                . '  <div style="font-size:13.5px;color:#A64E2C;font-weight:700">Please check before use</div>' . "\n"
                . '  <div style="font-size:11.5px;color:#BC8A73;margin:4px 0 6px">For adults aged 14 and over · stress-relief item</div>' . "\n"
                . '  <ul style="font-size:13px;line-height:1.85;color:#5F4A42;padding-left:16px;margin:0">' . "\n"
                . '    <li>This product is a stress-relief item for adults aged 14 and over; it is not intended for anyone under 14.</li>' . "\n"
                . '    <li>Do not put it in your mouth or swallow it. It is not food.</li>' . "\n"
                . '    <li>If the surface tears and the inside becomes visible, stop using it immediately and contact customer service.</li>' . "\n"
                . '    <li>Do not place it near fire or in high-temperature environments. Do not heat it in a microwave or similar device. Store it out of reach of infants and young children.</li>' . "\n"
                . '  </ul>' . "\n"
                . '</div>' . "\n\n"
                . '<div style="background:#FBF6EA;border:1px solid #F1E4C8;border-radius:12px;padding:16px;margin:16px 0">' . "\n"
                . '  <div style="font-size:13.5px;color:#8A6418;font-weight:700">Storage</div>' . "\n"
                . '  <ul style="font-size:13px;line-height:1.85;color:#5A4E3E;padding-left:16px;margin:0">' . "\n"
                . '    <li>Store in a cool place away from direct sunlight and heat above 40°C.</li>' . "\n"
                . '    <li>Do not wash with water. If soiled, wipe gently with a dry cloth.</li>' . "\n"
                . '    <li>Take care to keep it away from sharp objects and pets\' teeth.</li>' . "\n"
                . '    <li>Pulling or twisting it strongly may tear the surface.</li>' . "\n"
                . '  </ul>' . "\n"
                . '</div>',
        ),
    ),
    'intellectual-property-rights' => array(
        'ja' => array(
            'title' => '知的財産権について',
            'body' => '<p>別途表示がない限り、本ウェブサイトのオリジナルコンテンツ（文言、製品写真、動画、デザイン等）に関する権利は、이야기 속 작은 노란꽃または正当な権利者に帰属します。事前の書面による許可なく、複製、配布、商業的利用はできません。</p><p>権利侵害が疑われる場合は、注文情報と根拠資料を添えて support@littleyellowflower.com までご連絡ください。確認後、営業日以内に回答いたします。</p>',
        ),
        'en' => array(
            'title' => 'Intellectual Property',
            'body' => '<p>Unless otherwise indicated, the rights to the original content on this website (text, product photos, videos, designs, etc.) belong to 이야기 속 작은 노란꽃 or the legitimate rights holder. Reproduction, distribution, or commercial use without prior written permission is not allowed.</p><p>If you suspect an infringement, please contact support@littleyellowflower.com with your order information and supporting materials. We will reply within one business day after review.</p>',
        ),
    ),
);

// Footer slug pages and their known old JA/EN page ids (from the
// pre-slug-resolution footer hard-coding). about-us has no old-id
// fallback on purpose: 112/113 are the old brand-story pages.
$lyf_link_pages = array(
    'about-us' => array('ja' => 0, 'en' => 0),
    'shipping-return' => array('ja' => 50, 'en' => 51),
    'safety-notice' => array('ja' => 115, 'en' => 116),
    'faq' => array('ja' => 117, 'en' => 118),
    'privacy-policy' => array('ja' => 55, 'en' => 53),
    'intellectual-property-rights' => array('ja' => 0, 'en' => 0),
);
$lyf_link_old_brand_slugs = array('brand-story', 'brand-story-ja', 'brand-story-en');

// Content identity sanity per page kind. Returns true when the
// content plausibly IS that page in that language; $why explains a
// rejection. Shipping additionally reports whether an accepted fee
// pair is present via $fee_ok (Korea pair, or JA/EN local pair).
function lyf_link_sanity($slug, $lang, $content, &$why, &$fee_ok) {
    $why = ''; $fee_ok = true;
    $has = function ($needle) use ($content) {
        return stripos($content, $needle) !== false;
    };
    if ($slug === 'shipping-return') {
        $identity = ($lang === 'ja')
            ? ($has('配送') || $has('送料'))
            : ($has('shipping') || $has('delivery'));
        if (!$identity) { $why = 'no shipping/delivery marker'; return false; }
        $korea_pair = $has('5,000') && $has('49,900');
        $local_pair = ($lang === 'ja')
            ? ($has('990') && $has('6,000'))
            : ($has('6.99') && ($has('$50') || $has('USD 50')));
        $fee_ok = $korea_pair || $local_pair;
        return true;
    }
    if ($slug === 'safety-notice') {
        $silicone = ($lang === 'ja') ? $has('シリコン') : $has('silicone');
        if (!$has('14') || !$silicone) {
            $why = 'missing 14 / silicone marker'; return false;
        }
        return true;
    }
    if ($slug === 'about-us') {
        $sentence = ($lang === 'ja')
            ? '大人向けシリコンもちもち玩具ブランド'
            : 'adult silicone squishy toy brand';
        if (!$has($sentence)) { $why = 'missing brand sentence'; return false; }
        return true;
    }
    if ($slug === 'faq') {
        if (!$has('PCCC') || !$has('14')) {
            $why = 'missing PCCC / 14 marker'; return false;
        }
        return true;
    }
    if ($slug === 'privacy-policy') {
        $identity = ($lang === 'ja')
            ? ($has('プライバシー') || $has('個人情報'))
            : ($has('privacy') || $has('personal information'));
        if (!$identity) { $why = 'no privacy marker'; return false; }
        return true;
    }
    if ($slug === 'intellectual-property-rights') {
        $identity = ($lang === 'ja')
            ? $has('知的財産')
            : $has('intellectual property');
        if (!$identity) { $why = 'no intellectual-property marker'; return false; }
        return true;
    }
    $why = 'unknown slug'; return false;
}

$errors = array();
foreach (array('pll_get_post_translations', 'pll_get_post_language',
               'pll_set_post_language', 'pll_save_post_translations') as $fn) {
    if (!function_exists($fn))
        $errors[] = "polylang function missing: $fn; cannot link footer translations";
}
if ($errors) {
    foreach ($errors as $e) fwrite(STDERR, "PREFLIGHT FAIL $e\n");
    fwrite(STDERR, "PREFLIGHT FAIL no writes made\n");
    exit(1);
}

// Plan every slug/lang slot BEFORE any write.
// action: keep | link | update | create
$plans = array(); $snapshot = array();
foreach ($lyf_link_pages as $slug => $old_ids) {
    $err = '';
    $ko_row = lyf_link_page_row_by_slug($slug, $err);
    if ($err !== '') { $errors[] = "$slug ko lookup query failed: $err"; continue; }
    if (!$ko_row) {
        if ($slug === 'intellectual-property-rights') {
            // Footer script creates the IP pages; nothing to link yet.
            echo "SKIP $slug ko page absent (DB-confirmed); footer script creates IP pages\n";
            continue;
        }
        $errors[] = "$slug ko page not found by slug; run wp-sync-korean-pages.php first";
        continue;
    }
    $ko_id = (int) $ko_row->ID;
    if ($ko_row->post_status !== 'publish')
        $errors[] = "$slug ko id=$ko_id not published";
    $ko_lang = pll_get_post_language($ko_id);
    if ($ko_lang && $ko_lang !== 'ko')
        $errors[] = "$slug ko id=$ko_id polylang=$ko_lang mismatch; refusing to relabel";
    $orig_group = (array) pll_get_post_translations($ko_id);
    echo "SOURCE $slug ko id=$ko_id polylang=" . ($ko_lang ?: 'none')
        . ' group=' . json_encode($orig_group) . "\n";
    $snapshot[$slug] = array(
        'ko' => array('ID' => $ko_id, 'language' => $ko_lang ?: '',
                      'group' => $orig_group),
        'slots' => array(),
    );
    $plans[$slug] = array('ko_id' => $ko_id, 'slots' => array());

    foreach (array('ja', 'en') as $lang) {
        $linked_id = isset($orig_group[$lang]) ? (int) $orig_group[$lang] : 0;
        // Candidate list in resolution order.
        $candidates = array();
        if ($linked_id) $candidates[] = array('source' => 'linked', 'id' => $linked_id);
        $err = '';
        $slug_row = lyf_link_page_row_by_slug($slug . '-' . $lang, $err);
        if ($err !== '') {
            $errors[] = "$slug $lang {$slug}-{$lang} lookup query failed: $err";
            continue;
        }
        if ($slug_row && (int) $slug_row->ID !== $linked_id)
            $candidates[] = array('source' => 'slug', 'id' => (int) $slug_row->ID, 'row' => $slug_row);
        elseif (!$slug_row)
            echo "ABSENT $slug $lang slug {$slug}-{$lang} confirmed in DB\n";
        $old_id = (int) $old_ids[$lang];
        if ($old_id && $old_id !== $linked_id
            && (!$slug_row || (int) $slug_row->ID !== $old_id))
            $candidates[] = array('source' => 'old-id', 'id' => $old_id);

        $chosen = null; $rejections = array();
        foreach ($candidates as $cand) {
            $pid = (int) $cand['id'];
            $row = isset($cand['row']) ? $cand['row'] : null;
            if (!$row) {
                $err = '';
                $row = lyf_link_page_row_by_id($pid, $err);
                if ($err !== '') {
                    $rejections[] = "{$cand['source']} id=$pid read query failed: $err";
                    continue;
                }
                if (!$row) {
                    $rejections[] = "{$cand['source']} id=$pid missing in DB (not a page)";
                    continue;
                }
            }
            if ($pid === $ko_id || $row->post_name === $slug) {
                $rejections[] = "{$cand['source']} id=$pid is the ko page itself";
                continue;
            }
            if (in_array($row->post_name, $lyf_link_old_brand_slugs, true)) {
                $rejections[] = "{$cand['source']} id=$pid is old slug {$row->post_name}; refusing brand-story fallback";
                continue;
            }
            $pl = pll_get_post_language($pid);
            if ($pl && $pl !== $lang) {
                $rejections[] = "{$cand['source']} id=$pid slug={$row->post_name} polylang=$pl language conflict; refusing to relabel";
                continue;
            }
            if ($cand['source'] !== 'linked') {
                $other = (array) pll_get_post_translations($pid);
                if (!empty($other['ko']) && (int) $other['ko'] !== $ko_id) {
                    $rejections[] = "{$cand['source']} id=$pid already in another translation group ko={$other['ko']}; refusing to steal";
                    continue;
                }
            }
            $why = ''; $fee_ok = true;
            if (!lyf_link_sanity($slug, $lang, $row->post_content, $why, $fee_ok)) {
                $rejections[] = "{$cand['source']} id=$pid slug={$row->post_name} content sanity rejected: $why";
                continue;
            }
            $chosen = array('source' => $cand['source'], 'id' => $pid,
                'row' => $row, 'language' => $pl ?: '', 'fee_ok' => $fee_ok);
            break;
        }
        foreach ($rejections as $r) echo "REJECT $slug $lang $r\n";

        if ($chosen) {
            $row = $chosen['row'];
            $needs_update = $row->post_status !== 'publish' || !$chosen['fee_ok'];
            if ($needs_update && !isset($lyf_link_canonical[$slug][$lang])) {
                $errors[] = "$slug $lang candidate id={$chosen['id']} needs content repair but no canonical body in this script; refusing to hard-link stale content";
                continue;
            }
            $action = $needs_update ? 'update'
                : ($chosen['source'] === 'linked' ? 'keep' : 'link');
            $plans[$slug]['slots'][$lang] = array('action' => $action,
                'id' => $chosen['id'], 'source' => $chosen['source']);
            $snapshot[$slug]['slots'][$lang] = array('existed' => true,
                'ID' => $chosen['id'], 'slug' => $row->post_name,
                'title' => $row->post_title, 'content' => $row->post_content,
                'status' => $row->post_status, 'language' => $chosen['language'],
                'source' => $chosen['source']);
            echo "PLAN $slug $lang $action via {$chosen['source']} id={$chosen['id']}"
                . " slug={$row->post_name} status={$row->post_status}"
                . ' polylang=' . ($chosen['language'] ?: 'none')
                . ' fee_ok=' . ($chosen['fee_ok'] ? 'yes' : 'no') . "\n";
        } elseif (isset($lyf_link_canonical[$slug][$lang])) {
            $plans[$slug]['slots'][$lang] = array('action' => 'create',
                'id' => 0, 'source' => 'create');
            $snapshot[$slug]['slots'][$lang] = array('existed' => false,
                'slug' => $slug . '-' . $lang);
            echo "PLAN $slug $lang create {$slug}-{$lang} (no usable candidate)\n";
        } elseif ($slug === 'about-us') {
            $errors[] = "$slug $lang translation unresolved and no usable candidate; run wp-brand-story-redirect.php first to create/link about-us-$lang, then rerun this script";
        } else {
            $errors[] = "$slug $lang translation unresolved, no usable candidate and no canonical body in this script; refusing to invent a partial translation";
        }
    }
}
if ($errors) {
    foreach ($errors as $e) fwrite(STDERR, "PREFLIGHT FAIL $e\n");
    fwrite(STDERR, "PREFLIGHT FAIL no writes made\n");
    exit(1);
}

// Verified backup before writes.
$backup_ok = true;
if (!lyf_link_backup_readable('lyf_link_footer_translations_backup_20270102')) {
    $backup_ok = lyf_link_backup_verified(
        'lyf_link_footer_translations_backup_20270102', $snapshot);
    if ($backup_ok) echo "BACKUP saved+verified lyf_link_footer_translations_backup_20270102\n";
}
if ($backup_ok) {
    $backup_ok = lyf_link_backup_verified(
        'lyf_link_footer_translations_backup_latest', $snapshot);
    if ($backup_ok) echo "BACKUP saved+verified lyf_link_footer_translations_backup_latest\n";
}
if (!$backup_ok) {
    fwrite(STDERR, "BACKUP FAIL footer-translations snapshot; aborting, no writes made\n");
    exit(1);
}

function lyf_link_rollback($snapshot, $created_ids) {
    global $wpdb;
    $errors = array();
    // Delete pages this run created; DB-verify absence.
    foreach ($created_ids as $slug => $langs) {
        foreach ($langs as $lang => $pid) {
            if (!$pid) continue;
            if (!wp_delete_post($pid, true))
                $errors[] = "rollback delete created $slug $lang id=$pid failed";
            clean_post_cache($pid);
            $err = '';
            $row = lyf_link_db_get_var($wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE ID=%d", $pid), $err);
            if ($err !== '') $errors[] = "rollback created-page absence check query failed $slug $lang id=$pid: $err";
            elseif ($row !== null) $errors[] = "rollback created $slug $lang id=$pid still in DB";
        }
    }
    // Restore pre-existing candidate pages + language.
    foreach ($snapshot as $slug => $snap) {
        foreach ($snap['slots'] as $lang => $slot) {
            if (empty($slot['existed'])) continue;
            $res = wp_update_post(array('ID' => $slot['ID'],
                'post_title' => $slot['title'], 'post_content' => $slot['content'],
                'post_status' => $slot['status'], 'post_name' => $slot['slug']), true);
            if (is_wp_error($res) || !$res)
                $errors[] = "rollback write failed $slug $lang id={$slot['ID']}";
            if ($slot['language'] !== '')
                pll_set_post_language($slot['ID'], $slot['language']);
            clean_post_cache($slot['ID']);
        }
    }
    // Restore each original translation group, then verify.
    foreach ($snapshot as $slug => $snap) {
        $ko_id = (int) $snap['ko']['ID'];
        if ($snap['ko']['language'] !== '')
            pll_set_post_language($ko_id, $snap['ko']['language']);
        $orig = (array) $snap['ko']['group'];
        if (empty($orig['ko'])) $orig = array('ko' => $ko_id);
        pll_save_post_translations($orig);
        clean_post_cache($ko_id);
        $now_group = (array) pll_get_post_translations($ko_id);
        foreach ($orig as $l => $pid) {
            if (!isset($now_group[$l]) || (int) $now_group[$l] !== (int) $pid)
                $errors[] = "rollback translation group mismatch $slug $l expected id=$pid";
        }
        foreach (array('ja', 'en') as $lang) {
            if (!isset($orig[$lang]) && isset($now_group[$lang]))
                $errors[] = "rollback translation group still links $slug $lang id={$now_group[$lang]}";
        }
    }
    // DB read-back verification of restored pages.
    foreach ($snapshot as $slug => $snap) {
        foreach ($snap['slots'] as $lang => $slot) {
            if (empty($slot['existed'])) continue;
            $err = '';
            $row = lyf_link_db_get_row($wpdb->prepare(
                "SELECT post_title, post_content, post_status, post_name FROM {$wpdb->posts} WHERE ID=%d",
                $slot['ID']), $err);
            if ($err !== '') { $errors[] = "rollback readback query failed $slug $lang: $err"; continue; }
            if (!$row) { $errors[] = "rollback readback missing $slug $lang id={$slot['ID']}"; continue; }
            if ($row->post_title !== $slot['title']
                || !hash_equals(hash('sha256', $row->post_content), hash('sha256', $slot['content']))
                || $row->post_status !== $slot['status']
                || $row->post_name !== $slot['slug'])
                $errors[] = "rollback readback mismatch $slug $lang id={$slot['ID']}";
            $pl = pll_get_post_language($slot['ID']);
            if ($slot['language'] !== '' && $pl !== $slot['language'])
                $errors[] = "rollback language mismatch $slug $lang id={$slot['ID']} polylang=" . ($pl ?: 'none');
        }
    }
    if (function_exists('wp_cache_flush')) wp_cache_flush();
    return $errors;
}

// Apply: create / update / link / keep, then link each group.
$fail = array(); $created_ids = array(); $final_ids = array();
foreach ($plans as $slug => $plan) {
    $ko_id = (int) $plan['ko_id'];
    $final_ids[$slug] = array('ko' => $ko_id);
    if ($snapshot[$slug]['ko']['language'] === '')
        pll_set_post_language($ko_id, 'ko');
    foreach (array('ja', 'en') as $lang) {
        $slot = $plan['slots'][$lang];
        $action = $slot['action']; $pid = (int) $slot['id'];
        $cfg = isset($lyf_link_canonical[$slug][$lang])
            ? $lyf_link_canonical[$slug][$lang] : null;
        if ($action === 'create') {
            $res = wp_insert_post(array('post_type' => 'page',
                'post_status' => 'publish', 'post_name' => $slug . '-' . $lang,
                'post_title' => $cfg['title'], 'post_content' => $cfg['body']), true);
            if (is_wp_error($res) || !$res) {
                $fail[] = "create $slug $lang {$slug}-{$lang} failed: "
                    . (is_wp_error($res) ? $res->get_error_message() : 'no id');
                continue;
            }
            $pid = (int) $res;
            $created_ids[$slug][$lang] = $pid;
            echo "CREATED $slug $lang {$slug}-{$lang} id=$pid title={$cfg['title']}\n";
        } elseif ($action === 'update') {
            $res = wp_update_post(array('ID' => $pid, 'post_status' => 'publish',
                'post_title' => $cfg['title'], 'post_content' => $cfg['body']), true);
            if (is_wp_error($res) || !$res) {
                $fail[] = "update $slug $lang id=$pid failed: "
                    . (is_wp_error($res) ? $res->get_error_message() : 'no id');
                continue;
            }
            echo "UPDATED $slug $lang id=$pid title={$cfg['title']} (stale content repaired)\n";
        } elseif ($action === 'link') {
            echo "LINK $slug $lang existing id=$pid via {$slot['source']}, content already correct, not overwritten\n";
        } else {
            echo "KEEP $slug $lang id=$pid already linked with correct content, not overwritten\n";
        }
        if ($pid) {
            pll_set_post_language($pid, $lang);
            clean_post_cache($pid);
            $final_ids[$slug][$lang] = $pid;
        }
    }
    if (isset($final_ids[$slug]['ja'], $final_ids[$slug]['en'])) {
        pll_save_post_translations($final_ids[$slug]);
        clean_post_cache($ko_id);
        echo "LINKED $slug translation group " . json_encode($final_ids[$slug]) . "\n";
    }
}

// Verify every group by translation read-back + DB read-back.
if (!$fail) {
    foreach ($plans as $slug => $plan) {
        $ko_id = (int) $plan['ko_id'];
        $now_group = (array) pll_get_post_translations($ko_id);
        foreach (array('ko', 'ja', 'en') as $lang) {
            if (!isset($now_group[$lang])
                || (int) $now_group[$lang] !== (int) $final_ids[$slug][$lang])
                $fail[] = "verify translation group $slug $lang unresolved after link";
        }
        foreach (array('ja', 'en') as $lang) {
            $pid = (int) $final_ids[$slug][$lang];
            if (pll_get_post_language($pid) !== $lang)
                $fail[] = "verify $slug $lang id=$pid polylang mismatch after link";
            $err = '';
            $row = lyf_link_db_get_row($GLOBALS['wpdb']->prepare(
                "SELECT post_title, post_content, post_status, post_name FROM {$GLOBALS['wpdb']->posts} WHERE ID=%d",
                $pid), $err);
            if ($err !== '') { $fail[] = "verify $slug $lang readback query failed: $err"; continue; }
            if (!$row) { $fail[] = "verify $slug $lang id=$pid missing in DB"; continue; }
            if ($row->post_status !== 'publish')
                $fail[] = "verify $slug $lang id=$pid not published";
            if (in_array($row->post_name, $lyf_link_old_brand_slugs, true))
                $fail[] = "verify $slug $lang id=$pid slug is old {$row->post_name}";
            $why = ''; $fee_ok = true;
            if (!lyf_link_sanity($slug, $lang, $row->post_content, $why, $fee_ok))
                $fail[] = "verify $slug $lang id=$pid content sanity rejected: $why";
            if (!$fee_ok)
                $fail[] = "verify $slug $lang id=$pid shipping fee pair still stale";
            $action = $plan['slots'][$lang]['action'];
            if ($action === 'create' || $action === 'update') {
                $cfg = $lyf_link_canonical[$slug][$lang];
                if ($row->post_title !== $cfg['title']
                    || !hash_equals(hash('sha256', $row->post_content), hash('sha256', $cfg['body'])))
                    $fail[] = "verify $slug $lang id=$pid title/content hash != canonical";
                if ($action === 'create' && $row->post_name !== $slug . '-' . $lang)
                    $fail[] = "verify $slug $lang created slug {$row->post_name} != {$slug}-{$lang}";
            }
            echo "VERIFIED $slug $lang id=$pid slug={$row->post_name} title={$row->post_title}\n";
        }
    }
}
if ($fail) {
    foreach ($fail as $e) fwrite(STDERR, "FAIL $e\n");
    $rb_errors = lyf_link_rollback($snapshot, $created_ids);
    if ($rb_errors) {
        foreach ($rb_errors as $e) fwrite(STDERR, "ROLLBACK FAIL ALARM $e\n");
        fwrite(STDERR, "ROLLBACK NOT VERIFIED footer translations, manual restore required\n");
    } else {
        fwrite(STDERR, "ROLLED BACK footer translations to snapshot, verified by DB read-back\n");
    }
    exit(1);
}
if (function_exists('wp_cache_flush')) wp_cache_flush();
echo 'OK footer translation groups complete '
    . json_encode($final_ids)
    . '; now run wp-footer-shopify-sync.php, then flush page cache before visitor check' . "\n";
