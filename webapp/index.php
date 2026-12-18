<?php
session_start();

$config_file = dirname(__DIR__) . '/config.json';
$cfg = file_exists($config_file) ? json_decode(file_get_contents($config_file), true) : [];
$webapp_token = $cfg['webapp_token'] ?? '';
$bot_username = ltrim((string)($cfg['bot_username'] ?? ''), '@');
$bot_telegram_url = $bot_username ? 'https://t.me/' . rawurlencode($bot_username) : 'https://t.me/';

// 1. Valida se token foi passado na URL (?auth=...)
if (!empty($_GET['auth'])) {
    if (hash_equals($webapp_token, (string)$_GET['auth'])) {
        $_SESSION['tg_auth'] = true;
    }
}

// 2. Se logout solicitado
if (isset($_GET['logout'])) {
    unset($_SESSION['tg_auth']);
    @session_destroy();
    header("Location: index.php");
    exit;
}

$is_authenticated = !empty($_SESSION['tg_auth']) && $_SESSION['tg_auth'] === true;
if (session_status() === PHP_SESSION_ACTIVE) {
    @session_write_close();
}

// Se NÃO autenticado, exibe APENAS a tela de bloqueio e encerra
if (!$is_authenticated) {
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Acesso Restrito — rTorrent</title>
    <script src="https://telegram.org/js/telegram-web-app.js"></script>
    <style>
        :root {
            --bg-color: #0f131a;
            --card-bg: #1a202c;
            --text-color: #f3f4f6;
            --hint-color: #9ca3af;
            --button-color: #2563eb;
            --border-color: rgba(255, 255, 255, 0.1);
        }
        * { box-sizing: border-box; margin: 0; padding: 0; -webkit-tap-highlight-color: transparent; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            background-color: var(--bg-color);
            color: var(--text-color);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }
        .lock-card {
            background: var(--card-bg);
            border: 1px solid var(--border-color);
            border-radius: 20px;
            padding: 32px 24px;
            max-width: 400px;
            width: 100%;
            text-align: center;
            box-shadow: 0 12px 36px rgba(0, 0, 0, 0.6);
        }
        .lock-icon {
            font-size: 52px;
            margin-bottom: 16px;
            display: inline-block;
        }
        h1 {
            font-size: 19px;
            font-weight: 700;
            margin-bottom: 8px;
            letter-spacing: -0.3px;
        }
        p {
            font-size: 13.5px;
            color: var(--hint-color);
            line-height: 1.5;
            margin-bottom: 24px;
        }
        .auth-status {
            display: none;
            padding: 12px;
            border-radius: 12px;
            font-size: 13px;
            margin-bottom: 16px;
            font-weight: 500;
        }
        .auth-status.info {
            display: block;
            background: rgba(59, 130, 246, 0.15);
            color: #60a5fa;
            border: 1px solid rgba(59, 130, 246, 0.3);
        }
        .auth-status.error {
            display: block;
            background: rgba(239, 68, 68, 0.15);
            color: #f87171;
            border: 1px solid rgba(239, 68, 68, 0.3);
        }
        .form-group {
            text-align: left;
            margin-bottom: 16px;
        }
        label {
            display: block;
            font-size: 12px;
            font-weight: 600;
            margin-bottom: 6px;
            color: var(--text-color);
        }
        input[type="password"] {
            width: 100%;
            padding: 12px 14px;
            background: #111622;
            border: 1px solid var(--border-color);
            border-radius: 12px;
            color: #fff;
            font-size: 14px;
            outline: none;
            transition: border-color 0.2s;
        }
        input[type="password"]:focus {
            border-color: var(--button-color);
        }
        .btn-submit {
            width: 100%;
            padding: 13px;
            background: var(--button-color);
            color: #fff;
            border: none;
            border-radius: 12px;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.15s ease;
        }
        .btn-submit:active {
            transform: scale(0.98);
        }
        .btn-telegram {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            margin-top: 14px;
            color: #60a5fa;
            text-decoration: none;
            font-size: 12.5px;
            font-weight: 600;
        }
    </style>
</head>
<body>
    <div class="lock-card">
        <div class="lock-icon" id="lock-icon">🔒</div>
        <h1 id="lock-title">Acesso Restrito</h1>
        <p id="lock-desc">Este gerenciador do rTorrent é privado e protegido contra acessos não autorizados.</p>

        <div class="auth-status" id="auth-status"></div>

        <form id="login-form">
            <div class="form-group">
                <label for="token-input">Chave de Acesso (Token)</label>
                <input type="password" id="token-input" placeholder="Insira seu token de autorização..." required>
            </div>
            <button type="submit" class="btn-submit" id="btn-submit">Desbloquear Painel</button>
        </form>

        <?php if ($bot_username): ?>
        <a href="<?php echo htmlspecialchars($bot_telegram_url, ENT_QUOTES, 'UTF-8'); ?>" target="_blank" class="btn-telegram">
            <span>🤖</span> Abrir via Bot no Telegram
        </a>
        <?php endif; ?>
    </div>

    <script>
        const tg = window.Telegram?.WebApp;
        const statusBox = document.getElementById('auth-status');
        const loginForm = document.getElementById('login-form');
        const btnSubmit = document.getElementById('btn-submit');

        // Se aberto dentro do Telegram, tenta autenticação criptográfica automática
        if (tg?.initData) {
            statusBox.className = 'auth-status info';
            statusBox.textContent = '⏳ Autenticando com credenciais do Telegram...';
            document.getElementById('lock-icon').textContent = '🛡️';

            fetch('api.php?action=auth_verify', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: new URLSearchParams({ init_data: tg.initData }).toString()
            })
            .then(r => r.json())
            .then(res => {
                if (res.ok) {
                    statusBox.className = 'auth-status info';
                    statusBox.textContent = '✅ Acesso autorizado! Carregando painel...';
                    setTimeout(() => window.location.reload(), 300);
                } else {
                    statusBox.className = 'auth-status error';
                    statusBox.textContent = '⚠️ Usuário Telegram não autorizado na whitelist.';
                }
            })
            .catch(() => {
                statusBox.className = 'auth-status error';
                statusBox.textContent = '❌ Falha ao validar autenticação com o servidor.';
            });
        }

        // Formulário de login manual por token
        loginForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const token = document.getElementById('token-input').value.trim();
            if (!token) return;

            btnSubmit.textContent = 'Verificando...';
            btnSubmit.disabled = true;

            try {
                const res = await fetch(`api.php?auth=${encodeURIComponent(token)}&action=auth_verify`);
                const json = await res.json();
                if (json.ok) {
                    statusBox.className = 'auth-status info';
                    statusBox.textContent = '✅ Token aceito! Entrando...';
                    setTimeout(() => {
                        window.location.href = 'index.php';
                    }, 400);
                } else {
                    statusBox.className = 'auth-status error';
                    statusBox.textContent = '❌ Chave de acesso incorreta.';
                    btnSubmit.textContent = 'Desbloquear Painel';
                    btnSubmit.disabled = false;
                }
            } catch (err) {
                statusBox.className = 'auth-status error';
                statusBox.textContent = '❌ Erro de conexão com o servidor.';
                btnSubmit.textContent = 'Desbloquear Painel';
                btnSubmit.disabled = false;
            }
        });
    </script>
</body>
</html>
<?php
    exit;
}
// =========================================================================
// A PARTIR DAQUI O USUÁRIO JÁ ESTÁ AUTENTICADO COM SESSÃO VÁLIDA
// =========================================================================
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>rTorrent Telegram WebApp</title>
    <!-- Telegram WebApp SDK (assíncrono para não bloquear a abertura da tela) -->
    <script src="https://telegram.org/js/telegram-web-app.js" async onload="if(window.Telegram&&Telegram.WebApp){Telegram.WebApp.ready();Telegram.WebApp.expand();}"></script>
    <style>
        :root {
            --bg-color: var(--tg-theme-bg-color, #13171f);
            --secondary-bg: var(--tg-theme-secondary-bg-color, #1e2430);
            --card-bg: rgba(30, 36, 48, 0.75);
            --text-color: var(--tg-theme-text-color, #f3f4f6);
            --hint-color: var(--tg-theme-hint-color, #9ca3af);
            --button-color: var(--tg-theme-button-color, #2563eb);
            --button-text-color: var(--tg-theme-button-text-color, #ffffff);
            --accent-green: #10b981;
            --accent-yellow: #f59e0b;
            --accent-red: #ef4444;
            --accent-blue: #3b82f6;
            --accent-purple: #8b5cf6;
            --border-color: rgba(255, 255, 255, 0.08);
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
            -webkit-tap-highlight-color: transparent;
        }

        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            background-color: var(--bg-color);
            color: var(--text-color);
            min-height: 100vh;
            padding-bottom: 70px;
            overflow-x: hidden;
        }

        /* Sticky Header Container */
        .sticky-wrapper {
            position: sticky;
            top: 0;
            z-index: 60;
            background: rgba(19, 23, 31, 0.96);
            backdrop-filter: blur(16px);
            -webkit-backdrop-filter: blur(16px);
            border-bottom: 1px solid var(--border-color);
            box-shadow: 0 4px 16px rgba(0, 0, 0, 0.35);
        }

        /* Top Bar */
        .header-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 10px 16px 6px;
        }

        .header-title {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 1.12rem;
            font-weight: 700;
            letter-spacing: -0.3px;
        }

        .header-actions {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .btn-icon {
            background: var(--secondary-bg);
            border: 1px solid var(--border-color);
            color: var(--text-color);
            border-radius: 10px;
            width: 36px;
            height: 36px;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            transition: all 0.15s ease;
            font-size: 15px;
        }

        .btn-icon:active {
            transform: scale(0.92);
        }

        .btn-primary {
            background: var(--button-color);
            color: var(--button-text-color);
            border: none;
            border-radius: 10px;
            padding: 8px 13px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            display: flex;
            align-items: center;
            gap: 6px;
            transition: all 0.15s ease;
        }

        .btn-primary:active {
            transform: scale(0.95);
        }

        /* Live Speeds Badge */
        .speed-badge {
            display: flex;
            align-items: center;
            gap: 10px;
            font-size: 11.5px;
            font-weight: 600;
            background: var(--secondary-bg);
            padding: 5px 10px;
            border-radius: 20px;
            border: 1px solid var(--border-color);
        }

        .speed-item {
            display: flex;
            align-items: center;
            gap: 4px;
        }

        .speed-down { color: var(--accent-blue); }
        .speed-up { color: var(--accent-green); }

        /* Main Mode Switcher (Torrents vs RSS Feeds) */
        .mode-switcher {
            display: flex;
            background: rgba(30, 36, 48, 0.85);
            border: 1px solid var(--border-color);
            border-radius: 12px;
            padding: 3px;
            margin: 6px 16px 8px;
            gap: 4px;
        }

        .mode-btn {
            flex: 1;
            padding: 7px 10px;
            border: none;
            background: none;
            color: var(--hint-color);
            font-size: 13px;
            font-weight: 600;
            border-radius: 9px;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            transition: all 0.18s ease;
        }

        .mode-btn.active {
            background: var(--button-color);
            color: var(--button-text-color);
            box-shadow: 0 2px 8px rgba(37, 99, 235, 0.35);
        }

        /* Search Bar */
        .search-container {
            padding: 0 16px 8px;
            position: relative;
        }

        .search-input {
            width: 100%;
            background: var(--secondary-bg);
            border: 1px solid var(--border-color);
            color: var(--text-color);
            padding: 8px 36px 8px 14px;
            border-radius: 12px;
            font-size: 13.5px;
            outline: none;
            transition: border-color 0.2s;
        }

        .search-input:focus {
            border-color: var(--button-color);
        }

        .search-clear {
            position: absolute;
            right: 28px;
            top: 50%;
            transform: translateY(-50%);
            background: none;
            border: none;
            color: var(--hint-color);
            font-size: 15px;
            cursor: pointer;
            display: none;
        }

        /* Category Tabs */
        .tabs-container {
            display: flex;
            gap: 8px;
            overflow-x: auto;
            padding: 0 16px 10px;
            scrollbar-width: none;
        }

        .tabs-container::-webkit-scrollbar {
            display: none;
        }

        /* Wrapper com setas de rolagem para listas horizontais (Trackers, Etiquetas, RSS) */
        .tabs-scroll-wrap {
            position: relative;
            display: flex;
            align-items: center;
            width: 100%;
        }

        .tabs-scroll-wrap .tabs-container {
            flex: 1;
            min-width: 0;
        }

        .tabs-nav-arrow {
            display: none;
            position: absolute;
            top: 0;
            bottom: 10px;
            width: 34px;
            z-index: 6;
            border: none;
            color: var(--text-color);
            font-size: 20px;
            font-weight: 700;
            line-height: 1;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            opacity: 0;
            pointer-events: none;
            transition: opacity 0.15s ease, color 0.15s ease;
            padding: 0;
        }

        .tabs-nav-arrow.left {
            left: 0;
            justify-content: flex-start;
            padding-left: 6px;
            background: linear-gradient(to right, rgba(19, 23, 31, 0.98) 55%, rgba(19, 23, 31, 0));
        }

        .tabs-nav-arrow.right {
            right: 0;
            justify-content: flex-end;
            padding-right: 6px;
            background: linear-gradient(to left, rgba(19, 23, 31, 0.98) 55%, rgba(19, 23, 31, 0));
        }

        .tabs-nav-arrow.visible {
            opacity: 1;
            pointer-events: auto;
        }

        .tabs-nav-arrow:hover {
            color: var(--button-color);
        }

        /* Desktop (mouse): habilita setas/drag nas barras horizontais */
        @media (hover: hover) and (pointer: fine) {
            .tabs-nav-arrow {
                display: flex;
            }

            .tabs-scroll-wrap .tabs-container {
                cursor: grab;
            }

            .tabs-scroll-wrap .tabs-container.dragging {
                cursor: grabbing;
                user-select: none;
            }
        }

        .tab-btn {
            background: var(--secondary-bg);
            border: 1px solid var(--border-color);
            color: var(--hint-color);
            padding: 6px 13px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 600;
            white-space: nowrap;
            cursor: pointer;
            display: flex;
            align-items: center;
            gap: 6px;
            transition: all 0.15s ease;
        }

        .tab-btn.active {
            background: var(--button-color);
            color: var(--button-text-color);
            border-color: var(--button-color);
        }

        .tab-badge {
            background: rgba(255, 255, 255, 0.18);
            padding: 2px 6px;
            border-radius: 10px;
            font-size: 11px;
        }

        /* Filter Type Selector */
        .filter-type-bar {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 0 16px 6px;
            overflow-x: auto;
            scrollbar-width: none;
        }
        .filter-type-bar::-webkit-scrollbar {
            display: none;
        }
        .filter-type-btn {
            background: transparent;
            border: none;
            color: var(--hint-color);
            font-size: 12.5px;
            font-weight: 700;
            padding: 4px 2px 6px;
            cursor: pointer;
            border-bottom: 2px solid transparent;
            display: flex;
            align-items: center;
            gap: 5px;
            white-space: nowrap;
            transition: all 0.15s ease;
        }
        .filter-type-btn.active {
            color: var(--button-color);
            border-bottom-color: var(--button-color);
        }
        .filter-indicator {
            display: none;
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: #38bdf8;
            box-shadow: 0 0 6px #38bdf8;
        }
        .filter-indicator.show {
            display: inline-block;
        }
        .filter-clear-all {
            margin-left: auto;
            background: rgba(239, 68, 68, 0.15);
            color: #f87171;
            border: 1px solid rgba(239, 68, 68, 0.3);
            padding: 2px 8px;
            border-radius: 10px;
            font-size: 11px;
            font-weight: 600;
            cursor: pointer;
            white-space: nowrap;
            transition: all 0.15s ease;
        }
        .filter-clear-all:active {
            transform: scale(0.96);
        }

        /* Tags in Torrent Cards */
        .torrent-tags {
            display: flex;
            flex-wrap: wrap;
            gap: 5px;
            margin: 6px 0 8px;
        }
        .tag-badge {
            font-size: 10.5px;
            font-weight: 600;
            padding: 2px 7px;
            border-radius: 6px;
            display: inline-flex;
            align-items: center;
            gap: 3px;
            max-width: 100%;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .tag-label {
            background: rgba(168, 85, 247, 0.15);
            color: #c084fc;
            border: 1px solid rgba(168, 85, 247, 0.3);
        }
        .tag-tracker {
            background: rgba(59, 130, 246, 0.15);
            color: #60a5fa;
            border: 1px solid rgba(59, 130, 246, 0.3);
        }
        .btn-sm-action {
            background: rgba(255, 255, 255, 0.1);
            border: 1px solid var(--border-color);
            color: var(--text-color);
            font-size: 11px;
            font-weight: 600;
            padding: 3px 8px;
            border-radius: 6px;
            cursor: pointer;
            transition: all 0.15s ease;
        }
        .btn-sm-action:active {
            transform: scale(0.96);
        }
        .label-chip {
            background: var(--bg-color);
            border: 1px solid var(--border-color);
            color: var(--text-color);
            padding: 6px 12px;
            border-radius: 8px;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.15s ease;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        .label-chip:hover, .label-chip:active {
            border-color: var(--button-color);
            color: var(--button-color);
        }
        .label-chip.active {
            background: rgba(168, 85, 247, 0.2);
            color: #c084fc;
            border-color: #c084fc;
        }

        /* Dashboard Overview Card */
        .dashboard-card {
            background: var(--secondary-bg);
            border-radius: 14px;
            padding: 12px 16px;
            margin: 12px 16px;
            border: 1px solid var(--border-color);
            font-size: 12px;
        }

        .dash-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 6px;
        }

        .progress-bar-container {
            width: 100%;
            height: 7px;
            background: rgba(255, 255, 255, 0.1);
            border-radius: 4px;
            overflow: hidden;
            margin: 6px 0;
        }

        .progress-bar-fill {
            height: 100%;
            background: linear-gradient(90deg, #3b82f6, #10b981);
            border-radius: 4px;
            transition: width 0.3s ease;
        }

        .dash-meta {
            display: flex;
            justify-content: space-between;
            color: var(--hint-color);
            font-size: 11px;
        }

        /* Torrents List */
        .torrents-list {
            padding: 0 16px;
            display: flex;
            flex-direction: column;
            gap: 10px;
        }

        .torrent-card {
            background: var(--secondary-bg);
            border-radius: 14px;
            padding: 13px 15px;
            border: 1px solid var(--border-color);
            transition: transform 0.1s ease, border-color 0.15s ease;
            cursor: pointer;
        }

        .torrent-card:active {
            transform: scale(0.99);
        }

        .torrent-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 8px;
            margin-bottom: 8px;
        }

        .torrent-name {
            font-size: 13.5px;
            font-weight: 600;
            line-height: 1.35;
            color: var(--text-color);
            word-break: break-word;
            flex: 1;
        }

        .badge {
            font-size: 11px;
            font-weight: 600;
            padding: 3px 8px;
            border-radius: 8px;
            white-space: nowrap;
        }

        .badge-active { background: rgba(59, 130, 246, 0.2); color: #60a5fa; border: 1px solid rgba(59, 130, 246, 0.3); }
        .badge-downloading { background: rgba(16, 185, 129, 0.2); color: #34d399; border: 1px solid rgba(16, 185, 129, 0.3); }
        .badge-completed { background: rgba(107, 114, 128, 0.2); color: #9ca3af; border: 1px solid rgba(107, 114, 128, 0.3); }
        .badge-paused { background: rgba(245, 158, 11, 0.2); color: #fbbf24; border: 1px solid rgba(245, 158, 11, 0.3); }
        .badge-error { background: rgba(239, 68, 68, 0.2); color: #f87171; border: 1px solid rgba(239, 68, 68, 0.3); }

        .torrent-progress-bar {
            width: 100%;
            height: 6px;
            background: rgba(255, 255, 255, 0.08);
            border-radius: 3px;
            overflow: hidden;
            margin-bottom: 8px;
        }

        .torrent-progress-fill {
            height: 100%;
            background: var(--button-color);
            border-radius: 3px;
            transition: width 0.3s ease;
        }

        .torrent-progress-fill.done { background: var(--accent-green); }

        /* Boot Loader & Skeleton Cards */
        .boot-loader-card {
            margin: 0 16px 12px;
            padding: 13px 15px;
            border-radius: 14px;
            background: linear-gradient(135deg, rgba(37, 99, 235, 0.14), rgba(30, 36, 48, 0.92));
            border: 1px solid rgba(59, 130, 246, 0.35);
            transition: opacity 0.25s ease, transform 0.25s ease;
        }
        .boot-loader-card.error {
            background: linear-gradient(135deg, rgba(239, 68, 68, 0.14), rgba(30, 36, 48, 0.95));
            border-color: rgba(239, 68, 68, 0.4);
        }
        .boot-loader-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            margin-bottom: 8px;
            font-size: 13px;
            font-weight: 700;
        }
        .boot-timer {
            font-size: 11.5px;
            font-weight: 600;
            color: var(--hint-color);
            font-variant-numeric: tabular-nums;
        }
        .boot-bar-track {
            width: 100%;
            height: 5px;
            border-radius: 4px;
            background: rgba(255, 255, 255, 0.09);
            overflow: hidden;
            margin-bottom: 10px;
        }
        .boot-bar-fill {
            height: 100%;
            width: 12%;
            border-radius: 4px;
            background: linear-gradient(90deg, #3b82f6, #10b981);
            transition: width 0.25s ease;
        }
        .boot-steps {
            display: flex;
            flex-direction: column;
            gap: 5px;
            font-size: 12px;
            color: var(--hint-color);
        }
        .boot-step {
            display: flex;
            align-items: center;
            gap: 7px;
        }
        .boot-step.done { color: #34d399; }
        .boot-step.err { color: #f87171; }
        .boot-slow-hint {
            margin-top: 8px;
            font-size: 11.5px;
            color: #fbbf24;
            display: none;
        }
        .boot-retry-btn {
            margin-top: 10px;
            width: 100%;
            padding: 8px 12px;
            border-radius: 10px;
            border: 1px solid rgba(59, 130, 246, 0.45);
            background: rgba(37, 99, 235, 0.22);
            color: #93c5fd;
            font-size: 12.5px;
            font-weight: 700;
            cursor: pointer;
            display: none;
        }

        .skeleton-card {
            background: var(--secondary-bg);
            border-radius: 14px;
            padding: 14px 15px;
            border: 1px solid var(--border-color);
        }
        .skeleton-line {
            height: 12px;
            border-radius: 6px;
            background: linear-gradient(90deg, rgba(255,255,255,0.05) 25%, rgba(255,255,255,0.11) 50%, rgba(255,255,255,0.05) 75%);
            background-size: 200% 100%;
            animation: skeletonShimmer 1.25s infinite linear;
        }
        @keyframes skeletonShimmer {
            0% { background-position: 200% 0; }
            100% { background-position: -200% 0; }
        }
        .torrent-progress-fill.error { background: var(--accent-red); }

        .torrent-footer {
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: 11.5px;
            color: var(--hint-color);
        }

        .torrent-err-msg {
            color: #f87171;
            font-size: 11px;
            margin-top: 6px;
            padding: 4px 8px;
            background: rgba(239, 68, 68, 0.1);
            border-radius: 6px;
        }

        /* RSS Feeds List */
        .rss-list {
            padding: 0 16px;
            display: flex;
            flex-direction: column;
            gap: 10px;
        }

        .rss-item-card {
            background: var(--secondary-bg);
            border-radius: 14px;
            padding: 13px 15px;
            border: 1px solid var(--border-color);
            display: flex;
            flex-direction: column;
            gap: 8px;
            transition: transform 0.1s ease;
        }

        .rss-item-title {
            font-size: 13px;
            font-weight: 600;
            line-height: 1.35;
            color: var(--text-color);
            word-break: break-word;
        }

        .rss-item-meta {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 6px;
            font-size: 11px;
            color: var(--hint-color);
        }

        .rss-tags-row {
            display: flex;
            align-items: center;
            gap: 6px;
            flex-wrap: wrap;
        }

        .rss-tag {
            background: rgba(139, 92, 246, 0.18);
            color: #a78bfa;
            padding: 2px 7px;
            border-radius: 6px;
            font-weight: 600;
            font-size: 10.5px;
            border: 1px solid rgba(139, 92, 246, 0.25);
        }

        .rss-tag-size {
            background: rgba(16, 185, 129, 0.16);
            color: #34d399;
            padding: 2px 7px;
            border-radius: 6px;
            font-weight: 600;
            font-size: 10.5px;
            border: 1px solid rgba(16, 185, 129, 0.25);
        }

        .btn-rss-dl {
            background: var(--accent-green);
            color: #ffffff;
            border: none;
            border-radius: 8px;
            padding: 6px 12px;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            display: flex;
            align-items: center;
            gap: 5px;
            transition: all 0.15s ease;
        }

        .btn-rss-dl:active {
            transform: scale(0.95);
        }

        .btn-rss-dl.downloading {
            background: var(--button-color);
            opacity: 0.8;
            cursor: wait;
        }

        .btn-rss-dl.downloaded {
            background: rgba(255, 255, 255, 0.12);
            color: var(--hint-color);
            cursor: default;
        }

        /* Floating Scroll-to-Top Button */
        .btn-scroll-top {
            position: fixed;
            bottom: 78px;
            right: 18px;
            width: 44px;
            height: 44px;
            border-radius: 50%;
            background: rgba(30, 36, 48, 0.95);
            backdrop-filter: blur(10px);
            -webkit-backdrop-filter: blur(10px);
            border: 1px solid rgba(255, 255, 255, 0.18);
            color: #fff;
            font-size: 18px;
            font-weight: bold;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            box-shadow: 0 6px 18px rgba(0, 0, 0, 0.45);
            z-index: 90;
            opacity: 0;
            pointer-events: none;
            transform: translateY(15px);
            transition: opacity 0.25s ease, transform 0.25s ease;
        }

        .btn-scroll-top.show {
            opacity: 1;
            pointer-events: auto;
            transform: translateY(0);
        }

        .btn-scroll-top:active {
            transform: scale(0.92);
        }

        /* Modais */
        .modal-overlay {
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, 0.65);
            backdrop-filter: blur(4px);
            z-index: 100;
            display: none;
            align-items: flex-end;
            justify-content: center;
        }

        .modal-sheet {
            background: var(--secondary-bg);
            width: 100%;
            max-width: 600px;
            border-radius: 20px 20px 0 0;
            padding: 20px 20px 32px;
            border-top: 1px solid var(--border-color);
            box-shadow: 0 -8px 30px rgba(0, 0, 0, 0.5);
            animation: slideUp 0.25s ease-out;
            max-height: 85vh;
            overflow-y: auto;
        }

        @keyframes slideUp {
            from { transform: translateY(100%); }
            to { transform: translateY(0); }
        }

        .modal-handle {
            width: 40px;
            height: 4px;
            background: rgba(255, 255, 255, 0.2);
            border-radius: 2px;
            margin: 0 auto 16px;
        }

        .modal-title {
            font-size: 16px;
            font-weight: 700;
            margin-bottom: 14px;
            line-height: 1.3;
        }

        .modal-detail-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 9px 0;
            border-bottom: 1px solid rgba(255, 255, 255, 0.05);
            font-size: 12.5px;
        }

        .modal-detail-label {
            color: var(--hint-color);
        }

        .modal-actions {
            margin-top: 18px;
            display: flex;
            flex-direction: column;
            gap: 10px;
        }

        .btn-modal {
            padding: 12px;
            border-radius: 12px;
            font-size: 13.5px;
            font-weight: 600;
            cursor: pointer;
            border: none;
            width: 100%;
            transition: all 0.15s ease;
        }

        .btn-modal:active {
            transform: scale(0.98);
        }

        .btn-modal-primary { background: var(--button-color); color: var(--button-text-color); }
        .btn-modal-danger { background: rgba(239, 68, 68, 0.15); color: #f87171; border: 1px solid rgba(239, 68, 68, 0.3); }
        .btn-modal-cancel { background: rgba(255, 255, 255, 0.08); color: var(--text-color); }

        .form-group {
            margin-bottom: 14px;
        }

        .form-label {
            display: block;
            font-size: 12.5px;
            font-weight: 600;
            margin-bottom: 6px;
            color: var(--text-color);
        }

        .form-input {
            width: 100%;
            background: var(--bg-color);
            border: 1px solid var(--border-color);
            color: var(--text-color);
            padding: 10px 14px;
            border-radius: 10px;
            font-size: 13px;
            outline: none;
        }

        /* Toast */
        #toast {
            position: fixed;
            bottom: 24px;
            left: 50%;
            transform: translateX(-50%) translateY(100px);
            background: rgba(17, 24, 39, 0.96);
            color: #fff;
            padding: 10px 20px;
            border-radius: 24px;
            font-size: 13px;
            font-weight: 500;
            z-index: 200;
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.5);
            border: 1px solid var(--border-color);
            transition: transform 0.3s cubic-bezier(0.18, 0.89, 0.32, 1.28);
            pointer-events: none;
            max-width: 90%;
            text-align: center;
        }

        #toast.show {
            transform: translateX(-50%) translateY(0);
        }

        /* Empty State */
        .empty-state {
            text-align: center;
            padding: 40px 20px;
            color: var(--hint-color);
        }

        .empty-icon {
            font-size: 40px;
            margin-bottom: 10px;
        }
    </style>
</head>
<body>

    <!-- STICKY CONTROLS AREA (SEMPRE ACESSÍVEL AO ROLAR) -->
    <div class="sticky-wrapper">
        <!-- Top Bar -->
        <div class="header-top">
            <div class="header-title">
                <span>🚀</span>
                <span>rTorrent WebApp</span>
            </div>
            <div class="header-actions">
                <div class="speed-badge">
                    <span class="speed-item speed-down">⬇ <span id="hdr-down">0 B/s</span></span>
                    <span class="speed-item speed-up">⬆ <span id="hdr-up">0 B/s</span></span>
                </div>
                <button class="btn-icon" id="btn-refresh" title="Atualizar">🔄</button>
                <button class="btn-primary" id="btn-open-add">➕ Add</button>
                <button class="btn-icon" id="btn-logout" title="Sair da Sessão" style="color: #f87171;">🚪</button>
            </div>
        </div>

        <!-- Mode Switcher (Torrents vs RSS Feeds) -->
        <div class="mode-switcher">
            <button class="mode-btn active" id="mode-torrents-btn">📥 Torrents (<span id="mode-cnt-torrents">0</span>)</button>
            <button class="mode-btn" id="mode-rss-btn">📡 Feeds RSS (<span id="mode-cnt-rss">0</span>)</button>
        </div>

        <!-- CONTROLES DE TORRENTS (BUSCA + FILTROS POR STATUS, TRACKER E ETIQUETA) -->
        <div id="torrents-controls">
            <!-- SEARCH BAR (TORRENTS) -->
            <div class="search-container" id="torrents-search-box">
                <input type="text" class="search-input" id="search-input" placeholder="🔍 Pesquisar por nome, etiqueta ou tracker...">
                <button class="search-clear" id="search-clear">✕</button>
            </div>

            <!-- SELETOR DE DIMENSÃO DE FILTRO (STATUS / TRACKERS / ETIQUETAS) -->
            <div class="filter-type-bar" id="torrents-filter-types">
                <button class="filter-type-btn active" data-type="status" id="ft-btn-status">
                    📊 Status <span class="filter-indicator" id="ind-status"></span>
                </button>
                <button class="filter-type-btn" data-type="tracker" id="ft-btn-tracker">
                    🌐 Trackers <span class="filter-indicator" id="ind-tracker"></span>
                </button>
                <button class="filter-type-btn" data-type="label" id="ft-btn-label">
                    🏷️ Etiquetas <span class="filter-indicator" id="ind-label"></span>
                </button>
                <button class="filter-clear-all" id="btn-clear-all-filters" style="display: none;" title="Limpar todos os filtros">
                    ✕ Limpar
                </button>
            </div>

            <!-- 1. ABAS DE STATUS -->
            <div class="tabs-scroll-wrap" id="wrap-pills-status">
                <button type="button" class="tabs-nav-arrow left" aria-label="Rolar para esquerda">‹</button>
                <div class="tabs-container filter-pills-row" id="pills-status">
                    <button class="tab-btn active" data-status="all">📋 Todos <span class="tab-badge" id="cnt-status-all">0</span></button>
                    <button class="tab-btn" data-status="downloading">📥 Baixando <span class="tab-badge" id="cnt-status-downloading">0</span></button>
                    <button class="tab-btn" data-status="completed">✅ Finalizado <span class="tab-badge" id="cnt-status-completed">0</span></button>
                    <button class="tab-btn" data-status="active">⚡ Ativos <span class="tab-badge" id="cnt-status-active">0</span></button>
                    <button class="tab-btn" data-status="inactive">💤 Inativos <span class="tab-badge" id="cnt-status-inactive">0</span></button>
                    <button class="tab-btn" data-status="error">⚠️ Erro <span class="tab-badge" id="cnt-status-error">0</span></button>
                </div>
                <button type="button" class="tabs-nav-arrow right" aria-label="Rolar para direita">›</button>
            </div>

            <!-- 2. ABAS DE TRACKERS (GERADAS DINAMICAMENTE) -->
            <div class="tabs-scroll-wrap" id="wrap-pills-tracker" style="display: none;">
                <button type="button" class="tabs-nav-arrow left" aria-label="Rolar para esquerda">‹</button>
                <div class="tabs-container filter-pills-row" id="pills-tracker"></div>
                <button type="button" class="tabs-nav-arrow right" aria-label="Rolar para direita">›</button>
            </div>

            <!-- 3. ABAS DE ETIQUETAS (GERADAS DINAMICAMENTE) -->
            <div class="tabs-scroll-wrap" id="wrap-pills-label" style="display: none;">
                <button type="button" class="tabs-nav-arrow left" aria-label="Rolar para esquerda">‹</button>
                <div class="tabs-container filter-pills-row" id="pills-label"></div>
                <button type="button" class="tabs-nav-arrow right" aria-label="Rolar para direita">›</button>
            </div>
        </div>

        <!-- SEARCH BAR (RSS) -->
        <div class="search-container" id="rss-search-box" style="display: none;">
            <input type="text" class="search-input" id="rss-search-input" placeholder="🔍 Pesquisar nos feeds RSS...">
            <button class="search-clear" id="rss-search-clear">✕</button>
        </div>

        <!-- RSS FEEDS SELECTOR TABS -->
        <div class="tabs-scroll-wrap" id="wrap-rss-tabs-bar" style="display: none;">
            <button type="button" class="tabs-nav-arrow left" aria-label="Rolar para esquerda">‹</button>
            <div class="tabs-container" id="rss-tabs-bar">
                <button class="tab-btn active" data-rss-feed="all">🌟 Todos os Feeds</button>
                <!-- feeds carregados dinamicamente -->
            </div>
            <button type="button" class="tabs-nav-arrow right" aria-label="Rolar para direita">›</button>
        </div>
    </div>

    <!-- SEÇÃO 1: TORRENTS VIEW -->
    <div id="view-torrents">
        <!-- Overview Card -->
        <div class="dashboard-card" id="dash-card">
            <div class="dash-row">
                <span style="font-weight: 600;">💾 Quota de Armazenamento (2 TB)</span>
                <span id="dash-pct" style="font-weight: 700; color: var(--accent-green);">0%</span>
            </div>
            <div class="progress-bar-container">
                <div class="progress-bar-fill" id="dash-bar" style="width: 0%;"></div>
            </div>
            <div class="dash-meta">
                <span id="dash-used">Usado: ...</span>
                <span id="dash-free">Livre: ...</span>
            </div>
            <div class="dash-meta" style="margin-top: 5px; padding-top: 5px; border-top: 1px solid rgba(255,255,255,0.05);">
                <span id="dash-port">Porta: ...</span>
                <span id="dash-uptime">Uptime: ...</span>
            </div>
        </div>

        <!-- Painel de Progresso Inicial -->
        <div class="boot-loader-card" id="boot-loader-card">
            <div class="boot-loader-top">
                <span id="boot-title">⚡ Carregando painel...</span>
                <span class="boot-timer" id="boot-timer">0.0s</span>
            </div>
            <div class="boot-bar-track">
                <div class="boot-bar-fill" id="boot-bar-fill"></div>
            </div>
            <div class="boot-steps">
                <div class="boot-step" id="boot-step-stats"><span>⏳</span><span>Conectando ao rTorrent (status e disco)...</span></div>
                <div class="boot-step" id="boot-step-torrents"><span>⏳</span><span>Buscando lista de torrents...</span></div>
                <div class="boot-step" id="boot-step-rss"><span>⏳</span><span>Carregando feeds RSS...</span></div>
            </div>
            <div class="boot-slow-hint" id="boot-slow-hint">⏳ A conexão está demorando mais que o normal, ainda aguardando resposta...</div>
            <button type="button" class="boot-retry-btn" id="boot-retry-btn">🔄 Tentar Novamente</button>
        </div>

        <!-- Lista de Torrents -->
        <div class="torrents-list" id="torrents-list">
            <div class="skeleton-card">
                <div class="skeleton-line" style="width: 78%; margin-bottom: 10px;"></div>
                <div class="skeleton-line" style="width: 42%; height: 9px; margin-bottom: 10px;"></div>
                <div class="skeleton-line" style="width: 100%; height: 6px;"></div>
            </div>
            <div class="skeleton-card">
                <div class="skeleton-line" style="width: 65%; margin-bottom: 10px;"></div>
                <div class="skeleton-line" style="width: 35%; height: 9px; margin-bottom: 10px;"></div>
                <div class="skeleton-line" style="width: 100%; height: 6px;"></div>
            </div>
            <div class="skeleton-card">
                <div class="skeleton-line" style="width: 84%; margin-bottom: 10px;"></div>
                <div class="skeleton-line" style="width: 48%; height: 9px; margin-bottom: 10px;"></div>
                <div class="skeleton-line" style="width: 100%; height: 6px;"></div>
            </div>
        </div>
    </div>

    <!-- SEÇÃO 2: FEEDS RSS VIEW -->
    <div id="view-rss" style="display: none;">
        <div style="display: flex; justify-content: space-between; align-items: center; padding: 12px 16px 8px;">
            <span style="font-size: 13px; font-weight: 600; color: var(--hint-color);" id="rss-status-txt">Feeds do ruTorrent</span>
            <button class="btn-primary" style="padding: 6px 12px; font-size: 12px;" id="btn-rss-refresh-live">🔄 Atualizar Feed</button>
        </div>

        <!-- Lista de Itens do RSS -->
        <div class="rss-list" id="rss-items-list">
            <div class="empty-state">
                <div class="empty-icon">⏳</div>
                <div>Carregando feeds RSS...</div>
            </div>
        </div>
    </div>

    <!-- Floating Scroll-to-Top Button -->
    <button class="btn-scroll-top" id="btn-scroll-top" title="Voltar ao topo">↑</button>

    <!-- Details Modal -->
    <div class="modal-overlay" id="modal-details">
        <div class="modal-sheet">
            <div class="modal-handle"></div>
            <div class="modal-title" id="md-name">Detalhes do Torrent</div>
            <div id="md-error-box" style="display:none;" class="torrent-err-msg"></div>
            
            <div class="modal-detail-row">
                <span class="modal-detail-label">Status</span>
                <span id="md-status"></span>
            </div>
            <div class="modal-detail-row">
                <span class="modal-detail-label">🏷️ Etiqueta</span>
                <div style="display: flex; align-items: center; gap: 8px;">
                    <span id="md-label" class="badge tag-label" style="display: none;"></span>
                    <span id="md-no-label" style="color: var(--hint-color); font-size: 12px;">Sem etiqueta</span>
                    <button class="btn-sm-action" id="md-btn-open-label" type="button">✏️ Alterar</button>
                </div>
            </div>
            <div class="modal-detail-row">
                <span class="modal-detail-label">🌐 Tracker</span>
                <span id="md-tracker" style="font-size: 11.5px; max-width: 60%; word-break: break-all; text-align: right; color: #60a5fa;"></span>
            </div>
            <div class="modal-detail-row">
                <span class="modal-detail-label">Tamanho / Baixado</span>
                <span id="md-size"></span>
            </div>
            <div class="modal-detail-row">
                <span class="modal-detail-label">Progresso</span>
                <span id="md-progress"></span>
            </div>
            <div class="modal-detail-row">
                <span class="modal-detail-label">Velocidade Atual</span>
                <span id="md-speed"></span>
            </div>
            <div class="modal-detail-row">
                <span class="modal-detail-label">Upload Total / Ratio</span>
                <span id="md-ratio"></span>
            </div>
            <div class="modal-detail-row">
                <span class="modal-detail-label">Pasta de Destino</span>
                <span id="md-path" style="font-family: monospace; font-size: 11px; max-width: 60%; word-break: break-all;"></span>
            </div>
            <div class="modal-detail-row">
                <span class="modal-detail-label">Info Hash</span>
                <span id="md-hash" style="font-family: monospace; font-size: 11px;"></span>
            </div>

            <div class="modal-actions">
                <button class="btn-modal btn-modal-primary" id="md-btn-toggle">⏸ Pausar / ▶ Iniciar</button>
                <button class="btn-modal btn-modal-danger" id="md-btn-delete">🗑 Excluir Torrent...</button>
                <button class="btn-modal btn-modal-cancel" onclick="closeModal('modal-details')">Fechar</button>
            </div>
        </div>
    </div>

    <!-- Add Torrent Modal -->
    <div class="modal-overlay" id="modal-add">
        <div class="modal-sheet">
            <div class="modal-handle"></div>
            <div class="modal-title">➕ Adicionar Torrent</div>
            
            <div class="form-group">
                <label class="form-label">🧲 Link Magnet</label>
                <textarea class="form-input" id="add-magnet-input" rows="3" placeholder="magnet:?xt=urn:btih:..."></textarea>
                <button class="btn-modal btn-modal-primary" style="margin-top: 8px;" id="btn-submit-magnet">Adicionar Link Magnet</button>
            </div>

            <div style="text-align: center; color: var(--hint-color); margin: 16px 0; font-size: 12px; font-weight: 600;">— OU —</div>

            <div class="form-group">
                <label class="form-label">📁 Arquivo .torrent</label>
                <input type="file" id="add-file-input" accept=".torrent" class="form-input">
                <button class="btn-modal btn-modal-primary" style="margin-top: 8px;" id="btn-submit-file">Fazer Upload do .torrent</button>
            </div>

            <button class="btn-modal btn-modal-cancel" onclick="closeModal('modal-add')">Cancelar</button>
        </div>
    </div>

    <!-- Delete Confirmation Modal -->
    <div class="modal-overlay" id="modal-delete">
        <div class="modal-sheet">
            <div class="modal-handle"></div>
            <div class="modal-title" style="color: #f87171;">⚠️ Confirmação de Exclusão</div>
            <p id="del-name" style="font-size: 13px; line-height: 1.4; margin-bottom: 16px;"></p>
            
            <div class="modal-actions">
                <button class="btn-modal btn-modal-cancel" id="btn-del-torrent-only">🗑 Apenas da lista (Manter arquivos)</button>
                <button class="btn-modal btn-modal-danger" id="btn-del-torrent-data">💥 Apagar Torrent + EXCLUIR Arquivos do Disco</button>
                <button class="btn-modal btn-modal-cancel" onclick="closeModal('modal-delete')">Cancelar</button>
            </div>
        </div>
    </div>

    <!-- Modal de Gerenciamento de Etiqueta de um Torrent -->
    <div class="modal-overlay" id="modal-label">
        <div class="modal-sheet">
            <div class="modal-handle"></div>
            <div class="modal-title">🏷️ Gerenciar Etiqueta</div>
            <div id="ml-torrent-name" style="font-size: 12px; color: var(--hint-color); margin-bottom: 14px; word-break: break-all; max-height: 48px; overflow: hidden;"></div>

            <div class="form-group">
                <label class="form-label">Escolher Etiqueta Existente:</label>
                <div id="ml-existing-labels" style="display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 12px; max-height: 140px; overflow-y: auto;"></div>
                <button class="btn-modal btn-modal-danger" id="ml-btn-remove" style="margin-bottom: 14px; padding: 7px 12px; font-size: 12px;">❌ Remover Etiqueta deste Torrent</button>
            </div>

            <div class="form-group" style="border-top: 1px solid var(--border-color); padding-top: 12px;">
                <label class="form-label">Ou Criar e Atribuir Nova Etiqueta:</label>
                <div style="display: flex; gap: 8px;">
                    <input type="text" class="form-input" id="ml-input-new" placeholder="Ex: Filmes 4K, Seriados..." style="flex: 1;">
                    <button class="btn-primary" id="ml-btn-save-new" style="white-space: nowrap; padding: 0 16px;">Salvar</button>
                </div>
            </div>

            <button class="btn-modal btn-modal-cancel" onclick="closeModal('modal-label')" style="margin-top: 10px;">Fechar</button>
        </div>
    </div>

    <!-- Modal de Criar Nova Etiqueta (Barra de Filtros) -->
    <div class="modal-overlay" id="modal-create-label">
        <div class="modal-sheet">
            <div class="modal-handle"></div>
            <div class="modal-title">🏷️ Criar Nova Etiqueta</div>
            
            <div class="form-group">
                <label class="form-label">Nome da Etiqueta:</label>
                <input type="text" class="form-input" id="mcl-input-name" placeholder="Ex: Filmes, Séries, Kodi, Anime...">
            </div>

            <div class="modal-actions">
                <button class="btn-modal btn-modal-primary" id="mcl-btn-create">Criar Etiqueta</button>
                <button class="btn-modal btn-modal-cancel" onclick="closeModal('modal-create-label')">Cancelar</button>
            </div>
        </div>
    </div>

    <!-- Toast Notification -->
    <div id="toast"></div>

    <script>
        // Inicialização do Telegram WebApp SDK (resiliente ao carregamento async)
        function getTg() {
            return window.Telegram?.WebApp || null;
        }
        function initTelegramSdk() {
            const tgApp = getTg();
            if (tgApp) {
                tgApp.ready();
                tgApp.expand();
            }
        }
        initTelegramSdk();

        let currentMode = 'torrents'; // 'torrents' ou 'rss'
        let currentFilterStatus = 'all';
        let currentFilterTracker = 'all';
        let currentFilterLabel = 'all';
        let activeFilterDimension = 'status'; // 'status', 'tracker', 'label'
        let currentSearch = '';
        let allTorrents = [];
        let allTrackersMap = {};
        let allLabelsMap = {};
        let customLabels = new Set(JSON.parse(localStorage.getItem('rt_custom_labels') || '[]'));
        let selectedTorrent = null;
        let autoRefreshInterval = null;
        let isFetchingStats = false;
        let isFetchingTorrents = false;

        // Estado do RSS
        let rssFeeds = [];
        let currentRssFeed = 'all';
        let currentRssSearch = '';
        let rssItems = [];
        let downloadedLinks = new Set();

        // API Helper — usa a sessão HTTP autenticada, envia initData se disponível e aplica timeout
        async function api(action, method = 'GET', data = null, isFormData = false, showErrorToast = true, timeoutMs = 18000) {
            let url = `api.php?action=${action}`;
            const controller = new AbortController();
            const timerId = setTimeout(() => controller.abort(), timeoutMs);
            let options = { method, signal: controller.signal };

            const tgApp = getTg();
            if (tgApp?.initData) {
                url += `&init_data=${encodeURIComponent(tgApp.initData)}`;
            }

            if (method === 'POST') {
                if (isFormData) {
                    options.body = data;
                } else {
                    options.headers = { 'Content-Type': 'application/x-www-form-urlencoded' };
                    options.body = new URLSearchParams(data).toString();
                }
            }

            try {
                const res = await fetch(url, options);
                if (res.status === 403 || res.status === 401) {
                    window.location.reload();
                    return;
                }
                const json = await res.json();
                if (!json.ok) throw new Error(json.error || 'Erro na requisição');
                return json;
            } catch (err) {
                const isTimeout = err && err.name === 'AbortError';
                const finalErr = isTimeout ? new Error(`Tempo esgotado (${Math.round(timeoutMs / 1000)}s)`) : err;
                if (showErrorToast) {
                    showToast(`❌ ${finalErr.message}`);
                } else {
                    console.warn(`[API ${action}]`, finalErr.message);
                }
                throw finalErr;
            } finally {
                clearTimeout(timerId);
            }
        }

        // Haptic Feedback
        function haptic(type = 'light') {
            getTg()?.HapticFeedback?.impactOccurred(type);
        }

        // Toast Helper
        function showToast(msg) {
            const toast = document.getElementById('toast');
            toast.textContent = msg;
            toast.classList.add('show');
            setTimeout(() => toast.classList.remove('show'), 3200);
        }

        // Modal Helpers
        function openModal(id) {
            document.getElementById(id).style.display = 'flex';
            haptic('medium');
        }
        function closeModal(id) {
            document.getElementById(id).style.display = 'none';
        }

        // Helper para formatar o nome curto de exibição do Tracker
        function formatTrackerShort(host) {
            if (!host) return 'Sem Tracker';
            if (host.includes('bj-share')) return 'BJ-Share';
            if (host.includes('amigos-share')) return 'Amigos Share';
            if (host.includes('brsociety')) return 'BRSociety';
            if (host.includes('passthepopcorn')) return 'PassThePopcorn';
            if (host.includes('empirehost')) return 'EmpireHost';
            if (host.includes('stackoverflow')) return 'StackOverflow';
            if (host.includes('bgp.technology')) return 'BGP Tech';
            return host.replace(/^(www\.|tracker\.)/i, '');
        }

        // Atualiza os badges de contagem do Status
        function updateStatusBadges() {
            let counts = { all: allTorrents.length, downloading: 0, completed: 0, active: 0, inactive: 0, error: 0 };
            allTorrents.forEach(t => {
                if (t.is_error) counts.error++;
                if (!t.complete) counts.downloading++;
                if (t.complete) counts.completed++;
                if (t.has_traffic) counts.active++;
                if (!t.has_traffic) counts.inactive++;
            });

            for (const [k, v] of Object.entries(counts)) {
                const el = document.getElementById(`cnt-status-${k}`);
                if (el) el.textContent = v;
            }
            updateScrollArrows(document.getElementById('pills-status'));
        }

        // Renderiza as pílulas de filtro por Tracker
        function renderTrackerPills() {
            const container = document.getElementById('pills-tracker');
            if (!container) return;

            const trackerCounts = {};
            allTorrents.forEach(t => {
                if (t.trackers && t.trackers.length) {
                    t.trackers.forEach(tr => {
                        trackerCounts[tr] = (trackerCounts[tr] || 0) + 1;
                    });
                }
            });

            const sortedTrackers = Object.keys(trackerCounts).sort((a, b) => trackerCounts[b] - trackerCounts[a]);

            let html = `
                <button class="tab-btn ${currentFilterTracker === 'all' ? 'active' : ''}" data-tracker="all">
                    🌐 Todos <span class="tab-badge">${allTorrents.length}</span>
                </button>
            `;

            sortedTrackers.forEach(host => {
                const count = trackerCounts[host];
                const shortName = formatTrackerShort(host);
                const isActive = currentFilterTracker === host ? 'active' : '';
                html += `
                    <button class="tab-btn ${isActive}" data-tracker="${escapeHtml(host)}" title="${escapeHtml(host)}">
                        🌐 ${escapeHtml(shortName)} <span class="tab-badge">${count}</span>
                    </button>
                `;
            });

            const prevScroll = container.scrollLeft;
            container.innerHTML = html;
            container.scrollLeft = prevScroll;

            container.querySelectorAll('.tab-btn').forEach(btn => {
                btn.addEventListener('click', () => {
                    haptic('light');
                    currentFilterTracker = btn.dataset.tracker;
                    updateFilterIndicators();
                    renderTrackerPills();
                    renderTorrents();
                });
            });

            updateScrollArrows(container);
        }

        // Renderiza as pílulas de filtro por Etiqueta
        function renderLabelPills() {
            const container = document.getElementById('pills-label');
            if (!container) return;

            const labelCounts = {};
            let noneCount = 0;
            allTorrents.forEach(t => {
                if (!t.label || t.label.trim() === '') {
                    noneCount++;
                } else {
                    labelCounts[t.label] = (labelCounts[t.label] || 0) + 1;
                }
            });

            customLabels.forEach(cl => {
                if (!labelCounts[cl]) labelCounts[cl] = 0;
            });

            const sortedLabels = Object.keys(labelCounts).sort((a, b) => labelCounts[b] - labelCounts[a] || a.localeCompare(b));

            let html = `
                <button class="tab-btn ${currentFilterLabel === 'all' ? 'active' : ''}" data-label="all">
                    🏷️ Todas <span class="tab-badge">${allTorrents.length}</span>
                </button>
                <button class="tab-btn ${currentFilterLabel === '__none__' ? 'active' : ''}" data-label="__none__">
                    ⚪ Sem Etiqueta <span class="tab-badge">${noneCount}</span>
                </button>
            `;

            sortedLabels.forEach(lbl => {
                const count = labelCounts[lbl];
                const isActive = currentFilterLabel === lbl ? 'active' : '';
                html += `
                    <button class="tab-btn ${isActive}" data-label="${escapeHtml(lbl)}">
                        🏷️ ${escapeHtml(lbl)} <span class="tab-badge">${count}</span>
                    </button>
                `;
            });

            html += `
                <button class="tab-btn" id="btn-create-label-pill" style="border-style: dashed; border-color: var(--button-color); color: var(--button-color);">
                    ➕ Nova Etiqueta
                </button>
            `;

            const prevScroll = container.scrollLeft;
            container.innerHTML = html;
            container.scrollLeft = prevScroll;

            container.querySelectorAll('.tab-btn[data-label]').forEach(btn => {
                btn.addEventListener('click', () => {
                    haptic('light');
                    currentFilterLabel = btn.dataset.label;
                    updateFilterIndicators();
                    renderLabelPills();
                    renderTorrents();
                });
            });

            const btnNew = document.getElementById('btn-create-label-pill');
            if (btnNew) {
                btnNew.addEventListener('click', () => {
                    haptic('medium');
                    document.getElementById('mcl-input-name').value = '';
                    openModal('modal-create-label');
                });
            }

            updateScrollArrows(container);
        }

        // Atualiza os pontinhos indicadores de filtro ativo e o botão de limpar
        function updateFilterIndicators() {
            const indStatus = document.getElementById('ind-status');
            const indTracker = document.getElementById('ind-tracker');
            const indLabel = document.getElementById('ind-label');
            const btnClear = document.getElementById('btn-clear-all-filters');

            if (indStatus) {
                if (currentFilterStatus !== 'all') indStatus.classList.add('show');
                else indStatus.classList.remove('show');
            }

            if (indTracker) {
                if (currentFilterTracker !== 'all') indTracker.classList.add('show');
                else indTracker.classList.remove('show');
            }

            if (indLabel) {
                if (currentFilterLabel !== 'all') indLabel.classList.add('show');
                else indLabel.classList.remove('show');
            }

            const hasActiveFilter = (currentFilterStatus !== 'all' || currentFilterTracker !== 'all' || currentFilterLabel !== 'all' || currentSearch !== '');
            if (btnClear) {
                btnClear.style.display = hasActiveFilter ? 'inline-block' : 'none';
            }
        }

        // Redefine todos os filtros para 'Todos'
        function clearAllFilters() {
            haptic('light');
            currentFilterStatus = 'all';
            currentFilterTracker = 'all';
            currentFilterLabel = 'all';
            currentSearch = '';

            const searchInput = document.getElementById('search-input');
            if (searchInput) searchInput.value = '';
            const searchClear = document.getElementById('search-clear');
            if (searchClear) searchClear.style.display = 'none';

            document.querySelectorAll('#pills-status .tab-btn').forEach(btn => {
                if (btn.dataset.status === 'all') btn.classList.add('active');
                else btn.classList.remove('active');
            });

            updateFilterIndicators();
            renderTrackerPills();
            renderLabelPills();
            renderTorrents();
            showToast('🔄 Filtros redefinidos');
        }

        // Filtra a lista de torrents na memória
        function getFilteredTorrents() {
            return allTorrents.filter(t => {
                // 1. Filtro de Status
                if (currentFilterStatus !== 'all') {
                    if (currentFilterStatus === 'downloading' && t.complete) return false;
                    if (currentFilterStatus === 'completed' && !t.complete) return false;
                    if (currentFilterStatus === 'active' && !t.has_traffic) return false;
                    if (currentFilterStatus === 'inactive' && t.has_traffic) return false;
                    if (currentFilterStatus === 'error' && !t.is_error) return false;
                }

                // 2. Filtro de Tracker
                if (currentFilterTracker !== 'all') {
                    if (!t.trackers || !t.trackers.includes(currentFilterTracker)) return false;
                }

                // 3. Filtro de Etiqueta
                if (currentFilterLabel !== 'all') {
                    if (currentFilterLabel === '__none__') {
                        if (t.label && t.label.trim() !== '') return false;
                    } else {
                        if (!t.label || t.label.toLowerCase() !== currentFilterLabel.toLowerCase()) return false;
                    }
                }

                // 4. Filtro de Busca
                if (currentSearch) {
                    const q = currentSearch.toLowerCase();
                    const nameMatch = (t.name || '').toLowerCase().includes(q);
                    const hashMatch = (t.hash || '').toLowerCase().includes(q);
                    const labelMatch = (t.label || '').toLowerCase().includes(q);
                    const trackerMatch = (t.primary_tracker || '').toLowerCase().includes(q) || (t.tracker_short || '').toLowerCase().includes(q);
                    if (!nameMatch && !hashMatch && !labelMatch && !trackerMatch) return false;
                }

                return true;
            });
        }

        // Controle visual do carregamento inicial por etapas
        const BootProgress = {
            startedAt: Date.now(),
            timerHandle: null,
            active: true,
            steps: { stats: 'pending', torrents: 'pending', rss: 'pending' },
            start() {
                const card = document.getElementById('boot-loader-card');
                if (!card) return;
                this.active = true;
                this.startedAt = Date.now();
                this.steps = { stats: 'pending', torrents: 'pending', rss: 'pending' };
                card.style.display = 'block';
                card.style.opacity = '1';
                card.classList.remove('error');
                document.getElementById('boot-title').textContent = '⚡ Carregando painel...';
                document.getElementById('boot-slow-hint').style.display = 'none';
                document.getElementById('boot-retry-btn').style.display = 'none';
                this.setStep('stats', 'pending', 'Conectando ao rTorrent (status e disco)...');
                this.setStep('torrents', 'pending', 'Buscando lista de torrents...');
                this.setStep('rss', 'pending', 'Carregando feeds RSS...');

                clearInterval(this.timerHandle);
                this.timerHandle = setInterval(() => {
                    const sec = (Date.now() - this.startedAt) / 1000;
                    const timerEl = document.getElementById('boot-timer');
                    if (timerEl) timerEl.textContent = `${sec.toFixed(1)}s`;
                    if (sec >= 5.0 && this.active) {
                        const slowEl = document.getElementById('boot-slow-hint');
                        if (slowEl) slowEl.style.display = 'block';
                    }
                }, 100);
            },
            setStep(key, state, text) {
                if (!this.active) return;
                this.steps[key] = state;
                const el = document.getElementById(`boot-step-${key}`);
                if (el) {
                    el.className = 'boot-step' + (state === 'done' ? ' done' : state === 'error' ? ' err' : '');
                    const icon = state === 'done' ? '✅' : state === 'error' ? '❌' : '⏳';
                    el.innerHTML = `<span>${icon}</span><span>${escapeHtml(text)}</span>`;
                }
                const vals = Object.values(this.steps);
                const finishedCount = vals.filter(s => s !== 'pending').length;
                const pct = Math.max(12, Math.round((finishedCount / vals.length) * 100));
                const fillEl = document.getElementById('boot-bar-fill');
                if (fillEl) fillEl.style.width = `${pct}%`;

                if (finishedCount === vals.length) {
                    clearInterval(this.timerHandle);
                    const hasError = vals.includes('error');
                    const card = document.getElementById('boot-loader-card');
                    const slowEl = document.getElementById('boot-slow-hint');
                    if (slowEl) slowEl.style.display = 'none';
                    if (hasError) {
                        if (card) card.classList.add('error');
                        document.getElementById('boot-title').textContent = '⚠️ Falha ao carregar parte dos dados';
                        document.getElementById('boot-retry-btn').style.display = 'block';
                    } else {
                        document.getElementById('boot-title').textContent = '✅ Painel pronto!';
                        this.active = false;
                        setTimeout(() => {
                            if (card) {
                                card.style.opacity = '0';
                                setTimeout(() => { card.style.display = 'none'; }, 260);
                            }
                        }, 450);
                    }
                }
            }
        };

        // Carrega Status Geral
        async function loadStats(silent = false) {
            if (isFetchingStats) return;
            isFetchingStats = true;
            try {
                const data = await api('stats', 'GET', null, false, !silent);
                if (!data) return;
                document.getElementById('hdr-down').textContent = data.down_rate_str;
                document.getElementById('hdr-up').textContent = data.up_rate_str;
                
                // Quota
                const disk = data.disk;
                document.getElementById('dash-pct').textContent = `${disk.percent.toFixed(1)}%`;
                document.getElementById('dash-bar').style.width = `${Math.min(100, disk.percent)}%`;
                document.getElementById('dash-used').textContent = `Usado: ${disk.used_str}`;
                document.getElementById('dash-free').textContent = `Livre: ${disk.free_str}`;
                
                // Meta
                const portStatus = data.port_open ? '🟢 Aberta' : '🔴 Fechada';
                document.getElementById('dash-port').textContent = `Porta: ${data.listen_port} (${portStatus})`;
                document.getElementById('dash-uptime').textContent = `Uptime: ${data.rtorrent_uptime}`;

                // Badges do Header
                document.getElementById('mode-cnt-torrents').textContent = data.counts.all || 0;
                BootProgress.setStep('stats', 'done', `Status e disco carregados (${data.counts.all || 0} torrents)`);
            } catch (e) {
                console.error(e);
                BootProgress.setStep('stats', 'error', `Status: ${e.message || 'erro de conexão'}`);
            } finally {
                isFetchingStats = false;
            }
        }

        // Carrega Lista de Torrents (preservando posição de rolagem)
        async function loadTorrents(showLoader = false, silent = false) {
            if (isFetchingTorrents) return;
            isFetchingTorrents = true;
            const listEl = document.getElementById('torrents-list');
            if (showLoader && !allTorrents.length && !BootProgress.active) {
                listEl.innerHTML = `<div class="empty-state"><div class="empty-icon">⏳</div><div>Carregando torrents...</div></div>`;
            }

            try {
                const data = await api('torrents', 'GET', null, false, !silent);
                if (!data) return;
                allTorrents = data.torrents || [];
                allTrackersMap = data.all_trackers || {};
                allLabelsMap = data.all_labels || {};
                
                updateStatusBadges();
                renderTrackerPills();
                renderLabelPills();
                updateFilterIndicators();
                renderTorrents();
                BootProgress.setStep('torrents', 'done', `${allTorrents.length} torrents carregados`);
            } catch (e) {
                BootProgress.setStep('torrents', 'error', `Torrents: ${e.message || 'erro de conexão'}`);
                if (showLoader && !allTorrents.length) {
                    listEl.innerHTML = `<div class="empty-state"><div class="empty-icon">⚠️</div><div>Erro ao carregar torrents: ${escapeHtml(e.message || 'falha de rede')}</div></div>`;
                }
            } finally {
                isFetchingTorrents = false;
            }
        }

        // Renderiza a lista de Torrents sem destruir a rolagem do usuário
        function renderTorrents() {
            const listEl = document.getElementById('torrents-list');
            const filtered = getFilteredTorrents();

            if (!filtered.length) {
                listEl.innerHTML = `<div class="empty-state"><div class="empty-icon">🍃</div><div>Nenhum torrent encontrado com os filtros selecionados.</div></div>`;
                return;
            }

            let html = '';
            filtered.forEach(t => {
                const badgeClass = `badge-${t.status_key}`;
                const fillClass = t.is_error ? 'error' : (t.complete ? 'done' : '');
                
                let speedText = '';
                if (t.has_traffic) {
                    speedText = `⬇ ${t.down_rate_str} | ⬆ ${t.up_rate_str}`;
                } else if (!t.complete) {
                    speedText = `Baixando (${t.progress}%)`;
                } else {
                    speedText = `Ratio: ${t.ratio.toFixed(2)}`;
                }

                html += `
                    <div class="torrent-card" onclick="openDetails('${t.hash}')">
                        <div class="torrent-header">
                            <div class="torrent-name">${escapeHtml(t.name)}</div>
                            <span class="badge ${badgeClass}">${t.status_icon} ${t.status_text}</span>
                        </div>
                        <div class="torrent-tags">
                            ${t.label ? `<span class="tag-badge tag-label">🏷️ ${escapeHtml(t.label)}</span>` : ''}
                            ${t.tracker_short ? `<span class="tag-badge tag-tracker">🌐 ${escapeHtml(t.tracker_short)}</span>` : ''}
                        </div>
                        <div class="torrent-progress-bar">
                            <div class="torrent-progress-fill ${fillClass}" style="width: ${t.progress}%;"></div>
                        </div>
                        <div class="torrent-footer">
                            <span>📦 ${t.size_str} (${t.progress}%)</span>
                            <span>⚡ ${speedText}</span>
                        </div>
                        ${t.is_error ? `<div class="torrent-err-msg">⚠️ ${escapeHtml(t.message || 'Erro desconhecido')}</div>` : ''}
                    </div>
                `;
            });
            listEl.innerHTML = html;
        }

        const HTML_ESCAPE_MAP = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
        function escapeHtml(text) {
            if (!text) return '';
            return String(text).replace(/[&<>"']/g, ch => HTML_ESCAPE_MAP[ch]);
        }

        // Detalhes do Torrent
        function openDetails(hash) {
            const t = allTorrents.find(x => x.hash === hash);
            if (!t) return;
            selectedTorrent = t;

            document.getElementById('md-name').textContent = t.name;
            document.getElementById('md-status').innerHTML = `<span class="badge badge-${t.status_key}">${t.status_icon} ${t.status_text}</span>`;
            
            // Etiqueta
            const mdLabel = document.getElementById('md-label');
            const mdNoLabel = document.getElementById('md-no-label');
            if (t.label && t.label.trim() !== '') {
                mdLabel.textContent = `🏷️ ${t.label}`;
                mdLabel.style.display = 'inline-block';
                mdNoLabel.style.display = 'none';
            } else {
                mdLabel.style.display = 'none';
                mdNoLabel.style.display = 'inline-block';
            }

            // Tracker
            document.getElementById('md-tracker').textContent = t.primary_tracker ? `${t.tracker_short} (${t.primary_tracker})` : 'Nenhum';

            document.getElementById('md-size').textContent = `${t.size_str} (Baixado: ${t.completed_str})`;
            document.getElementById('md-progress').textContent = `${t.progress}%`;
            document.getElementById('md-speed').textContent = `⬇ ${t.down_rate_str}  |  ⬆ ${t.up_rate_str}`;
            document.getElementById('md-ratio').textContent = `${t.up_total_str} (Ratio: ${t.ratio.toFixed(2)})`;
            document.getElementById('md-path').textContent = t.base_path || 'Diretório padrão';
            document.getElementById('md-hash').textContent = t.hash;

            const errBox = document.getElementById('md-error-box');
            if (t.is_error) {
                errBox.style.display = 'block';
                errBox.textContent = `Erro: ${t.message}`;
            } else {
                errBox.style.display = 'none';
            }

            const btnToggle = document.getElementById('md-btn-toggle');
            btnToggle.textContent = t.is_active ? '⏸ Pausar Torrent' : '▶ Iniciar Torrent';

            openModal('modal-details');
        }

        // Abre o gerenciador de etiqueta para o torrent atualmente selecionado
        function openLabelManager() {
            if (!selectedTorrent) return;
            document.getElementById('ml-torrent-name').textContent = selectedTorrent.name;
            document.getElementById('ml-input-new').value = '';

            const container = document.getElementById('ml-existing-labels');
            const allKnownLabels = new Set();
            allTorrents.forEach(t => { if (t.label) allKnownLabels.add(t.label); });
            customLabels.forEach(cl => allKnownLabels.add(cl));

            if (!allKnownLabels.size) {
                container.innerHTML = `<span style="color: var(--hint-color); font-size: 12px;">Nenhuma etiqueta cadastrada ainda.</span>`;
            } else {
                let chipsHtml = '';
                allKnownLabels.forEach(lbl => {
                    const isCurrent = (selectedTorrent.label === lbl);
                    chipsHtml += `
                        <button class="label-chip ${isCurrent ? 'active' : ''}" data-label="${escapeHtml(lbl)}">
                            🏷️ ${escapeHtml(lbl)} ${isCurrent ? '✓' : ''}
                        </button>
                    `;
                });
                container.innerHTML = chipsHtml;

                container.querySelectorAll('.label-chip').forEach(chip => {
                    chip.addEventListener('click', async () => {
                        const targetLabel = chip.dataset.label;
                        await assignLabelToTorrent(selectedTorrent.hash, targetLabel);
                    });
                });
            }

            document.getElementById('ml-btn-remove').style.display = selectedTorrent.label ? 'block' : 'none';
            openModal('modal-label');
        }

        // Atribui ou remove etiqueta de um torrent
        async function assignLabelToTorrent(hash, label) {
            haptic('medium');
            try {
                const res = await api('set_label', 'POST', { hash, label });
                const t = allTorrents.find(x => x.hash === hash);
                if (t) t.label = label;
                if (selectedTorrent && selectedTorrent.hash === hash) {
                    selectedTorrent.label = label;
                    const mdLabel = document.getElementById('md-label');
                    const mdNoLabel = document.getElementById('md-no-label');
                    if (label) {
                        mdLabel.textContent = `🏷️ ${label}`;
                        mdLabel.style.display = 'inline-block';
                        mdNoLabel.style.display = 'none';
                    } else {
                        mdLabel.style.display = 'none';
                        mdNoLabel.style.display = 'inline-block';
                    }
                }
                if (label) {
                    customLabels.add(label);
                    localStorage.setItem('rt_custom_labels', JSON.stringify([...customLabels]));
                }
                renderLabelPills();
                renderTorrents();
                closeModal('modal-label');
                showToast(res.message || 'Etiqueta atualizada!');
            } catch (err) {}
        }

        // ==========================================
        // SEÇÃO DE FEEDS RSS
        // ==========================================

        async function loadRssFeeds() {
            try {
                const data = await api('rss_feeds', 'GET', null, false, false);
                if (!data) return;
                rssFeeds = data.feeds || [];
                document.getElementById('mode-cnt-rss').textContent = rssFeeds.reduce((acc, f) => acc + (f.count || 0), 0);
                renderRssTabs();
                BootProgress.setStep('rss', 'done', `${rssFeeds.length} feeds RSS carregados`);
            } catch (e) {
                console.error("Erro ao carregar feeds RSS:", e);
                BootProgress.setStep('rss', 'error', `RSS: ${e.message || 'erro ao carregar'}`);
            }
        }

        function renderRssTabs() {
            const container = document.getElementById('rss-tabs-bar');
            let totalItems = 0;
            let tabsHtml = `<button class="tab-btn ${currentRssFeed === 'all' ? 'active' : ''}" data-rss-feed="all">🌟 Todos os Feeds</button>`;
            
            rssFeeds.forEach(f => {
                totalItems += f.count;
                const isActive = currentRssFeed === f.hash ? 'active' : '';
                tabsHtml += `<button class="tab-btn ${isActive}" data-rss-feed="${f.hash}">${escapeHtml(f.label)} <span class="tab-badge">${f.count}</span></button>`;
            });

            const prevScroll = container.scrollLeft;
            container.innerHTML = tabsHtml;
            container.scrollLeft = prevScroll;

            // Ativa eventos das abas do RSS
            container.querySelectorAll('.tab-btn').forEach(btn => {
                btn.addEventListener('click', () => {
                    container.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
                    btn.classList.add('active');
                    currentRssFeed = btn.dataset.rssFeed;
                    haptic('light');
                    loadRssItems(true);
                });
            });

            updateScrollArrows(container);
        }

        async function loadRssItems(showLoader = false) {
            const listEl = document.getElementById('rss-items-list');
            if (showLoader) {
                listEl.innerHTML = `<div class="empty-state"><div class="empty-icon">⏳</div><div>Carregando itens do feed...</div></div>`;
            }

            try {
                const data = await api(`rss_items&feed=${encodeURIComponent(currentRssFeed)}&search=${encodeURIComponent(currentRssSearch)}`);
                if (!data) return;
                rssItems = data.items || [];
                renderRssItems();
            } catch (e) {
                listEl.innerHTML = `<div class="empty-state"><div class="empty-icon">⚠️</div><div>Erro ao carregar itens do RSS.</div></div>`;
            }
        }

        function renderRssItems() {
            const listEl = document.getElementById('rss-items-list');
            if (!rssItems.length) {
                listEl.innerHTML = `<div class="empty-state"><div class="empty-icon">📡</div><div>Nenhum torrent encontrado neste feed RSS.</div></div>`;
                return;
            }

            let html = '';
            rssItems.forEach(it => {
                const isDownloaded = downloadedLinks.has(it.link);
                const btnText = isDownloaded ? '✅ Baixado' : '📥 Baixar';
                const btnClass = isDownloaded ? 'btn-rss-dl downloaded' : 'btn-rss-dl';
                const btnDisabled = isDownloaded ? 'disabled' : '';

                html += `
                    <div class="rss-item-card">
                        <div class="rss-item-title">${escapeHtml(it.title)}</div>
                        <div class="rss-item-meta">
                            <div class="rss-tags-row">
                                <span class="rss-tag">${escapeHtml(it.feed_label)}</span>
                                ${it.size_str ? `<span class="rss-tag-size">📦 ${escapeHtml(it.size_str)}</span>` : ''}
                                ${it.date_str ? `<span>🗓 ${escapeHtml(it.date_str)}</span>` : ''}
                            </div>
                            <button class="${btnClass}" id="btn-dl-${it.id}" ${btnDisabled} onclick="downloadRssItem('${it.id}', '${encodeURIComponent(it.link)}', '${encodeURIComponent(it.title)}')">
                                ${btnText}
                            </button>
                        </div>
                    </div>
                `;
            });
            listEl.innerHTML = html;
        }

        // Ação de Baixar Torrent do Feed
        async function downloadRssItem(id, encodedLink, encodedTitle) {
            const link = decodeURIComponent(encodedLink);
            const title = decodeURIComponent(encodedTitle);
            const btn = document.getElementById(`btn-dl-${id}`);
            
            if (btn) {
                btn.textContent = '⏳ Baixando...';
                btn.classList.add('downloading');
                btn.disabled = true;
            }
            haptic('medium');

            try {
                const res = await api('rss_download', 'POST', { link, title });
                showToast(`✅ ${res.message}`);
                downloadedLinks.add(link);
                if (btn) {
                    btn.textContent = '✅ Adicionado';
                    btn.classList.remove('downloading');
                    btn.classList.add('downloaded');
                }
                haptic('heavy');
                loadStats();
            } catch (err) {
                if (btn) {
                    btn.textContent = '📥 Baixar';
                    btn.classList.remove('downloading');
                    btn.disabled = false;
                }
            }
        }

        // ==========================================
        // NAVEGAÇÃO HORIZONTAL PARA DESKTOP (SETAS, RODA DO MOUSE E DRAG)
        // ==========================================
        function updateScrollArrows(container) {
            if (!container) return;
            const wrap = container.closest('.tabs-scroll-wrap');
            if (!wrap) return;
            const leftBtn = wrap.querySelector('.tabs-nav-arrow.left');
            const rightBtn = wrap.querySelector('.tabs-nav-arrow.right');
            if (!leftBtn || !rightBtn) return;

            const maxScroll = container.scrollWidth - container.clientWidth;
            if (maxScroll <= 4) {
                leftBtn.classList.remove('visible');
                rightBtn.classList.remove('visible');
                return;
            }
            leftBtn.classList.toggle('visible', container.scrollLeft > 4);
            rightBtn.classList.toggle('visible', container.scrollLeft < maxScroll - 4);
        }

        function initHorizontalScrollBar(container) {
            if (!container || container.dataset.scrollBound === '1') return;
            container.dataset.scrollBound = '1';

            const wrap = container.closest('.tabs-scroll-wrap');
            if (wrap) {
                const leftBtn = wrap.querySelector('.tabs-nav-arrow.left');
                const rightBtn = wrap.querySelector('.tabs-nav-arrow.right');
                if (leftBtn) {
                    leftBtn.addEventListener('click', () => {
                        const step = Math.max(150, Math.round(container.clientWidth * 0.65));
                        container.scrollBy({ left: -step, behavior: 'smooth' });
                    });
                }
                if (rightBtn) {
                    rightBtn.addEventListener('click', () => {
                        const step = Math.max(150, Math.round(container.clientWidth * 0.65));
                        container.scrollBy({ left: step, behavior: 'smooth' });
                    });
                }
            }

            // Rolar horizontalmente com a rodinha do mouse
            container.addEventListener('wheel', (e) => {
                if (container.scrollWidth <= container.clientWidth + 2) return;
                if (Math.abs(e.deltaY) >= Math.abs(e.deltaX) && e.deltaY !== 0) {
                    e.preventDefault();
                    container.scrollLeft += e.deltaY;
                }
            }, { passive: false });

            // Clicar e arrastar com o mouse
            let isDown = false;
            let startX = 0;
            let scrollStart = 0;
            let didDrag = false;
            let suppressNextClick = false;

            container.addEventListener('mousedown', (e) => {
                if (e.button !== 0 || container.scrollWidth <= container.clientWidth + 2) return;
                isDown = true;
                didDrag = false;
                startX = e.pageX;
                scrollStart = container.scrollLeft;
                container.classList.add('dragging');
            });

            window.addEventListener('mousemove', (e) => {
                if (!isDown) return;
                const dx = e.pageX - startX;
                if (Math.abs(dx) > 5) didDrag = true;
                if (didDrag) {
                    container.scrollLeft = scrollStart - dx;
                }
            });

            const stopDrag = () => {
                if (!isDown) return;
                isDown = false;
                container.classList.remove('dragging');
                if (didDrag) {
                    suppressNextClick = true;
                    setTimeout(() => { suppressNextClick = false; }, 0);
                }
            };
            window.addEventListener('mouseup', stopDrag);
            container.addEventListener('mouseleave', () => {
                if (isDown && !didDrag) {
                    isDown = false;
                    container.classList.remove('dragging');
                }
            });

            container.addEventListener('click', (e) => {
                if (suppressNextClick) {
                    e.stopPropagation();
                    e.preventDefault();
                    suppressNextClick = false;
                }
            }, true);

            container.addEventListener('scroll', () => updateScrollArrows(container), { passive: true });
            updateScrollArrows(container);
        }

        // ==========================================
        // EVENTOS GERAIS E INICIALIZAÇÃO
        // ==========================================

        document.addEventListener('DOMContentLoaded', () => {
            initTelegramSdk();
            BootProgress.start();
            loadStats(true);
            loadTorrents(true, true);
            loadRssFeeds();

            document.getElementById('boot-retry-btn').addEventListener('click', () => {
                haptic('medium');
                BootProgress.start();
                loadStats(true);
                loadTorrents(true, true);
                loadRssFeeds();
            });

            // Auto-refresh a cada 5 segundos (com proteção contra sobreposição e verificação de visibilidade)
            autoRefreshInterval = setInterval(() => {
                if (document.hidden) return;
                loadStats(true);
                if (currentMode === 'torrents') {
                    loadTorrents(false, true);
                }
            }, 5000);

            // Botão refresh manual no topo
            document.getElementById('btn-refresh').addEventListener('click', () => {
                haptic('light');
                loadStats(false);
                if (currentMode === 'torrents') {
                    loadTorrents(true, false);
                } else {
                    loadRssFeeds();
                    loadRssItems(true);
                }
                showToast('🔄 Atualizado!');
            });

            // Botão Logout
            document.getElementById('btn-logout').addEventListener('click', () => {
                haptic('medium');
                window.location.href = 'index.php?logout=1';
            });

            // Botão Flutuante de Scroll ao Topo
            const btnScrollTop = document.getElementById('btn-scroll-top');
            window.addEventListener('scroll', () => {
                if (window.scrollY > 220) {
                    btnScrollTop.classList.add('show');
                } else {
                    btnScrollTop.classList.remove('show');
                }
            }, { passive: true });

            btnScrollTop.addEventListener('click', () => {
                haptic('light');
                window.scrollTo({ top: 0, behavior: 'smooth' });
            });

            // Alternador de Modo (Torrents vs RSS Feeds)
            const modeTorrentsBtn = document.getElementById('mode-torrents-btn');
            const modeRssBtn = document.getElementById('mode-rss-btn');
            const viewTorrents = document.getElementById('view-torrents');
            const viewRss = document.getElementById('view-rss');
            const torrentsControls = document.getElementById('torrents-controls');
            const rssSearchBox = document.getElementById('rss-search-box');
            const wrapRssTabsBar = document.getElementById('wrap-rss-tabs-bar');
            const pillsStatusEl = document.getElementById('pills-status');
            const pillsTrackerEl = document.getElementById('pills-tracker');
            const pillsLabelEl = document.getElementById('pills-label');
            const rssTabsBarEl = document.getElementById('rss-tabs-bar');

            initHorizontalScrollBar(pillsStatusEl);
            initHorizontalScrollBar(pillsTrackerEl);
            initHorizontalScrollBar(pillsLabelEl);
            initHorizontalScrollBar(rssTabsBarEl);
            window.addEventListener('resize', () => {
                updateScrollArrows(pillsStatusEl);
                updateScrollArrows(pillsTrackerEl);
                updateScrollArrows(pillsLabelEl);
                updateScrollArrows(rssTabsBarEl);
            });

            modeTorrentsBtn.addEventListener('click', () => {
                if (currentMode === 'torrents') return;
                haptic('light');
                currentMode = 'torrents';
                modeTorrentsBtn.classList.add('active');
                modeRssBtn.classList.remove('active');
                viewTorrents.style.display = 'block';
                viewRss.style.display = 'none';
                torrentsControls.style.display = 'block';
                rssSearchBox.style.display = 'none';
                wrapRssTabsBar.style.display = 'none';
                renderTorrents();
                requestAnimationFrame(() => {
                    updateScrollArrows(pillsStatusEl);
                    updateScrollArrows(pillsTrackerEl);
                    updateScrollArrows(pillsLabelEl);
                });
            });

            modeRssBtn.addEventListener('click', () => {
                if (currentMode === 'rss') return;
                haptic('light');
                currentMode = 'rss';
                modeRssBtn.classList.add('active');
                modeTorrentsBtn.classList.remove('active');
                viewTorrents.style.display = 'none';
                viewRss.style.display = 'block';
                torrentsControls.style.display = 'none';
                rssSearchBox.style.display = 'block';
                wrapRssTabsBar.style.display = 'flex';
                requestAnimationFrame(() => updateScrollArrows(rssTabsBarEl));
                loadRssItems(true);
            });

            // Seletor de Tipo de Filtro (Status vs Trackers vs Etiquetas)
            document.querySelectorAll('.filter-type-btn').forEach(btn => {
                btn.addEventListener('click', () => {
                    haptic('light');
                    document.querySelectorAll('.filter-type-btn').forEach(b => b.classList.remove('active'));
                    btn.classList.add('active');
                    activeFilterDimension = btn.dataset.type;

                    document.getElementById('wrap-pills-status').style.display = activeFilterDimension === 'status' ? 'flex' : 'none';
                    document.getElementById('wrap-pills-tracker').style.display = activeFilterDimension === 'tracker' ? 'flex' : 'none';
                    document.getElementById('wrap-pills-label').style.display = activeFilterDimension === 'label' ? 'flex' : 'none';

                    requestAnimationFrame(() => {
                        if (activeFilterDimension === 'status') updateScrollArrows(pillsStatusEl);
                        if (activeFilterDimension === 'tracker') updateScrollArrows(pillsTrackerEl);
                        if (activeFilterDimension === 'label') updateScrollArrows(pillsLabelEl);
                    });
                });
            });

            // Botão Limpar Filtros
            document.getElementById('btn-clear-all-filters').addEventListener('click', clearAllFilters);

            // Tabs de Categorias de Status
            document.querySelectorAll('#pills-status .tab-btn').forEach(btn => {
                btn.addEventListener('click', () => {
                    document.querySelectorAll('#pills-status .tab-btn').forEach(b => b.classList.remove('active'));
                    btn.classList.add('active');
                    currentFilterStatus = btn.dataset.status;
                    haptic('light');
                    updateFilterIndicators();
                    renderTorrents();
                });
            });

            // Busca de Torrents
            const searchInput = document.getElementById('search-input');
            const searchClear = document.getElementById('search-clear');
            searchInput.addEventListener('input', (e) => {
                currentSearch = e.target.value.trim();
                searchClear.style.display = currentSearch ? 'block' : 'none';
                updateFilterIndicators();
                renderTorrents();
            });
            searchClear.addEventListener('click', () => {
                searchInput.value = '';
                currentSearch = '';
                searchClear.style.display = 'none';
                updateFilterIndicators();
                renderTorrents();
            });

            // Gerenciador de Etiquetas - Modal
            document.getElementById('md-btn-open-label').addEventListener('click', openLabelManager);

            // Salvar nova etiqueta no torrent
            document.getElementById('ml-btn-save-new').addEventListener('click', async () => {
                const val = document.getElementById('ml-input-new').value.trim();
                if (!val) return showToast('⚠️ Digite o nome da etiqueta');
                await assignLabelToTorrent(selectedTorrent.hash, val);
            });

            // Remover etiqueta do torrent
            document.getElementById('ml-btn-remove').addEventListener('click', async () => {
                if (!selectedTorrent) return;
                await assignLabelToTorrent(selectedTorrent.hash, '');
            });

            // Criar etiqueta global via barra de filtros
            document.getElementById('mcl-btn-create').addEventListener('click', () => {
                const name = document.getElementById('mcl-input-name').value.trim();
                if (!name) return showToast('⚠️ Digite o nome da etiqueta');
                customLabels.add(name);
                localStorage.setItem('rt_custom_labels', JSON.stringify([...customLabels]));
                currentFilterLabel = name;
                updateFilterIndicators();
                renderLabelPills();
                renderTorrents();
                closeModal('modal-create-label');
                showToast(`✅ Etiqueta "${name}" criada com sucesso!`);
                haptic('medium');
            });

            // Busca de RSS
            const rssSearchInput = document.getElementById('rss-search-input');
            const rssSearchClear = document.getElementById('rss-search-clear');
            rssSearchInput.addEventListener('input', (e) => {
                currentRssSearch = e.target.value.trim();
                rssSearchClear.style.display = currentRssSearch ? 'block' : 'none';
                loadRssItems(false);
            });
            rssSearchClear.addEventListener('click', () => {
                rssSearchInput.value = '';
                currentRssSearch = '';
                rssSearchClear.style.display = 'none';
                loadRssItems(false);
            });

            // Abrir Modal de Adição
            document.getElementById('btn-open-add').addEventListener('click', () => {
                openModal('modal-add');
            });

            // Enviar Magnet
            document.getElementById('btn-submit-magnet').addEventListener('click', async () => {
                const input = document.getElementById('add-magnet-input');
                const magnet = input.value.trim();
                if (!magnet) return showToast('⚠️ Cole o link magnet');
                haptic('medium');
                try {
                    const res = await api('add_magnet', 'POST', { magnet });
                    showToast(`✅ ${res.message}`);
                    input.value = '';
                    closeModal('modal-add');
                    loadStats();
                    loadTorrents(true);
                } catch (e) {}
            });

            // Enviar .torrent
            document.getElementById('btn-submit-file').addEventListener('click', async () => {
                const fileInput = document.getElementById('add-file-input');
                if (!fileInput.files.length) return showToast('⚠️ Selecione um arquivo .torrent');
                const fd = new FormData();
                fd.append('torrent', fileInput.files[0]);
                haptic('medium');
                try {
                    const res = await api('add_torrent', 'POST', fd, true);
                    showToast(`✅ ${res.message}`);
                    fileInput.value = '';
                    closeModal('modal-add');
                    loadStats();
                    loadTorrents(true);
                } catch (e) {}
            });

            // Toggle Pause / Resume
            document.getElementById('md-btn-toggle').addEventListener('click', async () => {
                if (!selectedTorrent) return;
                haptic('medium');
                try {
                    const res = await api('toggle', 'POST', { hash: selectedTorrent.hash });
                    showToast(`✅ ${res.message}`);
                    closeModal('modal-details');
                    loadStats();
                    loadTorrents(false);
                } catch (e) {}
            });

            // Abrir Confirmação de Exclusão
            document.getElementById('md-btn-delete').addEventListener('click', () => {
                if (!selectedTorrent) return;
                closeModal('modal-details');
                document.getElementById('del-name').innerHTML = `Deseja remover <strong>${escapeHtml(selectedTorrent.name)}</strong>?`;
                openModal('modal-delete');
            });

            // Confirmar Exclusão Apenas da Lista
            document.getElementById('btn-del-torrent-only').addEventListener('click', async () => {
                if (!selectedTorrent) return;
                haptic('heavy');
                try {
                    const res = await api('delete', 'POST', { hash: selectedTorrent.hash, delete_data: 0 });
                    showToast(`🗑 ${res.message}`);
                    closeModal('modal-delete');
                    loadStats();
                    loadTorrents(true);
                } catch (e) {}
            });

            // Confirmar Exclusão com Arquivos
            document.getElementById('btn-del-torrent-data').addEventListener('click', async () => {
                if (!selectedTorrent) return;
                haptic('heavy');
                try {
                    const res = await api('delete', 'POST', { hash: selectedTorrent.hash, delete_data: 1 });
                    showToast(`💥 ${res.message}`);
                    closeModal('modal-delete');
                    loadStats();
                    loadTorrents(true);
                } catch (e) {}
            });
        });
    </script>
</body>
</html>