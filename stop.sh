#!/bin/bash

BASE_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SCREEN_NAME="telegrammgr"
SCREEN_BIN="/usr/bin/screen"
STOP_MARKER="/dev/shm/telegrammgr.stopped"

# Marca parada manual para o watchdog do cron não reiniciar (limpa automaticamente no reboot)
touch "$STOP_MARKER"

if "$SCREEN_BIN" -list | grep -v "Dead" | grep -q "\.${SCREEN_NAME}[[:space:]]"; then
    echo "[*] Encerrando sessão screen '${SCREEN_NAME}'..."
    "$SCREEN_BIN" -S "$SCREEN_NAME" -X quit
    sleep 1
    if "$SCREEN_BIN" -list | grep -v "Dead" | grep -q "\.${SCREEN_NAME}[[:space:]]"; then
        echo "[!] Forçando encerramento..."
        pkill -f "$BASE_DIR/bot.py"
    fi
    echo "[+] Bot parado com sucesso."
else
    echo "[!] Nenhuma sessão '${SCREEN_NAME}' ativa."
    pkill -f "$BASE_DIR/bot.py" 2>/dev/null
fi
