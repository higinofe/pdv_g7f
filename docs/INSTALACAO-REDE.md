# Plano de instalação — 1 a 5 PDVs em rede local

**Público:** quem instala em loja
**Regra de ouro:** **o primeiro PDV instalado é o CENTRAL.** Todos os outros se conectam
nele.

---

## 0. Antes de ir para a loja — checklist

| | Item | Por quê |
|---|---|---|
| ☐ | **Reserva de DHCP** para o central | A ISO v7 instala tudo com IP dinâmico. O central precisa de endereço **estável**: se o IP mudar, **todos** os terminais caem em contingência de uma vez e em silêncio |
| ☐ | Nome de cada PDV cadastrado no ERP | `?pdv=` é resolvido em `pdvs` por nome. Nome não cadastrado → fila pausada |
| ☐ | Nomes com **≤ 30 caracteres** | Limite de `pdvs.nome` no ERP |
| ☐ | Token da API (escopo empresa) | Um só, fica no central |
| ☐ | `PDV_ID` decidido para cada máquina | `pdv_01`, `pdv_02`, … Nunca o default `001` |
| ☐ | Senha do MariaDB definida | Usada pelos terminais para conectar no central |
| ☐ | Confirmar qual máquina fica **ligada por mais tempo** | Candidata natural a central |

### Quem deve ser o central

O central hospeda o banco, transmite ao ERP e roda o cron. Se ele desligar, a loja entra em
contingência — funciona, mas é degradado.

**Ordem de preferência:**

1. Máquina de **retaguarda** que fica sempre ligada (melhor opção — não precisa ser um caixa)
2. O caixa que abre primeiro e fecha por último
3. Qualquer caixa, com a instrução explícita: **o central é o último a desligar**

---

## 1. Instalar o PDV CENTRAL

**Caminho recomendado:** instale o Ubuntu Server 24.04 com a rede funcionando, instale
o Claude Code na máquina e entregue a ele o runbook `INSTALACAO-CLAUDE.md`. Ele faz
clone, instalação, configuração, kiosk e verificação, com um portão por fase. É o
caminho que substituiu a ISO — a instalação sem nenhuma pergunta transformava qualquer
imprevisto de rede ou de pacote numa máquina morta e sem diagnóstico.

Em máquina que já tem Ubuntu e o projeto em `/var/www/pdv`:

```bash
sudo bash deploy/install.sh
sudo bash deploy/verificar-instalacao.sh   # não entregue a máquina com falha aqui
```

<details>
<summary>Caminho antigo, por ISO</summary>

Dê boot no pendrive da ISO v7 e espere (~10–15 min). **Não há pergunta nenhuma**
— nem IP, nem teclado, nem disco. A máquina reinicia duas vezes e termina no PDV
em tela cheia. Detalhes e diagnóstico em `../deploy/IMAGEM-BOOTAVEL.md`.

> ⚠️ O boot da ISO **apaga o disco** da máquina, sem confirmar. O menu do grub
> tem 10 s e uma opção *"Cancelar instalacao"*.

</details>

Nos dois caminhos, o instalador cuida do MariaDB, dos GRANTs para a rede local,
do `bind-address`, do kiosk e do cron de sincronização com o ERP.

### 1.1 Fixar o endereço do central

A instalação usa DHCP. Escolha **um** dos dois:

- **Reserva no roteador** (recomendado): amarre o MAC do central a um IP. Nada
  a mudar na máquina.
- **IP estático na máquina**, se o roteador não permitir reserva:

```bash
IFACE=$(ip -o -4 route show default | awk '{print $5}')   # ex.: enp1s0
sudo tee /etc/netplan/99-pdv-fixo.yaml >/dev/null <<YAML
network:
  version: 2
  ethernets:
    $IFACE:
      dhcp4: false
      addresses: [192.168.0.50/24]
      routes:
        - to: default
          via: 192.168.0.1
      nameservers:
        addresses: [192.168.0.1, 1.1.1.1]
YAML
sudo chmod 600 /etc/netplan/99-pdv-fixo.yaml
sudo netplan apply
```

Ajuste endereço, gateway e DNS para a rede da loja. Confira com
`ip -4 addr show $IFACE` **antes** de configurar os terminais — é esse IP que
vai em `PDV_SERVIDOR_HOST` de todos eles.

> O hostname de cada máquina sai como `pdv-<6 dígitos do MAC>`, único por
> equipamento. Serve para identificar quem é quem no DHCP do roteador.

### 1.1 Configurar (tela de configuração, `Ctrl+,`)

| Campo | Valor |
|---|---|
| `API_URL` | URL do ERP, **terminando em `/api/pdv`** |
| `API_TOKEN` | token da empresa |
| `PDV_ID` | `pdv_01` — **nunca** `001` |
| `PDV_NOME` | nome cadastrado no ERP (≤ 30 chars) |
| `PDV_ROLE` | `servidor` |
| `PDV_SERVIDOR_HOST` | `127.0.0.1` (forçado automaticamente) |
| `PDV_SERVIDOR_SENHA` | a senha definida na instalação |

> O PDV **bloqueia** salvar papel `servidor` ou `cliente` com `PDV_ID` no default. Isso é
> intencional: dois terminais com o mesmo `PDV_ID` fariam um enxergar o caixa aberto do outro.

### 1.2 Validar antes de seguir

```bash
# banco respondendo e schema aplicado
php -r 'require "/var/www/pdv/app/bootstrap.php";
  echo App\Helpers\Database::modo(), " / ", App\Helpers\Database::driver(), "\n";'
# esperado: servidor / mysql

# MariaDB escutando na rede (não só em 127.0.0.1)
ss -tlnp | grep 3306

# IP a anotar para os terminais
hostname -I | awk '{print $1}'
```

Na tela de configuração, use **Testar conexão**: valida URL, token e — se o ERP já tiver
implementado a validação de `?pdv=` no `/carga` — também se o nome do PDV está cadastrado.

☑ **Só avance quando o central estiver transmitindo venda ao ERP com sucesso.** Um terminal
apontando para um central mal configurado gera diagnóstico confuso.

---

## 2. Instalar cada TERMINAL (do 2º ao 5º)

Mesmo procedimento do central. O que diferencia central de terminal é só a
**configuração** (passo 2.2), não a instalação.

```bash
sudo bash deploy/install.sh
sudo bash deploy/verificar-instalacao.sh
```

### 2.1 Verificar que já existe um central na rede

**Antes de configurar**, confirme que você não vai criar um segundo central por engano — dois
centrais significam dois bancos divergentes e vendas duplicadas no ERP:

```bash
bash deploy/procurar-central.sh
```

Varre o `/24` na porta 3306 e diz o que encontrou. Saída esperada num terminal: **encontra o
IP do central**. Se não encontrar nada, é problema de rede/firewall — **resolva antes**, não
instale como servidor.

> O PDV também tem uma proteção em runtime: se este PDV já é terminal de outro central,
> mudá-lo para `servidor` é **bloqueado** com HTTP 409. Só passa reenviando com
> `"confirmar_troca_central": true`, que é o caminho legítimo quando o central morreu de vez.

### 2.2 Configurar

| Campo | Valor |
|---|---|
| `PDV_ID` | `pdv_02`, `pdv_03`, … — **único por máquina** |
| `PDV_NOME` | nome deste terminal, cadastrado no ERP |
| `PDV_ROLE` | `cliente` |
| `PDV_SERVIDOR_HOST` | **IP fixo do central** |
| `PDV_SERVIDOR_SENHA` | mesma senha do MariaDB do central |
| `API_URL` / `API_TOKEN` | preencha igual ao central |

> **Por que o terminal também leva token?** Na operação normal ele não usa: quem transmite é
> o central. O token existe para a **contingência** — se o central cair, o terminal pode
> enviar por conta própria.

### 2.3 Validar

```bash
php -r 'require "/var/www/pdv/app/bootstrap.php";
  echo App\Helpers\Database::modo(), "\n";'
# esperado: cliente_online
```

Se vier `cliente_offline`, veja o motivo — ele é explícito:

```bash
php -r 'require "/var/www/pdv/app/bootstrap.php";
  echo App\Helpers\Database::ultimoErroConexao(), "\n";'
```

Causas mais comuns, em ordem:

| Sintoma | Causa |
|---|---|
| `Connection timed out` | central desligado, IP errado, ou firewall |
| `Connection refused` | MariaDB parado, ou ainda em `bind-address=127.0.0.1` |
| `Access denied` | senha diferente da do central, ou GRANT não cobre a faixa de IP |
| `banco na versão N, precisa da M` | **atualize o central primeiro** |

☑ Teste de aceitação do terminal: abra caixa, faça uma venda e confirme que ela aparece no
banco do **central**.

---

## 3. Ordem de atualização (importante)

**Sempre o central primeiro, depois os terminais.**

O terminal não aplica DDL no banco compartilhado — isso é do central. Se um terminal for
atualizado antes, ele detecta que o central está atrasado, **cai em contingência** e mostra:

> *O PDV central está com o banco na versão 8, e este PDV precisa da 9. Atualize primeiro o
> PDV central — enquanto isso este caixa opera em contingência local e as vendas são enviadas
> assim que ele for atualizado.*

Não há perda de venda, mas a loja opera degradada até o central subir.

---

## 4. Teste de aceitação da loja

Faça na ordem, com o cliente presente:

| # | Teste | Esperado |
|---|---|---|
| 1 | Venda no central | Aparece no ERP atribuída ao central |
| 2 | Venda em cada terminal | Aparece no ERP atribuída **ao terminal**, não ao central |
| 3 | Abrir caixa em dois PDVs ao mesmo tempo | Cada um com sua sessão, sem interferência |
| 4 | **Desligar o central** e vender num terminal | Venda conclui; topbar avisa contingência; **sem travar** |
| 5 | Religar o central | Terminal volta a `cliente_online` em até 30 s |
| 6 | Conferir a venda da queda | Aparece no banco do central, **sem duplicar** no ERP |
| 7 | Fechar caixa em cada PDV | Fechamento chega ao ERP com o PDV correto |

O teste 4 é o que mais importa: **o caixa não pode travar quando o central cai.** Se cada
clique demorar segundos, algo está errado na configuração de timeout.

---

## 5. Operação do dia a dia

| Situação | O que fazer |
|---|---|
| Central precisa desligar | Desligue **por último**. Terminais continuam vendendo em contingência |
| Terminal em contingência | Nada. Ele drena sozinho quando o central voltar |
| Fila de envio pausada | Ler o motivo na tela; costuma ser `PDV_NOME` ou token. Corrigir a config **retoma a fila na hora** |
| Venda rejeitada pelo ERP | Corrigir a causa (geralmente cadastro no ERP) e reenviar pela tela de rejeitadas |
| Trocar o IP do central | Atualizar em **todos** os terminais. Eles reconectam na hora, sem esperar |
| Levantar vendas retidas | `php /var/www/pdv/sync/levantamento.php` em cada PDV |
| Terminal novo não conecta (`Access denied`) | O IP está fora do `/24` detectado: `sudo bash deploy/permitir-terminal.sh <ip>` no central |
| **Central morreu e precisa promover um terminal** | Configure `PDV_ROLE=servidor` no terminal escolhido. Vai vir 409 pedindo `confirmar_troca_central` — é proteção contra fazer isso por engano. Depois **reaponte os outros terminais** para o novo IP |

---

## 6. Segurança

### O que o instalador já aplica

| | Como está |
|---|---|
| **Privilégios** | Terminal recebe só `SELECT, INSERT, UPDATE, DELETE`. **DDL é exclusivo do central**, via `localhost`/`127.0.0.1` |
| **Escopo de rede** | GRANT apenas para o **`/24` real** desta máquina, detectado na instalação — não mais para as três faixas privadas inteiras |
| **Reinstalação** | Remove os GRANT amplos da versão anterior. Sem isso, atualizar não reduziria privilégio nenhum |
| **Firewall** | Se o `ufw` existir, cria regra liberando a 3306 **só para o `/24`** e negando o resto |
| **Escalada** | Terminal não consegue `GRANT`, `CREATE`, `ALTER` nem `DROP` — verificado em teste |

Sobrescrever a faixa detectada, se a loja usar mais de uma:

```bash
PDV_LAN='192.168.5.%' sudo bash deploy/install.sh
```

Liberar um terminal específico depois da instalação:

```bash
sudo bash deploy/permitir-terminal.sh 192.168.0.42     # um IP
sudo bash deploy/permitir-terminal.sh '192.168.5.%'    # uma faixa
sudo bash deploy/permitir-terminal.sh --listar
sudo bash deploy/permitir-terminal.sh --revogar 192.168.0.42
```

### ⚠️ O que ainda falta

| | Pendência | Impacto |
|---|---|---|
| **`ufw` inativo** | O instalador **cria** a regra mas **não ativa** o firewall — ligar ufw numa instalação remota é boa forma de perder acesso | Enquanto inativo, a 3306 segue exposta a toda a rede. Ative com `sudo ufw enable` |
| **Sem TLS** | Tráfego MariaDB em claro na LAN, e ele inclui hash de senha de operador | Requer gerar certificado, `REQUIRE SSL` no usuário e opções SSL no PDO |
| **Senha compartilhada** | Um usuário `pdv` para todos os terminais, mesma senha | Um usuário por PDV daria rastreabilidade e revogação individual. Hoje revogar um terminal implica trocar a senha de todos |

**Risco residual:** um dispositivo **dentro do `/24` da loja** que tenha a senha alcança o
banco com permissão de leitura e escrita de dados. Se houver wifi de visitantes na **mesma**
rede plana, segmente a rede — é a mitigação que vale mais que qualquer ajuste de GRANT.

---

## 7. Referência rápida

| | |
|---|---|
| Papéis | `standalone` (isolado) · `servidor` (central) · `cliente` (terminal) |
| Versão de uma máquina | `curl -s http://<ip>/api/db_estado.php` → `versao`. Compare o **`schema`**, não o `app`, ao diagnosticar central × terminal |
| Porta do banco | 3306 |
| Cron | a cada 2 min; **só o central** transmite (terminal sai sem fazer nada) |
| Timeout de conexão ao central | 2 s (curto de propósito) |
| Pausa da contingência | 30 s por alvo |
| Teto de reenvio ao ERP | 20 tentativas |
| Privilégio do terminal no banco | `SELECT, INSERT, UPDATE, DELETE` (sem DDL) |
| Instalar uma máquina, comando por comando | `INSTALACAO-INICIAL.md` |
| Runbook de instalação conduzido por agente | `INSTALACAO-CLAUDE.md` |
| Detalhes do contrato com o ERP | `INTEGRACAO-ERP.md` |
| Arquitetura interna | `ARQUITETURA-PDV.md` |

### Scripts

| | |
|---|---|
| `deploy/install.sh` | Instalação. Aceita `PDV_LAN='x.y.z.%'` para sobrescrever a faixa detectada |
| `deploy/verificar-instalacao.sh` | Conferência da máquina instalada. Rode antes de entregar |
| `deploy/procurar-central.sh` | Varre a rede procurando um central já instalado |
| `deploy/permitir-terminal.sh` | Libera/revoga/lista acesso de terminais no central |
| `deploy/verificar-v7.sh` | Validação da release no desenvolvimento (ver `VERIFICAR-v7.md`) — **não** rode na loja |
| `sync/levantamento.php` | Inventário de vendas retidas |
| `deploy/build-iso.sh` | **Gera a ISO** de instalação (roda na máquina de build) |
| `deploy/baixar-pacotes.sh` | Monta o repositório APT offline que vai dentro da ISO |

### Onde baixar a ISO

Servida pelo próprio nginx do PDV de build, em `/deploy/`:

```
http://192.168.0.57/deploy/PDV-instalador-v7.iso
http://192.168.0.57/deploy/PDV-instalador-v7.iso.sha256
```

Confira o checksum antes de gravar: `sha256sum -c PDV-instalador-v7.iso.sha256`.
