#!/bin/bash
#
# Instalador do PDV em Ubuntu 22.04 / 24.04 LTS limpo.  (v7)
#
# Uso:
#   sudo bash install.sh                        # instala do repo /var/www/pdv corrente
#   sudo bash install.sh /caminho/do/projeto    # instala de outro diretório
#
# Variáveis de ambiente aceitas:
#   PDV_LAN='192.168.5.%'     sobrescreve a faixa de rede detectada (GRANT/ufw)
#   PDV_MANTER_PACOTES=1      não apaga o repo offline após instalar
#   PDV_MANTER_HOSTNAME=1     não renomeia a máquina para pdv-<mac>
#   PDV_PPA_CHROMIUM=0        não adiciona o PPA xtradeb (kiosk cai no surf)
#   PDV_PERMITIR_SNAP=0       não tenta o Chromium via snap
#
# Duas origens de instalação, mesmo script:
#   - ISO: o projeto já está em disco e há repo APT offline em deploy/pacotes/
#   - Rede: o projeto foi clonado do GitHub e os pacotes vêm do mirror
#     (é o caminho de `docs/INSTALACAO-CLAUDE.md`)
#
# O que faz:
#   1. Hostname único por máquina (pdv-<mac>) — evita colisão na rede da loja
#   2. Instala dependências do repositório OFFLINE da ISO (rede é só fallback)
#   3. Configura nginx + PHP-FPM na porta 80
#   4. MariaDB com privilégio mínimo (regra v7: DDL só no central)
#   5. Usuário "pdv" com autologin e kiosk gráfico (openbox + navegador)
#   6. Cron do sync com o ERP a cada 2 min
#   7. Habilita tudo no boot e limpa o que era só de instalação
#
# Pré-requisitos:
#   - Ubuntu 22.04+ server (é o que a ISO instala)
#   - Executado como root (sudo)

set -euo pipefail

PROJETO_SRC="${1:-/var/www/pdv}"
INSTALL_DIR="/var/www/pdv"
KIOSK_USER="pdv"
KIOSK_HOME="/home/$KIOSK_USER"
PDV_URL="http://localhost"
PACOTES_DIR="$INSTALL_DIR/deploy/pacotes/deb"

# ---------------------------------------------------------------------------
# 0. Sanity check
# ---------------------------------------------------------------------------
if [[ $EUID -ne 0 ]]; then
    echo "Rode como root (sudo bash install.sh)" >&2
    exit 1
fi
if [[ ! -d "$PROJETO_SRC" || ! -f "$PROJETO_SRC/public/index.php" ]]; then
    echo "Projeto não encontrado em $PROJETO_SRC" >&2
    exit 1
fi

TOTAL_PASSOS=9

echo "=== [1/$TOTAL_PASSOS] Identidade da máquina ==="
# Hostname único por máquina. A ISO instala todas com hostname `pdv`; se dois
# terminais ficarem `pdv` na mesma rede, DHCP/DNS da loja e o próprio
# diagnóstico ficam ambíguos ("qual pdv respondeu?"). Derivamos do MAC da
# primeira interface física — determinístico e sem precisar de ISO por máquina.
if [[ "${PDV_MANTER_HOSTNAME:-0}" != "1" ]] && [[ "$(hostname)" =~ ^(pdv|ubuntu|localhost)$ ]]; then
    MAC="$(cat /sys/class/net/*/address 2>/dev/null | grep -v '^00:00:00:00:00:00$' | head -1 || true)"
    SUFIXO="$(echo "${MAC:-}" | tr -d ':' | tail -c 7 | tr 'A-Z' 'a-z')"
    if [[ -n "$SUFIXO" ]]; then
        NOVO_HOST="pdv-$SUFIXO"
        hostnamectl set-hostname "$NOVO_HOST" 2>/dev/null || echo "$NOVO_HOST" > /etc/hostname
        # /etc/hosts precisa acompanhar, senão todo sudo reclama de não
        # resolver o próprio nome (e demora alguns segundos por comando).
        if grep -qE '^127\.0\.1\.1' /etc/hosts; then
            sed -i "s|^127\.0\.1\.1.*|127.0.1.1\t$NOVO_HOST|" /etc/hosts
        else
            printf '127.0.1.1\t%s\n' "$NOVO_HOST" >> /etc/hosts
        fi
        echo "  -> hostname: $NOVO_HOST"
    fi
else
    echo "  -> hostname mantido: $(hostname)"
fi

echo "=== [2/$TOTAL_PASSOS] Instalando pacotes do sistema ==="
export DEBIAN_FRONTEND=noninteractive

# ─── Velocidade e origem dos pacotes ────────────────────────────────────────
# Aprendizado da v6: a instalação falhava na rede do cliente (7,5 KB/s no
# archive.ubuntu.com) e o first-boot estourava o timeout. Três medidas:
#   1. Repo OFFLINE embutido na ISO tem prioridade — o caso normal é não usar
#      rede nenhuma aqui.
#   2. Mirror brasileiro quando precisar de rede.
#   3. Sem traduções, sem recommends, IPv4 forçado.
cat >/etc/apt/apt.conf.d/99-pdv-speed <<'EOF'
Acquire::Languages "none";
Acquire::ForceIPv4 "true";
APT::Install-Recommends "false";
EOF

if grep -rqs 'archive.ubuntu.com' /etc/apt/sources.list /etc/apt/sources.list.d/ 2>/dev/null; then
    sed -i 's|http://archive.ubuntu.com/ubuntu|http://br.archive.ubuntu.com/ubuntu|g' \
        /etc/apt/sources.list 2>/dev/null || true
    echo "  -> mirror ajustado para br.archive.ubuntu.com"
fi

USOU_OFFLINE=0
if [[ -f "$PACOTES_DIR/Packages.gz" ]]; then
    echo "  -> repositório offline encontrado ($(ls -1 "$PACOTES_DIR"/*.deb 2>/dev/null | wc -l) pacotes)"
    echo "deb [trusted=yes] file:$PACOTES_DIR ./" > /etc/apt/sources.list.d/pdv-offline.list
    # Pin alto: os .deb da ISO vencem a rede. É removido no fim da instalação
    # — deixar um repo local fixado em 1100 congelaria atualizações de
    # segurança desses pacotes para sempre.
    printf 'Package: *\nPin: origin ""\nPin-Priority: 1100\n' \
        > /etc/apt/preferences.d/99-pdv-offline
    USOU_OFFLINE=1
fi

# apt-get update pode falhar por rede; com o repo offline presente isso não
# impede a instalação, então não derrubamos o script aqui.
apt-get update 2>&1 | tail -3 || echo "  !! apt-get update falhou — seguindo com o que há em cache/offline"

# A ISO é 22.04 (PHP 8.1). Se algum dia rodar em 24.04, os nomes php8.1-* não
# existem — caímos nos metapacotes php-* que apontam para a versão da série.
if apt-cache show php8.1-fpm >/dev/null 2>&1; then
    PHP_PKGS=( php8.1-fpm php8.1-sqlite3 php8.1-mysql php8.1-curl php8.1-mbstring php8.1-xml )
else
    PHP_PKGS=( php-fpm php-sqlite3 php-mysql php-curl php-mbstring php-xml )
    echo "  -> php8.1 indisponível nesta série; usando os metapacotes php-*"
fi

PACOTES=(
    nginx
    "${PHP_PKGS[@]}"
    sqlite3
    mariadb-server
    xserver-xorg xinit openbox unclutter x11-xserver-utils
    cron
    curl ca-certificates pwgen
    git rsync
)

# O navegador é instalado em bloco separado: se o Chromium não estiver
# disponível (ISO gerada sem o PPA, por exemplo), o `surf` cobre o kiosk e a
# instalação continua. Sem esse cuidado uma falha de navegador derruba tudo.
if ! apt-get install -y --no-install-recommends "${PACOTES[@]}"; then
    echo "  !! instalação offline incompleta — tentando novamente pela rede"
    rm -f /etc/apt/sources.list.d/pdv-offline.list /etc/apt/preferences.d/99-pdv-offline
    USOU_OFFLINE=0
    apt-get update 2>&1 | tail -3 || true
    apt-get install -y --no-install-recommends "${PACOTES[@]}"
fi

# ─── Navegador do kiosk ─────────────────────────────────────────────────────
# `chromium-browser` NÃO é usado de propósito: tanto na 22.04 quanto na 24.04
# ele é só um gatilho de snap — o postinst chama `snap install chromium` e baixa
# ~200 MB da snap store. Foi exatamente isso que fez a instalação da v6 estourar
# o timeout na rede do cliente.
#
# Nem a 22.04 nem a 24.04 têm .deb de Chromium no archive oficial. Ordem de
# tentativas, da melhor para a pior:
#
#   1. `chromium` já disponível  — repo offline da ISO, ou PPA já configurado
#   2. `chromium` do PPA xtradeb — .deb real (~110 MB), sem snap. É o mesmo PPA
#      que alimenta a ISO, então o binário é o mesmo dos dois caminhos
#   3. `chromium` snap           — último recurso com o navegador de referência.
#      Confinado: exige diretório de perfil SEM ponto (ver pdv-navegador)
#   4. `surf`                    — WebKit, .deb de ~100 KB. Sempre funciona
NAVEGADOR=""
CHROMIUM_SNAP=0

if apt-get install -y --no-install-recommends chromium >/dev/null 2>&1; then
    NAVEGADOR="chromium"
    echo "  -> navegador do kiosk: chromium (.deb já disponível)"
elif [[ "${PDV_PPA_CHROMIUM:-1}" == "1" ]] && \
     curl -sf --max-time 20 -o /dev/null \
       "https://ppa.launchpadcontent.net/xtradeb/apps/ubuntu/dists/$(. /etc/os-release; echo "$VERSION_CODENAME")/Release"; then
    # [trusted=yes] em vez de importar a chave: é o mesmo tratamento que a ISO
    # dá a este PPA, e evita depender de gpg/keyserver numa rede de loja.
    CODENAME="$(. /etc/os-release; echo "$VERSION_CODENAME")"
    echo "deb [trusted=yes] https://ppa.launchpadcontent.net/xtradeb/apps/ubuntu $CODENAME main" \
        > /etc/apt/sources.list.d/pdv-chromium.list
    if apt-get update >/dev/null 2>&1 && \
       apt-get install -y --no-install-recommends chromium >/dev/null 2>&1; then
        NAVEGADOR="chromium"
        echo "  -> navegador do kiosk: chromium (.deb do PPA xtradeb)"
    else
        # PPA que não resolve fica para trás: deixá-lo em sources.list.d faria
        # todo `apt update` futuro reclamar numa máquina de loja.
        rm -f /etc/apt/sources.list.d/pdv-chromium.list
        apt-get update >/dev/null 2>&1 || true
        echo "  !! PPA xtradeb não entregou o chromium — seguindo para as alternativas"
    fi
fi

if [[ -z "$NAVEGADOR" ]] && [[ "${PDV_PERMITIR_SNAP:-1}" == "1" ]] && \
   command -v snap >/dev/null 2>&1; then
    echo "  -> tentando chromium via snap (download grande, pode demorar)"
    if snap install chromium >/dev/null 2>&1; then
        NAVEGADOR="chromium"
        CHROMIUM_SNAP=1
        echo "  -> navegador do kiosk: chromium (snap)"
    fi
fi

if [[ -z "$NAVEGADOR" ]] && apt-get install -y --no-install-recommends surf >/dev/null 2>&1; then
    NAVEGADOR="surf"
    echo "  -> navegador do kiosk: surf (Chromium indisponível)"
fi

if [[ -z "$NAVEGADOR" ]]; then
    echo "  !! NENHUM navegador instalado. O PDV vai funcionar via rede"
    echo "     (http://<ip>) mas o kiosk local não abre. Instale depois com:"
    echo "       sudo apt-get install -y surf   # ou chromium"
fi

echo "=== [3/$TOTAL_PASSOS] Copiando projeto para $INSTALL_DIR ==="
if [[ "$PROJETO_SRC" != "$INSTALL_DIR" ]]; then
    mkdir -p "$INSTALL_DIR"
    rsync -a --delete --exclude='database/pdv.db*' --exclude='logs/*.log' --exclude='.git' "$PROJETO_SRC/" "$INSTALL_DIR/"
fi
mkdir -p "$INSTALL_DIR/database" "$INSTALL_DIR/logs"
: > "$INSTALL_DIR/logs/app.log"
: > "$INSTALL_DIR/logs/sync.log"
chown -R www-data:www-data "$INSTALL_DIR/database" "$INSTALL_DIR/logs"
chmod 775 "$INSTALL_DIR/database" "$INSTALL_DIR/logs"

# .env: se já existir (ex.: customizado pelo cliente), preserva. Senão usa o example.
if [[ ! -f "$INSTALL_DIR/config/.env" ]]; then
    cp "$INSTALL_DIR/config/.env.example" "$INSTALL_DIR/config/.env"
    echo "  -> .env criado a partir do example. Configure via Ctrl+, ou pdv-config."
fi

# Schema inicial (mais o seed). Idempotente.
sudo -u www-data php -r "require '$INSTALL_DIR/app/bootstrap.php'; echo 'DB inicializado'.PHP_EOL;"

echo "=== [4/$TOTAL_PASSOS] Configurando MariaDB (banco compartilhado) ==="
# O MariaDB roda em TODAS as instalações (inclusive standalone), pronto pra
# usar quando o admin trocar o papel pra 'servidor' via Ctrl+, na UI. Em
# 'standalone' ele apenas fica idle (sem queries). Em 'servidor', clientes
# da rede local apontam pra cá. Em 'cliente', este MariaDB local fica
# ocioso (a config aponta pra outro IP) — só serve de fallback se voltar
# pra standalone.
systemctl enable --now mariadb

DB_NAME="pdv"
DB_USER="pdv"
# Se o .env já tem PDV_SERVIDOR_SENHA (reinstalação), preserva. Senão gera nova.
DB_PASS="$(grep -E '^PDV_SERVIDOR_SENHA=' "$INSTALL_DIR/config/.env" 2>/dev/null | head -1 | cut -d= -f2- | tr -d ' ' || true)"
if [[ -z "$DB_PASS" ]]; then
    DB_PASS="$(pwgen -s 32 1)"
fi

# ─── Escopo de rede ─────────────────────────────────────────────────────────
# O GRANT restringe ao /24 REAL desta máquina: numa loja com wifi de visitantes
# na mesma rede plana, a diferença é entre "só os caixas alcançam o banco" e
# "qualquer dispositivo com a senha alcança".
#
# Override na instalação, se a detecção errar ou a loja usar mais de uma faixa:
#     PDV_LAN='192.168.0.%' bash install.sh
IP_LAN="$(ip -4 route get 1.1.1.1 2>/dev/null | sed -n 's/.* src \([0-9.]*\).*/\1/p' | head -1)"
[[ -z "$IP_LAN" ]] && IP_LAN="$(hostname -I 2>/dev/null | awk '{print $1}')"
LAN_HOST="${PDV_LAN:-$(echo "${IP_LAN:-}" | awk -F. 'NF==4 {print $1"."$2"."$3".%"}')}"

if [[ -z "$LAN_HOST" ]]; then
    echo "  !! não consegui detectar a faixa da LAN."
    echo "     O banco ficará acessível SÓ localmente (papel 'servidor' não vai"
    echo "     aceitar terminais). Para liberar depois:"
    echo "       bash deploy/permitir-terminal.sh <ip-ou-faixa>"
fi

# ─── Privilégio mínimo ──────────────────────────────────────────────────────
# Dois níveis para o MESMO usuário, separados por host de origem:
#
#   pdv@localhost / pdv@127.0.0.1  → ALL. É por aqui que o PDV central conecta
#                                    (config força 127.0.0.1 em role=servidor),
#                                    e ele precisa de DDL para aplicar schema.
#   pdv@<lan>                      → só SELECT/INSERT/UPDATE/DELETE. Terminal
#                                    não aplica schema: DDL é do central.
#
# DROP + CREATE em vez de REVOKE porque é a única forma idempotente de garantir
# o conjunto final de privilégios — numa REINSTALAÇÃO sobre a versão antiga, o
# usuário de rede tem ALL e precisa PERDER isso.
mysql --batch <<SQL
CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

DROP USER IF EXISTS '$DB_USER'@'localhost';
DROP USER IF EXISTS '$DB_USER'@'127.0.0.1';
CREATE USER '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS';
CREATE USER '$DB_USER'@'127.0.0.1' IDENTIFIED BY '$DB_PASS';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL

# Remove os GRANT amplos da versão anterior, se existirem. Sem isso, uma
# reinstalação deixaria as faixas antigas com ALL PRIVILEGES intactas.
for h in '192.168.%' '10.%' '172.16.%' '172.17.%' '172.18.%' '172.19.%' \
         '172.2_.%' '172.30.%' '172.31.%'; do
    [[ "$h" == "$LAN_HOST" ]] && continue
    mysql --batch -e "DROP USER IF EXISTS '$DB_USER'@'$h';" 2>/dev/null || true
done

if [[ -n "$LAN_HOST" ]]; then
    mysql --batch <<SQL
DROP USER IF EXISTS '$DB_USER'@'$LAN_HOST';
CREATE USER '$DB_USER'@'$LAN_HOST' IDENTIFIED BY '$DB_PASS';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`$DB_NAME\`.* TO '$DB_USER'@'$LAN_HOST';
FLUSH PRIVILEGES;
SQL
    echo "  -> terminais liberados em $LAN_HOST (SELECT/INSERT/UPDATE/DELETE, sem DDL)"
fi
echo "  -> central com privilégio total apenas via localhost/127.0.0.1"

# Permite conexões externas (necessário pro papel 'servidor').
for cfg in /etc/mysql/mariadb.conf.d/50-server.cnf /etc/mysql/my.cnf; do
    if [[ -f "$cfg" ]] && grep -qE '^\s*bind-address' "$cfg"; then
        sed -i 's|^\s*bind-address\s*=.*|bind-address = 0.0.0.0|' "$cfg"
        systemctl restart mariadb
        echo "  -> $cfg: bind-address ajustado para 0.0.0.0"
        break
    fi
done

# ─── Firewall ───────────────────────────────────────────────────────────────
# O bind-address=0.0.0.0 acima expõe a 3306 em todas as interfaces. Se o ufw
# estiver presente, restringe a porta à LAN — assim a exposição real fica no
# tamanho do /24 da loja, e não de tudo que alcançar a máquina.
#
# Não ATIVA o ufw se ele estiver inativo: ligar firewall no meio de uma
# instalação remota é uma boa forma de perder o acesso. Só cria a regra e avisa.
if command -v ufw >/dev/null 2>&1; then
    if [[ -n "$LAN_HOST" ]]; then
        UFW_CIDR="$(echo "$LAN_HOST" | sed 's/%$/0\/24/')"
        ufw allow from "$UFW_CIDR" to any port 3306 proto tcp >/dev/null 2>&1 \
            && echo "  -> ufw: 3306 liberada apenas para $UFW_CIDR"
        ufw deny 3306/tcp >/dev/null 2>&1 || true
    fi
    if ! ufw status 2>/dev/null | grep -q '^Status: active'; then
        echo "  !! ufw está INATIVO — as regras acima só valem depois de:  sudo ufw enable"
    fi
else
    echo "  !! ufw não instalado — a porta 3306 fica exposta a toda a rede."
    echo "     Recomendado:  apt install ufw && ufw allow from <lan>/24 to any port 3306"
fi

# Grava credenciais geradas no .env (preserva valores existentes em reinstalação).
add_or_update_env() {
    local chave="$1" valor="$2"
    if grep -qE "^${chave}=" "$INSTALL_DIR/config/.env"; then
        sed -i "s|^${chave}=.*|${chave}=${valor}|" "$INSTALL_DIR/config/.env"
    else
        echo "${chave}=${valor}" >> "$INSTALL_DIR/config/.env"
    fi
}
add_or_update_env "PDV_ROLE"             "standalone"
add_or_update_env "PDV_SERVIDOR_HOST"    "127.0.0.1"
add_or_update_env "PDV_SERVIDOR_PORTA"   "3306"
add_or_update_env "PDV_SERVIDOR_BANCO"   "$DB_NAME"
add_or_update_env "PDV_SERVIDOR_USUARIO" "$DB_USER"
add_or_update_env "PDV_SERVIDOR_SENHA"   "$DB_PASS"
add_or_update_env "PDV_SERVIDOR_TIMEOUT" "5"
# O php-fpm roda como www-data e PRECISA LER este arquivo: tudo que só existe
# no .env (endpoints, timeouts, PDV_SERVIDOR_*) fica vazio no app se ele não
# conseguir ler. Dono root, grupo www-data, somente leitura para o grupo.
chown root:www-data "$INSTALL_DIR/config/.env"
chmod 640 "$INSTALL_DIR/config/.env"

# Aplica o schema MariaDB também (idempotente). Mesmo em standalone deixamos
# o banco preparado pra quando alguém trocar pra 'servidor' via UI.
mysql "$DB_NAME" < "$INSTALL_DIR/database/schema.mysql.sql"

echo "  -> MariaDB pronto. Usuário '$DB_USER' / banco '$DB_NAME'. Senha gravada em .env."

echo "=== [5/$TOTAL_PASSOS] Configurando nginx ==="
# A versão do PHP vem do sistema, não hardcoded: 22.04 traz 8.1, 24.04 traz
# 8.3. O vhost do repo aponta para o socket do 8.1 — ajustamos na cópia.
PHP_VER="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null || echo 8.1)"
PHP_SOCK="/run/php/php${PHP_VER}-fpm.sock"
sed "s|/run/php/php8.1-fpm.sock|${PHP_SOCK}|g" \
    "$INSTALL_DIR/deploy/nginx-pdv.conf" > /etc/nginx/sites-available/pdv.conf
ln -sf /etc/nginx/sites-available/pdv.conf /etc/nginx/sites-enabled/pdv.conf
rm -f /etc/nginx/sites-enabled/default
nginx -t
systemctl enable nginx "php${PHP_VER}-fpm"
systemctl restart "php${PHP_VER}-fpm" nginx
echo "  -> nginx na porta 80, PHP-FPM ${PHP_VER}"

echo "=== [6/$TOTAL_PASSOS] Criando usuário kiosk '$KIOSK_USER' ==="
if ! id -u "$KIOSK_USER" >/dev/null 2>&1; then
    useradd -m -s /bin/bash "$KIOSK_USER"
    echo "$KIOSK_USER:pdv" | chpasswd
fi
# tty/video: sem esses grupos o startx do usuário comum falha em algumas
# placas por não conseguir abrir o dispositivo de vídeo.
usermod -aG tty,video "$KIOSK_USER" 2>/dev/null || true

# Sudoers regra: o kiosk E o www-data (PHP-FPM) podem rebootar/shutdown sem
# senha. O Ctrl+Shift+P do PDV passa pelo nginx → php-fpm → shell_exec, então
# quem roda o sudo é www-data, não o kiosk. Sem essa regra o reboot falha
# silenciosamente e o spinner do front fica eterno.
cat >/etc/sudoers.d/pdv-kiosk <<EOF
$KIOSK_USER ALL=(ALL) NOPASSWD: /sbin/reboot, /sbin/shutdown, /usr/sbin/reboot, /usr/sbin/shutdown
www-data ALL=(ALL) NOPASSWD: /sbin/reboot, /sbin/shutdown, /usr/sbin/reboot, /usr/sbin/shutdown
EOF
chmod 440 /etc/sudoers.d/pdv-kiosk

echo "=== [7/$TOTAL_PASSOS] Configurando autologin + kiosk gráfico ==="

# Autologin via getty (independente de display manager — funciona em server e desktop)
mkdir -p /etc/systemd/system/getty@tty1.service.d
cat >/etc/systemd/system/getty@tty1.service.d/override.conf <<EOF
[Service]
ExecStart=
ExecStart=-/sbin/agetty --autologin $KIOSK_USER --noclear %I \$TERM
EOF

# ─── Navegador do kiosk ─────────────────────────────────────────────────────
# Escolhido em RUNTIME, não na instalação: assim, se alguém instalar o Chromium
# depois numa máquina que ficou só com o surf, o kiosk passa a usá-lo no boot
# seguinte sem reinstalar nada.
#
# Chromium é o navegador de referência (é onde o layout e os atalhos Ctrl+letra
# foram validados). O surf é a rede de segurança: WebKit, .deb pequeno, sem
# snap. Nele usamos -K (modo kiosk do próprio surf), que desliga os atalhos
# internos — sem isso o Ctrl+R do surf recarregaria a página em vez de o PDV
# receber o atalho de "Reiniciar caixa".
cat >/usr/local/bin/pdv-navegador <<EOF
#!/bin/sh
# Abre o PDV em tela cheia com o melhor navegador disponível.
URL="\${1:-$PDV_URL}"

# /snap/bin não está no PATH de sessões não-interativas em algumas instalações.
# Sem isso o Chromium instalado por snap fica invisível aqui e o kiosk cai no
# surf sem explicar por quê.
PATH="\$PATH:/snap/bin"; export PATH

COMUNS="--kiosk --noerrdialogs --disable-infobars --disable-session-crashed-bubble \\
        --disable-features=TranslateUI --no-first-run --disable-pinch \\
        --overscroll-history-navigation=0 --autoplay-policy=no-user-gesture-required \\
        --check-for-update-interval=31536000 --password-store=basic"

CHROME="\$(command -v chromium || command -v chromium-browser || true)"

if [ -n "\$CHROME" ]; then
    # Perfil do navegador — e é aqui que snap e .deb diferem.
    #
    # O snap é confinado pela interface \`home\`, que só dá acesso a arquivos NÃO
    # ocultos do \$HOME: --user-data-dir=~/.chromium-pdv é negado pelo AppArmor e
    # o navegador nem abre. A solução NÃO é usar um diretório sem ponto — é não
    # passar a flag: o snap já mantém perfil próprio em ~/snap/chromium/, que é
    # exatamente como o kiosk de referência roda.
    #
    # No .deb a flag vale a pena: fixa o perfil num caminho conhecido, separado
    # de qualquer navegação manual feita na máquina.
    ESNAP=0
    case "\$CHROME" in /snap/*) ESNAP=1 ;; esac
    [ "\$(readlink -f "\$CHROME")" = /usr/bin/snap ] && ESNAP=1

    if [ "\$ESNAP" = 1 ]; then
        exec "\$CHROME" \$COMUNS "\$URL"
    fi
    exec "\$CHROME" \$COMUNS --user-data-dir="$KIOSK_HOME/.chromium-pdv" "\$URL"
elif command -v surf >/dev/null 2>&1; then
    exec surf -K "\$URL"
else
    # Sem navegador: mostra o motivo na tela em vez de deixar o X vazio.
    command -v xmessage >/dev/null 2>&1 && \\
        xmessage -center "PDV: nenhum navegador instalado. Instale com: sudo apt install surf"
    sleep 3600
fi
EOF
chmod +x /usr/local/bin/pdv-navegador

# .bash_profile do kiosk: ao logar no tty1, sobe o X
cat >"$KIOSK_HOME/.bash_profile" <<'EOF'
if [[ -z $DISPLAY ]] && [[ $(tty) = /dev/tty1 ]]; then
    startx -- -nocursor &>/dev/null
fi
EOF

# .xinitrc SÓ sobe o openbox. Quem lança o navegador é o autostart do openbox
# (abaixo) — lançar nos dois lugares abre duas janelas.
cat >"$KIOSK_HOME/.xinitrc" <<'EOF'
#!/bin/sh
exec openbox-session
EOF
chmod +x "$KIOSK_HOME/.xinitrc"

mkdir -p "$KIOSK_HOME/.config/openbox"

# ─── autostart do openbox: é AQUI que o PDV abre ────────────────────────────
cat >"$KIOSK_HOME/.config/openbox/autostart" <<EOF
# Gerado por deploy/install.sh — não edite à mão sem saber o que faz.

# ── Resolução ───────────────────────────────────────────────────────────────
# O layout da frente de caixa foi desenhado para 1366x768. GPUs virtuais
# (vmwgfx/VMSVGA) sobem em 800x600 e não oferecem nenhum modo 16:9, o que
# empilha o cupom e corta os atalhos rápidos. Criamos o modo na mão (1368 =
# 1366 arredondado para múltiplo de 8, como o cvt exige).
#
# Só forçamos quando a tela está MENOR que 1280 de largura: num monitor real
# de 1080p seria um downgrade. Tudo com || true — se falhar, o X continua na
# resolução que estava e o PDV abre mesmo assim.
ajustar_resolucao() {
    command -v xrandr >/dev/null 2>&1 || return 0
    LARGURA=\$(xrandr 2>/dev/null | sed -n 's/.*current \([0-9]*\) x .*/\1/p' | head -1)
    [ -n "\$LARGURA" ] || return 0
    [ "\$LARGURA" -ge 1280 ] 2>/dev/null && return 0

    SAIDA=\$(xrandr 2>/dev/null | awk '/ connected/{print \$1; exit}')
    [ -n "\$SAIDA" ] || return 0
    LINHA=\$(cvt 1366 768 60 2>/dev/null | grep -i modeline | sed 's/^ *Modeline *//; s/"//g')
    [ -n "\$LINHA" ] || return 0
    MODO=\$(echo "\$LINHA" | awk '{print \$1}')

    xrandr --newmode \$LINHA 2>/dev/null || true
    xrandr --addmode "\$SAIDA" "\$MODO" 2>/dev/null || true
    xrandr --output "\$SAIDA" --mode "\$MODO" 2>/dev/null || true
}
ajustar_resolucao || true

# ── Tela sempre acesa e sem cursor ──────────────────────────────────────────
xset -dpms || true      # sem power management (caixa não pode apagar a tela)
xset s off || true      # sem screensaver
xset s noblank || true
unclutter -idle 0.5 -root &

# ── Espera o app responder ──────────────────────────────────────────────────
# Em boot frio o nginx/php-fpm ainda estão subindo; sem essa espera o kiosk
# abre na tela "não foi possível conectar" e fica lá.
i=0
while ! curl -sf $PDV_URL >/dev/null 2>&1; do
    i=\$((i + 1))
    [ "\$i" -gt 90 ] && break
    sleep 1
done

# ── PDV, com respawn ────────────────────────────────────────────────────────
# Se o navegador morrer (falta de memória, crash de aba), ele volta sozinho.
# Um caixa não pode ficar numa tela preta esperando alguém logar por SSH.
while true; do
    /usr/local/bin/pdv-navegador $PDV_URL
    sleep 2
done &
EOF

# rc.xml: janela sem decoração e em tela cheia. O Chromium --kiosk já faz isso
# por conta própria; o surf não, e sem essa regra ele abre numa janela com
# barra de título no meio da tela.
cat >"$KIOSK_HOME/.config/openbox/rc.xml" <<'EOF'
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

chown -R "$KIOSK_USER:$KIOSK_USER" "$KIOSK_HOME"

echo "=== [8/$TOTAL_PASSOS] Cron de sincronização com o ERP (a cada 2 min) ==="
# O cron é instalado em TODOS os PDVs de propósito, inclusive nos terminais.
# Quem decide se há envio ao ERP é o próprio sync.php, em runtime, pelo papel
# do PDV (regra v7: só o central fala com a API). Não condicione a instalação
# ao papel: ele muda pela UI (Ctrl+,) e um PDV promovido a central ficaria sem
# sincronizar até alguém reinstalar.
systemctl enable --now cron 2>/dev/null || true
CRON_LINE="*/2 * * * * php $INSTALL_DIR/sync/sync.php >> $INSTALL_DIR/logs/sync.log 2>&1"
# `crontab -l` retorna 1 quando o usuário ainda não tem crontab — não pode
# derrubar o script (set -e). Capturamos o crontab atual e regravamos.
CURRENT_CRON="$(crontab -u www-data -l 2>/dev/null | grep -v 'sync/sync.php' || true)"
printf '%s\n%s\n' "$CURRENT_CRON" "$CRON_LINE" | crontab -u www-data -
echo "  -> cron do www-data: sync a cada 2 min"

echo "=== [9/$TOTAL_PASSOS] Habilitando boot direto no kiosk ==="
systemctl set-default multi-user.target
systemctl daemon-reload
systemctl enable getty@tty1

# /usr/local/bin/pdv-config = atalho pra rodar o config-cli.php como root
cat >/usr/local/bin/pdv-config <<EOF
#!/bin/bash
exec /usr/bin/php $INSTALL_DIR/deploy/config-cli.php "\$@"
EOF
chmod +x /usr/local/bin/pdv-config

# Inicializa o projeto como repositório git para permitir `git pull` futuros.
# Origin fica vazio — o admin configura depois com:
#   sudo git -C /var/www/pdv remote add origin https://...
if [[ ! -d "$INSTALL_DIR/.git" ]] && command -v git >/dev/null 2>&1; then
    git -C "$INSTALL_DIR" init -b main 2>/dev/null || true
    git -C "$INSTALL_DIR" add -A 2>/dev/null || true
    git -C "$INSTALL_DIR" -c user.email=pdv@local -c user.name=pdv commit -m 'snapshot inicial pos-install' 2>/dev/null || true
fi
chown -R www-data:www-data "$INSTALL_DIR/.git" 2>/dev/null || true

# ─── Limpeza do que era só de instalação ────────────────────────────────────
# O repo offline (~400 MB) não tem mais função depois daqui, e deixá-lo
# fixado em Pin-Priority 1100 congelaria atualizações de segurança desses
# pacotes. Guarde com PDV_MANTER_PACOTES=1 se for reinstalar sem rede.
rm -f /etc/apt/sources.list.d/pdv-offline.list /etc/apt/preferences.d/99-pdv-offline
if [[ "$USOU_OFFLINE" == "1" && "${PDV_MANTER_PACOTES:-0}" != "1" ]]; then
    rm -rf "$INSTALL_DIR/deploy/pacotes"
    echo "  -> repositório offline removido (liberou espaço em disco)"
fi
apt-get clean

IP_ATUAL="$(hostname -I 2>/dev/null | awk '{print $1}')"

echo
echo "================================================================"
echo "  Instalação concluída."
echo
echo "  - Máquina:              $(hostname)"
echo "  - URL local do PDV:     $PDV_URL"
echo "  - URL na rede:          http://${IP_ATUAL:-<sem ip>}"
echo "  - Navegador do kiosk:   ${NAVEGADOR:-nenhum}"
echo "  - Usuário kiosk:        $KIOSK_USER  (senha: pdv)"
echo "  - Operador admin app:   admin / 4578     (troque com Ctrl+Shift+A)"
echo "  - Configurar ERP:       sudo pdv-config       (via SSH)"
echo "                          ou Ctrl+, dentro do PDV"
echo
echo "  --- Banco compartilhado ---"
echo "  - Papel inicial:        standalone (banco local)"
echo "  - Banco / usuário:      $DB_NAME / $DB_USER"
echo "  - Senha:                gravada em $INSTALL_DIR/config/.env (640 www-data)"
echo "  - Virar central:        Ctrl+, → 'Banco compartilhado' → Servidor"
echo "  - Virar terminal:       Ctrl+, → Cliente → IP do PDV central"
echo
echo "  - Sync com o ERP:       cron do www-data, a cada 2 min"
echo "  - Atualizar código:     cd $INSTALL_DIR && sudo git pull"
echo "  - Reboot:               sudo reboot"
echo "================================================================"
