"""
Módulo de configuração do Telegram Manager para rTorrent.
Carrega e gerencia opções de config.json.
"""
import os
import json
from typing import List

CONFIG_FILE = os.path.join(os.path.dirname(os.path.abspath(__file__)), "config.json")

class Config:
    def __init__(self):
        self.bot_token: str = ""
        self.allowed_user_ids: List[int] = []
        self.scgi_host: str = "127.0.0.1"
        self.scgi_port: int = 5000
        self.download_dir: str = os.path.expanduser("~/downloads")
        self.page_size: int = 6
        self.webapp_token: str = ""
        self.webapp_url: str = ""
        self.load()

    def load(self):
        if not os.path.exists(CONFIG_FILE):
            return
        try:
            with open(CONFIG_FILE, "r", encoding="utf-8") as f:
                data = json.load(f)
                self.bot_token = data.get("bot_token", self.bot_token)
                self.allowed_user_ids = [int(uid) for uid in data.get("allowed_user_ids", [])]
                self.scgi_host = data.get("scgi_host", self.scgi_host)
                self.scgi_port = int(data.get("scgi_port", self.scgi_port))
                self.download_dir = data.get("download_dir", self.download_dir)
                self.page_size = int(data.get("page_size", self.page_size))
                self.webapp_token = data.get("webapp_token", self.webapp_token)
                self.webapp_url = data.get("webapp_url", self.webapp_url)
        except Exception as e:
            print(f"[Config] Erro ao carregar {CONFIG_FILE}: {e}")

    def is_user_allowed(self, user_id: int) -> bool:
        if not self.allowed_user_ids:
            return True
        return user_id in self.allowed_user_ids

config = Config()
