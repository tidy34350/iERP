<?php
// i-ERP 서버 공통 라이브러리: 설정, DB, 자동 업데이트, 권한, 설정값, 메일
// PHP 7.4 이상
if (!defined('IERP')) define('IERP', 1);
date_default_timezone_set('Asia/Seoul');

/* ================= 설정 / DB ================= */
function ierp_config_path() { return __DIR__ . '/config.php'; }
function ierp_installed() { return is_file(ierp_config_path()); }
function ierp_config() { static $c = null; if ($c === null) $c = ierp_installed() ? (require ierp_config_path()) : null; return $c; }
function ierp_pdo_connect($host, $port, $user, $pass, $dbname = null) {
    $dsn = 'mysql:host=' . $host . ';port=' . (int)$port . ';charset=utf8mb4' . ($dbname ? ';dbname=' . $dbname : '');
    return new PDO($dsn, $user, $pass, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_TIMEOUT => 5));
}
function ierp_db() {
    static $pdo = null;
    if ($pdo === null) {
        $c = ierp_config();
        $pdo = ierp_pdo_connect($c['db']['host'], $c['db']['port'], $c['db']['user'], $c['db']['pass'], $c['db']['name']);
        $pdo->exec("SET time_zone = '+09:00'");
        ierp_migrate($pdo);
    }
    return $pdo;
}
/* 사이트 주소 (메일 속 열람 확인·수신거부 링크에 사용) */
function ierp_site_url() {
    $c = ierp_config();
    if (!empty($c['site_url'])) return rtrim($c['site_url'], '/');
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
    $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost';
    return ($https ? 'https' : 'http') . '://' . $host . rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
}

/* ================= 스키마 ================= */
function ierp_meta() { static $s = null; if ($s === null) $s = json_decode(file_get_contents(__DIR__ . '/schema.json'), true); return $s; }
function ierp_schema() { $m = ierp_meta(); return $m['cols']; }
function ierp_snake($k) { return strtolower(preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $k)); }
function ierp_table($col) { return 'ierp_' . ierp_snake($col); }
function ierp_sqltype($type) {
    switch ($type) {
        case 'textarea': return 'MEDIUMTEXT NULL';
        case 'number': case 'auto': case 'quote': case 'group': return 'INT NULL';
        case 'money': return 'BIGINT NULL';
        case 'date': return 'DATE NULL';
        case 'time': return 'VARCHAR(8) NULL';
        case 'bool': return 'TINYINT(1) NOT NULL DEFAULT 0';
        default: return 'VARCHAR(255) NULL';
    }
}
function ierp_base_tables() {
    $e = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    return array(
        "CREATE TABLE IF NOT EXISTS ierp_users (id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(50) NOT NULL UNIQUE, password_hash VARCHAR(255) NOT NULL, employee_id VARCHAR(64) NOT NULL, last_login DATETIME NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) $e",
        "CREATE TABLE IF NOT EXISTS ierp_settings (k VARCHAR(50) PRIMARY KEY, v MEDIUMTEXT NOT NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) $e",
        "CREATE TABLE IF NOT EXISTS ierp_import_maps (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL, source_table VARCHAR(100) NOT NULL, target VARCHAR(50) NOT NULL, key_col VARCHAR(100) NULL, mapping TEXT NOT NULL, last_run DATETIME NULL, last_count INT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) $e",
    );
}
/* 테이블 자동 생성·컬럼 자동 추가: 새 버전 파일을 올리면 첫 접속 때 DB가 알아서 맞춰짐 */
function ierp_migrate($pdo, $force = false) {
    $meta = ierp_meta(); $ver = (string)$meta['version'];
    if (!$force) {
        try { $st = $pdo->query("SELECT v FROM ierp_settings WHERE k='schema_version'"); $cur = $st ? $st->fetchColumn() : false; if ($cur === $ver) return false; }
        catch (PDOException $e) { /* 아직 설치 전 */ }
    }
    foreach (ierp_base_tables() as $s) $pdo->exec($s);
    foreach (ierp_schema() as $col => $m) {
        $t = ierp_table($col);
        $cols = array("id VARCHAR(64) NOT NULL PRIMARY KEY");
        foreach ($m['fields'] as $f) $cols[] = '`' . ierp_snake($f['k']) . '` ' . ierp_sqltype($f['type']) . " COMMENT " . $pdo->quote($f['l']);
        $cols[] = "extra MEDIUMTEXT NULL COMMENT '화면에서 추가로 쓰는 값'";
        $cols[] = "sys_created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '처음 저장한 시각'";
        $cols[] = "sys_updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '마지막 수정 시각'";
        $cols[] = "sys_updated_by VARCHAR(50) NULL COMMENT '마지막 수정한 사람'";
        $pdo->exec("CREATE TABLE IF NOT EXISTS $t (\n  " . implode(",\n  ", $cols) . "\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT=" . $pdo->quote($m['title']));
        $have = array(); foreach ($pdo->query("SHOW COLUMNS FROM $t")->fetchAll() as $c) $have[$c['Field']] = 1;
        foreach ($m['fields'] as $f) { $sn = ierp_snake($f['k']); if (!isset($have[$sn])) $pdo->exec("ALTER TABLE $t ADD COLUMN `$sn` " . ierp_sqltype($f['type']) . " COMMENT " . $pdo->quote($f['l'])); }
        if (!isset($have['extra'])) $pdo->exec("ALTER TABLE $t ADD COLUMN extra MEDIUMTEXT NULL");
    }
    try { $pdo->exec("CREATE INDEX idx_sends_token ON ierp_mkt_sends (token)"); } catch (PDOException $e) {}
    try { $pdo->exec("CREATE INDEX idx_sends_camp ON ierp_mkt_sends (campaign_id, status)"); } catch (PDOException $e) {}
    ierp_setting_set($pdo, 'schema_version', $ver, true);
    return true;
}

/* ================= 값 변환 ================= */
function ierp_norm_date($v) {
    if ($v === null) return null; $v = trim((string)$v);
    if ($v === '' || strpos($v, '0000-00-00') === 0) return null;
    if (preg_match('/^(\d{4})[-.\/](\d{1,2})[-.\/](\d{1,2})/', $v, $m)) return sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
    if (preg_match('/^(\d{2})[-.\/](\d{1,2})[-.\/](\d{1,2})$/', $v, $m)) return sprintf('20%02d-%02d-%02d', $m[1], $m[2], $m[3]);
    if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $v, $m)) return "$m[1]-$m[2]-$m[3]";
    return null;
}
function ierp_to_db($type, $v) {
    if ($type === 'bool') return ($v === true || $v === 1 || $v === '1' || $v === 'Y' || $v === 'y' || $v === 'true') ? 1 : 0;
    if ($v === null) return null;
    if (is_array($v)) $v = implode(', ', $v);
    if (is_string($v)) $v = trim($v);
    if ($type === 'date') return ierp_norm_date($v);
    if (in_array($type, array('number', 'auto', 'money', 'quote', 'group'), true)) {
        if ($v === '') return null; $n = preg_replace('/[^\d\.\-]/', '', (string)$v);
        return ($n === '' || $n === '-') ? null : (int)round((float)$n);
    }
    if ($type === 'textarea') return (string)$v;
    return mb_substr((string)$v, 0, 255);
}
function ierp_from_db($type, $v) {
    if ($type === 'bool') return (int)$v === 1;
    if (in_array($type, array('number', 'auto', 'money', 'quote', 'group'), true)) return $v === null ? 0 : (int)$v;
    return $v === null ? '' : (string)$v;
}
function ierp_row_out($col, $r) {
    $o = array('id' => $r['id']);
    if (!empty($r['extra'])) { $x = json_decode($r['extra'], true); if (is_array($x)) foreach ($x as $k => $v) $o[$k] = $v; }
    foreach (ierp_schema()[$col]['fields'] as $f) { $sn = ierp_snake($f['k']); $o[$f['k']] = ierp_from_db($f['type'], array_key_exists($sn, $r) ? $r[$sn] : null); }
    return $o;
}
/* 한 행 저장: id가 있으면 수정, 없으면 추가. 스키마에 없는 값은 extra(JSON)에 보관 */
function ierp_upsert($pdo, $col, $row, $by) {
    $fields = ierp_schema()[$col]['fields']; $known = array('id' => 1);
    $names = array('id'); $vals = array((string)$row['id']);
    foreach ($fields as $f) {
        $known[$f['k']] = 1;
        if (!array_key_exists($f['k'], $row)) continue;
        $names[] = '`' . ierp_snake($f['k']) . '`'; $vals[] = ierp_to_db($f['type'], $row[$f['k']]);
    }
    $extra = array(); foreach ($row as $k => $v) if (!isset($known[$k]) && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,40}$/', $k)) $extra[$k] = $v;
    $names[] = 'extra'; $vals[] = $extra ? json_encode($extra, JSON_UNESCAPED_UNICODE) : null;
    $names[] = 'sys_updated_by'; $vals[] = $by;
    $upd = array(); foreach ($names as $n) if ($n !== 'id') $upd[] = "$n=VALUES($n)";
    $pdo->prepare('INSERT INTO ' . ierp_table($col) . ' (' . implode(',', $names) . ') VALUES (' . implode(',', array_fill(0, count($vals), '?')) . ') ON DUPLICATE KEY UPDATE ' . implode(',', $upd))->execute($vals);
}
function ierp_get_row($pdo, $col, $id) {
    $st = $pdo->prepare('SELECT * FROM ' . ierp_table($col) . ' WHERE id=?'); $st->execute(array($id)); $r = $st->fetch();
    return $r ? ierp_row_out($col, $r) : null;
}
function ierp_all_rows($pdo, $col) { return array_map(function ($r) use ($col) { return ierp_row_out($col, $r); }, $pdo->query('SELECT * FROM ' . ierp_table($col))->fetchAll()); }

/* ================= 설정값 (권한, 번호, 발신자, SMTP) ================= */
function ierp_setting($pdo, $k, $default = null) {
    try { $st = $pdo->prepare('SELECT v FROM ierp_settings WHERE k=?'); $st->execute(array($k)); $v = $st->fetchColumn(); }
    catch (PDOException $e) { return $default; }
    if ($v === false) return $default; $d = json_decode($v, true); return $d === null ? $v : $d;
}
function ierp_setting_set($pdo, $k, $v, $raw = false) {
    $pdo->prepare('INSERT INTO ierp_settings (k, v) VALUES (?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)')->execute(array($k, $raw ? (string)$v : json_encode($v, JSON_UNESCAPED_UNICODE)));
}
/* 견적·발주 번호: 한 번 쓴 번호는 다시 쓰지 않음 (동시에 저장해도 겹치지 않게 잠금) */
function ierp_next_no($pdo, $col) {
    $pdo->exec("INSERT IGNORE INTO ierp_settings (k, v) VALUES ('counters', '{}')");
    $st = $pdo->query("SELECT v FROM ierp_settings WHERE k='counters' FOR UPDATE"); $c = json_decode($st->fetchColumn(), true); if (!is_array($c)) $c = array();
    $max = (int)$pdo->query('SELECT COALESCE(MAX(no),0) FROM ' . ierp_table($col))->fetchColumn();
    $n = max(isset($c[$col]) ? (int)$c[$col] : 0, $max) + 1; $c[$col] = $n;
    ierp_setting_set($pdo, 'counters', $c);
    return $n;
}

/* ================= 로그인 / 권한 ================= */
function ierp_session() {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_name('IERPSESS');
        session_set_cookie_params(array('lifetime' => 0, 'path' => rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/') . '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'));
        session_start();
    }
}
function ierp_user() { ierp_session(); return isset($_SESSION['ierp_user']) ? $_SESSION['ierp_user'] : null; }
function ierp_employee($pdo, $id) { return ierp_get_row($pdo, 'employees', $id); }
function ierp_is_top($e) { return in_array(isset($e['access']) ? $e['access'] : '', array('전산', '대표이사', '이사'), true) || in_array(isset($e['dept']) ? $e['dept'] : '', array('대표이사', '이사'), true); }
function ierp_is_admin($e) { return in_array(isset($e['access']) ? $e['access'] : '', array('전산', '대표이사'), true); }
function ierp_perms($pdo) {
    $meta = ierp_meta(); $def = $meta['defaultPerms'];
    $s = ierp_setting($pdo, 'permissions', null);
    $people = ($s && isset($s['people']) && is_array($s['people'])) ? $s['people'] : array();
    if (!$s || empty($s['perms'])) return array($def, $people);
    $known = (isset($s['menus']) && is_array($s['menus'])) ? $s['menus'] : array_values(array_diff($meta['permMenus'], $meta['newMenus']));
    $out = $def;
    foreach ($out as $d => $list) { if (!isset($s['perms'][$d])) continue; $saved = $s['perms'][$d]; foreach ($list as $k) if (!in_array($k, $known, true) && !in_array($k, $saved, true)) $saved[] = $k; $out[$d] = $saved; }
    return array($out, $people);
}
/* 이 직원이 쓸 수 있는 메뉴 목록 */
function ierp_menus_for($pdo, $e) {
    $meta = ierp_meta();
    if (ierp_is_top($e)) return $meta['permMenus'];
    list($p, $people) = ierp_perms($pdo);
    $m = array_merge(isset($p['공통']) ? $p['공통'] : array(), isset($p[$e['dept']]) ? $p[$e['dept']] : array(), isset($people[$e['id']]) ? $people[$e['id']] : array());
    return array_values(array_intersect($meta['permMenus'], array_unique($m)));
}
/* 메뉴 목록 → 쓸 수 있는 테이블 */
function ierp_cols_for_menus($menus) {
    $meta = ierp_meta(); $cols = array();
    foreach ($menus as $k) if (!empty($meta['menus'][$k]['col'])) $cols[$meta['menus'][$k]['col']] = 1;
    if (isset($cols['mktCampaigns'])) { $cols['mktSends'] = 1; $cols['mktTemplates'] = 1; }
    return $cols;
}
/* 승인 테이블에서 '관리(전체 보기)' 권한: 최상위 등급이거나 관리용 메뉴(개인지출관리 등)를 가진 경우 */
function ierp_can_manage($e, $menus, $col) {
    if (ierp_is_top($e)) return true;
    foreach (ierp_meta()['menus'] as $k => $m) if ($m['col'] === $col && $k !== $col && in_array($k, $menus, true)) return true;
    return false;
}
function ierp_is_ceo($e) { return $e['access'] === '대표이사' || $e['dept'] === '대표이사'; }
function ierp_is_head($e) { return in_array($e['role'], array('부서장', '팀장'), true); }
/* 화면에 내려 줄 데이터: 볼 수 있는 테이블만, 신청서는 본인·승인자·관리자만 */
function ierp_visible_data($pdo, $e) {
    $meta = ierp_meta(); $menus = ierp_menus_for($pdo, $e); $cols = ierp_cols_for_menus($menus);
    foreach (array('employees', 'projects', 'companies', 'schedules', 'notices', 'files', 'quotes', 'groupOrders') as $c) $cols[$c] = 1;
    if (!isset($cols['mktCampaigns']) && isset($cols['mktContacts'])) $cols['mktSends'] = 1;
    $out = array();
    foreach ($meta['cols'] as $col => $m) {
        if (!isset($cols[$col]) && empty($m['who'])) { $out[$col] = array(); continue; }
        $rows = ierp_all_rows($pdo, $col);
        if ($col === 'leaves') $rows = array_values(array_filter($rows, function ($l) use ($e) { return $l['applicant'] === $e['name'] || $l['approver'] === $e['name'] || ierp_is_ceo($e) || (ierp_is_head($e) && $l['dept'] === $e['dept']); }));
        elseif (!empty($m['who']) && $col !== 'vehicles' && !ierp_can_manage($e, $menus, $col)) { $w = $m['who']; $rows = array_values(array_filter($rows, function ($r) use ($e, $w) { return $r[$w] === $e['name'] || $r['approver'] === $e['name']; })); }
        $out[$col] = $rows;
    }
    return array($out, $menus);
}
/* 저장 권한 검사 (행 단위) */
function ierp_can_save($pdo, $e, $menus, $col, $new, $old) {
    $m = ierp_schema()[$col]; $cols = ierp_cols_for_menus($menus);
    if (empty($m['who'])) {
        if (!isset($cols[$col]) && !ierp_is_top($e)) return '이 메뉴를 수정할 권한이 없습니다.';
        return true;
    }
    if (ierp_can_manage($e, $menus, $col)) return true;
    if (!isset($cols[$col])) return '이 메뉴를 쓸 권한이 없습니다.';
    $w = $m['who'];
    if (!$old) return $new[$w] === $e['name'] ? true : '본인 이름으로만 신청할 수 있습니다.';
    if ($old['approver'] === $e['name'] && $old['status'] === '결재대기') return true;
    if ($old[$w] === $e['name'] && in_array($old['status'], array('작성중', '결재대기'), true) && in_array($new['status'], array('작성중', '결재대기'), true)) return true;
    return '이미 처리된 신청이거나 본인 신청이 아니라서 수정할 수 없습니다.';
}

/* ================= 응답 / 화면 ================= */
function ierp_json($data, $code = 200) { http_response_code($code); header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); echo json_encode($data, JSON_UNESCAPED_UNICODE); exit; }
function ierp_h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function ierp_csrf() { ierp_session(); if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16)); return $_SESSION['csrf']; }
function ierp_check_csrf() { ierp_session(); $t = isset($_POST['csrf']) ? $_POST['csrf'] : ''; if (!hash_equals(ierp_csrf(), (string)$t)) { http_response_code(400); exit('요청이 만료되었습니다. 페이지를 새로고침한 뒤 다시 시도하세요.'); } }
function ierp_page_head($title) {
    echo '<!doctype html><html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . ierp_h($title) . ' · i-ERP</title><link rel="stylesheet" href="admin.css"></head><body><div class="wrap">';
    echo '<header class="hd"><a href="./" class="brand"><span class="mark">iE</span>i-ERP</a><span class="ttl">' . ierp_h($title) . '</span></header>';
}
function ierp_page_foot() { echo '</div></body></html>'; }
/* 관리자 전용 페이지 (관리등급 전산·대표이사) */
function ierp_require_admin($title) {
    ierp_session();
    if (!ierp_installed()) { header('Location: install.php'); exit; }
    $pdo = ierp_db(); $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login_user'])) {
        ierp_check_csrf();
        $r = ierp_login($pdo, trim($_POST['login_user']), (string)$_POST['login_pass']);
        if (is_array($r)) { header('Location: ' . $_SERVER['REQUEST_URI']); exit; }
        $err = $r;
    }
    $u = ierp_user(); $e = $u ? ierp_employee($pdo, $u['employee_id']) : null;
    if ($e && ierp_is_admin($e)) return $e;
    ierp_page_head($title);
    if ($e) { echo '<section class="card err"><h3>관리자만 쓸 수 있는 메뉴입니다</h3><p>관리등급이 전산 또는 대표이사인 직원만 들어올 수 있습니다. <a href="./">i-ERP로 돌아가기</a></p></section>'; ierp_page_foot(); exit; }
    echo '<form method="post" class="card form narrow"><h2>관리자 로그인</h2>' . ($err ? '<p class="errtxt">' . ierp_h($err) . '</p>' : '') . '<input type="hidden" name="csrf" value="' . ierp_h(ierp_csrf()) . '"><label>아이디<input name="login_user" autofocus></label><label>비밀번호<input type="password" name="login_pass"></label><div class="next"><button class="btn primary">로그인</button></div></form>';
    ierp_page_foot(); exit;
}
/* 로그인 처리: 성공하면 세션 사용자 배열, 실패하면 오류 문구 */
function ierp_login($pdo, $username, $password) {
    ierp_session();
    $fail = isset($_SESSION['fail']) ? $_SESSION['fail'] : array(0, 0);
    if ($fail[0] >= 5 && time() - $fail[1] < 60) return '로그인 시도가 너무 많습니다. 1분 뒤에 다시 시도하세요.';
    $st = $pdo->prepare('SELECT * FROM ierp_users WHERE username=?'); $st->execute(array($username)); $row = $st->fetch();
    $emp = $row ? ierp_employee($pdo, $row['employee_id']) : null;
    if (!$row || !password_verify($password, $row['password_hash']) || !$emp) { $_SESSION['fail'] = array($fail[0] + 1, time()); return '아이디 또는 비밀번호가 맞지 않습니다.'; }
    session_regenerate_id(true); unset($_SESSION['fail']);
    $pdo->prepare('UPDATE ierp_users SET last_login=NOW() WHERE id=?')->execute(array($row['id']));
    return $_SESSION['ierp_user'] = array('id' => (int)$row['id'], 'username' => $row['username'], 'employee_id' => $row['employee_id']);
}

/* ================= 기존 DB 가져오기 지원 ================= */
function ierp_find_legacy() {
    $cands = array(__DIR__ . '/../data/dbconfig.php', __DIR__ . '/../../data/dbconfig.php');
    if (!empty($_SERVER['DOCUMENT_ROOT'])) $cands[] = rtrim($_SERVER['DOCUMENT_ROOT'], '/') . '/data/dbconfig.php';
    foreach ($cands as $p) {
        if (!is_readable($p)) continue;
        $t = file_get_contents($p); $o = array('path' => realpath($p));
        foreach (array('HOST' => 'host', 'USER' => 'user', 'PASSWORD' => 'pass', 'DB' => 'name') as $k => $v) if (preg_match("/define\(\s*'G5_MYSQL_$k'\s*,\s*'((?:[^'\\\\]|\\\\.)*)'/", $t, $m)) $o[$v] = stripslashes($m[1]);
        if (isset($o['user'])) return $o;
    }
    return null;
}
function ierp_source_path() { return __DIR__ . '/source.php'; }
function ierp_source() { return is_file(ierp_source_path()) ? (require ierp_source_path()) : null; }
function ierp_source_pdo() { $s = ierp_source(); return $s ? ierp_pdo_connect($s['host'], $s['port'], $s['user'], $s['pass'], $s['name']) : null; }

require_once __DIR__ . '/mail.php';
