<?php
// i-ERP 자동 테스트: 실제 서버(API)와 DB를 상대로 핵심 기능이 되는지 확인한다.
//   BASE_URL (기본 http://127.0.0.1:8080/ierp/)  MAILPIT_API (기본 http://127.0.0.1:8025)  TEST_PASS (기본 test1234)
// 실패가 하나라도 있으면 종료 코드 1 → GitHub Actions에서 빨간 X로 표시됨
if (PHP_SAPI !== 'cli') exit;
$BASE = rtrim(getenv('BASE_URL') ?: 'http://127.0.0.1:8080/ierp', '/') . '/';
$MAILPIT = rtrim(getenv('MAILPIT_API') ?: 'http://127.0.0.1:8025', '/');
$PW = getenv('TEST_PASS') ?: 'test1234';
$fail = 0; $pass = 0;
function ok($cond, $msg, $detail = '') { global $fail, $pass; if ($cond) { $pass++; echo "  ✔ $msg\n"; } else { $fail++; echo "  ✘ $msg" . ($detail ? "  → $detail" : '') . "\n"; } }

class Client {
    private $jar;
    function __construct() { $this->jar = tempnam(sys_get_temp_dir(), 'ck'); }
    function req($method, $url, $body = null, $json = true) {
        $ch = curl_init($url);
        $h = array();
        if ($body !== null) { curl_setopt($ch, CURLOPT_POST, true); if ($json) { $h[] = 'Content-Type: application/json'; $h[] = 'X-IERP: 1'; $body = json_encode($body, JSON_UNESCAPED_UNICODE); } else $body = http_build_query($body); curl_setopt($ch, CURLOPT_POSTFIELDS, $body); }
        curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => false));
        $out = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $loc = curl_getinfo($ch, CURLINFO_REDIRECT_URL); curl_close($ch);
        return array($code, $out, json_decode((string)$out, true), $loc);
    }
    function api($a, $body = null) { global $BASE; return $this->req($body === null ? 'GET' : 'POST', $BASE . 'api.php?a=' . $a, $body); }
    function login($u, $p) { $r = $this->api('login', array('username' => $u, 'password' => $p)); return $r[0] === 200; }
}
function uid() { return 't' . bin2hex(random_bytes(6)); }
function find($rows, $k, $v) { foreach ($rows as $r) if (($r[$k] ?? null) === $v) return $r; return null; }

echo "i-ERP 자동 테스트 · $BASE\n\n[1] 화면과 로그인\n";
$anon = new Client();
list($c, $html) = $anon->req('GET', $BASE . 'index.html');
ok($c === 200 && strpos($html, 'IERP_SERVER') !== false, '화면(index.html)이 열림', "HTTP $c");
list($c) = $anon->api('all'); ok($c === 401, '로그인 없이 자료를 볼 수 없음', "HTTP $c");
ok(!$anon->login('admin', 'wrong-password'), '틀린 비밀번호는 거부됨');

$admin = new Client(); ok($admin->login('admin', $PW), '관리자 로그인');
list($c, , $all) = $admin->api('all');
ok($c === 200 && count($all['data']['employees'] ?? array()) > 0, '관리자가 전체 자료를 받음', 'employees ' . count($all['data']['employees'] ?? array()));
ok(($all['me']['access'] ?? '') === '전산', '관리자의 관리등급이 전산');

echo "\n[2] 견적번호는 서버가 정하고 다시 쓰지 않음\n";
$maxNo = max(array_map(function ($q) { return (int)$q['no']; }, $all['data']['quotes']));
$q1 = array('id' => uid(), 'company' => '테스트업체', 'project' => '자동테스트 견적', 'status' => '견적중', 'no' => 1);
list($c, , $r) = $admin->api('save', array('col' => 'quotes', 'row' => $q1));
ok($c === 200 && $r['row']['no'] === $maxNo + 1, "새 견적번호 = 기존 최대 + 1 ({$r['row']['no']})", json_encode($r));
$admin->api('delete', array('col' => 'quotes', 'ids' => array($q1['id'])));
$q2 = array('id' => uid(), 'company' => '테스트업체', 'project' => '자동테스트 견적2', 'status' => '견적중');
list($c, , $r2) = $admin->api('save', array('col' => 'quotes', 'row' => $q2));
ok($c === 200 && $r2['row']['no'] === $maxNo + 2, "지운 번호는 다시 쓰지 않음 ({$r2['row']['no']})");
$r2['row']['no'] = 1; list($c, , $r3) = $admin->api('save', array('col' => 'quotes', 'row' => $r2['row']));
ok($r3['row']['no'] === $maxNo + 2, '저장된 견적번호는 바꿀 수 없음');

echo "\n[3] 부서 권한 (서버에서 검사)\n";
$staff = new Client(); ok($staff->login('hnjung', $PW), '시스템팀 정하늘 로그인');
list(, , $sa) = $staff->api('all');
ok(count($sa['data']['incomes']) === 0, '권한 없는 수입관리 자료를 받지 않음');
list($c) = $staff->api('save', array('col' => 'incomes', 'row' => array('id' => uid(), 'company' => 'x', 'project' => 'y', 'orderAmt' => 1)));
ok($c === 403, '권한 없는 메뉴에 억지로 저장하면 거부됨', "HTTP $c");
list($c) = $staff->api('setting', array('key' => 'permissions', 'value' => array('perms' => array())));
ok($c === 403, '일반 직원은 권한설정을 바꿀 수 없음', "HTTP $c");
$foreign = array_filter($sa['data']['leaves'], function ($l) { return $l['applicant'] !== '정하늘' && $l['approver'] !== '정하늘'; });
ok(count($foreign) === 0, '다른 직원의 휴가는 보이지 않음');

echo "\n[4] 결재: 신청 → 부서장 승인 → 수정 잠금\n";
$leave = array('id' => uid(), 'applicant' => '정하늘', 'dept' => '시스템팀', 'kind' => '연차', 'start' => '2027-01-11', 'end' => '2027-01-12', 'days' => 2, 'reason' => '자동테스트', 'approver' => '김도현', 'status' => '결재대기');
list($c) = $staff->api('save', array('col' => 'leaves', 'row' => $leave)); ok($c === 200, '정하늘 연차 신청', "HTTP $c");
$fake = $leave; $fake['id'] = uid(); $fake['applicant'] = '오민재';
list($c) = $staff->api('save', array('col' => 'leaves', 'row' => $fake)); ok($c === 403, '남의 이름으로는 신청할 수 없음', "HTTP $c");
$head = new Client(); ok($head->login('dhkim', $PW), '시스템팀 부서장 김도현 로그인');
list(, , $ha) = $head->api('all'); $mine = find($ha['data']['leaves'], 'id', $leave['id']);
ok($mine !== null, '부서장에게 팀원 신청이 보임');
$mine['status'] = '승인'; $mine['decidedAt'] = date('Y-m-d');
list($c) = $head->api('save', array('col' => 'leaves', 'row' => $mine)); ok($c === 200, '부서장이 승인', "HTTP $c");
$mine['reason'] = '승인 후 몰래 수정';
list($c) = $staff->api('save', array('col' => 'leaves', 'row' => $mine)); ok($c === 403, '승인된 신청은 본인도 수정할 수 없음', "HTTP $c");

echo "\n[5] 홍보메일: 발송 → 열람·클릭 기록 → 수신거부\n";
$mkt = new Client(); ok($mkt->login('cwyoon', $PW), '영업팀 윤채원 로그인');
list(, , $ma) = $mkt->api('all');
$targets = array_slice(array_values(array_filter($ma['data']['mktContacts'], function ($c) { return $c['consent'] === '동의'; })), 0, 2);
$before = json_decode((string)@file_get_contents($MAILPIT . '/api/v1/messages?limit=1'), true);
$cid = uid();
$camp = array('id' => $cid, 'title' => '자동테스트', 'slot' => 1, 'subject' => '(광고) {{이름}}님 자동테스트', 'html' => '<html><body><p>{{회사}} {{이름}}님</p><a href="https://example.com/product">제품 보기</a> <a href="{{수신거부링크}}">수신거부</a></body></html>', 'cats' => '테스트', 'count' => count($targets), 'sender' => '윤채원', 'createdAt' => date('c'), 'status' => '발송대기');
list($c) = $mkt->api('save', array('col' => 'mktCampaigns', 'row' => $camp)); ok($c === 200, '발송 등록', "HTTP $c");
$sends = array(); foreach ($targets as $t) $sends[] = array('id' => uid(), 'campaignId' => $cid, 'contactId' => $t['id'], 'email' => $t['email'], 'name' => $t['name'], 'company' => $t['company'], 'category' => $t['category'], 'token' => uid() . uid(), 'status' => '발송대기', 'sentAt' => '', 'openedAt' => '', 'openCount' => 0, 'clickCount' => 0);
list($c, , $br) = $mkt->api('bulk', array('col' => 'mktSends', 'rows' => $sends)); ok($c === 200 && !$br['errors'], '받는 사람 목록 저장');
list($c, , $tick) = $mkt->api('mailtick', array()); ok(($tick['sent'] ?? 0) === count($targets), "실제 발송 {$tick['sent']}통", $tick['msg'] ?? '');
$after = json_decode((string)@file_get_contents($MAILPIT . '/api/v1/messages?limit=1'), true);
if ($before !== null && $after !== null) ok($after['total'] - $before['total'] === count($targets), '테스트 메일함에 메일이 도착함', ($after['total'] - $before['total']) . '통');
else echo "  - 테스트 메일함(Mailpit)에 접속하지 못해 도착 확인은 건너뜀\n";
$tok = $sends[0]['token'];
list($c, $gif) = $anon->req('GET', $BASE . 'track.php?t=' . $tok); ok($c === 200 && substr($gif, 0, 3) === 'GIF', '열람 확인 이미지 응답');
if ($after !== null && !empty($after['messages'][0]['ID'])) {
    $msg = json_decode((string)@file_get_contents($MAILPIT . '/api/v1/message/' . $after['messages'][0]['ID']), true);
    preg_match('/href="([^"]*click\.php[^"]+)"/', $msg['HTML'] ?? '', $m);
    if ($m) { list($c, , , $loc) = $anon->req('GET', html_entity_decode($m[1])); ok($c === 302 && $loc === 'https://example.com/product', '메일 속 링크 클릭 → 원래 주소로 이동', "HTTP $c $loc"); }
    ok(strpos($msg['HTML'] ?? '', 'track.php?t=') !== false && strpos($msg['HTML'] ?? '', 'http') !== false, '메일에 열람 확인용 전체 주소가 들어감');
}
list(, , $ma2) = $mkt->api('all'); $s0 = find($ma2['data']['mktSends'], 'token', $tok);
ok($s0 && $s0['openedAt'] !== '' && $s0['openCount'] >= 1, '열람 시각이 기록됨', json_encode($s0, JSON_UNESCAPED_UNICODE));
list($c) = $anon->req('GET', $BASE . 'click.php?t=' . $tok . '&u=' . rawurlencode('https://evil.example') . '&s=bad'); ok($c === 400, '위조된 링크는 이동하지 않음');
$anon->req('POST', $BASE . 'unsubscribe.php', array('t' => $tok), false);
list(, , $ma3) = $mkt->api('all'); $ct = find($ma3['data']['mktContacts'], 'id', $targets[0]['id']);
ok($ct && $ct['consent'] === '거부', '수신거부하면 연락처가 ‘거부’로 바뀜');

// 테스트로 만든 자료 정리
$admin->api('delete', array('col' => 'quotes', 'ids' => array($q2['id'])));
$ct['consent'] = '동의'; $mkt->api('save', array('col' => 'mktContacts', 'row' => $ct));

echo "\n결과: 통과 $pass · 실패 $fail\n";
exit($fail ? 1 : 0);
