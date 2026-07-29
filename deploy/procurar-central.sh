#!/usr/bin/env bash
#
# procurar-central.sh — varre a rede local procurando um PDV central já instalado.
#
#   bash deploy/procurar-central.sh              # varre o /24 desta máquina
#   bash deploy/procurar-central.sh 192.168.5    # varre outro /24
#
# Rode ANTES de configurar um PDV como 'servidor'. Se já existir um central na
# loja, este PDV deve ser CLIENTE dele — dois centrais significam dois bancos
# divergentes, fechamento de caixa partido e venda duplicada no ERP.
#
# Não precisa de senha: só verifica quem responde na 3306. Confirmar que é um
# PDV (e não outro MariaDB qualquer) exige credencial, então o script reporta
# "porta aberta" e deixa a conclusão para quem instala.

set -uo pipefail

PREFIXO="${1:-}"
if [[ -z "$PREFIXO" ]]; then
    IP_LOCAL="$(ip -4 route get 1.1.1.1 2>/dev/null | sed -n 's/.* src \([0-9.]*\).*/\1/p' | head -1)"
    [[ -z "$IP_LOCAL" ]] && IP_LOCAL="$(hostname -I 2>/dev/null | awk '{print $1}')"
    PREFIXO="$(echo "${IP_LOCAL:-}" | awk -F. 'NF==4 {print $1"."$2"."$3}')"
fi

if [[ -z "$PREFIXO" ]]; then
    echo "ERRO: não consegui detectar a rede. Informe o prefixo:"
    echo "  bash deploy/procurar-central.sh 192.168.0"
    exit 1
fi

IP_LOCAL="${IP_LOCAL:-$(hostname -I 2>/dev/null | awk '{print $1}')}"

echo "Varrendo ${PREFIXO}.1-254 na porta 3306 (pode levar ~15s)..."
echo

ENCONTRADOS=0
TMP="$(mktemp)"
trap 'rm -f "$TMP"' EXIT

# Paralelo, com timeout curto — 254 hosts sequenciais seriam inviáveis.
for i in $(seq 1 254); do
    IP="${PREFIXO}.${i}"
    [[ "$IP" == "$IP_LOCAL" ]] && continue
    ( timeout 1 bash -c "</dev/tcp/${IP}/3306" 2>/dev/null && echo "$IP" >> "$TMP" ) &
    # Limita a rajada para não estourar descritores em máquina modesta.
    (( i % 40 == 0 )) && wait
done
wait

if [[ -s "$TMP" ]]; then
    while read -r IP; do
        ENCONTRADOS=$((ENCONTRADOS+1))
        echo "  ⚠  ${IP}:3306 respondendo"
    done < <(sort -V "$TMP")
fi

echo
if [[ "$ENCONTRADOS" -eq 0 ]]; then
    echo "✓ Nenhum banco encontrado na rede."
    echo
    echo "  Se este é o PRIMEIRO PDV da loja, pode configurá-lo como CENTRAL:"
    echo "    PDV_ROLE = servidor"
    echo
    echo "  Confirme antes que os outros PDVs estão desligados — um central"
    echo "  desligado não aparece nesta varredura."
    exit 0
fi

echo "⚠  $ENCONTRADOS máquina(s) com MariaDB/MySQL na rede."
echo
echo "  Se alguma delas é o PDV central da loja, este PDV deve ser TERMINAL:"
echo "    PDV_ROLE          = cliente"
echo "    PDV_SERVIDOR_HOST = <ip do central acima>"
echo
echo "  Para confirmar que é um PDV central, rode NELE:"
echo "    php -r 'require \"/var/www/pdv/app/bootstrap.php\";"
echo "            echo App\\Helpers\\Database::modo(), \"\\n\";'"
echo "  Deve responder: servidor"
echo
echo "  NÃO configure este PDV como servidor sem antes descartar que os IPs"
echo "  acima já são o central — dois centrais partem o banco da loja em dois."
exit 2
