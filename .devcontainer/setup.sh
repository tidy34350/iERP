#!/bin/bash
# 처음 한 번: PHP, MariaDB, 테스트 메일함(Mailpit) 설치
set -e
sudo apt-get update -q
sudo DEBIAN_FRONTEND=noninteractive apt-get install -y -q php-cli php-mysql php-mbstring php-curl mariadb-server
curl -sL https://raw.githubusercontent.com/axllent/mailpit/develop/install.sh | sudo bash
echo "설치 완료"
