// Helpers de UI: formatação, toasts, loading, abrir/fechar modais.

export const fmt = {
    moeda(v) {
        const n = Number(v) || 0;
        return n.toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
    },
    qtd(v) {
        const n = Number(v) || 0;
        return n.toLocaleString('pt-BR', { minimumFractionDigits: 0, maximumFractionDigits: 3 });
    },
    // Número monetário SEM o símbolo "R$" — usado no cupom/total do novo
    // layout, onde o rótulo já traz "R$" (ex.: "Total R$" + "24,90").
    num(v) {
        const n = Number(v) || 0;
        return n.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    },
};

export function toast(mensagem, tipo = 'sucesso', duracao = 3500) {
    const wrap = document.getElementById('toasts');
    if (!wrap) return alert(mensagem);
    const el = document.createElement('div');
    el.className = `toast ${tipo}`;
    el.textContent = mensagem;
    wrap.appendChild(el);
    setTimeout(() => {
        el.style.opacity = '0';
        el.style.transform = 'translateX(40px)';
        el.style.transition = 'all .25s';
        setTimeout(() => el.remove(), 260);
    }, duracao);
}

let loadingTimer = null;
export function loading(mensagem = 'Processando…') {
    const el = document.getElementById('loading');
    document.getElementById('loading-msg').textContent = mensagem;
    el.hidden = false;
    return () => { el.hidden = true; };
}

export const modal = {
    abrir(id) {
        const el = document.getElementById(id);
        if (!el) return;
        el.hidden = false;
        // Foca o primeiro campo editável visível; só recorre a botão (e nunca
        // ao × do cabeçalho) se o modal não tiver inputs. Com a busca em ordem
        // de documento o × vinha primeiro e roubava o Enter → fechava o modal.
        setTimeout(() => {
            const visivel = (n) => n.offsetParent !== null;
            // Tipos editáveis primeiro (text/number/password/etc.) — assim
            // não focamos um radio/checkbox quando há um campo de texto logo
            // depois (caso típico: modal de desconto, com radios e o input
            // de valor lado a lado).
            const editaveis = [...el.querySelectorAll(
                'input[type="text"],input[type="number"],input[type="password"],' +
                'input[type="email"],input[type="tel"],input[type="search"],' +
                'input[type="url"],input:not([type]),textarea,select')];
            const outros = [...el.querySelectorAll(
                'input:not([type="hidden"]):not([disabled]),select,textarea')];
            const botoes = [...el.querySelectorAll(
                'button:not(.btn-fechar):not([disabled])')];
            const alvo = editaveis.find(visivel) || outros.find(visivel) || botoes.find(visivel);
            if (!alvo) return;
            alvo.focus();
            if (typeof alvo.select === 'function') {
                try { alvo.select(); } catch { /* number/date podem rejeitar */ }
            }
        }, 50);
    },
    fechar(id) {
        const el = document.getElementById(id);
        if (el) el.hidden = true;
    },
    fecharTodos() {
        document.querySelectorAll('.modal').forEach(m => m.hidden = true);
    },
    aberto() {
        return document.querySelector('.modal:not([hidden])');
    },
};

// Fecha qualquer modal ao clicar no botão × ou no overlay
document.addEventListener('click', (e) => {
    if (e.target.matches('[data-fechar]')) {
        const m = e.target.closest('.modal');
        if (m) m.hidden = true;
    }
    if (e.target.classList.contains('modal')) {
        e.target.hidden = true;
    }
});

/**
 * Substitui o confirm() nativo por um modal estilizado. Resolve com `true`
 * se o usuário confirmou, `false` em qualquer outra forma de fechar (X,
 * cancelar, Esc, clique no overlay).
 *
 * Uso:
 *   const ok = await confirmar({ titulo: 'Apagar?', mensagem: '...', perigoso: true });
 *   if (!ok) return;
 *
 * @param {{titulo?:string, mensagem?:string, confirmar?:string, cancelar?:string, perigoso?:boolean}} opts
 * @returns {Promise<boolean>}
 */
export function confirmar(opts = {}) {
    const el = document.getElementById('modal-confirmar');
    if (!el) {
        // Fallback enquanto a página em questão não tem o modal.
        return Promise.resolve(window.confirm(opts.mensagem || opts.titulo || 'Confirmar?'));
    }
    el.querySelector('#cf-titulo').textContent   = opts.titulo   || 'Confirmar';
    el.querySelector('#cf-mensagem').textContent = opts.mensagem || '';
    const btnOk     = el.querySelector('#cf-confirmar');
    const btnCancel = el.querySelector('#cf-cancelar');
    btnOk.textContent     = opts.confirmar || 'Confirmar';
    btnCancel.textContent = opts.cancelar  || 'Cancelar';
    btnOk.className = 'btn-primario grande' + (opts.perigoso ? ' perigoso' : '');

    return new Promise(resolve => {
        let respondido = false;
        const finish = (v) => {
            if (respondido) return;
            respondido = true;
            cleanup();
            el.hidden = true;
            resolve(v);
        };
        const onOk      = () => finish(true);
        const onCancel  = () => finish(false);
        const onEsc     = (e) => { if (e.key === 'Escape') finish(false); };
        // Captura também fechamentos externos (X, overlay) via o handler
        // global de ui.js que seta hidden=true — observamos a mudança do
        // atributo e resolvemos como cancelado.
        const observer = new MutationObserver(() => {
            if (el.hidden) finish(false);
        });

        function cleanup() {
            btnOk.removeEventListener('click', onOk);
            btnCancel.removeEventListener('click', onCancel);
            document.removeEventListener('keydown', onEsc, true);
            observer.disconnect();
        }

        btnOk.addEventListener('click', onOk);
        btnCancel.addEventListener('click', onCancel);
        document.addEventListener('keydown', onEsc, true);
        observer.observe(el, { attributes: true, attributeFilter: ['hidden'] });

        modal.abrir('modal-confirmar');
        // Em modal de confirmação, foco no botão de confirmar para Enter
        // confirmar a ação. modal.abrir foca no input por padrão, mas
        // este modal não tem input.
        setTimeout(() => btnOk.focus(), 60);
    });
}
