#!/usr/bin/env bash
#
# verificar-instalacao.sh — conferência de uma instalação de PDV na loja.
#
#   sudo bash deploy/verificar-instalacao.sh
#
# Só LÊ. Não altera configuração, não cria dados de teste, não commita e não
# imprime segredo nenhum (token e senha aparecem como "definido"/"VAZIO").
#
# Saída:
#   0  tudo passou (pode haver avisos)
#   1  há falha — a instalação não está pronta para a loja
#
# Diferente de deploy/verificar-v7.sh, que é a suíte de regressão do
# desenvolvimento: este roda na máquina do cliente, depois do install.sh.

# SEM pipefail, de propósito. Este script é feito de `produtor | grep -q`, e o
# grep sai no primeiro casamento: o produtor morre de SIGPIPE e o pipefail
# transforma acerto em erro. Dava falso "extensão PHP ausente: xml" em ~1 de
# cada 5 execuções, dependendo de quando o php terminava de escrever no pipe.
# Aqui o status que interessa é sempre o do consumidor — o do grep.
set -u

INSTALL_DIR="/var/www/pdv"
cd "$INSTALL_DIR" 2>/dev/null || { echo "ERRO: $INSTALL_DIR não encontrado"; exit 1; }

FALHAS=0
AVISOS=0

ok()     { printf '  \033[32m✓\033[0m %s\n' "$1"; }
falha()  { printf '  \033[31m✗ FALHOU\033[0m %s\n' "$1"; FALHAS=$((FALHAS+1)); }
aviso()  { printf '  \033[33m!\033[0m %s\n' "$1"; AVISOS=$((AVISOS+1)); }
titulo() { printf '\n\033[1m── %s ─────────────────────────────\033[0m\n' "$1"; }

# Lê chave do .env sem expor valor. Precisa de root: o arquivo é 640.
env_valor() {
    grep -E "^$1=" "$INSTALL_DIR/config/.env" 2>/dev/null | head -1 | cut -d= -f2- | tr -d '\r'
}

echo "════════════════════════════════════════════════════════"
echo " Verificação da instalação — $(hostname) — $(date '+%Y-%m-%d %H:%M:%S')"
echo "════════════════════════════════════════════════════════"

if [[ $EUID -ne 0 ]]; then
    echo
    echo "AVISO: sem root, as checagens de .env, MariaDB e sudoers vão falhar."
    echo "Rode com: sudo bash deploy/verificar-instalacao.sh"
fi

# ─────────────────────────────────────────────────────────────────────────────
titulo "1. Sistema"

if [[ -r /etc/os-release ]]; then
    DISTRO="$(. /etc/os-release; echo "$PRETTY_NAME")"
    CODENAME="$(. /etc/os-release; echo "$VERSION_CODENAME")"
    case "$CODENAME" in
        jammy|noble) ok "distribuição: $DISTRO" ;;
        *)           aviso "distribuição não homologada: $DISTRO (esperado 22.04 ou 24.04)" ;;
    esac
fi

LIVRE_MB=$(df -Pm / | awk 'NR==2{print $4}')
if [[ "${LIVRE_MB:-0}" -ge 2048 ]]; then
    ok "disco livre em /: ${LIVRE_MB} MB"
else
    aviso "só ${LIVRE_MB} MB livres em / — o banco e os logs crescem"
fi

IP_LAN="$(hostname -I 2>/dev/null | awk '{print $1}')"
if [[ -n "$IP_LAN" ]]; then
    ok "IP na rede: $IP_LAN"
else
    falha "máquina sem IP — nenhum terminal vai alcançar este PDV"
fi

if [[ "$(hostname)" =~ ^(ubuntu|localhost|pdv)$ ]]; then
    aviso "hostname genérico ($(hostname)) — dois PDVs iguais confundem o DHCP da loja"
else
    ok "hostname único: $(hostname)"
fi

# ─────────────────────────────────────────────────────────────────────────────
titulo "2. PHP"

if command -v php >/dev/null 2>&1; then
    PHP_VER="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')"
    ok "php cli $PHP_VER"
    # Captura a lista UMA vez, em variável: não repete 6 processos php e não
    # depende de nenhuma opção de shell para ser determinístico.
    PHP_MODULOS="$(php -m 2>/dev/null)"
    for ext in pdo_sqlite pdo_mysql curl mbstring json; do
        if grep -qix "$ext" <<<"$PHP_MODULOS"; then
            ok "extensão $ext"
        else
            falha "extensão PHP ausente: $ext"
        fi
    done
    # No `php -m` o XML aparece como "SimpleXML" e/ou "xml"; qualquer um serve.
    if grep -qiE '^(xml|SimpleXML)$' <<<"$PHP_MODULOS"; then
        ok "extensão xml"
    else
        falha "extensão PHP ausente: xml"
    fi
else
    falha "php cli não instalado — o cron do sync e o bootstrap não rodam"
    PHP_VER=""
fi

# ─────────────────────────────────────────────────────────────────────────────
titulo "3. Servidor web"

for svc in nginx "php${PHP_VER}-fpm"; do
    [[ -z "$PHP_VER" && "$svc" != nginx ]] && continue
    if systemctl is-active --quiet "$svc"; then
        ok "$svc ativo"
    else
        falha "$svc não está ativo (systemctl status $svc)"
    fi
    if systemctl is-enabled --quiet "$svc" 2>/dev/null; then
        ok "$svc habilitado no boot"
    else
        falha "$svc NÃO sobe no boot — o PDV não volta depois de reiniciar"
    fi
done

if nginx -t >/dev/null 2>&1; then
    ok "configuração do nginx válida"
else
    falha "nginx -t reprovou a configuração"
fi

# O socket do fastcgi tem que existir de verdade: um vhost apontando para o
# socket do PHP errado dá 502 em tudo, e o sintoma na loja é "tela branca".
# Aceita qualquer vhost habilitado que sirva o public/ do PDV — o install.sh
# cria pdv.conf, mas máquinas antigas podem ter outro nome.
# -R (não -r): sites-enabled é feito de symlinks, e o -r minúsculo não os segue.
VHOST="$(grep -RlE '^\s*root\s+/var/www/pdv/public' /etc/nginx/sites-enabled/ 2>/dev/null | head -1)"
if [[ -n "$VHOST" ]]; then
    ok "vhost do PDV habilitado ($(basename "$VHOST"))"
    SOCK="$(grep -oE '/run/php/php[0-9.]+-fpm\.sock' "$VHOST" | head -1)"
    if [[ -n "$SOCK" && -S "$SOCK" ]]; then
        ok "socket do php-fpm existe: $SOCK"
    else
        falha "socket ${SOCK:-<não encontrado no vhost>} não existe — todo PHP responde 502"
    fi
else
    falha "nenhum vhost em /etc/nginx/sites-enabled/ serve /var/www/pdv/public"
fi

HTTP="$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 http://localhost/ 2>/dev/null)"
if [[ "$HTTP" == "200" ]]; then
    ok "http://localhost/ responde 200"
else
    falha "http://localhost/ respondeu ${HTTP:-sem resposta} (esperado 200)"
fi

ESTADO="$(curl -s --max-time 10 http://localhost/api/db_estado.php 2>/dev/null)"
if [[ -n "$ESTADO" ]]; then
    ok "api/db_estado.php responde"
else
    falha "api/db_estado.php sem resposta — o app não está subindo"
fi

# ─────────────────────────────────────────────────────────────────────────────
titulo "4. Banco local (SQLite) e bootstrap"

if [[ -f "$INSTALL_DIR/database/pdv.db" ]]; then
    ok "database/pdv.db existe ($(du -h "$INSTALL_DIR/database/pdv.db" | cut -f1))"
    DONO="$(stat -c '%U:%G' "$INSTALL_DIR/database/pdv.db")"
    if [[ "$DONO" == "www-data:www-data" ]]; then
        ok "dono do banco: $DONO"
    else
        aviso "dono do banco é $DONO (esperado www-data:www-data)"
    fi
    if sudo -u www-data test -w "$INSTALL_DIR/database/pdv.db" 2>/dev/null; then
        ok "www-data escreve no banco"
    else
        falha "www-data NÃO escreve no banco — nenhuma venda vai gravar"
    fi
else
    falha "database/pdv.db não existe — o bootstrap nunca rodou"
fi

# O bootstrap é o teste que mais vale: exercita .env + overrides + schema +
# resolução de papel na mesma ordem que o app usa em cada request.
if [[ -n "$PHP_VER" ]]; then
    BOOT="$(sudo -u www-data php -r '
        ob_start(); require "/var/www/pdv/app/bootstrap.php"; ob_end_clean();
        echo App\Helpers\Database::modo(), "|", App\Helpers\Database::driver();
    ' 2>&1)"
    if [[ "$BOOT" =~ ^(standalone|servidor|cliente_online|cliente_offline)\| ]]; then
        MODO="${BOOT%%|*}"
        DRIVER="${BOOT##*|}"
        ok "bootstrap ok — modo=$MODO driver=$DRIVER"
    else
        falha "bootstrap falhou: $(echo "$BOOT" | head -3 | tr '\n' ' ')"
        MODO=""
    fi

    # ── Identidade da build ──────────────────────────────────────────────────
    # É a resposta para "que versão está nessa máquina?", que antes só dava para
    # obter inspecionando o git por SSH.
    VERSAO_LINHA="$(sudo -u www-data php -r '
        ob_start(); require "/var/www/pdv/app/bootstrap.php"; ob_end_clean();
        echo App\Helpers\Versao::linha();' 2>/dev/null)"
    if [[ -n "$VERSAO_LINHA" ]]; then
        ok "versão: $VERSAO_LINHA"
    else
        aviso "não consegui ler a versão da build (App\\Helpers\\Versao)"
    fi

    # Schema da build × schema gravado no banco primário. Divergência aqui é o
    # que derruba um terminal em contingência com "banco na versão N, precisa da
    # M" — e no central significa que o boot não conseguiu aplicar a migração.
    SCHEMA_BUILD="$(sudo -u www-data php -r '
        ob_start(); require "/var/www/pdv/app/bootstrap.php"; ob_end_clean();
        echo App\Helpers\Versao::schema();' 2>/dev/null)"
    SCHEMA_BANCO="$(sudo -u www-data php -r '
        ob_start(); require "/var/www/pdv/app/bootstrap.php"; ob_end_clean();
        $s = App\Helpers\Database::pdo()->prepare("SELECT valor FROM configuracoes WHERE chave = ?");
        $s->execute(["schema_versao"]);
        echo (string) $s->fetchColumn();' 2>/dev/null)"
    if [[ -n "$SCHEMA_BUILD" && "$SCHEMA_BUILD" == "$SCHEMA_BANCO" ]]; then
        ok "schema do banco em dia (build $SCHEMA_BUILD = banco $SCHEMA_BANCO)"
    elif [[ -n "$SCHEMA_BUILD" && -n "$SCHEMA_BANCO" ]]; then
        falha "schema divergente: build espera $SCHEMA_BUILD, banco está em $SCHEMA_BANCO"
    elif [[ -n "$SCHEMA_BUILD" ]]; then
        falha "banco sem schema_versao gravado — o boot não aplicou o schema"
    fi
else
    MODO=""
    VERSAO_LINHA=""
fi

# ─────────────────────────────────────────────────────────────────────────────
titulo "5. MariaDB (banco compartilhado)"

if systemctl is-active --quiet mariadb; then
    ok "mariadb ativo"
    systemctl is-enabled --quiet mariadb 2>/dev/null \
        && ok "mariadb habilitado no boot" \
        || falha "mariadb NÃO sobe no boot"
else
    falha "mariadb não está ativo"
fi

BIND="$(grep -rhoE '^\s*bind-address\s*=\s*\S+' /etc/mysql/ 2>/dev/null | head -1 | awk -F= '{gsub(/ /,"",$2); print $2}')"
if [[ "$BIND" == "0.0.0.0" ]]; then
    ok "bind-address = 0.0.0.0 (aceita terminais)"
elif [[ -n "$BIND" ]]; then
    if [[ "$MODO" == "servidor" ]]; then
        falha "bind-address = $BIND — como central, nenhum terminal consegue conectar"
    else
        aviso "bind-address = $BIND (só local; ok enquanto este PDV não for central)"
    fi
fi

if [[ $EUID -eq 0 ]]; then
    if mysql --batch -e "SELECT 1" >/dev/null 2>&1; then
        ok "mysql root via socket ok"
        if mysql --batch -N -e "SHOW DATABASES LIKE 'pdv'" 2>/dev/null | grep -q pdv; then
            ok "banco 'pdv' existe"
            TABS=$(mysql --batch -N pdv -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='pdv'" 2>/dev/null)
            if [[ "${TABS:-0}" -ge 8 ]]; then
                ok "schema aplicado ($TABS tabelas)"
            else
                falha "banco 'pdv' com só ${TABS:-0} tabelas — schema.mysql.sql não foi aplicado"
            fi
        else
            falha "banco 'pdv' não existe"
        fi

        # Privilégio mínimo: o usuário de REDE não pode ter DDL. Se tiver, um
        # terminal comprometido derruba o banco da loja inteira.
        while read -r host; do
            [[ -z "$host" ]] && continue
            GRANTS="$(mysql --batch -N -e "SHOW GRANTS FOR 'pdv'@'$host'" 2>/dev/null)"
            case "$host" in
                localhost|127.0.0.1)
                    if echo "$GRANTS" | grep -q 'ALL PRIVILEGES'; then
                        ok "pdv@$host tem ALL (correto: DDL é do central)"
                    else
                        falha "pdv@$host sem ALL — o central não aplica schema"
                    fi
                    ;;
                *)
                    if echo "$GRANTS" | grep -qE 'ALL PRIVILEGES|GRANT OPTION|CREATE|DROP|ALTER'; then
                        falha "pdv@$host tem privilégio de DDL — terminal só pode SELECT/INSERT/UPDATE/DELETE"
                    else
                        ok "pdv@$host restrito a SELECT/INSERT/UPDATE/DELETE"
                    fi
                    ;;
            esac
        done < <(mysql --batch -N -e "SELECT host FROM mysql.user WHERE user='pdv'" 2>/dev/null)
    else
        falha "não consegui conectar no mysql como root"
    fi
fi

# ─────────────────────────────────────────────────────────────────────────────
titulo "6. Configuração (.env)"

ENVF="$INSTALL_DIR/config/.env"
if [[ -f "$ENVF" ]]; then
    PERM="$(stat -c '%a %U:%G' "$ENVF")"
    if [[ "$PERM" == "640 root:www-data" ]]; then
        ok "config/.env com permissão correta ($PERM)"
    else
        aviso "config/.env está '$PERM' (esperado '640 root:www-data')"
    fi

    API_URL="$(env_valor API_URL)"
    if [[ -z "$API_URL" ]]; then
        falha "API_URL vazia — sem ERP, não há carga de produtos nem envio de venda"
    elif [[ "$API_URL" =~ /api/pdv/?$ ]]; then
        ok "API_URL termina em /api/pdv"
    else
        falha "API_URL não termina em /api/pdv (valor: $API_URL) — todo endpoint dá 404"
    fi

    TOKEN="$(env_valor API_TOKEN)"
    if [[ -z "$TOKEN" || "$TOKEN" == "substitua_pelo_token_real" ]]; then
        falha "API_TOKEN não configurado"
    else
        ok "API_TOKEN definido (${#TOKEN} caracteres)"
    fi

    PDV_ID="$(env_valor PDV_ID)"
    ROLE_ENV="$(env_valor PDV_ROLE)"
    if [[ "$PDV_ID" == "001" || -z "$PDV_ID" ]]; then
        if [[ "$ROLE_ENV" == "standalone" ]]; then
            aviso "PDV_ID ainda no default ('001') — precisa mudar antes de virar central/terminal"
        else
            falha "PDV_ID no default ('001') com papel '$ROLE_ENV' — dois PDVs enxergariam o mesmo caixa"
        fi
    else
        ok "PDV_ID = $PDV_ID"
    fi

    PDV_NOME="$(env_valor PDV_NOME)"
    if [[ -z "$PDV_NOME" ]]; then
        falha "PDV_NOME vazio — o ERP resolve ?pdv= por nome e a fila fica pausada"
    elif [[ ${#PDV_NOME} -gt 30 ]]; then
        falha "PDV_NOME tem ${#PDV_NOME} caracteres (limite do ERP: 30)"
    else
        ok "PDV_NOME = $PDV_NOME (${#PDV_NOME} chars)"
    fi

    SENHA_DB="$(env_valor PDV_SERVIDOR_SENHA)"
    [[ -n "$SENHA_DB" ]] && ok "PDV_SERVIDOR_SENHA definida" \
                         || falha "PDV_SERVIDOR_SENHA vazia — nenhum acesso ao banco compartilhado"
else
    falha "config/.env não existe"
fi

# Overrides do SQLite VENCEM o .env. Conferir só o .env engana: a UI (Ctrl+,)
# grava em configuracoes.env.* e é esse valor que o app usa.
if [[ -f "$INSTALL_DIR/database/pdv.db" ]] && command -v sqlite3 >/dev/null 2>&1; then
    OVR="$(sqlite3 "$INSTALL_DIR/database/pdv.db" \
        "SELECT chave FROM configuracoes WHERE chave LIKE 'env.%' ORDER BY chave" 2>/dev/null | tr '\n' ' ')"
    [[ -n "$OVR" ]] && aviso "overrides gravados pela UI (vencem o .env): $OVR" \
                    || ok "sem overrides na UI — o .env é a verdade"
fi

# ─────────────────────────────────────────────────────────────────────────────
titulo "7. Papel deste PDV"

case "$MODO" in
    standalone)
        aviso "papel: standalone (banco local, isolado). Se esta loja tem mais de um PDV, configure central/terminal"
        ;;
    servidor)
        ok "papel: servidor (central da loja)"
        if ss -tlnH 'sport = :3306' 2>/dev/null | grep -qE '0\.0\.0\.0|\*|\[::\]'; then
            ok "3306 escutando na rede"
        else
            falha "3306 não está escutando na rede — terminais não conectam"
        fi
        ;;
    cliente_online)
        ok "papel: cliente, conectado ao central ($(env_valor PDV_SERVIDOR_HOST))"
        ;;
    cliente_offline)
        MOTIVO="$(sudo -u www-data php -r '
            ob_start(); require "/var/www/pdv/app/bootstrap.php"; ob_end_clean();
            echo App\Helpers\Database::ultimoErroConexao() ?? "sem detalhe";' 2>/dev/null)"
        falha "papel: cliente EM CONTINGÊNCIA — não alcança o central. Motivo: $MOTIVO"
        ;;
esac

# ─────────────────────────────────────────────────────────────────────────────
titulo "8. Kiosk (boot direto no PDV)"

if id -u pdv >/dev/null 2>&1; then
    ok "usuário kiosk 'pdv' existe"
else
    falha "usuário 'pdv' não existe — não há sessão gráfica para autologin"
fi

# Qualquer drop-in serve: o install.sh grava `override.conf`, mas instalações
# feitas à mão usam `autologin.conf` — o systemd lê todos os .conf do diretório,
# e checar só um nome dava falso negativo em máquina que funciona.
AUTOLOGIN_DIR=/etc/systemd/system/getty@tty1.service.d
AUTOLOGIN="$(grep -rls -- '--autologin pdv' "$AUTOLOGIN_DIR" 2>/dev/null | head -1)"
if [[ -n "$AUTOLOGIN" ]]; then
    ok "autologin do tty1 configurado ($(basename "$AUTOLOGIN"))"
else
    falha "autologin ausente em $AUTOLOGIN_DIR/*.conf — a máquina para no login de texto"
fi

if [[ "$(systemctl get-default)" == "multi-user.target" ]]; then
    ok "target padrão: multi-user.target"
else
    aviso "target padrão é $(systemctl get-default) (esperado multi-user.target)"
fi
systemctl is-enabled --quiet getty@tty1 2>/dev/null \
    && ok "getty@tty1 habilitado" \
    || falha "getty@tty1 desabilitado — sem autologin no boot"

for f in /home/pdv/.bash_profile /home/pdv/.xinitrc /home/pdv/.config/openbox/autostart; do
    [[ -f "$f" ]] && ok "$(basename "$f") presente" || falha "$f ausente"
done

# É o autostart do openbox que abre o navegador — NÃO o .xinitrc. Depurar boot
# de kiosk no arquivo errado já custou uma sessão inteira.
AUTOSTART=/home/pdv/.config/openbox/autostart
if grep -q pdv-navegador "$AUTOSTART" 2>/dev/null; then
    ok "autostart do openbox chama pdv-navegador"
    if [[ -x /usr/local/bin/pdv-navegador ]]; then
        ok "/usr/local/bin/pdv-navegador executável"
    else
        falha "autostart chama pdv-navegador, mas /usr/local/bin/pdv-navegador não existe — o X sobe vazio"
    fi
elif grep -qE 'chromium|chromium-browser|surf|firefox' "$AUTOSTART" 2>/dev/null; then
    # Configuração feita à mão, anterior ao pdv-navegador. Abre o PDV, então
    # não é falha — mas perde o respawn (navegador que morre deixa a tela preta
    # até alguém entrar por SSH) e o fallback de navegador.
    aviso "autostart abre o navegador direto, sem pdv-navegador: sem respawn nem fallback"
else
    falha "autostart do openbox não abre navegador nenhum — o X sobe vazio"
fi

if grep -q 'curl -sf' "$AUTOSTART" 2>/dev/null; then
    ok "autostart espera o PDV responder antes de abrir"
else
    aviso "autostart não espera o http://localhost — em boot frio o kiosk abre em 'não foi possível conectar'"
fi

# Resolve na MESMA ordem do pdv-navegador (chromium → chromium-browser → surf,
# com /snap/bin no PATH). Um relatório que aponta outro binário que o do kiosk
# real é pior que relatório nenhum: na 22.04, /usr/bin/chromium-browser existe
# como wrapper do snap e enganaria a checagem de perfil confinado.
NAV="$(PATH="$PATH:/snap/bin" command -v chromium 2>/dev/null \
    || PATH="$PATH:/snap/bin" command -v chromium-browser 2>/dev/null \
    || command -v surf 2>/dev/null || true)"
if [[ -n "$NAV" ]]; then
    ok "navegador do kiosk: $NAV"
    [[ "$(readlink -f "$NAV")" == /usr/bin/snap ]] && NAV=/snap/bin/chromium
    case "$NAV" in
        /snap/bin/chromium)
            # Snap confinado pela interface `home`: --user-data-dir apontando
            # para diretório OCULTO é negado pelo AppArmor e o navegador não
            # abre. O certo é não passar a flag — o snap usa ~/snap/chromium/.
            # Só checa se o lançador existe; a ausência dele já foi reportada.
            if [[ -f /usr/local/bin/pdv-navegador ]]; then
                if grep -qE 'ESNAP|snap' /usr/local/bin/pdv-navegador; then
                    ok "lançador trata o caso do Chromium snap"
                else
                    aviso "Chromium é snap e o pdv-navegador não distingue esse caso — confira o --user-data-dir"
                fi
            fi
            if sudo -u pdv test -d /home/pdv/snap/chromium 2>/dev/null; then
                ok "perfil do Chromium snap existe (~/snap/chromium)"
            fi
            ;;
        /usr/bin/surf)
            aviso "kiosk no surf: layout e atalhos Ctrl+letra foram validados no Chromium"
            ;;
    esac
else
    falha "nenhum navegador instalado — o kiosk local não abre (o PDV segue acessível por http://$IP_LAN)"
fi

for bin in Xorg startx openbox unclutter; do
    command -v "$bin" >/dev/null 2>&1 \
        && ok "$bin instalado" \
        || falha "$bin ausente — a sessão gráfica não sobe"
done

if [[ -f /etc/sudoers.d/pdv-kiosk ]] && grep -q www-data /etc/sudoers.d/pdv-kiosk; then
    ok "sudoers do kiosk inclui www-data (reboot pela UI funciona)"
else
    aviso "sudoers do kiosk sem www-data — Ctrl+Shift+P (reiniciar) falha em silêncio"
fi

# ─────────────────────────────────────────────────────────────────────────────
titulo "9. Sincronização com o ERP"

if crontab -u www-data -l 2>/dev/null | grep -q 'sync/sync.php'; then
    ok "cron do www-data com sync a cada 2 min"
else
    falha "cron do sync ausente — venda pendente nunca é reenviada"
fi
systemctl is-active --quiet cron && ok "cron ativo" || falha "serviço cron parado"

if [[ -f "$INSTALL_DIR/logs/sync.log" ]]; then
    DONO_LOG="$(stat -c '%U' "$INSTALL_DIR/logs/sync.log")"
    [[ "$DONO_LOG" == "www-data" ]] && ok "logs/sync.log gravável pelo www-data" \
                                    || aviso "logs/sync.log é de $DONO_LOG (o cron roda como www-data)"
fi

if [[ -f "$INSTALL_DIR/database/pdv.db" ]] && command -v sqlite3 >/dev/null 2>&1; then
    PAUSA="$(sqlite3 "$INSTALL_DIR/database/pdv.db" \
        "SELECT valor FROM configuracoes WHERE chave='runtime.envio_erp_pausado'" 2>/dev/null)"
    [[ -n "$PAUSA" ]] && falha "fila de envio ao ERP PAUSADA (erro de ambiente: token ou PDV_NOME)" \
                      || ok "fila de envio ao ERP ativa"
fi

# ─────────────────────────────────────────────────────────────────────────────
titulo "10. Firewall"

if command -v ufw >/dev/null 2>&1; then
    if ufw status 2>/dev/null | grep -q '^Status: active'; then
        ok "ufw ativo"
        ufw status 2>/dev/null | grep -q '3306' \
            && ok "regra para a 3306 presente" \
            || aviso "ufw ativo sem regra para a 3306 — terminais podem não conectar"
    else
        aviso "ufw INATIVO — a 3306 está exposta a toda a rede. Ative com: sudo ufw allow 22/tcp && sudo ufw enable"
    fi
else
    aviso "ufw não instalado"
fi

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "════════════════════════════════════════════════════════"
[[ -n "${VERSAO_LINHA:-}" ]] && echo " $VERSAO_LINHA"
if [[ $FALHAS -eq 0 ]]; then
    printf " \033[32mSEM FALHAS\033[0m — %d aviso(s)\n" "$AVISOS"
    echo " PDV pronto. Faça o teste de aceitação de docs/INSTALACAO-REDE.md §4."
    echo "════════════════════════════════════════════════════════"
    exit 0
else
    printf " \033[31m%d FALHA(S)\033[0m — %d aviso(s)\n" "$FALHAS" "$AVISOS"
    echo " Corrija as falhas antes de entregar a máquina para a loja."
    echo "════════════════════════════════════════════════════════"
    exit 1
fi
