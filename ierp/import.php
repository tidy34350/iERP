<?php
// 기존 DB → 새 i-ERP DB 자료 가져오기 (관리자 전용)
// 1) 기존 DB 접속  2) 테이블 고르기  3) 칸 짝짓기·미리보기  4) 가져오기
require __DIR__ . '/lib.php';
$me = ierp_require_admin('기존 DB 가져오기');
$pdo = ierp_db();
$schema = ierp_schema();
$step = isset($_GET['step']) ? $_GET['step'] : (ierp_source() ? 'tables' : 'conn');

function q_ident($s) { return '`' . str_replace('`', '``', $s) . '`'; }
function src_tables($src) {
    $out = array();
    foreach ($src->query('SHOW TABLE STATUS')->fetchAll() as $t) $out[$t['Name']] = array('rows' => (int)$t['Rows'], 'comment' => $t['Comment']);
    return $out;
}
function src_columns($src, $table) {
    $out = array();
    foreach ($src->query('SHOW FULL COLUMNS FROM ' . q_ident($table))->fetchAll() as $c) $out[$c['Field']] = array('type' => $c['Type'], 'comment' => $c['Comment'], 'key' => $c['Key']);
    return $out;
}

/* 이름이 비슷한 칸을 자동으로 짝지어 줌 */
$HINTS = array(
    'name' => array('mb_name', 'name', 'wr_name', 'co_name', 'company_name', 'cp_name', 'bn_name', 'it_name', 'pj_name', 'project_name', '이름', '업체명', '상품명'),
    'userId' => array('mb_id', 'user_id', 'userid', 'login_id', '아이디'),
    'phone' => array('mb_hp', 'hp', 'phone', 'mobile', 'tel', 'mb_tel', 'co_tel', '휴대폰', '전화'),
    'email' => array('mb_email', 'email', 'co_email', '이메일'),
    'position' => array('mb_3', 'position', 'rank', 'grade', '직급'),
    'level' => array('mb_6', 'mb_level', 'level', '정보등급', '등급'),
    'joined' => array('mb_today_login', 'mb_datetime', 'joined', '접속일'),
    'company' => array('company', 'co_name', 'company_name', 'cp_name', 'client', '업체명', '의뢰기업'),
    'ceo' => array('ceo', 'co_ceo', 'ceo_name', '대표자명', '대표'),
    'fax' => array('fax', 'co_fax', '팩스'),
    'title' => array('wr_subject', 'subject', 'title', '제목'),
    'content' => array('wr_content', 'content', 'memo', '내용'),
    'memo' => array('memo', 'wr_memo', '메모'),
    'project' => array('project', 'project_name', 'pj_name', 'pj_subject', '프로젝트명', '공사프로젝트'),
    'regDate' => array('wr_datetime', 'datetime', 'reg_date', 'regdate', 'created_at', '등록일'),
    'date' => array('wr_datetime', 'date', '날짜'),
    'status' => array('status', 'state', 'wr_status', '상태'),
    'orderAmt' => array('order_amount', 'order_price', 'su_price', '수주금액', '발주금액'),
    'amount' => array('amount', 'price', 'total', '금액'),
    'no' => array('wr_id', 'no', 'num', 'idx', '번호'),
);
function guess_col($field, $cols, $HINTS) {
    $names = array_keys($cols);
    $lower = array(); foreach ($names as $n) $lower[strtolower($n)] = $n;
    $cands = array(strtolower($field['k']), ierp_snake($field['k']));
    if (isset($HINTS[$field['k']])) $cands = array_merge($cands, $HINTS[$field['k']]);
    foreach ($cands as $c) if (isset($lower[strtolower($c)])) return $lower[strtolower($c)];
    foreach ($cols as $n => $c) if ($c['comment'] !== '' && (mb_strpos($c['comment'], $field['l']) !== false || mb_strpos($field['l'], $c['comment']) !== false)) return $n;
    return '';
}
function map_row($r, $fields, $map, $fixed) {
    $o = array();
    foreach ($fields as $f) {
        $k = $f['k'];
        if (isset($fixed[$k]) && $fixed[$k] !== '') $o[$k] = $fixed[$k];
        elseif (!empty($map[$k]) && array_key_exists($map[$k], $r)) $o[$k] = $r[$map[$k]];
    }
    return $o;
}
function make_id($table, $r, $keyCol) {
    $base = ($keyCol !== '' && isset($r[$keyCol]) && $r[$keyCol] !== '') ? (string)$r[$keyCol] : md5(json_encode($r));
    $id = 'imp_' . preg_replace('/[^A-Za-z0-9_\-.]/', '', $table) . '_' . preg_replace('/[^A-Za-z0-9_\-.:]/', '', $base);
    return strlen($id) > 64 || $base === '' ? 'imp_' . md5($table . '|' . $base) : $id;
}
/* 실제 가져오기 실행: 1000건씩 나눠 읽어 새 DB에 저장 */
function run_import($pdo, $src, $table, $target, $map, $fixed, $keyCol, $mode, $by) {
    $fields = ierp_schema()[$target]['fields'];
    $prefix = 'imp_' . preg_replace('/[^A-Za-z0-9_\-.]/', '', $table) . '_';
    $pdo->beginTransaction();
    try {
        if ($mode === 'replace') {
            $st = $pdo->prepare('DELETE FROM ' . ierp_table($target) . ' WHERE id LIKE ?');
            $st->execute(array(str_replace(array('_', '%'), array('\\_', '\\%'), $prefix) . '%'));
        }
        $n = 0; $skipped = 0; $off = 0;
        while (true) {
            $rows = $src->query('SELECT * FROM ' . q_ident($table) . ' LIMIT 1000 OFFSET ' . $off)->fetchAll();
            if (!$rows) break;
            foreach ($rows as $r) {
                $o = map_row($r, $fields, $map, $fixed);
                $hasReq = true;
                foreach ($fields as $f) if ($f['req'] && (!isset($o[$f['k']]) || trim((string)$o[$f['k']]) === '')) $hasReq = false;
                if (!$hasReq) { $skipped++; continue; }
                $o['id'] = make_id($table, $r, $keyCol);
                ierp_upsert($pdo, $target, $o, $by);
                $n++;
            }
            $off += 1000;
        }
        $pdo->commit();
        return array($n, $skipped);
    } catch (Exception $e) { $pdo->rollBack(); throw $e; }
}

$msg = ''; $err = '';

/* ---------- 1단계: 기존 DB 접속 ---------- */
if ($step === 'conn') {
    $legacy = ierp_find_legacy(); $cur = ierp_source(); $cfg = ierp_config();
    $v = $cur ? $cur : array('host' => $legacy ? $legacy['host'] : $cfg['db']['host'], 'port' => 3306, 'user' => $legacy ? $legacy['user'] : '', 'pass' => '', 'name' => $legacy && isset($legacy['name']) ? $legacy['name'] : '');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        ierp_check_csrf();
        foreach (array('host', 'port', 'user', 'name') as $k) $v[$k] = trim((string)$_POST[$k]);
        $pass = (string)$_POST['pass'];
        if ($pass === '' && $cur) $pass = $cur['pass'];
        if ($pass === '' && !empty($_POST['use_legacy']) && $legacy) $pass = $legacy['pass'];
        $v['pass'] = $pass;
        try {
            $t = ierp_pdo_connect($v['host'], $v['port'], $v['user'], $v['pass'], $v['name']);
            $t->query('SELECT 1');
            $cfgTxt = "<?php\n// 가져오기용 기존 DB 접속 정보 (관리 메뉴에서 저장됨)\nreturn " . var_export(array('host' => $v['host'], 'port' => (int)$v['port'], 'user' => $v['user'], 'pass' => $v['pass'], 'name' => $v['name']), true) . ";\n";
            if (@file_put_contents(ierp_source_path(), $cfgTxt) === false) { $err = '접속은 됐지만 접속 정보를 저장하지 못했습니다. i-ERP 폴더의 쓰기 권한을 확인하세요.'; }
            else { @chmod(ierp_source_path(), 0640); header('Location: import.php?step=tables'); exit; }
        } catch (PDOException $e) { $err = '기존 DB에 접속하지 못했습니다: ' . $e->getMessage(); }
    }
    ierp_page_head('기존 DB 가져오기');
    echo '<nav class="steps"><b>1 기존 DB 접속</b><span>2 테이블 고르기</span><span>3 칸 짝짓기</span><span>4 가져오기</span></nav>';
    if ($err) echo '<section class="card err"><p>' . ierp_h($err) . '</p></section>';
    ?>
    <form method="post" class="card form" autocomplete="off">
      <input type="hidden" name="csrf" value="<?= ierp_h(ierp_csrf()) ?>">
      <h2>기존 ERP DB에 접속</h2>
      <p class="muted">자료를 <b>읽기만</b> 합니다. 기존 DB의 내용은 바뀌지 않습니다.</p>
      <?php if ($legacy): ?><div class="tip">기존 ERP 설정 파일에서 접속 정보를 찾아 미리 채웠습니다 (<code><?= ierp_h($legacy['path']) ?></code>).<label class="inline"><input type="checkbox" name="use_legacy" value="1" checked> 비밀번호도 설정 파일의 값 사용</label></div><?php endif; ?>
      <div class="grid">
        <label>DB 서버 주소<input name="host" value="<?= ierp_h($v['host']) ?>"></label>
        <label>포트<input name="port" value="<?= ierp_h($v['port']) ?>"></label>
        <label>DB 아이디<input name="user" value="<?= ierp_h($v['user']) ?>"></label>
        <label>DB 비밀번호<input type="password" name="pass" placeholder="<?= $cur ? '저장된 비밀번호 사용' : '' ?>"></label>
        <label>기존 DB 이름<input name="name" value="<?= ierp_h($v['name']) ?>"></label>
      </div>
      <div class="next"><button class="btn primary">접속하고 다음으로</button><?php if ($cur) echo '<a class="btn" href="import.php?step=tables">취소</a>'; ?></div>
    </form>
    <?php ierp_page_foot(); exit;
}

try { $src = ierp_source_pdo(); } catch (PDOException $e) { $src = null; $err = '기존 DB에 접속하지 못했습니다. 접속 정보를 다시 확인하세요. (' . $e->getMessage() . ')'; }
if (!$src) { ierp_page_head('기존 DB 가져오기'); echo '<section class="card err"><p>' . ierp_h($err ?: '기존 DB 접속 정보가 없습니다.') . '</p><a class="btn" href="import.php?step=conn">접속 정보 입력</a></section>'; ierp_page_foot(); exit; }
$tables = src_tables($src);

/* 저장된 매칭으로 다시 가져오기 */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['rerun'])) {
    ierp_check_csrf();
    $st = $pdo->prepare('SELECT * FROM ierp_import_maps WHERE id=?'); $st->execute(array((int)$_POST['rerun'])); $m = $st->fetch();
    if ($m && isset($tables[$m['source_table']]) && isset($schema[$m['target']])) {
        $mp = json_decode($m['mapping'], true);
        try {
            list($n, $sk) = run_import($pdo, $src, $m['source_table'], $m['target'], $mp['map'], $mp['fixed'], (string)$m['key_col'], 'add', $me['name']);
            $pdo->prepare('UPDATE ierp_import_maps SET last_run=NOW(), last_count=? WHERE id=?')->execute(array($n, $m['id']));
            $msg = "‘{$m['name']}’ 가져오기를 다시 실행했습니다. {$n}건 저장" . ($sk ? ", 필수 항목이 비어 {$sk}건 건너뜀" : '') . '.';
        } catch (Exception $e) { $err = '가져오는 중 오류: ' . $e->getMessage(); }
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delmap'])) {
    ierp_check_csrf();
    $pdo->prepare('DELETE FROM ierp_import_maps WHERE id=?')->execute(array((int)$_POST['delmap']));
    $msg = '저장된 매칭을 지웠습니다. 이미 가져온 자료는 그대로 남아 있습니다.';
}

/* ---------- 2단계: 테이블 고르기 ---------- */
if ($step === 'tables') {
    $maps = $pdo->query('SELECT * FROM ierp_import_maps ORDER BY id')->fetchAll();
    $s = ierp_source();
    ierp_page_head('기존 DB 가져오기');
    echo '<nav class="steps"><span>1 기존 DB 접속</span><b>2 테이블 고르기</b><span>3 칸 짝짓기</span><span>4 가져오기</span></nav>';
    if ($msg) echo '<section class="card ok"><p>' . ierp_h($msg) . '</p></section>';
    if ($err) echo '<section class="card err"><p>' . ierp_h($err) . '</p></section>';
    if ($maps) {
        echo '<section class="card"><h2>저장된 가져오기</h2><p class="muted">한 번 설정한 가져오기는 버튼 하나로 다시 실행할 수 있습니다. 같은 자료는 중복되지 않고 최신 내용으로 덮어씁니다.</p><div class="tbl"><table><tr><th>이름</th><th>기존 테이블</th><th>i-ERP 메뉴</th><th>마지막 실행</th><th></th></tr>';
        foreach ($maps as $m) echo '<tr><td><b>' . ierp_h($m['name']) . '</b></td><td><code>' . ierp_h($m['source_table']) . '</code></td><td>' . ierp_h(isset($schema[$m['target']]) ? $schema[$m['target']]['title'] : $m['target']) . '</td><td>' . ierp_h($m['last_run'] ? $m['last_run'] . ' · ' . $m['last_count'] . '건' : '-') . '</td><td class="acts"><form method="post"><input type="hidden" name="csrf" value="' . ierp_h(ierp_csrf()) . '"><button class="btn primary sm" name="rerun" value="' . (int)$m['id'] . '">다시 가져오기</button></form><a class="btn sm" href="import.php?step=map&amp;table=' . urlencode($m['source_table']) . '&amp;target=' . urlencode($m['target']) . '&amp;map=' . (int)$m['id'] . '">수정</a><form method="post"><input type="hidden" name="csrf" value="' . ierp_h(ierp_csrf()) . '"><button class="btn sm" name="delmap" value="' . (int)$m['id'] . '">삭제</button></form></td></tr>';
        echo '</table></div></section>';
    }
    echo '<section class="card"><h2>가져올 테이블 고르기</h2><p class="muted">기존 DB <b>' . ierp_h($s['name']) . '</b>의 테이블 목록입니다. 가져올 테이블 옆에서 넣을 i-ERP 메뉴를 고르고 <b>다음</b>을 누르세요. <a href="import.php?step=conn">접속 정보 바꾸기</a></p>';
    echo '<input class="filter" placeholder="테이블 이름으로 찾기" oninput="var q=this.value.toLowerCase();document.querySelectorAll(\'tr[data-t]\').forEach(function(r){r.hidden=r.dataset.t.indexOf(q)<0})">';
    echo '<div class="tbl"><table><tr><th>기존 테이블</th><th>설명</th><th class="r">행 수(대략)</th><th>넣을 i-ERP 메뉴</th></tr>';
    foreach ($tables as $name => $t) {
        echo '<tr data-t="' . ierp_h(strtolower($name . ' ' . $t['comment'])) . '"><td><code>' . ierp_h($name) . '</code></td><td class="muted">' . ierp_h($t['comment']) . '</td><td class="r">' . number_format($t['rows']) . '</td><td><form method="get" class="row"><input type="hidden" name="step" value="map"><input type="hidden" name="table" value="' . ierp_h($name) . '"><select name="target"><option value="">메뉴 선택</option>';
        foreach ($schema as $k => $m) echo '<option value="' . ierp_h($k) . '"' . ($name === 'g5_member' && $k === 'employees' ? ' selected' : '') . '>' . ierp_h($m['title']) . '</option>';
        echo '</select><button class="btn sm">다음</button></form></td></tr>';
    }
    echo '</table></div></section>';
    ierp_page_foot(); exit;
}

/* ---------- 3·4단계: 칸 짝짓기, 미리보기, 가져오기 ---------- */
if ($step === 'map') {
    $table = isset($_GET['table']) ? $_GET['table'] : '';
    $target = isset($_GET['target']) ? $_GET['target'] : '';
    if (!isset($tables[$table]) || !isset($schema[$target])) { header('Location: import.php?step=tables'); exit; }
    $cols = src_columns($src, $table);
    $fields = $schema[$target]['fields'];
    $pk = ''; foreach ($cols as $n => $c) if ($c['key'] === 'PRI') { $pk = $n; break; }

    // 기본값: 저장된 매칭 → 자동 추측
    $map = array(); $fixed = array(); $keyCol = $pk; $mapName = $schema[$target]['title'] . ' ← ' . $table; $mapId = 0;
    if (!empty($_GET['map'])) {
        $st = $pdo->prepare('SELECT * FROM ierp_import_maps WHERE id=?'); $st->execute(array((int)$_GET['map']));
        if ($m = $st->fetch()) { $mp = json_decode($m['mapping'], true); $map = $mp['map']; $fixed = $mp['fixed']; $keyCol = (string)$m['key_col']; $mapName = $m['name']; $mapId = (int)$m['id']; }
    } else {
        foreach ($fields as $f) $map[$f['k']] = guess_col($f, $cols, $HINTS);
    }
    $preview = null; $result = null;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        ierp_check_csrf();
        $map = array(); $fixed = array();
        foreach ($fields as $f) {
            $c = isset($_POST['map'][$f['k']]) ? $_POST['map'][$f['k']] : '';
            $map[$f['k']] = isset($cols[$c]) ? $c : '';
            $fixed[$f['k']] = isset($_POST['fixed'][$f['k']]) ? trim($_POST['fixed'][$f['k']]) : '';
        }
        $keyCol = isset($cols[$_POST['key_col']]) ? $_POST['key_col'] : '';
        $mapName = trim((string)$_POST['map_name']) ?: $mapName;
        $mapId = (int)$_POST['map_id'];
        $missing = array();
        foreach ($fields as $f) if ($f['req'] && $map[$f['k']] === '' && $fixed[$f['k']] === '') $missing[] = $f['l'];
        if ($missing) $err = '필수 항목(' . implode(', ', $missing) . ')에 넣을 칸을 골라 주세요.';
        elseif (isset($_POST['do_run'])) {
            try {
                list($n, $sk) = run_import($pdo, $src, $table, $target, $map, $fixed, $keyCol, $_POST['mode'] === 'replace' ? 'replace' : 'add', $me['name']);
                $json = json_encode(array('map' => $map, 'fixed' => $fixed), JSON_UNESCAPED_UNICODE);
                if (!empty($_POST['save_map'])) {
                    if ($mapId) $pdo->prepare('UPDATE ierp_import_maps SET name=?, key_col=?, mapping=?, last_run=NOW(), last_count=? WHERE id=?')->execute(array($mapName, $keyCol, $json, $n, $mapId));
                    else $pdo->prepare('INSERT INTO ierp_import_maps (name, source_table, target, key_col, mapping, last_run, last_count) VALUES (?,?,?,?,?,NOW(),?)')->execute(array($mapName, $table, $target, $keyCol, $json, $n));
                }
                $result = array($n, $sk);
            } catch (Exception $e) { $err = '가져오는 중 오류가 났습니다. 바뀐 내용은 없습니다. (' . $e->getMessage() . ')'; }
        }
    }
    // 미리보기는 항상 5행
    $sample = $src->query('SELECT * FROM ' . q_ident($table) . ' LIMIT 5')->fetchAll();
    $first = $sample ? $sample[0] : array();

    ierp_page_head('기존 DB 가져오기');
    echo '<nav class="steps"><span>1 기존 DB 접속</span><span>2 테이블 고르기</span><b>3 칸 짝짓기</b><b>4 가져오기</b></nav>';
    if ($result) {
        echo '<section class="card ok"><h2>가져오기를 마쳤습니다</h2><p><b>' . number_format($result[0]) . '건</b>을 i-ERP의 <b>' . ierp_h($schema[$target]['title']) . '</b>에 저장했습니다.' . ($result[1] ? ' 필수 항목이 비어 있는 ' . number_format($result[1]) . '건은 건너뛰었습니다.' : '') . '</p><div class="next"><a class="btn primary" href="./#' . ierp_h($target) . '">i-ERP에서 확인</a><a class="btn" href="import.php?step=tables">다른 테이블 가져오기</a></div></section>';
    }
    if ($err) echo '<section class="card err"><p>' . ierp_h($err) . '</p></section>';
    ?>
    <form method="post" class="card form">
      <input type="hidden" name="csrf" value="<?= ierp_h(ierp_csrf()) ?>"><input type="hidden" name="map_id" value="<?= $mapId ?>">
      <h2><code><?= ierp_h($table) ?></code> → <?= ierp_h($schema[$target]['title']) ?></h2>
      <p class="muted">왼쪽 i-ERP 항목마다 기존 테이블의 어느 칸을 넣을지 고르세요. 이름이 비슷한 칸은 미리 골라 두었습니다. 기존 테이블에 없는 값은 <b>고정값</b>에 적으면 모든 행에 같은 값이 들어갑니다. 비워 둔 항목은 빈칸으로 들어갑니다.</p>
      <div class="tbl"><table class="map">
        <tr><th>i-ERP 항목</th><th>기존 테이블의 칸</th><th>첫 행의 값</th><th>또는 고정값</th></tr>
        <?php foreach ($fields as $f): $sel = isset($map[$f['k']]) ? $map[$f['k']] : ''; ?>
        <tr>
          <td><b><?= ierp_h($f['l']) ?></b><?= $f['req'] ? ' <em class="req">필수</em>' : '' ?><?= $f['opts'] ? '<small>' . ierp_h(implode(' / ', $f['opts'])) . '</small>' : '' ?></td>
          <td><select name="map[<?= ierp_h($f['k']) ?>]" data-k="<?= ierp_h($f['k']) ?>"><option value="">(비워 두기)</option>
            <?php foreach ($cols as $n => $c) echo '<option value="' . ierp_h($n) . '"' . ($n === $sel ? ' selected' : '') . '>' . ierp_h($n . ($c['comment'] !== '' ? ' · ' . $c['comment'] : '')) . '</option>'; ?>
          </select></td>
          <td class="muted val" id="v_<?= ierp_h($f['k']) ?>"><?= $sel !== '' && isset($first[$sel]) ? ierp_h(mb_strimwidth((string)$first[$sel], 0, 40, '…')) : '' ?></td>
          <td><input name="fixed[<?= ierp_h($f['k']) ?>]" value="<?= ierp_h(isset($fixed[$f['k']]) ? $fixed[$f['k']] : '') ?>" <?= $f['opts'] ? 'placeholder="예: ' . ierp_h($f['opts'][0]) . '"' : '' ?>></td>
        </tr>
        <?php endforeach; ?>
      </table></div>
      <div class="grid">
        <label>중복 확인용 칸 (번호처럼 행마다 다른 칸)
          <select name="key_col"><option value="">(없음: 행 전체 내용으로 구분)</option><?php foreach ($cols as $n => $c) echo '<option value="' . ierp_h($n) . '"' . ($n === $keyCol ? ' selected' : '') . '>' . ierp_h($n) . ($c['key'] === 'PRI' ? ' (기본키)' : '') . '</option>'; ?></select>
          <small>같은 자료를 여러 번 가져와도 겹치지 않고 최신 내용으로 덮어쓰는 데 씁니다</small></label>
        <label>이 설정의 이름<input name="map_name" value="<?= ierp_h($mapName) ?>"><small>저장해 두면 나중에 버튼 하나로 다시 가져올 수 있습니다</small></label>
      </div>

      <h3>미리보기 (기존 테이블 앞쪽 <?= count($sample) ?>행을 바꾼 모습)</h3>
      <div class="tbl"><table class="pv"><tr><?php foreach ($fields as $f) echo '<th>' . ierp_h($f['l']) . '</th>'; ?></tr>
        <?php foreach ($sample as $r) { $o = map_row($r, $fields, $map, $fixed); echo '<tr>'; foreach ($fields as $f) { $val = isset($o[$f['k']]) ? ierp_to_db($f['type'], $o[$f['k']]) : ''; if ($f['type'] === 'bool') $val = $val ? '예' : ''; echo '<td>' . ierp_h(mb_strimwidth((string)$val, 0, 30, '…')) . '</td>'; } echo '</tr>'; } ?>
      </table></div>
      <p class="muted">날짜는 YYYY-MM-DD로, 금액은 숫자로 자동 변환됩니다. 칸을 바꾼 뒤 <b>미리보기 새로고침</b>을 누르면 결과를 다시 볼 수 있습니다.</p>

      <div class="grid">
        <label class="inline"><input type="radio" name="mode" value="add" checked> 추가·갱신 (이미 가져온 자료는 최신 내용으로 덮어씀)</label>
        <label class="inline"><input type="radio" name="mode" value="replace"> 이 테이블에서 전에 가져온 자료를 지우고 새로 가져오기</label>
        <label class="inline"><input type="checkbox" name="save_map" value="1" checked> 이 설정 저장하기</label>
      </div>
      <div class="next">
        <button class="btn" name="do_preview" value="1">미리보기 새로고침</button>
        <button class="btn primary" name="do_run" value="1">전체 가져오기 (약 <?= number_format($tables[$table]['rows']) ?>건)</button>
        <a class="btn" href="import.php?step=tables">뒤로</a>
      </div>
      <p class="muted">i-ERP 화면에서 직접 입력한 자료는 가져오기로 지워지지 않습니다.</p>
    </form>
    <script>
    // 칸을 바꾸면 첫 행의 값을 바로 보여 줌
    var FIRST = <?= json_encode($first, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    document.querySelectorAll('select[data-k]').forEach(function (s) {
      s.addEventListener('change', function () { var v = FIRST[s.value]; document.getElementById('v_' + s.dataset.k).textContent = s.value && v != null ? String(v).slice(0, 40) : ''; });
    });
    </script>
    <?php ierp_page_foot(); exit;
}
header('Location: import.php');
