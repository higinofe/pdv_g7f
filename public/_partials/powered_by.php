<?php
/**
 * Assinatura "powered by G7F Soluções".
 *
 * Um único partial para os três lugares onde ela aparece (vazio da frente de
 * caixa, tela de caixa fechado e tela de descanso com o caixa aberto), para as
 * marcas não divergirem quando o nome ou a arte mudar.
 *
 * Requer $logoVer no escopo (definido no topo do index.php). O fallback existe
 * para quem incluir este partial de outra página.
 *
 * O tom vem do contexto, não daqui: `.powered-by` é escuro sobre fundo claro e
 * `.splash .powered-by` é claro sobre a arte escura. Ver app.css.
 */
$pbVer = $logoVer ?? (@filemtime(__DIR__ . '/../assets/img/g7f_round_icon.png') ?: '1');
?>
<div class="powered-by" aria-hidden="true">
    <span class="pb-rotulo">powered by</span>
    <img class="pb-logo" src="/assets/img/g7f_round_icon.png?v=<?= $pbVer ?>" alt="" width="16" height="16" decoding="async">
    <span class="pb-nome">G7F Soluções</span>
</div>
