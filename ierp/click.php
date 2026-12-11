<?php
// 링크 클릭 기록 후 원래 주소로 이동 (서명이 맞는 주소만 이동해서 악용을 막음)
require __DIR__ . '/lib.php';
$t = isset($_GET['t']) ? $_GET['t'] : ''; $u = isset($_GET['u']) ? $_GET['u'] : ''; $s = isset($_GET['s']) ? $_GET['s'] : '';
if (!ierp_installed() || !preg_match('#^https?://#i', $u) || !hash_equals(ierp_link_sig($t, $u), (string)$s)) { http_response_code(400); exit('잘못된 링크입니다.'); }
try {
    $pdo = ierp_db(); $row = ierp_send_by_token($pdo, $t);
    if ($row) { $row['clickCount'] = (int)$row['clickCount'] + 1; if (!$row['openedAt']) $row['openedAt'] = date('c'); $row['openCount'] = max(1, (int)$row['openCount']); ierp_upsert($pdo, 'mktSends', $row, 'click'); }
} catch (Exception $e) { error_log('[i-ERP click] ' . $e->getMessage()); }
header('Location: ' . $u, true, 302);
