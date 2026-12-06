#!/usr/bin/env bash
# 启动定向越野赛道设计系统(PHP 内置服务器,无需数据库)
set -euo pipefail
cd "$(dirname "$0")"

HOST="${HOST:-127.0.0.1}"
PORT="${PORT:-8799}"

echo "赛道设计系统启动中: http://${HOST}:${PORT}"
echo "按 Ctrl+C 停止"
exec php -S "${HOST}:${PORT}" -t public public/index.php
