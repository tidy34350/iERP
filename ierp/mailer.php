<?php
// 예약·대기 메일 발송기. 서버 크론에 1분마다 실행되도록 등록하세요:
//   * * * * * php /경로/ierp/mailer.php >/dev/null 2>&1
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('명령줄에서만 실행합니다.'); }
require __DIR__ . '/lib.php';
if (!ierp_installed()) exit("설치 전입니다.\n");
$r = ierp_mail_tick(ierp_db(), 200);
echo date('Y-m-d H:i:s') . ' ' . $r['msg'] . "\n";
