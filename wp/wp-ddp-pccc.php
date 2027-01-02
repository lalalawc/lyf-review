<?php
// WP: 통관 안내 + PCCC 통관 안내突出 (idempotent)
// 실행: cd /var/www/wp-test && wp db export ~/wp-backups/ddp-pccc/db.sql && wp eval-file wp-ddp-pccc.php
// GPT 629e78f #17: 草稿不擅自 publish。pccc-guide 已存在为草稿时只更新正文、
//   保持原状态; 不存在时默认建草稿。显式确认发布: wp eval-file wp-ddp-pccc.php -- --publish-draft
//   其余产品/页面只改 post_content, 不动 post_status。
// GPT 629e78f #23: PCCC 续期文案统一中性口径(生日±30天续期、逾期可能注销),
//   与 shopify-pages-source.py / fix-content.php 归一化文案一致。
// GPT P2-14 + P2-12: whole-batch plan + backup first. Every target's
//   original content/status/title/slug/type (and pccc-guide absence)
//   is merged into lyf_ddp_pccc_backup_20270102 (first-seen wins),
//   persisted + read-back verified BEFORE any write. Preflight
//   failure (missing target / unmarked residual block) aborts with
//   zero writes. Any mid-batch write/read-back/final-verify failure
//   rolls back every page already changed this run, deletes a
//   pccc-guide created this run, restores a status changed this run,
//   verifies the rollback, and exits non-zero.
//   Stable marker <!-- lyf:ddp-pccc-highlight:v1 --> prefixes new
//   blocks; duplicate blocks (exact copies, edited copies, or a copy
//   nested inside another highlight div) are deduplicated to exactly
//   one, keeping the first and preserving surrounding content.
// Backup expiry: delete lyf_ddp_pccc_backup_20270102 within 30 days /
//   after visitor verify (wp option delete ...). Legacy per-post
//   _lyf_backup_<time> meta from earlier versions is left untouched.
// 注意: 必须在 grok-fix 的 wp-sync.php 之后跑 (那个会覆盖产品描述/PCCC页), 本脚本幂等可重跑
if (!defined('ABSPATH')) { fwrite(STDERR, "run via wp eval-file\n"); exit(1); }
global $wpdb;
$lyf_ddp_marker = '<!-- lyf:ddp-pccc-highlight:v1 -->';
$lyf_legacy_block = '<div id="ddp-pccc-highlight" style="background:#FFF7E8;border:1px solid #F0D9A8;border-radius:12px;padding:16px 18px;margin:0 0 20px;">'
 . '<p style="font-size:15px;line-height:1.7;color:#2e2a24;margin:0 0 8px;"><strong>배송·통관 안내</strong><br>표시 가격 기준으로 배송되며, 미화 150달러 이하 주문은 별도 관세 없이 받으실 수 있습니다. 150달러를 초과하는 주문은 전체 금액(CIF 기준)에 관세·부가세가 부과될 수 있으며, 이 초과분은 결제 가격에 포함되지 않아 수령인이 부담하실 수 있습니다. 결제 전 주문 금액을 확인해 주세요.</p>'
 . '<p style="font-size:14px;line-height:1.8;color:#5c5147;margin:0 0 8px;"><strong>개인통관고유부호(PCCC) 입력 필수</strong> — 한국 주소 주문은 결제 시 P로 시작하는 13자리 PCCC가 필요합니다. 없으시면 <a href="/pccc-guide/"><strong>무료 발급 안내(약 1분)</strong></a>를 먼저 확인해 주세요. 성명·전화번호·수령 우편번호가 PCCC 등록 정보와 일치해야 통관이 지연되지 않습니다.</p>'
 . '<p style="font-size:13.5px;line-height:1.7;color:#5c5147;margin:0;">출고 1–2영업일 + 배송 5–10영업일 · ₩49,900 이상 무료배송</p></div>';
$block = $lyf_ddp_marker . $lyf_legacy_block;
$guide = $block
 . '<h2>개인통관고유부호(PCCC) 안내</h2>'
 . '<p>한국 주소로 배송받는 주문은 결제 시 개인통관고유부호(PCCC) 입력이 필수입니다. P로 시작하는 13자리 번호이며, 입력하지 않으면 결제가 진행되지 않습니다. 주민등록번호 대신 통관에만 사용하는 번호입니다.</p>'
 . '<h3>발급 방법 (무료, 약 1분)</h3><ol>'
 . '<li>한국 관세청 UNI-PASS(<a href="https://unipass.customs.go.kr" target="_blank" rel="noopener">unipass.customs.go.kr</a>) 또는 모바일 관세청 앱에 접속합니다.</li>'
 . '<li>본인 인증(휴대폰·공동인증서 등) 후 개인통관고유부호 발급을 신청합니다.</li>'
 . '<li>발급된 P로 시작하는 13자리 번호를 주문 시 정확히 입력해 주세요.</li></ol>'
 . '<h3>꼭 확인해 주세요</h3><ul>'
 . '<li>주문자 성명·전화번호·수령 우편번호가 PCCC 등록 정보와 일치해야 통관이 원활합니다. 정보가 다르면 통관이 지연될 수 있습니다.</li>'
 . '<li>개인통관고유부호(PCCC)가 없는 외국인 수령인은 여권번호를 입력해 주세요. 결제 단계에서는 입력값의 형식만 확인하며, 실제 통관 시에는 세관이 본인 정보와 대조해 확인하므로 정보가 다르면 통관이 지연될 수 있습니다.</li>'
 . '<li>PCCC는 매년 본인 생일 전후 30일 이내에 갱신해 주세요. 갱신 기간이 지나면 PCCC가 해지될 수 있으니, 주문 전에 유효한지 확인해 주세요.</li>'
 . '<li>갱신·정보 변경 후에는 관세청이 이메일로 보내는 일회성 인증번호 입력이 필요할 수 있습니다.</li>'
 . '<li>PCCC는 통관 용도로만 사용되며, 마케팅에 사용하지 않습니다.</li></ul>'
 . '<p>문의: support@littleyellowflower.com (평일 10:00–18:00 KST, 영업일 이내 답변)</p>';

function lyf_ddp_marker_count($content) {
    return substr_count((string) $content, 'id="ddp-pccc-highlight"');
}
// Remove duplicate highlight blocks, keeping the first. Exact copies
// first; remaining edited/nested copies via matching-</div> span
// removal (depth-aware, so a block nested inside another highlight
// div is removed without touching the outer block or page content).
// Returns array(cleaned_content, removed_count, error_string).
function lyf_ddp_dedupe($content, $block, $legacy_block, $marker) {
    $removed = 0;
    if (lyf_ddp_marker_count($content) <= 1) return array($content, 0, '');
    foreach (array($block, $legacy_block) as $variant) {
        while (lyf_ddp_marker_count($content) > 1) {
            $first = strpos($content, 'id="ddp-pccc-highlight"');
            $positions = array(); $offset = 0;
            while (($pos = strpos($content, $variant, $offset)) !== false) {
                $positions[] = $pos; $offset = $pos + 1;
            }
            $victim = null;
            foreach ($positions as $pos) {
                // Keep the copy that contains the first marker.
                if ($pos <= $first && $first < $pos + strlen($variant)) continue;
                $victim = $pos;
            }
            if ($victim === null) break;
            $content = substr($content, 0, $victim)
                . substr($content, $victim + strlen($variant));
            $removed++;
        }
    }
    // Edited / nested variants: remove the LAST highlight div span.
    $guard = 0;
    while (lyf_ddp_marker_count($content) > 1) {
        if (++$guard > 50) return array($content, $removed, 'dedupe loop guard tripped');
        $starts = array(); $offset = 0;
        while (($pos = strpos($content, '<div id="ddp-pccc-highlight"', $offset)) !== false) {
            $starts[] = $pos; $offset = $pos + 1;
        }
        if (count($starts) <= 1) break;
        $start = $starts[count($starts) - 1];
        // Include a stable-marker comment directly before the div.
        $span_start = $start;
        $marker_pos = strrpos(substr($content, 0, $start), $marker);
        if ($marker_pos !== false
            && trim(substr($content, $marker_pos + strlen($marker), $start - $marker_pos - strlen($marker))) === '') {
            $span_start = $marker_pos;
        }
        // Find matching </div> with depth counting.
        $depth = 0; $pos = $start; $span_end = null;
        while (preg_match('/<div\b[^>]*>|<\/div\s*>/i', $content, $m, PREG_OFFSET_CAPTURE, $pos)) {
            $tag = $m[0][0]; $tag_pos = $m[0][1];
            if (stripos($tag, '</div') === 0) {
                $depth--;
                if ($depth === 0) { $span_end = $tag_pos + strlen($tag); break; }
            } else {
                $depth++;
            }
            $pos = $tag_pos + strlen($tag);
        }
        if ($span_end === null) {
            return array($content, $removed, 'duplicate highlight div has no matching </div>');
        }
        $content = substr($content, 0, $span_start) . substr($content, $span_end);
        $removed++;
    }
    if (lyf_ddp_marker_count($content) !== 1) {
        return array($content, $removed, 'marker count still '
            . lyf_ddp_marker_count($content) . ' after dedupe');
    }
    return array($content, $removed, '');
}
function lyf_ddp_backup_verified($name, $value) {
    global $wpdb;
    update_option($name, $value, false);
    wp_cache_delete($name, 'options');
    wp_cache_delete('alloptions', 'options');
    $wpdb->last_error = '';
    $raw = $wpdb->get_var($wpdb->prepare(
        "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $name));
    if ($wpdb->last_error !== '' || $raw === null) return false;
    return hash_equals(hash('sha256', serialize(maybe_unserialize($raw))),
                       hash('sha256', serialize($value)));
}
function lyf_ddp_find_guide() {
    $exist = get_page_by_path('pccc-guide', OBJECT, 'page');
    if (!$exist) {
        $found = get_posts(array('post_type' => 'page', 'name' => 'pccc-guide',
            'post_status' => array('publish', 'draft', 'private', 'pending'),
            'posts_per_page' => 1));
        $exist = $found ? $found[0] : null;
    }
    return $exist;
}

$publish_draft = isset($args) && is_array($args) && in_array('--publish-draft', $args, true);
// ---- whole-batch plan (no writes yet) ----
$targets = array(
    array(10, 'product'), array(11, 'product'), array(12, 'product'),
    array(13, 'product'), array(14, 'product'),
    array(15, 'shipping-page'), array(19, 'faq-page'),
);
$exist = lyf_ddp_find_guide();
if ($exist) $targets[] = array((int) $exist->ID, 'pccc-guide');
$plan = array(); $preflight_fail = 0;
foreach ($targets as $t) {
    list($id, $label) = $t;
    $p = get_post($id);
    if (!$p) {
        echo "$label $id NOT FOUND (preflight)\n"; $preflight_fail++; continue;
    }
    $count = lyf_ddp_marker_count($p->post_content);
    if ($count === 0 && strpos($p->post_content, 'DDP 배송') !== false) {
        echo "$label $id WARN 疑似突出块残留(无标记), 跳过待人工核对 (preflight)\n";
        $preflight_fail++; continue;
    }
    if ($count === 0) {
        $action = 'prepend'; $expected = $block . $p->post_content;
    } elseif ($count === 1) {
        $action = 'skip'; $expected = $p->post_content;
    } else {
        list($expected, $removed_n, $dedupe_err) =
            lyf_ddp_dedupe($p->post_content, $block, $lyf_legacy_block, $lyf_ddp_marker);
        if ($dedupe_err !== '') {
            echo "$label $id FAIL dedupe: $dedupe_err (preflight)\n";
            $preflight_fail++; continue;
        }
        $action = 'dedupe';
        echo "$label $id plan dedupe duplicates=$count removed=$removed_n\n";
    }
    $plan[$id] = array('label' => $label, 'action' => $action,
        'orig_content' => $p->post_content, 'orig_status' => $p->post_status,
        'title' => $p->post_title, 'slug' => $p->post_name,
        'type' => $p->post_type, 'expected' => $expected);
    echo "PLAN $label $id action=$action status={$p->post_status}\n";
}
$guide_create = !$exist;
$guide_status = $publish_draft ? 'publish' : 'draft';
if ($guide_create) echo "PLAN pccc-guide create as $guide_status\n";
elseif ($exist->post_status !== 'publish' && $publish_draft) echo "PLAN pccc-guide publish (--publish-draft confirmed)\n";
elseif ($exist->post_status !== 'publish') echo "pccc-guide kept as {$exist->post_status} (not published; re-run with -- --publish-draft to publish)\n";
if ($preflight_fail > 0) {
    fwrite(STDERR, "PREFLIGHT FAIL failures=$preflight_fail; aborting, no writes made\n");
    exit(1);
}
// ---- batch backup first, read-back verified ----
$backup = get_option('lyf_ddp_pccc_backup_20270102', array());
if (!is_array($backup)) $backup = array();
foreach ($plan as $id => $d) {
    if (!isset($backup[$id])) {
        $backup[$id] = array('label' => $d['label'], 'title' => $d['title'],
            'slug' => $d['slug'], 'type' => $d['type'],
            'status' => $d['orig_status'], 'content' => $d['orig_content']);
    }
}
if ($guide_create && !isset($backup['pccc-guide'])) {
    $backup['pccc-guide'] = array('absent' => true, 'slug' => 'pccc-guide');
}
if (!lyf_ddp_backup_verified('lyf_ddp_pccc_backup_20270102', $backup)) {
    fwrite(STDERR, "BACKUP FAIL lyf_ddp_pccc_backup_20270102 not persisted/read-back; aborting, no writes made\n");
    exit(1);
}
echo "BACKUP saved+verified lyf_ddp_pccc_backup_20270102 entries=" . count($backup) . "\n";
// ---- apply batch; any failure rolls back everything done ----
$lyf_fail = 0; $done = array(); $created_guide_id = 0; $guide_id = $exist ? (int) $exist->ID : 0;
foreach ($plan as $id => $d) {
    if ($d['action'] === 'skip') { echo "{$d['label']} $id skip (already)\n"; continue; }
    $r = wp_update_post(array('ID' => $id, 'post_content' => $d['expected']), true);
    if (is_wp_error($r)) {
        echo "{$d['label']} $id FAIL " . $r->get_error_message() . "\n"; $lyf_fail++; break;
    }
    clean_post_cache($id);
    $back = get_post($id);
    if (!$back || $back->post_content !== $d['expected']
        || $back->post_status !== $d['orig_status']
        || lyf_ddp_marker_count($back->post_content) !== 1) {
        echo "{$d['label']} $id FAIL readback mismatch\n";
        $done[$id] = $d; $lyf_fail++; break;
    }
    $done[$id] = $d;
    echo "{$d['label']} $id ok action={$d['action']} (status kept: {$d['orig_status']})\n";
}
if ($lyf_fail === 0 && $guide_create) {
    $id = wp_insert_post(array('post_type' => 'page',
        'post_title' => '개인통관고유부호(PCCC) 안내',
        'post_name' => 'pccc-guide', 'post_content' => $guide,
        'post_status' => $guide_status), true);
    if (is_wp_error($id) || !$id) {
        echo 'pccc-guide FAIL create ' . (is_wp_error($id) ? $id->get_error_message() : 'no id') . "\n";
        $lyf_fail++;
    } else {
        $created_guide_id = (int) $id; $guide_id = (int) $id;
        clean_post_cache($id);
        $back = get_post($id);
        if (!$back || $back->post_content !== $guide
            || $back->post_status !== $guide_status
            || $back->post_name !== 'pccc-guide'
            || lyf_ddp_marker_count($back->post_content) !== 1) {
            echo "pccc-guide FAIL create readback mismatch\n"; $lyf_fail++;
        } else {
            echo "pccc-guide created $id as $guide_status"
                . ($publish_draft ? ' (--publish-draft confirmed)'
                   : ' (publish later or re-run with -- --publish-draft)') . "\n";
        }
    }
}
if ($lyf_fail === 0 && $exist && $exist->post_status !== 'publish' && $publish_draft) {
    $r = wp_update_post(array('ID' => $guide_id, 'post_status' => 'publish'), true);
    clean_post_cache($guide_id);
    if (is_wp_error($r) || get_post_status($guide_id) !== 'publish') {
        echo "pccc-guide FAIL publish-draft\n";
        if (!isset($done[$guide_id])) $done[$guide_id] = $plan[$guide_id];
        $lyf_fail++;
    } else {
        if (!isset($done[$guide_id])) $done[$guide_id] = $plan[$guide_id];
        echo "pccc-guide published (--publish-draft confirmed)\n";
    }
}
// ---- final verify whole batch ----
if ($lyf_fail === 0) {
    foreach ($plan as $id => $d) {
        clean_post_cache($id);
        $back = get_post($id);
        $want_status = ($id === $guide_id && $publish_draft && $exist)
            ? 'publish' : $d['orig_status'];
        if (!$back || lyf_ddp_marker_count($back->post_content) !== 1
            || $back->post_status !== $want_status) {
            echo "VERIFY FAIL {$d['label']} $id marker/status mismatch\n"; $lyf_fail++;
        }
    }
    $g = lyf_ddp_find_guide();
    if (!$g || lyf_ddp_marker_count($g->post_content) !== 1) {
        echo "VERIFY FAIL pccc-guide missing or marker count != 1\n"; $lyf_fail++;
    }
}
echo "store notice: skipped (lyf-notice.php ko-only)\n";
if ($lyf_fail > 0) {
    // Roll back: created guide deleted, changed pages restored
    // (content + status), each verified by read-back.
    $rb_errors = array();
    if ($created_guide_id) {
        $r = wp_delete_post($created_guide_id, true);
        clean_post_cache($created_guide_id);
        if (!$r || get_post($created_guide_id)) {
            $rb_errors[] = "created pccc-guide $created_guide_id not deleted in rollback";
        }
    }
    foreach (array_reverse($done, true) as $id => $d) {
        $r = wp_update_post(array('ID' => $id,
            'post_content' => $d['orig_content'],
            'post_status' => $d['orig_status']), true);
        clean_post_cache($id);
        $back = get_post($id);
        if (is_wp_error($r) || !$back
            || $back->post_content !== $d['orig_content']
            || $back->post_status !== $d['orig_status']) {
            $rb_errors[] = "{$d['label']} $id rollback content/status mismatch";
        }
    }
    if ($rb_errors) {
        foreach ($rb_errors as $e) fwrite(STDERR, "ROLLBACK FAIL ALARM $e\n");
        fwrite(STDERR, "WP DDP PCCC FAIL failures=$lyf_fail ROLLBACK NOT VERIFIED errors="
            . count($rb_errors) . " manual restore required from lyf_ddp_pccc_backup_20270102\n");
        exit(1);
    }
    echo "ROLLBACK VERIFIED " . count($done) . " changed pages restored"
        . ($created_guide_id ? ", created pccc-guide deleted" : '') . "\n";
    echo "done WITH $lyf_fail FAILURES rolled back and verified\n";
    exit(1);
}
echo "done\n";
exit(0);
