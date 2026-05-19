#!/bin/bash
#
# Instalador do PDV em Ubuntu 22.04 / 24.04 LTS limpo.
#
# Uso:
#   sudo bash install.sh                        # instala do repo /var/www/pdv corrente
#   sudo bash install.sh /caminho/do/projeto    # instala de outro diretório
#
# O que faz:
#   1. Instala dependências (nginx, php-fpm, sqlite, chromium)
#   2. Copia o projeto para /var/www/pdv (se ainda não estiver)
#   3. Configura nginx vhost na porta 80
#   4. Cria usuário "pdv" com autologin (kiosk)
#   5. Configura Chromium em modo --kiosk apontando para http://localhost
#   6. Habilita serviços no boot
#
# Pré-requisitos:
#   - Ubuntu 22.04+ desktop ou server
#   - Conexão à internet (1ª execução baixa pacotes)
#   - Executado como root (sudo)

set -euo pipefail

PROJETO_SRC="${1:-/var/www/pdv}"
INSTALL_DIR="/var/www/pdv"
KIOSK_USER="pdv"
KIOSK_HOME="/home/$KIOSK_USER"
PDV_URL="http://localhost"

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

echo "=== [1/7] Instalando pacotes do sistema ==="
export DEBIAN_FRONTEND=noninteractive
apt-get update
# php8.1-mysql é o driver pdo_mysql — necessário pra v6 (banco compartilhado
# entre PDVs). Mesmo em modo standalone (default) ele fica instalado, pra que
# o admin possa trocar pra cliente/servidor depois sem reinstalar pacotes.
apt-get install -y --no-install-recommends \
    nginx \
    php8.1-fpm php8.1-sqlite3 php8.1-mysql php8.1-curl php8.1-mbstring php8.1-xml \
    sqlite3 \
    mariadb-server \
    chromium-browser \
    xserver-xorg xinit openbox \
    unclutter \
    git \
    curl ca-certificates pwgen

echo "=== [2/7] Copiando projeto para $INSTALL_DIR ==="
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
    echo "  -> .env criado a partir do example. Edite após a instalação se precisar."
fi

# Schema inicial (mais o seed). Idempotente.
sudo -u www-data php -r "require '$INSTALL_DIR/app/bootstrap.php'; echo 'DB inicializado'.PHP_EOL;"

echo "=== [3/7] Configurando MariaDB (v6 — banco compartilhado) ==="
# O MariaDB roda em TODAS as instalações (inclusive standalone), pronto pra
# usar quando o admin trocar o papel pra 'servidor' via Ctrl+, na UI. Em
# 'standalone' ele apenas fica idle (sem queries). Em 'servidor', clientes
# da rede local apontam pra cá. Em 'cliente', este MariaDB local fica
# ocioso (a config aponta pra outro IP) — só serve de fallback se voltar
# pra standalone.
systemctl enable --now mariadb

# Cria banco e usuário com GRANT pra rede local (192.168.%, 10.%, 172.16-31.%).
# Senha aleatória persistida no .env — o admin pode alterar via 'pdv-config'
# ou via SQL direto se precisar.
DB_NAME="pdv"
DB_USER="pdv"
# Se o .env já tem PDV_SERVIDOR_SENHA (reinstalação), preserva. Senão gera nova.
DB_PASS="$(grep -E '^PDV_SERVIDOR_SENHA=' "$INSTALL_DIR/config/.env" 2>/dev/null | head -1 | cut -d= -f2- | tr -d ' ' || true)"
if [[ -z "$DB_PASS" ]]; then
    DB_PASS="$(pwgen -s 32 1)"
fi

mysql --batch <<SQL
CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$DB_USER'@'localhost'      IDENTIFIED BY '$DB_PASS';
CREATE USER IF NOT EXISTS '$DB_USER'@'127.0.0.1'      IDENTIFIED BY '$DB_PASS';
CREATE USER IF NOT EXISTS '$DB_USER'@'192.168.%'      IDENTIFIED BY '$DB_PASS';
CREATE USER IF NOT EXISTS '$DB_USER'@'10.%'           IDENTIFIED BY '$DB_PASS';
CREATE USER IF NOT EXISTS '$DB_USER'@'172.16.%'       IDENTIFIED BY '$DB_PASS';
CREATE USER IF NOT EXISTS '$DB_USER'@'172.17.%'       IDENTIFIED BY '$DB_PASS';
CREATE USER IF NOT EXISTS '$DB_USER'@'172.18.%'       IDENTIFIED BY '$DB_PASS';
CREATE USER IF NOT EXISTS '$DB_USER'@'172.19.%'       IDENTIFIED BY '$DB_PASS';
CREATE USER IF NOT EXISTS '$DB_USER'@'172.2_.%'       IDENTIFIED BY '$DB_PASS';
CREATE USER IF NOT EXISTS '$DB_USER'@'172.30.%'       IDENTIFIED BY '$DB_PASS';
CREATE USER IF NOT EXISTS '$DB_USER'@'172.31.%'       IDENTIFIED BY '$DB_PASS';
ALTER USER '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS';
ALTER USER '$DB_USER'@'127.0.0.1' IDENTIFIED BY '$DB_PASS';
ALTER USER '$DB_USER'@'192.168.%' IDENTIFIED BY '$DB_PASS';
ALTER USER '$DB_USER'@'10.%'      IDENTIFIED BY '$DB_PASS';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'127.0.0.1';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'192.168.%';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'10.%';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'172.16.%';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'172.17.%';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'172.18.%';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'172.19.%';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'172.2_.%';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'172.30.%';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'172.31.%';
FLUSH PRIVILEGES;
SQL

# Permite conexões externas (necessário pro papel 'servidor').
# Procura o config certo (10.x usa /etc/mysql/mariadb.conf.d/50-server.cnf
# no Ubuntu 22.04+).
for cfg in /etc/mysql/mariadb.conf.d/50-server.cnf /etc/mysql/my.cnf; do
    if [[ -f "$cfg" ]] && grep -qE '^\s*bind-address' "$cfg"; then
        sed -i 's|^\s*bind-address\s*=.*|bind-address = 0.0.0.0|' "$cfg"
        systemctl restart mariadb
        echo "  -> $cfg: bind-address ajustado para 0.0.0.0"
        break
    fi
done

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
chown www-data:www-data "$INSTALL_DIR/config/.env"
chmod 640 "$INSTALL_DIR/config/.env"

# Aplica o schema MariaDB também (idempotente). Mesmo em standalone deixamos
# o banco preparado pra quando alguém trocar pra 'servidor' via UI.
mysql "$DB_NAME" < "$INSTALL_DIR/database/schema.mysql.sql"

echo "  -> MariaDB pronto. Usuário '$DB_USER' / banco '$DB_NAME'. Senha gravada em .env."

echo "=== [4/7] Configurando nginx ==="
cp "$INSTALL_DIR/deploy/nginx-pdv.conf" /etc/nginx/sites-available/pdv.conf
ln -sf /etc/nginx/sites-available/pdv.conf /etc/nginx/sites-enabled/pdv.conf
rm -f /etc/nginx/sites-enabled/default
nginx -t
systemctl enable nginx php8.1-fpm
systemctl restart php8.1-fpm nginx

echo "=== [5/7] Criando usuário kiosk '$KIOSK_USER' ==="
if ! id -u "$KIOSK_USER" >/dev/null 2>&1; then
    useradd -m -s /bin/bash "$KIOSK_USER"
    echo "$KIOSK_USER:pdv" | chpasswd
    # Sem sudo no kiosk; comandos de reboot/shutdown vão via systemd policies
    # configuradas pelo PDV (ver sistema_acao.php).
fi
# Sudoers regra: o kiosk E o www-data (PHP-FPM) podem rebootar/shutdown sem
# senha. O Ctrl+Shift+P do PDV passa pelo nginx → php-fpm → shell_exec, então
# quem roda o sudo é www-data, não o kiosk. Sem essa regra o reboot falha
# silenciosamente e o spinner do front fica eterno.
cat >/etc/sudoers.d/pdv-kiosk <<EOF
$KIOSK_USER ALL=(ALL) NOPASSWD: /sbin/reboot, /sbin/shutdown, /usr/sbin/reboot, /usr/sbin/shutdown
www-data ALL=(ALL) NOPASSWD: /sbin/reboot, /sbin/shutdown, /usr/sbin/reboot, /usr/sbin/shutdown
EOF
chmod 440 /etc/sudoers.d/pdv-kiosk

echo "=== [6/7] Configurando autologin + Chromium kiosk ==="

# Autologin via getty (independente de display manager — funciona em server e desktop)
mkdir -p /etc/systemd/system/getty@tty1.service.d
cat >/etc/systemd/system/getty@tty1.service.d/override.conf <<EOF
[Service]
ExecStart=
ExecStart=-/sbin/agetty --autologin $KIOSK_USER --noclear %I \$TERM
EOF

# .bash_profile do kiosk: ao logar no tty1, sobe X com openbox + chromium
cat >"$KIOSK_HOME/.bash_profile" <<'EOF'
if [[ -z $DISPLAY ]] && [[ $(tty) = /dev/tty1 ]]; then
    startx -- -nocursor &>/dev/null
fi
EOF

cat >"$KIOSK_HOME/.xinitrc" <<EOF
#!/bin/sh
# Window manager mínimo + sem cursor
xset -dpms          # desativa power management do display
xset s off          # desativa screen blanking
xset s noblank
unclutter -idle 0 & # esconde o cursor
openbox-session &

# Espera o nginx responder antes de abrir o browser (boot inicial pode demorar)
while ! curl -sf $PDV_URL >/dev/null; do sleep 1; done

# Chromium em kiosk full-screen, sem chrome do browser, sem prompts.
exec chromium-browser \\
    --kiosk \\
    --noerrdialogs \\
    --disable-infobars \\
    --disable-session-crashed-bubble \\
    --disable-features=TranslateUI \\
    --no-first-run \\
    --check-for-update-interval=31536000 \\
    --autoplay-policy=no-user-gesture-required \\
    --overscroll-history-navigation=0 \\
    --disable-pinch \\
    --user-data-dir=$KIOSK_HOME/.chromium-pdv \\
    $PDV_URL
EOF
chmod +x "$KIOSK_HOME/.xinitrc"
chown -R "$KIOSK_USER:$KIOSK_USER" "$KIOSK_HOME"

echo "=== [7/7] Habilitando boot direto no kiosk ==="
systemctl set-default multi-user.target
systemctl daemon-reload
systemctl enable getty@tty1

echo "=== Wrapper pdv-config (CLI via SSH) ==="
# /usr/local/bin/pdv-config = atalho pra rodar o config-cli.php como root
cat >/usr/local/bin/pdv-config <<EOF
#!/bin/bash
exec /usr/bin/php $INSTALL_DIR/deploy/config-cli.php "\$@"
EOF
chmod +x /usr/local/bin/pdv-config

# Inicializa o projeto como repositório git para permitir `git pull` futuros.
# Origin fica vazio — o admin configura depois com:
#   sudo git -C /var/www/pdv remote add origin https://...
if [[ ! -d "$INSTALL_DIR/.git" ]]; then
    git -C "$INSTALL_DIR" init -b main 2>/dev/null || true
    git -C "$INSTALL_DIR" add -A 2>/dev/null || true
    git -C "$INSTALL_DIR" -c user.email=pdv@local -c user.name=pdv commit -m 'snapshot inicial pos-install' 2>/dev/null || true
fi
chown -R www-data:www-data "$INSTALL_DIR/.git" 2>/dev/null || true

echo
echo "================================================================"
echo "  Instalação concluída."
echo
echo "  - URL do PDV:           $PDV_URL"
echo "  - Usuário kiosk:        $KIOSK_USER  (senha: pdv)"
echo "  - Operador admin app:   admin / 4578     (troque com Ctrl+Shift+A)"
echo "  - Configurar ERP:       sudo pdv-config       (via SSH)"
echo "                          ou Ctrl+, dentro do PDV"
echo
echo "  --- Banco compartilhado (v6) ---"
echo "  - Papel inicial:        standalone (banco local — funciona como v5)"
echo "  - Banco MariaDB:        $DB_NAME"
echo "  - Usuário MariaDB:      $DB_USER"
echo "  - Senha:                gravada em $INSTALL_DIR/config/.env"
echo "                          (não compartilhe; o arquivo é 640 www-data)"
echo "  - Para virar servidor:  abra Ctrl+, → 'Banco compartilhado' → Servidor"
echo "  - Para virar cliente:   abra Ctrl+, → Cliente → IP do PDV servidor"
echo
echo "  - Atualizar código:     cd $INSTALL_DIR && sudo git pull"
echo "                          (configure origin: sudo git -C $INSTALL_DIR remote add origin <url>)"
echo "  - Reboot:               sudo reboot"
echo "================================================================"
