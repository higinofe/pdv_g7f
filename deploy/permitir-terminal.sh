#!/usr/bin/env bash
#
# permitir-terminal.sh — libera um terminal a acessar o banco deste PDV central.
#
#   sudo bash deploy/permitir-terminal.sh 192.168.0.42      # um IP
#   sudo bash deploy/permitir-terminal.sh '192.168.5.%'     # uma faixa
#   sudo bash deploy/permitir-terminal.sh --listar
#   sudo bash deploy/permitir-terminal.sh --revogar 192.168.0.42
#
# Rode no PDV CENTRAL. Concede apenas SELECT/INSERT/UPDATE/DELETE: DDL (criar
# e alterar tabela) é responsabilidade exclusiva do central, então terminal não
# precisa e não recebe.
#
# Use quando a detecção automática do /24 na instalação não cobrir o terminal —
# loja com mais de uma faixa, VLAN separada, ou IP fora do range esperado.

set -euo pipefail

INSTALL_DIR="${INSTALL_DIR:-/var/www/pdv}"
ENV_FILE="$INSTALL_DIR/config/.env"

# Ajuda antes da checagem de root: pedir sudo para ler o modo de uso é atrito
# desnecessário.
case "${1:-}" in
    ""|-h|--help) sed -n '3,17p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
esac

[[ $EUID -eq 0 ]] || { echo "ERRO: rode com sudo"; exit 1; }
[[ -f "$ENV_FILE" ]] || { echo "ERRO: $ENV_FILE não encontrado"; exit 1; }

le_env() { grep -E "^$1=" "$ENV_FILE" 2>/dev/null | head -1 | cut -d= -f2- | tr -d ' '; }

DB_NAME="$(le_env PDV_SERVIDOR_BANCO)";   DB_NAME="${DB_NAME:-pdv}"
DB_USER="$(le_env PDV_SERVIDOR_USUARIO)"; DB_USER="${DB_USER:-pdv}"
DB_PASS="$(le_env PDV_SERVIDOR_SENHA)"

if [[ -z "$DB_PASS" ]]; then
    echo "ERRO: PDV_SERVIDOR_SENHA vazia no .env — este PDV não parece ser um central instalado."
    exit 1
fi

listar() {
    echo "Acessos ao banco '$DB_NAME':"
    # schema_privileges e NÃO user_privileges: a segunda só tem privilégios
    # GLOBAIS, e devolveria 'USAGE' para todo mundo — o que se lê como "nenhum
    # privilégio" quando na verdade o usuário tem ALL no banco.
    mysql --batch --skip-column-names -e "
        SELECT CONCAT('  ', grantee, '  ->  ',
                      GROUP_CONCAT(privilege_type ORDER BY privilege_type SEPARATOR ', '))
          FROM information_schema.schema_privileges
         WHERE table_schema = '$DB_NAME'
         GROUP BY grantee
         ORDER BY grantee;" 2>/dev/null

    echo
    echo "Leitura: o central deve aparecer com ALL via localhost/127.0.0.1;"
    echo "         terminais com SELECT/INSERT/UPDATE/DELETE apenas."
}

case "${1:-}" in
    --listar|-l)
        listar; exit 0 ;;
    --endurecer)
        # Aplica o privilégio mínimo num central JÁ INSTALADO, sem reinstalar.
        #
        # Necessário porque instalações feitas por versões anteriores têm
        # GRANT ALL para 192.168.%, 10.% e 172.16-31.% — as três faixas privadas
        # inteiras, com DDL. Reinstalar numa loja em operação é disruptivo, então
        # este modo faz só a parte de permissões.
        IP_LAN="$(ip -4 route get 1.1.1.1 2>/dev/null | sed -n 's/.* src \([0-9.]*\).*/\1/p' | head -1)"
        [[ -z "$IP_LAN" ]] && IP_LAN="$(hostname -I 2>/dev/null | awk '{print $1}')"
        LAN_HOST="${PDV_LAN:-$(echo "${IP_LAN:-}" | awk -F. 'NF==4 {print $1"."$2"."$3".%"}')}"

        if [[ -z "$LAN_HOST" ]]; then
            echo "ERRO: não detectei a faixa da LAN. Informe explicitamente:"
            echo "  PDV_LAN='192.168.0.%' sudo bash deploy/permitir-terminal.sh --endurecer"
            exit 1
        fi

        echo "ANTES:"; listar; echo
        echo "Aplicando privilégio mínimo (faixa detectada: $LAN_HOST)..."

        # Central: ALL, mas só por loopback.
        mysql --batch <<SQL
DROP USER IF EXISTS '$DB_USER'@'localhost';
DROP USER IF EXISTS '$DB_USER'@'127.0.0.1';
CREATE USER '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS';
CREATE USER '$DB_USER'@'127.0.0.1' IDENTIFIED BY '$DB_PASS';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL

        # Remove as faixas amplas antigas.
        for h in '192.168.%' '10.%' '172.16.%' '172.17.%' '172.18.%' '172.19.%' \
                 '172.2_.%' '172.30.%' '172.31.%'; do
            [[ "$h" == "$LAN_HOST" ]] && continue
            mysql --batch -e "DROP USER IF EXISTS '$DB_USER'@'$h';" 2>/dev/null || true
        done

        # Terminais: só DML, só na faixa real.
        mysql --batch <<SQL
DROP USER IF EXISTS '$DB_USER'@'$LAN_HOST';
CREATE USER '$DB_USER'@'$LAN_HOST' IDENTIFIED BY '$DB_PASS';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`$DB_NAME\`.* TO '$DB_USER'@'$LAN_HOST';
FLUSH PRIVILEGES;
SQL

        echo; echo "DEPOIS:"; listar
        echo
        echo "⚠  Terminais com IP FORA de $LAN_HOST perderam acesso."
        echo "   Libere cada um com:  sudo bash deploy/permitir-terminal.sh <ip>"
        exit 0 ;;
    --revogar|-r)
        ALVO="${2:-}"
        [[ -n "$ALVO" ]] || { echo "ERRO: informe o IP ou faixa a revogar"; exit 1; }
        mysql --batch -e "DROP USER IF EXISTS '$DB_USER'@'$ALVO'; FLUSH PRIVILEGES;"
        echo "✓ acesso de $ALVO revogado"
        exit 0 ;;
esac

ALVO="$1"
# Aceita IP (192.168.0.42) ou faixa com % (192.168.5.%)
if ! [[ "$ALVO" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){2}(\.[0-9]{1,3}|\.%)$ ]]; then
    echo "ERRO: '$ALVO' não parece um IP nem uma faixa válida."
    echo "      Exemplos:  192.168.0.42   ou   '192.168.5.%'"
    exit 1
fi

mysql --batch <<SQL
DROP USER IF EXISTS '$DB_USER'@'$ALVO';
CREATE USER '$DB_USER'@'$ALVO' IDENTIFIED BY '$DB_PASS';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`$DB_NAME\`.* TO '$DB_USER'@'$ALVO';
FLUSH PRIVILEGES;
SQL

echo "✓ $ALVO liberado para o banco '$DB_NAME' (SELECT/INSERT/UPDATE/DELETE, sem DDL)"

# Libera também no firewall, se houver.
if command -v ufw >/dev/null 2>&1; then
    UFW_ALVO="$(echo "$ALVO" | sed 's/\.%$/.0\/24/')"
    ufw allow from "$UFW_ALVO" to any port 3306 proto tcp >/dev/null 2>&1 \
        && echo "✓ ufw: 3306 liberada para $UFW_ALVO"
fi

echo
echo "No TERMINAL, configure (Ctrl+, na interface):"
echo "  PDV_ROLE          = cliente"
echo "  PDV_SERVIDOR_HOST = $(hostname -I 2>/dev/null | awk '{print $1}')"
echo "  PDV_SERVIDOR_SENHA= (a mesma deste central)"
