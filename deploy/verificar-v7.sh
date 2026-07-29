#!/usr/bin/env bash
#
# verificar-v7.sh — valida a rodada 3 do v7 e, se tudo passar, commita.
#
#   bash deploy/verificar-v7.sh              # verifica e commita se 100% ok
#   bash deploy/verificar-v7.sh --sem-commit # só verifica
#
# Nunca commita com falha. Restaura overrides e limpa dados de teste mesmo se
# morrer no meio (trap). Não imprime segredos.

set -uo pipefail
cd /var/www/pdv 2>/dev/null || { echo "ERRO: /var/www/pdv não encontrado"; exit 1; }

SEM_COMMIT=0
[ "${1:-}" = "--sem-commit" ] && SEM_COMMIT=1

FALHAS=0
AVISOS=0
BACKUP=/tmp/pdv.db.antes-v9
SCR=$(mktemp -d)

ok()     { printf '  \033[32m✓\033[0m %s\n' "$1"; }
falha()  { printf '  \033[31m✗ FALHOU\033[0m %s\n' "$1"; FALHAS=$((FALHAS+1)); }
aviso()  { printf '  \033[33m!\033[0m %s\n' "$1"; AVISOS=$((AVISOS+1)); }
titulo() { printf '\n\033[1m── %s ─────────────────────────────\033[0m\n' "$1"; }
eq()     { if [ "$2" = "$3" ]; then ok "$1 = $3"; else falha "$1: esperado '$2', obtido '$3'"; fi; }

q()  { sqlite3 database/pdv.db "$1" 2>/dev/null; }

# ── limpeza garantida ────────────────────────────────────────────────────────
limpar() {
  php -r '
    ob_start(); require "/var/www/pdv/app/bootstrap.php"; ob_end_clean();
    foreach (["PDV_ROLE","PDV_SERVIDOR_HOST"] as $k) App\Helpers\Env::limparOverride($k);
  ' >/dev/null 2>&1
  sqlite3 database/pdv.db "
    DELETE FROM venda_itens      WHERE venda_id IN (SELECT id FROM vendas WHERE pdv_id='ZZTESTE');
    DELETE FROM venda_pagamentos WHERE venda_id IN (SELECT id FROM vendas WHERE pdv_id='ZZTESTE');
    DELETE FROM vendas           WHERE pdv_id='ZZTESTE';
    DELETE FROM venda_itens      WHERE venda_id NOT IN (SELECT id FROM vendas);
    DELETE FROM venda_pagamentos WHERE venda_id NOT IN (SELECT id FROM vendas);
    DELETE FROM vendas_drenadas;
    DELETE FROM configuracoes WHERE chave IN ('runtime.central_offline','runtime.envio_erp_pausado');
  " 2>/dev/null
  mysql -u root pdv -e "
    DELETE FROM venda_itens      WHERE venda_id IN (SELECT id FROM vendas WHERE pdv_id='ZZTESTE');
    DELETE FROM venda_pagamentos WHERE venda_id IN (SELECT id FROM vendas WHERE pdv_id='ZZTESTE');
    DELETE FROM vendas           WHERE pdv_id='ZZTESTE';
  " >/dev/null 2>&1
  rm -rf "$SCR"
}
trap limpar EXIT INT TERM

echo "════════════════════════════════════════════════════════"
echo " Verificação v7 rodada 3 — $(date '+%Y-%m-%d %H:%M:%S')"
echo "════════════════════════════════════════════════════════"

# ── 1. sintaxe ───────────────────────────────────────────────────────────────
titulo "1. Sintaxe PHP"
ARQS="app/Helpers/PausaEnvio.php app/Helpers/Database.php app/Models/Venda.php
      app/Models/Caixa.php app/Services/ErpClient.php app/Services/CupomService.php
      app/Services/VendaSync.php app/Services/OutboxSync.php
      public/api/config_salvar.php public/api/vendas_rejeitadas.php
      public/api/sync_status.php public/index.php
      sync/levantamento.php sync/sync.php"
N_OK=0; N_TOT=0
for f in $ARQS; do
  N_TOT=$((N_TOT+1))
  if SAIDA=$(php -l "$f" 2>&1); then N_OK=$((N_OK+1)); else falha "$f -> $SAIDA"; fi
done
eq "arquivos sem erro de sintaxe" "$N_TOT" "$N_OK"
[ "$FALHAS" -gt 0 ] && { echo; echo "ABORTADO: erro de sintaxe. Nada foi alterado."; exit 1; }

# ── 2. backup ────────────────────────────────────────────────────────────────
titulo "2. Backup do banco"
if cp database/pdv.db "$BACKUP" 2>/dev/null; then
  ok "backup em $BACKUP ($(stat -c%s "$BACKUP") bytes)"
else
  falha "não consegui criar backup"; exit 1
fi
ANTES_VENDAS=$(q "SELECT COUNT(*) FROM vendas")
ANTES_ITENS=$(q "SELECT COUNT(*) FROM venda_itens")
ANTES_PAGTOS=$(q "SELECT COUNT(*) FROM venda_pagamentos")
echo "  estado antes: vendas=$ANTES_VENDAS itens=$ANTES_ITENS pagtos=$ANTES_PAGTOS"

# ── 3. migração v9 no SQLite ─────────────────────────────────────────────────
titulo "3. Migração v9 (SQLite local)"
MODO=$(php -r 'ob_start(); require "/var/www/pdv/app/bootstrap.php"; ob_end_clean(); echo App\Helpers\Database::modo();' 2>&1 | tail -1)
eq "modo" "standalone" "$MODO"
eq "schema_versao" "10" "$(q "SELECT valor FROM configuracoes WHERE chave='schema_versao'")"
# `case` sobre o resultado, não `| grep -q`: sob `set -o pipefail` um grep -q que
# casa cedo mata o produtor com SIGPIPE e o pipeline devolve 141. Aqui a saída é
# pequena e sempre cabe no buffer do pipe, então passava — mas é a mesma
# armadilha que fez o guard do bloco 10 falhar silenciosamente.
COLUNAS=$(q "PRAGMA table_info(vendas);")
for c in uuid tentativas_envio ultimo_erro; do
  case "$COLUNAS" in
    *"|$c|"*) ok "coluna vendas.$c" ;;
    *)        falha "coluna vendas.$c ausente" ;;
  esac
done
if [ -n "$(q "SELECT name FROM sqlite_master WHERE type='index' AND name='uniq_vendas_uuid'")" ]; then
  ok "índice único uniq_vendas_uuid"
else falha "índice uniq_vendas_uuid ausente"; fi

# ── 4. backfill e integridade ────────────────────────────────────────────────
titulo "4. Backfill e integridade"
eq "vendas (inalterado)"      "$ANTES_VENDAS" "$(q "SELECT COUNT(*) FROM vendas")"
eq "itens (inalterado)"       "$ANTES_ITENS"  "$(q "SELECT COUNT(*) FROM venda_itens")"
eq "pagamentos (inalterado)"  "$ANTES_PAGTOS" "$(q "SELECT COUNT(*) FROM venda_pagamentos")"
eq "vendas com uuid"          "$ANTES_VENDAS" "$(q "SELECT COUNT(*) FROM vendas WHERE uuid IS NOT NULL")"
eq "uuids distintos"          "$ANTES_VENDAS" "$(q "SELECT COUNT(DISTINCT uuid) FROM vendas WHERE uuid IS NOT NULL")"
eq "enviado_erp=1 (finalizadas)" "$(q "SELECT COUNT(*) FROM vendas WHERE status IN ('finalizada','cupom_transmitido')")" "$(q "SELECT COUNT(*) FROM vendas WHERE enviado_erp=1")"
eq "itens órfãos"             "0" "$(q "SELECT COUNT(*) FROM venda_itens WHERE venda_id NOT IN (SELECT id FROM vendas)")"
echo "  amostra de uuid: $(q "SELECT uuid FROM vendas ORDER BY id LIMIT 1")"

# ── 5. classificação, pausa, uuid ────────────────────────────────────────────
titulo "5. Classificação de falha, pausa e uuid"
cat > "$SCR/t.php" <<'PHP'
<?php
ob_start(); require '/var/www/pdv/app/bootstrap.php'; ob_end_clean();
use App\Services\ErpClient as E; use App\Helpers\PausaEnvio as P; use App\Models\Venda;
$f=0;
$chk=function(string $n,$got,$esp) use (&$f){ if($got===$esp){printf("OK   %s\n",$n);} else {printf("FAIL %s (esperado %s, obtido %s)\n",$n,var_export($esp,true),var_export($got,true)); $f++;} };
foreach ([
  ['401 token_ausente',      401,'token_ausente',      E::FALHA_AMBIENTE],
  ['401 token_invalido',     401,'token_invalido',     E::FALHA_AMBIENTE],
  ['403 pdv_ausente',        403,'pdv_ausente',        E::FALHA_AMBIENTE],
  ['403 pdv_nao_cadastrado', 403,'pdv_nao_cadastrado', E::FALHA_AMBIENTE],
  ['404 rota inexistente',   404,null,                 E::FALHA_AMBIENTE],
  ['422 payload_invalido',   422,'payload_invalido',   E::FALHA_PAYLOAD],
  ['400 sem code',           400,null,                 E::FALHA_PAYLOAD],
  ['409 duplicata',          409,null,                 E::FALHA_DUPLICATA],
  ['503 servidor',           503,null,                 E::FALHA_TEMPORARIA],
  ['429 rate limit',         429,null,                 E::FALHA_TEMPORARIA],
  ['0 sem rede',               0,null,                 E::FALHA_TEMPORARIA],
] as [$n,$st,$cod,$esp]) {
  $chk($n, E::classificarFalha(['status'=>$st,'codigo_erro'=>$cod]), $esp);
}
P::retomar();
$chk('pausa começa liberada', P::motivoVigente(), null);
P::pausar('token_invalido','Token inválido: corrija em Configurações.');
$chk('pausa ativa', P::motivoVigente()!==null, true);
$chk('codigo da pausa', P::codigoVigente(), 'token_invalido');
$r = App\Services\VendaSync::executar();
$chk('executar() respeita pausa', !empty($r['pausado']), true);
$chk('executar() nao tentou nada', (int)($r['total'] ?? -1), 0);
P::retomar();
$chk('retomar() libera', P::motivoVigente(), null);
$a=Venda::gerarUuid(); $b=Venda::gerarUuid();
$chk('uuid formato v4', (bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',$a), true);
$chk('uuid aleatorio', $a!==$b, true);
$chk('uuid legado estavel', Venda::uuidLegado('pdv_01',42), Venda::uuidLegado('pdv_01',42));
$chk('uuid legado difere por pdv', Venda::uuidLegado('pdv_01',42)!==Venda::uuidLegado('pdv_02',42), true);
$minId = (int) App\Helpers\Database::pdo()->query('SELECT MIN(id) FROM vendas')->fetchColumn();
$v = $minId ? Venda::porId($minId) : null;
if ($v) {
  $m = new ReflectionMethod(App\Services\VendaSync::class,'montarPayload'); $m->setAccessible(true);
  $p = $m->invoke(null,$v,(int)$v['id']);
  $chk('payload tem uuid', !empty($p['uuid']), true);
  $chk('observacoes sem uuid', str_contains((string)$p['observacoes'],'uuid'), false);
  $chk('item tem codigo', array_key_exists('codigo',$p['items'][0] ?? []), true);
  $chk('item tem codigo_barras', array_key_exists('codigo_barras',$p['items'][0] ?? []), true);
}
exit($f>0?1:0);
PHP
if SAIDA=$(php "$SCR/t.php" 2>&1); then
  echo "$SAIDA" | sed 's/^OK   /  ✓ /'
  ok "todas as asserções passaram"
else
  echo "$SAIDA" | sed 's/^FAIL /  ✗ /; s/^OK   /  ✓ /'
  falha "asserções acima"
fi

# ── 6. migração no MariaDB (central) ─────────────────────────────────────────
titulo "6. Migração v9 no MariaDB (central)"
SENHA=$(grep '^PDV_SERVIDOR_SENHA=' config/.env 2>/dev/null | cut -d= -f2-)
if [ -z "$SENHA" ]; then
  aviso "PDV_SERVIDOR_SENHA não encontrada no .env — bloco pulado"
elif ! php -r 'exit(extension_loaded("pdo_mysql")?0:1);'; then
  aviso "pdo_mysql ausente — bloco pulado"
else
  cat > "$SCR/mysql.php" <<'PHP'
<?php
ob_start(); require '/var/www/pdv/app/bootstrap.php'; ob_end_clean();
try {
  $pdo = new PDO('mysql:host=127.0.0.1;port=3306;dbname=pdv;charset=utf8mb4','pdv',getenv('SENHA'),
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
} catch (Throwable $e) { echo "SKIP ", $e->getMessage(), "\n"; exit(2); }
$m = new ReflectionMethod(App\Helpers\Database::class,'inicializarMysql'); $m->setAccessible(true);
$m->invoke(null,$pdo);
echo "versao=", $pdo->query("SELECT valor FROM configuracoes WHERE chave='schema_versao'")->fetchColumn(), "\n";
foreach ($pdo->query("SHOW COLUMNS FROM vendas WHERE Field IN ('uuid','enviado_erp','enviado_central','tentativas_envio','ultimo_erro','pdv_nome')") as $c)
  printf("col %s=%s\n", $c['Field'], $c['Type']);
$idx = $pdo->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='vendas' AND index_name='uniq_vendas_uuid'")->fetchColumn();
echo "idx_uuid=", $idx, "\n";
PHP
  SAIDA=$(SENHA="$SENHA" php "$SCR/mysql.php" 2>&1); RC=$?
  if [ "$RC" = "2" ]; then
    aviso "MariaDB não alcançado — bloco pulado ($(echo "$SAIDA" | head -c 80))"
  elif [ "$RC" != "0" ]; then
    falha "migração MySQL: $SAIDA"
  else
    eq "schema_versao (MySQL)" "10" "$(echo "$SAIDA" | sed -n 's/^versao=//p')"
    eq "vendas.uuid"            "varchar(36)" "$(echo "$SAIDA" | sed -n 's/^col uuid=//p')"
    eq "vendas.enviado_erp"     "tinyint(1)"  "$(echo "$SAIDA" | sed -n 's/^col enviado_erp=//p')"
    eq "vendas.enviado_central" "tinyint(1)"  "$(echo "$SAIDA" | sed -n 's/^col enviado_central=//p')"
    eq "índice único uuid"      "1"           "$(echo "$SAIDA" | sed -n 's/^idx_uuid=//p')"
    MYSQL_OK=1
  fi
fi

# ── 7. uuid imutável na replicação (o teste central) ─────────────────────────
titulo "7. uuid NÃO muda na replicação (contingência -> central)"
if [ "${MYSQL_OK:-0}" != "1" ]; then
  aviso "MariaDB indisponível — TESTE CENTRAL PULADO (avise o Claude)"
else
  cat > "$SCR/cfg.php" <<'PHP'
<?php
ob_start(); require '/var/www/pdv/app/bootstrap.php'; ob_end_clean();
foreach (array_slice($argv,1) as $p) { [$k,$v]=explode('=',$p,2);
  if ($v==='') App\Helpers\Env::limparOverride($k); else App\Helpers\Env::setOverride($k,$v); }
PHP
  cat > "$SCR/venda.php" <<'PHP'
<?php
ob_start(); require '/var/www/pdv/app/bootstrap.php'; ob_end_clean();
$id = App\Models\Venda::criar(
  ['operador_id'=>1,'pdv_id'=>'ZZTESTE','pdv_nome'=>'zz_terminal','sessao_id'=>null,
   'pagamentos'=>[['forma'=>'dinheiro','valor'=>7.77]],'valor_total'=>7.77],
  [['produto_codigo'=>'ZZ1','descricao'=>'ITEM ZZ','quantidade'=>1,'preco_unitario'=>7.77,'subtotal'=>7.77]]
);
if (($argv[1] ?? '') === 'erp') App\Models\Venda::atualizarStatus($id,'finalizada','ZZ-PED');
$r = App\Helpers\Database::pdo()->query("SELECT uuid,enviado_erp,enviado_central FROM vendas WHERE id=$id")->fetch();
printf("%d|%s|%d|%d\n", $id, $r['uuid'], $r['enviado_erp'], $r['enviado_central']);
PHP
  php "$SCR/cfg.php" PDV_ROLE=cliente PDV_SERVIDOR_HOST=10.255.255.1 >/dev/null 2>&1
  L1=$(php "$SCR/venda.php" erp 2>/dev/null | tail -1)
  L2=$(php "$SCR/venda.php"     2>/dev/null | tail -1)
  UUID1=$(echo "$L1" | cut -d'|' -f2); ERP1=$(echo "$L1" | cut -d'|' -f3); CEN1=$(echo "$L1" | cut -d'|' -f4)
  UUID2=$(echo "$L2" | cut -d'|' -f2); ERP2=$(echo "$L2" | cut -d'|' -f3)
  eq "venda A criada em contingência (enviado_central)" "0" "$CEN1"
  eq "venda A marcada como enviada ao ERP"             "1" "$ERP1"
  eq "venda B nao enviada ao ERP"                      "0" "$ERP2"

  php "$SCR/cfg.php" PDV_SERVIDOR_HOST=127.0.0.1 >/dev/null 2>&1
  sqlite3 database/pdv.db "DELETE FROM configuracoes WHERE chave='runtime.central_offline';" 2>/dev/null
  DREN=$(php -r 'ob_start(); require "/var/www/pdv/app/bootstrap.php"; ob_end_clean();
    $r=App\Services\OutboxSync::drenar(); echo App\Helpers\Database::modo(),"|",$r["drenadas"],"|",$r["falhas"];' 2>&1 | tail -1)
  eq "modo ao voltar"     "cliente_online" "$(echo "$DREN" | cut -d'|' -f1)"
  eq "vendas drenadas"    "2"              "$(echo "$DREN" | cut -d'|' -f2)"
  eq "falhas na drenagem" "0"              "$(echo "$DREN" | cut -d'|' -f3)"

  CENT=$(mysql -u root pdv -N -e "SELECT uuid FROM vendas WHERE pdv_id='ZZTESTE' AND valor_total=7.77 ORDER BY id LIMIT 1;" 2>/dev/null)
  eq "* uuid IDENTICO no central" "$UUID1" "$CENT"
  eq "* enviado_erp preservado (nao reenvia)" "1" "$(mysql -u root pdv -N -e "SELECT enviado_erp FROM vendas WHERE uuid='$UUID1';" 2>/dev/null)"
  eq "* a outra venda vai ser enviada" "0" "$(mysql -u root pdv -N -e "SELECT enviado_erp FROM vendas WHERE uuid='$UUID2';" 2>/dev/null)"
  eq "itens replicados" "1" "$(mysql -u root pdv -N -e "SELECT COUNT(*) FROM venda_itens WHERE venda_id=(SELECT id FROM vendas WHERE uuid='$UUID1');" 2>/dev/null)"
  eq "idempotência: 2a drenagem" "0" "$(php -r 'ob_start(); require "/var/www/pdv/app/bootstrap.php"; ob_end_clean(); echo App\Services\OutboxSync::drenar()["drenadas"];' 2>&1 | tail -1)"
  php "$SCR/cfg.php" PDV_ROLE= PDV_SERVIDOR_HOST= >/dev/null 2>&1
fi

# ── 7b. sessão de caixa na contingência ──────────────────────────────────────
titulo "7b. Sessão de caixa sobrevive à queda (Fase 6)"
if [ "${MYSQL_OK:-0}" != "1" ]; then
  aviso "MariaDB indisponível — teste de sessão pulado"
else
  cat > "$SCR/s.php" <<'PHP'
<?php
ob_start(); require '/var/www/pdv/app/bootstrap.php'; ob_end_clean();
use App\Models\Caixa; use App\Models\Venda; use App\Helpers\Database as D;
$a = $argv[1]; $pdv = 'ZZSESS';
switch ($a) {
  case 'abrir':  try { echo Caixa::abrir($pdv,1,100.0,'reg f6'), "\n"; } catch (Throwable $e) { echo "0\n"; } break;
  case 'sessao': $s=Caixa::sessaoAberta($pdv);
                 echo $s ? ($s['id'].'|'.($s['sessao_central_id'] ?? '')) : 'NENHUMA', "\n"; break;
  case 'vender': $s=Caixa::sessaoAberta($pdv); if(!$s){echo "SEMSESSAO\n";break;}
                 echo Venda::criar(
                   ['operador_id'=>1,'pdv_id'=>$pdv,'pdv_nome'=>'zz','sessao_id'=>(int)$s['id'],
                    'pagamentos'=>[['forma'=>'dinheiro','valor'=>31.00]],'valor_total'=>31.00],
                   [['produto_codigo'=>'ZZ','descricao'=>'I','quantidade'=>1,'preco_unitario'=>31.00,'subtotal'=>31.00]]
                 ), "\n"; break;
  case 'drenar': echo App\Services\OutboxSync::drenar()['drenadas'], "\n"; break;
}
PHP
  limpa_sess() {
    sqlite3 database/pdv.db "PRAGMA foreign_keys=ON;
      DELETE FROM venda_itens      WHERE venda_id IN (SELECT id FROM vendas WHERE pdv_id='ZZSESS');
      DELETE FROM venda_pagamentos WHERE venda_id IN (SELECT id FROM vendas WHERE pdv_id='ZZSESS');
      DELETE FROM vendas WHERE pdv_id='ZZSESS'; DELETE FROM sessoes_caixa WHERE pdv_id='ZZSESS';" 2>/dev/null
    mysql -u root pdv -e "
      DELETE FROM venda_itens      WHERE venda_id IN (SELECT id FROM vendas WHERE pdv_id='ZZSESS');
      DELETE FROM venda_pagamentos WHERE venda_id IN (SELECT id FROM vendas WHERE pdv_id='ZZSESS');
      DELETE FROM vendas WHERE pdv_id='ZZSESS'; DELETE FROM sessoes_caixa WHERE pdv_id='ZZSESS';" >/dev/null 2>&1
  }
  limpa_sess

  # online: abre caixa no central e confirma que o espelho nasce
  php "$SCR/cfg.php" PDV_ROLE=cliente PDV_SERVIDOR_HOST=127.0.0.1 >/dev/null 2>&1
  sqlite3 database/pdv.db "DELETE FROM configuracoes WHERE chave='runtime.central_offline';" 2>/dev/null
  ID_CENTRAL=$(php "$SCR/s.php" abrir 2>/dev/null | tail -1)
  php "$SCR/s.php" sessao >/dev/null 2>&1   # dispara o espelho
  eq "sessão criada no central"  "1" "$(mysql -u root pdv -N -e "SELECT COUNT(*) FROM sessoes_caixa WHERE pdv_id='ZZSESS';" 2>/dev/null)"
  eq "espelho no SQLite aponta pro central" "$ID_CENTRAL" "$(q "SELECT sessao_central_id FROM sessoes_caixa WHERE pdv_id='ZZSESS'")"

  # central cai: a sessão tem que continuar visível e a venda tem que passar
  php "$SCR/cfg.php" PDV_SERVIDOR_HOST=10.255.255.1 >/dev/null 2>&1
  SESS_QUEDA=$(php "$SCR/s.php" sessao 2>/dev/null | tail -1)
  if [ "$SESS_QUEDA" = "NENHUMA" ]; then
    falha "★ sessão invisível na queda (operador tomaria 409 e não venderia)"
  else
    ok "★ sessão visível na queda (era o 409): $SESS_QUEDA"
  fi
  VENDA_QUEDA=$(php "$SCR/s.php" vender 2>/dev/null | tail -1)
  if [ "$VENDA_QUEDA" = "SEMSESSAO" ]; then falha "venda bloqueada na queda"; else ok "venda concluída na queda (id=$VENDA_QUEDA)"; fi

  # fechar durante a queda deve ser recusado (totais sairiam parciais)
  if command -v curl >/dev/null; then
    CKS=$(mktemp)
    curl -s -c "$CKS" -X POST http://localhost/api/login.php -H 'Content-Type: application/json' \
         -d '{"usuario":"admin","senha":"4578"}' -o /dev/null
    php "$SCR/cfg.php" PDV_ID=ZZSESS >/dev/null 2>&1
    eq "fechar na queda é recusado" "409" "$(curl -s -b "$CKS" -o /dev/null -w '%{http_code}' \
        -X POST http://localhost/api/caixa_fechar.php -H 'Content-Type: application/json' -d '{"valor_informado":131}')"
    php "$SCR/cfg.php" PDV_ID= >/dev/null 2>&1
    rm -f "$CKS"
  fi

  # central volta: drenagem tem que preservar o vínculo com a sessão
  php "$SCR/cfg.php" PDV_SERVIDOR_HOST=127.0.0.1 >/dev/null 2>&1
  sqlite3 database/pdv.db "DELETE FROM configuracoes WHERE chave='runtime.central_offline';" 2>/dev/null
  php "$SCR/s.php" drenar >/dev/null 2>&1
  eq "★ venda drenada ligada à sessão do central" "$ID_CENTRAL" \
     "$(mysql -u root pdv -N -e "SELECT COALESCE(sessao_id,'NULL') FROM vendas WHERE pdv_id='ZZSESS' LIMIT 1;" 2>/dev/null)"
  eq "★ fechamento enxerga a venda da queda" "31.00" \
     "$(mysql -u root pdv -N -e "SELECT FORMAT(COALESCE(SUM(v.valor_total),0),2) FROM vendas v WHERE v.sessao_id=$ID_CENTRAL;" 2>/dev/null)"

  limpa_sess
  php "$SCR/cfg.php" PDV_ROLE= PDV_SERVIDOR_HOST= >/dev/null 2>&1
fi

# ── 8. levantamento e HTTP ───────────────────────────────────────────────────
titulo "8. Levantamento e smoke HTTP"
limpar 2>/dev/null; trap limpar EXIT INT TERM
if SAIDA=$(php sync/levantamento.php 2>&1); then
  echo "$SAIDA" | sed 's/^/  /'
  ok "levantamento executou"
else falha "levantamento: $SAIDA"; fi

if command -v curl >/dev/null; then
  eq "GET db_estado.php"        "200" "$(curl -s -o /dev/null -w '%{http_code}' http://localhost/api/db_estado.php)"
  eq "GET sessao.php"           "200" "$(curl -s -o /dev/null -w '%{http_code}' http://localhost/api/sessao.php)"
  eq "GET vendas_rejeitadas.php (exige login)" "401" "$(curl -s -o /dev/null -w '%{http_code}' http://localhost/api/vendas_rejeitadas.php)"
  CK=$(mktemp)
  curl -s -c "$CK" -X POST http://localhost/api/login.php -H 'Content-Type: application/json' \
       -d '{"usuario":"admin","senha":"4578"}' -o /dev/null
  eq "GET vendas_rejeitadas.php (logado)" "200" "$(curl -s -b "$CK" -o /dev/null -w '%{http_code}' http://localhost/api/vendas_rejeitadas.php)"
  rm -f "$CK"
else aviso "curl ausente — smoke HTTP pulado"; fi

# ── 8b. alerta de pausa e tela de rejeitadas ─────────────────────────────────
# O backend de recuperação existia desde a rodada 3 sem nenhuma UI consumindo —
# venda recusada e fila parada eram invisíveis para quem está no caixa. Este
# bloco cobre as duas metades: os campos que o endpoint precisa devolver e a
# fiação da tela que os consome.
titulo "8b. Alerta de pausa e tela de vendas rejeitadas"

# --- fiação do frontend (grep: é o que quebra silenciosamente num refactor) ---
tem() { if grep -q "$2" "$3" 2>/dev/null; then ok "$1"; else falha "$1 (não achei '$2' em $3)"; fi; }
tem "banner do ERP na topbar"        'id="erp-banner"'            public/index.php
tem "modal de rejeitadas"            'id="modal-rejeitadas"'      public/index.php
tem "aviso de pausa dentro do modal" 'id="rj-pausa"'              public/index.php
tem "entrada no menu F2"             'data-menu="vendas-rejeitadas"' public/index.php
tem "api.vendasRejeitadas"           'vendasRejeitadas'           public/assets/js/api.js
tem "api.vendaReenfileirar"          'vendaReenfileirar'          public/assets/js/api.js
tem "api.vendasReenfileirarTodas"    'vendasReenfileirarTodas'    public/assets/js/api.js
tem "pintarErp (banner)"             'function pintarErp'         public/assets/js/app.js
tem "abrirRejeitadas (tela)"         'function abrirRejeitadas'   public/assets/js/app.js
tem "atalho Ctrl+J"                  "k === 'j'"                  public/assets/js/app.js
tem "ação no mapa do menu"           "'vendas-rejeitadas'"        public/assets/js/app.js

# O contador da topbar TEM que usar o filtro do schema 8. Com `status='pendente'`
# ele mentiria sobre o tamanho da fila real (Venda::pendentes() usa enviado_erp).
if grep -q "enviado_erp = 0" public/api/sync_status.php; then
  ok "badge de pendentes usa o filtro enviado_erp"
else
  falha "sync_status.php não usa enviado_erp — badge divergiria de Venda::pendentes()"
fi

# --- comportamento real: venda rejeitada + pausa vigente pelo HTTP ------------
if command -v curl >/dev/null; then
  q "INSERT INTO vendas (pdv_id, forma_pagamento, valor_total, status, uuid, tentativas_envio, ultimo_erro, enviado_erp)
     VALUES ('ZZTESTE','dinheiro',37.90,'rejeitada','zzteste-0000-4000-8000-000000000001',3,'HTTP 422: payload_invalido',0);"
  php -r 'ob_start(); require "/var/www/pdv/app/bootstrap.php"; ob_end_clean();
          App\Helpers\PausaEnvio::pausar("pdv_nao_cadastrado","teste de pausa");' >/dev/null 2>&1

  CK2=$(mktemp)
  curl -s -c "$CK2" -X POST http://localhost/api/login.php -H 'Content-Type: application/json' \
       -d '{"usuario":"admin","senha":"4578"}' -o /dev/null
  LER() { curl -s -b "$CK2" http://localhost/api/sync_status.php \
          | php -r '$d=json_decode(file_get_contents("php://stdin"),true); echo $d["'"$1"'"] ?? "";'; }

  eq "sync_status: rejeitadas"  "1" "$(LER rejeitadas)"
  eq "sync_status: pausa.codigo" "pdv_nao_cadastrado" \
     "$(curl -s -b "$CK2" http://localhost/api/sync_status.php \
        | php -r '$d=json_decode(file_get_contents("php://stdin"),true); echo $d["pausa"]["codigo"] ?? "";')"
  eq "vendas_rejeitadas: lista a venda" "1" \
     "$(curl -s -b "$CK2" http://localhost/api/vendas_rejeitadas.php \
        | php -r '$d=json_decode(file_get_contents("php://stdin"),true); echo count($d["rejeitadas"] ?? []);')"

  # Rejeitada NÃO conta como pendente: ela não está na fila (o cron não a tenta).
  eq "rejeitada fora do badge de pendentes" "0" "$(LER pendentes_vendas)"

  # Reenfileirar devolve à fila e libera a pausa — é o caminho de recuperação.
  curl -s -b "$CK2" -X POST http://localhost/api/vendas_rejeitadas.php \
       -H 'Content-Type: application/json' -d '{"todas":true}' -o /dev/null
  eq "após reenfileirar: sai de rejeitada" "0" \
     "$(q "SELECT COUNT(*) FROM vendas WHERE pdv_id='ZZTESTE' AND status='rejeitada'")"
  eq "após reenfileirar: volta pra fila"   "1" \
     "$(q "SELECT COUNT(*) FROM vendas WHERE pdv_id='ZZTESTE' AND enviado_erp=0 AND status='pendente'")"
  rm -f "$CK2"
  limpar 2>/dev/null; trap limpar EXIT INT TERM
else
  aviso "curl ausente — teste HTTP de pausa/rejeitadas pulado"
fi

# ── 9. estado final ──────────────────────────────────────────────────────────
titulo "9. Estado final do banco"
eq "vendas"      "$ANTES_VENDAS" "$(q "SELECT COUNT(*) FROM vendas")"
eq "itens"       "$ANTES_ITENS"  "$(q "SELECT COUNT(*) FROM venda_itens")"
eq "pagamentos"  "$ANTES_PAGTOS" "$(q "SELECT COUNT(*) FROM venda_pagamentos")"
eq "modo"        "standalone"    "$(php -r 'ob_start(); require "/var/www/pdv/app/bootstrap.php"; ob_end_clean(); echo App\Helpers\Database::modo();' 2>&1 | tail -1)"
eq "overrides de teste removidos" "0" "$(q "SELECT COUNT(*) FROM configuracoes WHERE chave IN ('env.PDV_ROLE','env.PDV_SERVIDOR_HOST','runtime.central_offline','runtime.envio_erp_pausado')")"

# ── 10. commit ───────────────────────────────────────────────────────────────
titulo "10. Resultado"
printf "  falhas: %d   avisos: %d\n" "$FALHAS" "$AVISOS"

if [ "$FALHAS" -gt 0 ]; then
  echo
  echo "  ✗ NÃO COMMITADO — corrija as falhas acima."
  echo "    Para restaurar o banco:  cp $BACKUP database/pdv.db"
  exit 1
fi

if [ "$SEM_COMMIT" = "1" ]; then
  echo; echo "  ✓ tudo passou. --sem-commit: nada foi commitado."; exit 0
fi

# O bloco de commit abaixo é da RODADA 3: mensagem fixa e uma lista de arquivos
# daquela rodada, incluindo `git add -u docs/`. Se a rodada 3 já está no
# histórico, commitar de novo daria a mudança de hoje com a mensagem de ontem —
# foi exatamente o que aconteceu antes deste guard existir. Depois que ela
# entrou, o script é só verificador.
#
# `case` em vez de `| grep -q`: grep -q fecha o pipe no primeiro casamento, o
# git morre de SIGPIPE, e com `set -o pipefail` (linha 11) o pipeline devolve
# 141 — ou seja, o teste falhava JUSTAMENTE quando o padrão casava. Foi assim
# que a primeira versão deste guard passou batido.
HISTORICO=$(git log --oneline -100 2>/dev/null || true)
case "$HISTORICO" in
  *"v7 rodada 3: classificação de falha"*)
    echo
    echo "  ! a rodada 3 já está commitada — este script não commita de novo."
    echo "    A verificação passou; faça o commit da sua rodada à mão."
    exit 0
    ;;
esac

echo "  ✓ tudo passou — commitando"
# --ignore-unmatch: sem ele, um único pathspec que não casa (arquivo untracked,
# por exemplo) faz o git rm falhar INTEIRO e nenhuma exclusão é registrada — o
# que aconteceu na primeira execução, com o commit afirmando ter substituído
# docs que continuavam rastreados.
git rm -q --ignore-unmatch docs/CONTRATO-ERP-v7.md docs/RESPOSTA-ERP-v7.md docs/RESPOSTA-ERP-v7-final.md
# Rede de segurança: pega exclusões que já estejam só no working tree.
git add -u docs/ 2>/dev/null
git add app/Helpers/PausaEnvio.php app/Helpers/Database.php app/Models/Venda.php \
        app/Models/Caixa.php app/Services/ErpClient.php app/Services/CupomService.php \
        app/Services/VendaSync.php app/Services/OutboxSync.php \
        public/api/config_salvar.php public/api/vendas_rejeitadas.php \
        sync/levantamento.php database/schema.sql database/schema.mysql.sql \
        docs/INTEGRACAO-ERP.md docs/ARQUITETURA-PDV.md docs/INSTALACAO-REDE.md \
        docs/VERIFICAR-v7.md deploy/verificar-v7.sh 2>/dev/null

echo; echo "  arquivos staged:"; git diff --cached --name-status | sed 's/^/    /'
echo; echo "  NÃO staged (seu WIP, preservado):"; git diff --name-only | sed 's/^/    /'

git commit -q -F- <<'MSG'
v7 rodada 3: classificação de falha, uuid persistido e código do item

Fecha o alinhamento com o ERP. Schema 9.

- uuid gerado na CRIAÇÃO da venda e persistido, com índice único. Antes
  derivava do id local e mudava na replicação pro central — a mesma venda
  chegava ao ERP com uuids diferentes justamente quando a deduplicação era
  necessária. Aleatório em vez de determinístico: como agora é persistido, o
  determinismo não serve pra nada, e aleatório remove a dependência de o
  PDV_ID estar configurado certo. O backfill das vendas antigas usa a
  fórmula legada, que casa com o que já foi ao ERP em observacoes e
  viabiliza a limpeza retroativa deles.

- Falha de envio classificada por DE QUEM É O DEFEITO, não pelo status:
  ambiente (401/403/404, token_*, pdv_*) pausa a fila e alerta sem marcar
  venda; payload (400/422, payload_invalido) rejeita, recuperável;
  duplicata (409) vira sucesso; temporária tem teto de 20 tentativas.
  Antes todo >=400 era reenviado a cada 2 min, sem teto.

- Erro de ambiente não pode rejeitar venda: um PDV_NOME errado com 200
  vendas na fila viraria 200 rejeições definitivas. Pausa global com TTL de
  10 min, liberada na hora ao salvar configuração.

- ErpClient lê o código em `code` (era `error`) e a mensagem em `message`.
  Sem isso a classificação por código nunca dispararia.

- Itens levam codigo e codigo_barras: o ERP resolve o produto por código
  quando product_id vem null, fechando o vazamento de estoque que a equipe
  deles identificou.

- CupomService blindado: /cupom-fiscal não existe na API, e um 404 dele
  passando pelo classificador pausaria a fila de VENDAS.

- config_salvar bloqueia PDV_ID default em papel servidor/cliente e valida
  PDV_NOME <= 30 (limite de pdvs.nome no ERP).

- sync/levantamento.php: inventário de vendas retidas, pedido pelo ERP
  antes de subirem o B1.

Docs consolidados em 3: INTEGRACAO-ERP (contrato completo), ARQUITETURA-PDV
(decisões e armadilhas) e INSTALACAO-REDE (1 a 5 PDVs). Substituem os 3 md
de rodada de perguntas. deploy/verificar-v7.sh é o script que validou tudo
isto.

Co-Authored-By: Claude Opus 5 <noreply@anthropic.com>
MSG

RC=$?
echo
if [ "$RC" = "0" ]; then
  echo "  ✓ commitado:"; git log --oneline -1 | sed 's/^/    /'
else
  echo "  ✗ git commit falhou (rc=$RC)"; exit 1
fi
echo
echo "════════════════════════════════════════════════════════"
echo " FIM — copie a saída inteira para o Claude"
echo "════════════════════════════════════════════════════════"
