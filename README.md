# rTorrent Telegram Manager

Bot interativo no Telegram para gerenciar seu rTorrent diretamente pelo chat.

## 🚀 Funcionalidades

1. **Adicionar Torrents:**
   - Envie diretamente qualquer arquivo `.torrent` para o bot.
   - Ou envie qualquer link `magnet:?xt=...`.
2. **Gerenciamento e Listagem:**
   - `/status` ou botão **📊 Status**: Estatísticas completas:
     - Versão do rTorrent (`v0.9.8`) e libtorrent (`v0.13.8`).
     - Porta ativa onde o rTorrent está escutando e status de conectabilidade (`Conectável / Aberta 🟢`).
     - Uptime do rTorrent e do servidor.
     - Armazenamento baseado na **Quota Real de 2 TB** da seedbox (`~1.68 TiB / 92.1% em uso` com barra visual `[█████████░]`).
     - Taxas de transferência globais (⬇ Download / ⬆ Upload).
     - Contadores por categoria: Baixando, Finalizado, Ativos, Inativos e Com Erro.
   - `/todos` ou `/torrents`: Navegação interativa paginada com botões inline numéricos.
   - **Filtros rápidos (Padrão ruTorrent):**
     - 📋 **`/todos`** - Todos os torrents
     - 📥 **`/baixando`** - Torrents incompletos baixando
     - ✅ **`/finalizado`** - Torrents 100% concluídos
     - ⚡ **`/ativos`** - Torrents com tráfego ativo em tempo real (⬇ ou ⬆)
     - 💤 **`/inativos`** - Torrents sem tráfego / pausados
     - ⚠️ **`/erro`** - Torrents com erro de tracker ou falha de hash
   - **Salto Rápido de Página:**
     - Botões **`⏪ -5`** e **`+5 ⏩`** na barra de navegação inline.
     - Digite **`/p <número>`** (ex: `/p 20`) para ir direto para a página 20.
     - Ou simplesmente **envie o número desejado no chat** (ex: `20`) enquanto estiver navegando!
3. **🌐 Telegram WebApp (Mini App Integrado):**
   - Acesso direto pelo Telegram através do botão nativo **🌐 Painel** (ao lado do teclado) ou pelo comando `/webapp`.
   - Aplicação Web responsiva moderna em PHP/HTML (`webapp/`) hospedada via HTTPS para integração com o Telegram WebApp.
   - **Recursos do WebApp:**
     - **Barra de Navegação Fixa (Sticky):** Menu de categorias, busca e alternador de abas ficam sempre acessíveis no topo durante a rolagem de centenas de torrents.
     - **Botão Flutuante de Scroll ao Topo (`↑`):** Retorne ao início da lista instantaneamente com um toque.
     - **Preservação de Rolagem:** O auto-refresh inteligente a cada 4 segundos atualiza dados sem resetar ou pular a posição da tela.
     - **Correção Completa de Acentuação UTF-8:** Nomes de torrents com acentos (ex: *Um violão católico - Regis Mota*) são exibidos perfeitamente.
     - **Integração com Feeds RSS:**
       - Alternador no topo: `[ 📥 Torrents ]` e `[ 📡 Feeds RSS ]`.
       - Listagem dos feeds RSS configurados no ruTorrent.
       - Busca instantânea dentro dos itens dos feeds.
       - Botão **`[ 📥 Baixar ]`** direto em cada item do feed: baixa o arquivo `.torrent` ou envia magnet link diretamente para o rTorrent com feedback visual e tátil.
       - Botão **`🔄 Atualizar Feed`** para buscar novos lançamentos em tempo real diretamente do tracker.
     - **Controle dos Torrents:**
       - Visualização em tela cheia com estilo nativo do Telegram (Dark/Light adaptativo).
       - Medidores de velocidade global em tempo real (⬇ Download / ⬆ Upload) e quota real de 2 TB.
       - Abas com contadores dinâmicos no padrão ruTorrent (Todos, Baixando, Finalizado, Ativos, Inativos, Erro).
       - Modal de detalhes com progresso, ratio, caminhos e status do tracker.
       - Botões de ação rápida: Pausar/Retomar, Remover (com ou sem apagar arquivos do disco).
       - Modal para adicionar Torrents via Magnet Link ou upload de arquivos `.torrent`.
       - Feedback tátil nativo (Haptic Feedback).
4. **Detalhes e Ações em Torrents no Chat:**
   - Progresso percentual e barra visual gráfica (`[██████░░░░]`).
   - Taxas de velocidade individuais (⬇ Download / ⬆ Upload).
   - Ratio e dados transferidos.
   - Diretório de destino no servidor.
   - Botão **[⏸ Pausar]** / **[▶ Iniciar]**.
   - Botão **[🗑 Remover]** com confirmação de segurança em dois passos:
     - *Apenas do rTorrent* (mantém os arquivos no HD).
     - *Remover e Excluir Arquivos* (apaga torrent e remove do disco).
5. **Pesquisa Instantânea:**
   - `/buscar <termo>` ou `/search <termo>` para localizar qualquer torrent pelo nome.
6. **Segurança (Whitelist e Token):**
   - Somente IDs de usuário cadastrados em `config.json` conseguem interagir com o bot.
   - O WebApp é protegido por token de autenticação seguro e validação de `initData` do Telegram.

---

## ⚙️ Configuração (`config.json`)

Copie o arquivo de exemplo `config.example.json` para `config.json` e preencha com os dados do seu ambiente:

```bash
cp config.example.json config.json
```

Principais campos do `config.json`:

```json
{
  "bot_token": "SEU_BOT_TOKEN_AQUI",
  "allowed_user_ids": [123456789],
  "scgi_host": "127.0.0.1",
  "scgi_port": 5000,
  "download_dir": "/caminho/para/downloads",
  "page_size": 6,
  "webapp_token": "GERE_UM_TOKEN_SECRETO_AQUI",
  "webapp_url": "https://seu-dominio.com/rtorrent-app/",
  "rutorrent_rss_cache_dir": "/caminho/para/rutorrent/share/users/SEU_USUARIO/settings/rss/cache",
  "rutorrent_cookies_file": "/caminho/para/rutorrent/share/users/SEU_USUARIO/settings/cookies.dat"
}
```

### 🌐 Parte Web (`webapp/`)

Os arquivos da interface WebApp (`index.php`, `api.php` e `.htaccess`) ficam centralizados na pasta `webapp/`. Basta publicar/servir o diretório `webapp/` no seu servidor web com PHP e HTTPS habilitado e apontar `webapp_url` no `config.json` para a URL correspondente.

---

## 🛠 Comandos de Inicialização e Controle

O bot é gerenciado via GNU `screen` (sessão: `telegrammgr`):

* **Iniciar:**
  ```bash
  ./start.sh
  ```
* **Parar:**
  ```bash
  ./stop.sh
  ```
* **Reiniciar:**
  ```bash
  ./restart.sh
  ```
* **Verificar Status e Logs:**
  ```bash
  ./status.sh
  ```

---

## 🔄 Inicialização Automática no Boot (Crontab)

Para iniciar o bot automaticamente caso o servidor reinicie e mantê-lo ativo com verificação periódica, adicione ao `crontab -e`:

```bash
@reboot /bin/sleep 20 && /caminho/para/rtorrent-telegram-manager/start.sh >> /caminho/para/rtorrent-telegram-manager/cron.log 2>&1
*/5 * * * * /caminho/para/rtorrent-telegram-manager/start.sh --watchdog >> /caminho/para/rtorrent-telegram-manager/cron.log 2>&1
```
