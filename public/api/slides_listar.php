<?php
require __DIR__ . '/../../app/bootstrap.php';

use App\Helpers\Env;
use App\Helpers\Response;
use App\Models\Caixa;

/**
 * Imagens do slideshow da tela inicial.
 *
 * A splash cobre DOIS estados diferentes, e a diferença importa para o cliente
 * que está do outro lado do balcão:
 *
 *   caixa FECHADO             -> assets/img/caixa_fechado/  (arte "CAIXA FECHADO")
 *   caixa ABERTO sem operador -> assets/img/slides/         (institucional / promo)
 *
 * O segundo caso acontece toda vez que o operador sai sem fechar o caixa
 * (Ctrl+R, troca de turno, sessão expirada). Mostrar a arte de "CAIXA FECHADO"
 * ali anunciaria algo falso: o caixa está aberto e vai atender em seguida. Por
 * isso o conjunto sai do estado REAL da sessão, lido do banco, e não do que a
 * página achava quando foi renderizada.
 */
$exts = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'svg', 'avif'];

// Na dúvida (banco fora do ar, PDV_ID não configurado) assume ABERTO: cair no
// institucional é inofensivo, cair em "CAIXA FECHADO" põe um aviso errado na
// cara do cliente.
$caixaAberto = true;
try {
    $caixaAberto = Caixa::sessaoAberta((string) Env::get('PDV_ID', '')) !== null;
} catch (\Throwable $e) {
    $caixaAberto = true;
}

$conjunto = $caixaAberto ? 'institucional' : 'caixa_fechado';
$pasta    = $caixaAberto ? 'slides'        : 'caixa_fechado';
$dir      = __DIR__ . '/../assets/img/' . $pasta;

$slides = [];
$vistos = [];
if (is_dir($dir)) {
    $arquivos = scandir($dir) ?: [];
    sort($arquivos);   // ordem de exibição = ordem do NOME (01, 02, 03…)
    foreach ($arquivos as $a) {
        if ($a === '.' || $a === '..') continue;
        $ext = strtolower(pathinfo($a, PATHINFO_EXTENSION));
        if (!in_array($ext, $exts, true)) continue;

        // Arquivos de conteúdo idêntico entram uma vez só. Duplicata não vira
        // "mais tempo no ar": o slide troca para a mesma imagem e o slideshow
        // parece travado, com a barra de progresso reiniciando sem nada mudar na
        // tela. Deixa de agir sozinho quando a duplicata virar arte diferente.
        $hash = @md5_file($dir . '/' . $a);
        if ($hash !== false) {
            if (isset($vistos[$hash])) continue;
            $vistos[$hash] = true;
        }

        $slides[] = [
            'url'  => '/assets/img/' . $pasta . '/' . rawurlencode($a),
            'nome' => $a,
        ];
    }
}

Response::ok([
    'slides'       => $slides,
    'conjunto'     => $conjunto,
    'intervalo_ms' => (int) Env::get('SLIDES_INTERVALO_MS', 6000),
]);
