"""
Módulo utilitário para parsing de Bencode e extração de metadados de arquivos .torrent.
Implementação em Python puro, sem dependências externas.
"""
import hashlib
from typing import Any, Dict, Tuple, Optional


def bdecode(data: bytes) -> Any:
    """Decodifica dados bencode para estruturas nativas do Python."""
    def decode_val(idx: int) -> Tuple[Any, int]:
        if idx >= len(data):
            raise ValueError("Fim inesperado dos dados")
        char = data[idx:idx + 1]

        # Inteiro: i<número>e
        if char == b'i':
            idx += 1
            end = data.index(b'e', idx)
            return int(data[idx:end]), end + 1

        # Lista: l<itens>e
        elif char == b'l':
            idx += 1
            res = []
            while data[idx:idx + 1] != b'e':
                val, idx = decode_val(idx)
                res.append(val)
            return res, idx + 1

        # Dicionário: d<pares chave-valor>e
        elif char == b'd':
            idx += 1
            res = {}
            while data[idx:idx + 1] != b'e':
                key, idx = decode_val(idx)
                val, idx = decode_val(idx)
                res[key] = val
            return res, idx + 1

        # String binária: <comprimento>:<bytes>
        elif char.isdigit():
            colon = data.index(b':', idx)
            length = int(data[idx:colon])
            start = colon + 1
            end = start + length
            return data[start:end], end

        else:
            raise ValueError(f"Byte bencode inválido no índice {idx}: {char!r}")

    val, _ = decode_val(0)
    return val


def bencode(val: Any) -> bytes:
    """Codifica estruturas Python para formato bencode."""
    if isinstance(val, int):
        return f"i{val}e".encode("ascii")
    elif isinstance(val, (bytes, bytearray)):
        return f"{len(val)}:".encode("ascii") + val
    elif isinstance(val, str):
        encoded = val.encode("utf-8")
        return f"{len(encoded)}:".encode("ascii") + encoded
    elif isinstance(val, list):
        return b"l" + b"".join(bencode(item) for item in val) + b"e"
    elif isinstance(val, dict):
        # Chaves no bencode devem ser ordenadas lexicograficamente por bytes
        items = []
        for k in sorted(val.keys()):
            k_bytes = k if isinstance(k, bytes) else str(k).encode("utf-8")
            items.append(bencode(k_bytes) + bencode(val[k]))
        return b"d" + b"".join(items) + b"e"
    else:
        raise TypeError(f"Tipo não suportado para bencode: {type(val)}")


def parse_torrent_bytes(raw_bytes: bytes) -> Dict[str, Any]:
    """
    Extrai informações úteis de um arquivo .torrent em memória.
    Retorna dicionário com: name, size_bytes, info_hash, file_count, comment.
    """
    meta = bdecode(raw_bytes)
    if not isinstance(meta, dict) or b'info' not in meta:
        raise ValueError("Arquivo .torrent inválido (chave 'info' ausente)")

    info = meta[b'info']
    info_bencoded = bencode(info)
    info_hash = hashlib.sha1(info_bencoded).hexdigest().upper()

    # Nome do torrent
    name_bytes = info.get(b'name.utf-8', info.get(b'name', b'Sem Nome'))
    name = name_bytes.decode('utf-8', errors='replace') if isinstance(name_bytes, bytes) else str(name_bytes)

    # Tamanho total e contagem de arquivos
    size_bytes = 0
    file_count = 1

    if b'length' in info:
        size_bytes = int(info[b'length'])
        file_count = 1
    elif b'files' in info:
        files = info[b'files']
        file_count = len(files)
        size_bytes = sum(int(f.get(b'length', 0)) for f in files)

    # Comentário (opcional)
    comment_bytes = meta.get(b'comment.utf-8', meta.get(b'comment', b''))
    comment = comment_bytes.decode('utf-8', errors='replace') if isinstance(comment_bytes, bytes) else str(comment_bytes)

    return {
        "name": name,
        "size_bytes": size_bytes,
        "info_hash": info_hash,
        "file_count": file_count,
        "comment": comment
    }
