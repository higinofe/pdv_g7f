# Deploy — PDV

Ubuntu Server 22.04/24.04 + Nginx + PHP-FPM + SQLite/MariaDB + kiosk gráfico.

## Instalação passo a passo

**`../docs/INSTALACAO-INICIAL.md`** — do Ubuntu Server 24.04 recém-instalado até a máquina
ligar e abrir o PDV em tela cheia. Parte 1: clone, PHP, nginx, bancos. Parte 2: o mapa do
kiosk (autologin, X, openbox, navegador). É o que o `install.sh` faz, escrito comando por
comando — use para executar à mão ou para consertar uma máquina fora do lugar.

## Caminho recomendado: Ubuntu Server + agente

Instale o Ubuntu Server 24.04 com rede funcionando, instale o Claude Code na máquina e
entregue a ele **`../docs/INSTALACAO-CLAUDE.md`** — o runbook cobre clone, instalação,
configuração do papel, kiosk e teste de aceitação, com um portão de verificação por fase.

```bash
sudo bash /var/www/pdv/deploy/install.sh              # o miolo da instalação
sudo bash /var/www/pdv/deploy/verificar-instalacao.sh # portão: 0 falhas antes de entregar
```

Substituiu a ISO porque a instalação sem nenhuma pergunta transformava qualquer imprevisto
de rede ou de pacote numa máquina morta e sem diagnóstico. Montagem de loja com vários
caixas continua em **`../docs/INSTALACAO-REDE.md`**.

## Caminho alternativo: ISO de instalação

Boot no pendrive → **nada a responder** → PDV pronto em ~15 min.
Passo a passo, geração da imagem e diagnóstico: **`IMAGEM-BOOTAVEL.md`**.

```bash
sudo bash deploy/baixar-pacotes.sh    # repositório APT offline (máquina de build)
sudo bash deploy/build-iso.sh v7      # gera deploy/PDV-instalador-v7.iso
```

## O instalador

```bash
sudo bash /var/www/pdv/deploy/install.sh
```

Faz tudo: pacotes, nginx + PHP-FPM, MariaDB com privilégio mínimo, usuário
`pdv` com autologin e kiosk, cron do `sync/sync.php` a cada 2 min, hostname
único (`pdv-<mac>`).

Variáveis aceitas:

| | |
|---|---|
| `PDV_LAN='192.168.5.%'` | sobrescreve a faixa de rede detectada (GRANT/ufw) |
| `PDV_MANTER_PACOTES=1` | não apaga o repositório offline após instalar |
| `PDV_MANTER_HOSTNAME=1` | não renomeia a máquina |
| `PDV_PPA_CHROMIUM=0` | não adiciona o PPA xtradeb (kiosk cai no snap ou no surf) |
| `PDV_PERMITIR_SNAP=0` | nunca instala o Chromium por snap |

> `setup.sh` é o instalador antigo, de antes do banco compartilhado. Mantido
> só para máquinas legadas — em instalação nova use o `install.sh`.

## Scripts

| | |
|---|---|
| `install.sh` | Instalação/atualização completa da máquina |
| `build-iso.sh` | Gera a ISO autoinstall (reaproveita a anterior como base) |
| `baixar-pacotes.sh` | Baixa e indexa os `.deb` embutidos na ISO |
| `autoinstall/user-data` | Receita do subiquity — sem seções interativas |
| `pdv-setup.service` | Roda o `install.sh` no primeiro boot |
| `procurar-central.sh` | Acha o PDV central na rede antes de configurar um terminal |
| `permitir-terminal.sh` | Libera/revoga acesso de um terminal ao banco do central |
| `verificar-instalacao.sh` | Conferência da máquina instalada, na loja. Só lê; sai `1` se houver falha |
| `verificar-v7.sh` | Validação da release, no **desenvolvimento** — cria dados de teste e commita. Não rode na loja |
| `config-cli.php` | Configuração por linha de comando (`sudo pdv-config`) |
| `reset.sh` | Zera banco e logs antes de clonar uma imagem-modelo |

## Personalização por cliente

| Arquivo | O quê alterar |
|---|---|
| `config/.env` | `API_URL` (**tem que terminar em `/api/pdv`**), `API_TOKEN`, `PDV_ID`, `PDV_NOME` |
| `public/bg.jpg` | Imagem de fundo do cliente (≥ 1920×1080) |
| `autoinstall/user-data` | Hash da senha de manutenção (`mkpasswd -m sha-512`) |

O `.env` é a semente. O que a UI salva em Ctrl+, vai para a tabela
`configuracoes` do SQLite local e **vence o `.env`** em runtime — mudar só o
arquivo não muda o comportamento de uma máquina já configurada.

O `.env` nunca vai dentro da ISO: o `build-iso.sh` o exclui para não distribuir
o token do ambiente de build.

Credenciais iniciais do app: `admin` / `4578` e `caixa1` / `1234`.
Senha de administrador do modal de config: `admin` (troque com Ctrl+Shift+A).

## Troubleshooting rápido

| Sintoma | Onde olhar |
|---|---|
| Que versão está nesta máquina? | `curl -s http://<ip>/api/db_estado.php` → campo `versao` (`app`, `schema`, `commit`) |
| Instalação não terminou (console em vez do PDV) | `systemctl status pdv-setup`, `/var/log/pdv-setup.log` |
| Tela em branco no kiosk | `curl -I http://localhost`, `systemctl status nginx php8.1-fpm` |
| Kiosk não abre / X não sobe | `journalctl -u getty@tty1`, `~pdv/.xsession-errors` |
| Resolução errada | bloco `ajustar_resolucao` em `~pdv/.config/openbox/autostart` |
| API do ERP com erro | botão "Testar conexão" no Ctrl+, e `logs/app.log` |
| Vendas pendentes não somem | `logs/sync.log` e `php /var/www/pdv/sync/sync.php` na mão |
| Terminal não conecta no central | `php -r 'require "app/bootstrap.php"; echo App\Helpers\Database::ultimoErroConexao();'` |
