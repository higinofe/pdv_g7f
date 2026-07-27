# Imagem bootável do PDV — passo a passo

Três caminhos. Em ordem de menor → maior esforço.

> A VM atual já está **resetada** (DB virgem, logs limpos) e contém os scripts
> em `/var/www/pdv/deploy/`. As três opções partem desse estado.

---

## Opção A — OVA (VirtualBox export)  ★ mais rápido, vale para PoC

Resultado: arquivo `.ova` que qualquer máquina com VirtualBox importa e roda
exatamente como esta VM. **Só serve se o cliente vai rodar em VM.**

No host (Windows):

```powershell
# 1. Desliga a VM (do PDV)
VBoxManage controlvm "PDV" poweroff

# 2. Exporta como OVA (em formato OVA padrão, comprimido)
VBoxManage export "PDV" --output "C:\PDV.ova" --options manifest,nomacs

# 3. Para usar em outra máquina:
#    VirtualBox → Arquivo → Importar appliance → C:\PDV.ova
```

Tempo: ~5 min. Tamanho típico: 2–4 GB.

Para reset garantido antes do export, dentro da VM:

```bash
sudo bash /var/www/pdv/deploy/reset.sh   # opcional, ver script
sudo shutdown -h now
```

---

## Opção B — Imagem .img clonada via `dd`  ★ deploy físico se hardware idêntico

Resultado: imagem binária do disco da VM. Flasha em pendrive com
[Rufus](https://rufus.ie) ou `dd`, conecta no PC do cliente, dá boot e pronto.

> ⚠️ Só funciona em hardware **igual ou compatível** (firmware UEFI/BIOS,
> arquitetura, drivers). Não há ajuste de hardware no boot.

### Passos

1. **No host (Windows com VirtualBox)** — exporta o disco da VM:

   ```powershell
   VBoxManage clonemedium disk "C:\caminho\disco-da-vm.vdi" "C:\PDV.img" --format RAW
   ```

2. Comprime (opcional, ajuda na distribuição):

   ```powershell
   # No WSL ou Git Bash
   gzip -9 PDV.img      # gera PDV.img.gz
   ```

3. **No PC alvo**, gravar a `.img` no pendrive ou SSD:
   - Com Rufus: selecione `PDV.img`, marca "DD Image mode", grava.
   - Ou `dd if=PDV.img of=/dev/sdX bs=4M status=progress` (Linux).

4. Boot do PC alvo apontando para esse pendrive/SSD. Roda igual à VM.

> Em alguns hardwares, depois do primeiro boot é preciso rodar
> `sudo dpkg-reconfigure -plow unattended-upgrades` e atualizar a UUID do
> `/etc/fstab`. Para PDVs em produção, prefira a Opção C.

---

## Opção C — ISO autoinstall (Ubuntu Subiquity)  ★ recomendada para produção

Resultado: pendrive bootável genérico. Plugou no PDV → escolhe boot → **10–15 min
depois** o PDV está pronto, com tudo instalado, login automático, Chromium em
modo kiosk apontando para o app. Funciona em qualquer hardware compatível com
Ubuntu Server.

### O que já está pronto no projeto

```
deploy/autoinstall/
├── user-data        # Configuração do instalador subiquity
└── meta-data        # Identificador (placeholder)
deploy/install.sh    # Script de provisionamento (nginx, php, kiosk)
deploy/nginx-pdv.conf
```

### Passos no host (Windows)

#### 1. Baixar a ISO oficial do Ubuntu Server 22.04 ou 24.04 LTS

https://ubuntu.com/download/server  → `ubuntu-22.04.5-live-server-amd64.iso`

#### 2. (uma vez) Trocar a senha do usuário de manutenção

Abra `deploy/autoinstall/user-data` (na VM, ou copie pro host), troque o hash
em `identity.password`. Gere o hash dentro da VM ou no WSL:

```bash
mkpasswd -m sha-512 'sua-senha-forte'
```

#### 3. Mastering: gerar a ISO customizada

**No Windows com WSL** (caminho mais simples — Ubuntu já configurado dentro do WSL):

```bash
sudo apt-get install -y xorriso 7zip-full

# Extrai a ISO oficial em uma pasta
mkdir iso-base && 7z x ubuntu-22.04.5-live-server-amd64.iso -oiso-base

# Copia os arquivos de autoinstall para a raiz da ISO
mkdir -p iso-base/nocloud
cp /caminho/para/deploy/autoinstall/user-data iso-base/nocloud/
cp /caminho/para/deploy/autoinstall/meta-data iso-base/nocloud/

# Copia o projeto inteiro para dentro da ISO (em /cdrom/pdv após boot)
rsync -a /caminho/para/projeto-pdv/ iso-base/pdv/ \
    --exclude='.git' --exclude='database/pdv.db*' --exclude='logs/*.log'

# Edita iso-base/boot/grub/grub.cfg adicionando "autoinstall ds=nocloud;s=/cdrom/nocloud/"
#    nas linhas "linux ... ---" da entrada padrão de boot.
sed -i 's|linux /casper/vmlinuz |linux /casper/vmlinuz autoinstall ds=nocloud;s=/cdrom/nocloud/ |' \
    iso-base/boot/grub/grub.cfg

# Reempacota a ISO bootável
xorriso -as mkisofs -r \
    -V "PDV-AUTOINSTALL" \
    -J -joliet-long \
    -b boot/grub/i386-pc/eltorito.img -no-emul-boot -boot-load-size 4 -boot-info-table \
    -eltorito-alt-boot \
    -e EFI/boot/bootx64.efi -no-emul-boot \
    -isohybrid-gpt-basdat \
    -o PDV-instalador.iso \
    iso-base/
```

**Alternativa GUI (sem WSL):** [Cubic](https://launchpad.net/cubic) — abre a
ISO oficial, deixa você adicionar arquivos e gerar uma nova ISO via wizard.

#### 4. Gravar no pendrive

[Rufus](https://rufus.ie):
- ISO: `PDV-instalador.iso`
- Partition scheme: GPT (UEFI) ou MBR (legado)
- Modo: DD Image quando perguntar
- Gravar

#### 5. Bootar no PC alvo

- F12 / DEL para entrar no menu de boot
- Escolher o pendrive
- O Subiquity vai aparecer brevemente confirmando o autoinstall
- ~10 min depois: PC reinicia direto no PDV em modo kiosk, pronto pra uso

---

## Pós-instalação

- **PDV abre automaticamente** em http://localhost no Chromium kiosk
- **Credenciais default:** admin / 4578 (operador admin), caixa1 / 1234 (operador comum)
- **Senha admin (Ctrl+,):** padrão `admin` — Ctrl+Shift+A dentro do PDV para trocar
- **Endpoints do ERP:** Ctrl+, dentro do PDV para configurar API_URL / TOKEN
- **Manutenção (SSH/console):** logue como `manutencao` (senha que você gerou)
- **Sair do kiosk:** Ctrl+Alt+F2 vai pro getty, login com manutencao

### v6 — banco compartilhado entre PDVs

Cada instalação já vem com MariaDB + driver `pdo_mysql` prontos. O papel
default é `standalone` (banco SQLite local, idêntico à v5).

Para montar um cenário com vários PDVs compartilhando o mesmo banco:

1. **No PDV servidor** (geralmente o caixa principal ou um mini-PC dedicado):
   - Ctrl+, → bloco "Banco compartilhado" → papel **Servidor**
   - Confirme host=`127.0.0.1`, porta=`3306`, banco=`pdv`, usuário=`pdv`
   - A senha já está gravada no `.env` durante a instalação — mostre-a com
     `sudo grep PDV_SERVIDOR_SENHA /var/www/pdv/config/.env`
2. **Em cada PDV cliente** (caixas secundários):
   - Ctrl+, → bloco "Banco compartilhado" → papel **Cliente**
   - Host = IP LAN do servidor (ex.: `192.168.0.50`), porta `3306`,
     mesmas credenciais que aparecem no `.env` do servidor
   - Botão "Testar banco" deve retornar `Conexão OK com … (MariaDB X.Y.Z, N ms)`
3. **Comportamento durante outage**: se o cliente perde conexão com o
   servidor, aparece um banner vermelho na topbar. Vendas continuam (vão pro
   SQLite local). Operações que dependem do banco compartilhado bloqueiam
   com mensagem explicando qual
   PDV servidor não respondeu. Quando o servidor volta, o banner vira
   amarelo "N vendas offline a sincronizar — clique" e o operador pode
   drenar a fila.

## Diferenças entre as opções (resumo)

| Critério | A (OVA) | B (.img dd) | C (Autoinstall) |
|---|---|---|---|
| Tempo de gerar | 5 min | 30 min | 1-2 h (1ª vez) |
| Funciona em hardware variado | ❌ (só VM) | ❌ | ✅ |
| Tamanho do arquivo | 2-4 GB | 5-10 GB | 1.5-2 GB |
| Reinstalável | ✅ | ⚠️ (clone exato) | ✅ |
| Cliente final | Desenvolvedor | Idêntico ao seu | Qualquer |
| Manutenção do template | Snapshot da VM | Refazer dd | Edita user-data |
