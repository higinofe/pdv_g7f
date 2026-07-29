# Como validar e commitar a rodada 3 do v7

## O comando

```bash
cd /var/www/pdv && bash deploy/verificar-v7.sh
```

Só isso. O script verifica tudo e **commita apenas se nada falhar**.

Para ver o resultado antes de commitar:

```bash
cd /var/www/pdv && bash deploy/verificar-v7.sh --sem-commit
```

---

## O que ele verifica, em 10 blocos

| # | Bloco | Verifica |
|---|---|---|
| 1 | Sintaxe | `php -l` nos 12 arquivos. **Aborta aqui** se falhar, sem tocar em nada |
| 2 | Backup | Copia o banco para `/tmp/pdv.db.antes-v9` e registra as contagens de antes |
| 3 | Migração v9 | `schema_versao=9`, colunas `uuid` / `tentativas_envio` / `ultimo_erro`, índice único |
| 4 | Backfill | uuid em todas as vendas, todos distintos, `enviado_erp` derivado do status, zero órfãos, contagens **inalteradas** |
| 5 | Lógica nova | 11 casos de classificação de falha, 5 de pausa, 4 de uuid, 4 de payload |
| 6 | MariaDB | Migração v9 no central e os **tipos exatos** (`varchar(36)`, `tinyint(1)`) |
| 7 | ★ Replicação | uuid **idêntico** no central, `enviado_erp` preservado, idempotência da drenagem |
| 8 | Levantamento + HTTP | `sync/levantamento.php` roda; `db_estado` 200, `vendas_rejeitadas` 401 sem login e 200 com login |
| 9 | Estado final | Banco volta ao original, modo `standalone`, overrides de teste removidos |
| 10 | Commit | **Só se `falhas: 0`** |

**O bloco 7 é o mais importante.** É o que prova que o uuid não muda quando uma venda feita
em contingência é replicada para o central — o furo que a equipe do ERP identificou, e a razão
de existir esta rodada. As linhas dele aparecem marcadas com `*` na saída.

---

## Três garantias embutidas

**Não commita com falha.** Qualquer asserção falha → para, não toca no git, e imprime o
comando de restauração do banco.

**Limpeza garantida (`trap`).** Os blocos 6 e 7 alteram configuração (`PDV_ROLE`,
`PDV_SERVIDOR_HOST`) e criam vendas de teste marcadas com `pdv_id='ZZTESTE'`. O `trap` restaura
os overrides e apaga as linhas de teste **mesmo com Ctrl+C ou se o script morrer no meio** —
inclusive os órfãos, porque o CLI do `sqlite3` não habilita `foreign_keys` e o CASCADE não
dispara.

**Degrada em vez de dar falso negativo.** Sem MariaDB de pé ou sem `curl`, os blocos 6–8 viram
**aviso**, não falha — o commit não fica preso a dependência de ambiente.

⚠️ **Mas atenção:** se aparecer `MariaDB indisponível — TESTE CENTRAL PULADO`, o bloco 7 não
rodou e a rodada **não está validada**. Suba o MariaDB e rode de novo.

---

## Lendo a saída

```
  ✓ algo = valor          → passou
  ✗ FALHOU algo: ...      → falhou, com esperado vs obtido
  ! aviso                 → pulado por ambiente, não bloqueia
```

No fim:

```
── 10. Resultado ─────────────────────────────
  falhas: 0   avisos: 0
  ✓ tudo passou — commitando
  ✓ commitado:
    abc1234 v7 rodada 3: classificação de falha, uuid persistido ...
```

---

## Se algo falhar

1. **Não commite.** O script já não commita, mas não force.
2. Restaure o banco se necessário:
   ```bash
   cp /tmp/pdv.db.antes-v9 /var/www/pdv/database/pdv.db
   ```
3. Mande a saída inteira para análise. Os blocos que mais importam são **1** (sintaxe), **3**
   (migração) e **7** (replicação).

O script é seguro para rodar mais de uma vez: a migração é idempotente e a limpeza roda
sempre.

---

## O que entra no commit

**Código:** `PausaEnvio.php`, `Database.php`, `Venda.php`, `Caixa.php`, `ErpClient.php`,
`CupomService.php`, `VendaSync.php`, `OutboxSync.php`, `config_salvar.php`,
`vendas_rejeitadas.php`, `levantamento.php`, os dois `schema*.sql`.

**Docs:** `INTEGRACAO-ERP.md`, `ARQUITETURA-PDV.md`, `INSTALACAO-REDE.md`, este arquivo e o
próprio script.

**Removidos:** `CONTRATO-ERP-v7.md`, `RESPOSTA-ERP-v7.md`, `RESPOSTA-ERP-v7-final.md` — os 3
md de rodada de perguntas, substituídos pelos consolidados.

**Preservado fora do commit:** o WIP de frontend (`app.js`, `carrinho.js`, `app.css`,
`index.php`, `modal_ajuda.php`) e `public/api/venda_finalizar.php`. O script imprime a lista
de não-staged antes de commitar, para conferência.

---

## Pendência conhecida, fora desta rodada

Não existe **tela** de vendas rejeitadas nem alerta visual de fila pausada. O backend está
pronto (`GET /api/vendas_rejeitadas.php` devolve rejeitadas + estado da pausa), mas nenhuma
interface consome isso ainda. Como o frontend tem alterações não commitadas, ficou de fora
por decisão explícita.
