#!/bin/bash
# 켤 때마다: DB·메일함·웹서버를 켜고, 처음이면 i-ERP를 자동 설치
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
sudo service mariadb start >/dev/null 2>&1 </dev/null
for i in $(seq 1 30); do sudo mysql -e "SELECT 1" >/dev/null 2>&1 && break; sleep 1; done
sudo mysql -e "CREATE USER IF NOT EXISTS 'ierp'@'localhost' IDENTIFIED BY 'ierp'; CREATE USER IF NOT EXISTS 'ierp'@'127.0.0.1' IDENTIFIED BY 'ierp';
  GRANT ALL PRIVILEGES ON *.* TO 'ierp'@'localhost'; GRANT ALL PRIVILEGES ON *.* TO 'ierp'@'127.0.0.1'; FLUSH PRIVILEGES;"
pgrep -x mailpit >/dev/null || setsid nohup mailpit --smtp 0.0.0.0:1025 --listen 0.0.0.0:8025 > /tmp/mailpit.log 2>&1 </dev/null &
if [ -n "$CODESPACE_NAME" ]; then SITE="https://${CODESPACE_NAME}-8080.${GITHUB_CODESPACES_PORT_FORWARDING_DOMAIN}/ierp"; else SITE="http://localhost:8080/ierp"; fi
[ -f "$ROOT/ierp/config.php" ] || DB_USER=ierp DB_PASS=ierp SITE_URL="$SITE" php "$ROOT/tools/auto-install.php"
pgrep -f "php -S 0.0.0.0:8080" >/dev/null || setsid nohup php -S 0.0.0.0:8080 -t "$ROOT" > /tmp/php-server.log 2>&1 </dev/null &
# 예약 메일 발송기 (실제 서버의 크론 대신 1분마다 실행)
pgrep -f "ierp-mailer-loop" >/dev/null || setsid nohup bash -c "exec -a ierp-mailer-loop bash -c 'while true; do php $ROOT/ierp/mailer.php; sleep 60; done'" > /tmp/mailer.log 2>&1 </dev/null &
echo "i-ERP: 8080번 포트 / 테스트 메일함: 8025번 포트 / 테스트 계정 비밀번호: test1234"

④ .github/workflows/test.yml

yaml
name: i-ERP 자동 테스트
on:
  push:
  pull_request:
  workflow_dispatch:
jobs:
  test:
    runs-on: ubuntu-latest
    services:
      db:
        image: mariadb:11
        env:
          MARIADB_ROOT_PASSWORD: root
        ports: ["3306:3306"]
        options: >-
          --health-cmd="healthcheck.sh --connect --innodb_initialized"
          --health-interval=5s --health-timeout=5s --health-retries=20
      mail:
        image: axllent/mailpit
        ports: ["1025:1025", "8025:8025"]
    steps:
      - uses: actions/checkout@v4
      - uses: shivammathur/setup-php@v2
        with:
          php-version: "8.2"
          extensions: pdo_mysql, mbstring, curl
      - name: 문법 검사
        run: for f in ierp/*.php tools/*.php; do php -l "$f" || exit 1; done
      - name: i-ERP 설치
        env: { DB_HOST: 127.0.0.1, DB_USER: root, DB_PASS: root, SITE_URL: "http://127.0.0.1:8080/ierp" }
        run: php tools/auto-install.php
      - name: 웹서버 켜기
        run: |
          php -S 127.0.0.1:8080 -t . > /tmp/php-server.log 2>&1 &
          for i in $(seq 1 20); do curl -fs http://127.0.0.1:8080/ierp/index.html >/dev/null && break; sleep 1; done
      - name: 기능 테스트
        run: php tools/smoke-test.php
      - name: 실패 시 서버 기록 보기
        if: failure()
        run: cat /tmp/php-server.log
