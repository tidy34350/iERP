<?php
// 테스트용 자동 설치 (Codespaces·GitHub Actions에서 사용)
// 브라우저 설치 화면(install.php) 대신, 환경변수로 받은 값으로 바로 설치한다.
//   DB_HOST DB_PORT DB_USER DB_PASS DB_NAME SITE_URL SMTP_HOST SMTP_PORT SAMPLE(1/0) TEST_PASS
if (PHP_SAPI !== 'cli') exit("명령줄에서만 실행합니다.\n");
require __DIR__ . '/../ierp/lib.php';

$env = function ($k, $d) { $v = getenv($k); return ($v === false || $v === '') ? $d : $v; };
$host = $env('DB_HOST', '127.0.0.1'); $port = (int)$env('DB_PORT', 3306);
$user = $env('DB_USER', 'root'); $pass = $env('DB_PASS', ''); $name = $env('DB_NAME', 'ierp');
$site = rtrim($env('SITE_URL', 'http://localhost:8080/ierp'), '/');
$testPass = $env('TEST_PASS', 'test1234'); $sample = $env('SAMPLE', '1') === '1';

if (ierp_installed() && !in_array('--force', $argv, true)) { echo "이미 설치되어 있습니다 (ierp/config.php). 다시 설치하려면 --force\n"; exit(0); }

$pdo = ierp_pdo_connect($host, $port, $user, $pass);
if (in_array('--force', $argv, true)) $pdo->exec("DROP DATABASE IF EXISTS `$name`");
$pdo->exec("CREATE DATABASE IF NOT EXISTS `$name` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo->exec("USE `$name`"); $pdo->exec("SET time_zone = '+09:00'");
ierp_migrate($pdo, true);

// 예시 데이터 (가상 회사·가상 인물)
if ($sample) {
    $data = json_decode(file_get_contents(__DIR__ . '/../ierp/sample.json'), true);
    foreach ($data as $col => $rows) if (isset(ierp_schema()[$col])) foreach ($rows as $r) ierp_upsert($pdo, $col, $r, 'sample');
}
// 관리자 + 예시 직원 전원에게 테스트 계정 (아이디 = 사원관리의 아이디, 비밀번호 = TEST_PASS)
$adminId = 'emp-admin';
ierp_upsert($pdo, 'employees', array('id' => $adminId, 'name' => '관리자', 'dept' => '총무회계팀', 'position' => '', 'role' => '팀원', 'access' => '전산', 'userId' => 'admin', 'annualLeave' => 15, 'joined' => date('Y-m-d')), 'install');
$accounts = array(array('admin', $adminId, '관리자'));
foreach (ierp_all_rows($pdo, 'employees') as $e) if ($e['userId'] && $e['id'] !== $adminId) $accounts[] = array($e['userId'], $e['id'], $e['name']);
$st = $pdo->prepare('INSERT INTO ierp_users (username, password_hash, employee_id) VALUES (?,?,?) ON DUPLICATE KEY UPDATE password_hash=VALUES(password_hash), employee_id=VALUES(employee_id)');
$hash = password_hash($testPass, PASSWORD_DEFAULT);
foreach ($accounts as $a) $st->execute(array($a[0], $hash, $a[1]));

// 메일: 실제로 나가지 않고 테스트 메일함(Mailpit)으로 들어가게
ierp_setting_set($pdo, 'smtp', array('host' => $env('SMTP_HOST', '127.0.0.1'), 'port' => (int)$env('SMTP_PORT', 1025), 'secure' => 'none', 'user' => '', 'pass' => '', 'delayMs' => 0));
ierp_setting_set($pdo, 'mkt', array('company' => '아이엔지글로벌(테스트)', 'fromName' => 'i-ERP 테스트', 'fromEmail' => 'test@ierp.local', 'tel' => '000-0000-0000', 'address' => '테스트 주소', 'adPrefix' => true));

$cfg = "<?php\n// 테스트 환경 자동 설치 설정 (깃허브에 올리지 않음)\nreturn " . var_export(array(
    'db' => array('host' => $host, 'port' => $port, 'user' => $user, 'pass' => $pass, 'name' => $name),
    'site_url' => $site, 'secret' => bin2hex(random_bytes(24)), 'installed_at' => date('Y-m-d H:i:s'), 'test' => true,
), true) . ";\n";
file_put_contents(ierp_config_path(), $cfg);

echo "설치 완료: DB '$name', 사이트 $site\n";
echo "테스트 계정 (비밀번호 모두 '$testPass'):\n";
foreach ($accounts as $a) {
    $e = ierp_employee($pdo, $a[1]);
    printf("  %-8s %s (%s · %s)\n", $a[0], $a[2], $e['dept'], $e['access'] ?: '부서');
}
