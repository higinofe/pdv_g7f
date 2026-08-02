#!/usr/bin/env python3
# ============================================================================
# validar-user-data.py — confere o autoinstall ANTES de gerar a ISO
#
# Por que isto existe: a primeira ISO v7 foi gravada, levada até a máquina e só
# então mostrou "Malformed autoinstall in 'early-commands' section". A causa era
# uma linha de comando sem aspas com ": " no meio, que o YAML transforma em
# dicionário em vez de string. Nada no build pegava isso — o erro só aparecia
# no cliente, depois de ~20 min de build e uma ida até a loja.
#
# São três conferências:
#   1) O YAML abre (sintaxe).
#   2) O documento passa no schema REAL do subiquity que está na ISO
#      (subiquity-schema.json), com jsonschema. É a mesma validação que o
#      instalador faz no passo core_validation.
#   3) Regras nossas que o schema não cobre: nenhuma seção interativa (senão a
#      instalação pausa pedindo dados) e cada comando é uma string de verdade.
#
# Uso:
#   python3 deploy/autoinstall/validar-user-data.py deploy/autoinstall/user-data
#
# Para regerar o schema quando a ISO base do Ubuntu mudar de versão, veja
# "Atualizando o schema do subiquity" no deploy/IMAGEM-BOOTAVEL.md.
# ============================================================================
import json
import sys
from pathlib import Path

try:
    import yaml
except ImportError:
    sys.exit("ERRO: falta o python3-yaml (apt install -y python3-yaml)")

AQUI = Path(__file__).resolve().parent
SCHEMA = AQUI / "subiquity-schema.json"

# Seções que, se estiverem presentes, fazem o instalador parar e perguntar —
# o oposto da ISO "dá boot e esquece".
SECOES_DE_COMANDOS = ("early-commands", "late-commands", "error-commands")


def main() -> int:
    caminho = Path(sys.argv[1] if len(sys.argv) > 1 else AQUI / "user-data")
    problemas = []

    # 1) Sintaxe YAML.
    try:
        doc = yaml.safe_load(caminho.read_text(encoding="utf-8"))
    except yaml.YAMLError as e:
        print(f"ERRO: {caminho} não é YAML válido:\n{e}")
        return 1

    if not isinstance(doc, dict):
        print(f"ERRO: {caminho} não é um mapa YAML (esperava #cloud-config).")
        return 1

    # O arquivo é um cloud-config com a configuração dentro de `autoinstall:`.
    ai = doc.get("autoinstall")
    if ai is None:
        print("ERRO: falta a chave 'autoinstall:' no user-data.")
        return 1

    # 2) Schema real do subiquity — a mesma checagem do instalador.
    if not SCHEMA.is_file():
        problemas.append(
            f"schema ausente ({SCHEMA.name}); validação completa NÃO foi feita"
        )
    else:
        try:
            from jsonschema import Draft7Validator
        except ImportError:
            problemas.append(
                "falta o python3-jsonschema; o schema do subiquity NÃO foi "
                "conferido (apt install -y python3-jsonschema)"
            )
        else:
            validador = Draft7Validator(json.loads(SCHEMA.read_text()))
            for e in sorted(validador.iter_errors(ai), key=lambda x: list(x.absolute_path)):
                onde = "/".join(str(p) for p in e.absolute_path) or "(raiz)"
                problemas.append(f"schema do subiquity, em '{onde}': {e.message[:300]}")

    # 3) Regras do PDV.
    if ai.get("interactive-sections"):
        problemas.append(
            "tem interactive-sections — a instalação vai pausar pedindo dados. "
            "A ISO do PDV é sem pausa (IP por DHCP)."
        )

    # Cada comando precisa ser string (ou lista de strings). Um ": " sem aspas
    # vira dicionário aqui e o instalador aborta.
    for secao in SECOES_DE_COMANDOS:
        for i, cmd in enumerate(ai.get(secao) or []):
            if isinstance(cmd, str):
                continue
            if isinstance(cmd, list) and all(isinstance(a, str) for a in cmd):
                continue
            problemas.append(
                f"{secao}[{i}] não é uma string: {type(cmd).__name__} -> "
                f"{json.dumps(cmd, ensure_ascii=False)[:160]}\n"
                f"      Provável causa: o comando tem ': ' e está SEM ASPAS. "
                f"Envolva-o em aspas simples."
            )

    if problemas:
        print(f"ERRO: {caminho} não serve para gerar a ISO:")
        for p in problemas:
            print(f"  !! {p}")
        return 1

    n = sum(len(ai.get(s) or []) for s in SECOES_DE_COMANDOS)
    print(f"  -> autoinstall válido: schema do subiquity OK, {n} comando(s) OK, sem seção interativa")
    return 0


if __name__ == "__main__":
    sys.exit(main())
