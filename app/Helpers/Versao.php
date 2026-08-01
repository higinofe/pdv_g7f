<?php
namespace App\Helpers;

/**
 * Identidade desta build do PDV — fonte única de versão.
 *
 * Existe porque, até aqui, "v7" só vivia em comentário, documentação e nome de
 * arquivo (`PDV-instalador-v7.iso`): nada no código em execução declarava a
 * própria versão. Numa máquina em campo era impossível perguntar ao PDV qual
 * release ele era — só dava para inspecionar o git por SSH, o que o suporte não
 * costuma ter como fazer.
 *
 * São TRÊS numerações independentes, e confundi-las já custou diagnóstico:
 *
 *   - APP (aqui)                  release do app. Comunicação humana
 *   - Database::SCHEMA_VERSAO     versão de schema. É ela que decide se um
 *                                 terminal opera contra o banco do central
 *   - nome da ISO                 rótulo do pendrive (`build-iso.sh v7`), que
 *                                 apenas *carrega* um release do app
 *
 * O release do app e a versão de schema NÃO se acompanham de propósito: um
 * ajuste de layout fecha release sem tocar no banco, e uma migração incrementa
 * o schema no meio de um release. Hoje: app v7, schema 11.
 */
class Versao
{
    /**
     * Release do app. Ao fechar uma release, incremente AQUI e crie a tag no
     * repositório (`git tag -a v8 -m ...`), para que a versão que a máquina
     * informa e a que existe no histórico sejam a mesma coisa.
     */
    public const APP = 'v7';

    /** Versão de schema que esta build aplica (eixo independente do release). */
    public static function schema(): string
    {
        return Database::SCHEMA_VERSAO;
    }

    /**
     * Commit em que esta cópia está, ou null se não houver git legível.
     *
     * Lê os arquivos do `.git` direto, sem invocar o binário `git`: o php-fpm
     * roda como www-data, `shell_exec` pode estar desabilitado e um `git` que
     * bloqueia esperando algo travaria o request. Qualquer imprevisto responde
     * null — é informação de diagnóstico, nunca motivo para derrubar a página.
     */
    public static function commit(): ?string
    {
        try {
            $git = dirname(__DIR__, 2) . '/.git';
            if (!is_dir($git)) return null;

            $head = @file_get_contents($git . '/HEAD');
            if ($head === false) return null;
            $head = trim($head);

            // HEAD destacado: já é o próprio hash.
            if (preg_match('/^[0-9a-f]{40}$/', $head)) {
                return substr($head, 0, 7);
            }
            if (!preg_match('#^ref:\s*(\S+)$#', $head, $m)) return null;
            $ref = $m[1];

            // Ref solta em .git/refs/... — o caso comum.
            $arquivo = $git . '/' . $ref;
            if (is_file($arquivo)) {
                $hash = trim((string) @file_get_contents($arquivo));
                return $hash === '' ? null : substr($hash, 0, 7);
            }

            // Depois de um `git gc` a ref não existe mais como arquivo: ela foi
            // para packed-refs. Sem este trecho, toda máquina com repositório
            // compactado reportaria "sem commit".
            $packed = @file_get_contents($git . '/packed-refs');
            if ($packed === false) return null;
            foreach (explode("\n", $packed) as $linha) {
                if ($linha === '' || $linha[0] === '#' || $linha[0] === '^') continue;
                $partes = preg_split('/\s+/', trim($linha));
                if (count($partes) >= 2 && $partes[1] === $ref) {
                    return substr($partes[0], 0, 7);
                }
            }
            return null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Branch em que esta cópia está, ou null (HEAD destacado, ou sem git). */
    public static function branch(): ?string
    {
        try {
            $head = @file_get_contents(dirname(__DIR__, 2) . '/.git/HEAD');
            if ($head === false) return null;
            if (!preg_match('#^ref:\s*refs/heads/(\S+)$#', trim($head), $m)) return null;
            return $m[1];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Bloco pronto para expor num endpoint de diagnóstico.
     *
     * @return array{app:string,schema:string,commit:?string,branch:?string}
     */
    public static function resumo(): array
    {
        return [
            'app'    => self::APP,
            'schema' => self::schema(),
            'commit' => self::commit(),
            'branch' => self::branch(),
        ];
    }

    /** Uma linha legível, para log e para a saída de scripts. */
    public static function linha(): string
    {
        $partes = ['PDV ' . self::APP, 'schema ' . self::schema()];
        if (($c = self::commit()) !== null) {
            $partes[] = ($b = self::branch()) !== null ? "$b@$c" : $c;
        }
        return implode(' · ', $partes);
    }
}
