"""
Cliente rTorrent com comunicação via SCGI / XML-RPC nativo em Python.
Suporta listagem, filtragem, monitoramento de banda, adição por .torrent/magnet e remoção com/sem dados.
"""
import os
import shutil
import socket
import subprocess
import re
import xmlrpc.client
from typing import Any, Dict, List, Optional, Tuple
from config import config


class SCGITransport(xmlrpc.client.Transport):
    """Transporte XML-RPC compatível com o protocolo SCGI do rTorrent."""
    def __init__(self, host: str = "127.0.0.1", port: int = 5000, timeout: int = 15):
        super().__init__()
        self.host = host
        self.port = port
        self.timeout = timeout

    def single_request(self, host, handler, request_body, verbose=0):
        headers = [
            ("CONTENT_LENGTH", str(len(request_body))),
            ("SCGI", "1"),
        ]
        header_str = "".join(f"{k}\x00{v}\x00" for k, v in headers)
        netstring = f"{len(header_str)}:{header_str},".encode("utf-8")

        s = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
        s.settimeout(self.timeout)
        try:
            s.connect((self.host, self.port))
            s.sendall(netstring + request_body)

            response = b""
            while True:
                chunk = s.recv(8192)
                if not chunk:
                    break
                response += chunk
        finally:
            s.close()

        # Isola o corpo XML separando dos cabeçalhos SCGI
        header_end = response.find(b"\r\n\r\n")
        if header_end != -1:
            xml_data = response[header_end + 4:]
        else:
            xml_data = response

        parser, unmarshaller = self.getparser()
        parser.feed(xml_data)
        parser.close()
        return unmarshaller.close()


def format_bytes(size: int, binary: bool = True) -> str:
    """Converte bytes para formato legível (KiB, MiB, GiB, TiB ou KB, MB, GB, TB)."""
    if size < 0:
        return "0 B"
    units = ["B", "KiB", "MiB", "GiB", "TiB", "PiB"] if binary else ["B", "KB", "MB", "GB", "TB", "PB"]
    step = 1024.0 if binary else 1000.0
    idx = 0
    val = float(size)
    while val >= step and idx < len(units) - 1:
        val /= step
        idx += 1
    return f"{val:.2f} {units[idx]}"


def format_speed(bps: int) -> str:
    """Converte bytes por segundo para velocidade legível."""
    return f"{format_bytes(bps)}/s"


def escape_md(text: str) -> str:
    """Escapa caracteres especiais para o modo Markdown simples do Telegram."""
    if not text:
        return ""
    return str(text).replace("_", "\\_").replace("*", "\\*").replace("`", "\\`").replace("[", "\\[")


def make_progress_bar(percent: float, length: int = 10) -> str:
    """Gera uma barra visual de progresso em texto."""
    percent = max(0.0, min(100.0, percent))
    filled = int(round((percent / 100.0) * length))
    empty = length - filled
    return "█" * filled + "░" * empty


def get_disk_quota_usage() -> Optional[Dict[str, Any]]:
    """Consulta quota de disco do usuário através do comando 'quota'."""
    try:
        out = subprocess.check_output(["quota"], stderr=subprocess.DEVNULL, text=True)
        for line in out.strip().splitlines():
            parts = re.split(r"\s+", line.strip())
            if len(parts) >= 4 and parts[0].startswith("/dev/"):
                used_kb = float(parts[1])
                quota_kb = float(parts[2])
                used_b = int(used_kb * 1024)
                total_b = int(quota_kb * 1024)
                free_b = max(0, total_b - used_b)
                pct = (used_b / total_b * 100.0) if total_b > 0 else 0.0
                return {
                    "total": total_b,
                    "used": used_b,
                    "free": free_b,
                    "percent": pct,
                    "is_quota": True
                }
    except Exception:
        pass
    return None


def get_rtorrent_uptime() -> str:
    """Calcula o tempo de atividade (uptime) do processo rTorrent."""
    try:
        raw = subprocess.check_output(["ps", "-C", "rtorrent", "-o", "etime="], stderr=subprocess.DEVNULL, text=True).strip().splitlines()[0].strip()
        parts = raw.split("-")
        days = 0
        if len(parts) == 2:
            days = int(parts[0])
            time_part = parts[1]
        else:
            time_part = parts[0]
        t_split = [int(p) for p in time_part.split(":")]
        if len(t_split) == 3:
            h, m, _ = t_split
        elif len(t_split) == 2:
            h = 0
            m, _ = t_split
        else:
            return raw

        res = []
        if days > 0:
            res.append(f"{days}d")
        if h > 0 or days > 0:
            res.append(f"{h}h")
        res.append(f"{m}m")
        return " ".join(res)
    except Exception:
        return "N/A"


def get_system_uptime() -> str:
    """Obtém o tempo de atividade geral do servidor a partir de /proc/uptime."""
    try:
        with open("/proc/uptime", "r") as f:
            total_seconds = float(f.readline().split()[0])
        days = int(total_seconds // 86400)
        hours = int((total_seconds % 86400) // 3600)
        minutes = int((total_seconds % 3600) // 60)
        res = []
        if days > 0:
            res.append(f"{days}d")
        if hours > 0 or days > 0:
            res.append(f"{hours}h")
        res.append(f"{minutes}m")
        return " ".join(res)
    except Exception:
        return "N/A"


class RTorrentClient:
    def __init__(self, host: str = None, port: int = None):
        self.host = host or config.scgi_host
        self.port = port or config.scgi_port
        self._proxy = None

    @property
    def proxy(self) -> xmlrpc.client.ServerProxy:
        if self._proxy is None:
            transport = SCGITransport(host=self.host, port=self.port)
            self._proxy = xmlrpc.client.ServerProxy(f"http://{self.host}:{self.port}", transport=transport)
        return self._proxy

    def test_connection(self) -> Tuple[bool, str]:
        """Testa se a porta SCGI do rTorrent está respondendo."""
        try:
            version = self.proxy.system.client_version()
            return True, f"rTorrent v{version}"
        except Exception as e:
            return False, str(e)

    def get_global_stats(self) -> Dict[str, Any]:
        """Obtém estatísticas gerais: velocidades, contagens, quota/espaço em disco, portas, versões e uptime."""
        # Velocidades globais
        try:
            down_rate = int(self.proxy.throttle.global_down.rate())
            up_rate = int(self.proxy.throttle.global_up.rate())
        except Exception:
            down_rate = 0
            up_rate = 0

        # Versões do rTorrent e libtorrent
        try:
            client_version = str(self.proxy.system.client_version())
        except Exception:
            client_version = "0.9.8"

        try:
            library_version = str(self.proxy.system.library_version())
        except Exception:
            library_version = "0.13.8"

        # Porta de escuta e status de conectabilidade
        try:
            listen_port = int(self.proxy.network.listen.port())
            port_open = bool(int(self.proxy.network.port_open()))
        except Exception:
            listen_port = 0
            port_open = False

        # Uptimes
        rt_uptime = get_rtorrent_uptime()
        sys_uptime = get_system_uptime()

        # Espaço em disco / Quota
        quota_info = get_disk_quota_usage()
        if quota_info:
            total = quota_info["total"]
            used = quota_info["used"]
            free = quota_info["free"]
            disk_percent = quota_info["percent"]
            disk_is_quota = True
            disk_total_str = f"{format_bytes(total)} (2.00 TB Quota)"
        else:
            try:
                total, used, free = shutil.disk_usage(config.download_dir)
                disk_percent = (used / total) * 100 if total > 0 else 0
            except Exception:
                total, used, free, disk_percent = 0, 0, 0, 0
            disk_is_quota = False
            disk_total_str = format_bytes(total)

        torrents = self.get_torrents(filter_status="all")
        count_downloading = sum(1 for t in torrents if not t["complete"])
        count_completed = sum(1 for t in torrents if t["complete"])
        count_active = sum(1 for t in torrents if t["has_traffic"])
        count_inactive = sum(1 for t in torrents if not t["has_traffic"])
        count_error = sum(1 for t in torrents if t["is_error"])

        return {
            "client_version": client_version,
            "library_version": library_version,
            "listen_port": listen_port,
            "port_open": port_open,
            "rtorrent_uptime": rt_uptime,
            "system_uptime": sys_uptime,
            "down_rate": down_rate,
            "up_rate": up_rate,
            "down_rate_str": format_speed(down_rate),
            "up_rate_str": format_speed(up_rate),
            "disk_total": total,
            "disk_used": used,
            "disk_free": free,
            "disk_total_str": disk_total_str,
            "disk_used_str": format_bytes(used),
            "disk_free_str": format_bytes(free),
            "disk_percent": disk_percent,
            "disk_is_quota": disk_is_quota,
            "total_torrents": len(torrents),
            "count_downloading": count_downloading,
            "count_completed": count_completed,
            "count_active": count_active,
            "count_inactive": count_inactive,
            "count_error": count_error,
        }

    def get_torrents(self, filter_status: str = "all") -> List[Dict[str, Any]]:
        """
        Retorna a lista de torrents com campos normalizados.
        filter_status: 'all', 'downloading', 'completed', 'active', 'inactive', 'error'.
        """
        fields = [
            "d.hash=",
            "d.name=",
            "d.size_bytes=",
            "d.completed_bytes=",
            "d.is_active=",
            "d.complete=",
            "d.down.rate=",
            "d.up.rate=",
            "d.up.total=",
            "d.base_path=",
            "d.message="
        ]
        try:
            raw_list = self.proxy.d.multicall2("", "main", *fields)
        except Exception as e:
            print(f"[RTorrentClient] Erro ao buscar torrents: {e}")
            return []

        results = []
        for item in raw_list:
            thash, name, size, completed, is_active, complete, down_rate, up_rate, up_total, base_path, message = item
            size = int(size)
            completed = int(completed)
            is_active = bool(int(is_active))
            complete = bool(int(complete))
            down_rate = int(down_rate)
            up_rate = int(up_rate)
            up_total = int(up_total)

            pct = (completed / size * 100.0) if size > 0 else (100.0 if complete else 0.0)
            ratio = (up_total / completed) if completed > 0 else 0.0

            # Detecção de estados conforme padrão ruTorrent
            is_error = bool(message and message.strip() and message.strip() != "Tracker: [Tried all trackers.]")
            has_traffic = (down_rate > 0 or up_rate > 0)

            # Rótulo de status e ícone para exibição
            if is_error:
                status_icon = "⚠️"
                status_text = "Erro"
                primary_filter = "error"
            elif has_traffic:
                status_icon = "⚡"
                status_text = "Ativo"
                primary_filter = "active"
            elif not is_active:
                status_icon = "⏸"
                status_text = "Pausado"
                primary_filter = "inactive"
            elif not complete:
                status_icon = "📥"
                status_text = "Baixando"
                primary_filter = "downloading"
            else:
                status_icon = "✅"
                status_text = "Finalizado"
                primary_filter = "completed"

            t_data = {
                "hash": thash,
                "name": name or "Sem Nome",
                "size": size,
                "size_str": format_bytes(size),
                "completed": completed,
                "completed_str": format_bytes(completed),
                "is_active": is_active,
                "complete": complete,
                "is_error": is_error,
                "has_traffic": has_traffic,
                "down_rate": down_rate,
                "down_rate_str": format_speed(down_rate),
                "up_rate": up_rate,
                "up_rate_str": format_speed(up_rate),
                "up_total": up_total,
                "up_total_str": format_bytes(up_total),
                "ratio": ratio,
                "progress_percent": pct,
                "progress_bar": make_progress_bar(pct),
                "base_path": base_path or "",
                "message": message or "",
                "filter": primary_filter,
                "status_icon": status_icon,
                "status_text": status_text,
            }

            # Filtros suportados:
            f = filter_status.lower()
            match = False
            if f in ("all", "todos"):
                match = True
            elif f in ("downloading", "baixando", "dls") and not complete:
                match = True
            elif f in ("completed", "finalizado", "finalizados", "com", "finished") and complete:
                match = True
            elif f in ("active", "ativos", "ativo", "act") and has_traffic:
                match = True
            elif f in ("inactive", "inativos", "inativo", "iac") and not has_traffic:
                match = True
            elif f in ("error", "erro", "erros", "err") and is_error:
                match = True

            if match:
                results.append(t_data)

        # Ordenação inteligente dependendo do filtro
        f = filter_status.lower()
        if f in ("error", "erro", "erros"):
            results.sort(key=lambda t: t["name"].lower())
        elif f in ("active", "ativos", "ativo"):
            results.sort(key=lambda t: (-t["down_rate"] - t["up_rate"], t["name"].lower()))
        elif f in ("downloading", "baixando"):
            results.sort(key=lambda t: (-t["down_rate"], -t["progress_percent"], t["name"].lower()))
        else:
            results.sort(key=lambda t: (-int(t["has_traffic"]), -t["down_rate"], -t["up_rate"], t["name"].lower()))

        return results

    def get_torrent(self, hash_str: str) -> Optional[Dict[str, Any]]:
        """Busca informações detalhadas de um torrent específico pelo hash."""
        torrents = self.get_torrents(filter_status="all")
        hash_upper = hash_str.upper()
        for t in torrents:
            if t["hash"].upper() == hash_upper:
                return t
        return None

    def search_torrents(self, query: str) -> List[Dict[str, Any]]:
        """Pesquisa torrents pelo nome ou hash."""
        q = query.strip().lower()
        torrents = self.get_torrents(filter_status="all")
        matches = [t for t in torrents if q in t["name"].lower() or q in t["hash"].lower()]
        return matches

    def add_torrent_bytes(self, torrent_data: bytes) -> Tuple[bool, str]:
        """Adiciona um arquivo .torrent diretamente à fila e inicia."""
        try:
            self.proxy.load.raw_start("", xmlrpc.client.Binary(torrent_data))
            return True, "Torrent carregado com sucesso no rTorrent!"
        except Exception as e:
            return False, f"Falha ao carregar torrent: {e}"

    def add_magnet(self, magnet_uri: str) -> Tuple[bool, str]:
        """Adiciona um link magnet ao rTorrent."""
        try:
            self.proxy.load.start("", magnet_uri.strip())
            return True, "Magnet link adicionado com sucesso no rTorrent!"
        except Exception as e:
            return False, f"Falha ao carregar magnet link: {e}"

    def pause_torrent(self, hash_str: str) -> Tuple[bool, str]:
        """Pausa um torrent."""
        try:
            self.proxy.d.stop(hash_str)
            self.proxy.d.close(hash_str)
            return True, "Torrent pausado."
        except Exception as e:
            return False, f"Erro ao pausar: {e}"

    def resume_torrent(self, hash_str: str) -> Tuple[bool, str]:
        """Inicia/retoma um torrent."""
        try:
            self.proxy.d.start(hash_str)
            self.proxy.d.resume(hash_str)
            return True, "Torrent iniciado."
        except Exception as e:
            return False, f"Erro ao retomar: {e}"

    def remove_torrent(self, hash_str: str, delete_data: bool = False) -> Tuple[bool, str]:
        """
        Remove um torrent do rTorrent.
        Se delete_data=True, apaga também os arquivos físicos do disco com checagem rigorosa de segurança.
        """
        try:
            target = self.get_torrent(hash_str)
            base_path = target["base_path"] if target else ""
            directory = ""
            is_multi = False
            file_list = []

            if delete_data:
                try:
                    directory = self.proxy.d.directory(hash_str)
                    is_multi = bool(int(self.proxy.d.is_multi_file(hash_str)))
                    raw_files = self.proxy.f.multicall(hash_str, "", "f.path=")
                    file_list = [f[0] for f in raw_files]
                except Exception as e:
                    print(f"[RTorrentClient] Erro ao listar arquivos do torrent antes de apagar: {e}")

            # Remove da sessão do rTorrent
            self.proxy.d.erase(hash_str)

            deleted_files_msg = ""
            if delete_data:
                home_dir = os.path.abspath(os.path.expanduser("~"))
                dangerous_paths = {
                    "/",
                    os.path.dirname(home_dir),
                    home_dir,
                    os.path.abspath(config.download_dir),
                }
                clean_base = os.path.abspath(base_path) if base_path else ""
                clean_dir = os.path.abspath(directory) if directory else ""

                deleted_any = False

                # 1. Se tiver lista de arquivos individuais (multi-file ou single-file)
                if file_list:
                    root_dir = clean_base if (is_multi and os.path.isdir(clean_base) and clean_base not in dangerous_paths) else clean_dir
                    for rel_file in file_list:
                        full_path = os.path.join(root_dir, rel_file)
                        if os.path.exists(full_path) and os.path.isfile(full_path):
                            try:
                                os.remove(full_path)
                                deleted_any = True
                            except Exception as e:
                                print(f"[RTorrentClient] Falha ao remover arquivo {full_path}: {e}")

                # 2. Se for uma pasta dedicada do torrent, remove a pasta vazia ou seus resquícios
                if clean_base and clean_base not in dangerous_paths and os.path.exists(clean_base):
                    try:
                        if os.path.isdir(clean_base):
                            shutil.rmtree(clean_base)
                            deleted_any = True
                        elif os.path.isfile(clean_base):
                            os.remove(clean_base)
                            deleted_any = True
                    except Exception as e:
                        print(f"[RTorrentClient] Falha ao remover base_path {clean_base}: {e}")

                if deleted_any:
                    deleted_files_msg = " e arquivos do disco apagados"

            return True, f"Torrent removido{deleted_files_msg} com sucesso!"
        except Exception as e:
            return False, f"Erro ao remover torrent: {e}"


# Instância global reutilizável
rtorrent = RTorrentClient()
