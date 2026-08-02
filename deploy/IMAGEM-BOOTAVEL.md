# Imagem bootável do PDV — ISO v7

A partir da v7 a ISO é **boot e esquece**: dá boot no pendrive e, sem nenhuma
pergunta, a máquina termina instalada, configurada e com o PDV abrindo em tela
cheia. Não há mais a tela pedindo IP — o endereço vem por DHCP.

> ⚠️ **A instalação APAGA O DISCO da máquina alvo**, sem confirmação. É o preço
> de ser automática. O menu do grub avisa e tem uma entrada
> *"Cancelar instalacao (desligar)"* para quem deu boot no pendrive por engano;
> o timeout é de 10 s.

---

## O que a v7 mudou

| | v6 | v7 |
|---|---|---|
| Pausa pedindo IP e usuário | 2 telas interativas | **nenhuma** — DHCP |
| Nome da máquina | todas `pdv` | `pdv-<mac>`, único por máquina |
| Pacotes | baixados no 1º boot (~300 MB) | **embutidos na ISO** (~320 MB de .deb) |
| Navegador do kiosk | `chromium-browser` = snap de 300 MB | Chromium **.deb**, com `surf` de reserva |
| Mirror | `archive.ubuntu.com` | `br.archive.ubuntu.com`, sem traduções |
| Cron do ERP | **não era instalado** | instalado (a cada 2 min) |
| Resolução do kiosk | quebrava em 800x600 | modo 1368x768 aplicado no boot |
| Timeout do 1º boot | 30 min → estourava | 90 min, e sem loop de reboot |
| Credenciais no arquivo | `config/.env` do build ia dentro da ISO | excluído do build |

O motivo de quase toda essa lista: a v6 **não subia** na loja. O primeiro boot
tentava baixar o snap do Chromium por um link de 7,5 KB/s, estourava o timeout
do `pdv-setup.service`, o marcador de conclusão nunca era criado e a máquina
reiniciava em loop. Com os pacotes dentro da ISO, o primeiro boot não usa rede
para instalar nada.

---

## Gerar a ISO (na máquina de build)

```bash
# 1. Repositório APT offline (só precisa rodar quando mudar a lista de pacotes)
sudo bash deploy/baixar-pacotes.sh

# 2. A ISO. Reaproveita a v6 como base — não baixa o Ubuntu de novo.
sudo bash deploy/build-iso.sh v7
```

O `build-iso.sh` chama o `baixar-pacotes.sh` sozinho se o repositório offline
não existir. No fim ele imprime o SHA-256 e o link de download na rede local.

### Pré-requisitos do build

```bash
apt install -y xorriso p7zip-full rsync apt-utils python3-yaml python3-jsonschema
```

Espaço em disco: ~2× o tamanho da ISO base (o script confere antes e aborta com
instrução se faltar). Uma ISO antiga a mais em `deploy/` custa 2 GB.

### O que cada script faz

| Script | Papel |
|---|---|
| `deploy/baixar-pacotes.sh` | Baixa os `.deb` (com dependências) e indexa como repositório `file:`. Roda **só na build**, nunca no cliente |
| `deploy/build-iso.sh` | Extrai a ISO base, atualiza a árvore do PDV, embute os pacotes, ajusta o grub e reempacota |
| `deploy/autoinstall/user-data` | Receita do subiquity: nada interativo, DHCP, disco automático |
| `deploy/autoinstall/validar-user-data.py` | Valida o `user-data` contra o schema real do subiquity. Roda no início do build |
| `deploy/pdv-setup.service` | No 1º boot, chama o `install.sh` e reinicia no sucesso |
| `deploy/install.sh` | Instala e configura tudo: nginx, PHP, MariaDB, kiosk, cron |

#### Conferências automáticas

Três falhas passadas viraram teste, e o build reclama se voltarem a acontecer:

- `baixar-pacotes.sh` monta um `dpkg/status` sintético com os pacotes que a ISO
  instala e **simula a instalação offline**. Se faltar dependência, aparece na
  build — não na loja. (Foi assim que se descobriu que subtrair pacotes da base
  *por nome* quebrava o `sqlite3`, que exige a versão exata do `libsqlite3-0`.)
- `build-iso.sh` recusa a ISO se o `user-data` voltar a ter
  `interactive-sections`, e avisa se o `config/.env` do build entrar na imagem.
- `build-iso.sh` valida o `user-data` **contra o schema real do subiquity**
  (`deploy/autoinstall/subiquity-schema.json`) antes de extrair a ISO, e de novo
  na cópia que vai dentro da imagem. A primeira ISO v7 foi gravada e levada até
  a loja só para morrer em *"Malformed autoinstall in `early-commands` section"*:
  um comando sem aspas com `": "` no meio, que o YAML converte em dicionário em
  vez de string. Agora isso falha na build, em milissegundos.

##### Atualizando o schema do subiquity

O `subiquity-schema.json` foi extraído do próprio instalador que vai na ISO
(subiquity 24.08.1, do Ubuntu 22.04.5). Só precisa ser regerado se a **ISO base
do Ubuntu** mudar de versão:

```bash
# 1. Montar a ISO base → o squashfs do instalador → o snap do subiquity
sudo mount -o loop,ro deploy/PDV-instalador-v6.iso /mnt/iso
sudo mount -o loop,ro /mnt/iso/casper/ubuntu-server-minimal.ubuntu-server.installer.squashfs /mnt/sq
sudo mount -o loop,ro /mnt/sq/var/lib/snapd/seed/snaps/subiquity_*.snap /mnt/sub

# 2. O subiquity só roda a partir da própria raiz e quer escrever nela;
#    daí a raiz de symlinks num diretório gravável.
mkdir -p /tmp/subroot && ln -s /mnt/sub/* /tmp/subroot/
cd /tmp/subroot
PYTHONPATH=/mnt/sub/lib/python3.10/site-packages:/mnt/sub/usr/lib/python3/dist-packages \
    python3 -m subiquity.cmd.schema > /var/www/pdv/deploy/autoinstall/subiquity-schema.json

# 3. Desmontar (de dentro para fora)
sudo umount /mnt/sub /mnt/sq /mnt/iso
```

Precisa de `python3-jsonschema` e `python3-yaml` na máquina de build — sem eles o
validador avisa em voz alta que a conferência de schema **não** foi feita (as
regras estruturais continuam valendo).

### Variáveis úteis

```bash
SEM_PACOTES=1 sudo bash deploy/build-iso.sh v7    # ISO menor, instala com rede
PPA_CHROMIUM=0 sudo bash deploy/baixar-pacotes.sh # sem Chromium, só surf
BASE_ISO=/path/ubuntu-22.04.5-live-server-amd64.iso sudo bash deploy/build-iso.sh
```

---

## Gravar e instalar

1. **Gravar o pendrive** — [Rufus](https://rufus.ie) com modo *DD Image*, ou:
   ```bash
   sudo dd if=deploy/PDV-instalador-v7.iso of=/dev/sdX bs=4M status=progress oflag=sync
   ```
   Confira o SHA-256 antes (`sha256sum -c PDV-instalador-v7.iso.sha256`).

2. **Bootar** a máquina pelo pendrive (F12 / DEL no boot).

3. **Esperar.** Duas fases, sem intervenção:
   - Base do Ubuntu (~5 min) → reinicia sozinho
   - `pdv-setup.service` instala o PDV a partir dos pacotes da ISO (~5 min) →
     reinicia sozinho
   - Sobe no kiosk com o PDV em tela cheia

Total: **~10 a 15 min**. Se a tela ficar no console em vez do PDV, veja
*Diagnóstico* abaixo.

---

## Depois de instalar

| | |
|---|---|
| PDV | abre sozinho em tela cheia (`http://localhost`) |
| Acesso pela rede | `http://<ip-da-maquina>` |
| Nome da máquina | `pdv-<6 dígitos do MAC>` |
| Operadores | `admin` / `4578` · `caixa1` / `1234` |
| Senha admin (Ctrl+,) | `admin` — troque com Ctrl+Shift+A |
| Configurar o ERP | Ctrl+, dentro do PDV, ou `sudo pdv-config` por SSH |
| Manutenção | SSH como `manutencao` (senha definida no `user-data`) |
| Sair do kiosk | Ctrl+Alt+F2 → login `manutencao` |
| Sync com o ERP | cron do `www-data`, a cada 2 min |

**Troque a senha de manutenção antes de gerar ISOs para cliente.** O hash em
`deploy/autoinstall/user-data` é da senha `manutencao`:

```bash
mkpasswd -m sha-512 'sua-senha-forte'   # cole em identity.password
```

### Configuração de rede da loja

Ver `docs/INSTALACAO-REDE.md`. Em resumo: o primeiro PDV instalado é o
**central**, e o IP dele precisa ser estável (reserva no DHCP do roteador é o
caminho mais simples). Os demais viram terminais apontando para esse IP.

---

## Diagnóstico

O primeiro boot deixa rastro em dois lugares:

```bash
systemctl status pdv-setup          # rodou? falhou?
cat /var/log/pdv-setup.log          # saída completa do install.sh
journalctl -u pdv-setup -b          # o mesmo, pelo journal
```

| Sintoma | Onde olhar |
|---|---|
| Console de login em vez do PDV | `systemctl status pdv-setup`. Se falhou, o log diz em qual passo |
| PDV abre mas em resolução errada | `~pdv/.config/openbox/autostart` — bloco `ajustar_resolucao` |
| Tela do navegador em branco | `systemctl status nginx php8.1-fpm` e `curl -I http://localhost` |
| Nada abre, X não sobe | logue no tty2 e rode `startx` como `pdv` para ver o erro |
| Kiosk abriu, mas sem Chromium | `command -v chromium surf` — o fallback é o surf |

O kiosk tem respawn: se o navegador morrer, ele volta em 2 s. Quem lança é o
`~pdv/.config/openbox/autostart` (**não** o `.xinitrc`, que só sobe o openbox).

---

## Alternativas à ISO

Continuam válidas para casos específicos:

### OVA (VirtualBox) — só se o cliente roda em VM

```powershell
VBoxManage controlvm "PDV" poweroff
VBoxManage export "PDV" --output "C:\PDV.ova" --options manifest,nomacs
```

Clona o estado exato de uma VM já boa — útil quando a rede do cliente é ruim
demais até para copiar a ISO. Rode `sudo bash deploy/reset.sh` antes de exportar.

### Imagem `.img` por `dd` — só em hardware idêntico

```powershell
VBoxManage clonemedium disk "disco-da-vm.vdi" "C:\PDV.img" --format RAW
```

Grava com Rufus em modo DD. Sem ajuste de hardware no boot: se o firmware ou os
drivers diferirem, não sobe. Para produção, prefira a ISO.

| Critério | OVA | .img (dd) | **ISO v7** |
|---|---|---|---|
| Tempo de gerar | 5 min | 30 min | ~15 min |
| Hardware variado | ❌ só VM | ❌ | ✅ |
| Tamanho | 2–4 GB | 5–10 GB | ~2,5 GB |
| Instalação no cliente | importar | gravar | **automática** |
| Depende da internet da loja | não | não | **não** |
