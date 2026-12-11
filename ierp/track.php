<?php
// 열람 확인: 메일 속 1픽셀 이미지가 열릴 때 기록
require __DIR__ . '/lib.php';
header('Content-Type: image/gif'); header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0'); header('Pragma: no-cache');
try {
    if (ierp_installed()) {
        $pdo = ierp_db(); $s = ierp_send_by_token($pdo, isset($_GET['t']) ? $_GET['t'] : '');
        if ($s && $s['status'] === '발송완료') {
            if (!$s['openedAt']) $s['openedAt'] = date('c');
            $s['openCount'] = (int)$s['openCount'] + 1; $s['lastOpenAt'] = date('c');
            ierp_upsert($pdo, 'mktSends', $s, 'track');
        }
    }
} catch (Exception $e) { error_log('[i-ERP track] ' . $e->getMessage()); }
echo base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
