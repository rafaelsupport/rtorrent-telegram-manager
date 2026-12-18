#!/bin/bash

BASE_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SCREEN_NAME="telegrammgr"

echo "=== Status do Telegram Manager ==="
if screen -list | grep -q "\.${SCREEN_NAME}[[:space:]]"; then
    echo "[✓] Screen '${SCREEN_NAME}' ATIVO."
    ps aux | grep "[b]ot.py"
else
    echo "[✗] Screen '${SCREEN_NAME}' INATIVO."
fi

echo ""
echo "=== Últimas 10 linhas do log (bot.log) ==="
if [ -f "$BASE_DIR/bot.log" ]; then
    tail -n 10 "$BASE_DIR/bot.log"
else
    echo "Arquivo bot.log ainda não gerado."
fi
