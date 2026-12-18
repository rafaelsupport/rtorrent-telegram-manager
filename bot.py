#!/usr/bin/env python3
"""
Telegram rTorrent Manager Bot
=============================
Gerenciador completo do rTorrent via Telegram.
- Adiciona torrents enviando arquivos .torrent diretamente no chat.
- Adiciona torrents enviando links Magnet.
- Listagem inteligente por status (Baixando, Semeando, Pausados, Todos).
- Navegação interativa com botões e paginação.
- Detalhes do torrent em tempo real (progresso, velocidades, ratio, tamanho).
- Pausar e Retomar torrents.
- Remoção segura com confirmação (Apenas remover do rTorrent ou Excluir Arquivos do Disco).
- Pesquisa rápida de torrents por nome.
- Monitoramento de banda e espaço livre em disco.
- Restrição de acesso por ID de usuário (whitelist).
"""

import os
import sys
import time
import json
import logging
import traceback
from typing import Any, Dict, List, Optional, Tuple
import requests

from config import config
from bencode import parse_torrent_bytes
from rtorrent_client import rtorrent, format_bytes, format_speed, escape_md, make_progress_bar

# Configuração de logging
LOG_FORMAT = "%(asctime)s [%(levelname)s] %(message)s"
logging.basicConfig(
    level=logging.INFO,
    format=LOG_FORMAT,
    handlers=[
        logging.StreamHandler(sys.stdout),
        logging.FileHandler(os.path.join(os.path.dirname(os.path.abspath(__file__)), "bot.log"), encoding="utf-8")
    ]
)
logger = logging.getLogger("TelegramMgr")


class TelegramBot:
    def __init__(self, token: str):
        self.token = token
        self.api_url = f"https://api.telegram.org/bot{token}"
        self.file_url = f"https://api.telegram.org/file/bot{token}"
        self.session = requests.Session()
        self.running = True
        self.last_filter: Dict[int, str] = {}
        self.webapp_url = f"{config.webapp_url}?auth={config.webapp_token}"

    def call(self, method: str, data: Optional[Dict[str, Any]] = None, timeout: int = 40) -> Dict[str, Any]:
        """Executa chamadas HTTP para a API do Telegram."""
        url = f"{self.api_url}/{method}"
        try:
            r = self.session.post(url, json=data, timeout=timeout)
            res = r.json()
            if not res.get("ok"):
                logger.warning(f"Telegram API {method} retorno ok=False: {res}")
            return res
        except Exception as e:
            logger.error(f"Erro na requisição para {method}: {e}")
            return {"ok": False, "error": str(e)}

    def send_message(self, chat_id: int, text: str, reply_markup: Optional[Dict[str, Any]] = None, parse_mode: str = "Markdown") -> Dict[str, Any]:
        data = {
            "chat_id": chat_id,
            "text": text,
            "parse_mode": parse_mode,
            "disable_web_page_preview": True
        }
        if reply_markup:
            data["reply_markup"] = reply_markup
        return self.call("sendMessage", data)

    def edit_message(self, chat_id: int, message_id: int, text: str, reply_markup: Optional[Dict[str, Any]] = None, parse_mode: str = "Markdown") -> Dict[str, Any]:
        data = {
            "chat_id": chat_id,
            "message_id": message_id,
            "text": text,
            "parse_mode": parse_mode,
            "disable_web_page_preview": True
        }
        if reply_markup is not None:
            data["reply_markup"] = reply_markup
        return self.call("editMessageText", data)

    def answer_callback(self, callback_id: str, text: Optional[str] = None, show_alert: bool = False) -> Dict[str, Any]:
        data = {
            "callback_query_id": callback_id,
            "show_alert": show_alert
        }
        if text:
            data["text"] = text
        return self.call("answerCallbackQuery", data)

    def get_file(self, file_id: str) -> Optional[bytes]:
        """Obtém o conteúdo binário de um arquivo a partir de seu file_id."""
        res = self.call("getFile", {"file_id": file_id})
        if not res.get("ok"):
            return None
        file_path = res["result"].get("file_path")
        if not file_path:
            return None

        url = f"{self.file_url}/{file_path}"
        try:
            r = self.session.get(url, timeout=60)
            if r.status_code == 200:
                return r.content
        except Exception as e:
            logger.error(f"Erro ao baixar arquivo do Telegram: {e}")
        return None

    # ==========================================
    # LAYOUTS DE TECLADOS E MENUS
    # ==========================================

    @staticmethod
    def get_main_keyboard() -> Dict[str, Any]:
        """Teclado inferior persistente para facilitar o uso no celular."""
        webapp_url = f"{config.webapp_url}?auth={config.webapp_token}"
        return {
            "keyboard": [
                [{"text": "📋 Todos"}, {"text": "📥 Baixando"}],
                [{"text": "✅ Finalizado"}, {"text": "⚡ Ativos"}],
                [{"text": "💤 Inativos"}, {"text": "⚠️ Erro"}],
                [{"text": "📊 Status"}, {"text": "🔍 Buscar"}],
                [{"text": "🌐 Abrir Painel WebApp", "web_app": {"url": webapp_url}}]
            ],
            "resize_keyboard": True
        }

    @staticmethod
    def build_torrents_page(torrents: List[Dict[str, Any]], filter_type: str, page: int) -> Tuple[str, Dict[str, Any]]:
        """Gera o texto e o teclado inline para uma página de torrents."""
        page_size = config.page_size
        total_items = len(torrents)
        total_pages = max(1, (total_items + page_size - 1) // page_size)
        page = max(0, min(page, total_pages - 1))

        filter_titles = {
            "all": "📋 Todos os Torrents",
            "downloading": "📥 Torrents Baixando",
            "completed": "✅ Torrents Finalizados",
            "active": "⚡ Torrents Ativos (com tráfego)",
            "inactive": "💤 Torrents Inativos",
            "error": "⚠️ Torrents com Erro"
        }
        title = filter_titles.get(filter_type, "Torrents")

        start_idx = page * page_size
        end_idx = min(start_idx + page_size, total_items)
        page_items = torrents[start_idx:end_idx]

        lines = [f"*{title}* ({total_items} total) — _Pág. {page + 1}/{total_pages}_\n"]

        if not page_items:
            lines.append("Nenhum torrent encontrado nesta categoria.")
        else:
            for i, t in enumerate(page_items, start=1):
                clean_name = escape_md(t["name"][:45] + ("..." if len(t["name"]) > 45 else ""))
                pct = f"{t['progress_percent']:.1f}%"

                if t["is_error"]:
                    err_msg = escape_md(t["message"][:45] + ("..." if len(t["message"]) > 45 else ""))
                    meta_str = f"⚠️ Erro: _{err_msg}_"
                elif t["has_traffic"]:
                    meta_str = f"⬇ {t['down_rate_str']} | ⬆ {t['up_rate_str']} ({pct})"
                elif not t["complete"]:
                    meta_str = f"⬇ {t['down_rate_str']} | {pct} de {t['size_str']}"
                else:
                    meta_str = f"Ratio: {t['ratio']:.2f} | {t['size_str']}"

                lines.append(f"*{i}.* `{t['status_icon']}` *{clean_name}*")
                lines.append(f"    `[{t['progress_bar']}]` {meta_str}\n")

        inline_keyboard = []

        # Linha 1: Botões de seleção numérica dos itens da página
        if page_items:
            num_row = []
            for i, t in enumerate(page_items, start=1):
                num_row.append({
                    "text": f" {i} ",
                    "callback_data": f"v:{t['hash']}"
                })
            inline_keyboard.append(num_row)

        # Linha 2: Botões de navegação e salto de páginas
        nav_row = []
        if total_pages > 1:
            if total_pages > 5:
                if page > 0:
                    prev_5 = max(0, page - 5)
                    nav_row.append({"text": "⏪ -5", "callback_data": f"p:{filter_type}:{prev_5}"})
                    nav_row.append({"text": "◀", "callback_data": f"p:{filter_type}:{page - 1}"})

                nav_row.append({"text": f"{page + 1}/{total_pages} 🔢", "callback_data": f"jump:{filter_type}"})

                if page < total_pages - 1:
                    next_5 = min(total_pages - 1, page + 5)
                    nav_row.append({"text": "▶", "callback_data": f"p:{filter_type}:{page + 1}"})
                    nav_row.append({"text": "+5 ⏩", "callback_data": f"p:{filter_type}:{next_5}"})
            else:
                if page > 0:
                    nav_row.append({"text": "◀ Anterior", "callback_data": f"p:{filter_type}:{page - 1}"})
                nav_row.append({"text": f"{page + 1}/{total_pages} 🔢", "callback_data": f"jump:{filter_type}"})
                if page < total_pages - 1:
                    nav_row.append({"text": "Próximo ▶", "callback_data": f"p:{filter_type}:{page + 1}"})
            inline_keyboard.append(nav_row)

        # Linhas 3 e 4: Filtros rápidos das 6 categorias com destaque no selecionado
        def btn_lbl(key, icon, label):
            return f"• {icon} {label} •" if filter_type == key else f"{icon} {label}"

        inline_keyboard.append([
            {"text": btn_lbl("all", "📋", "Todos"), "callback_data": "p:all:0"},
            {"text": btn_lbl("downloading", "📥", "Baixando"), "callback_data": "p:downloading:0"},
            {"text": btn_lbl("completed", "✅", "Finalizado"), "callback_data": "p:completed:0"},
        ])
        inline_keyboard.append([
            {"text": btn_lbl("active", "⚡", "Ativos"), "callback_data": "p:active:0"},
            {"text": btn_lbl("inactive", "💤", "Inativos"), "callback_data": "p:inactive:0"},
            {"text": btn_lbl("error", "⚠️", "Erro"), "callback_data": "p:error:0"},
        ])

        # Linha 5: Botões de ação
        webapp_url = f"{config.webapp_url}?auth={config.webapp_token}"
        inline_keyboard.append([
            {"text": "🔄 Atualizar", "callback_data": f"r:{filter_type}:{page}"},
            {"text": "🌐 Ver no WebApp", "web_app": {"url": webapp_url}}
        ])

        return "\n".join(lines), {"inline_keyboard": inline_keyboard}

    @staticmethod
    def build_torrent_detail(t: Dict[str, Any]) -> Tuple[str, Dict[str, Any]]:
        """Gera a mensagem de detalhes e botões de ação para um torrent."""
        name = escape_md(t["name"])
        base_path = escape_md(t["base_path"])
        message = escape_md(t["message"]) if t["message"] else "Nenhuma"

        toggle_btn_text = "⏸ Pausar" if t["is_active"] else "▶ Iniciar"
        back_filter = t["filter"]

        text = (
            f"🏷 *Torrent:* `{name}`\n\n"
            f"📊 *Status:* {t['status_icon']} {t['status_text']}\n"
            f"📈 *Progresso:* `[{t['progress_bar']}]` {t['progress_percent']:.2f}%\n"
            f"📦 *Tamanho:* {t['size_str']} (Baixado: {t['completed_str']})\n"
            f"⚡ *Velocidade:* ⬇ {t['down_rate_str']}  |  ⬆ {t['up_rate_str']}\n"
            f"🔄 *Ratio:* {t['ratio']:.2f} (Total Upload: {t['up_total_str']})\n"
            f"📁 *Destino:* `{base_path}`\n"
            f"🔑 *Hash:* `{t['hash']}`\n"
        )
        if t["message"]:
            text += f"💬 *Mensagem rTorrent:* _{message}_\n"

        inline_keyboard = [
            [
                {"text": toggle_btn_text, "callback_data": f"t:{t['hash']}"},
                {"text": "🗑 Remover", "callback_data": f"da:{t['hash']}"}
            ],
            [
                {"text": "🔄 Atualizar", "callback_data": f"v:{t['hash']}"},
                {"text": "🔙 Voltar para Lista", "callback_data": f"p:{back_filter}:0"}
            ]
        ]

        return text, {"inline_keyboard": inline_keyboard}

    @staticmethod
    def build_status_view(stats: Dict[str, Any]) -> Tuple[str, Dict[str, Any]]:
        """Gera o texto e os botões da tela de status com versões, porta, uptimes e quota."""
        port_num = stats["listen_port"]
        port_status = "Conectável / Aberta 🟢" if stats["port_open"] else "Fechada 🔴"
        port_line = f"`{port_num}` ({port_status})" if port_num else "Desconhecida"

        disk_label = "Quota Seedbox 2 TB" if stats["disk_is_quota"] else "Downloads"
        disk_bar = make_progress_bar(stats["disk_percent"])

        text = (
            f"📊 *Status Geral do rTorrent*\n\n"
            f"ℹ *Versão:* `rTorrent v{stats['client_version']}` (libtorrent v{stats['library_version']})\n"
            f"🔌 *Porta Ativa:* {port_line}\n"
            f"⏱ *Uptime:* rTorrent: `{stats['rtorrent_uptime']}` | Host: `{stats['system_uptime']}`\n\n"
            f"⚡ *Velocidades de Rede:*\n"
            f"• ⬇ Download: *{stats['down_rate_str']}*\n"
            f"• ⬆ Upload: *{stats['up_rate_str']}*\n\n"
            f"💾 *Armazenamento ({disk_label}):*\n"
            f"• `[{disk_bar}]` *{stats['disk_percent']:.1f}% em uso*\n"
            f"• Usado: *{stats['disk_used_str']}*\n"
            f"• Livre: *{stats['disk_free_str']}*\n"
            f"• Limite: *{stats['disk_total_str']}*\n\n"
            f"📂 *Torrents ({stats['total_torrents']} total):*\n"
            f"• 📥 Baixando: *{stats['count_downloading']}*\n"
            f"• ✅ Finalizado: *{stats['count_completed']}*\n"
            f"• ⚡ Ativos: *{stats['count_active']}*\n"
            f"• 💤 Inativos: *{stats['count_inactive']}*\n"
            f"• ⚠️ Com Erro: *{stats['count_error']}*\n"
        )
        webapp_url = f"{config.webapp_url}?auth={config.webapp_token}"
        markup = {
            "inline_keyboard": [
                [
                    {"text": "🚀 Abrir Mini App rTorrent", "web_app": {"url": webapp_url}}
                ],
                [
                    {"text": f"📥 Baixando ({stats['count_downloading']})", "callback_data": "p:downloading:0"},
                    {"text": f"⚡ Ativos ({stats['count_active']})", "callback_data": "p:active:0"}
                ],
                [
                    {"text": f"⚠️ Erro ({stats['count_error']})", "callback_data": "p:error:0"},
                    {"text": f"✅ Finalizado ({stats['count_completed']})", "callback_data": "p:completed:0"}
                ],
                [
                    {"text": "🔄 Atualizar Status", "callback_data": "r:status"}
                ]
            ]
        }
        return text, markup

    # ==========================================
    # PROCESSAMENTO DE MENSAGENS E ATUALIZAÇÕES
    # ==========================================

    def handle_status_command(self, chat_id: int):
        """Responde com o status geral do rTorrent e do sistema."""
        stats = rtorrent.get_global_stats()
        text, markup = self.build_status_view(stats)
        self.send_message(chat_id, text, reply_markup=markup)

    def handle_torrents_command(self, chat_id: int, filter_type: str = "all", page: int = 0):
        """Envia lista paginada de torrents e salva o filtro ativo do usuário."""
        self.last_filter[chat_id] = filter_type
        torrents = rtorrent.get_torrents(filter_status=filter_type)
        text, markup = self.build_torrents_page(torrents, filter_type, page)
        self.send_message(chat_id, text, reply_markup=markup)

    def handle_search_command(self, chat_id: int, query: str):
        """Pesquisa torrents por palavra-chave."""
        if not query.strip():
            self.send_message(chat_id, "💡 *Como buscar:*\nEnvie `/buscar <termo>`\nExemplo: `/buscar matrix`")
            return

        matches = rtorrent.search_torrents(query)
        if not matches:
            self.send_message(chat_id, f"🔍 Nenhum torrent encontrado contendo: *{escape_md(query)}*")
            return

        text, markup = self.build_torrents_page(matches, "all", 0)
        text = f"🔍 *Resultado da busca por: \"{escape_md(query)}\"*\n\n" + text
        self.send_message(chat_id, text, reply_markup=markup)

    def handle_torrent_document(self, chat_id: int, doc: Dict[str, Any]):
        """Recebe arquivo .torrent e adiciona ao rTorrent."""
        file_name = doc.get("file_name", "arquivo.torrent")
        file_id = doc.get("file_id")

        if not (file_name.lower().endswith(".torrent") or doc.get("mime_type") == "application/x-bittorrent"):
            self.send_message(chat_id, "⚠️ O arquivo enviado não parece ser um arquivo `.torrent` válido.")
            return

        self.send_message(chat_id, f"📥 Recebendo `{escape_md(file_name)}`... Processando...")

        torrent_bytes = self.get_file(file_id)
        if not torrent_bytes:
            self.send_message(chat_id, "❌ Erro ao baixar arquivo .torrent do Telegram.")
            return

        # Parsing dos metadados
        try:
            meta = parse_torrent_bytes(torrent_bytes)
        except Exception as e:
            logger.warning(f"Erro ao decodificar metadados do torrent: {e}")
            meta = {
                "name": file_name,
                "size_bytes": 0,
                "info_hash": "",
                "file_count": 1
            }

        ok, msg = rtorrent.add_torrent_bytes(torrent_bytes)
        if ok:
            name_escaped = escape_md(meta["name"])
            size_formatted = format_bytes(meta["size_bytes"]) if meta["size_bytes"] > 0 else "Calculando..."
            text = (
                f"✅ *Torrent adicionado com sucesso!*\n\n"
                f"🏷 *Nome:* `{name_escaped}`\n"
                f"📦 *Tamanho:* {size_formatted} ({meta['file_count']} arquivo(s))\n"
            )
            if meta["info_hash"]:
                text += f"🔑 *Hash:* `{meta['info_hash']}`\n"
            text += f"🚀 *Status:* Iniciado no rTorrent"

            markup = None
            if meta["info_hash"]:
                markup = {
                    "inline_keyboard": [
                        [{"text": "ℹ Ver Detalhes", "callback_data": f"v:{meta['info_hash']}"}],
                        [{"text": "📥 Ver Baixando", "callback_data": "p:downloading:0"}]
                    ]
                }
            self.send_message(chat_id, text, reply_markup=markup)
        else:
            self.send_message(chat_id, f"❌ *Falha ao adicionar torrent:*\n`{escape_md(msg)}`")

    def handle_magnet_link(self, chat_id: int, magnet_uri: str):
        """Adiciona um link magnet ao rTorrent."""
        ok, msg = rtorrent.add_magnet(magnet_uri)
        if ok:
            text = (
                f"✅ *Magnet Link adicionado com sucesso!*\n\n"
                f"🧲 *Status:* O rTorrent iniciou a busca pelos metadados e iniciará o download em seguida.\n"
            )
            markup = {
                "inline_keyboard": [
                    [{"text": "📥 Ver Torrents Baixando", "callback_data": "p:downloading:0"}]
                ]
            }
            self.send_message(chat_id, text, reply_markup=markup)
        else:
            self.send_message(chat_id, f"❌ *Falha ao adicionar magnet link:*\n`{escape_md(msg)}`")

    def handle_callback_query(self, query: Dict[str, Any]):
        """Trata cliques em botões interativos Inline Keyboard."""
        query_id = query["id"]
        from_id = query["from"]["id"]
        data = query.get("data", "")
        message = query.get("message")
        if not message:
            self.answer_callback(query_id)
            return

        chat_id = message["chat"]["id"]
        message_id = message["message_id"]

        if not config.is_user_allowed(from_id):
            self.answer_callback(query_id, "⛔ Acesso não autorizado.", show_alert=True)
            return

        if data == "noop":
            self.answer_callback(query_id)
            return

        # Atualizar tela de status
        if data == "r:status":
            self.answer_callback(query_id, "Atualizando status...")
            stats = rtorrent.get_global_stats()
            text, markup = self.build_status_view(stats)
            self.edit_message(chat_id, message_id, text, reply_markup=markup)
            return

        # Salto de página interativo
        if data.startswith("jump:"):
            target_filter = data.split(":", 1)[1]
            self.answer_callback(
                query_id,
                "💡 Para pular de página:\nDigite /p <número> (ex: /p 20) ou envie apenas o número aqui!",
                show_alert=True
            )
            return

        # Paginação ou atualização de lista: "p:<filter>:<page>" ou "r:<filter>:<page>"
        if data.startswith("p:") or data.startswith("r:"):
            _, filter_type, page_str = data.split(":")
            page = int(page_str)
            self.last_filter[chat_id] = filter_type
            self.answer_callback(query_id, "Carregando...")
            torrents = rtorrent.get_torrents(filter_status=filter_type)
            text, markup = self.build_torrents_page(torrents, filter_type, page)
            self.edit_message(chat_id, message_id, text, reply_markup=markup)
            return

        # Ver detalhes de um torrent: "v:<hash>"
        if data.startswith("v:"):
            target_hash = data.split(":", 1)[1]
            t = rtorrent.get_torrent(target_hash)
            if not t:
                self.answer_callback(query_id, "Torrent não encontrado.", show_alert=True)
                return
            self.answer_callback(query_id)
            text, markup = self.build_torrent_detail(t)
            self.edit_message(chat_id, message_id, text, reply_markup=markup)
            return

        # Alternar Pausar / Retomar: "t:<hash>"
        if data.startswith("t:"):
            target_hash = data.split(":", 1)[1]
            t = rtorrent.get_torrent(target_hash)
            if not t:
                self.answer_callback(query_id, "Torrent não encontrado.", show_alert=True)
                return

            if t["is_active"]:
                ok, msg = rtorrent.pause_torrent(target_hash)
                alert_text = "⏸ Torrent pausado!"
            else:
                ok, msg = rtorrent.resume_torrent(target_hash)
                alert_text = "▶ Torrent iniciado!"

            self.answer_callback(query_id, alert_text)
            # Rebusca para exibir estado atualizado
            time.sleep(0.3)
            updated_t = rtorrent.get_torrent(target_hash)
            if updated_t:
                text, markup = self.build_torrent_detail(updated_t)
                self.edit_message(chat_id, message_id, text, reply_markup=markup)
            return

        # Pedir confirmação de exclusão: "da:<hash>"
        if data.startswith("da:"):
            target_hash = data.split(":", 1)[1]
            t = rtorrent.get_torrent(target_hash)
            if not t:
                self.answer_callback(query_id, "Torrent não encontrado.", show_alert=True)
                return

            self.answer_callback(query_id)
            name = escape_md(t["name"])
            text = (
                f"⚠️ *Confirmação de Exclusão*\n\n"
                f"Você tem certeza que deseja remover o torrent:\n"
                f"`{name}`?\n\n"
                f"Escolha o método de remoção:"
            )
            markup = {
                "inline_keyboard": [
                    [{"text": "🗑 Apenas do rTorrent (Manter Arquivos)", "callback_data": f"dc:{target_hash}:0"}],
                    [{"text": "💥 Remover Torrent + APAGAR Arquivos", "callback_data": f"dc:{target_hash}:1"}],
                    [{"text": "❌ Cancelar", "callback_data": f"v:{target_hash}"}]
                ]
            }
            self.edit_message(chat_id, message_id, text, reply_markup=markup)
            return

        # Executar confirmação de exclusão: "dc:<hash>:<with_data>"
        if data.startswith("dc:"):
            _, target_hash, with_data_str = data.split(":")
            with_data = (with_data_str == "1")

            self.answer_callback(query_id, "Removendo torrent...")
            ok, msg = rtorrent.remove_torrent(target_hash, delete_data=with_data)

            if ok:
                result_icon = "💥" if with_data else "🗑"
                text = f"{result_icon} *{escape_md(msg)}*"
            else:
                text = f"❌ *Erro:* {escape_md(msg)}"

            markup = {
                "inline_keyboard": [
                    [{"text": "📥 Torrents Baixando", "callback_data": "p:downloading:0"}],
                    [{"text": "📋 Todos os Torrents", "callback_data": "p:all:0"}]
                ]
            }
            self.edit_message(chat_id, message_id, text, reply_markup=markup)
            return

    def handle_message(self, msg: Dict[str, Any]):
        """Trata mensagens de texto, documentos (.torrent) e comandos."""
        from_user = msg.get("from", {})
        user_id = from_user.get("id")
        chat_id = msg.get("chat", {}).get("id")

        if not chat_id or not user_id:
            return

        # Verificação de segurança (Whitelist)
        if not config.is_user_allowed(user_id):
            logger.warning(f"Acesso negado para o Telegram ID: {user_id} (@{from_user.get('username')})")
            self.send_message(
                chat_id,
                f"⛔ *Acesso Não Autorizado*\nSeu Telegram ID é `{user_id}`.\nAdicione este ID ao arquivo de configuração para liberar o acesso."
            )
            return

        # 1. Arquivo anexado (.torrent)
        if "document" in msg:
            self.handle_torrent_document(chat_id, msg["document"])
            return

        text = msg.get("text", "").strip()
        if not text:
            return

        # 2. Magnet link detectado diretamente no texto
        if text.lower().startswith("magnet:?"):
            self.handle_magnet_link(chat_id, text)
            return

        # 3. Comandos de Texto e Teclado
        cmd = text.lower()

        # Salto direto de página: /p 20, /pagina 20, p20 ou apenas número digitado (ex: "20")
        if cmd.startswith("/p ") or cmd.startswith("/pagina ") or cmd.startswith("/page "):
            parts = text.split()
            if len(parts) >= 2 and parts[1].isdigit():
                jump_page = max(0, int(parts[1]) - 1)
                jump_filter = parts[2].lower() if len(parts) > 2 else self.last_filter.get(chat_id, "all")
                self.handle_torrents_command(chat_id, filter_type=jump_filter, page=jump_page)
                return

        if text.isdigit() or (cmd.startswith("p") and cmd[1:].isdigit()):
            num_str = text if text.isdigit() else cmd[1:]
            jump_page = max(0, int(num_str) - 1)
            jump_filter = self.last_filter.get(chat_id, "all")
            self.handle_torrents_command(chat_id, filter_type=jump_filter, page=jump_page)
            return

        if cmd in ("/start", "/help", "ℹ ajuda"):
            welcome = (
                f"👋 *Olá! Bem-vindo ao rTorrent Telegram Manager.*\n\n"
                f"Gerencie seus downloads de forma prática diretamente pelo Telegram:\n\n"
                f"🌐 *Novo: Painel WebApp Integrado!*\n"
                f"• Abra a interface completa clicando no botão *🌐 Painel* ao lado da caixa de mensagem ou use `/webapp`.\n\n"
                f"📥 *Adicionar Torrent:*\n"
                f"• Basta enviar um arquivo `.torrent` aqui no chat!\n"
                f"• Ou cole um link `magnet:?xt=...`\n\n"
                f"📋 *Filtros de Torrents:*\n"
                f"• `/todos` - Todos os torrents\n"
                f"• `/baixando` - Torrents incompletos baixando\n"
                f"• `/finalizado` - Torrents 100% concluídos\n"
                f"• `/ativos` - Torrents com tráfego ativo (⬆ / ⬇)\n"
                f"• `/inativos` - Torrents sem tráfego / pausados\n"
                f"• `/erro` - Torrents com erros de tracker/hash\n\n"
                f"🔢 *Pular Páginas Direto:*\n"
                f"• Envie `/p <número>` (ex: `/p 20`)\n"
                f"• Ou simplesmente digite o número da página (ex: `20`)!\n\n"
                f"📊 *Outros:*\n"
                f"• `/status` - Porta ativa, quota 2 TB e velocidade\n"
                f"• `/buscar <termo>` - Pesquisa de torrents por nome\n\n"
                f"Use os botões abaixo para navegação rápida!"
            )
            self.send_message(chat_id, welcome, reply_markup=self.get_main_keyboard())
            return

        if cmd in ("/webapp", "/app", "/painel", "🌐 abrir painel webapp", "painel"):
            webapp_kb = {
                "inline_keyboard": [
                    [{"text": "🚀 Abrir Painel WebApp", "web_app": {"url": self.webapp_url}}]
                ]
            }
            self.send_message(
                chat_id,
                "🌐 *Painel WebApp do rTorrent*\n\n"
                "Toque no botão abaixo ou no botão fixo *🌐 Painel* no canto inferior para abrir o gerenciador visual em tela cheia com busca instantânea, progresso em tempo real e controle completo!",
                reply_markup=webapp_kb
            )
            return

        if cmd in ("/status", "/stats", "📊 status"):
            self.handle_status_command(chat_id)
            return

        if cmd in ("/todos", "/all", "/torrents", "/list", "📋 todos", "📋 todos torrents"):
            self.handle_torrents_command(chat_id, filter_type="all", page=0)
            return

        if cmd in ("/downloading", "/baixando", "📥 baixando"):
            self.handle_torrents_command(chat_id, filter_type="downloading", page=0)
            return

        if cmd in ("/completed", "/finished", "/finalizado", "/finalizados", "✅ finalizado"):
            self.handle_torrents_command(chat_id, filter_type="completed", page=0)
            return

        if cmd in ("/active", "/ativos", "/ativo", "⚡ ativos"):
            self.handle_torrents_command(chat_id, filter_type="active", page=0)
            return

        if cmd in ("/inactive", "/inativos", "/inativo", "💤 inativos"):
            self.handle_torrents_command(chat_id, filter_type="inactive", page=0)
            return

        if cmd in ("/error", "/erro", "/erros", "⚠️ erro"):
            self.handle_torrents_command(chat_id, filter_type="error", page=0)
            return

        if cmd == "🔍 buscar":
            self.send_message(chat_id, "🔍 *Pesquisa de Torrents:*\nDigite `/buscar <nome do torrent>`\nExemplo: `/buscar homem aranha`")
            return

        if cmd.startswith("/buscar ") or cmd.startswith("/search "):
            query = text.split(" ", 1)[1]
            self.handle_search_command(chat_id, query)
            return

        # Se for texto não reconhecido, tenta ver se tem um magnet link no meio
        if "magnet:?xt=" in text:
            idx = text.find("magnet:?xt=")
            magnet = text[idx:].split()[0]
            self.handle_magnet_link(chat_id, magnet)
            return

        # Resposta padrão caso mensagem desconhecida
        self.send_message(
            chat_id,
            "❓ Comando não reconhecido. Envie um arquivo `.torrent`, um link `magnet:` ou use `/help`.",
            reply_markup=self.get_main_keyboard()
        )

    # ==========================================
    # LOOP PRINCIPAL DE EXECUÇÃO (LONG POLLING)
    # ==========================================

    def run(self):
        """Inicia o loop contínuo de polling do Telegram."""
        logger.info("Iniciando Telegram rTorrent Manager...")

        # Testa conexão com rTorrent
        rt_ok, rt_info = rtorrent.test_connection()
        if not rt_ok:
            logger.error(f"Não foi possível conectar ao rTorrent: {rt_info}")
        else:
            logger.info(f"Conexão com rTorrent estabelecida: {rt_info}")

        # Testa token do Telegram (com retry para casos de @reboot antes da rede subir)
        me = {"ok": False}
        for attempt in range(1, 13):
            me = self.call("getMe")
            if me.get("ok"):
                break
            if me.get("error_code") == 401:
                break
            logger.warning(f"Falha ao conectar no Telegram (tentativa {attempt}/12): {me}. Aguardando 10s...")
            time.sleep(10)

        if not me.get("ok"):
            logger.error(f"Falha ao autenticar bot no Telegram: {me}")
            sys.exit(1)

        bot_username = me["result"].get("username")
        logger.info(f"Bot autenticado com sucesso: @{bot_username}")

        # Configura botão de menu nativo (Menu Button) com WebApp
        try:
            self.call("setChatMenuButton", {
                "menu_button": {
                    "type": "web_app",
                    "text": "🌐 Painel",
                    "web_app": {"url": self.webapp_url}
                }
            })
            logger.info("Botão de menu nativo WebApp configurado.")
        except Exception as e:
            logger.warning(f"Não foi possível configurar setChatMenuButton: {e}")

        # Notifica o usuário inicial caso configurado
        if config.allowed_user_ids:
            primary_admin = config.allowed_user_ids[0]
            try:
                self.send_message(
                    primary_admin,
                    f"🟢 *rTorrent Telegram Bot Iniciado!*\nConectado a `{rt_info}`.\nPronto para gerenciar seus torrents.",
                    reply_markup=self.get_main_keyboard()
                )
            except Exception as e:
                logger.warning(f"Não foi possível enviar mensagem de inicialização ao admin: {e}")

        offset = 0
        error_count = 0

        while self.running:
            try:
                updates = self.call("getUpdates", {"offset": offset, "timeout": 30}, timeout=45)
                if not updates.get("ok"):
                    error_count += 1
                    sleep_time = min(30, 2 ** error_count)
                    logger.warning(f"Erro em getUpdates: {updates}. Aguardando {sleep_time}s...")
                    time.sleep(sleep_time)
                    continue

                error_count = 0
                for item in updates.get("result", []):
                    offset = item["update_id"] + 1

                    if "callback_query" in item:
                        self.handle_callback_query(item["callback_query"])
                    elif "message" in item:
                        self.handle_message(item["message"])

            except KeyboardInterrupt:
                logger.info("Encerrando bot por solicitação do usuário...")
                self.running = False
                break
            except Exception as e:
                logger.error(f"Exceção não tratada no loop: {e}\n{traceback.format_exc()}")
                time.sleep(5)


if __name__ == "__main__":
    if not config.bot_token:
        logger.error("Token do bot não configurado no config.json!")
        sys.exit(1)

    bot = TelegramBot(config.bot_token)
    bot.run()
