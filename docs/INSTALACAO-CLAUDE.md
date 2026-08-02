# Instalação do PDV por agente — Ubuntu Server 24.04

**Público:** o agente (Claude Code) rodando **na máquina do PDV**, e quem o supervisiona.
**Objetivo:** partir de um Ubuntu Server 24.04 recém-instalado com rede funcionando e
terminar com o PDV operando em tela cheia, subindo direto no boot.

Substitui o caminho da ISO (`../deploy/IMAGEM-BOOTAVEL.md`). A ISO instalava sem nenhuma
pergunta, e por isso qualquer imprevisto de rede ou de pacote virava uma máquina morta sem
diagnóstico. Aqui cada etapa tem verificação e alguém pode responder uma pergunta.

---

## Como usar

**Quem instala:** instala o Ubuntu Server 24.04 (usuário `manutencao`, OpenSSH marcado),
confirma que há rede, instala o Claude Code e cola este documento inteiro no prompt, junto
com as respostas do §0.

**O agente:** executa §1 a §7 **em ordem**, com um `sudo` disponível. Cada fase termina num
**portão**: se o portão falhar, pare e relate — não siga para a fase seguinte. Uma máquina
que para no meio com o motivo na tela é recuperável; uma que "terminou" com o banco pela
metade não é.

---

## 0. Dados que o agente precisa antes de começar

Se algum destes não vier junto com o documento, **pergunte antes de instalar** — todos são
decisões de quem conhece a loja, e errar exige refazer configuração.

| Dado | Vale | Onde é usado |
|---|---|---|
| **Papel deste PDV** | `servidor` (central) · `cliente` (terminal) · `standalone` (loja de 1 caixa) | §4 |
| `PDV_ID` | `pdv_01`, `pdv_02`, … **único por máquina**, nunca `001` | §4 |
| `PDV_NOME` | nome exatamente como cadastrado no ERP, **≤ 30 caracteres** | §4 |
| `API_URL` | URL do ERP **terminando em `/api/pdv`** | §4 |
| `API_TOKEN` | token Bearer da empresa | §4 |
| `PDV_SERVIDOR_HOST` | **só se `cliente`:** IP fixo do central | §4 |
| `PDV_SERVIDOR_SENHA` | **só se `cliente`:** a senha do MariaDB gerada no central | §4 |
| Token do GitHub | para clonar o repositório privado | §2 |

**Regra de ouro da loja:** o **primeiro** PDV instalado é o **central**. Os outros apontam
para ele. Se este é o primeiro, o papel é `servidor`.

> Numa loja de vários caixas, instale e valide o central **inteiro** (até o §7) antes de
> começar o primeiro terminal. Terminal apontando para central mal configurado produz
> diagnóstico enganoso — o sintoma aparece no terminal e a causa está na outra máquina.

---

## 1. Pré-requisitos da máquina

```bash
# Distribuição — este documento é para a 24.04 (noble). A 22.04 (jammy) também serve.
. /etc/os-release && echo "$PRETTY_NAME / $VERSION_CODENAME"

# Rede e DNS resolvendo (o clone e os pacotes dependem disso)
ip -4 addr show scope global | grep inet
getent hosts github.com >/dev/null && echo "DNS ok"
curl -sf -o /dev/null -w 'github: %{http_code}\n' --max-time 15 https://github.com

# Espaço: o sistema + pacotes + Chromium passam de 3 GB
df -h /

# sudo sem pedir senha a cada comando ajuda, mas não é obrigatório
sudo -n true 2>/dev/null && echo "sudo sem senha" || echo "sudo vai pedir senha"
```

**Portão 1** — só siga se: codename `noble` ou `jammy`, IP presente, `github: 200`, e pelo
menos **4 GB** livres em `/`.

Se o codename for outro (`plucky`, `oracular`, …), **pare e avise**: os nomes de pacote e a
versão do PHP mudam, e o PPA do Chromium pode não publicar para essa série.

---

## 2. Clonar o repositório

O projeto tem que ficar em **`/var/www/pdv`** — o caminho está no vhost do nginx, no cron,
no sudoers e em vários scripts. Não instale em outro lugar.

```bash
sudo apt-get update
sudo apt-get install -y git
sudo mkdir -p /var/www
```

O token fica numa **variável**, para não ser repetido em cada comando e para poder ser
apagado com `unset` no fim:

```bash
# Se há uma PESSOA no terminal (o prompt não ecoa o que for digitado):
read -rsp 'Token do GitHub: ' GH_TOKEN; echo

# Se quem executa é o AGENTE, `read` travaria esperando teclado. Use o valor
# que o instalador passou no prompt, numa atribuição isolada:
GH_TOKEN='ghp_xxxxxxxxxxxxxxxxxxxx'
```

```bash
sudo git clone --branch main \
    "https://${GH_TOKEN}@github.com/higinofe/pdv_g7f.git" /var/www/pdv
```

> O token aparece no histórico da conversa do agente e, durante o clone, na lista de
> processos da máquina. Isso é inerente a clonar repositório privado com token — o que **não**
> pode acontecer é ele ficar guardado no disco depois (§2.2). Um token que passou por aqui
> deve ser **rotacionado** quando a instalação da loja terminar.

### 2.1 Qual branch

**`main` é a branch oficial da instalação.** A v7 foi mesclada nela (PR #1, merge `fa27542`) —
`feat/v7-banco-central-contingencia` não tem mais nada que `main` não tenha e **não deve ser
usada**. Instalar de uma branch de trabalho entrega uma máquina de loja num código que ninguém
garante.

Confira o que veio — a branch tem que ser `main` e o log tem que conter o merge da v7:

```bash
git -C /var/www/pdv branch --show-current      # main
git -C /var/www/pdv log --oneline -3
```

Confirme também que é mesmo v7 (e não uma cópia velha), antes de instalar:

```bash
grep -n "const APP" /var/www/pdv/app/Helpers/Versao.php        # 'v7'
grep -n "SCHEMA_VERSAO =" /var/www/pdv/app/Helpers/Database.php # '11'
```

### 2.2 Tirar o token do disco (obrigatório)

`git clone` com o token na URL **grava o token em `.git/config`**, em texto puro. Deixá-lo
ali significa que o token da organização fica numa máquina de loja, legível por quem tiver
acesso ao equipamento.

```bash
sudo git -C /var/www/pdv remote set-url origin https://github.com/higinofe/pdv_g7f.git

# Tem que responder 0. -F trata o token como texto literal, não como regex.
sudo grep -cF "$GH_TOKEN" /var/www/pdv/.git/config
unset GH_TOKEN
```

Depois disso `git pull` vai pedir credencial. É o comportamento desejado: atualização de
código é ação de manutenção, com alguém presente. Para automatizar mais tarde, use uma
deploy key por máquina (chave SSH só de leitura, revogável individualmente) — nunca o token
da organização.

**Portão 2** — `/var/www/pdv/public/index.php` existe, a branch é `main` com o merge da v7, e o
grep do token respondeu `0`.

---

## 3. Instalar

Tudo — pacotes, nginx, PHP, MariaDB, kiosk, cron — está em um script idempotente. **Não
reproduza os passos dele à mão:** ele já resolve ordem de boot, privilégio mínimo no banco,
socket do PHP-FPM da série certa e detecção da faixa de rede.

```bash
cd /var/www/pdv
sudo bash deploy/install.sh 2>&1 | tee /tmp/install-pdv.log
```

São 9 passos, ~10 a 20 min (o Chromium é a parte demorada). O que esperar:

| Passo | Faz | Detalhe que importa |
|---|---|---|
| 1 | Hostname `pdv-<mac>` | Único por máquina; dois `pdv` na rede tornam o DHCP ambíguo |
| 2 | Pacotes | nginx, PHP 8.3, MariaDB, Xorg, openbox, navegador |
| 3 | Projeto, banco local e `.env` | Cria `config/.env` a partir do `.env.example` (se já existir, **preserva**) |
| 4 | MariaDB | Gera senha aleatória, aplica GRANT restrito ao `/24` real |
| 5 | nginx | Ajusta o socket para a versão de PHP da série (8.3 na 24.04) |
| 6 | Usuário `pdv` | Dono da sessão gráfica |
| 7 | Autologin + kiosk | `.bash_profile` → `startx` → openbox → navegador |
| 8 | Cron | Sync com o ERP a cada 2 min |
| 9 | Boot no kiosk | `multi-user.target` + `getty@tty1` |

### 3.1 O navegador do kiosk

Nem a 22.04 nem a 24.04 têm `.deb` de Chromium no repositório oficial, e
`chromium-browser` é **só um gatilho de snap** — foi esse download de ~200 MB que estourou o
timeout da instalação da v6 na rede do cliente. O `install.sh` tenta, em ordem:

1. `chromium` já disponível (repo offline da ISO, ou PPA já configurado)
2. `chromium` do **PPA xtradeb** — `.deb` real, sem snap. É o caminho normal aqui
3. `chromium` **snap** — último recurso com o navegador de referência
4. `surf` — WebKit, `.deb` minúsculo, sempre funciona

O layout e os atalhos `Ctrl+letra` foram validados **no Chromium**. Terminar no `surf`
funciona, mas é degradado — se acontecer, relate.

Para forçar um caminho:

```bash
sudo PDV_PPA_CHROMIUM=0 bash deploy/install.sh   # sem o PPA (cai no snap ou surf)
sudo PDV_PERMITIR_SNAP=0 bash deploy/install.sh  # nunca snap
```

O `pdv-navegador` trata snap e `.deb` de formas diferentes, e a diferença é o perfil:

| Navegador | Perfil | Por quê |
|---|---|---|
| Chromium `.deb` (PPA/repo) | `--user-data-dir=/home/pdv/.chromium-pdv` | Perfil fixo, separado de navegação manual |
| Chromium **snap** | **nenhuma flag** — o snap usa `~/snap/chromium/` | O confinamento (interface `home`) só libera arquivos **não ocultos** do `$HOME`; com `--user-data-dir` apontando para um diretório oculto o AppArmor nega e o navegador nem abre |
| `surf` | não se aplica | — |

A detecção é em runtime (`/snap/*` ou `readlink -f` = `/usr/bin/snap`), não na instalação — um
Chromium que mude de origem depois continua abrindo.

### 3.2 Se a faixa de rede for detectada errada

O GRANT e a regra de firewall usam o `/24` real desta máquina. Loja com mais de uma faixa:

```bash
sudo PDV_LAN='192.168.5.%' bash deploy/install.sh
```

**Portão 3** — o script termina com o quadro "Instalação concluída" e:

```bash
curl -s -o /dev/null -w 'PDV local: %{http_code}\n' http://localhost/
systemctl is-active nginx mariadb cron
```

`200` e três `active`. Se o `install.sh` morreu no meio, o log está em
`/tmp/install-pdv.log` — **releia o passo que falhou antes de rodar de novo**. Rodar
novamente é seguro (é idempotente), mas repetir sem entender só repete a falha.

---

## 4. Configurar papel e ERP

Numa instalação nova, `config/.env` é a única fonte de configuração — pode editar direto.

> ⚠️ **Numa máquina já usada isso não vale.** Os overrides gravados pela UI
> (`configuracoes.env.*` no SQLite) **vencem o `.env`**. Confira antes:
>
> ```bash
> sudo sqlite3 /var/www/pdv/database/pdv.db \
>   "SELECT chave FROM configuracoes WHERE chave LIKE 'env.%'"
> ```
>
> Se listar algo, editar o `.env` não tem efeito. Limpe o override:
>
> ```bash
> sudo -u www-data php -r 'require "/var/www/pdv/app/bootstrap.php";
>   App\Helpers\Env::limparOverride("API_URL");'
> ```

Edite os valores do §0:

```bash
sudo nano /var/www/pdv/config/.env
```

| Chave | Central (`servidor`) | Terminal (`cliente`) |
|---|---|---|
| `API_URL` | URL do ERP terminando em `/api/pdv` | igual ao central |
| `API_TOKEN` | token da empresa | igual ao central |
| `PDV_ID` | `pdv_01` | `pdv_02`, `pdv_03`, … |
| `PDV_NOME` | nome no ERP | nome **deste** terminal |
| `PDV_ROLE` | `servidor` | `cliente` |
| `PDV_SERVIDOR_HOST` | `127.0.0.1` | **IP fixo do central** |
| `PDV_SERVIDOR_SENHA` | a gerada na instalação (já está no `.env`) | a **mesma** senha do central |

Não mexa em `PDV_SERVIDOR_PORTA`, `PDV_SERVIDOR_BANCO`, `PDV_SERVIDOR_USUARIO` nem
`PDV_SERVIDOR_TIMEOUT`. O timeout curto (2 s) é intencional: é ele que faz um central
desligado custar uma sondagem a cada 30 s em vez de segundos em cada clique.

O arquivo precisa continuar legível pelo `php-fpm` depois de editado:

```bash
sudo chown root:www-data /var/www/pdv/config/.env && sudo chmod 640 /var/www/pdv/config/.env
```

**`PDV_ID` nunca fica em `001` com papel `servidor` ou `cliente`.** Dois PDVs com o mesmo id
fazem um enxergar o caixa aberto do outro. A UI bloqueia isso; editando o `.env` à mão, o
bloqueio não passa por você — a checagem é sua.

### 4.1 Só no central: fixar o endereço

A instalação usa DHCP, e **o IP do central precisa ser estável**: se ele mudar, todos os
terminais caem em contingência ao mesmo tempo e sem aviso.

Prefira **reserva de DHCP no roteador** (nada a mudar na máquina). Se não houver essa opção,
veja o netplan pronto em `INSTALACAO-REDE.md` §1.1.

Anote o IP — é o `PDV_SERVIDOR_HOST` de todos os terminais:

```bash
hostname -I | awk '{print $1}'
```

### 4.2 Só no terminal: confirmar que já existe um central

**Antes** de configurar como `cliente`, confirme que você não vai criar um segundo central
por engano — dois centrais são dois bancos divergentes e venda duplicada no ERP:

```bash
sudo bash /var/www/pdv/deploy/procurar-central.sh
```

Tem que encontrar o IP do central. Se não encontrar, é rede ou firewall: **resolva antes**.

### 4.3 Só no central: liberar um terminal fora do `/24`

```bash
sudo bash /var/www/pdv/deploy/permitir-terminal.sh 192.168.0.42
sudo bash /var/www/pdv/deploy/permitir-terminal.sh --listar
```

**Portão 4** — o papel efetivo é o esperado:

```bash
sudo -u www-data php -r 'require "/var/www/pdv/app/bootstrap.php";
  echo App\Helpers\Database::modo(), " / ", App\Helpers\Database::driver(), "\n";'
```

| Papel configurado | Esperado |
|---|---|
| `servidor` | `servidor / mysql` |
| `cliente` | `cliente_online / mysql` |
| `standalone` | `standalone / sqlite` |

Se um `cliente` responder `cliente_offline`, o motivo é explícito:

```bash
sudo -u www-data php -r 'require "/var/www/pdv/app/bootstrap.php";
  echo App\Helpers\Database::ultimoErroConexao(), "\n";'
```

| Mensagem | Causa |
|---|---|
| `Connection timed out` | central desligado, IP errado ou firewall |
| `Connection refused` | MariaDB parado, ou ainda em `bind-address=127.0.0.1` |
| `Access denied` | senha diferente da do central, ou GRANT não cobre este IP |
| `banco na versão N, precisa da M` | **atualize o central primeiro** |

---

## 5. Verificar a instalação

```bash
sudo bash /var/www/pdv/deploy/verificar-instalacao.sh
```

São 10 blocos: sistema, PHP, servidor web, banco local, MariaDB, `.env`, papel, kiosk, sync
e firewall. Só lê — não altera configuração, não cria dados de teste e não imprime token nem
senha. Sai `0` sem falhas, `1` com falha.

**Portão 5** — **zero falhas.** Avisos são aceitáveis, mas leia cada um: `ufw INATIVO` e
`papel: standalone` numa loja de vários caixas são avisos que costumam significar trabalho
não terminado.

> Não confunda com `deploy/verificar-v7.sh`: aquele é a suíte de regressão do
> desenvolvimento, cria dados de teste e **commita**. Não rode numa máquina de loja.

---

## 6. Kiosk: boot direto no PDV

```bash
sudo reboot
```

A máquina deve subir, logar sozinha no usuário `pdv` e abrir o PDV em tela cheia, **sem
mostrar terminal e sem pedir senha**.

O que acontece no boot, na ordem — importa saber onde olhar:

```
getty@tty1 (autologin pdv)
  └─ ~/.bash_profile         → startx
       └─ ~/.xinitrc         → openbox-session
            └─ ~/.config/openbox/autostart   ← É AQUI que o navegador abre
                 ├─ ajusta resolução (xrandr, só se a tela < 1280 px)
                 ├─ xset: sem DPMS, sem screensaver, sem cursor
                 ├─ espera até 90 s o http://localhost responder
                 └─ pdv-navegador, em laço (se morrer, volta sozinho)
```

**O navegador é lançado pelo `autostart` do openbox, não pelo `.xinitrc`.** Depurar boot do
kiosk no arquivo errado já custou uma sessão inteira.

Diagnóstico quando a tela não abre — via SSH, sem mexer na máquina:

```bash
systemctl status getty@tty1 --no-pager | head -20
sudo -u pdv DISPLAY=:0 xrandr | head -5        # o X está de pé?
pgrep -a chromium || pgrep -a surf             # o navegador está rodando?
sudo journalctl -b -u getty@tty1 --no-pager | tail -30
```

| Sintoma | Causa provável | O que fazer |
|---|---|---|
| Para no login de texto | autologin não aplicado | conferir `/etc/systemd/system/getty@tty1.service.d/override.conf` |
| Tela preta, X de pé | navegador ausente ou falhando | rodar `sudo -u pdv DISPLAY=:0 /usr/local/bin/pdv-navegador` e ler o erro |
| Chromium snap não abre | `--user-data-dir` oculto negado pelo AppArmor | no ramo snap, `pdv-navegador` **não** pode passar `--user-data-dir` (§3.1) |
| "Não foi possível conectar" | nginx/php-fpm subiram depois dos 90 s | `systemctl status nginx php8.3-fpm` |
| Layout empilhado, atalhos cortados | tela em 800x600 (GPU virtual) | o `autostart` já força 1366x768; ver se o `xrandr` falhou |
| `F11`/`F12` não fazem nada | o navegador/WM engole essas teclas | é esperado — os atalhos do PDV são `Ctrl+letra` |

**Portão 6** — o PDV aparece em tela cheia depois de um reboot **de verdade** (não vale só
`startx` na mão: o que se está testando é o boot).

---

## 7. Teste de aceitação

Nenhuma máquina é entregue sem isso. Detalhe e a matriz completa da loja em
`INSTALACAO-REDE.md` §4.

| # | Teste | Esperado |
|---|---|---|
| 1 | Login do operador (`admin` / `4578`) | Entra |
| 2 | Abrir caixa | Sessão aberta |
| 3 | Carga de produtos (`Ctrl+,` → *Testar conexão*) | ERP responde e o `?pdv=` é aceito |
| 4 | Uma venda | Conclui e chega ao ERP com **este** PDV |
| 5 | Fechar caixa | Fechamento chega ao ERP |
| 6 | `sudo reboot` | Volta sozinho no PDV em tela cheia |

Se este PDV é **terminal**, some os testes de queda do central (§4 daquele documento) — o
que mais importa é o **teste 4 dele**: com o central desligado, a venda tem que concluir e a
topbar avisar contingência, **sem travar**.

☑ **Troque a senha do admin antes de entregar** (`Ctrl+Shift+A`). O seed `4578` é público
neste repositório.

---

## 8. Encerramento — o que relatar

```bash
echo "Máquina:   $(hostname)"
echo "IP:        $(hostname -I | awk '{print $1}')"
echo "PDV:       http://$(hostname -I | awk '{print $1}')"
echo "Papel:     $(sudo -u www-data php -r 'require "/var/www/pdv/app/bootstrap.php"; echo App\Helpers\Database::modo();')"
echo "Versão:    $(sudo -u www-data php -r 'require "/var/www/pdv/app/bootstrap.php"; echo App\Helpers\Versao::linha();')"
echo "Navegador: $(command -v chromium || command -v surf || echo NENHUM)"
```

A versão também sai pela rede, sem login — é assim que o suporte descobre o que está numa
máquina da loja sem depender de SSH:

```bash
curl -s http://<ip-do-pdv>/api/db_estado.php | python3 -c 'import json,sys; print(json.load(sys.stdin)["versao"])'
# {'app': 'v7', 'schema': '11', 'commit': 'fa27542', 'branch': 'main'}
```

⚠️ **`app` e `schema` são numerações diferentes e não se acompanham.** `app` é o release
(comunicação humana); `schema` é o que decide se um terminal consegue operar contra o banco
do central. Ao diagnosticar incompatibilidade entre central e terminal, **compare o
`schema`**, não o `app`.

Relate também: qualquer aviso do §5 que ficou de pé, se o kiosk terminou no `surf` em vez do
Chromium, e — se este é o central — o **IP** e se ele foi fixado por reserva de DHCP ou por
netplan.

---

## 9. Regras para o agente

**Pare e pergunte** quando:

- faltar qualquer dado do §0 — papel, `PDV_ID`, `PDV_NOME`, `API_URL`, token, IP do central
- o codename do Ubuntu não for `noble` nem `jammy`
- um portão falhar e a causa não estiver clara nas tabelas de diagnóstico
- for preciso escolher **quem é o central** — é decisão de operação, não técnica
- a máquina já tiver um PDV instalado com dados: pode haver **venda não transmitida** em
  `database/pdv.db`. Inventarie antes com `php /var/www/pdv/sync/levantamento.php`

**Não faça:**

| | Por quê |
|---|---|
| Instalar fora de `/var/www/pdv` | O caminho está no vhost, no cron, no sudoers e nos scripts |
| Reescrever `install.sh` à mão passo por passo | Ele resolve ordem de boot, privilégio mínimo e detecção de rede |
| Rodar `deploy/verificar-v7.sh` na loja | Cria dados de teste e **commita** |
| `ufw enable` numa máquina remota sem liberar a 22 antes | Perde o acesso SSH |
| Deixar o token do GitHub em `.git/config` | Token da organização numa máquina de loja (§2.2) |
| Imprimir token ou senha em log ou resumo | Ficam no histórico do terminal e no transcript |
| `apt-get install chromium-browser` | É gatilho de snap: ~200 MB, foi o que matou a v6 |
| Instalar de `feat/v7-banco-central-contingencia` ou de outra branch de trabalho | `main` é a branch oficial desde o merge da v7; branch de trabalho não tem garantia |
| Configurar terminal antes de o central passar no §7 | O sintoma aparece no terminal e a causa está na outra máquina |
| Dar `PDV_ROLE=servidor` a um segundo PDV | Dois bancos divergentes e venda duplicada no ERP |

**Idempotência:** `install.sh`, `verificar-instalacao.sh` e `permitir-terminal.sh` podem
rodar mais de uma vez. `install.sh` preserva `config/.env` e a senha do MariaDB já gerada —
reinstalar **não** quebra terminais já apontados para este central.

---

## 10. Referência rápida

| | |
|---|---|
| Projeto | `/var/www/pdv` |
| Configuração | `/var/www/pdv/config/.env` (640 `root:www-data`) |
| Banco local | `/var/www/pdv/database/pdv.db` |
| Logs | `/var/www/pdv/logs/app.log`, `logs/sync.log` |
| Vhost | `/etc/nginx/sites-enabled/pdv.conf` |
| Kiosk | `/home/pdv/.config/openbox/autostart` + `/usr/local/bin/pdv-navegador` |
| Autologin | `/etc/systemd/system/getty@tty1.service.d/override.conf` |
| Cron | `crontab -u www-data -l` (a cada 2 min) |
| Configurar por menu | `sudo pdv-config` (pede a senha de admin) |
| Atualizar código | `sudo git -C /var/www/pdv pull` — **central primeiro**, depois os terminais |

| Documento | Para quê |
|---|---|
| `INSTALACAO-INICIAL.md` | Os mesmos passos comando por comando, para executar à mão ou consertar |
| `INSTALACAO-REDE.md` | Plano da loja de 1 a 5 PDVs, teste de aceitação completo, operação do dia a dia |
| `ARQUITETURA-PDV.md` | Como o PDV funciona por dentro e as armadilhas conhecidas |
| `INTEGRACAO-ERP.md` | Contrato com a API do ERP |
| `../deploy/IMAGEM-BOOTAVEL.md` | O caminho antigo, por ISO |
