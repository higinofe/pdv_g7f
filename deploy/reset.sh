#!/bin/bash
#
# Reseta o estado runtime do PDV — apaga DB, logs, sessões. Mantém o código
# e a config (.env). Útil antes de exportar OVA ou gerar imagem.
#
# Uso:  sudo bash reset.sh
#
# Após o reset, o próximo acesso recria o DB com seeds:
#   admin / admin    (perfil admin)
#   caixa1 / 123456  (operador)
#   20 produtos placeholder

set -e

if [[ $EUID -ne 0 ]]; then
    echo "Rode como root (sudo bash reset.sh)" >&2
    exit 1
fi

ROOT="${1:-/var/www/pdv}"

echo "Parando serviços..."
systemctl stop php8.1-fpm nginx 2>/dev/null || true

echo "Apagando banco..."
rm -f "$ROOT"/database/pdv.db "$ROOT"/database/pdv.db-wal "$ROOT"/database/pdv.db-shm

echo "Limpando logs..."
: > "$ROOT"/logs/app.log
: > "$ROOT"/logs/sync.log
chown www-data:www-data "$ROOT"/logs/*.log

echo "Limpando sessões PHP..."
rm -f /var/lib/php/sessions/sess_* 2>/dev/null || true

echo "Recriando schema + seeds..."
sudo -u www-data php -r "require '$ROOT/app/bootstrap.php'; echo 'DB pronto'.PHP_EOL;"

echo "Subindo serviços..."
systemctl start php8.1-fpm nginx

echo
echo "Reset concluído. Estado:"
sqlite3 "$ROOT/database/pdv.db" "
SELECT 'vendas: '||COUNT(*) FROM vendas;
SELECT 'sessoes: '||COUNT(*) FROM sessoes_caixa;
SELECT 'operadores: '||COUNT(*) FROM operadores;
SELECT 'produtos: '||COUNT(*) FROM produtos;
SELECT 'configuracoes: '||COUNT(*) FROM configuracoes;
"
