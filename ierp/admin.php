<?php
// 관리 메뉴: 직원 계정, 메일 발송 설정, 백업, 예시 데이터 정리
require __DIR__ . '/lib.php';
$me = ierp_require_admin('관리');
$pdo = ierp_db(); $msg = ''; $err = ''; $log = '';

if (isset($_GET['backup'])) {
    $out = array('exported_at' => date('c'), 'data' => array());
    foreach (ierp_schema() as $col => $m) $out['data'][$col] = ierp_all_rows($pdo, $col);
    $out['settings'] = array('permissions' => ierp_setting($pdo, 'permissions'), 'mkt' => ierp_setting($pdo, 'mkt'), 'counters' => ierp_setting($pdo, 'counters'));
    header('Content-Type: application/json; charset=utf-8'); header('Content-Disposition: attachment; filename="ierp-backup-' . date('Ymd-His') . '.json"');
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT); exit;
}
$smtp = ierp_setting($pdo, 'smtp', array('host' => '', 'port' => 587, 'secure' => 'tls', 'user' => '', 'pass' => '', 'delayMs' => 300));
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    ierp_check_csrf(); $act = $_POST['act'] ?? '';
    if ($act === 'account') {
        $eid = (string)$_POST['eid']; $u = trim((string)$_POST['username']); $p = (string)$_POST['password'];
        $e = ierp_employee($pdo, $eid);
        if (!$e) $err = '직원을 찾지 못했습니다.';
        elseif (!preg_match('/^[A-Za-z0-9_.\-]{3,50}$/', $u)) $err = '아이디는 영문·숫자 3자 이상으로 정하세요.';
        elseif (strlen($p) < 8) $err = '비밀번호는 8자 이상으로 정하세요.';
        else {
            $st = $pdo->prepare('SELECT employee_id FROM ierp_users WHERE username=?'); $st->execute(array($u)); $owner = $st->fetchColumn();
            if ($owner && $owner !== $eid) $err = "아이디 '$u'는 다른 직원이 쓰고 있습니다.";
            else {
                $pdo->prepare('DELETE FROM ierp_users WHERE employee_id=? AND username<>?')->execute(array($eid, $u));
                $pdo->prepare('INSERT INTO ierp_users (username, password_hash, employee_id) VALUES (?,?,?) ON DUPLICATE KEY UPDATE password_hash=VALUES(password_hash)')->execute(array($u, password_hash($p, PASSWORD_DEFAULT), $eid));
                if (($e['userId'] ?? '') !== $u) { $e['userId'] = $u; ierp_upsert($pdo, 'employees', $e, $me['name']); }
                $msg = "{$e['name']}님 계정(아이디 $u)의 비밀번호를 정했습니다. 직원에게 아이디와 비밀번호를 알려 주세요.";
            }
        }
    } elseif ($act === 'unlink') {
        $eid = (string)$_POST['eid'];
        if ($eid === $me['id']) $err = '내 계정은 지울 수 없습니다.';
        else { $pdo->prepare('DELETE FROM ierp_users WHERE employee_id=?')->execute(array($eid)); $msg = '로그인 계정을 지웠습니다. 직원 정보는 그대로 남아 있습니다.'; }
    } elseif ($act === 'smtp' || $act === 'smtptest') {
        foreach (array('host', 'secure', 'user', 'siteUrl') as $k) $smtp[$k] = trim((string)($_POST[$k] ?? ''));
        $smtp['port'] = (int)$_POST['port']; $smtp['delayMs'] = max(0, min(5000, (int)$_POST['delayMs'])); $smtp['insecure'] = !empty($_POST['insecure']);
        if (($_POST['pass'] ?? '') !== '') $smtp['pass'] = (string)$_POST['pass'];
        ierp_setting_set($pdo, 'smtp', $smtp); $msg = '메일 발송 설정을 저장했습니다.';
        if ($act === 'smtptest') {
            $to = trim((string)$_POST['testTo']); $mkt = ierp_setting($pdo, 'mkt', array());
            if (!filter_var($to, FILTER_VALIDATE_EMAIL)) $err = '테스트 메일을 받을 주소를 정확히 입력하세요.';
            elseif (empty($mkt['fromEmail'])) $err = 'i-ERP의 [이메일 템플릿] 화면 아래 ‘발신자 정보’에서 보내는 이메일을 먼저 저장하세요.';
            else {
                $cli = new IerpSmtp($smtp);
                try { $cli->open(); $cli->send($mkt['fromEmail'], $mkt['fromName'] ?: ($mkt['company'] ?? 'i-ERP'), $to, '[i-ERP] 메일 발송 테스트', '<html><body><p>i-ERP 메일 발송 설정이 정상입니다.</p><p>' . date('Y-m-d H:i:s') . '</p></body></html>'); $cli->close(); $msg = "$to 로 테스트 메일을 보냈습니다. 받은편지함(또는 스팸함)을 확인하세요."; }
                catch (Exception $e) { $err = $e->getMessage(); $log = implode("\n", $cli->log); }
            }
        }
    } elseif ($act === 'tick') {
        $r = ierp_mail_tick($pdo, 200); $msg = '발송 처리: ' . $r['msg'];
    } elseif ($act === 'clear_sample') {
        $n = 0; foreach (ierp_schema() as $col => $m) $n += $pdo->exec('DELETE FROM ' . ierp_table($col) . " WHERE sys_updated_by='sample'");
        $msg = "예시 데이터 {$n}건을 지웠습니다. 직접 입력하거나 가져온 자료는 그대로입니다.";
    }
}
$emps = ierp_all_rows($pdo, 'employees');
usort($emps, function ($a, $b) { return strcmp($a['dept'] . $a['name'], $b['dept'] . $b['name']); });
$accts = array(); foreach ($pdo->query('SELECT * FROM ierp_users')->fetchAll() as $u) $accts[$u['employee_id']] = $u;
$counts = array(); $sampleN = 0;
foreach (ierp_schema() as $col => $m) { $counts[$col] = (int)$pdo->query('SELECT COUNT(*) FROM ' . ierp_table($col))->fetchColumn(); $sampleN += (int)$pdo->query('SELECT COUNT(*) FROM ' . ierp_table($col) . " WHERE sys_updated_by='sample'")->fetchColumn(); }
$queue = (int)$pdo->query("SELECT COUNT(*) FROM ierp_mkt_sends WHERE status='발송대기'")->fetchColumn();
$lastTick = ierp_setting($pdo, 'mail_last_tick', '');
$csrf = ierp_h(ierp_csrf());
ierp_page_head('관리');
if ($msg) echo '<section class="card ok"><p>' . ierp_h($msg) . '</p></section>';
if ($err) echo '<section class="card err"><p>' . ierp_h($err) . '</p>' . ($log ? '<details><summary>메일 서버와 주고받은 기록</summary><pre>' . ierp_h($log) . '</pre></details>' : '') . '</section>';
?>
<section class="card"><h2>바로가기</h2>
  <div class="next"><a class="btn primary" href="./">i-ERP 열기</a><a class="btn" href="import.php">기존 DB에서 자료 가져오기</a><a class="btn" href="admin.php?backup=1">전체 백업 내려받기</a></div>
  <?php if ($sampleN): ?><form method="post" class="row" style="margin-top:12px"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="clear_sample"><span class="muted">설치할 때 넣은 예시 데이터가 <?= $sampleN ?>건 있습니다.</span><button class="btn sm" onclick="return confirm('예시 데이터를 모두 지울까요?')">예시 데이터 지우기</button></form><?php endif; ?>
</section>

<section class="card"><h2>직원 계정</h2>
  <p class="muted">i-ERP에 로그인할 아이디와 비밀번호를 직원마다 정합니다. 직원 추가와 부서·관리등급 변경은 i-ERP의 <b>사원관리</b> 메뉴에서 합니다. 관리등급이 <b>전산·대표이사</b>인 직원만 이 관리 메뉴에 들어올 수 있습니다.</p>
  <div class="tbl"><table><tr><th>이름</th><th>부서</th><th>관리등급</th><th>로그인 계정</th><th>아이디 · 새 비밀번호</th><th></th></tr>
  <?php foreach ($emps as $e): $ac = $accts[$e['id']] ?? null; ?>
    <tr><td><b><?= ierp_h($e['name']) ?></b> <small><?= ierp_h($e['position']) ?></small></td><td><?= ierp_h($e['dept']) ?></td><td><?= ierp_h($e['access'] ?: '부서') ?></td>
      <td><?= $ac ? '<span class="pill y">있음</span><small>' . ($ac['last_login'] ? '최근 로그인 ' . ierp_h(substr($ac['last_login'], 0, 16)) : '아직 로그인 안 함') . '</small>' : '<span class="pill n">없음</span>' ?></td>
      <td><form method="post" class="row" autocomplete="off"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="account"><input type="hidden" name="eid" value="<?= ierp_h($e['id']) ?>">
        <input name="username" value="<?= ierp_h($ac['username'] ?? ($e['userId'] ?: '')) ?>" placeholder="아이디" style="width:110px"><input type="password" name="password" placeholder="새 비밀번호 8자 이상" autocomplete="new-password" style="width:170px"><button class="btn sm"><?= $ac ? '비밀번호 변경' : '계정 만들기' ?></button></form></td>
      <td><?php if ($ac && $e['id'] !== $me['id']): ?><form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="unlink"><input type="hidden" name="eid" value="<?= ierp_h($e['id']) ?>"><button class="btn sm" onclick="return confirm('<?= ierp_h($e['name']) ?>님의 로그인 계정을 지울까요?')">계정 삭제</button></form><?php endif; ?></td></tr>
  <?php endforeach; ?></table></div>
</section>

<section class="card" id="mail"><h2>메일 발송 설정 (SMTP)</h2>
  <p class="muted">홍보메일을 보낼 회사 메일 계정입니다. 보내는 사람 이름·주소는 i-ERP의 [이메일 템플릿] 화면 아래 ‘발신자 정보’에서 정합니다. Gmail·네이버는 계정 보안 설정에서 <b>앱 비밀번호</b>(또는 SMTP 사용)를 켠 뒤 그 비밀번호를 넣어야 합니다.</p>
  <div class="next" style="margin:6px 0 10px"><span class="muted">자주 쓰는 설정:</span>
    <?php foreach (array('Gmail/구글워크스페이스' => array('smtp.gmail.com', 587, 'tls'), '네이버웍스' => array('smtp.worksmobile.com', 465, 'ssl'), '네이버 메일' => array('smtp.naver.com', 465, 'ssl'), '다음·카카오' => array('smtp.daum.net', 465, 'ssl'), 'Microsoft 365' => array('smtp.office365.com', 587, 'tls')) as $n => $s) echo '<button type="button" class="btn sm" onclick="var f=document.getElementById(\'smtpf\');f.host.value=\'' . $s[0] . '\';f.port.value=\'' . $s[1] . '\';f.secure.value=\'' . $s[2] . '\'">' . $n . '</button>'; ?></div>
  <form method="post" id="smtpf" class="form" autocomplete="off"><input type="hidden" name="csrf" value="<?= $csrf ?>">
    <div class="grid">
      <label>SMTP 서버<input name="host" value="<?= ierp_h($smtp['host']) ?>" placeholder="smtp.gmail.com"></label>
      <label>포트<input name="port" value="<?= ierp_h($smtp['port']) ?>"></label>
      <label>보안 연결<select name="secure"><?php foreach (array('tls' => 'STARTTLS (보통 587)', 'ssl' => 'SSL (보통 465)', 'none' => '없음 (사내 메일서버)') as $k => $l) echo '<option value="' . $k . '"' . (($smtp['secure'] ?? '') === $k ? ' selected' : '') . '>' . $l . '</option>'; ?></select></label>
      <label>메일 계정(아이디)<input name="user" value="<?= ierp_h($smtp['user']) ?>" placeholder="sales@회사도메인"></label>
      <label>비밀번호 / 앱 비밀번호<input type="password" name="pass" placeholder="<?= !empty($smtp['pass']) ? '저장됨 (바꿀 때만 입력)' : '' ?>" autocomplete="new-password"></label>
      <label>메일 사이 간격(ms)<input name="delayMs" value="<?= ierp_h($smtp['delayMs'] ?? 300) ?>"><small>메일 서버가 대량 발송을 막지 않도록 천천히 보냅니다</small></label>
      <label>사이트 주소(선택)<input name="siteUrl" value="<?= ierp_h($smtp['siteUrl'] ?? '') ?>" placeholder="<?= ierp_h(ierp_site_url()) ?>"><small>비워 두면 설치 때 정한 주소를 씁니다</small></label>
      <label class="inline"><input type="checkbox" name="insecure" value="1" <?= !empty($smtp['insecure']) ? 'checked' : '' ?>> 인증서 검사 끄기 (사내 메일서버가 자체 인증서일 때만)</label>
    </div>
    <div class="next"><button class="btn primary" name="act" value="smtp">저장</button><input name="testTo" placeholder="테스트 메일 받을 주소" style="width:220px"><button class="btn" name="act" value="smtptest">저장하고 테스트 메일 보내기</button></div>
  </form>
  <h3>발송 상태</h3>
  <p>발송 대기 <b><?= number_format($queue) ?></b>통 · 마지막 발송 처리 <b><?= $lastTick ? ierp_h(substr(str_replace('T', ' ', $lastTick), 0, 16)) : '아직 없음' ?></b></p>
  <form method="post" class="row"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="tick"><button class="btn sm">지금 대기 메일 보내기</button><span class="muted">예약 시각이 지난 메일만 보냅니다</span></form>
  <details style="margin-top:10px"><summary>예약 발송을 정확한 시각에 하려면 (서버 관리자용, 권장)</summary>
    <p class="muted">i-ERP 화면을 누가 보고 있으면 1분마다 자동으로 발송을 처리합니다. 아무도 접속하지 않는 밤·주말 예약도 제시간에 보내려면 서버에 아래 한 줄을 등록하세요.</p>
    <pre>sudo crontab -u www-data -e
# 맨 아래에 추가
* * * * * php <?= ierp_h(__DIR__) ?>/mailer.php >/dev/null 2>&1</pre></details>
</section>

<section class="card"><h2>메뉴별 자료 수</h2><div class="counts"><?php foreach (ierp_schema() as $col => $m) echo '<div><span>' . ierp_h($m['title']) . '</span><b>' . number_format($counts[$col]) . '</b><code>' . ierp_h(ierp_table($col)) . '</code></div>'; ?></div>
  <p class="muted" style="margin-top:10px">DB 구조 버전 <?= ierp_h(ierp_setting($pdo, 'schema_version', '-')) ?> · 새 버전 파일을 올리면 첫 접속 때 필요한 테이블과 칸이 자동으로 추가됩니다.</p></section>
<?php ierp_page_foot();
