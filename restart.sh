#!/bin/bash

BASE_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

echo "[*] Reiniciando Telegram Manager..."
"$BASE_DIR/stop.sh"
sleep 2
"$BASE_DIR/start.sh"
