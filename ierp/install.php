<?php
// i-ERP 설치 마법사: DB 접속 정보와 첫 관리자만 입력하면 새 DB와 테이블을 자동으로 만듦
require __DIR__ . '/lib.php';
ierp_session();
ierp_page_head('설치');

if (ierp_installed()) {
    echo '<section class="card"><h2>이미 설치되어 있습니다</h2><p><a href="./">i-ERP 열기</a> · <a href="admin.php">관리 메뉴</a></p><p class="muted">처음부터 다시 설치하려면 서버에서 <code>config.php</code>를 지운 뒤 이 페이지를 다시 여세요. DB 자료는 지워지지 않습니다.</p></section>';
    ierp_page_foot(); exit;
}
$legacy = ierp_find_legacy();
$err = array(); $done = false; $manualConfig = null;
$guess = (function () { $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'; return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/'); })();
$v = array('host' => 'localhost', 'port' => '3306', 'user' => '', 'pass' => '', 'name' => 'ierp', 'create' => '1', 'site' => $guess,
           'admin_name' => '', 'admin_user' => 'admin', 'admin_dept' => '총무회계팀', 'sample' => '');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    ierp_check_csrf();
    foreach ($v as $k => $_) $v[$k] = isset($_POST[$k]) ? trim((string)$_POST[$k]) : '';
    if (!empty($_POST['use_legacy']) && $legacy) { $v['host'] = $legacy['host']; $v['user'] = $legacy['user']; if ($v['pass'] === '') $v['pass'] = $legacy['pass']; }
    else $v['pass'] = (string)($_POST['pass'] ?? '');
    $p1 = (string)($_POST['admin_pass'] ?? ''); $p2 = (string)($_POST['admin_pass2'] ?? '');
    if ($v['user'] === '') $err[] = 'DB 아이디를 입력하세요.';
    if (!preg_match('/^[A-Za-z0-9_]{1,60}$/', $v['name'])) $err[] = '새 DB 이름은 영문, 숫자, 밑줄(_)만 쓸 수 있습니다.';
    if ($legacy && !empty($legacy['name']) && strcasecmp($legacy['name'], $v['name']) === 0) $err[] = "새 DB 이름이 기존 ERP의 DB 이름('" . ierp_h($legacy['name']) . "')과 같습니다. 기존 자료를 보호하기 위해 다른 이름(예: ierp)을 쓰세요.";
    if ($v['admin_name'] === '' || !preg_match('/^[A-Za-z0-9_.\-]{3,50}$/', $v['admin_user'])) $err[] = '관리자 이름과 로그인 아이디(영문·숫자 3자 이상)를 입력하세요.';
    if (strlen($p1) < 8) $err[] = '관리자 비밀번호는 8자 이상으로 정하세요.'; elseif ($p1 !== $p2) $err[] = '관리자 비밀번호 두 칸이 서로 다릅니다.';
    if (!preg_match('#^https?://#', $v['site'])) $err[] = '사이트 주소는 http:// 또는 https://로 시작해야 합니다.';
    if (!$err) { try { $pdo = ierp_pdo_connect($v['host'], $v['port'], $v['user'], $v['pass']); } catch (PDOException $e) { $err[] = 'DB 서버에 접속하지 못했습니다. 주소·아이디·비밀번호를 확인하세요. (' . ierp_h($e->getMessage()) . ')'; } }
    if (!$err) {
        try { if ($v['create']) $pdo->exec('CREATE DATABASE IF NOT EXISTS `' . $v['name'] . '` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'); $pdo->exec('USE `' . $v['name'] . '`'); }
        catch (PDOException $e) { $err[] = "새 DB '" . ierp_h($v['name']) . "'를 만들거나 열 권한이 없습니다. 아래 ‘DB를 직접 만들어야 할 때’의 명령을 서버에서 한 번 실행한 뒤 다시 시도하세요."; $err[] = '__showsql__'; }
    }
    if (!$err) {
        try {
            $pdo->exec("SET time_zone = '+09:00'");
            ierp_migrate($pdo, true);
            $empId = 'emp-' . bin2hex(random_bytes(5));
            if ($v['sample']) {
                $sample = json_decode(file_get_contents(__DIR__ . '/sample.json'), true);
                foreach ($sample as $col => $rows) if (isset(ierp_schema()[$col])) foreach ($rows as $r) { $r['sample'] = true; ierp_upsert($pdo, $col, $r, 'sample'); }
            }
            ierp_upsert($pdo, 'employees', array('id' => $empId, 'name' => $v['admin_name'], 'dept' => $v['admin_dept'], 'position' => '', 'role' => '팀원', 'access' => '전산', 'userId' => $v['admin_user'], 'annualLeave' => 15, 'joined' => date('Y-m-d')), 'install');
            $pdo->prepare('INSERT INTO ierp_users (username, password_hash, employee_id) VALUES (?,?,?) ON DUPLICATE KEY UPDATE password_hash=VALUES(password_hash), employee_id=VALUES(employee_id)')->execute(array($v['admin_user'], password_hash($p1, PASSWORD_DEFAULT), $empId));
            $cfg = "<?php\n// i-ERP 설정 파일 (설치 마법사가 만든 파일입니다. 외부에 공유하지 마세요)\nreturn " . var_export(array(
                'db' => array('host' => $v['host'], 'port' => (int)$v['port'], 'user' => $v['user'], 'pass' => $v['pass'], 'name' => $v['name']),
                'site_url' => rtrim($v['site'], '/'), 'secret' => bin2hex(random_bytes(24)), 'installed_at' => date('Y-m-d H:i:s'),
            ), true) . ";\n";
            if (@file_put_contents(ierp_config_path(), $cfg) === false) $manualConfig = $cfg; else @chmod(ierp_config_path(), 0640);
            $done = true;
        } catch (Exception $e) { $err[] = '테이블을 만드는 중 오류가 났습니다: ' . ierp_h($e->getMessage()); }
    }
}
if ($done) {
    echo '<section class="card ok"><h2>설치가 끝났습니다</h2><p>새 DB <b>' . ierp_h($v['name']) . '</b>에 i-ERP 테이블을 만들었고, 관리자 <b>' . ierp_h($v['admin_name']) . '</b>(아이디 <code>' . ierp_h($v['admin_user']) . '</code>, 관리등급 전산)을 등록했습니다.</p>';
    if ($manualConfig !== null) echo '<div class="warn"><b>설정 파일을 자동으로 저장하지 못했습니다.</b> 이 폴더에 쓰기 권한이 없기 때문입니다. 아래 내용을 그대로 복사해 i-ERP 폴더에 <code>config.php</code>로 저장하세요.<textarea readonly rows="14">' . ierp_h($manualConfig) . '</textarea></div>';
    echo '<p>다음 순서로 진행하세요.</p><ol><li><b>관리 메뉴 → 직원 계정</b>에서 직원별 아이디·비밀번호를 만듭니다.</li><li><b>관리 메뉴 → 메일 발송 설정</b>에서 회사 메일 계정(SMTP)을 넣고 테스트 메일을 보냅니다.</li><li>필요하면 <b>기존 DB에서 자료 가져오기</b>를 합니다.</li></ol>';
    echo '<div class="next"><a class="btn primary" href="admin.php">관리 메뉴로</a><a class="btn" href="./">i-ERP 열기</a></div></section>';
    ierp_page_foot(); exit;
}
$checks = array(
    array('PHP 7.4 이상', version_compare(PHP_VERSION, '7.4.0', '>='), 'PHP ' . PHP_VERSION),
    array('MySQL 연결 모듈(pdo_mysql)', extension_loaded('pdo_mysql'), extension_loaded('pdo_mysql') ? '사용 가능' : 'php-mysql 패키지 설치 필요'),
    array('메일 보안 연결(openssl)', extension_loaded('openssl'), extension_loaded('openssl') ? '사용 가능' : 'SMTP 암호화 연결에 필요'),
    array('한글 처리(mbstring)', extension_loaded('mbstring'), extension_loaded('mbstring') ? '사용 가능' : 'php-mbstring 패키지 설치 필요'),
    array('설정 파일 저장 권한', is_writable(__DIR__), is_writable(__DIR__) ? '가능' : '불가 (설치 후 설정 내용을 직접 저장하면 됩니다)'),
);
?>
<section class="card"><h2>i-ERP 설치</h2><p>아래 칸을 채우고 <b>설치하기</b>를 누르면 새 DB와 테이블이 자동으로 만들어집니다. SQL을 몰라도 됩니다.</p>
  <ul class="checks"><?php foreach ($checks as $c) echo '<li class="' . ($c[1] ? 'y' : 'n') . '"><span>' . ($c[1] ? '✓' : '!') . '</span>' . ierp_h($c[0]) . ' <em>' . ierp_h($c[2]) . '</em></li>'; ?></ul></section>
<?php if ($err) { echo '<section class="card err"><h3>확인이 필요합니다</h3><ul>'; foreach ($err as $e) if ($e !== '__showsql__') echo '<li>' . $e . '</li>'; echo '</ul></section>'; } ?>
<form method="post" class="card form" autocomplete="off">
  <input type="hidden" name="csrf" value="<?= ierp_h(ierp_csrf()) ?>">
  <h3>1. DB 서버 접속 정보</h3>
  <?php if ($legacy): ?><div class="tip">기존 ERP의 DB 접속 정보를 찾았습니다 (<code><?= ierp_h($legacy['path']) ?></code>, 계정 <b><?= ierp_h($legacy['user']) ?></b>).
    <label class="inline"><input type="checkbox" name="use_legacy" value="1" id="useLegacy" checked> 이 계정으로 새 DB 만들기 (아래 아이디·비밀번호는 비워 둬도 됩니다)</label></div>
  <?php else: ?><p class="muted">DB 아이디와 비밀번호는 서버 관리자에게 받으세요.</p><?php endif; ?>
  <div class="grid">
    <label>DB 서버 주소<input name="host" value="<?= ierp_h($v['host']) ?>"><small>같은 서버면 localhost</small></label>
    <label>포트<input name="port" value="<?= ierp_h($v['port']) ?>"><small>보통 3306</small></label>
    <label>DB 아이디<input name="user" value="<?= ierp_h($v['user']) ?>"></label>
    <label>DB 비밀번호<input type="password" name="pass" value=""></label>
  </div>
  <h3>2. 새로 만들 DB와 사이트 주소</h3>
  <div class="grid">
    <label>새 DB 이름<input name="name" value="<?= ierp_h($v['name']) ?>"><small>기존 ERP DB와 다른 이름이어야 기존 자료가 안전합니다</small></label>
    <label class="inline"><input type="checkbox" name="create" value="1" <?= $v['create'] ? 'checked' : '' ?>> DB가 없으면 새로 만들기</label>
    <label>사이트 주소<input name="site" value="<?= ierp_h($v['site']) ?>"><small>메일 속 열람 확인·수신거부 링크에 쓰입니다. 외부에서 열리는 주소여야 합니다</small></label>
  </div>
  <h3>3. 첫 관리자 (관리등급 ‘전산’ 직원으로 등록됩니다)</h3>
  <div class="grid">
    <label>이름<input name="admin_name" value="<?= ierp_h($v['admin_name']) ?>" placeholder="예: 홍길동"></label>
    <label>부서<select name="admin_dept"><?php foreach (array('총무회계팀', '시스템팀', '기계설계팀', '영업팀', '이사', '대표이사') as $d) echo '<option' . ($v['admin_dept'] === $d ? ' selected' : '') . '>' . $d . '</option>'; ?></select></label>
    <label>로그인 아이디<input name="admin_user" value="<?= ierp_h($v['admin_user']) ?>"></label>
    <label>비밀번호 (8자 이상)<input type="password" name="admin_pass"></label>
    <label>비밀번호 확인<input type="password" name="admin_pass2"></label>
  </div>
  <label class="inline"><input type="checkbox" name="sample" value="1" <?= $v['sample'] ? 'checked' : '' ?>> 예시 데이터 넣기 (둘러보기용. 관리 메뉴에서 한 번에 지울 수 있습니다)</label>
  <div class="next"><button class="btn primary" type="submit">설치하기</button></div>
</form>
<details class="card" <?= in_array('__showsql__', $err, true) ? 'open' : '' ?>><summary>DB를 직접 만들어야 할 때 (서버 관리자용)</summary>
  <p class="muted">DB 계정에 새 DB를 만들 권한이 없으면 서버에서 아래 명령을 한 번 실행한 뒤, 이 페이지에서 DB 아이디 <code>ierp</code>와 정한 비밀번호로 설치하세요.</p>
<pre>sudo mysql
CREATE DATABASE <?= ierp_h($v['name'] ?: 'ierp') ?> DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'ierp'@'localhost' IDENTIFIED BY '원하는비밀번호';
GRANT ALL PRIVILEGES ON <?= ierp_h($v['name'] ?: 'ierp') ?>.* TO 'ierp'@'localhost';
FLUSH PRIVILEGES;
EXIT;</pre></details>
<?php ierp_page_foot();
