# Instalação inicial — Ubuntu Server 24.04 → PDV em kiosk

Do sistema recém-instalado até a máquina ligar e abrir o PDV em tela cheia, sem ninguém
tocar em nada.

**Parte 1** instala o sistema (clone, PHP, nginx, bancos). **Parte 2** é o mapa do kiosk:
autologin, X, openbox e navegador. Só isso — nada de ISO, nada de montagem de loja com
vários caixas (isso está em `INSTALACAO-REDE.md`).

> **Atalho:** `sudo bash deploy/install.sh` faz a Parte 1 e a Parte 2 inteiras, de uma vez.
> As duas partes abaixo são o mapa do que ele faz, para executar passo a passo ou para
> consertar uma máquina em que algo saiu do lugar.

**Ponto de partida:** Ubuntu Server 24.04 instalado, com rede funcionando e acesso `sudo`.
Confirme antes de começar:

```bash
. /etc/os-release && echo "$PRETTY_NAME"      # esperado: Ubuntu 24.04.x LTS
hostname -I | awk '{print $1}'                # tem que sair um IP
curl -sf -o /dev/null -w '%{http_code}\n' --max-time 15 https://github.com   # 200
df -h /                                       # ≥ 4 GB livres
```

---

# Parte 1 — Sistema

## 1.1 Pacotes

```bash
sudo apt-get update
sudo apt-get install -y --no-install-recommends \
    nginx \
    php8.3-fpm php8.3-cli php8.3-sqlite3 php8.3-mysql php8.3-curl php8.3-mbstring php8.3-xml \
    sqlite3 mariadb-server \
    xserver-xorg xinit openbox unclutter x11-xserver-utils \
    cron curl ca-certificates pwgen git rsync
```

Na 24.04 o PHP é **8.3**. Se algum dia rodar em 22.04, troque por `php8.1-*` — ou use os
metapacotes `php-fpm php-cli php-sqlite3 php-mysql php-curl php-mbstring php-xml`, que
apontam para a versão da série.

`xserver-xorg` traz o `xserver-xorg-legacy`, que é quem instala o
`/etc/X11/Xwrapper.config` com `allowed_users=console` — sem ele o `startx` do usuário comum
é recusado. Vem de graça, mas é o motivo de `xserver-xorg` estar na lista e não só o `xinit`.

## 1.2 Clonar o projeto

Tem que ser **`/var/www/pdv`**: o caminho está no vhost do nginx, no cron, no sudoers e nos
scripts.

```bash
GH_TOKEN='<token-do-github>'
sudo mkdir -p /var/www
sudo git clone --branch main \
    "https://${GH_TOKEN}@github.com/higinofe/pdv_g7f.git" /var/www/pdv
```

**`main` é a branch oficial** — a v7 foi mesclada nela (PR #1). Não instale de
`feat/v7-banco-central-contingencia` nem de outra branch de trabalho.

Tire o token do disco, porque o `git clone` o grava em `.git/config` em texto puro:

```bash
sudo git -C /var/www/pdv remote set-url origin https://github.com/higinofe/pdv_g7f.git
sudo grep -cF "$GH_TOKEN" /var/www/pdv/.git/config    # tem que responder 0
unset GH_TOKEN
```

## 1.3 Diretórios e permissões

```bash
sudo mkdir -p /var/www/pdv/database /var/www/pdv/logs
sudo touch /var/www/pdv/logs/app.log /var/www/pdv/logs/sync.log
sudo chown -R www-data:www-data /var/www/pdv/database /var/www/pdv/logs
sudo chmod 775 /var/www/pdv/database /var/www/pdv/logs

# O php-fpm lê a versão pelo .git; sem isso /api/db_estado.php não informa o commit.
sudo chown -R www-data:www-data /var/www/pdv/.git
```

## 1.4 Configuração (`.env`)

```bash
sudo cp /var/www/pdv/config/.env.example /var/www/pdv/config/.env
sudo nano /var/www/pdv/config/.env
```

O mínimo para o PDV funcionar:

| Chave | Valor |
|---|---|
| `API_URL` | URL do ERP, **terminando em `/api/pdv`** — sem isso todo endpoint dá 404 |
| `API_TOKEN` | token Bearer da empresa |
| `PDV_ID` | identificador único desta máquina (`pdv_01`, `pdv_02`, …) |
| `PDV_NOME` | nome cadastrado no ERP, **≤ 30 caracteres** |
| `PDV_ROLE` | `standalone` para uma máquina isolada |

O php-fpm roda como www-data e **precisa ler** este arquivo:

```bash
sudo chown root:www-data /var/www/pdv/config/.env
sudo chmod 640 /var/www/pdv/config/.env
```

> Em máquina já usada, os overrides gravados pela UI (`Ctrl+,`) ficam na tabela
> `configuracoes` do SQLite e **vencem o `.env`** — editar o arquivo não muda nada. Confira
> com `sudo sqlite3 /var/www/pdv/database/pdv.db "SELECT chave FROM configuracoes WHERE chave LIKE 'env.%'"`.

## 1.5 Criar o banco local (SQLite)

O primeiro boot do app cria o schema e o seed. É idempotente.

```bash
sudo -u www-data php -r "require '/var/www/pdv/app/bootstrap.php'; echo 'ok', PHP_EOL;"
```

## 1.6 MariaDB

Instalado em toda máquina, mesmo em `standalone` — fica ocioso até alguém trocar o papel
para `servidor` pela UI. Sem isso, promover a máquina a central exigiria reinstalar.

```bash
sudo systemctl enable --now mariadb

DB_PASS="$(pwgen -s 32 1)"
sudo mysql --batch <<SQL
CREATE DATABASE IF NOT EXISTS \`pdv\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
DROP USER IF EXISTS 'pdv'@'localhost';
DROP USER IF EXISTS 'pdv'@'127.0.0.1';
CREATE USER 'pdv'@'localhost' IDENTIFIED BY '$DB_PASS';
CREATE USER 'pdv'@'127.0.0.1' IDENTIFIED BY '$DB_PASS';
GRANT ALL PRIVILEGES ON \`pdv\`.* TO 'pdv'@'localhost';
GRANT ALL PRIVILEGES ON \`pdv\`.* TO 'pdv'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL

sudo mysql pdv < /var/www/pdv/database/schema.mysql.sql
```

Grave a senha no `.env` — é ela que o PDV usa quando vira central:

```bash
for par in "PDV_ROLE=standalone" "PDV_SERVIDOR_HOST=127.0.0.1" "PDV_SERVIDOR_PORTA=3306" \
           "PDV_SERVIDOR_BANCO=pdv" "PDV_SERVIDOR_USUARIO=pdv" "PDV_SERVIDOR_SENHA=$DB_PASS" \
           "PDV_SERVIDOR_TIMEOUT=2"; do
    K="${par%%=*}"
    grep -qE "^${K}=" /var/www/pdv/config/.env \
        && sudo sed -i "s|^${K}=.*|${par}|" /var/www/pdv/config/.env \
        || echo "$par" | sudo tee -a /var/www/pdv/config/.env >/dev/null
done
unset DB_PASS
```

> Privilégio de rede (`pdv@192.168.x.%`, só `SELECT/INSERT/UPDATE/DELETE`) e `bind-address`
> só entram quando a máquina for **central** de uma loja com vários caixas — veja
> `INSTALACAO-REDE.md`. Numa máquina isolada, o banco fica só em localhost.

## 1.7 nginx + PHP-FPM

```bash
sudo sed 's|/run/php/php8.1-fpm.sock|/run/php/php8.3-fpm.sock|g' \
    /var/www/pdv/deploy/nginx-pdv.conf | sudo tee /etc/nginx/sites-available/pdv.conf >/dev/null
sudo ln -sf /etc/nginx/sites-available/pdv.conf /etc/nginx/sites-enabled/pdv.conf
sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t
sudo systemctl enable nginx php8.3-fpm
sudo systemctl restart php8.3-fpm nginx
```

O vhost do repositório aponta para o socket do PHP 8.1; o `sed` acima ajusta para 8.3.
Socket errado = **502 em tudo**, e o sintoma no caixa é tela branca.

## 1.8 Cron do sync com o ERP

A cada 2 min. Instale mesmo em `standalone`: quem decide se há envio é o `sync.php` em
runtime, pelo papel. Condicionar ao papel deixaria uma máquina promovida a central sem
sincronizar até alguém reinstalar.

```bash
sudo systemctl enable --now cron
( sudo crontab -u www-data -l 2>/dev/null | grep -v 'sync/sync.php'
  echo "*/2 * * * * php /var/www/pdv/sync/sync.php >> /var/www/pdv/logs/sync.log 2>&1"
) | sudo crontab -u www-data -
```

## 1.9 Conferir a Parte 1

```bash
curl -s -o /dev/null -w 'PDV: %{http_code}\n' http://localhost/          # 200
curl -s http://localhost/api/db_estado.php                                # JSON com "versao"
systemctl is-active nginx php8.3-fpm mariadb cron                         # 4× active
sudo -u www-data php -r 'require "/var/www/pdv/app/bootstrap.php";
  echo App\Helpers\Versao::linha(), "\n";'                                # PDV v7 · schema 11 · …
```

**Não siga para a Parte 2 sem o `200`.** O kiosk só abre o que o nginx serve — se o PDV não
responde em `http://localhost`, o kiosk vai abrir numa tela de erro e o problema vai parecer
ser de kiosk quando é de servidor web.

---

# Parte 2 — Kiosk: ligar e cair no PDV

## 2.0 A cadeia de boot

Cada elo é um arquivo. Saber qual é qual é o que evita depurar no lugar errado:

```
systemd  →  multi-user.target            (sem ambiente gráfico gerenciado)
   └─ getty@tty1 + autologin do usuário `pdv`
        └─ /home/pdv/.bash_profile        → startx
             └─ /home/pdv/.xinitrc        → openbox-session
                  └─ /home/pdv/.config/openbox/autostart   ← O NAVEGADOR ABRE AQUI
                       ├─ resolução (xrandr)
                       ├─ tela sempre acesa, sem cursor (xset, unclutter)
                       ├─ espera o http://localhost responder
                       └─ navegador em laço (morreu → volta)
```

⚠️ **O navegador é lançado pelo `autostart` do openbox, não pelo `.xinitrc`.** Lançar nos
dois abre duas janelas; depurar no `.xinitrc` já custou uma sessão inteira.

## 2.1 Usuário do kiosk

```bash
sudo useradd -m -s /bin/bash pdv
echo 'pdv:pdv' | sudo chpasswd
sudo usermod -aG tty,video pdv
```

Os grupos `tty` e `video` são necessários: sem eles o `startx` de usuário comum falha em
algumas placas por não conseguir abrir o dispositivo de vídeo.

## 2.2 Autologin no tty1

Independente de display manager — funciona em Ubuntu Server puro.

```bash
sudo mkdir -p /etc/systemd/system/getty@tty1.service.d
sudo tee /etc/systemd/system/getty@tty1.service.d/override.conf >/dev/null <<'EOF'
[Service]
ExecStart=
ExecStart=-/sbin/agetty --autologin pdv --noclear %I $TERM
EOF
```

A primeira linha `ExecStart=` (vazia) é obrigatória: ela **zera** o comando herdado do
serviço original. Sem ela o systemd recusa a unidade por ter dois `ExecStart`.

> O nome do arquivo não importa — o systemd lê todos os `.conf` do diretório. Instalações
> feitas à mão costumam chamá-lo `autologin.conf`. **Não crie os dois.**

## 2.3 Boot sem ambiente gráfico gerenciado

```bash
sudo systemctl set-default multi-user.target
sudo systemctl enable getty@tty1
sudo systemctl daemon-reload
```

## 2.4 `.bash_profile` — sobe o X ao logar no tty1

```bash
sudo tee /home/pdv/.bash_profile >/dev/null <<'EOF'
if [[ -z $DISPLAY ]] && [[ $(tty) = /dev/tty1 ]]; then
    startx -- -nocursor &>/dev/null
fi
EOF
```

As duas condições evitam laço: sem elas, abrir um terminal por SSH tentaria subir outro X.

## 2.5 `.xinitrc` — só o gerenciador de janelas

```bash
sudo tee /home/pdv/.xinitrc >/dev/null <<'EOF'
#!/bin/sh
exec openbox-session
EOF
sudo chmod +x /home/pdv/.xinitrc
```

## 2.6 Navegador

Na 24.04 **não existe `.deb` de Chromium no repositório oficial**, e `chromium-browser` é só
um gatilho de snap. Escolha uma:

```bash
# Recomendado — .deb real, sem snap:
CODENAME=$(. /etc/os-release; echo "$VERSION_CODENAME")
echo "deb [trusted=yes] https://ppa.launchpadcontent.net/xtradeb/apps/ubuntu $CODENAME main" \
    | sudo tee /etc/apt/sources.list.d/pdv-chromium.list >/dev/null
sudo apt-get update && sudo apt-get install -y --no-install-recommends chromium

# Alternativa — Chromium oficial por snap (download de ~200 MB):
sudo snap install chromium

# Último recurso — WebKit, .deb minúsculo, sempre funciona:
sudo apt-get install -y --no-install-recommends surf
```

O layout e os atalhos `Ctrl+letra` foram validados **no Chromium**. O `surf` abre o PDV, mas
é degradado.

### O lançador

Um script só, que escolhe o navegador em **runtime** — assim, instalar o Chromium depois numa
máquina que ficou com o `surf` passa a valer no boot seguinte, sem reconfigurar nada.

```bash
sudo tee /usr/local/bin/pdv-navegador >/dev/null <<'EOF'
#!/bin/sh
URL="${1:-http://localhost}"
PATH="$PATH:/snap/bin"; export PATH

COMUNS="--kiosk --noerrdialogs --disable-infobars --disable-session-crashed-bubble \
        --disable-features=TranslateUI --no-first-run --disable-pinch \
        --overscroll-history-navigation=0 --autoplay-policy=no-user-gesture-required \
        --check-for-update-interval=31536000 --password-store=basic"

CHROME="$(command -v chromium || command -v chromium-browser || true)"

if [ -n "$CHROME" ]; then
    ESNAP=0
    case "$CHROME" in /snap/*) ESNAP=1 ;; esac
    [ "$(readlink -f "$CHROME")" = /usr/bin/snap ] && ESNAP=1

    # Snap: NÃO passe --user-data-dir. O confinamento (interface `home`) só
    # libera arquivos não ocultos do $HOME, então um perfil em ~/.chromium-pdv
    # é negado pelo AppArmor e o navegador não abre. Sem a flag, o snap usa o
    # perfil próprio em ~/snap/chromium/ — é como o kiosk de referência roda.
    if [ "$ESNAP" = 1 ]; then
        exec "$CHROME" $COMUNS "$URL"
    fi
    exec "$CHROME" $COMUNS --user-data-dir="/home/pdv/.chromium-pdv" "$URL"
elif command -v surf >/dev/null 2>&1; then
    exec surf -K "$URL"
else
    # Sem navegador: mostra o motivo na tela em vez de deixar o X vazio.
    command -v xmessage >/dev/null 2>&1 && \
        xmessage -center "PDV: nenhum navegador instalado. Instale com: sudo apt install surf"
    sleep 3600
fi
EOF
sudo chmod +x /usr/local/bin/pdv-navegador
```

O `-K` do `surf` importa: sem ele, o `Ctrl+R` do navegador recarregaria a página em vez de o
PDV receber o atalho de "Reiniciar caixa".

## 2.7 `autostart` do openbox — o coração do kiosk

```bash
sudo mkdir -p /home/pdv/.config/openbox
sudo tee /home/pdv/.config/openbox/autostart >/dev/null <<'EOF'
# ── Resolução ───────────────────────────────────────────────────────────────
# O layout da frente de caixa foi desenhado para 1366x768. GPU virtual
# (vmwgfx/VMSVGA) sobe em 800x600 e não oferece nenhum modo 16:9, o que empilha
# o cupom e corta os atalhos. Criamos o modo na mão (1368 = 1366 arredondado
# para múltiplo de 8, como o cvt exige). Só forçamos quando a tela está MENOR
# que 1280 de largura: num monitor real de 1080p seria um downgrade.
ajustar_resolucao() {
    command -v xrandr >/dev/null 2>&1 || return 0
    LARGURA=$(xrandr 2>/dev/null | sed -n 's/.*current \([0-9]*\) x .*/\1/p' | head -1)
    [ -n "$LARGURA" ] || return 0
    [ "$LARGURA" -ge 1280 ] 2>/dev/null && return 0

    SAIDA=$(xrandr 2>/dev/null | awk '/ connected/{print $1; exit}')
    [ -n "$SAIDA" ] || return 0
    LINHA=$(cvt 1366 768 60 2>/dev/null | grep -i modeline | sed 's/^ *Modeline *//; s/"//g')
    [ -n "$LINHA" ] || return 0
    MODO=$(echo "$LINHA" | awk '{print $1}')

    xrandr --newmode $LINHA 2>/dev/null || true
    xrandr --addmode "$SAIDA" "$MODO" 2>/dev/null || true
    xrandr --output "$SAIDA" --mode "$MODO" 2>/dev/null || true
}
ajustar_resolucao || true

# ── Tela sempre acesa e sem cursor ──────────────────────────────────────────
xset -dpms || true      # um caixa não pode apagar a tela
xset s off || true
xset s noblank || true
unclutter -idle 0.5 -root &

# ── Espera o app responder ──────────────────────────────────────────────────
# Em boot frio o nginx/php-fpm ainda estão subindo; sem essa espera o kiosk
# abre em "não foi possível conectar" e fica lá, porque não recarrega sozinho.
i=0
while ! curl -sf http://localhost >/dev/null 2>&1; do
    i=$((i + 1))
    [ "$i" -gt 90 ] && break
    sleep 1
done

# ── PDV, com respawn ────────────────────────────────────────────────────────
# Se o navegador morrer (falta de memória, crash de aba), ele volta sozinho.
# Um caixa não pode ficar numa tela preta esperando alguém entrar por SSH.
while true; do
    /usr/local/bin/pdv-navegador http://localhost
    sleep 2
done &
EOF
```

Todo comando de `xrandr`/`xset` termina em `|| true` de propósito: **nada aqui pode travar o
boot.** Se a resolução falhar, o PDV abre na resolução que estava.

## 2.8 `rc.xml` — janela sem decoração

```bash
sudo tee /home/pdv/.config/openbox/rc.xml >/dev/null <<'EOF'
<?xml version="1.0" encoding="UTF-8"?>
<openbox_config xmlns="http://openbox.org/3.4/rc">
  <applications>
    <application class="*">
      <decor>no</decor>
      <maximized>yes</maximized>
      <fullscreen>yes</fullscreen>
    </application>
  </applications>
</openbox_config>
EOF
```

O `--kiosk` do Chromium já faz isso por conta própria. O `surf` não: sem esta regra ele abre
numa janela com barra de título no meio da tela.

## 2.9 Dono dos arquivos

Obrigatório — arquivos de `/home/pdv` pertencentes ao root fazem o login gráfico falhar em
silêncio:

```bash
sudo chown -R pdv:pdv /home/pdv
```

## 2.10 Reiniciar/desligar pela tela do PDV

O `Ctrl+Shift+P` do PDV passa pelo nginx → php-fpm → `shell_exec`, então quem executa o
`sudo` é o **www-data**, não o kiosk. Sem a segunda linha, o reboot falha em silêncio e o
spinner da tela fica eterno.

```bash
sudo tee /etc/sudoers.d/pdv-kiosk >/dev/null <<'EOF'
pdv ALL=(ALL) NOPASSWD: /sbin/reboot, /sbin/shutdown, /usr/sbin/reboot, /usr/sbin/shutdown
www-data ALL=(ALL) NOPASSWD: /sbin/reboot, /sbin/shutdown, /usr/sbin/reboot, /usr/sbin/shutdown
EOF
sudo chmod 440 /etc/sudoers.d/pdv-kiosk
```

## 2.11 Conferir e reiniciar

```bash
sudo bash /var/www/pdv/deploy/verificar-instalacao.sh
```

O bloco **8. Kiosk** precisa passar. Depois:

```bash
sudo reboot
```

A máquina deve subir, logar sozinha e abrir o PDV em tela cheia — **sem terminal, sem pedir
senha, sem cursor**. Testar com `startx` na mão não vale: o que se está testando é o boot.

---

# Conferência final

| # | Teste | Esperado |
|---|---|---|
| 1 | `sudo reboot` | Volta direto no PDV em tela cheia |
| 2 | Login do operador (`admin` / `4578`) | Entra |
| 3 | Abrir caixa | Sessão aberta |
| 4 | `Ctrl+,` → *Testar conexão* | ERP responde |
| 5 | Uma venda | Conclui e chega ao ERP |
| 6 | Desligar na tomada e ligar | Volta no PDV sozinho |

☑ **Troque a senha do admin antes de entregar** (`Ctrl+Shift+A`). O seed `4578` é público no
repositório.

---

# Problemas

| Sintoma | Causa | O que fazer |
|---|---|---|
| Para no login de texto | autologin não aplicado | `sudo systemctl status getty@tty1`; conferir o drop-in de 2.2 e o `daemon-reload` |
| Volta ao prompt do shell, X não sobe | `.bash_profile` não executou, ou `startx` recusado | `sudo -u pdv startx` e ler o erro; conferir `allowed_users=console` em `/etc/X11/Xwrapper.config` |
| Tela preta, X de pé | navegador ausente ou falhando | `sudo -u pdv DISPLAY=:0 /usr/local/bin/pdv-navegador` e ler o erro |
| Chromium snap não abre | `--user-data-dir` em diretório oculto, negado pelo AppArmor | conferir 2.6: no snap a flag **não** é passada |
| "Não foi possível conectar" | nginx/php-fpm subiram depois dos 90 s | `systemctl status nginx php8.3-fpm` |
| Tela branca | socket do php-fpm errado no vhost → 502 | `curl -I http://localhost`; conferir o `sed` de 1.7 |
| Layout empilhado, atalhos cortados | tela em 800x600 | ver `ajustar_resolucao` em 2.7; `sudo -u pdv DISPLAY=:0 xrandr` |
| Login gráfico falha em silêncio | arquivos de `/home/pdv` pertencem ao root | rodar 2.9 |
| `Ctrl+Shift+P` não reinicia | sudoers sem `www-data` | rodar 2.10 |
| `F11`/`F12` não fazem nada | navegador/WM engolem essas teclas | é esperado — os atalhos do PDV são `Ctrl+letra` |
| Duas janelas do navegador | lançado no `.xinitrc` **e** no `autostart` | deixar só no `autostart` (2.7) |

Diagnóstico por SSH, sem tocar na máquina:

```bash
systemctl status getty@tty1 --no-pager | head -20
sudo -u pdv DISPLAY=:0 xrandr | head -5      # o X está de pé?
pgrep -a chromium || pgrep -a surf           # o navegador está rodando?
sudo journalctl -b -u getty@tty1 --no-pager | tail -30
sudo cat /home/pdv/.xsession-errors 2>/dev/null | tail -20
```

---

# Referência

| | |
|---|---|
| Projeto | `/var/www/pdv` |
| Configuração | `/var/www/pdv/config/.env` (640 `root:www-data`) |
| Banco local | `/var/www/pdv/database/pdv.db` |
| Logs | `/var/www/pdv/logs/app.log`, `logs/sync.log` |
| Vhost | `/etc/nginx/sites-enabled/pdv.conf` |
| Kiosk | `/home/pdv/.config/openbox/autostart` + `/usr/local/bin/pdv-navegador` |
| Autologin | `/etc/systemd/system/getty@tty1.service.d/override.conf` |
| Versão da máquina | `curl -s http://localhost/api/db_estado.php` → campo `versao` |
| Instalação em um comando | `sudo bash deploy/install.sh` |
| Conferência | `sudo bash deploy/verificar-instalacao.sh` |

| Documento | Para quê |
|---|---|
| `INSTALACAO-CLAUDE.md` | Mesma instalação conduzida por um agente, com portões por fase |
| `INSTALACAO-REDE.md` | Loja com 2 a 5 caixas: central, terminais, contingência |
| `ARQUITETURA-PDV.md` | Como o PDV funciona por dentro |
