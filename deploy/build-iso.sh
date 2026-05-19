#!/usr/bin/env bash
# ====================================================================
# build-iso.sh — remasteriza a ISO autoinstall do PDV
#
# Reutiliza a ISO anterior (PDV-instalador.iso) como base — assim não
# precisa baixar de novo o Ubuntu 22.04 (2 GB). Atualiza apenas a árvore
# do projeto dentro da ISO e reempacota com xorriso.
#
# Uso:
#   sudo bash deploy/build-iso.sh                # gera PDV-instalador-v6.iso (default)
#   sudo bash deploy/build-iso.sh v7             # gera PDV-instalador-v7.iso
#   BASE_ISO=/path/ubuntu.iso bash deploy/build-iso.sh   # base alternativa
#
# Pré-requisitos:
#   apt install -y xorriso 7zzip
# ====================================================================
set -euo pipefail

if [[ $EUID -ne 0 ]]; then
    echo "Execute como root: sudo bash $0"
    exit 1
fi

PROJECT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
DEPLOY_DIR="$PROJECT_DIR/deploy"
VERSAO="${1:-v6}"
SAIDA="$DEPLOY_DIR/PDV-instalador-${VERSAO}.iso"

# Default do BASE_ISO: prefere a versão anterior (v5 pra v6, v6 pra v7, etc.),
# caindo pra qualquer ISO PDV disponível. O conteúdo do projeto sempre é
# atualizado a partir da árvore atual em /var/www/pdv — a ISO base só
# fornece o instalador do Ubuntu.
if [[ -z "${BASE_ISO:-}" ]]; then
    for tentativa in \
        "$DEPLOY_DIR/PDV-instalador-v5.iso" \
        "$DEPLOY_DIR/PDV-instalador-v4.iso" \
        "$DEPLOY_DIR/PDV-instalador.iso"; do
        if [[ -f "$tentativa" ]]; then BASE_ISO="$tentativa"; break; fi
    done
fi
BASE_ISO="${BASE_ISO:-$DEPLOY_DIR/PDV-instalador.iso}"
WORK_DIR="$(mktemp -d -p /var/tmp pdv-iso-build.XXXXXX)"

trap 'rm -rf "$WORK_DIR"' EXIT

if [[ ! -f "$BASE_ISO" ]]; then
    echo "ERRO: ISO base não encontrada em $BASE_ISO"
    echo "Baixe a ISO do Ubuntu 22.04.5 live-server, ou use uma ISO PDV anterior."
    exit 1
fi

for tool in xorriso 7zz rsync; do
    command -v "$tool" >/dev/null || { echo "ERRO: $tool não está instalado"; exit 1; }
done

echo "=== [1/5] Extraindo ISO base ($(basename "$BASE_ISO"))..."
mkdir -p "$WORK_DIR/iso"
7zz x -y -o"$WORK_DIR/iso" "$BASE_ISO" >/dev/null

echo "=== [2/5] Atualizando árvore do PDV dentro da ISO..."
mkdir -p "$WORK_DIR/iso/pdv"
rsync -a --delete \
    --exclude='.git' \
    --exclude='database/pdv.db*' \
    --exclude='database/pdv.sqlite*' \
    --exclude='logs/*.log' \
    --exclude='deploy/PDV-instalador*.iso' \
    --exclude='deploy/PDV-instalador*.iso.sha256' \
    --exclude='deploy/*.img' \
    "$PROJECT_DIR/" "$WORK_DIR/iso/pdv/"

echo "=== [3/5] Garantindo autoinstall no grub..."
GRUB="$WORK_DIR/iso/boot/grub/grub.cfg"
if [[ -f "$GRUB" ]] && ! grep -q "autoinstall ds=nocloud" "$GRUB"; then
    sed -i 's|linux /casper/vmlinuz |linux /casper/vmlinuz autoinstall ds=nocloud;s=/cdrom/nocloud/ |g' "$GRUB"
fi
mkdir -p "$WORK_DIR/iso/nocloud"
cp "$DEPLOY_DIR/autoinstall/user-data" "$WORK_DIR/iso/nocloud/" 2>/dev/null || true
cp "$DEPLOY_DIR/autoinstall/meta-data" "$WORK_DIR/iso/nocloud/" 2>/dev/null || true

echo "=== [4/5] Remasterizando ISO..."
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

echo "=== [5/5] Gerando checksum..."
SHA="$(sha256sum "$SAIDA" | awk '{print $1}')"
echo "${SHA}  $(basename "$SAIDA")" > "${SAIDA}.sha256"

# Permissões pra serem servidas pelo nginx.
chown www-data:www-data "$SAIDA" "${SAIDA}.sha256"
chmod 644 "$SAIDA" "${SAIDA}.sha256"

echo
echo "================================================================"
echo "  ISO ${VERSAO} gerada com sucesso."
echo
echo "  Arquivo: $SAIDA"
echo "  Tamanho: $(du -h "$SAIDA" | cut -f1)"
echo "  SHA-256: $SHA"
echo "================================================================"
