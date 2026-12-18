#!/bin/bash

BASE_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SCREEN_NAME="telegrammgr"
SCREEN_BIN="/usr/bin/screen"
PYTHON_BIN="/usr/bin/python3"
STOP_MARKER="/dev/shm/telegrammgr.stopped"
WATCHDOG=0

if [ "$1" = "--watchdog" ]; then
    WATCHDOG=1
fi

cd "$BASE_DIR" || exit 1

if [ "$WATCHDOG" -eq 1 ] && [ -f "$STOP_MARKER" ]; then
    exit 0
fi

rm -f "$STOP_MARKER"

"$SCREEN_BIN" -wipe >/dev/null 2>&1

if "$SCREEN_BIN" -list | grep -v "Dead" | grep -q "\.${SCREEN_NAME}[[:space:]]"; then
    if [ "$WATCHDOG" -eq 0 ]; then
        echo "[!] Bot já está em execução no screen '${SCREEN_NAME}'."
    fi
    exit 0
fi

echo "[$(date '+%Y-%m-%d %H:%M:%S')] [*] Iniciando Telegram Manager no screen '${SCREEN_NAME}'..."
"$SCREEN_BIN" -dmSL "$SCREEN_NAME" "$PYTHON_BIN" "$BASE_DIR/bot.py"
sleep 1

if "$SCREEN_BIN" -list | grep -v "Dead" | grep -q "\.${SCREEN_NAME}[[:space:]]"; then
    echo "[$(date '+%Y-%m-%d %H:%M:%S')] [+] Bot iniciado com sucesso!"
else
    echo "[$(date '+%Y-%m-%d %H:%M:%S')] [-] Erro ao iniciar o bot. Verifique $BASE_DIR/bot.log"
    exit 1
fi
