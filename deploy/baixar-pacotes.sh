#!/usr/bin/env bash
# ============================================================================
# baixar-pacotes.sh — monta o repositório APT OFFLINE que vai embutido na ISO
#
# POR QUE ISSO EXISTE
#   A ISO v6 falhou em produção por causa da rede do cliente: o primeiro boot
#   baixava ~300 MB (o `chromium-browser` do Ubuntu 22.04 é só um gatilho de
#   snap) num link de 7,5 KB/s. O download estourava o TimeoutStartSec do
#   pdv-setup.service, o marcador nunca era criado e o kiosk nunca subia — em
#   loop, a cada boot. Com os pacotes dentro da ISO a instalação no cliente
#   fica offline: nada é baixado lá.
#
# ONDE RODA
#   Na máquina de BUILD (esta), que tem internet rápida. Nunca no cliente.
#
# USO
#   sudo bash deploy/baixar-pacotes.sh              # baixa e indexa
#   ESTIMAR=1 bash deploy/baixar-pacotes.sh         # só calcula o tamanho
#   sudo bash deploy/baixar-pacotes.sh --limpar     # apaga o repo local
#
# SAÍDA
#   deploy/pacotes/deb/*.deb + Packages(.gz) + Release  → repo `file:`
#   deploy/pacotes/MANIFEST.txt                         → o que foi embutido
# ============================================================================
set -euo pipefail

PROJECT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
DEPLOY_DIR="$PROJECT_DIR/deploy"
PACOTES_DIR="$DEPLOY_DIR/pacotes"
DEB_DIR="$PACOTES_DIR/deb"
ESTIMAR="${ESTIMAR:-0}"

# Série do Ubuntu da ISO base. A ISO do PDV é Ubuntu 22.04 (jammy); se algum
# dia a base virar 24.04, passe CODENAME=noble.
CODENAME="${CODENAME:-jammy}"
MIRROR="${MIRROR:-http://br.archive.ubuntu.com/ubuntu}"
MIRROR_SEC="${MIRROR_SEC:-http://security.ubuntu.com/ubuntu}"

# Chromium sem snap: o Ubuntu 22.04 não tem .deb de Chromium (só o wrapper do
# snap). O PPA xtradeb publica o Chromium real em .deb, e é ele que embutimos.
# Deixe PPA_CHROMIUM=0 para gerar a ISO só com o `surf` como navegador.
PPA_CHROMIUM="${PPA_CHROMIUM:-1}"
PPA_URI="https://ppa.launchpadcontent.net/xtradeb/apps/ubuntu"

if [[ "${1:-}" == "--limpar" ]]; then
    rm -rf "$PACOTES_DIR"
    echo "Repositório offline removido ($PACOTES_DIR)."
    exit 0
fi

if [[ "$ESTIMAR" != "1" && $EUID -ne 0 ]]; then
    echo "Execute como root: sudo bash $0" >&2
    exit 1
fi

for tool in apt-get apt-cache apt-ftparchive 7zz; do
    command -v "$tool" >/dev/null || { echo "ERRO: falta $tool"; exit 1; }
done

# ---------------------------------------------------------------------------
# Pacotes que o install.sh precisa. Tudo que não estiver aqui (ou no fechamento
# de dependências) vai ser buscado na rede do cliente — que é justamente o que
# queremos evitar.
# ---------------------------------------------------------------------------
WANTED=(
    # Web/app
    nginx
    php8.1-fpm php8.1-sqlite3 php8.1-mysql php8.1-curl php8.1-mbstring php8.1-xml
    sqlite3
    # Banco compartilhado (v6+)
    mariadb-server
    # Kiosk gráfico
    xserver-xorg xinit openbox unclutter x11-xserver-utils
    # Navegador de fallback (WebKit, .deb pequeno, sem snap)
    surf
    # Utilitários usados pelo instalador/manutenção
    pwgen ufw
)
[[ "$PPA_CHROMIUM" == "1" ]] && WANTED+=( chromium )

WORK="$(mktemp -d -p /var/tmp pdv-pacotes.XXXXXX)"
trap 'rm -rf "$WORK"' EXIT

# ---------------------------------------------------------------------------
# 1. Conjunto de pacotes que JÁ VEM na base instalada pela ISO.
#
# Os manifests do casper são "layered" (formato diff: +pacote / -pacote) e
# descrevem exatamente o que o subiquity instala. Subtrair essa lista do
# fechamento de dependências é o que mantém o repo offline pequeno: sem isso
# baixaríamos meio Ubuntu (libc6, systemd, perl…) de novo.
# ---------------------------------------------------------------------------
BASE_ISO="${BASE_ISO:-}"
if [[ -z "$BASE_ISO" ]]; then
    for t in "$DEPLOY_DIR"/PDV-instalador-v6.iso "$DEPLOY_DIR"/PDV-instalador-v5.iso \
             "$DEPLOY_DIR"/PDV-instalador.iso; do
        [[ -f "$t" ]] && { BASE_ISO="$t"; break; }
    done
fi

: > "$WORK/base.txt"
if [[ -n "$BASE_ISO" && -f "$BASE_ISO" ]]; then
    echo "=== [1/6] Lendo a lista de pacotes da base ($(basename "$BASE_ISO"))..."
    for manifesto in casper/ubuntu-server-minimal.manifest \
                     casper/ubuntu-server-minimal.ubuntu-server.manifest; do
        7zz e -so "$BASE_ISO" "$manifesto" 2>/dev/null > "$WORK/m.raw" || continue
        while IFS= read -r linha; do
            case "$linha" in
                '+++'*|'---'*) continue ;;
                '+'*) printf '%s\t%s\n' \
                        "$(awk '{print $1}' <<<"${linha#+}" | sed 's/:.*//')" \
                        "$(awk '{print $2}' <<<"${linha#+}")" >> "$WORK/base.txt" ;;
                '-'*) alvo="$(awk '{print $1}' <<<"${linha#-}" | sed 's/:.*//')"
                      grep -v "^${alvo}	" "$WORK/base.txt" > "$WORK/b.tmp" || true
                      mv "$WORK/b.tmp" "$WORK/base.txt" ;;
            esac
        done < "$WORK/m.raw"
    done
    sort -u "$WORK/base.txt" -o "$WORK/base.txt"
    echo "  -> $(wc -l < "$WORK/base.txt") pacotes (com versão) já presentes na base"
else
    echo "=== [1/6] Sem ISO base para ler manifests — vou baixar o fechamento inteiro."
    echo "         (repo offline vai ficar bem maior; informe BASE_ISO=... se puder)"
fi

# ---------------------------------------------------------------------------
# 2. APT isolado: não mexe no apt desta máquina.
#
# Dir::Etc::trusted* aponta para o keyring do host, então os repos oficiais
# continuam com assinatura verificada. O PPA entra com [trusted=yes] — não
# temos a chave dele importada, e a autenticidade fica no TLS do
# launchpadcontent.net. Se isso não atender à sua política, rode com
# PPA_CHROMIUM=0 (a ISO sai só com o surf).
# ---------------------------------------------------------------------------
echo "=== [2/6] Preparando índice APT temporário (mirror: $MIRROR)..."
mkdir -p "$WORK/apt/etc/apt/apt.conf.d" "$WORK/apt/etc/apt/preferences.d" \
         "$WORK/apt/var/lib/apt/lists/partial" "$WORK/apt/var/cache/apt/archives/partial" \
         "$WORK/apt/var/lib/dpkg"
: > "$WORK/apt/var/lib/dpkg/status"

cat > "$WORK/apt/etc/apt/sources.list" <<EOF
deb $MIRROR $CODENAME main restricted universe multiverse
deb $MIRROR ${CODENAME}-updates main restricted universe multiverse
deb $MIRROR_SEC ${CODENAME}-security main restricted universe multiverse
EOF
if [[ "$PPA_CHROMIUM" == "1" ]]; then
    echo "deb [trusted=yes] $PPA_URI $CODENAME main" >> "$WORK/apt/etc/apt/sources.list"
fi

APT_OPTS=(
    -o "Dir::Etc::sourcelist=$WORK/apt/etc/apt/sources.list"
    -o "Dir::Etc::sourceparts=$WORK/apt/etc/apt/sources.list.d"
    -o "Dir::Etc::preferences=$WORK/apt/etc/apt/preferences"
    -o "Dir::Etc::preferencesparts=$WORK/apt/etc/apt/preferences.d"
    -o "Dir::State=$WORK/apt/var/lib/apt"
    -o "Dir::State::status=$WORK/apt/var/lib/dpkg/status"
    -o "Dir::Cache=$WORK/apt/var/cache/apt"
    -o "Dir::Etc::trusted=/etc/apt/trusted.gpg"
    -o "Dir::Etc::trustedparts=/etc/apt/trusted.gpg.d"
    -o "Acquire::Languages=none"
    -o "Acquire::ForceIPv4=true"
    -o "APT::Install-Recommends=false"
    -o "APT::Architecture=amd64"
    -o "APT::Architectures=amd64"
)

apt-get "${APT_OPTS[@]}" update >/dev/null 2>&1 || {
    echo "ERRO: apt-get update falhou no índice temporário." >&2
    apt-get "${APT_OPTS[@]}" update 2>&1 | tail -5 >&2
    exit 1
}

# ---------------------------------------------------------------------------
# 3. Fechamento de dependências, menos o que a base já tem.
#
# --recurse segue também as alternativas ("a | b" baixa os dois). Isso
# super-inclui um pouco, o que é preferível a faltar pacote na hora da
# instalação offline.
# ---------------------------------------------------------------------------
echo "=== [3/6] Calculando o fechamento de dependências..."
apt-cache "${APT_OPTS[@]}" depends --recurse \
    --no-recommends --no-suggests --no-conflicts --no-breaks --no-replaces --no-enhances \
    "${WANTED[@]}" 2>/dev/null \
    | grep -v '^ ' | grep -v '^<' | sed 's/:amd64$//' | sort -u > "$WORK/fechamento.txt"

printf '%s\n' "${WANTED[@]}" | sort -u > "$WORK/wanted.txt"

# ─── Subtração da base é por VERSÃO, não por nome ───────────────────────────
# Tentei subtrair só pelo nome e a simulação de instalação offline reprovou:
# o `sqlite3` do jammy-updates exige `libsqlite3-0` na versão EXATA dele, e a
# ISO base (de 2024) traz uma anterior. Como libsqlite3-0 "já estava na base",
# ele não era embutido, e a instalação offline travava em dependência
# insatisfeita. Regra correta: só pular o pacote quando a versão da base já é
# igual ou mais nova que a candidata — o resto é atualização obrigatória e
# precisa viajar dentro da ISO.
TOTAL=0
PULADOS=0
: > "$WORK/existe.txt"
while read -r pkg; do
    [[ -z "$pkg" ]] && continue
    # A saída é capturada antes de filtrar: `apt-cache show | awk '…exit'` faz o
    # awk fechar o pipe primeiro, e o SIGPIPE resultante derruba o script por
    # causa do `pipefail`.
    info="$(apt-cache "${APT_OPTS[@]}" show "$pkg" 2>/dev/null || true)"
    sz="$(awk '/^Size: /{print $2; exit}' <<<"$info")"
    [[ -z "$sz" ]] && continue

    if ! grep -qxF "$pkg" "$WORK/wanted.txt" && [[ -s "$WORK/base.txt" ]]; then
        ver_cand="$(awk '/^Version: /{print $2; exit}' <<<"$info")"
        ver_base="$(awk -F'\t' -v p="$pkg" '$1==p{print $2; exit}' "$WORK/base.txt")"
        if [[ -n "$ver_base" && -n "$ver_cand" ]] \
           && dpkg --compare-versions "$ver_base" ge "$ver_cand"; then
            PULADOS=$(( PULADOS + 1 ))
            continue
        fi
    fi

    TOTAL=$(( TOTAL + sz ))
    echo "$pkg" >> "$WORK/existe.txt"
done < "$WORK/fechamento.txt"

MB=$(( TOTAL / 1024 / 1024 ))
echo "  -> fechamento: $(wc -l < "$WORK/fechamento.txt") pacotes"
echo "  -> já na base na mesma versão (pulados): $PULADOS"
echo "  -> a baixar:   $(wc -l < "$WORK/existe.txt") pacotes  (~${MB} MB)"

if [[ "$ESTIMAR" == "1" ]]; then
    echo
    echo "Modo ESTIMAR: nada foi baixado. Lista em $WORK/existe.txt (apagada ao sair)."
    echo "Maiores pacotes:"
    while read -r pkg; do
        info="$(apt-cache "${APT_OPTS[@]}" show "$pkg" 2>/dev/null || true)"
        awk -v p="$pkg" '/^Size: /{printf "%8.1f MB  %s\n", $2/1048576, p; exit}' <<<"$info"
    done < "$WORK/existe.txt" | sort -rn | head -15 || true
    exit 0
fi

# ---------------------------------------------------------------------------
# 4. Download.
# ---------------------------------------------------------------------------
echo "=== [4/6] Baixando os .deb para $DEB_DIR..."
mkdir -p "$DEB_DIR"
cd "$DEB_DIR"

FALHOU=()
# Retomada: o que já está em disco não é baixado de novo. Um build
# interrompido (ou uma reindexação) não custa mais 400 MB de rede.
: > "$WORK/faltando.txt"
JA_TINHA=0
while read -r pkg; do
    [[ -z "$pkg" ]] && continue
    if compgen -G "${pkg}_*.deb" >/dev/null 2>&1; then
        JA_TINHA=$(( JA_TINHA + 1 ))
    else
        echo "$pkg" >> "$WORK/faltando.txt"
    fi
done < "$WORK/existe.txt"
(( JA_TINHA > 0 )) && echo "  -> $JA_TINHA pacotes já estavam em disco"

# Em lotes de 40: se um lote falhar, reprocessa item a item para isolar quem
# quebrou, em vez de perder os 40.
mapfile -t LISTA < "$WORK/faltando.txt"
i=0
while (( i < ${#LISTA[@]} )); do
    lote=( "${LISTA[@]:i:40}" )
    if ! apt-get "${APT_OPTS[@]}" download "${lote[@]}" >/dev/null 2>&1; then
        for p in "${lote[@]}"; do
            apt-get "${APT_OPTS[@]}" download "$p" >/dev/null 2>&1 || FALHOU+=( "$p" )
        done
    fi
    i=$(( i + 40 ))
    printf '\r  -> %d/%d pacotes' "$(( i < ${#LISTA[@]} ? i : ${#LISTA[@]} ))" "${#LISTA[@]}"
done
echo

if (( ${#FALHOU[@]} > 0 )); then
    echo "  !! não baixaram (${#FALHOU[@]}): ${FALHOU[*]}"
    echo "     Não é fatal: o install.sh cai para o apt online nesses casos."
fi

# ---------------------------------------------------------------------------
# 4.5. Poda: joga fora o que não é alcançável a partir dos pacotes pedidos.
#
# `apt-cache depends --recurse` expande TODAS as alternativas, e uma delas é
# fatal para o tamanho: alguém no fechamento depende do virtual
# `aspell-dictionary`/`hunspell-dictionary`, e isso arrasta os ~69 dicionários
# de todos os idiomas (52 MB) que nenhum PDV vai usar.
#
# A poda é por alcançabilidade real: partindo dos pacotes pedidos, segue
# Depends/Pre-Depends. Quem não é alcançado entrou por um galho de alternativa
# e sai. Quando uma dependência só é satisfeita por virtual, mantemos no máximo
# 2 provedores (preferindo pt-BR/en-US) em vez de todos.
# ---------------------------------------------------------------------------
echo "=== [4.5/6] Podando pacotes inalcançáveis..."
cd "$DEB_DIR"
apt-ftparchive packages . > "$WORK/Packages.pre" 2>/dev/null

if command -v python3 >/dev/null 2>&1; then
    python3 - "$WORK/Packages.pre" "$DEB_DIR" "${WANTED[@]}" <<'PY' > "$WORK/podar.txt"
import sys, re
packages_file, deb_dir, *roots = sys.argv[1:]

stanzas, atual = [], {}
with open(packages_file, encoding='utf-8', errors='replace') as fh:
    for linha in fh:
        if not linha.strip():
            if atual:
                stanzas.append(atual); atual = {}
            continue
        if linha[0].isspace():
            continue
        if ':' in linha:
            chave, _, valor = linha.partition(':')
            atual[chave.strip()] = valor.strip()
if atual:
    stanzas.append(atual)

por_nome, provedores = {}, {}
for st in stanzas:
    nome = st.get('Package')
    if not nome:
        continue
    por_nome[nome] = st
    for prov in st.get('Provides', '').split(','):
        prov = re.split(r'[ (]', prov.strip())[0]
        if prov:
            provedores.setdefault(prov, []).append(nome)

def preferencia(nome):
    # pt-BR primeiro, depois en-US; o resto por nome para ser determinístico.
    if 'pt-br' in nome or nome.endswith('-pt'):
        return (0, nome)
    if 'en-us' in nome or 'american' in nome:
        return (1, nome)
    return (2, nome)

vivos, fila = set(), list(roots)
while fila:
    nome = fila.pop()
    if nome in vivos or nome not in por_nome:
        continue
    vivos.add(nome)
    st = por_nome[nome]
    bruto = ', '.join(v for v in (st.get('Depends'), st.get('Pre-Depends')) if v)
    for grupo in bruto.split(','):
        grupo = grupo.strip()
        if not grupo:
            continue
        alternativas = [re.split(r'[ (:]', alt.strip())[0] for alt in grupo.split('|')]
        alternativas = [a for a in alternativas if a]
        reais = [a for a in alternativas if a in por_nome]
        if reais:
            fila.extend(reais)
            continue
        # Só virtual: mantém no máximo 2 provedores.
        candidatos = []
        for alt in alternativas:
            candidatos.extend(provedores.get(alt, []))
        fila.extend(sorted(set(candidatos), key=preferencia)[:2])

for nome, st in por_nome.items():
    if nome not in vivos:
        print(st.get('Filename', ''))
PY

    PODADOS=0
    LIBERADO=0
    while read -r arquivo; do
        [[ -z "$arquivo" || ! -f "$arquivo" ]] && continue
        LIBERADO=$(( LIBERADO + $(stat -c %s "$arquivo") ))
        rm -f "$arquivo"
        PODADOS=$(( PODADOS + 1 ))
    done < "$WORK/podar.txt"
    echo "  -> $PODADOS pacotes removidos (~$(( LIBERADO / 1024 / 1024 )) MB liberados)"
else
    echo "  !! python3 ausente — poda ignorada (repo fica maior, mas funciona)"
fi

# ---------------------------------------------------------------------------
# 5. Índice do repositório (Packages.gz + Release).
#
# Sem isso o `deb [trusted=yes] file:...` não resolve nada. Os caminhos são
# relativos ao próprio diretório, então o repo funciona de dentro da ISO
# (/cdrom/pdv/...) e depois de copiado (/var/www/pdv/deploy/pacotes/deb).
# ---------------------------------------------------------------------------
echo "=== [5/6] Gerando índice do repositório offline..."
cd "$DEB_DIR"
apt-ftparchive packages . > Packages
gzip -9cn Packages > Packages.gz
apt-ftparchive \
    -o APT::FTPArchive::Release::Origin="PDV" \
    -o APT::FTPArchive::Release::Label="PDV offline" \
    -o APT::FTPArchive::Release::Suite="stable" \
    -o APT::FTPArchive::Release::Codename="$CODENAME" \
    -o APT::FTPArchive::Release::Architectures="amd64" \
    -o APT::FTPArchive::Release::Components="main" \
    release . > Release

{
    echo "# Repositório APT offline embutido na ISO do PDV"
    echo "# Gerado por deploy/baixar-pacotes.sh"
    echo "# Série: $CODENAME   Mirror: $MIRROR"
    echo "# Chromium via PPA xtradeb: $PPA_CHROMIUM"
    echo
    echo "## Pedidos explicitamente"
    printf '%s\n' "${WANTED[@]}"
    echo
    echo "## Arquivos"
    ls -1 *.deb 2>/dev/null | sort
} > "$PACOTES_DIR/MANIFEST.txt"

chown -R www-data:www-data "$PACOTES_DIR" 2>/dev/null || true

# ---------------------------------------------------------------------------
# 6. Conferência: a instalação offline resolve DE VERDADE?
#
# Monta um /var/lib/dpkg/status sintético com exatamente os pacotes (e versões)
# que a ISO instala, aponta o apt SÓ para o repo local e simula a instalação.
# Se faltar dependência, o erro aparece aqui — na máquina de build, em segundos
# — e não no cliente, depois de gravar o pendrive e dar boot.
# ---------------------------------------------------------------------------
echo "=== [6/6] Conferindo se a instalação offline resolve..."
if [[ ! -s "$WORK/base.txt" ]] || ! command -v python3 >/dev/null 2>&1; then
    echo "  !! sem manifest da base ou sem python3 — conferência ignorada"
else
    SIM="$WORK/sim"
    mkdir -p "$SIM/etc/apt/sources.list.d" "$SIM/etc/apt/preferences.d" \
             "$SIM/var/lib/apt/lists/partial" "$SIM/var/cache/apt/archives/partial" \
             "$SIM/var/lib/dpkg"

    # Multi-Arch: allowed é necessário para satisfazer dependências escritas
    # como `perl:any` / `python3:any` — sem isso a simulação acusa falso
    # negativo em pacotes que a base tem de sobra.
    awk -F'\t' '{
        printf "Package: %s\nStatus: install ok installed\nPriority: optional\n", $1
        printf "Section: misc\nArchitecture: amd64\nMulti-Arch: allowed\n"
        printf "Version: %s\nDescription: base da ISO\n\n", ($2 == "" ? "0" : $2)
    }' "$WORK/base.txt" > "$SIM/var/lib/dpkg/status"

    echo "deb [trusted=yes] file:$DEB_DIR ./" > "$SIM/etc/apt/sources.list"
    printf 'Package: *\nPin: origin ""\nPin-Priority: 1100\n' \
        > "$SIM/etc/apt/preferences.d/99-pdv-offline"

    SIM_OPTS=(
        -o "Dir::Etc::sourcelist=$SIM/etc/apt/sources.list"
        -o "Dir::Etc::sourceparts=$SIM/etc/apt/sources.list.d"
        -o "Dir::Etc::preferences=$SIM/etc/apt/preferences"
        -o "Dir::Etc::preferencesparts=$SIM/etc/apt/preferences.d"
        -o "Dir::State=$SIM/var/lib/apt"
        -o "Dir::State::status=$SIM/var/lib/dpkg/status"
        -o "Dir::Cache=$SIM/var/cache/apt"
        -o "Acquire::Languages=none"
        -o "APT::Install-Recommends=false"
        -o "APT::Architecture=amd64"
        -o "APT::Architectures=amd64"
        -o "APT::Get::AllowUnauthenticated=true"
    )
    apt-get "${SIM_OPTS[@]}" update >/dev/null 2>&1 || true

    # A mesma lista que o install.sh instala, mais os navegadores.
    ALVOS=( nginx php8.1-fpm php8.1-sqlite3 php8.1-mysql php8.1-curl php8.1-mbstring
            php8.1-xml sqlite3 mariadb-server xserver-xorg xinit openbox unclutter
            x11-xserver-utils cron curl ca-certificates pwgen ufw surf )
    [[ "$PPA_CHROMIUM" == "1" ]] && ALVOS+=( chromium )

    if apt-get "${SIM_OPTS[@]}" install -s --no-install-recommends "${ALVOS[@]}" \
         > "$WORK/sim.log" 2>&1; then
        NOVOS="$(grep -cE '^Inst ' "$WORK/sim.log" || true)"
        echo "  -> OK: a instalação offline resolve ($NOVOS pacotes seriam instalados)"
    else
        echo "  !! ATENÇÃO: a instalação offline NÃO resolve com o que foi embutido."
        echo "     O install.sh vai cair para o apt online nesses pacotes — ou seja,"
        echo "     a instalação no cliente volta a depender da rede dele."
        grep -A20 -iE 'dependências não satisfeitas|unmet dependencies' "$WORK/sim.log" \
            | head -25 || tail -15 "$WORK/sim.log"
    fi
fi

echo
echo "================================================================"
echo "  Repositório offline pronto."
echo "  Diretório: $DEB_DIR"
echo "  Pacotes:   $(ls -1 "$DEB_DIR"/*.deb 2>/dev/null | wc -l)"
echo "  Tamanho:   $(du -sh "$PACOTES_DIR" | cut -f1)"
echo "  Manifest:  $PACOTES_DIR/MANIFEST.txt"
echo "================================================================"
