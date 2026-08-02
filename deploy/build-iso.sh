#!/usr/bin/env bash
# ====================================================================
# build-iso.sh — remasteriza a ISO autoinstall do PDV
#
# Reutiliza a ISO anterior como base — assim não precisa baixar de novo
# o Ubuntu 22.04 (2 GB). Atualiza a árvore do projeto dentro da ISO,
# embute o repositório APT offline e reempacota com xorriso.
#
# Uso:
#   sudo bash deploy/build-iso.sh                # gera PDV-instalador-v7.iso
#   sudo bash deploy/build-iso.sh v8             # gera PDV-instalador-v8.iso
#   BASE_ISO=/path/ubuntu.iso sudo bash deploy/build-iso.sh
#   SEM_PACOTES=1 sudo bash deploy/build-iso.sh  # ISO sem o repo offline
#
# Pré-requisitos:
#   apt install -y xorriso p7zip-full rsync apt-utils
# ====================================================================
set -euo pipefail

if [[ $EUID -ne 0 ]]; then
    echo "Execute como root: sudo bash $0"
    exit 1
fi

PROJECT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
DEPLOY_DIR="$PROJECT_DIR/deploy"
VERSAO="${1:-v7}"
SAIDA="$DEPLOY_DIR/PDV-instalador-${VERSAO}.iso"

# Default do BASE_ISO: a ISO mais recente disponível (v6 pra gerar a v7, e
# assim por diante). O conteúdo do projeto é sempre atualizado a partir da
# árvore atual em /var/www/pdv — a ISO base só fornece o Ubuntu e o instalador.
if [[ -z "${BASE_ISO:-}" ]]; then
    for tentativa in \
        "$DEPLOY_DIR/PDV-instalador-v6.iso" \
        "$DEPLOY_DIR/PDV-instalador-v5.iso" \
        "$DEPLOY_DIR/PDV-instalador-v4.iso" \
        "$DEPLOY_DIR/PDV-instalador.iso"; do
        if [[ -f "$tentativa" ]]; then BASE_ISO="$tentativa"; break; fi
    done
fi
BASE_ISO="${BASE_ISO:-$DEPLOY_DIR/PDV-instalador.iso}"

if [[ ! -f "$BASE_ISO" ]]; then
    echo "ERRO: ISO base não encontrada em $BASE_ISO"
    echo "Baixe a ISO do Ubuntu 22.04.5 live-server, ou use uma ISO PDV anterior."
    exit 1
fi
if [[ "$BASE_ISO" == "$SAIDA" ]]; then
    echo "ERRO: a ISO base e a de saída são o mesmo arquivo ($SAIDA)."
    echo "Use outro número de versão ou informe BASE_ISO explicitamente."
    exit 1
fi

for tool in xorriso 7zz rsync python3; do
    command -v "$tool" >/dev/null || { echo "ERRO: $tool não está instalado"; exit 1; }
done

# ─── Autoinstall: validar ANTES de qualquer coisa ───────────────────────────
# Um user-data inválido só se revela no cliente, na tela do instalador, depois
# de ~20 min de build e da viagem até a loja — foi assim que a primeira ISO v7
# se perdeu ("Malformed autoinstall in 'early-commands' section"). A conferência
# custa milissegundos e usa o schema real do subiquity que vem na ISO.
echo "=== [0] Validando o autoinstall..."
python3 "$DEPLOY_DIR/autoinstall/validar-user-data.py" \
    "$DEPLOY_DIR/autoinstall/user-data" || {
    echo
    echo "ERRO: o user-data não passou na validação — build abortado."
    echo "      Corrija deploy/autoinstall/user-data e rode de novo."
    exit 1
}

# ─── Espaço em disco ────────────────────────────────────────────────────────
# O build precisa de ~2× o tamanho da ISO base (árvore extraída + ISO nova).
# Descobrir isso no meio do xorriso significa uma ISO truncada e 20 min
# perdidos, então a conta é feita antes.
TAM_BASE_MB=$(( $(stat -c %s "$BASE_ISO") / 1024 / 1024 ))
LIVRE_MB=$(( $(stat -f -c '%a * %S' /var/tmp | bc 2>/dev/null || echo 0) / 1024 / 1024 ))
[[ "$LIVRE_MB" -eq 0 ]] && LIVRE_MB=$(df -Pm /var/tmp | awk 'NR==2{print $4}')
NECESSARIO_MB=$(( TAM_BASE_MB * 2 + 600 ))
echo "Espaço: ${LIVRE_MB} MB livres; a build precisa de ~${NECESSARIO_MB} MB."
if (( LIVRE_MB < NECESSARIO_MB )); then
    echo
    echo "ERRO: espaço insuficiente em /var/tmp."
    echo "  Sugestões:"
    echo "   - apague ISOs antigas em $DEPLOY_DIR (mantenha só a base e a nova)"
    echo "   - ou aponte o trabalho para outro disco:  TMPDIR=/outro/disco $0"
    exit 1
fi

WORK_DIR="$(mktemp -d -p "${TMPDIR:-/var/tmp}" pdv-iso-build.XXXXXX)"
trap 'rm -rf "$WORK_DIR"' EXIT

TOTAL=7

# ─── Repositório offline ────────────────────────────────────────────────────
echo "=== [1/$TOTAL] Repositório APT offline..."
if [[ "${SEM_PACOTES:-0}" == "1" ]]; then
    echo "  -> SEM_PACOTES=1: a ISO vai SEM os pacotes embutidos."
    echo "     A instalação no cliente vai depender da internet dele."
elif [[ -f "$DEPLOY_DIR/pacotes/deb/Packages.gz" ]]; then
    echo "  -> já pronto: $(ls -1 "$DEPLOY_DIR"/pacotes/deb/*.deb 2>/dev/null | wc -l) pacotes, $(du -sh "$DEPLOY_DIR/pacotes" | cut -f1)"
else
    echo "  -> ausente; gerando agora (baixar-pacotes.sh)..."
    BASE_ISO="$BASE_ISO" bash "$DEPLOY_DIR/baixar-pacotes.sh"
fi

echo "=== [2/$TOTAL] Extraindo ISO base ($(basename "$BASE_ISO"))..."
mkdir -p "$WORK_DIR/iso"
7zz x -y -o"$WORK_DIR/iso" "$BASE_ISO" >/dev/null
# O 7zz materializa as imagens de El Torito num diretório [BOOT]; ele não faz
# parte do sistema de arquivos da ISO e não deve voltar para dentro dela.
rm -rf "$WORK_DIR/iso/[BOOT]"

echo "=== [3/$TOTAL] Atualizando a árvore do PDV dentro da ISO..."
mkdir -p "$WORK_DIR/iso/pdv"
# ATENÇÃO às exclusões:
#   config/.env      → contém token do ERP e senha do MariaDB DESTA máquina.
#                      Sem isso, cada ISO distribuiria as credenciais do
#                      ambiente de build. O install.sh cria o .env a partir do
#                      .env.example no cliente.
#   database/pdv.db  → banco com vendas/operadores locais.
#   .claude, .git    → nada disso serve no PDV do cliente.
rsync -a --delete \
    --exclude='.git' \
    --exclude='.claude' \
    --exclude='config/.env' \
    --exclude='database/pdv.db*' \
    --exclude='database/pdv.sqlite*' \
    --exclude='logs/*.log' \
    --exclude='deploy/PDV-instalador*.iso' \
    --exclude='deploy/PDV-instalador*.iso.sha256' \
    --exclude='deploy/*.img' \
    --exclude='deploy/*.img.gz' \
    "$PROJECT_DIR/" "$WORK_DIR/iso/pdv/"

# O rsync exclui o .env da cópia, mas arquivo excluído também não é APAGADO no
# destino — e as ISOs v5/v6 foram geradas com ele dentro. Reaproveitando uma
# delas como base, o .env antigo sobrevive na árvore extraída. Daí esta remoção
# explícita: sem ela a ISO nova herdaria o token do ERP da imagem anterior.
if [[ -f "$WORK_DIR/iso/pdv/config/.env" ]]; then
    rm -f "$WORK_DIR/iso/pdv/config/.env"
    echo "  -> removido o config/.env herdado da ISO base (credenciais do build)"
fi
echo "  -> projeto: $(du -sh "$WORK_DIR/iso/pdv" | cut -f1)"

echo "=== [4/$TOTAL] Configurando o boot sem pausa..."
# O grub aponta para o autoinstall com a semente nocloud. A entrada do PDV é a
# primeira (default) e o timeout é curto: boot → instalação começa sozinha.
GRUB="$WORK_DIR/iso/boot/grub/grub.cfg"
if [[ -f "$GRUB" ]]; then
    if ! grep -q "autoinstall ds=nocloud" "$GRUB"; then
        sed -i 's|linux /casper/vmlinuz |linux /casper/vmlinuz autoinstall ds=nocloud;s=/cdrom/nocloud/ |g' "$GRUB"
    fi
    # A instalação APAGA O DISCO sem perguntar. O texto da entrada precisa
    # dizer isso — é a única defesa de quem deu boot no pendrive por engano.
    sed -i 's|^menuentry "Instalar PDV.*$|menuentry "Instalar PDV '"${VERSAO}"' (AUTOMATICO - APAGA O DISCO)" {|' "$GRUB"
    sed -i "s|^set timeout=.*|set timeout=10|" "$GRUB"
    if ! grep -q "Cancelar instalacao" "$GRUB"; then
        cat >> "$GRUB" <<'EOF'

menuentry "Cancelar instalacao (desligar)" {
	halt
}
EOF
    fi
    echo "  -> grub: entrada automática do PDV, timeout 10 s, opção de cancelar"
fi
# Algumas máquinas UEFI leem o loopback.cfg em vez do grub.cfg.
LOOPBACK="$WORK_DIR/iso/boot/grub/loopback.cfg"
if [[ -f "$LOOPBACK" ]] && ! grep -q "autoinstall ds=nocloud" "$LOOPBACK"; then
    sed -i 's|linux /casper/vmlinuz |linux /casper/vmlinuz autoinstall ds=nocloud;s=/cdrom/nocloud/ |g' "$LOOPBACK"
fi

mkdir -p "$WORK_DIR/iso/nocloud"
cp "$DEPLOY_DIR/autoinstall/user-data" "$WORK_DIR/iso/nocloud/"
cp "$DEPLOY_DIR/autoinstall/meta-data" "$WORK_DIR/iso/nocloud/"
# Revalidação do arquivo JÁ COPIADO para dentro da árvore da ISO: é este que o
# instalador vai ler. Cobre a cópia truncada e o user-data velho herdado da ISO
# base. Também é aqui que cai a rede de proteção contra interactive-sections
# (que fazia a v6 parar em duas telas pedindo IP).
python3 "$DEPLOY_DIR/autoinstall/validar-user-data.py" \
    "$WORK_DIR/iso/nocloud/user-data" || {
    echo "ERRO: o user-data dentro da ISO não é válido — build abortado."
    exit 1
}

echo "=== [5/$TOTAL] Remasterizando a ISO..."
# A ISO original tem El Torito + GPT pra UEFI/BIOS — replicamos.
EFI_IMG="$WORK_DIR/iso/EFI/boot/bootx64.efi"
BIOS_IMG="$WORK_DIR/iso/boot/grub/i386-pc/eltorito.img"
EXTRA_OPTS=()
[[ -f "$EFI_IMG" ]]  && EXTRA_OPTS+=( -eltorito-alt-boot -e EFI/boot/bootx64.efi -no-emul-boot -isohybrid-gpt-basdat )
[[ -f "$BIOS_IMG" ]] && EXTRA_OPTS=( -b boot/grub/i386-pc/eltorito.img -no-emul-boot -boot-load-size 4 -boot-info-table "${EXTRA_OPTS[@]}" )

xorriso -as mkisofs \
    -r -V "PDV-AUTOINSTALL-${VERSAO^^}" \
    -J -joliet-long \
    "${EXTRA_OPTS[@]}" \
    -o "$SAIDA" \
    "$WORK_DIR/iso/" 2>&1 | tail -5

echo "=== [6/$TOTAL] Conferindo a ISO gerada..."
# Boot e conteúdo: se qualquer um destes faltar, a ISO não serve e é melhor
# saber agora do que depois de gravar o pendrive e ir até a loja.
#
# A listagem é gravada UMA vez em arquivo, e as conferências leem o arquivo.
# Fazer `7zz l | grep -q` dá falso negativo: o grep -q sai no primeiro acerto,
# o 7zz morre de SIGPIPE e o `pipefail` transforma o acerto em erro.
LISTA="$WORK_DIR/conteudo.txt"
7zz l "$SAIDA" > "$LISTA" 2>/dev/null || true

FALHAS=0
for esperado in nocloud/user-data nocloud/meta-data \
                pdv/deploy/install.sh pdv/deploy/pdv-setup.service \
                pdv/public/index.php pdv/config/.env.example \
                boot/grub/grub.cfg casper/vmlinuz; do
    if ! grep -qF "$esperado" "$LISTA"; then
        echo "  !! FALTA na ISO: $esperado"
        FALHAS=$(( FALHAS + 1 ))
    fi
done
if grep -qE 'pdv/config/\.env$' "$LISTA"; then
    echo "  !! A ISO contém config/.env (credenciais do build). NÃO distribua."
    FALHAS=$(( FALHAS + 1 ))
fi
if [[ "${SEM_PACOTES:-0}" != "1" ]]; then
    if grep -qF "pdv/deploy/pacotes/deb/Packages.gz" "$LISTA"; then
        echo "  -> repo offline: $(grep -cE '\.deb$' "$LISTA") .deb na imagem (inclui o pool do Ubuntu)"
    else
        echo "  !! A ISO não tem o repositório offline — instalação vai depender de rede."
        FALHAS=$(( FALHAS + 1 ))
    fi
fi
# Boot: a ISO precisa das DUAS entradas de El Torito. Só BIOS significa não
# bootar em mini PC UEFI (a maioria do hardware novo); só UEFI significa não
# bootar em máquina antiga. Já perdi tempo conferindo isso à mão — e a saída do
# xorriso engana quem trunca o relatório.
ELTORITO="$WORK_DIR/eltorito.txt"
xorriso -indev "$SAIDA" -report_el_torito plain > "$ELTORITO" 2>/dev/null || true
for plataforma in BIOS UEFI; do
    if ! grep -qE "El Torito boot img.*$plataforma" "$ELTORITO"; then
        echo "  !! ISO sem entrada de boot $plataforma"
        FALHAS=$(( FALHAS + 1 ))
    fi
done

if (( FALHAS > 0 )); then
    echo "  -> $FALHAS problema(s) encontrado(s) na ISO."
else
    echo "  -> ISO íntegra: autoinstall, projeto, pacotes offline e boot BIOS+UEFI."
fi

echo "=== [7/$TOTAL] Gerando checksum..."
SHA="$(sha256sum "$SAIDA" | awk '{print $1}')"
echo "${SHA}  $(basename "$SAIDA")" > "${SAIDA}.sha256"

# Permissões pra serem servidas pelo nginx (rota /deploy/ do nginx-pdv.conf).
chown www-data:www-data "$SAIDA" "${SAIDA}.sha256"
chmod 644 "$SAIDA" "${SAIDA}.sha256"

IP_LOCAL="$(hostname -I 2>/dev/null | awk '{print $1}')"

echo
echo "================================================================"
echo "  ISO ${VERSAO} gerada."
echo
echo "  Arquivo: $SAIDA"
echo "  Tamanho: $(du -h "$SAIDA" | cut -f1)"
echo "  SHA-256: $SHA"
echo
echo "  Download na rede local:"
echo "    http://${IP_LOCAL:-<ip>}/deploy/$(basename "$SAIDA")"
echo "    http://${IP_LOCAL:-<ip>}/deploy/$(basename "$SAIDA").sha256"
echo
echo "  Grave com Rufus (modo DD) ou:"
echo "    sudo dd if=$SAIDA of=/dev/sdX bs=4M status=progress oflag=sync"
echo "================================================================"
