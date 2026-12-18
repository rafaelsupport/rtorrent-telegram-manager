<?php
header('Content-Type: application/json; charset=utf-8');
if (session_status() === PHP_SESSION_NONE) {
    @session_start();
}

// Classes mínimas para desserializar caches do ruTorrent RSS e Cookies
class rRSSMetaList {
    public $hash;
    public $lst = [];
    public $updatedAt;
    public $err;
    public $loadedErrors;
    public $modified;
}
class rRSS {
    public $items = [];
    public $title;
    public $hash;
    public $version;
    public $encoding;
}
class rCookies {
    public $hash;
    public $list = [];
}

function safe_json_encode($data) {
    return json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function clean_utf8($str) {
    if (!is_string($str)) return $str;
    if (mb_check_encoding($str, 'UTF-8')) return $str;
    return mb_convert_encoding($str, 'UTF-8', 'ISO-8859-1');
}

$config_file = dirname(__DIR__) . '/config.json';
if (!file_exists($config_file)) {
    http_response_code(500);
    echo safe_json_encode(["ok" => false, "error" => "Config file not found"]);
    exit;
}
$cfg = json_decode(file_get_contents($config_file), true);
$scgi_host = $cfg['scgi_host'] ?? '127.0.0.1';
$scgi_port = $cfg['scgi_port'] ?? 5000;
$webapp_token = $cfg['webapp_token'] ?? '';
$allowed_user_ids = $cfg['allowed_user_ids'] ?? [];
$download_dir = $cfg['download_dir'] ?? ((getenv('HOME') ?: '') . '/downloads');
$rss_dir = rtrim($cfg['rutorrent_rss_cache_dir'] ?? '', '/');
$cookies_file = $cfg['rutorrent_cookies_file'] ?? '';

// ------------------------------------------------------------------
// Autenticação
// ------------------------------------------------------------------
function check_auth($cfg, $webapp_token, $allowed_user_ids) {
    // 1. Checa se já existe sessão PHP autenticada
    if (!empty($_SESSION['tg_auth']) && ($_SESSION['tg_auth'] === true || hash_equals($webapp_token, (string)$_SESSION['tg_auth']))) {
        return true;
    }

    // 2. Checa token em query/post/header
    $provided_token = $_GET['auth'] ?? $_POST['auth'] ?? '';
    if (!$provided_token && isset($_SERVER['HTTP_AUTHORIZATION'])) {
        if (preg_match('/Bearer\s+(\S+)/i', $_SERVER['HTTP_AUTHORIZATION'], $m)) {
            $provided_token = $m[1];
        }
    }
    if ($provided_token && hash_equals($webapp_token, $provided_token)) {
        $_SESSION['tg_auth'] = true;
        return true;
    }

    // 3. Checa assinatura criptográfica do Telegram WebApp (initData)
    $init_data = $_POST['init_data'] ?? $_GET['init_data'] ?? $_SERVER['HTTP_X_TG_INIT_DATA'] ?? '';
    if ($init_data) {
        parse_str($init_data, $data);
        if (isset($data['hash'])) {
            $check_hash = $data['hash'];
            unset($data['hash']);
            ksort($data);
            $data_check_arr = [];
            foreach ($data as $k => $v) {
                $data_check_arr[] = $k . '=' . $v;
            }
            $data_check_string = implode("\n", $data_check_arr);
            $secret_key = hash_hmac('sha256', $cfg['bot_token'], "WebAppData", true);
            $calculated_hash = hash_hmac('sha256', $data_check_string, $secret_key);
            if (hash_equals($check_hash, $calculated_hash)) {
                if (isset($data['user'])) {
                    $user = json_decode($data['user'], true);
                    if ($user && in_array(intval($user['id'] ?? 0), $allowed_user_ids)) {
                        $_SESSION['tg_auth'] = true;
                        return true;
                    }
                }
            }
        }
    }

    return false;
}

if (!check_auth($cfg, $webapp_token, $allowed_user_ids)) {
    http_response_code(403);
    echo safe_json_encode(["ok" => false, "error" => "Não autorizado. Token inválido."]);
    exit;
}

// Libera o lock da sessão imediatamente para requisições paralelas (exceto logout)
if (($_GET['action'] ?? $_POST['action'] ?? '') !== 'logout' && session_status() === PHP_SESSION_ACTIVE) {
    @session_write_close();
}

// ------------------------------------------------------------------
// Comunicação SCGI / XML-RPC com rTorrent
// ------------------------------------------------------------------
function rtorrent_call($method, $params = [], $timeout = 15) {
    global $scgi_host, $scgi_port;
    $xml = xmlrpc_encode_request($method, $params, ['encoding' => 'UTF-8', 'escaping' => 'markup']);

    $socket = @fsockopen($scgi_host, $scgi_port, $errno, $errstr, $timeout);
    if (!$socket) {
        throw new Exception("Falha ao conectar no rTorrent: $errstr");
    }
    stream_set_timeout($socket, $timeout);

    $len = strlen($xml);
    $header = "CONTENT_LENGTH\x00{$len}\x00SCGI\x001\x00";
    $netstring = strlen($header) . ":{$header},{$xml}";
    fwrite($socket, $netstring);

    $response = "";
    $content_length = null;
    $header_end = false;
    $pos = false;

    while (!feof($socket)) {
        $chunk = fread($socket, 8192);
        if ($chunk === false || $chunk === "") break;
        $response .= $chunk;

        if (!$header_end) {
            $pos = strpos($response, "\r\n\r\n");
            if ($pos !== false) {
                $header_end = true;
                if (preg_match('/Content-Length:\s*(\d+)/i', substr($response, 0, $pos), $m)) {
                    $content_length = intval($m[1]);
                }
            }
        }

        if ($header_end && $content_length !== null) {
            $body_len = strlen($response) - ($pos + 4);
            if ($body_len >= $content_length) {
                break;
            }
        }
    }
    fclose($socket);

    $raw_body = ($pos !== false) ? substr($response, $pos + 4) : $response;
    $raw_body = str_replace(['<i8>', '</i8>'], ['<string>', '</string>'], $raw_body);
    return xmlrpc_decode($raw_body, "UTF-8");
}

// ------------------------------------------------------------------
// Funções Utilitárias de Formatação
// ------------------------------------------------------------------
function format_bytes($size) {
    $size = floatval($size);
    if ($size < 0) return "0 B";
    $units = ["B", "KiB", "MiB", "GiB", "TiB", "PiB"];
    $idx = 0;
    while ($size >= 1024.0 && $idx < count($units) - 1) {
        $size /= 1024.0;
        $idx++;
    }
    return number_format($size, 2, '.', '') . " " . $units[$idx];
}

function format_speed($bps) {
    return format_bytes($bps) . "/s";
}

function get_short_tracker_name($host) {
    if (!$host) return 'Sem Tracker';
    if (stripos($host, 'bj-share') !== false) return 'BJ-Share';
    if (stripos($host, 'amigos-share') !== false) return 'Amigos Share';
    if (stripos($host, 'brsociety') !== false) return 'BRSociety';
    if (stripos($host, 'passthepopcorn') !== false) return 'PassThePopcorn';
    if (stripos($host, 'empirehost') !== false) return 'EmpireHost';
    if (stripos($host, 'stackoverflow') !== false) return 'StackOverflow';
    if (stripos($host, 'bgp.technology') !== false) return 'BGP Tech';
    $clean = preg_replace('/^(www\.|tracker\.)/i', '', $host);
    return $clean ?: $host;
}

function get_quota_disk() {
    $out = @shell_exec('quota 2>/dev/null');
    if ($out) {
        foreach (explode("\n", trim($out)) as $line) {
            $parts = preg_split('/\s+/', trim($line));
            if (count($parts) >= 4 && strpos($parts[0], '/dev/') === 0) {
                $used_kb = floatval($parts[1]);
                $quota_kb = floatval($parts[2]);
                $used_b = $used_kb * 1024;
                $total_b = $quota_kb * 1024;
                $free_b = max(0, $total_b - $used_b);
                $pct = $total_b > 0 ? ($used_b / $total_b * 100.0) : 0;
                return [
                    "total" => $total_b,
                    "used" => $used_b,
                    "free" => $free_b,
                    "percent" => $pct,
                    "total_str" => format_bytes($total_b) . " (2.00 TB Quota)",
                    "used_str" => format_bytes($used_b),
                    "free_str" => format_bytes($free_b),
                    "is_quota" => true
                ];
            }
        }
    }
    // Fallback disk_free_space
    global $download_dir;
    $total = @disk_total_space($download_dir) ?: 0;
    $free = @disk_free_space($download_dir) ?: 0;
    $used = $total - $free;
    $pct = $total > 0 ? ($used / $total * 100.0) : 0;
    return [
        "total" => $total,
        "used" => $used,
        "free" => $free,
        "percent" => $pct,
        "total_str" => format_bytes($total),
        "used_str" => format_bytes($used),
        "free_str" => format_bytes($free),
        "is_quota" => false
    ];
}

function get_rtorrent_uptime() {
    $raw = @shell_exec('ps -C rtorrent -o etime= 2>/dev/null');
    if (!$raw) return "N/A";
    $lines = explode("\n", trim($raw));
    $parts = explode("-", trim($lines[0]));
    $days = (count($parts) == 2) ? intval($parts[0]) : 0;
    $time_part = (count($parts) == 2) ? $parts[1] : $parts[0];
    $t_split = explode(":", $time_part);
    if (count($t_split) == 3) {
        $h = intval($t_split[0]);
        $m = intval($t_split[1]);
    } else if (count($t_split) == 2) {
        $h = 0;
        $m = intval($t_split[0]);
    } else {
        return trim($lines[0]);
    }
    $res = [];
    if ($days > 0) $res[] = "{$days}d";
    if ($h > 0 || $days > 0) $res[] = "{$h}h";
    $res[] = "{$m}m";
    return implode(" ", $res);
}

function get_system_uptime() {
    $uptime_str = @file_get_contents('/proc/uptime');
    if (!$uptime_str) return "N/A";
    $secs = floatval(explode(" ", $uptime_str)[0]);
    $d = intval($secs / 86400);
    $h = intval(($secs % 86400) / 3600);
    $m = intval(($secs % 3600) / 60);
    $res = [];
    if ($d > 0) $res[] = "{$d}d";
    if ($h > 0 || $d > 0) $res[] = "{$h}h";
    $res[] = "{$m}m";
    return implode(" ", $res);
}

// ------------------------------------------------------------------
// Rotas da API
// ------------------------------------------------------------------
$action = $_GET['action'] ?? $_POST['action'] ?? 'stats';

try {
    if ($action === 'auth_verify') {
        echo safe_json_encode(["ok" => true, "message" => "Autenticado com sucesso"]);
        exit;
    }

    if ($action === 'logout') {
        unset($_SESSION['tg_auth']);
        @session_destroy();
        echo safe_json_encode(["ok" => true, "message" => "Sessão encerrada com sucesso"]);
        exit;
    }

    if ($action === 'stats') {
        $multi = rtorrent_call("system.multicall", [[
            ["methodName" => "throttle.global_down.rate", "params" => []],
            ["methodName" => "throttle.global_up.rate", "params" => []],
            ["methodName" => "system.client_version", "params" => []],
            ["methodName" => "system.library_version", "params" => []],
            ["methodName" => "network.listen.port", "params" => []],
            ["methodName" => "network.port_open", "params" => []]
        ]]);

        $down_rate = intval($multi[0][0] ?? 0);
        $up_rate = intval($multi[1][0] ?? 0);
        $client_ver = strval($multi[2][0] ?? '0.9.8');
        $lib_ver = strval($multi[3][0] ?? '0.13.8');
        $listen_port = intval($multi[4][0] ?? 0);
        $port_open = boolval(intval($multi[5][0] ?? 0));

        $quota = get_quota_disk();
        $rt_uptime = get_rtorrent_uptime();
        $sys_uptime = get_system_uptime();

        // Contagens das 6 categorias via multicall
        $raw_torrents = rtorrent_call("d.multicall2", [
            "", "main", "d.complete=", "d.down.rate=", "d.up.rate=", "d.message="
        ]);

        $counts = [
            "all" => count($raw_torrents),
            "downloading" => 0,
            "completed" => 0,
            "active" => 0,
            "inactive" => 0,
            "error" => 0
        ];

        foreach ($raw_torrents as $t) {
            $complete = boolval(intval($t[0]));
            $dr = intval($t[1]);
            $ur = intval($t[2]);
            $msg = trim($t[3] ?? '');

            $is_err = ($msg !== "" && $msg !== "Tracker: [Tried all trackers.]");
            $has_traffic = ($dr > 0 || $ur > 0);

            if (!$complete) $counts["downloading"]++;
            if ($complete) $counts["completed"]++;
            if ($has_traffic) $counts["active"]++;
            if (!$has_traffic) $counts["inactive"]++;
            if ($is_err) $counts["error"]++;
        }

        echo safe_json_encode([
            "ok" => true,
            "client_version" => $client_ver,
            "library_version" => $lib_ver,
            "listen_port" => $listen_port,
            "port_open" => $port_open,
            "rtorrent_uptime" => $rt_uptime,
            "system_uptime" => $sys_uptime,
            "down_rate" => $down_rate,
            "up_rate" => $up_rate,
            "down_rate_str" => format_speed($down_rate),
            "up_rate_str" => format_speed($up_rate),
            "disk" => $quota,
            "counts" => $counts
        ]);
        exit;
    }

    if ($action === 'torrents') {
        $filter = $_GET['filter'] ?? 'all';
        $filter_tracker = $_GET['tracker'] ?? 'all';
        $filter_label = $_GET['label'] ?? 'all';
        $search = trim($_GET['search'] ?? '');

        $fields = [
            "", "main",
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
            "d.message=",
            "d.custom1=",
            'cat="$t.multicall=$d.hash=,t.url=,cat=#"'
        ];

        $raw_list = rtorrent_call("d.multicall2", $fields);
        $results = [];
        $all_trackers = [];
        $all_labels = [];

        foreach ($raw_list as $row) {
            $thash = $row[0];
            $name = clean_utf8($row[1] ?: "Sem Nome");
            $size = floatval($row[2]);
            $completed = floatval($row[3]);
            $is_active = boolval(intval($row[4]));
            $complete = boolval(intval($row[5]));
            $down_rate = intval($row[6]);
            $up_rate = intval($row[7]);
            $up_total = floatval($row[8]);
            $base_path = clean_utf8($row[9] ?: "");
            $message = clean_utf8($row[10] ?: "");

            $raw_custom1 = trim($row[11] ?? '');
            $label = $raw_custom1 !== '' ? clean_utf8(rawurldecode($raw_custom1)) : '';

            $raw_trackers = explode('#', $row[12] ?? '');
            $torrent_trackers = [];
            foreach ($raw_trackers as $turl) {
                $turl = trim($turl);
                if (!$turl) continue;
                $host = parse_url($turl, PHP_URL_HOST);
                if ($host && !in_array($host, $torrent_trackers)) {
                    $torrent_trackers[] = $host;
                }
            }
            $primary_tracker = $torrent_trackers[0] ?? '';
            $tracker_short = get_short_tracker_name($primary_tracker);

            // Contagens globais de filtros
            foreach ($torrent_trackers as $trHost) {
                $all_trackers[$trHost] = ($all_trackers[$trHost] ?? 0) + 1;
            }
            $lbl_key = $label !== '' ? $label : '__none__';
            $all_labels[$lbl_key] = ($all_labels[$lbl_key] ?? 0) + 1;

            $pct = $size > 0 ? round(($completed / $size) * 100, 1) : ($complete ? 100 : 0);
            $ratio = $completed > 0 ? round($up_total / $completed, 2) : 0;

            $is_err = ($message !== "" && $message !== "Tracker: [Tried all trackers.]");
            $has_traffic = ($down_rate > 0 || $up_rate > 0);

            // Filtro por status
            $match = false;
            switch ($filter) {
                case 'downloading': $match = !$complete; break;
                case 'completed': $match = $complete; break;
                case 'active': $match = $has_traffic; break;
                case 'inactive': $match = !$has_traffic; break;
                case 'error': $match = $is_err; break;
                case 'all': default: $match = true; break;
            }
            if (!$match) continue;

            // Filtro por tracker
            if ($filter_tracker !== 'all' && !in_array($filter_tracker, $torrent_trackers)) {
                continue;
            }

            // Filtro por etiqueta
            if ($filter_label !== 'all') {
                if ($filter_label === '__none__') {
                    if ($label !== '') continue;
                } else {
                    if (strcasecmp($label, $filter_label) !== 0) continue;
                }
            }

            // Filtro por busca de texto
            if ($search !== '') {
                if (stripos($name, $search) === false && stripos($thash, $search) === false && stripos($label, $search) === false && stripos($primary_tracker, $search) === false) {
                    continue;
                }
            }

            if ($is_err) {
                $status_key = 'error';
                $status_icon = '⚠️';
                $status_text = 'Erro';
            } elseif ($has_traffic) {
                $status_key = 'active';
                $status_icon = '⚡';
                $status_text = 'Ativo';
            } elseif (!$is_active) {
                $status_key = 'paused';
                $status_icon = '⏸';
                $status_text = 'Pausado';
            } elseif (!$complete) {
                $status_key = 'downloading';
                $status_icon = '📥';
                $status_text = 'Baixando';
            } else {
                $status_key = 'completed';
                $status_icon = '✅';
                $status_text = 'Finalizado';
            }

            $results[] = [
                "hash" => $thash,
                "name" => $name,
                "size" => $size,
                "size_str" => format_bytes($size),
                "completed" => $completed,
                "completed_str" => format_bytes($completed),
                "progress" => $pct,
                "ratio" => $ratio,
                "is_active" => $is_active,
                "complete" => $complete,
                "is_error" => $is_err,
                "has_traffic" => $has_traffic,
                "down_rate" => $down_rate,
                "down_rate_str" => format_speed($down_rate),
                "up_rate" => $up_rate,
                "up_rate_str" => format_speed($up_rate),
                "up_total_str" => format_bytes($up_total),
                "base_path" => $base_path,
                "message" => $message,
                "status_key" => $status_key,
                "status_icon" => $status_icon,
                "status_text" => $status_text,
                "label" => $label,
                "trackers" => $torrent_trackers,
                "primary_tracker" => $primary_tracker,
                "tracker_short" => $tracker_short
            ];
        }

        // Ordenação inteligente
        if ($filter === 'error') {
            usort($results, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        } elseif ($filter === 'active') {
            usort($results, fn($a, $b) => ($b['down_rate'] + $b['up_rate']) <=> ($a['down_rate'] + $a['up_rate']));
        } elseif ($filter === 'downloading') {
            usort($results, fn($a, $b) => $b['down_rate'] <=> $a['down_rate'] ?: $b['progress'] <=> $a['progress']);
        } else {
            usort($results, fn($a, $b) => intval($b['has_traffic']) <=> intval($a['has_traffic']) ?: strcasecmp($a['name'], $b['name']));
        }

        echo safe_json_encode([
            "ok" => true,
            "total" => count($results),
            "torrents" => $results,
            "all_trackers" => $all_trackers,
            "all_labels" => $all_labels
        ]);
        exit;
    }

    if ($action === 'set_label') {
        $hash = strtoupper(trim($_POST['hash'] ?? ''));
        if (!$hash || strlen($hash) !== 40) {
            throw new Exception("Hash do torrent inválido");
        }
        $label = trim($_POST['label'] ?? '');
        $encoded = $label !== '' ? rawurlencode($label) : '';
        rtorrent_call("d.custom1.set", [$hash, $encoded]);
        try {
            rtorrent_call("d.save_resume", [$hash]);
        } catch (Throwable $e) {}

        echo safe_json_encode([
            "ok" => true,
            "message" => $label !== '' ? "Etiqueta \"$label\" aplicada com sucesso!" : "Etiqueta removida com sucesso!",
            "hash" => $hash,
            "label" => $label
        ]);
        exit;
    }

    if ($action === 'toggle') {
        $hash = trim($_POST['hash'] ?? '');
        if (!$hash) throw new Exception("Hash não fornecido");

        $is_active = boolval(intval(rtorrent_call("d.is_active", [$hash])));
        if ($is_active) {
            rtorrent_call("d.stop", [$hash]);
            rtorrent_call("d.close", [$hash]);
            $msg = "Torrent pausado";
        } else {
            rtorrent_call("d.start", [$hash]);
            rtorrent_call("d.resume", [$hash]);
            $msg = "Torrent iniciado";
        }
        echo safe_json_encode(["ok" => true, "message" => $msg, "is_active" => !$is_active]);
        exit;
    }

    if ($action === 'delete') {
        $hash = trim($_POST['hash'] ?? '');
        $delete_data = boolval($_POST['delete_data'] ?? 0);
        if (!$hash) throw new Exception("Hash não fornecido");

        $files = [];
        $base_path = "";
        $directory = "";
        $is_multi = false;

        if ($delete_data) {
            try {
                $base_path = rtorrent_call("d.base_path", [$hash]);
                $directory = rtorrent_call("d.directory", [$hash]);
                $is_multi = boolval(intval(rtorrent_call("d.is_multi_file", [$hash])));
                $raw_files = rtorrent_call("f.multicall", [$hash, "", "f.path="]);
                if (is_array($raw_files)) {
                    foreach ($raw_files as $rf) {
                        $files[] = $rf[0];
                    }
                }
            } catch (Exception $e) {}
        }

        // Remove do rTorrent
        rtorrent_call("d.erase", [$hash]);

        $deleted_files_count = 0;
        if ($delete_data) {
            $home_dir = getenv('HOME') ? realpath(getenv('HOME')) : '';
            $dangerous = array_values(array_filter(array_unique([
                "/",
                $home_dir ? dirname($home_dir) : null,
                $home_dir ?: null,
                $download_dir ? (realpath($download_dir) ?: $download_dir) : null,
            ])));
            $clean_base = $base_path ? realpath($base_path) : "";
            $clean_dir = $directory ? realpath($directory) : "";

            if ($files) {
                $root_dir = ($is_multi && $clean_base && is_dir($clean_base) && !in_array($clean_base, $dangerous)) ? $clean_base : $clean_dir;
                foreach ($files as $rel_file) {
                    $full = $root_dir . '/' . $rel_file;
                    if (file_exists($full) && is_file($full)) {
                        @unlink($full);
                        $deleted_files_count++;
                    }
                }
            }

            if ($clean_base && !in_array($clean_base, $dangerous) && file_exists($clean_base)) {
                if (is_dir($clean_base)) {
                    // remove se vazia ou arquivos restantes
                    @shell_exec('rm -rf ' . escapeshellarg($clean_base));
                } elseif (is_file($clean_base)) {
                    @unlink($clean_base);
                }
            }
        }

        echo safe_json_encode([
            "ok" => true,
            "message" => $delete_data ? "Torrent e arquivos apagados com sucesso" : "Torrent removido da lista"
        ]);
        exit;
    }

    if ($action === 'add_magnet') {
        $magnet = trim($_POST['magnet'] ?? '');
        if (!$magnet || stripos($magnet, 'magnet:?') !== 0) {
            throw new Exception("Magnet link inválido");
        }
        rtorrent_call("load.start", ["", $magnet]);
        echo safe_json_encode(["ok" => true, "message" => "Magnet link adicionado com sucesso!"]);
        exit;
    }

    if ($action === 'add_torrent') {
        if (!isset($_FILES['torrent']) || $_FILES['torrent']['error'] !== UPLOAD_ERR_OK) {
            throw new Exception("Nenhum arquivo enviado ou erro no upload");
        }
        $raw_bytes = file_get_contents($_FILES['torrent']['tmp_name']);
        if (!$raw_bytes) throw new Exception("Arquivo vazio");

        // Envia raw bytes base64 para rTorrent load.raw_start
        $b64 = base64_encode($raw_bytes);
        $xml = '<?xml version="1.0" encoding="UTF-8"?><methodCall><methodName>load.raw_start</methodName><params><param><value><string></string></value></param><param><value><base64>' . $b64 . '</base64></value></param></params></methodCall>';
        
        // Chamada SCGI direta para o XML customizado com tag <base64>
        global $scgi_host, $scgi_port;
        $socket = @fsockopen($scgi_host, $scgi_port, $errno, $errstr, 15);
        if (!$socket) throw new Exception("Erro de socket com rTorrent: $errstr");
        stream_set_timeout($socket, 15);
        $len = strlen($xml);
        $header = "CONTENT_LENGTH\x00{$len}\x00SCGI\x001\x00";
        fwrite($socket, strlen($header) . ":{$header},{$xml}");
        $resp = "";
        while (!feof($socket)) {
            $chunk = fread($socket, 4096);
            if ($chunk === false || $chunk === "") break;
            $resp .= $chunk;
            if (strpos($resp, "</methodResponse>") !== false) break;
        }
        fclose($socket);

        echo safe_json_encode(["ok" => true, "message" => "Arquivo .torrent adicionado com sucesso!"]);
        exit;
    }

    // ==========================================
    // RSS FEEDS (ruTorrent Integration)
    // ==========================================
    if ($action === 'rss_feeds') {
        $info_file = $rss_dir ? "$rss_dir/info" : "";
        $feeds = [];

        if (file_exists($info_file)) {
            $info = @unserialize(file_get_contents($info_file));
            if ($info && !empty($info->lst)) {
                foreach ($info->lst as $h => $f) {
                    $cache_file = "$rss_dir/$h";
                    $count = 0;
                    if (file_exists($cache_file)) {
                        $c = @unserialize(file_get_contents($cache_file));
                        if ($c && !empty($c->items)) {
                            $count = count($c->items);
                        }
                    }
                    $feeds[] = [
                        "hash" => $h,
                        "label" => clean_utf8($f["label"] ?? "Feed"),
                        "url" => $f["url"] ?? "",
                        "count" => $count,
                        "updated_at" => $f["updatedAt"] ?? ($info->updatedAt ?? 0),
                        "updated_str" => !empty($info->updatedAt) ? date("d/m H:i", $info->updatedAt) : "N/A"
                    ];
                }
            }
        }

        echo safe_json_encode(["ok" => true, "total" => count($feeds), "feeds" => $feeds]);
        exit;
    }

    if ($action === 'rss_items') {
        $feed_hash = $_GET['feed'] ?? 'all';
        $search = trim($_GET['search'] ?? '');
        $info_file = $rss_dir ? "$rss_dir/info" : "";

        $feed_labels = [];
        if (file_exists($info_file)) {
            $info = @unserialize(file_get_contents($info_file));
            if ($info && !empty($info->lst)) {
                foreach ($info->lst as $h => $f) {
                    $feed_labels[$h] = clean_utf8($f["label"] ?? "Feed");
                }
            }
        }

        $all_items = [];
        $hashes_to_check = ($feed_hash !== 'all' && isset($feed_labels[$feed_hash])) ? [$feed_hash] : array_keys($feed_labels);

        foreach ($hashes_to_check as $h) {
            $cache_file = "$rss_dir/$h";
            if (!file_exists($cache_file)) continue;
            $data = @unserialize(file_get_contents($cache_file));
            if (!$data || empty($data->items)) continue;

            $flabel = $feed_labels[$h] ?? "Feed";

            foreach ($data->items as $item_key => $it) {
                $title = clean_utf8($it['title'] ?? 'Sem Título');
                $link = $it['link'] ?? $it['guid'] ?? $item_key;
                $desc = clean_utf8($it['description'] ?? '');
                $timestamp = intval($it['timestamp'] ?? 0);

                if ($search !== '' && stripos($title, $search) === false && stripos($desc, $search) === false) {
                    continue;
                }

                $size_str = "";
                if (preg_match('/([\d\.]+\s*(?:GB|MB|GiB|MiB|KB|TB))/i', $desc, $sm)) {
                    $size_str = $sm[1];
                }

                $all_items[] = [
                    "id" => md5($link),
                    "title" => $title,
                    "link" => $link,
                    "guid" => $it['guid'] ?? $link,
                    "feed_hash" => $h,
                    "feed_label" => $flabel,
                    "size_str" => $size_str,
                    "description" => $desc,
                    "timestamp" => $timestamp,
                    "date_str" => $timestamp > 0 ? date("d/m H:i", $timestamp) : ""
                ];
            }
        }

        usort($all_items, fn($a, $b) => $b['timestamp'] <=> $a['timestamp']);

        echo safe_json_encode([
            "ok" => true,
            "feed" => $feed_hash,
            "total" => count($all_items),
            "items" => $all_items
        ]);
        exit;
    }

    if ($action === 'rss_refresh') {
        $feed_hash = $_POST['feed'] ?? $_GET['feed'] ?? 'all';
        $info_file = $rss_dir ? "$rss_dir/info" : "";

        $cookies_list = [];
        if (file_exists($cookies_file)) {
            $cobj = @unserialize(file_get_contents($cookies_file));
            if ($cobj && !empty($cobj->list)) {
                $cookies_list = $cobj->list;
            }
        }

        if (!file_exists($info_file)) {
            throw new Exception("Configuração de RSS do ruTorrent não encontrada");
        }
        $info = @unserialize(file_get_contents($info_file));
        if (!$info || empty($info->lst)) {
            throw new Exception("Nenhum feed RSS cadastrado no ruTorrent");
        }

        $feeds_to_refresh = ($feed_hash !== 'all' && isset($info->lst[$feed_hash])) ? [$feed_hash => $info->lst[$feed_hash]] : $info->lst;
        $refreshed_count = 0;

        foreach ($feeds_to_refresh as $h => $f) {
            $url = $f['url'] ?? '';
            if (!$url) continue;

            $host = parse_url($url, PHP_URL_HOST);
            $cookie_hdr = "";
            if ($host && isset($cookies_list[$host])) {
                $cp = [];
                foreach ($cookies_list[$host] as $ck => $cv) {
                    $cp[] = "$ck=$cv";
                }
                $cookie_hdr = implode("; ", $cp);
            }

            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_USERAGENT => "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36",
                CURLOPT_TIMEOUT => 20,
                CURLOPT_ENCODING => "",
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_HTTPHEADER => $cookie_hdr ? ["Cookie: $cookie_hdr"] : []
            ]);
            $xml_data = curl_exec($ch);
            $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($http_code < 200 || $http_code >= 400 || !$xml_data) {
                continue;
            }

            $xml = @simplexml_load_string($xml_data, "SimpleXMLElement", LIBXML_NOCDATA);
            if (!$xml || !isset($xml->channel->item)) {
                continue;
            }

            $cache_file = "$rss_dir/$h";
            $rss_obj = file_exists($cache_file) ? @unserialize(file_get_contents($cache_file)) : new rRSS();
            if (!$rss_obj) $rss_obj = new rRSS();

            $new_items = [];
            foreach ($xml->channel->item as $item) {
                $it_title = clean_utf8((string)$item->title);
                $it_link = (string)$item->link;
                if (!$it_link && isset($item->enclosure['url'])) {
                    $it_link = (string)$item->enclosure['url'];
                }
                $it_guid = isset($item->guid) ? (string)$item->guid : $it_link;
                $it_desc = clean_utf8((string)$item->description);
                $pub = isset($item->pubDate) ? strtotime((string)$item->pubDate) : time();

                $key = $it_link ?: $it_guid;
                if ($key) {
                    $new_items[$key] = [
                        "title" => $it_title,
                        "timestamp" => $pub,
                        "link" => $it_link,
                        "guid" => $it_guid,
                        "description" => $it_desc
                    ];
                }
            }

            if (!empty($new_items)) {
                $rss_obj->items = $new_items;
                $rss_obj->title = clean_utf8((string)$xml->channel->title);
                $rss_obj->hash = $h;
                @file_put_contents($cache_file, serialize($rss_obj));
                $refreshed_count++;
            }
        }

        echo safe_json_encode([
            "ok" => true,
            "message" => "Feeds atualizados com sucesso!",
            "refreshed" => $refreshed_count
        ]);
        exit;
    }

    if ($action === 'rss_download') {
        $link = trim($_POST['link'] ?? '');
        $title = clean_utf8(trim($_POST['title'] ?? ''));
        if (!$link) {
            throw new Exception("Link do torrent não fornecido");
        }

        if (stripos($link, 'magnet:?') === 0) {
            rtorrent_call("load.start", ["", $link]);
            echo safe_json_encode(["ok" => true, "message" => "Magnet adicionado ao rTorrent com sucesso!"]);
            exit;
        }

        $cookies_list = [];
        if ($cookies_file && file_exists($cookies_file)) {
            $cobj = @unserialize(file_get_contents($cookies_file));
            if ($cobj && !empty($cobj->list)) {
                $cookies_list = $cobj->list;
            }
        }

        $host = parse_url($link, PHP_URL_HOST);
        $cookie_hdr = "";
        if ($host && isset($cookies_list[$host])) {
            $cp = [];
            foreach ($cookies_list[$host] as $ck => $cv) {
                $cp[] = "$ck=$cv";
            }
            $cookie_hdr = implode("; ", $cp);
        }

        $ch = curl_init($link);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_USERAGENT => "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36",
            CURLOPT_TIMEOUT => 25,
            CURLOPT_ENCODING => "",
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HTTPHEADER => $cookie_hdr ? ["Cookie: $cookie_hdr"] : []
        ]);
        $raw_bytes = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_err = curl_error($ch);
        curl_close($ch);

        if ($curl_err) {
            throw new Exception("Erro de conexão ao baixar torrent: $curl_err");
        }
        if ($http_code < 200 || $http_code >= 400 || !$raw_bytes) {
            throw new Exception("Falha ao baixar arquivo .torrent (HTTP $http_code)");
        }

        if (substr($raw_bytes, 0, 1) !== 'd' || strpos($raw_bytes, ':info') === false) {
            if (stripos($raw_bytes, '<html') !== false) {
                throw new Exception("O tracker retornou página de login ou erro ao invés de um .torrent válido.");
            }
            throw new Exception("Arquivo retornado não é um arquivo .torrent válido");
        }

        $b64 = base64_encode($raw_bytes);
        $xml = '<?xml version="1.0" encoding="UTF-8"?><methodCall><methodName>load.raw_start</methodName><params><param><value><string></string></value></param><param><value><base64>' . $b64 . '</base64></value></param></params></methodCall>';

        global $scgi_host, $scgi_port;
        $socket = @fsockopen($scgi_host, $scgi_port, $errno, $errstr, 15);
        if (!$socket) throw new Exception("Erro ao conectar no rTorrent: $errstr");
        stream_set_timeout($socket, 15);
        $len = strlen($xml);
        $header = "CONTENT_LENGTH\x00{$len}\x00SCGI\x001\x00";
        fwrite($socket, strlen($header) . ":{$header},{$xml}");
        $resp = "";
        while (!feof($socket)) {
            $chunk = fread($socket, 4096);
            if ($chunk === false || $chunk === "") break;
            $resp .= $chunk;
            if (strpos($resp, "</methodResponse>") !== false) break;
        }
        fclose($socket);

        $msg_torrent = $title ? "Torrent \"$title\"" : "Torrent do RSS";
        echo safe_json_encode([
            "ok" => true,
            "message" => "$msg_torrent adicionado ao rTorrent com sucesso!"
        ]);
        exit;
    }

    throw new Exception("Ação desconhecida");

} catch (Throwable $e) {
    http_response_code(400);
    echo safe_json_encode(["ok" => false, "error" => $e->getMessage()]);
    exit;
}
