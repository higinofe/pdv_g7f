// Estado do carrinho de venda (em memória) + render da tabela.

import { fmt } from './ui.js';

const itens = [];
let descontoVenda = 0;     // desconto aplicado ao total da venda (R$)
let indiceSelecionado = -1;

export function adicionar(produto, quantidade = 1) {
    quantidade = Number(quantidade) || 1;
    if (quantidade <= 0) return;

    // Se o mesmo produto já está no carrinho, incrementa
    const existente = itens.find(i => i.produto_codigo === produto.codigo);
    if (existente) {
        existente.quantidade += quantidade;
        recalcularItem(existente);
    } else {
        itens.push({
            produto_erp_id: produto.erp_id ?? null,
            produto_codigo: produto.codigo,
            descricao:      produto.descricao,
            quantidade,
            preco_unitario: Number(produto.preco) || 0,
            desconto:       0,
            subtotal:       quantidade * (Number(produto.preco) || 0),
        });
        indiceSelecionado = itens.length - 1;
    }
    render();
}

export function removerSelecionado() {
    if (indiceSelecionado < 0 || indiceSelecionado >= itens.length) return false;
    itens.splice(indiceSelecionado, 1);
    if (indiceSelecionado >= itens.length) indiceSelecionado = itens.length - 1;
    render();
    return true;
}

export function selecionar(indice) {
    indiceSelecionado = indice;
    render();
}

export function limpar() {
    itens.length = 0;
    descontoVenda = 0;
    indiceSelecionado = -1;
    render();
}

export function aplicarDesconto(valor, tipo) {
    valor = Number(valor) || 0;
    const sub = subtotalBruto();
    if (tipo === 'percentual') {
        descontoVenda = sub * (valor / 100);
    } else {
        descontoVenda = valor;
    }
    if (descontoVenda > sub) descontoVenda = sub;
    if (descontoVenda < 0) descontoVenda = 0;
    render();
}

function recalcularItem(item) {
    item.subtotal = (item.quantidade * item.preco_unitario) - (item.desconto || 0);
}

function subtotalBruto() {
    return itens.reduce((s, i) => s + i.subtotal, 0);
}

export function total() {
    return Math.max(0, subtotalBruto() - descontoVenda);
}

// Subtotal bruto (soma dos itens, antes do desconto) e desconto atual em R$.
// Expostos para o modal de pagamento mostrar Subtotal / Desconto / Total.
export function subtotal() { return subtotalBruto(); }
export function desconto() { return descontoVenda; }

export function snapshot() {
    return {
        itens: itens.map(i => ({ ...i })),
        valor_total:    total(),
        valor_desconto: descontoVenda,
    };
}

export function vazio() { return itens.length === 0; }
export function ultimo() { return itens[itens.length - 1] || null; }

// Itens sem preço de venda (preço unitário zerado/inválido). Venda com esses
// itens é bloqueada na finalização — sem isso o valor pago viraria troco.
export function itensSemPreco() {
    return itens
        .map((it, idx) => ({ ...it, seq: idx + 1 }))
        .filter(it => !(Number(it.preco_unitario) > 0));
}

// Códigos distintos presentes no cupom — usado para reconsultar preços depois
// de uma atualização do catálogo (Ctrl+U).
export function codigosNoCupom() {
    return [...new Set(itens.map(i => i.produto_codigo))];
}

// Reaplica os preços do catálogo nos itens já lançados. `mapa` é um Map de
// codigo → preço unitário. Quantidade e desconto do item são preservados;
// o desconto da venda é reduzido se passar do novo subtotal. Devolve a lista
// de alterações para o app informar o operador.
export function aplicarPrecos(mapa) {
    const mudancas = [];
    itens.forEach((it, idx) => {
        if (!mapa.has(it.produto_codigo)) return;
        const novo   = Number(mapa.get(it.produto_codigo)) || 0;
        const antigo = Number(it.preco_unitario) || 0;
        if (Math.abs(novo - antigo) < 0.005) return;
        it.preco_unitario = novo;
        recalcularItem(it);
        mudancas.push({ seq: idx + 1, descricao: it.descricao, de: antigo, para: novo });
    });
    if (mudancas.length > 0) {
        const sub = subtotalBruto();
        if (descontoVenda > sub) descontoVenda = sub;
        render();
    }
    return mudancas;
}

function render() {
    const lista = document.getElementById('carrinho-body');
    if (!lista) return;

    if (itens.length === 0) {
        lista.innerHTML = `<div class="cupom-vazio">Cupom vazio</div>`;
    } else {
        lista.innerHTML = itens.map((it, idx) => `
            <div class="cupom-linha ${idx === indiceSelecionado ? 'selecionado' : ''}" data-idx="${idx}">
                <span class="cupom-seq">${String(idx + 1).padStart(3, '0')}</span>
                <span class="cupom-desc">
                    <span class="cupom-nome">${escapar(it.descricao)}</span>
                    <span class="cupom-sub">${fmt.qtd(it.quantidade)} × ${fmt.num(it.preco_unitario)}</span>
                </span>
                <span class="cupom-valor">${fmt.num(it.subtotal)}</span>
            </div>
        `).join('');

        lista.querySelectorAll('.cupom-linha').forEach(row => {
            row.addEventListener('click', () => {
                indiceSelecionado = Number(row.dataset.idx);
                render();
            });
        });

        // Rola até o item mais recente (base da lista).
        lista.scrollTop = lista.scrollHeight;
    }

    // Totalização
    const totalEl = document.getElementById('total-valor');
    if (totalEl) totalEl.textContent = fmt.num(total());

    const countEl = document.getElementById('cupom-count');
    if (countEl) countEl.textContent = itens.length === 1 ? '1 item' : `${itens.length} itens`;

    document.getElementById('total-itens').textContent    = itens.length;
    document.getElementById('total-desconto').textContent = fmt.moeda(descontoVenda);

    // Card do último item lançado (coluna esquerda).
    const ult = ultimo();
    const set = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
    set('last-nome',  ult ? ult.descricao : '—');
    set('last-qtd',   ult ? fmt.qtd(ult.quantidade)      : '0,00');
    set('last-preco', ult ? fmt.num(ult.preco_unitario)  : '0,00');
    set('last-valor', ult ? fmt.num(ult.subtotal)        : '0,00');

    const ultEl = document.getElementById('ultimo-item-desc');
    if (ultEl) ultEl.textContent = ult ? `${ult.descricao} — ${fmt.moeda(ult.subtotal)}` : '—';
}

function escapar(s) {
    return String(s ?? '').replace(/[<>&"']/g, c => ({
        '<':'&lt;','>':'&gt;','&':'&amp;','"':'&quot;','\'':'&#39;'
    }[c]));
}

// Render inicial vazio
document.addEventListener('DOMContentLoaded', render);
