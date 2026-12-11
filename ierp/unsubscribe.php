<?php
// 수신거부: 받는 사람이 누르면 확인 후 '거부'로 바꿈 (메일 프로그램의 링크 미리 열기로 잘못 처리되지 않게 버튼 한 번 더)
require __DIR__ . '/lib.php';
$t = isset($_REQUEST['t']) ? (string)$_REQUEST['t'] : ''; $done = false; $err = '';
try {
    $pdo = ierp_db(); $s = ierp_send_by_token($pdo, $t); $mkt = ierp_setting($pdo, 'mkt', array());
    if (!$s) $err = '이미 처리되었거나 잘못된 주소입니다.';
    elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $c = ierp_get_row($pdo, 'mktContacts', $s['contactId']);
        if ($c) { $c['consent'] = '거부'; $c['unsubscribedAt'] = date('c'); ierp_upsert($pdo, 'mktContacts', $c, 'unsubscribe'); }
        $s['unsubscribed'] = true; ierp_upsert($pdo, 'mktSends', $s, 'unsubscribe');
        $done = true;
    }
} catch (Exception $e) { $err = '잠시 후 다시 시도해 주세요.'; }
$company = isset($mkt['company']) ? $mkt['company'] : '';
?><!doctype html><html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>수신거부</title>
<style>body{margin:0;background:#f4f5f4;font-family:'Malgun Gothic','Apple SD Gothic Neo',sans-serif;color:#1c211e}.c{max-width:440px;margin:12vh auto;background:#fff;border:1px solid #e4e7e4;border-radius:12px;padding:28px 24px;text-align:center}h1{font-size:20px;margin:0 0 10px}p{color:#4c5650;line-height:1.7}button{background:#2f6b4f;color:#fff;border:0;border-radius:8px;padding:12px 22px;font-size:15px;cursor:pointer}</style></head>
<body><div class="c">
<?php if ($err): ?><h1>확인할 수 없습니다</h1><p><?= ierp_h($err) ?></p>
<?php elseif ($done): ?><h1>수신거부되었습니다</h1><p><?= ierp_h($s['email']) ?> 주소로는 <?= ierp_h($company) ?>의 홍보 메일을 더 보내지 않습니다.</p>
<?php else: ?><h1>홍보 메일 수신거부</h1><p><b><?= ierp_h($s['email']) ?></b> 주소로 <?= ierp_h($company) ?>의 홍보 메일을 더 받지 않으시려면 아래 버튼을 눌러 주세요.</p>
<form method="post"><input type="hidden" name="t" value="<?= ierp_h($t) ?>"><button>수신거부하기</button></form><?php endif; ?>
</div></body></html>
