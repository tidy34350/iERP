<?php
// i-ERP 데이터 API (화면 index.html이 호출)
require __DIR__ . '/lib.php';
if (!ierp_installed()) ierp_json(array('error' => 'not_installed'), 503);
ierp_session();

$a = isset($_GET['a']) ? $_GET['a'] : '';
$in = array();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // 다른 사이트에서 몰래 보내는 요청을 막기 위해 JSON + 사용자 지정 헤더만 받음
    if (empty($_SERVER['HTTP_X_IERP'])) ierp_json(array('error' => 'bad_request'), 400);
    $in = json_decode(file_get_contents('php://input'), true); if (!is_array($in)) $in = array();
}

try {
    $pdo = ierp_db();

    if ($a === 'login') {
        $r = ierp_login($pdo, trim((string)($in['username'] ?? '')), (string)($in['password'] ?? ''));
        if (!is_array($r)) ierp_json(array('error' => $r), 401);
        ierp_json(array('ok' => true));
    }
    if ($a === 'logout') { $_SESSION = array(); session_destroy(); ierp_json(array('ok' => true)); }

    $u = ierp_user();
    $me = $u ? ierp_employee($pdo, $u['employee_id']) : null;
    if (!$me) ierp_json(array('error' => 'login_required'), 401);
    $schema = ierp_schema();

    if ($a === 'all') {
        list($data, $menus) = ierp_visible_data($pdo, $me);
        list($perms, $people) = ierp_perms($pdo);
        $mkt = ierp_setting($pdo, 'mkt', new stdClass());
        $out = array('data' => $data, 'me' => $me, 'menus' => $menus, 'admin' => ierp_is_admin($me), 'site' => ierp_site_url(), 'time' => date('c'),
            'settings' => array('permissions' => array('perms' => $perms, 'people' => $people), 'counters' => ierp_setting($pdo, 'counters', new stdClass()), 'mkt' => $mkt));
        if (function_exists('fastcgi_finish_request')) { header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); echo json_encode($out, JSON_UNESCAPED_UNICODE); fastcgi_finish_request(); ierp_mail_maybe_tick($pdo); exit; }
        ierp_json($out);
    }

    $menus = ierp_menus_for($pdo, $me);
    $col = (string)($in['col'] ?? '');

    if ($a === 'save' || $a === 'bulk') {
        if (!isset($schema[$col])) ierp_json(array('error' => '알 수 없는 메뉴입니다.'), 400);
        $rows = $a === 'save' ? array($in['row'] ?? null) : (is_array($in['rows'] ?? null) ? $in['rows'] : array());
        $saved = array(); $errors = array();
        foreach ($rows as $row) {
            if (!is_array($row) || empty($row['id']) || !preg_match('/^[A-Za-z0-9_\-.:]{1,64}$/', $row['id'])) { $errors[] = '잘못된 데이터입니다.'; continue; }
            $old = ierp_get_row($pdo, $col, $row['id']);
            $ok = ierp_can_save($pdo, $me, $menus, $col, $row, $old);
            if ($ok !== true) { $errors[] = $ok; continue; }
            foreach ($schema[$col]['fields'] as $f) if ($f['req'] && $f['type'] !== 'auto' && (!isset($row[$f['k']]) || trim((string)$row[$f['k']]) === '')) { $errors[] = "'" . $f['l'] . "' 항목을 입력하세요."; continue 2; }
            if ($old && !empty($schema[$col]['counter'])) $row['no'] = $old['no'];            // 견적·발주 번호는 바꿀 수 없음
            $pdo->beginTransaction();
            try {
                if (!$old && !empty($schema[$col]['counter'])) $row['no'] = ierp_next_no($pdo, $col);   // 새 번호는 서버가 정함
                ierp_upsert($pdo, $col, $row, $me['name']);
                $pdo->commit();
            } catch (Exception $e) { $pdo->rollBack(); throw $e; }
            $saved[] = ierp_get_row($pdo, $col, $row['id']);
        }
        if ($a === 'save') { if ($errors) ierp_json(array('error' => $errors[0]), 403); ierp_json(array('row' => $saved[0])); }
        ierp_json(array('rows' => $saved, 'errors' => $errors));
    }

    if ($a === 'delete') {
        if (!isset($schema[$col])) ierp_json(array('error' => '알 수 없는 메뉴입니다.'), 400);
        $ids = array_values(array_filter((array)($in['ids'] ?? array()), 'is_string'));
        $n = 0;
        foreach ($ids as $id) {
            $old = ierp_get_row($pdo, $col, $id); if (!$old) continue;
            $who = $schema[$col]['who'];
            if ($who && !ierp_can_manage($me, $menus, $col)) { if (!($old[$who] === $me['name'] && in_array($old['status'], array('작성중', '결재대기'), true))) ierp_json(array('error' => '본인이 올린 처리 전 신청만 지울 수 있습니다.'), 403); }
            elseif (!$who && !isset(ierp_cols_for_menus($menus)[$col]) && !ierp_is_top($me)) ierp_json(array('error' => '이 메뉴를 수정할 권한이 없습니다.'), 403);
            $st = $pdo->prepare('DELETE FROM ' . ierp_table($col) . ' WHERE id=?'); $st->execute(array($id)); $n += $st->rowCount();
            if (!empty($schema[$col]['counter'])) { $c = ierp_setting($pdo, 'counters', array()); if ((int)$old['no'] > (int)($c[$col] ?? 0)) { $c[$col] = (int)$old['no']; ierp_setting_set($pdo, 'counters', $c); } }
        }
        ierp_json(array('deleted' => $n));
    }

    if ($a === 'setting') {
        $key = (string)($in['key'] ?? ''); $val = $in['value'] ?? null;
        if ($key === 'permissions') {
            if (!ierp_is_admin($me)) ierp_json(array('error' => '권한설정은 전산·대표이사 등급만 바꿀 수 있습니다.'), 403);
            if (!is_array($val) || !is_array($val['perms'] ?? null)) ierp_json(array('error' => '잘못된 데이터입니다.'), 400);
            $val['menus'] = ierp_meta()['permMenus']; $val['updatedBy'] = $me['name']; $val['updatedAt'] = date('c');
            ierp_setting_set($pdo, 'permissions', $val); ierp_json(array('ok' => true));
        }
        if ($key === 'mkt') {
            if (!ierp_is_top($me) && !in_array('mktTemplates', $menus, true)) ierp_json(array('error' => '발신자 정보를 바꿀 권한이 없습니다.'), 403);
            $clean = array(); foreach (array('company', 'address', 'tel', 'fromEmail', 'fromName') as $k) $clean[$k] = mb_substr(trim((string)($val[$k] ?? '')), 0, 200);
            $clean['adPrefix'] = true;
            if ($clean['fromEmail'] !== '' && !filter_var($clean['fromEmail'], FILTER_VALIDATE_EMAIL)) ierp_json(array('error' => '보내는 이메일 형식이 맞지 않습니다.'), 400);
            ierp_setting_set($pdo, 'mkt', $clean); ierp_json(array('ok' => true));
        }
        ierp_json(array('error' => '알 수 없는 설정입니다.'), 400);
    }

    if ($a === 'mailtick') {   // 발송 목록을 만든 직후 바로 보내기
        if (!ierp_is_top($me) && !in_array('mktCampaigns', $menus, true)) ierp_json(array('error' => '권한이 없습니다.'), 403);
        ierp_json(ierp_mail_tick($pdo, 40));
    }

    ierp_json(array('error' => 'unknown_action'), 404);
} catch (Exception $e) {
    error_log('[i-ERP] ' . $e->getMessage());
    ierp_json(array('error' => '서버 오류가 발생했습니다. 관리자에게 문의하세요.'), 500);
}
