<?php
// 홍보메일 발송 엔진: 치환 태그, 열람/클릭 추적, SMTP 발송, 예약 발송 처리
if (!defined('IERP')) exit;

/* ---------- 치환 태그 (화면 미리보기와 같은 규칙) ---------- */
function ierp_mail_merge($src, $c, $mkt, $token, $site) {
    $v = array('이름' => $c['name'] ?? '', '회사' => $c['company'] ?? '', '부서' => $c['dept'] ?? '', '직책' => $c['title'] ?? '', '이메일' => $c['email'] ?? '',
        '발신회사' => $mkt['company'] ?? '', '발신주소' => $mkt['address'] ?? '', '발신전화' => $mkt['tel'] ?? '', '발신이메일' => $mkt['fromEmail'] ?? '',
        '수신거부링크' => $site . '/unsubscribe.php?t=' . $token, '오늘' => date('Y.m.d'));
    return preg_replace_callback('/\{\{\s*([^}\s]+)\s*\}\}/u', function ($m) use ($v) {
        if (!array_key_exists($m[1], $v)) return $m[0];
        return $m[1] === '수신거부링크' ? $v[$m[1]] : htmlspecialchars($v[$m[1]], ENT_QUOTES, 'UTF-8');
    }, (string)$src);
}
function ierp_link_sig($token, $url) { $c = ierp_config(); return substr(hash_hmac('sha256', $token . '|' . $url, $c['secret']), 0, 20); }
/* 링크를 클릭 기록 주소로 바꾸고, 열람 확인용 1픽셀 이미지를 넣음 */
function ierp_mail_track($html, $token, $site) {
    $html = preg_replace_callback('/href\s*=\s*"(https?:\/\/[^"]+)"/i', function ($m) use ($token, $site) {
        $u = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
        if (strpos($u, $site . '/unsubscribe.php') === 0) return $m[0];
        return 'href="' . $site . '/click.php?t=' . $token . '&amp;u=' . rawurlencode($u) . '&amp;s=' . ierp_link_sig($token, $u) . '"';
    }, $html);
    $px = '<img src="' . $site . '/track.php?t=' . $token . '" width="1" height="1" alt="" style="display:block;border:0;width:1px;height:1px">';
    return stripos($html, '</body>') !== false ? preg_replace('/<\/body>/i', $px . '</body>', $html, 1) : $html . $px;
}
function ierp_html_to_text($html) {
    $t = preg_replace('/<(br|\/p|\/tr|\/h\d|\/div)[^>]*>/i', "\n", $html);
    $t = preg_replace('/<a [^>]*href="([^"]+)"[^>]*>(.*?)<\/a>/is', '$2 ($1)', $t);
    $t = html_entity_decode(strip_tags(preg_replace('/<(style|script|head)[^>]*>.*?<\/\1>/is', '', $t)), ENT_QUOTES, 'UTF-8');
    return trim(preg_replace("/\n\s*\n+/", "\n\n", preg_replace('/[ \t]+/', ' ', $t)));
}

/* ---------- 아주 작은 SMTP 클라이언트 (외부 라이브러리 없이) ---------- */
class IerpSmtp {
    private $fp; private $cfg; public $log = array();
    function __construct($cfg) { $this->cfg = $cfg; }
    private function read() { $out = ''; while (($l = fgets($this->fp, 1024)) !== false) { $out .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; } $this->log[] = 'S: ' . trim($out); return $out; }
    private function cmd($c, $ok, $hide = false) { fwrite($this->fp, $c . "\r\n"); $this->log[] = 'C: ' . ($hide ? '****' : $c); $r = $this->read(); if (!in_array((int)substr($r, 0, 3), (array)$ok, true)) throw new Exception('SMTP 오류: ' . trim($r)); return $r; }
    function open() {
        $c = $this->cfg; $sec = $c['secure'] ?? 'tls'; $host = ($sec === 'ssl' ? 'ssl://' : '') . $c['host'];
        $ctx = stream_context_create(array('ssl' => array('verify_peer' => empty($c['insecure']), 'verify_peer_name' => empty($c['insecure']), 'SNI_enabled' => true, 'peer_name' => $c['host'])));
        $this->fp = @stream_socket_client($host . ':' . (int)$c['port'], $en, $es, 15, STREAM_CLIENT_CONNECT, $ctx);
        if (!$this->fp) throw new Exception("메일 서버({$c['host']}:{$c['port']})에 접속하지 못했습니다: $es");
        stream_set_timeout($this->fp, 30);
        $r = $this->read(); if ((int)substr($r, 0, 3) !== 220) throw new Exception('SMTP 인사 응답 오류: ' . trim($r));
        $me = gethostname() ?: 'localhost';
        $this->cmd("EHLO $me", 250);
        if ($sec === 'tls') { $this->cmd('STARTTLS', 220); if (!stream_socket_enable_crypto($this->fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new Exception('TLS 암호화 연결에 실패했습니다.'); $this->cmd("EHLO $me", 250); }
        if (!empty($c['user'])) { $this->cmd('AUTH LOGIN', 334); $this->cmd(base64_encode($c['user']), 334, true); $this->cmd(base64_encode($c['pass']), 235, true); }
    }
    function send($fromEmail, $fromName, $to, $subject, $html, $headers = array()) {
        $enc = function ($s) { return '=?UTF-8?B?' . base64_encode($s) . '?='; };
        $b = 'b' . bin2hex(random_bytes(8)); $domain = substr(strrchr($fromEmail, '@'), 1) ?: 'localhost';
        $h = array('Date: ' . date('r'), 'From: ' . $enc($fromName) . " <$fromEmail>", "To: <$to>", 'Subject: ' . $enc($subject), 'Message-ID: <' . bin2hex(random_bytes(10)) . "@$domain>", 'MIME-Version: 1.0', "Content-Type: multipart/alternative; boundary=\"$b\"");
        foreach ($headers as $k => $v) $h[] = "$k: $v";
        $body = "--$b\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode(ierp_html_to_text($html))) .
                "--$b\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html)) . "--$b--\r\n";
        $data = implode("\r\n", $h) . "\r\n\r\n" . $body;
        $data = preg_replace('/^\./m', '..', $data);
        $this->cmd("MAIL FROM:<$fromEmail>", 250); $this->cmd("RCPT TO:<$to>", array(250, 251)); $this->cmd('DATA', 354);
        fwrite($this->fp, $data . "\r\n.\r\n"); $r = $this->read(); if ((int)substr($r, 0, 3) !== 250) throw new Exception('발송 거부: ' . trim($r));
    }
    function close() { if ($this->fp) { @fwrite($this->fp, "QUIT\r\n"); @fclose($this->fp); $this->fp = null; } }
}

/* ---------- 발송 처리: 예약 시각이 된 발송대기 메일을 차례로 보냄 ---------- */
function ierp_mail_tick($pdo, $limit = 40) {
    $smtp = ierp_setting($pdo, 'smtp', null); $mkt = ierp_setting($pdo, 'mkt', array());
    if (!$smtp || empty($smtp['host']) || empty($mkt['fromEmail'])) return array('sent' => 0, 'failed' => 0, 'msg' => 'SMTP 또는 보내는 이메일이 설정되지 않았습니다.');
    $lock = $pdo->query("SELECT GET_LOCK('ierp_mailer', 0)")->fetchColumn();
    if (!$lock) return array('sent' => 0, 'failed' => 0, 'msg' => '다른 발송 작업이 진행 중입니다.');
    $site = rtrim(!empty($smtp['siteUrl']) ? $smtp['siteUrl'] : ierp_site_url(), '/');
    $sent = 0; $failed = 0; $msg = '';
    try {
        $now = time();
        $camps = array();
        foreach (ierp_all_rows($pdo, 'mktCampaigns') as $c) {
            if (($c['status'] ?? '') === '취소') continue;
            if (!empty($c['scheduledAt']) && strtotime($c['scheduledAt']) > $now) continue;
            $camps[$c['id']] = $c;
        }
        if (!$camps) return array('sent' => 0, 'failed' => 0, 'msg' => '보낼 메일이 없습니다.');
        $in = implode(',', array_fill(0, count($camps), '?'));
        $st = $pdo->prepare("SELECT * FROM ierp_mkt_sends WHERE status='발송대기' AND campaign_id IN ($in) ORDER BY sys_created_at LIMIT " . (int)$limit);
        $st->execute(array_keys($camps)); $rows = $st->fetchAll();
        if (!$rows) { ierp_mail_close_campaigns($pdo, array_keys($camps)); return array('sent' => 0, 'failed' => 0, 'msg' => '보낼 메일이 없습니다.'); }
        $cli = new IerpSmtp($smtp); $cli->open();
        $contacts = array(); foreach (ierp_all_rows($pdo, 'mktContacts') as $c) $contacts[$c['id']] = $c;
        foreach ($rows as $raw) {
            $s = ierp_row_out('mktSends', $raw); $camp = $camps[$s['campaignId']];
            $c = isset($contacts[$s['contactId']]) ? $contacts[$s['contactId']] : array('name' => $s['name'], 'company' => $s['company'], 'email' => $s['email']);
            if (($c['consent'] ?? '') === '거부') { $s['status'] = '취소'; $s['error'] = '수신거부'; ierp_upsert($pdo, 'mktSends', $s, 'mailer'); continue; }
            $tok = $s['token'] ?: bin2hex(random_bytes(12)); $s['token'] = $tok;
            $html = ierp_mail_track(ierp_mail_merge($camp['html'], $c, $mkt, $tok, $site), $tok, $site);
            $subject = html_entity_decode(strip_tags(ierp_mail_merge($camp['subject'], $c, $mkt, $tok, $site)), ENT_QUOTES, 'UTF-8');
            try {
                $cli->send($mkt['fromEmail'], $mkt['fromName'] ?: ($mkt['company'] ?? ''), $s['email'], $subject, $html,
                    array('List-Unsubscribe' => '<' . $site . '/unsubscribe.php?t=' . $tok . '>'));
                $s['status'] = '발송완료'; $s['sentAt'] = date('c'); $sent++;
            } catch (Exception $e) {
                $s['status'] = '실패'; $s['error'] = mb_substr($e->getMessage(), 0, 200); $failed++;
                if (strpos($e->getMessage(), '접속') !== false) { ierp_upsert($pdo, 'mktSends', $s, 'mailer'); throw $e; }
            }
            ierp_upsert($pdo, 'mktSends', $s, 'mailer');
            if (!empty($smtp['delayMs'])) usleep((int)$smtp['delayMs'] * 1000);
        }
        $cli->close();
        ierp_mail_close_campaigns($pdo, array_keys($camps));
    } catch (Exception $e) { $msg = $e->getMessage(); }
    finally { $pdo->query("SELECT RELEASE_LOCK('ierp_mailer')"); ierp_setting_set($pdo, 'mail_last_tick', date('c')); }
    return array('sent' => $sent, 'failed' => $failed, 'msg' => $msg ?: "$sent 통 발송" . ($failed ? ", $failed 통 실패" : ''));
}
function ierp_mail_close_campaigns($pdo, $ids) {
    foreach ($ids as $id) {
        $st = $pdo->prepare("SELECT COUNT(*) FROM ierp_mkt_sends WHERE campaign_id=? AND status='발송대기'"); $st->execute(array($id));
        if ((int)$st->fetchColumn() === 0) { $c = ierp_get_row($pdo, 'mktCampaigns', $id); if ($c && $c['status'] !== '발송완료' && $c['status'] !== '취소') { $c['status'] = '발송완료'; $c['sentAt'] = date('c'); ierp_upsert($pdo, 'mktCampaigns', $c, 'mailer'); } }
    }
}
/* 크론이 없어도 동작하도록: 사용자 화면 요청 끝에 1분에 한 번 조금씩 발송 */
function ierp_mail_maybe_tick($pdo) {
    $last = ierp_setting($pdo, 'mail_last_tick', '');
    if ($last && time() - strtotime($last) < 60) return;
    if (function_exists('fastcgi_finish_request')) { fastcgi_finish_request(); ierp_mail_tick($pdo, 30); }
}
function ierp_send_by_token($pdo, $token) {
    if (!preg_match('/^[A-Za-z0-9]{6,80}$/', (string)$token)) return null;
    $st = $pdo->prepare('SELECT * FROM ierp_mkt_sends WHERE token=? LIMIT 1'); $st->execute(array($token)); $r = $st->fetch();
    return $r ? ierp_row_out('mktSends', $r) : null;
}
