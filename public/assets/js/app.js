// Controller principal do PDV.
// Dois modos:
//   - splash: ninguém logado OU caixa fechado → slideshow + login do operador + abertura de caixa
//   - app   : caixa aberto → frente de caixa (vendas)

import { api }            from './api.js';
import { fmt, toast, loading, modal, confirmar } from './ui.js';
import * as carrinho      from './carrinho.js';
import { instalarSistema } from './sistema.js';

const body = document.body;
const emSplash    = body.dataset.emSplash === '1';
// IMPORTANTE: reflete o estado REAL do caixa no BD (independente de haver
// operador logado). Em splash com caixaAberto=1, o operador foi deslogado
// (sessão expirou, Ctrl+R, troca de turno), mas o caixa NÃO fechou — só o
// endpoint caixa_fechar.php fecha. Login deve retomar a frente de caixa.
const caixaAberto = body.dataset.caixaAberto === '1';
const ehAdmin     = body.dataset.ehAdmin === '1';

// Reiniciar / desligar disponível em qualquer tela do PDV.
instalarSistema({ caixaAberto });

// ---------- Relógio ----------
function tickRelogio() {
    const el = document.getElementById('relogio');
    if (el) el.textContent = new Date().toLocaleTimeString('pt-BR');
}
setInterval(tickRelogio, 1000);
tickRelogio();

// ============================================================
// AJUDA — Ctrl+H + botão no rodapé/splash. Abre o painel de ajuda
// em qualquer tela. NÃO é usado pra outra função.
// ============================================================
function abrirAjuda() {
    if (typeof modal !== 'undefined') modal.abrir('modal-ajuda');
}
document.getElementById('btn-ajuda')?.addEventListener('click', (e) => {
    e.preventDefault();
    e.stopPropagation();
    abrirAjuda();
});
document.addEventListener('keydown', (e) => {
    if (!e.ctrlKey || e.altKey || e.shiftKey) return;
    if (e.key.toLowerCase() !== 'h') return;
    e.preventDefault();
    abrirAjuda();
});

// Ctrl+, global — funciona em SPLASH e em frente de caixa. O fluxo
// completo (exigirAdmin + abrirConfigIntegracao) é definido logo abaixo
// no escopo de módulo, então roda em ambos os modos sem fallback.
document.addEventListener('keydown', (e) => {
    if (!e.ctrlKey || e.altKey || e.metaKey || e.shiftKey) return;
    if (e.key !== ',') return;
    e.preventDefault();
    exigirAdmin('Configurações da integração', abrirConfigIntegracao);
});

// Esc fecha modais em QUALQUER tela (inclusive na splash, onde antes só
// existia o handler dentro do bloco "app" — o usuário ficava preso quando
// abria um modal de login/sistema/ajuda na splash). Bubble phase para que
// handlers de input mais específicos (ex.: Esc dentro do pag-valor cancela
// só a entrada parcial) possam chamar stopPropagation e impedir o
// fechamento do modal inteiro.
document.addEventListener('keydown', (e) => {
    if (e.key !== 'Escape') return;
    if (modal.aberto()) {
        e.preventDefault();
        modal.fecharTodos();
        // Devolve foco ao input principal se estivermos em modo venda.
        document.getElementById('busca-produto')?.focus();
    }
});

// ============================================================
// SPLASH — slideshow + login do operador + abertura do caixa
// ============================================================
if (emSplash) {
    inicializarSplash();
}

async function inicializarSplash() {
    const stage    = document.getElementById('splash-slides');
    const barras   = document.getElementById('splash-progress');
    const fallback = document.getElementById('splash-fallback');

    let slides = [];
    let intervaloMs = 6000;
    try {
        const r = await api.slidesListar();
        slides = r.slides || [];
        if (r.intervalo_ms) intervaloMs = r.intervalo_ms;
        // Com o caixa fechado o endpoint devolve a arte de "CAIXA FECHADO", que
        // é 16:9 com a mensagem desenhada dentro. A classe troca o layout para
        // full-bleed (sem corte) e faz a barra inferior flutuar sobre a imagem.
        if (r.conjunto === 'caixa_fechado') {
            document.getElementById('splash')?.classList.add('caixa-fechado');
        }
    } catch {
        // sem internet com o backend local: segue com fundo branco
    }

    if (slides.length === 0) {
        // Sem imagens: mostra fundo branco com identificação do PDV
        stage.classList.add('vazio');
        fallback.hidden = false;
    } else {
        slides.forEach((s, idx) => {
            const div = document.createElement('div');
            div.className = 'splash-slide' + (idx === 0 ? ' ativo' : '');
            div.style.backgroundImage = `url("${s.url}")`;
            stage.appendChild(div);

            const bar = document.createElement('div');
            bar.className = 'splash-bar';
            bar.innerHTML = '<span class="splash-bar-fill"></span>';
            barras.appendChild(bar);
        });
        rodarSlideshow(slides.length, intervaloMs);
    }

    // Captura qualquer interação (tecla, clique ou toque) para abrir o login
    const abrirLogin = (e) => {
        // Não dispara se o evento veio de dentro de um modal já aberto
        if (modal.aberto()) return;
        if (e && e.type === 'keydown') {
            if (e.key === 'Escape') return;
            // Combos com Ctrl/Alt/Meta (ex.: Ctrl+, p/ config, Ctrl+H p/ ajuda)
            // têm tratamento próprio — não abrem o login.
            if (e.ctrlKey || e.altKey || e.metaKey) return;
        }
        modal.abrir('modal-operador-login');
    };
    document.addEventListener('keydown', abrirLogin);
    document.getElementById('splash')?.addEventListener('click', (e) => {
        // Cliques nos botões da splash (Config, Ajuda) não devem abrir o login.
        if (e.target.closest('button')) return;
        abrirLogin(e);
    });
    document.getElementById('splash')?.addEventListener('touchstart', abrirLogin, { passive: true });

    // ---- Form de login do operador ----
    // Enter no usuário avança pro PIN — submeter com PIN vazio só mostraria
    // o erro de validação, atrapalhando o operador que está digitando.
    document.getElementById('op-login-email')?.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            document.getElementById('op-login-senha')?.focus();
        }
    });
    const formLogin = document.getElementById('form-operador-login');
    formLogin?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const erroEl = document.getElementById('op-login-erro');
        erroEl.textContent = '';
        const email = document.getElementById('op-login-email').value.trim();
        const senha = document.getElementById('op-login-senha').value;
        if (!email || !senha) {
            erroEl.textContent = 'Informe usuário/e-mail e senha';
            return;
        }
        const stop = loading('Validando credenciais…');
        try {
            const r = await api.login(email, senha);
            const op = r.operador || {};
            modal.fechar('modal-operador-login');
            // Limpa o form (segurança)
            document.getElementById('op-login-email').value = '';
            document.getElementById('op-login-senha').value = '';

            // Auto-carga de produtos: se o banco ainda só tem dados de seed
            // (nenhum produto com erp_id), busca o catálogo real do ERP antes
            // de seguir. Operador não precisa lembrar de F3 no primeiro uso.
            try {
                const ps = await api.produtosStatus();
                if (ps.precisa_carga) {
                    const stopCarga = loading('Sincronizando produtos do ERP…');
                    try { await api.cargaProdutos(); }
                    catch (e) { toast('Falha na carga inicial: ' + e.message, 'aviso', 5000); }
                    finally { stopCarga(); }
                }
            } catch { /* segue mesmo se a checagem falhar */ }

            // Checa o estado REAL do caixa via API — o data-caixa-aberto no HTML
            // foi calculado antes do login (sem sessão), então estaria sempre 0.
            let caixaJaAberto = false;
            try {
                const st = await api.caixaStatus();
                caixaJaAberto = !!st.aberta;
            } catch { /* se falhar, segue para abertura */ }

            if (caixaJaAberto) {
                // Sessão já existe: vai direto para a frente de caixa.
                window.location.reload();
                return;
            }
            document.getElementById('ac-nome-operador').textContent = op.nome || 'operador';
            modal.abrir('modal-abrir-caixa');
        } catch (err) {
            erroEl.textContent = err.message || 'Falha no login';
        } finally { stop(); }
    });

    // ---- Form de abertura de caixa ----
    document.getElementById('ac-confirmar')?.addEventListener('click', confirmarAbertura);
    document.getElementById('ac-valor')?.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') confirmarAbertura();
    });
    async function confirmarAbertura() {
        const valor = Number(document.getElementById('ac-valor').value) || 0;
        const obs   = document.getElementById('ac-obs').value.trim();
        if (valor < 0) return toast('Valor inválido', 'erro');
        const stop = loading('Abrindo caixa…');
        try {
            await api.caixaAbrir({ valor_abertura: valor, observacao: obs });
            toast('Caixa aberto com sucesso', 'sucesso');
            setTimeout(() => window.location.reload(), 600);
        } catch (err) {
            toast(err.message, 'erro');
        } finally { stop(); }
    }
}

function rodarSlideshow(qtd, intervaloMs) {
    let atual = 0;
    aplicarBarras(0, qtd, intervaloMs);

    setInterval(() => {
        const slidesEls = document.querySelectorAll('.splash-slide');
        slidesEls[atual]?.classList.remove('ativo');
        atual = (atual + 1) % qtd;
        slidesEls[atual]?.classList.add('ativo');
        aplicarBarras(atual, qtd, intervaloMs);
    }, intervaloMs);
}

function aplicarBarras(ativo, total, durMs) {
    document.querySelectorAll('.splash-bar-fill').forEach((el, idx) => {
        // remove animação anterior para reiniciar
        el.style.animation = 'none';
        el.style.width = idx < ativo ? '100%' : (idx > ativo ? '0%' : '0%');
        if (idx === ativo) {
            // força reflow para a animação reiniciar
            void el.offsetWidth;
            el.style.animation = `splashFill ${durMs}ms linear forwards`;
        }
    });
}

// ============================================================
// Admin auth + Config integração — escopo de módulo (disponível em
// splash E em frente de caixa). Antes ficava dentro de !emSplash e Ctrl+,
// na tela inicial não funcionava (mostrava toast de fallback).
// ============================================================

// ====================================================================
// Elevação de privilégio admin sob demanda
//
// Qualquer ação que exija perfil admin (sincronizar operadores, abrir
// cadastro, etc.) passa por exigirAdmin('título da ação', acao). Se o
// operador atual já é admin, acao() roda direto. Senão, abre o modal
// de autorização, valida no servidor (admin_autorizar.php), recebe uma
// janela de 5 min e roda acao(). A elevação fica na sessão PHP.
// Em modo splash, admin_autorizar exige login — mas como o operador
// admin do seed faz login local, a senha do admin valida na sequência.
// ====================================================================
let acaoPendenteAdmin = null;
function exigirAdmin(titulo, acao) {
    if (typeof acao !== 'function') return;
    acaoPendenteAdmin = acao;
    document.getElementById('adm-titulo').textContent = titulo || 'Autorização do Administrador';
    document.getElementById('adm-mensagem').textContent =
        `"${titulo}" exige a senha do administrador.`;
    document.getElementById('adm-senha').value = '';
    document.getElementById('adm-erro').textContent = '';
    modal.abrir('modal-admin-auth');
}

/**
 * Executa fn() e, se vier 403 (elevação expirada/ausente), abre o modal
 * de autorização e tenta de novo. Usado em ações longas dentro do
 * cadastro de operadores — a janela de 5 min pode acabar antes do
 * usuário terminar o formulário.
 */
async function chamarComoAdmin(titulo, fn) {
    try {
        return await fn();
    } catch (err) {
        if (err?.status !== 403) throw err;
        return await new Promise((resolve, reject) => {
            exigirAdmin(titulo, async () => {
                try { resolve(await fn()); }
                catch (e2) { reject(e2); }
            });
        });
    }
}

document.getElementById('form-admin-auth')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const senha  = document.getElementById('adm-senha').value;
    const erroEl = document.getElementById('adm-erro');
    erroEl.textContent = '';
    if (!senha) {
        erroEl.textContent = 'Informe a senha de administrador';
        return;
    }
    const stop = loading('Verificando senha…');
    try {
        await api.adminAutorizar(senha);
        toast('Autorização concedida', 'sucesso', 3000);
        modal.fechar('modal-admin-auth');
        const acao = acaoPendenteAdmin;
        acaoPendenteAdmin = null;
        if (acao) acao();
    } catch (err) {
        erroEl.textContent = err?.message || 'Falha na autorização';
    } finally { stop(); }
});

// --- Alterar a senha do admin ---
function abrirTrocarSenha() {
    document.getElementById('adm-ts-atual').value = '';
    document.getElementById('adm-ts-nova').value  = '';
    document.getElementById('adm-ts-conf').value  = '';
    document.getElementById('adm-ts-erro').textContent = '';
    modal.fechar('modal-admin-auth');
    modal.abrir('modal-admin-trocar-senha');
}
document.getElementById('adm-trocar-senha')?.addEventListener('click', (e) => {
    e.preventDefault();
    abrirTrocarSenha();
});
document.getElementById('adm-ts-atual')?.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') {
        e.preventDefault();
        document.getElementById('adm-ts-nova')?.focus();
    }
});
document.getElementById('adm-ts-nova')?.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') {
        e.preventDefault();
        document.getElementById('adm-ts-conf')?.focus();
    }
});

document.getElementById('form-admin-trocar-senha')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const atual = document.getElementById('adm-ts-atual').value;
    const nova  = document.getElementById('adm-ts-nova').value;
    const conf  = document.getElementById('adm-ts-conf').value;
    const erro  = document.getElementById('adm-ts-erro');
    erro.textContent = '';
    if (!atual || !nova) { erro.textContent = 'Preencha todos os campos';   return; }
    if (nova.length < 4) { erro.textContent = 'Nova senha precisa ter pelo menos 4 caracteres'; return; }
    if (nova !== conf)   { erro.textContent = 'Confirmação não bate com a nova senha'; return; }
    const stop = loading('Salvando nova senha…');
    try {
        await api.adminTrocarSenha(atual, nova, conf);
        toast('Senha de administrador alterada', 'sucesso', 4000);
        modal.fechar('modal-admin-trocar-senha');
    } catch (err) {
        erro.textContent = err?.message || 'Falha ao alterar senha';
    } finally { stop(); }
});

// ============== Configurações da integração (Ctrl+,) ==============
const CFG_CAMPOS = [
    'API_URL', 'API_TOKEN', 'PDV_ID', 'PDV_NOME', 'HTTP_TIMEOUT', 'SLIDES_INTERVALO_MS',
    'ENDPOINT_PRODUTOS', 'ENDPOINT_OPERADORES', 'ENDPOINT_OPERADOR_LOGIN',
    'ENDPOINT_VENDAS', 'ENDPOINT_CUPOM', 'ENDPOINT_COMANDAS', 'ENDPOINT_FECHAMENTOS',
    // v6 — banco compartilhado
    'PDV_ROLE', 'PDV_SERVIDOR_HOST', 'PDV_SERVIDOR_PORTA', 'PDV_SERVIDOR_BANCO',
    'PDV_SERVIDOR_USUARIO', 'PDV_SERVIDOR_SENHA', 'PDV_SERVIDOR_TIMEOUT',
];

function atualizarBlocoServidor() {
    const role = document.getElementById('cfg-PDV_ROLE')?.value || 'standalone';
    const bloco = document.getElementById('cfg-servidor-bloco');
    if (!bloco) return;
    // O bloco aparece tanto pra servidor (admin precisa confirmar credenciais
    // locais) quanto pra cliente (admin precisa apontar pro servidor remoto).
    bloco.hidden = (role === 'standalone');

    // Em modo "servidor", o host é SEMPRE o MariaDB local desta máquina —
    // se o admin deixou um IP de outro PDV (porque configurou como cliente
    // antes), o sistema tentaria conectar fora e dispararia RuntimeException
    // no bootstrap. Sobrescrevemos pra 127.0.0.1 e bloqueamos a edição.
    const hostEl = document.getElementById('cfg-PDV_SERVIDOR_HOST');
    if (hostEl) {
        if (role === 'servidor') {
            hostEl.value = '127.0.0.1';
            hostEl.readOnly = true;
            hostEl.title = 'Em modo servidor, o host é sempre o MariaDB local (127.0.0.1).';
        } else {
            hostEl.readOnly = false;
            hostEl.title = '';
        }
    }
}

function renderEstadoBanco(modo, driver, erroConexao) {
    const el = document.getElementById('cfg-db-estado');
    if (!el) return;
    const mapaModo = {
        standalone:      { txt: 'banco local',           cls: 'ok'  },
        servidor:        { txt: 'servidor — MariaDB ok', cls: 'ok'  },
        cliente_online:  { txt: 'cliente — MariaDB ok',  cls: 'ok'  },
        cliente_offline: { txt: 'cliente OFFLINE',       cls: 'erro'},
    };
    const info = mapaModo[modo] || { txt: modo || 'desconhecido', cls: 'ok' };
    el.textContent = info.txt;
    el.className = 'db-estado ' + info.cls;
    if (erroConexao) el.title = erroConexao;
}

async function abrirConfigIntegracao() {
    const stop = loading('Carregando configurações…');
    try {
        const r = await chamarComoAdmin('Configurações da integração',
            () => api.configListar());
        const valores = r.config || {};
        CFG_CAMPOS.forEach(k => {
            const el = document.getElementById('cfg-' + k);
            if (el) el.value = valores[k] ?? '';
        });
        // Reflete o estado atual do banco (modo + última falha) na header do bloco.
        renderEstadoBanco(valores.__db_modo, valores.__db_driver, valores.__db_erro_conexao);
        atualizarBlocoServidor();
        document.getElementById('cfg-msg').textContent = '';
        document.getElementById('cfg-db-msg').textContent = '';
        // Reseta o painel de sync (cada vez que o modal abre, começa do zero).
        resetarSyncPainel?.();
        modal.abrir('modal-config-integracao');
    } catch (err) {
        toast('Falha ao carregar configurações: ' + (err?.message || ''), 'erro', 6000);
    } finally { stop(); }
}

function coletarConfig() {
    const dados = {};
    CFG_CAMPOS.forEach(k => {
        const el = document.getElementById('cfg-' + k);
        if (el) dados[k] = el.value;
    });
    return dados;
}

document.getElementById('form-config-integracao')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const msg = document.getElementById('cfg-msg');
    msg.textContent = '';
    const stop = loading('Salvando configurações…');
    try {
        const r = await chamarComoAdmin('Salvar configurações',
            () => api.configSalvar(coletarConfig()));
        toast(`Configurações salvas (${(r.alteradas || []).length} campo(s))`, 'sucesso', 4500);
        // Não fecha o modal — deixa o operador continuar pra sincronizar
        // logo em seguida sem precisar reabrir.
        window.__pdvSync?.atualizar?.();
    } catch (err) {
        msg.textContent = err?.message || 'Falha ao salvar';
    } finally { stop(); }
});

// Mostrar/ocultar bloco de servidor conforme o papel selecionado.
document.getElementById('cfg-PDV_ROLE')?.addEventListener('change', atualizarBlocoServidor);

// Testar conexão com o MariaDB do PDV servidor (mensagens detalhadas vêm
// de /api/config_testar_db.php — classifica connection refused, access
// denied, unknown database, driver ausente etc.).
document.getElementById('cfg-testar-db')?.addEventListener('click', async () => {
    const msg = document.getElementById('cfg-db-msg');
    msg.textContent = '';
    msg.className = 'db-mensagem';
    const stop = loading('Testando conexão com o banco do servidor…');
    try {
        const dados = coletarConfig();
        const r = await chamarComoAdmin('Testar banco do servidor',
            () => api.configTestarDb({
                PDV_SERVIDOR_HOST:    dados.PDV_SERVIDOR_HOST,
                PDV_SERVIDOR_PORTA:   dados.PDV_SERVIDOR_PORTA,
                PDV_SERVIDOR_BANCO:   dados.PDV_SERVIDOR_BANCO,
                PDV_SERVIDOR_USUARIO: dados.PDV_SERVIDOR_USUARIO,
                PDV_SERVIDOR_SENHA:   dados.PDV_SERVIDOR_SENHA,
                PDV_SERVIDOR_TIMEOUT: dados.PDV_SERVIDOR_TIMEOUT,
            }));
        msg.textContent = r?.mensagem || 'Conexão OK';
        msg.className = 'db-mensagem ok';
        toast(r?.mensagem || 'Banco respondeu OK', 'sucesso', 5000);
    } catch (err) {
        msg.textContent = err?.message || 'Falha ao conectar';
        msg.className = 'db-mensagem erro';
        toast('Falha ao conectar ao banco: ' + (err?.message || ''), 'erro', 8000);
    } finally { stop(); }
});

document.getElementById('cfg-testar')?.addEventListener('click', async () => {
    const msg = document.getElementById('cfg-msg');
    msg.textContent = '';
    const stop = loading('Testando conexão com o ERP…');
    try {
        const dados = coletarConfig();
        await chamarComoAdmin('Testar conexão',
            () => api.configTestar({
                API_URL:   dados.API_URL,
                API_TOKEN: dados.API_TOKEN,
                PDV_NOME:  dados.PDV_NOME,
            }));
        toast('Conexão OK com o ERP', 'sucesso', 4000);
    } catch (err) {
        toast('Falha na conexão: ' + (err?.message || ''), 'erro', 6000);
    } finally { stop(); }
});

// ============== Sincronização sequencial (dentro do modal de config) ==============
// Botões "Operadores → Produtos → Comandas". Cada um chama um endpoint
// e libera o próximo só depois do sucesso. Permite popular o PDV pré-login
// quando ele acabou de ser configurado pra um novo ERP.
const SYNC_PASSOS = [
    { id: 'sync-operadores', api: 'operadoresSync', rotulo: 'Operadores' },
    { id: 'sync-produtos',   api: 'cargaProdutos',  rotulo: 'Produtos'   },
    { id: 'sync-comandas',   api: 'comandasSync',   rotulo: 'Comandas'   },
];

function resetarSyncPainel() {
    SYNC_PASSOS.forEach((p, idx) => {
        const btn = document.getElementById(p.id);
        const sta = document.getElementById(p.id + '-status');
        if (btn) btn.disabled = (idx !== 0); // só o primeiro começa habilitado
        if (sta) { sta.textContent = ''; sta.className = 'sync-status'; }
    });
}

async function executarSync(idx) {
    const passo = SYNC_PASSOS[idx];
    const btn = document.getElementById(passo.id);
    const sta = document.getElementById(passo.id + '-status');
    if (!btn || !sta) return;
    btn.disabled = true;
    sta.textContent = 'Sincronizando…';
    sta.className = 'sync-status andamento';
    try {
        const r = await chamarComoAdmin(`Sincronizar ${passo.rotulo}`,
            () => api[passo.api]());
        // Cada Service retorna um `mensagem` legível (ex.: "Operadores:
        // 12 novo(s), 3 atualizado(s)"). Caímos pra um genérico se ausente.
        sta.textContent = r?.mensagem || 'OK';
        sta.className = 'sync-status ok';
        // Carga de produtos por este painel também precisa reprecificar o
        // cupom aberto (mesmo efeito do Ctrl+U). Só existe em modo app.
        if (passo.api === 'cargaProdutos') await window.__pdvReprecificar?.();
        // Libera o próximo passo.
        const prox = SYNC_PASSOS[idx + 1];
        if (prox) {
            const btnProx = document.getElementById(prox.id);
            if (btnProx) btnProx.disabled = false;
        } else {
            toast('Sincronização inicial concluída', 'sucesso', 5000);
        }
    } catch (err) {
        sta.textContent = 'Falha: ' + (err?.message || 'erro');
        sta.className = 'sync-status erro';
        btn.disabled = false; // permite retry
    }
}

SYNC_PASSOS.forEach((p, idx) => {
    document.getElementById(p.id)?.addEventListener('click', () => executarSync(idx));
});

// ============================================================
// APP — caixa aberto (frente de caixa)
// ============================================================
if (!emSplash) {

    // ⎋ no topbar = Sair completo (= F12). Reaproveita o fluxo do fechamento de
    // caixa, garantindo que a sessão é encerrada e que a próxima abertura volta
    // a pedir o saldo inicial.
    document.getElementById('btn-sair')?.addEventListener('click', (e) => {
        e.preventDefault();
        abrirFechamento();
    });
    // O 👤 abre o cadastro — se o operador atual não for admin, exigirAdmin()
    // pede credenciais antes de carregar a lista (qualquer outro endpoint
    // de operadores também passa pelo backend que valida elevação).
    document.getElementById('btn-operadores')?.addEventListener('click', () => {
        exigirAdmin('Cadastro de operadores', abrirOperadores);
    });

    // Reiniciar caixa (troca de operador) — mantém a sessão de caixa aberta
    document.getElementById('btn-reiniciar')?.addEventListener('click', (e) => {
        e.preventDefault();
        reiniciarCaixa();
    });

    async function reiniciarCaixa() {
        if (!carrinho.vazio()) {
            const ok = await confirmar({
                titulo:   'Reiniciar caixa?',
                mensagem: 'Há itens no carrinho. Reiniciar agora cancelará a venda atual.',
                confirmar:'Reiniciar mesmo assim',
                perigoso: true,
            });
            if (!ok) return;
            carrinho.limpar();
        }
        const stop = loading('Reiniciando caixa…');
        try { await api.logout(); } catch {}
        // Sessão de caixa NÃO é fechada — só a sessão do operador.
        // Próximo login retoma direto na tela de venda.
        setTimeout(() => window.location.reload(), 200);
        // stop() é chamado apenas se a navegação demorar; não há finally porque
        // o reload descarta o contexto.
        void stop;
    }

    // ---------- Indicador de sincronização (online/offline + pendentes) ----------
    const syncEl       = document.getElementById('sync-status');
    const syncLabelEl  = document.getElementById('sync-label');
    const syncBadgeEl  = document.getElementById('sync-pendentes');
    let syncEstado     = { online: null, pendentes: 0, rejeitadas: 0, pausa: null };
    let syncEnviando   = false;

    function pintarSync({ online, pendentes }) {
        if (!syncEl) return;
        syncEl.classList.toggle('online',  !!online);
        syncEl.classList.toggle('offline', online === false);
        const label = online ? 'Online' : (online === false ? 'Offline' : 'Verificando…');
        syncLabelEl.textContent = pendentes > 0 ? `${label} • ${pendentes} pend.` : label;
        if (pendentes > 0) {
            syncBadgeEl.hidden = false;
            syncBadgeEl.textContent = pendentes;
        } else {
            syncBadgeEl.hidden = true;
        }
        syncEl.title = pendentes > 0
            ? `${pendentes} venda(s) pendente(s) — clique para reenviar agora`
            : (online ? 'Conectado ao ERP' : 'Sem conexão com o ERP');
    }

    // ---------- Banner de fila do ERP: pausada e/ou com vendas rejeitadas ----------
    // Duas condições distintas, um banner só (espaço na topbar é escasso). A
    // pausa vence a rejeição na cor porque é a que trava TUDO: com a fila
    // pausada nenhuma venda sai, mesmo as que não têm problema nenhum.
    const erpBannerEl    = document.getElementById('erp-banner');
    const erpBannerTexto = erpBannerEl?.querySelector('.db-banner-texto');

    function pintarErp({ pausa, rejeitadas }) {
        if (!erpBannerEl) return;
        if (pausa) {
            erpBannerEl.hidden = false;
            erpBannerEl.classList.remove('aviso');
            erpBannerTexto.textContent = 'Envio ao ERP pausado — clique';
            erpBannerEl.title = pausa.motivo || 'Envio ao ERP pausado por erro de configuração';
            return;
        }
        if (rejeitadas > 0) {
            erpBannerEl.hidden = false;
            erpBannerEl.classList.add('aviso');
            erpBannerTexto.textContent = `${rejeitadas} venda(s) não aceita(s) pelo ERP — clique`;
            erpBannerEl.title = 'O ERP recusou o conteúdo dessas vendas. Clique para ver o motivo e reenviar.';
            return;
        }
        erpBannerEl.hidden = true;
    }

    async function atualizarSync() {
        if (syncEnviando) return;
        try {
            const r = await api.syncStatus();
            syncEstado = {
                online:     !!r.online,
                pendentes:  r.pendentes || 0,
                rejeitadas: r.rejeitadas || 0,
                pausa:      r.pausa || null,
            };
            pintarSync(syncEstado);
            pintarErp(syncEstado);
        } catch {
            // O endpoint local caiu: a única coisa que sabemos é que não há
            // status novo. Preserva pendentes/rejeitadas/pausa em vez de zerar —
            // apagar o banner aqui faria parecer que o problema se resolveu.
            syncEstado = { ...syncEstado, online: false };
            pintarSync(syncEstado);
        }
    }

    erpBannerEl?.addEventListener('click', () => abrirRejeitadas());

    async function reenviarPendentes() {
        if (syncEnviando) return;
        // Fila pausada: reenviar produziria N vezes o mesmo erro de ambiente.
        // Manda o operador pro lugar onde o motivo está escrito.
        if (syncEstado.pausa) {
            toast('Envio pausado: ' + (syncEstado.pausa.motivo || 'erro de configuração'), 'aviso', 8000);
            return abrirRejeitadas();
        }
        if (syncEstado.pendentes === 0) {
            if (syncEstado.rejeitadas > 0) return abrirRejeitadas();
            return toast(syncEstado.online ? 'Nada pendente.' : 'Sem conexão com o ERP.', 'aviso');
        }
        if (!syncEstado.online) {
            return toast('Sem conexão com o ERP — tentaremos novamente quando voltar.', 'aviso');
        }
        syncEnviando = true;
        syncEl?.classList.add('enviando');
        syncLabelEl.textContent = 'Reenviando…';
        try {
            // Reenvia vendas E fechamentos pendentes em paralelo — cada
            // endpoint trata sua própria fila.
            const [vendas, fechamentos] = await Promise.allSettled([
                api.syncVendas(),
                api.syncFechamentos(),
            ]);
            const partes = [];
            if (vendas.status === 'fulfilled')     partes.push(vendas.value.mensagem || 'vendas ok');
            else                                   partes.push('vendas: falha');
            if (fechamentos.status === 'fulfilled') partes.push(fechamentos.value.mensagem || 'fechamentos ok');
            else                                    partes.push('fechamentos: falha');
            const houveFalha = [vendas, fechamentos].some(x => x.status === 'rejected'
                || (x.value && (x.value.falhas ?? 0) > 0));
            toast(partes.join(' | '), houveFalha ? 'aviso' : 'sucesso', 6000);
        } catch (err) {
            toast('Falha no reenvio: ' + err.message, 'erro', 6000);
        } finally {
            syncEnviando = false;
            syncEl?.classList.remove('enviando');
            atualizarSync();
        }
    }

    // ---------- Tela de vendas rejeitadas (Ctrl+J / banner / menu) ----------
    // Rejeição é o ÚNICO desfecho terminal do envio ao ERP: a venda sai da fila
    // automática e só volta por ação de gente. Sem esta tela ela ficaria presa
    // para sempre, com o ERP sem a venda e o fechamento de caixa contando ela.
    let rejeitadasCarregando = false;

    async function abrirRejeitadas() {
        modal.abrir('modal-rejeitadas');
        await carregarRejeitadas();
    }

    async function carregarRejeitadas() {
        if (rejeitadasCarregando) return;
        rejeitadasCarregando = true;

        const resumoEl = document.getElementById('rj-resumo');
        const listaEl  = document.getElementById('rj-lista');
        const todasEl  = document.getElementById('rj-todas');
        const pausaEl  = document.getElementById('rj-pausa');
        if (!resumoEl || !listaEl) { rejeitadasCarregando = false; return; }

        resumoEl.textContent = 'Carregando…';
        listaEl.innerHTML = '';
        todasEl.disabled = true;

        try {
            const r = await api.vendasRejeitadas();
            const lista = Array.isArray(r.rejeitadas) ? r.rejeitadas : [];

            // Pausa aparece mesmo com a lista vazia: é justamente o caso em que
            // nada foi rejeitado e nada está sendo enviado.
            if (r.pausa) {
                pausaEl.hidden = false;
                document.getElementById('rj-pausa-motivo').textContent = r.pausa.motivo || '';
            } else {
                pausaEl.hidden = true;
            }

            if (lista.length === 0) {
                resumoEl.textContent = r.pausa
                    ? 'Nenhuma venda rejeitada — a fila está parada por configuração, não por venda inválida.'
                    : 'Nenhuma venda rejeitada. Tudo que saiu do caixa foi aceito pelo ERP.';
                todasEl.disabled = true;
                // Mantém o estado da topbar coerente com o que a tela mostra.
                syncEstado = { ...syncEstado, rejeitadas: 0, pausa: r.pausa || null };
                pintarErp(syncEstado);
                return;
            }

            const total = lista.reduce((s, v) => s + (Number(v.valor_total) || 0), 0);
            resumoEl.textContent =
                `${lista.length} venda(s) recusada(s) pelo ERP, somando ${fmt.moeda(total)}. `
                + 'O dinheiro já entrou no caixa — falta o pedido no ERP.';

            listaEl.innerHTML = lista.map(v => `
                <tr>
                    <td class="rj-id">#${escapar(v.id)}</td>
                    <td>${escapar(v.pdv_id ?? '—')}</td>
                    <td class="rj-data">${escapar(dataCurta(v.criado_em))}</td>
                    <td class="num">${fmt.moeda(v.valor_total)}</td>
                    <td class="num">${escapar(v.tentativas_envio ?? 0)}</td>
                    <td class="rj-erro" title="${escapar(v.ultimo_erro ?? '')}">${escapar(v.ultimo_erro ?? '—')}</td>
                    <td><button type="button" class="btn-secundario rj-reenviar"
                                data-venda="${escapar(v.id)}">Reenviar</button></td>
                </tr>
            `).join('');

            listaEl.querySelectorAll('.rj-reenviar').forEach(btn => {
                btn.addEventListener('click', () => reenviarRejeitada(Number(btn.dataset.venda), btn));
            });
            todasEl.disabled = false;

            syncEstado = { ...syncEstado, rejeitadas: lista.length, pausa: r.pausa || null };
            pintarErp(syncEstado);
        } catch (err) {
            resumoEl.textContent = 'Falha ao consultar as vendas rejeitadas: ' + (err?.message || '');
        } finally {
            rejeitadasCarregando = false;
        }
    }

    // Data no formato do banco (YYYY-MM-DD HH:MM:SS) → DD/MM HH:MM.
    // Recorta a string em vez de usar Date(): o valor não tem timezone e o
    // parse do formato separado por espaço é definido por implementação, então
    // a hora exibida ficaria à mercê do navegador. Recortar não tem esse risco.
    function dataCurta(valor) {
        const m = String(valor ?? '').match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/);
        return m ? `${m[3]}/${m[2]} ${m[4]}:${m[5]}` : (valor || '—');
    }

    // O loading vive DENTRO da tentativa, não em volta dela: quando a elevação
    // de admin expirou, chamarComoAdmin abre o modal de senha entre as duas
    // tentativas — e o overlay de loading tem z-index 300 contra 100 dos modais,
    // então soterraria o campo de senha e deixaria o operador olhando um
    // spinner eterno.
    function comLoading(mensagem, fn) {
        return () => {
            const stop = loading(mensagem);
            return Promise.resolve(fn()).finally(stop);
        };
    }

    async function reenviarRejeitada(vendaId, btn) {
        if (!(vendaId > 0)) return;
        btn.disabled = true;
        try {
            const r = await chamarComoAdmin(
                'Reenviar venda ao ERP',
                comLoading(`Reenviando a venda #${vendaId} ao ERP…`,
                           () => api.vendaReenfileirar(vendaId))
            );
            toast(r.mensagem || 'Venda devolvida à fila.', r.enviada ? 'sucesso' : 'aviso', 7000);
            await carregarRejeitadas();
            atualizarSync();
        } catch (err) {
            toast('Falha ao reenviar: ' + (err?.message || ''), 'erro', 7000);
            btn.disabled = false;
        }
    }

    document.getElementById('rj-atualizar')?.addEventListener('click', carregarRejeitadas);

    document.getElementById('rj-todas')?.addEventListener('click', async () => {
        const ok = await confirmar({
            titulo:    'Reenviar todas as vendas rejeitadas?',
            mensagem:  'Cada venda volta para a fila e o envio é tentado na hora. '
                     + 'Se a causa da recusa não foi corrigida no ERP, elas serão recusadas de novo.',
            confirmar: 'Reenviar todas',
        });
        if (!ok) return;

        try {
            const r = await chamarComoAdmin(
                'Reenviar vendas ao ERP',
                comLoading('Reenviando vendas rejeitadas…', () => api.vendasReenfileirarTodas())
            );
            toast(r.mensagem || 'Vendas devolvidas à fila.', (r.falhas ?? 0) > 0 ? 'aviso' : 'sucesso', 7000);
            await carregarRejeitadas();
            atualizarSync();
        } catch (err) {
            toast('Falha ao reenviar: ' + (err?.message || ''), 'erro', 7000);
        }
    });

    syncEl?.addEventListener('click', reenviarPendentes);
    atualizarSync();
    setInterval(atualizarSync, 15000);

    // ===== Banner de estado do banco compartilhado (v6) =====
    // Polling separado pra detectar quando o PDV cliente perdeu o servidor.
    // Clicar no banner abre o modal de configuração no bloco correspondente.
    const dbBannerEl = document.getElementById('db-banner');
    const dbBannerTexto = dbBannerEl?.querySelector('.db-banner-texto');

    async function atualizarEstadoBanco() {
        if (!dbBannerEl) return;
        try {
            const e = await api.dbEstado();
            if (e.modo === 'cliente_offline') {
                dbBannerEl.hidden = false;
                dbBannerEl.classList.remove('aviso');
                dbBannerEl.classList.add('erro');
                dbBannerTexto.textContent = `PDV servidor ${e.servidor?.host || ''} offline`;
                dbBannerEl.title = e.detalhe || e.erro || 'Sem conexão com o PDV servidor';
            } else {
                // Online — mas pode ter pendências do outage anterior.
                try {
                    const off = await api.syncOfflineStatus();
                    if ((off.pendentes || 0) > 0) {
                        dbBannerEl.hidden = false;
                        dbBannerEl.classList.remove('erro');
                        dbBannerEl.classList.add('aviso');
                        dbBannerTexto.textContent = `${off.pendentes} venda(s) offline a sincronizar — clique`;
                        dbBannerEl.title = 'Clique para enviar as vendas feitas durante o outage para o PDV servidor.';
                        dbBannerEl.dataset.acao = 'drenar';
                    } else {
                        dbBannerEl.hidden = true;
                        dbBannerEl.dataset.acao = '';
                    }
                } catch {
                    dbBannerEl.hidden = true;
                }
            }
        } catch {
            // Se o próprio endpoint falha (improvável: ele só lê estado), não
            // tocamos no banner — evita "piscar" desnecessariamente.
        }
    }

    dbBannerEl?.addEventListener('click', async () => {
        // Em modo offline: abrir config pra admin trocar IP/papel.
        // Em modo online com pendentes: drenar vendas locais pro servidor.
        if (dbBannerEl.dataset.acao === 'drenar') {
            const stop = loading('Sincronizando vendas offline com o servidor…');
            try {
                const r = await api.syncOfflineDrenar();
                toast(r.mensagem || 'Vendas sincronizadas', r.falhas ? 'aviso' : 'sucesso', 6000);
                atualizarEstadoBanco();
            } catch (err) {
                toast('Falha ao sincronizar offline: ' + (err?.message || ''), 'erro', 7000);
            } finally { stop(); }
            return;
        }
        abrirConfigIntegracao?.();
    });

    atualizarEstadoBanco();
    setInterval(atualizarEstadoBanco, 20000);
    window.addEventListener('online',  atualizarSync);
    window.addEventListener('offline', () => pintarSync({ online: false, pendentes: syncEstado.pendentes }));
    window.__pdvSync = { atualizar: atualizarSync };

    // ---------- Operadores (admin) ----------
    // O gate de perfil saiu daqui: exigirAdmin() roda no caller (botão 👤,
    // Ctrl+O) e o backend revalida a elevação a cada request. Quem cai
    // direto aqui já tem autorização ativa.
    function abrirOperadores() {
        carregarOperadores();
        const f = document.getElementById('op-form');
        if (f) f.hidden = true;
        modal.abrir('modal-operadores');
    }

    async function carregarOperadores() {
        try {
            const r = await chamarComoAdmin('Listar operadores', () => api.operadoresListar());
            const tbody = document.getElementById('op-tabela-body');
            tbody.innerHTML = r.operadores.map(o => `
                <tr data-id="${o.id}">
                    <td>${escapar(o.usuario)}</td>
                    <td>${escapar(o.nome)}</td>
                    <td>${o.perfil === 'admin' ? '<span class="tag admin">admin</span>' : '<span class="tag">operador</span>'}</td>
                    <td>${Number(o.ativo) ? '<span class="tag ok">ativo</span>' : '<span class="tag off">inativo</span>'}</td>
                    <td class="acoes">
                        <button class="btn-mini" data-acao="editar">editar</button>
                        ${Number(o.ativo) ? '<button class="btn-mini danger" data-acao="desativar">desativar</button>' : ''}
                    </td>
                </tr>`).join('');

            tbody.querySelectorAll('button[data-acao]').forEach(btn => {
                btn.addEventListener('click', () => {
                    const id = Number(btn.closest('tr').dataset.id);
                    const op = r.operadores.find(o => Number(o.id) === id);
                    if (btn.dataset.acao === 'editar') abrirFormOperador(op);
                    if (btn.dataset.acao === 'desativar') desativarOperador(id);
                });
            });
        } catch (err) {
            toast('Erro: ' + err.message, 'erro');
        }
    }

    document.getElementById('op-novo')?.addEventListener('click', () => abrirFormOperador(null));

    let sincronizandoOperadores = false;
    async function sincronizarOperadores() {
        if (sincronizandoOperadores) {
            toast('Sincronização já em andamento…', 'aviso');
            return;
        }
        sincronizandoOperadores = true;
        const btn = document.getElementById('op-sync');
        const txtOriginal = btn?.textContent;
        if (btn) { btn.disabled = true; btn.textContent = 'Sincronizando…'; }
        // Overlay de loading garante feedback mesmo quando o atalho é
        // disparado sem o modal aberto (botão op-sync fica invisível).
        const stop = loading('Sincronizando operadores com o ERP…');
        try {
            const r = await chamarComoAdmin('Sincronizar operadores',
                () => api.operadoresSync());
            toast(r.mensagem || 'Sincronização concluída', 'sucesso', 5000);
            const md = document.getElementById('modal-operadores');
            if (md && !md.hidden) carregarOperadores();
        } catch (err) {
            const detalhe = err?.message || 'erro desconhecido';
            toast('Falha na sincronização: ' + detalhe, 'erro', 7000);
            console.error('[sincronizarOperadores] falha', err);
        } finally {
            if (btn) { btn.disabled = false; btn.textContent = txtOriginal; }
            sincronizandoOperadores = false;
            stop();
        }
    }
    document.getElementById('op-sync')?.addEventListener('click', sincronizarOperadores);
    document.getElementById('op-cancelar')?.addEventListener('click', () => {
        document.getElementById('op-form').hidden = true;
    });

    function abrirFormOperador(op) {
        const form = document.getElementById('op-form');
        form.hidden = false;
        document.getElementById('op-form-titulo').textContent = op ? `Editar: ${op.nome}` : 'Novo operador';
        document.getElementById('op-id').value      = op?.id   ?? '';
        document.getElementById('op-usuario').value = op?.usuario ?? '';
        document.getElementById('op-nome').value    = op?.nome    ?? '';
        document.getElementById('op-perfil').value  = op?.perfil  ?? 'operador';
        document.getElementById('op-senha').value   = '';
        document.getElementById('op-ativo').checked = op ? !!Number(op.ativo) : true;
        document.getElementById('op-senha-hint').textContent = op
            ? '(deixe em branco para manter a senha atual)'
            : '(mínimo 4 caracteres)';
        document.getElementById('op-msg').textContent = '';
        document.getElementById('op-usuario').focus();
    }

    document.getElementById('op-form')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const dados = {
            id:      document.getElementById('op-id').value || null,
            usuario: document.getElementById('op-usuario').value.trim(),
            nome:    document.getElementById('op-nome').value.trim(),
            perfil:  document.getElementById('op-perfil').value,
            senha:   document.getElementById('op-senha').value,
            ativo:   document.getElementById('op-ativo').checked,
        };
        try {
            await chamarComoAdmin('Salvar operador', () => api.operadorSalvar(dados));
            toast('Operador salvo', 'sucesso');
            document.getElementById('op-form').hidden = true;
            carregarOperadores();
        } catch (err) {
            document.getElementById('op-msg').textContent = err.message;
        }
    });

    async function desativarOperador(id) {
        const ok = await confirmar({
            titulo:    'Desativar operador?',
            mensagem:  'Ele não poderá mais fazer login no PDV.',
            confirmar: 'Desativar',
            perigoso:  true,
        });
        if (!ok) return;
        try {
            await chamarComoAdmin('Desativar operador', () => api.operadorExcluir(id));
            toast('Operador desativado', 'sucesso');
            carregarOperadores();
        } catch (err) {
            toast(err.message, 'erro');
        }
    }

    // ---------- Frente de caixa ----------
    let ultimaVendaId = null;
    let qtdPendente  = null;   // multiplicador armado por "*2" — vale no próximo produto

    const buscaInput = document.getElementById('busca-produto');
    const qtdInput   = document.getElementById('qtd');

    const PLACEHOLDER_PADRAO = 'Bipe o produto ou digite o código + ENTER  ·  para multiplicar: digite *2 e bipe o produto';

    function pintarQtdPendente() {
        // Recompõe o rótulo do campo com o badge de quantidade armada e
        // realça/orienta o input quando há multiplicador pendente.
        const label = document.querySelector('.entrada-campo > label');
        if (label) {
            let html = 'Código do produto';
            if (qtdPendente != null) {
                html += ` <span class="badge-qtd">× ${escapar(fmt.qtd(qtdPendente))}</span>`;
            }
            label.innerHTML = html;
        }
        if (buscaInput) {
            buscaInput.classList.toggle('modo-qtd', qtdPendente != null);
            buscaInput.placeholder = qtdPendente != null
                ? `× ${fmt.qtd(qtdPendente)} — bipe ou digite o produto para multiplicar`
                : PLACEHOLDER_PADRAO;
        }
    }

    buscaInput?.addEventListener('keydown', async (e) => {
        if (e.key !== 'Enter') return;
        e.preventDefault();
        let valor = buscaInput.value.trim();
        if (!valor) return;

        // (Multiplicador armado) "*2", "2*", "x2" SOZINHO — sem código — arma a
        // quantidade do PRÓXIMO produto. Feito pro leitor de código de barras:
        // o leitor manda o código + Enter, então a quantidade tem que vir ANTES
        // ("*2" [Enter] → bipe o produto → entra ×2). Sem armar, entra ×1.
        // "*" ou "*0" sozinho cancela e volta pra ×1.
        const mArma = valor.match(/^[*xX]\s*([\d.,]*)$/) || valor.match(/^([\d.,]+)\s*[*xX]$/);
        if (mArma) {
            const n = parseNumBR(mArma[1] || '');
            qtdPendente = (n && n > 0) ? n : null;
            pintarQtdPendente();
            if (qtdPendente != null) {
                toast(`Multiplicador ×${fmt.qtd(qtdPendente)} — bipe o produto`, 'aviso', 2500);
            }
            buscaInput.value = '';
            buscaInput.focus();
            return;
        }

        // Aceita "quantidade*código" (ou "x") — ex.: 3*1001, 2,5x1008. Sem o
        // separador, usa o campo oculto #qtd (padrão 1).
        let qtd = Number(qtdInput.value) || 1;
        const mQtd = valor.match(/^([\d.,]+)\s*[*xX]\s*(.+)$/);
        if (mQtd) {
            qtd  = parseNumBR(mQtd[1]) || 1;
            valor = mQtd[2].trim();
        }
        // Multiplicador armado por "*2" vence o padrão/campo oculto.
        if (qtdPendente != null) qtd = qtdPendente;

        try {
            const r = await api.buscarProduto(valor);
            carrinho.adicionar(r.produto, qtd);
            qtdPendente = null;          // consome o multiplicador armado
            buscaInput.value = '';
            qtdInput.value = 1;
            pintarQtdPendente();         // limpa badge/realce do multiplicador
            buscaInput.focus();
        } catch (err) {
            toast(err.message, 'erro');
            buscaInput.select();
        }
    });

    // ============================================================
    // MENU DE FUNÇÕES (F2) — overlay compartilhado do novo layout.
    // Cada item chama uma função JÁ existente da frente de caixa.
    // Os botões de atalho rápido (coluna esquerda) e o botão de
    // pagamento também usam data-menu, então um único dispatcher trata
    // todos eles.
    // ============================================================
    const modalMenu = document.getElementById('modal-menu');
    function menuAberto() { return modalMenu && !modalMenu.hidden; }
    function abrirMenu()  { if (!modalMenu) return; modal.fecharTodos(); modalMenu.hidden = false; }
    function fecharMenu() { if (modalMenu) modalMenu.hidden = true; }
    function toggleMenu() { menuAberto() ? fecharMenu() : abrirMenu(); }
    document.getElementById('btn-menu')?.addEventListener('click', (e) => {
        e.preventDefault();
        e.stopPropagation();
        toggleMenu();
    });

    // ----- Identificar cliente (CPF) — client-side (o backend ainda não
    // persiste CPF na venda; mostramos no cabeçalho do cupom). -----
    let cpfCliente = null;
    function pintarCpf() {
        const el = document.getElementById('cupom-cpf');
        if (el) el.textContent = cpfCliente || 'Não informado';
    }
    function abrirCpf() {
        const i = document.getElementById('cpf-input');
        if (i) i.value = cpfCliente || '';
        modal.abrir('modal-cpf');
    }
    document.getElementById('cpf-confirmar')?.addEventListener('click', () => {
        const v = document.getElementById('cpf-input').value.trim();
        cpfCliente = v || null;
        pintarCpf();
        modal.fechar('modal-cpf');
        buscaInput?.focus();
        if (v) toast('Cliente identificado: ' + v, 'sucesso');
    });
    document.getElementById('cpf-sem')?.addEventListener('click', () => {
        cpfCliente = null;
        pintarCpf();
        modal.fechar('modal-cpf');
        buscaInput?.focus();
    });
    document.getElementById('cpf-input')?.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            document.getElementById('cpf-confirmar').click();
        }
    });

    // ----- Último cupom / reimpressão (snapshot da última venda) -----
    let ultimaVendaSnap = null;
    function abrirUltimoCupom() {
        const box = document.getElementById('ultimo-conteudo');
        if (!box) return;
        if (!ultimaVendaSnap) {
            box.innerHTML = '<p class="ultimo-vazio">Nenhuma venda finalizada nesta sessão.</p>';
        } else {
            const linhas = ultimaVendaSnap.itens.map(i =>
                `<div class="ultimo-linha"><span>${escapar(i.descricao)}</span><span>${fmt.moeda(i.subtotal)}</span></div>`
            ).join('');
            box.innerHTML = `
                <div class="ultimo-recibo">
                    ${linhas}
                    <div class="ultimo-total"><span>TOTAL</span><span>${fmt.moeda(ultimaVendaSnap.total)}</span></div>
                </div>
                <button type="button" class="btn-primario grande" id="btn-reimprimir-cupom">Reimprimir cupom</button>`;
            box.querySelector('#btn-reimprimir-cupom')?.addEventListener('click', () => {
                modal.fechar('modal-ultimo');
                transmitirCupom();
            });
        }
        modal.abrir('modal-ultimo');
    }

    // ----- Relatório de vendas da sessão -----
    async function abrirRelatorio() {
        const stop = loading('Carregando relatório da sessão…');
        try {
            const r = await api.caixaStatus();
            const t = r.totais || {};
            toast(
                `Vendas: ${fmt.moeda(t.vendas_total || 0)} · ` +
                `Reforços: ${fmt.moeda(t.reforco || 0)} · ` +
                `Sangrias: ${fmt.moeda(t.sangria || 0)}`,
                'sucesso', 7000);
        } catch (err) {
            toast('Falha ao carregar relatório: ' + err.message, 'erro', 6000);
        } finally { stop(); }
    }

    // Dispatcher único para todos os [data-menu].
    const MENU_ACOES = {
        'abrir-caixa':       () => toast('O caixa já está aberto.', 'aviso'),
        'fechar-caixa':      () => abrirFechamento(),
        'pagamento':         () => abrirPagamento(),
        'consulta':          () => abrirConsulta(),
        'consultar-produto': () => abrirConsulta(),
        'atualizar-precos':  () => atualizarPrecos(),
        'vendas-rejeitadas': () => abrirRejeitadas(),
        'cancelar-item':     () => cancelarItem(),
        'cancelar-cupom':    () => cancelarVenda(),
        'sangria':           () => abrirMovimento('sangria'),
        'suprimento':        () => abrirMovimento('reforco'),
        'cpf':               () => abrirCpf(),
        'ultimo-cupom':      () => abrirUltimoCupom(),
        'reimprimir':        () => transmitirCupom(),
        'calculadora':       () => { modal.abrir('modal-calc'); calcReset(); },
        'desconto':          () => modal.abrir('modal-desconto'),
        'troca':             () => toast('Troca / devolução — procure o supervisor.', 'aviso'),
        'relatorio':         () => abrirRelatorio(),
        'gaveta':            () => toast('Gaveta aberta.', 'sucesso'),
        'atalhos':           () => abrirAjuda(),
        'operadores':        () => exigirAdmin('Cadastro de operadores', abrirOperadores),
        'config':            () => exigirAdmin('Configurações da integração', abrirConfigIntegracao),
        'reiniciar-caixa':   () => reiniciarCaixa(),
        'sistema':           () => modal.abrir('modal-sistema'),
    };
    function dispatchMenu(key) {
        fecharMenu();
        MENU_ACOES[key]?.();
    }
    document.querySelectorAll('[data-menu]').forEach(btn => {
        btn.addEventListener('click', (e) => {
            e.preventDefault();
            dispatchMenu(btn.dataset.menu);
        });
    });

    document.addEventListener('click', (e) => {
        if (modal.aberto()) return;
        if (e.target.matches('input, button, [data-menu], [data-menu] *')) return;
        buscaInput?.focus();
    });

    document.addEventListener('keydown', (e) => {
        // Esc é tratado no handler global (módulo) — não duplicar aqui.

        // ----- Atalhos do modal de pagamento (F9) — Ctrl+D/B/C/P/O ------
        // Ganha prioridade sobre os outros Ctrl+letra abaixo. Importante
        // pra Ctrl+O (Outros) não colidir com "Sincronizar operadores" e
        // pra Ctrl+P (PIX) não cair no print do navegador.
        const modalPag = document.getElementById('modal-pagamento');
        if (modalPag && !modalPag.hidden
            && e.ctrlKey && !e.altKey && !e.shiftKey && !e.metaKey) {
            const mapa = { d: 'dinheiro', c: 'credito', b: 'debito', p: 'pix', o: 'outros' };
            const f = mapa[e.key.toLowerCase()];
            if (f) {
                e.preventDefault();
                e.stopPropagation();
                modalPag.querySelector(`.forma[data-forma="${f}"]`)?.click();
                return;
            }
        }

        // ----- Combos com Ctrl ------------------------------------------
        // Combos com SHIFT são separados — não queremos que Ctrl+Shift+R do
        // navegador (hard reload) caia no reiniciar caixa, por exemplo.
        if (e.ctrlKey && !e.altKey && e.shiftKey) {
            const k = e.key.toLowerCase();
            if (k === 'a') {                // Ctrl+Shift+A — Alterar senha admin
                e.preventDefault();
                abrirTrocarSenha();
                return;
            }
            return; // outros Ctrl+Shift+X: deixa pro navegador / OS
        }
        if (e.ctrlKey && !e.altKey && !e.shiftKey) {
            const k = e.key.toLowerCase();
            // Ctrl+, é tratado no handler GLOBAL (no topo do app.js) que chama
            // window.__pdvAbrirConfigIntegracao quando estamos em modo app.
            if (k === 'r') {                // Reiniciar caixa (troca de operador)
                e.preventDefault();
                reiniciarCaixa();
                return;
            }
            if (k === 'o') {                // Sincronizar operadores com o ERP
                // preventDefault SEMPRE — caso contrário o Ctrl+O do Chrome
                // abre o diálogo "Abrir arquivo" do sistema operacional.
                e.preventDefault();
                exigirAdmin('Sincronizar operadores com o ERP', sincronizarOperadores);
                return;
            }
            if (k === 'u') {                // Ctrl+U — Atualizar preços dos produtos
                // preventDefault SEMPRE — o Ctrl+U do navegador abre o
                // "ver código-fonte" da página.
                e.preventDefault();
                atualizarPrecos();
                return;
            }
            if (k === 'j') {                // Ctrl+J — vendas reJeitadas pelo ERP
                // preventDefault SEMPRE — o Ctrl+J do Chrome abre a lista de
                // downloads (mesmo motivo do Ctrl+U acima).
                e.preventDefault();
                abrirRejeitadas();
                return;
            }
            if (k === 'e') {                // Ctrl+E — Encerrar caixa (alternativa
                // ao F11/F12, que em alguns setups Linux/GNOME são capturados
                // pelo window manager antes do navegador receber o evento).
                e.preventDefault();
                abrirFechamento();
                return;
            }
            if (k === 'd') {                // Ctrl+D — Aplicar desconto. Usa
                // Ctrl+letra (confiável) porque o F11 é engolido pelo
                // navegador/WM neste kiosk. Fora do modal de pagamento não há
                // conflito (lá o Ctrl+D já foi tratado e deu return acima).
                e.preventDefault();
                modal.abrir('modal-desconto');
                return;
            }
            // Ctrl+H, Ctrl+M e Ctrl+, são tratados pelos handlers globais
            // (no topo do app.js, fora do bloco !emSplash).
        }

        // ----- F2 abre/fecha o menu de funções -----
        if (e.key === 'F2') { e.preventDefault(); toggleMenu(); return; }

        // ----- Atalhos F1–F12 (esquema do handoff de design) -----
        const teclasFn = {
            F1:  abrirAjuda,
            F3:  abrirConsulta,
            F4:  abrirPagamento,
            F5:  () => toast('O caixa já está aberto.', 'aviso'),
            F6:  abrirFechamento,
            F7:  () => abrirMovimento('sangria'),
            F8:  () => abrirMovimento('reforco'),
            F9:  cancelarItem,
            F10: cancelarVenda,
            F12: () => { modal.abrir('modal-calc'); calcReset(); },
        };
        const fn = teclasFn[e.key];
        if (!fn) return;
        e.preventDefault();
        fecharMenu();
        fn();
    });

    // Firefox dispara o fullscreen do F11 no keyup, ignorando o preventDefault
    // do keydown. Suprimimos também aqui para garantir que F11 abra o
    // fechamento de caixa e nunca caia no fullscreen do navegador. F12 idem
    // (em alguns setups abre DevTools, mas o preventDefault adicional não
    // atrapalha se o usuário já estiver de mãos no caixa).
    document.addEventListener('keyup', (e) => {
        if (e.key === 'F11' || e.key === 'F12') e.preventDefault();
    });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'F11' || e.key === 'F12') e.preventDefault();
    }, true);

    // ----- F1 Consulta -----
    function abrirConsulta() {
        const termo = document.getElementById('consulta-termo');
        const res   = document.getElementById('consulta-resultados');
        termo.value = '';
        res.innerHTML = '<p class="vazio">Digite para buscar...</p>';
        modal.abrir('modal-consulta');

        let timer;
        termo.oninput = () => {
            clearTimeout(timer);
            timer = setTimeout(async () => {
                const t = termo.value.trim();
                if (t.length < 2) {
                    res.innerHTML = '<p class="vazio">Digite ao menos 2 caracteres...</p>';
                    return;
                }
                try {
                    const r = await api.pesquisarProduto(t);
                    if (r.total === 0) {
                        res.innerHTML = '<p class="vazio">Nenhum produto encontrado</p>';
                        return;
                    }
                    res.innerHTML = r.produtos.map(p => `
                        <div class="item" data-cod="${p.codigo}">
                            <span class="cod">${escapar(p.codigo)}</span>
                            <span>${escapar(p.descricao)}</span>
                            <span class="preco">${fmt.moeda(p.preco)}</span>
                        </div>`).join('');
                    res.querySelectorAll('.item').forEach(el => {
                        el.addEventListener('click', () => {
                            const prod = r.produtos.find(p => p.codigo === el.dataset.cod);
                            carrinho.adicionar(prod, Number(qtdInput.value) || 1);
                            qtdInput.value = 1;
                            modal.fechar('modal-consulta');
                            buscaInput.focus();
                        });
                    });
                } catch (err) {
                    res.innerHTML = `<p class="vazio">Erro: ${err.message}</p>`;
                }
            }, 220);
        };
    }

    // ----- F2 Calculadora -----
    let calcDisplay = '0', calcAcc = null, calcOp = null, calcReplace = false;
    function calcReset() { calcDisplay = '0'; calcAcc = null; calcOp = null; calcReplace = false; pintarCalc(); }
    function pintarCalc() { document.getElementById('calc-display').textContent = calcDisplay; }
    function calcAplicar(op, a, b) {
        a = Number(a); b = Number(b);
        switch (op) { case '+': return a+b; case '-': return a-b; case '*': return a*b; case '/': return b===0?0:a/b; }
        return b;
    }
    document.querySelectorAll('#modal-calc .calc-keys button').forEach(b => {
        b.addEventListener('click', () => {
            const k = b.dataset.k;
            if ('0123456789'.includes(k)) {
                calcDisplay = (calcReplace || calcDisplay === '0') ? k : calcDisplay + k;
                calcReplace = false;
            } else if (k === ',') { if (!calcDisplay.includes(',')) calcDisplay += ','; }
            else if (k === 'C') { calcReset(); return; }
            else if (k === '±') { calcDisplay = calcDisplay.startsWith('-') ? calcDisplay.slice(1) : '-' + calcDisplay; }
            else if (k === '%') { calcDisplay = String(Number(calcDisplay.replace(',','.'))/100).replace('.',','); }
            else if ('+-*/'.includes(k)) {
                if (calcAcc !== null && calcOp && !calcReplace) {
                    calcAcc = calcAplicar(calcOp, calcAcc, calcDisplay.replace(',','.'));
                    calcDisplay = String(calcAcc).replace('.',',');
                } else { calcAcc = Number(calcDisplay.replace(',','.')); }
                calcOp = k; calcReplace = true;
            } else if (k === '=') {
                if (calcOp !== null && calcAcc !== null) {
                    calcAcc = calcAplicar(calcOp, calcAcc, calcDisplay.replace(',','.'));
                    calcDisplay = String(calcAcc).replace('.',',');
                    calcOp = null; calcReplace = true;
                }
            }
            pintarCalc();
        });
    });

    // ----- Ctrl+U — Atualizar preços dos produtos (carga do ERP) -----
    // Mesma sistemática do Ctrl+O (sincronizar operadores): trava reentrante,
    // overlay de loading — o atalho pode ser disparado sem nenhum modal
    // aberto — e toast com o resultado. Depois da carga, os itens que já
    // estiverem no cupom são reprecificados (ver reprecificarCupom).
    let atualizandoPrecos = false;
    async function atualizarPrecos() {
        if (atualizandoPrecos) {
            toast('Atualização de preços já em andamento…', 'aviso');
            return;
        }
        const ok = await confirmar({
            titulo:    'Atualizar preços dos produtos?',
            mensagem:  'O catálogo (preços e descrições) será recarregado a partir do ERP. '
                     + 'Isso pode demorar alguns minutos.',
            confirmar: 'Atualizar',
        });
        if (!ok) return;

        atualizandoPrecos = true;
        // Botões visíveis da ação (barra de atalhos rápidos + menu F2) ficam
        // desabilitados enquanto a carga roda.
        const botoes = [...document.querySelectorAll('[data-menu="atualizar-precos"]')];
        botoes.forEach(b => { b.disabled = true; });
        const stop = loading('Atualizando preços a partir do ERP…');
        try {
            const r = await api.cargaProdutos();
            toast(r.mensagem || `Carga concluída: ${r.total} produtos`, 'sucesso', 5000);
            await reprecificarCupom();
        } catch (err) {
            toast('Falha na atualização de preços: ' + err.message, 'erro', 7000);
            console.error('[atualizarPrecos] falha', err);
        } finally {
            botoes.forEach(b => { b.disabled = false; });
            atualizandoPrecos = false;
            stop();
        }
    }

    // Reconsulta no catálogo local (já atualizado) o preço de cada item do
    // cupom e reaplica. Sem isso o cupom seguiria com o preço antigo — e, no
    // caso de item sem preço, o operador continuaria travado na finalização
    // mesmo depois de corrigir o cadastro.
    async function reprecificarCupom() {
        const codigos = carrinho.codigosNoCupom();
        if (codigos.length === 0) return;

        const mapa = new Map();
        const faltando = [];
        await Promise.all(codigos.map(async (cod) => {
            try {
                const r = await api.buscarProduto(cod);
                mapa.set(cod, Number(r.produto?.preco) || 0);
            } catch {
                faltando.push(cod);   // saiu do catálogo ou consulta falhou
            }
        }));

        const mudancas = carrinho.aplicarPrecos(mapa);

        // Total mudou: o modal de pagamento (se aberto) e os pagamentos já
        // lançados precisam ser reavaliados.
        const modalPag = document.getElementById('modal-pagamento');
        if (modalPag && !modalPag.hidden) repintarPagamento();

        if (mudancas.length > 0) {
            const resumo = mudancas
                .slice(0, 3)
                .map(m => `${m.descricao}: ${fmt.moeda(m.de)} → ${fmt.moeda(m.para)}`)
                .join(' · ');
            const extra = mudancas.length > 3 ? ` (+${mudancas.length - 3})` : '';
            toast(`Cupom atualizado — ${resumo}${extra}`, 'aviso', 8000);
        } else if (faltando.length === 0) {
            toast('Nenhum item do cupom teve mudança de preço.', 'sucesso', 4000);
        }

        if (faltando.length > 0) {
            toast(`Não foi possível reconsultar: ${faltando.join(', ')}`, 'erro', 7000);
        }
        if (carrinho.itensSemPreco().length > 0) {
            toast('Ainda há item sem preço de venda no cupom.', 'aviso', 6000);
        }
    }
    // O painel de sync (Ctrl+, → Sincronização) vive em escopo de módulo e
    // também recarrega o catálogo; publica o reprecificar pra ele.
    window.__pdvReprecificar = reprecificarCupom;

    // ----- F4 / F5 -----
    function cancelarItem() {
        if (carrinho.vazio()) return toast('Carrinho vazio', 'aviso');
        if (!carrinho.removerSelecionado()) toast('Selecione um item para cancelar', 'aviso');
    }
    async function cancelarVenda() {
        if (carrinho.vazio()) return;
        const ok = await confirmar({
            titulo:    'Cancelar a venda inteira?',
            mensagem:  'Todos os itens do carrinho serão removidos.',
            confirmar: 'Cancelar venda',
            cancelar:  'Manter',
            perigoso:  true,
        });
        if (!ok) return;
        carrinho.limpar();
        ultimaVendaId = null;
        cpfCliente = null;
        pintarCpf();
        atualizarBotaoCupom();
        toast('Venda cancelada', 'aviso');
        buscaInput?.focus();
    }

    // ----- F6 Desconto -----
    function aplicarDesconto() {
        const { tipo, valor } = parseDesconto(document.getElementById('desc-valor').value);
        carrinho.aplicarDesconto(valor, tipo);
        modal.fechar('modal-desconto');
        toast('Desconto aplicado', 'sucesso');
    }
    document.getElementById('desc-aplicar')?.addEventListener('click', aplicarDesconto);
    // Enter no valor aplica direto — o radio de tipo só muda com clique/seta.
    document.getElementById('desc-valor')?.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            aplicarDesconto();
        }
    });

    // ----- F7/F8 Sangria/Reforço -----
    let movTipoAtual = 'sangria';
    function abrirMovimento(tipo) {
        movTipoAtual = tipo;
        document.getElementById('mov-titulo').textContent = tipo === 'sangria' ? 'Sangria' : 'Reforço';
        document.getElementById('mov-hint').textContent = tipo === 'sangria'
            ? 'Retirada de dinheiro do caixa (envio para malote, despesas, etc).'
            : 'Entrada de dinheiro no caixa (suprimento, troco extra, etc).';
        document.getElementById('mov-valor').value = '';
        document.getElementById('mov-motivo').value = '';
        modal.abrir('modal-movimento');
    }

    async function confirmarMovimento() {
        const valor  = Number(document.getElementById('mov-valor').value) || 0;
        const motivo = document.getElementById('mov-motivo').value.trim();
        if (valor <= 0) return toast('Informe um valor válido', 'aviso');
        const stop = loading('Registrando…');
        try {
            await api.caixaMovimento({ tipo: movTipoAtual, valor, motivo });
            toast(`${movTipoAtual === 'sangria' ? 'Sangria' : 'Reforço'} registrado`, 'sucesso');
            modal.fechar('modal-movimento');
        } catch (err) {
            toast(err.message, 'erro');
        } finally { stop(); }
    }
    document.getElementById('mov-confirmar')?.addEventListener('click', confirmarMovimento);
    // Enter no valor avança para o motivo; Enter no motivo confirma.
    document.getElementById('mov-valor')?.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            document.getElementById('mov-motivo')?.focus();
        }
    });
    document.getElementById('mov-motivo')?.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            confirmarMovimento();
        }
    });

    // ----- F9 Pagamento (com suporte a pagamento misto) -----
    // Estado local da finalização: lista de pagamentos sendo montada e a forma
    // atualmente sendo informada (entrada parcial). Cada item:
    //   { forma: 'dinheiro'|'debito'|'credito'|'pix'|'outros', valor: Number }
    let pagamentosEmAndamento = [];
    let formaAtual = null;

    const LABEL_FORMA = {
        dinheiro: '💵 Dinheiro',
        debito:   '💳 Débito',
        credito:  '💳 Crédito',
        pix:      '📱 PIX',
        outros:   '⋯ Outros',
    };

    function pagTotal() { return carrinho.total(); }
    function pagRecebido() {
        return pagamentosEmAndamento.reduce((s, p) => s + (p.valor || 0), 0);
    }
    function pagFalta() {
        return Math.max(0, pagTotal() - pagRecebido());
    }
    function pagTroco() {
        return Math.max(0, pagRecebido() - pagTotal());
    }

    function repintarPagamento() {
        const total = pagTotal();
        const recebido = pagRecebido();
        const falta = pagFalta();
        const troco = pagTroco();

        document.getElementById('pag-subtotal').textContent       = fmt.moeda(carrinho.subtotal());
        document.getElementById('pag-desconto-val').textContent   = '− ' + fmt.moeda(carrinho.desconto());
        document.getElementById('pag-total').textContent          = fmt.moeda(total);
        document.getElementById('pag-recebido-total').textContent = fmt.moeda(recebido);
        document.getElementById('pag-falta').textContent          = fmt.moeda(falta);
        document.getElementById('pag-troco').textContent          = fmt.moeda(troco);

        document.getElementById('pag-falta-wrap').classList.toggle('zerada', falta <= 0.005);
        document.getElementById('pag-troco-wrap').hidden = troco <= 0.005;

        // Lista
        const ul = document.getElementById('pag-lista');
        ul.hidden = pagamentosEmAndamento.length === 0;
        ul.innerHTML = pagamentosEmAndamento.map((p, i) => `
            <li data-idx="${i}">
                <span>${LABEL_FORMA[p.forma] || p.forma}</span>
                <span class="pag-valor">${fmt.moeda(p.valor)}</span>
                <button type="button" class="pag-remover" aria-label="Remover" title="Remover">×</button>
            </li>
        `).join('');
        ul.querySelectorAll('.pag-remover').forEach(btn => {
            btn.addEventListener('click', () => {
                const idx = Number(btn.closest('li').dataset.idx);
                pagamentosEmAndamento.splice(idx, 1);
                repintarPagamento();
            });
        });

        // Finalizar liberado quando não falta nada (excesso só ok se houve
        // pelo menos um pagamento em dinheiro — única forma que admite troco).
        const temDinheiro = pagamentosEmAndamento.some(p => p.forma === 'dinheiro');
        const podeFinalizar = falta <= 0.005 && (troco <= 0.005 || temDinheiro);
        document.getElementById('btn-finalizar-pedido').disabled = !podeFinalizar;
    }

    // Venda com item sem preço de venda é bloqueada: antes, o valor recebido
    // acabava virando troco (produto zerado não soma no total). Mostra um modal
    // listando os produtos irregulares. Retorna true se bloqueou.
    function bloquearSemPreco() {
        const semPreco = carrinho.itensSemPreco();
        if (semPreco.length === 0) return false;

        const msg = semPreco.length === 1
            ? 'O produto abaixo está sem preço de venda. A venda não pode ser finalizada.'
            : `${semPreco.length} produtos estão sem preço de venda. A venda não pode ser finalizada.`;
        document.getElementById('sp-mensagem').textContent = msg;
        document.getElementById('sp-lista').innerHTML = semPreco.map(it => `
            <li>
                <span class="sp-seq">${String(it.seq).padStart(3, '0')}</span>
                <span class="sp-desc">${escapar(it.descricao)}</span>
                <span class="sp-cod">Cód. ${escapar(it.produto_codigo)}</span>
            </li>
        `).join('');

        // Empilha sobre o modal de pagamento (modal.abrir não fecha os outros);
        // o foco no "Entendi" vem do próprio modal.abrir.
        modal.abrir('modal-sem-preco');
        return true;
    }
    document.getElementById('sp-ok')?.addEventListener('click', () => modal.fechar('modal-sem-preco'));

    function abrirPagamento() {
        if (carrinho.vazio()) return toast('Adicione itens antes de finalizar', 'aviso');
        if (bloquearSemPreco()) return;
        pagamentosEmAndamento = [];
        formaAtual = null;
        document.getElementById('pag-entrada').hidden = true;
        document.querySelectorAll('.forma').forEach(b => b.classList.remove('selecionada'));
        // Campo de desconto: mostra o desconto atual (0 se não houver). Reflete
        // o que já tiver sido aplicado (via Ctrl+D) e permite editar aqui.
        const inpDesc = document.getElementById('pag-desconto');
        if (inpDesc) inpDesc.value = carrinho.desconto() > 0 ? fmt.num(carrinho.desconto()) : '0';
        repintarPagamento();
        modal.abrir('modal-pagamento');
    }

    // Desconto editável dentro do F4: recalcula o total ao vivo. Sem símbolo
    // (ou com "$") = valor em R$; com "%" = percentual. Vazio = 0.
    function aplicarDescontoPagamento() {
        const { tipo, valor } = parseDesconto(document.getElementById('pag-desconto').value);
        carrinho.aplicarDesconto(valor, tipo);
        repintarPagamento();
    }
    document.getElementById('pag-desconto')?.addEventListener('input', aplicarDescontoPagamento);
    document.getElementById('pag-desconto')?.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') { e.preventDefault(); aplicarDescontoPagamento(); }
    });

    function selecionarForma(forma) {
        formaAtual = forma;
        document.querySelectorAll('.forma').forEach(x => x.classList.remove('selecionada'));
        document.querySelector(`.forma[data-forma="${forma}"]`)?.classList.add('selecionada');

        const falta = pagFalta();
        const valorPadrao = falta > 0 ? falta : pagTotal();
        const entrada = document.getElementById('pag-entrada');
        document.getElementById('pag-entrada-label').textContent =
            `${LABEL_FORMA[forma] || forma} — Valor (R$)`;
        const inp = document.getElementById('pag-valor');
        inp.value = valorPadrao.toFixed(2);
        // Dinheiro pode passar do total (troco); outras formas só admitem
        // valor menor ou igual ao que falta — usamos o max só como dica visual
        // (a validação real é no Adicionar).
        inp.max = forma === 'dinheiro' ? '' : valorPadrao.toFixed(2);
        entrada.hidden = false;
        setTimeout(() => { inp.focus(); inp.select(); }, 30);
    }

    document.querySelectorAll('.forma').forEach(b => {
        b.addEventListener('click', () => selecionarForma(b.dataset.forma));
    });

    function adicionarPagamentoAtual() {
        if (!formaAtual) return toast('Escolha a forma de pagamento', 'aviso');
        const valor = Number(document.getElementById('pag-valor').value) || 0;
        if (valor <= 0) return toast('Informe um valor maior que zero', 'aviso');

        const falta = pagFalta();
        // Excesso só vale para dinheiro (vira troco). Outras formas precisam
        // ser exatas ou menores que o que falta.
        if (formaAtual !== 'dinheiro' && valor > falta + 0.005) {
            return toast(`Excesso só em dinheiro. Falta ${fmt.moeda(falta)}.`, 'erro', 5000);
        }

        pagamentosEmAndamento.push({ forma: formaAtual, valor });
        formaAtual = null;
        document.querySelectorAll('.forma').forEach(x => x.classList.remove('selecionada'));
        document.getElementById('pag-entrada').hidden = true;
        repintarPagamento();

        // Se ainda falta, devolve foco aos botões de forma; se já cobriu,
        // foca no Finalizar para Enter já finalizar.
        const btnFinalizar = document.getElementById('btn-finalizar-pedido');
        if (pagFalta() <= 0.005) {
            btnFinalizar.focus();
        } else {
            document.querySelector('.forma')?.focus();
        }
    }

    document.getElementById('pag-adicionar')?.addEventListener('click', adicionarPagamentoAtual);
    document.getElementById('pag-cancelar')?.addEventListener('click', () => {
        formaAtual = null;
        document.querySelectorAll('.forma').forEach(x => x.classList.remove('selecionada'));
        document.getElementById('pag-entrada').hidden = true;
    });
    // Enter no valor adiciona o pagamento; Esc cancela.
    document.getElementById('pag-valor')?.addEventListener('keydown', (e) => {
        if (e.key === 'Enter')  { e.preventDefault(); adicionarPagamentoAtual(); }
        if (e.key === 'Escape') {
            // Cancela só a entrada parcial; impede o Esc global de fechar o
            // modal inteiro de pagamento (stopPropagation segura o bubble).
            e.preventDefault();
            e.stopPropagation();
            document.getElementById('pag-cancelar').click();
        }
    });

    async function finalizarPedido() {
        // Rechecagem: o item pode ter entrado no cupom antes do F4 ou o preço
        // ter zerado numa recarga do catálogo.
        if (bloquearSemPreco()) return;
        if (pagFalta() > 0.005) return toast('Ainda falta cobrir o total', 'aviso');
        if (pagamentosEmAndamento.length === 0) return toast('Nenhum pagamento informado', 'aviso');

        const snap = carrinho.snapshot();
        const payload = {
            ...snap,
            pagamentos:      pagamentosEmAndamento.map(p => ({ forma: p.forma, valor: p.valor })),
            valor_recebido:  pagRecebido(),
            valor_troco:     pagTroco(),
            cpf_cliente:     cpfCliente,
        };

        const stop = loading('Finalizando venda…');
        try {
            const r = await api.finalizarVenda(payload);
            ultimaVendaId = r.venda_id;
            // Guarda o cupom para "Último cupom / Reimprimir" no menu.
            ultimaVendaSnap = {
                itens: snap.itens,
                total: snap.valor_total,
                numero: r.numero_pedido ?? ('#' + r.venda_id),
            };
            atualizarBotaoCupom();
            modal.fechar('modal-pagamento');
            carrinho.limpar();
            cpfCliente = null;
            pintarCpf();

            const msg = r.offline
                ? `Venda salva offline (#${r.venda_id}). Será sincronizada.`
                : `Pedido ${r.numero_pedido ?? '#' + r.venda_id} finalizado!`;
            toast(msg, r.offline ? 'aviso' : 'sucesso', 5000);
            window.__pdvSync?.atualizar();
            buscaInput?.focus();
        } catch (err) {
            toast('Erro ao finalizar: ' + err.message, 'erro', 6000);
        } finally { stop(); }
    }
    document.getElementById('btn-finalizar-pedido')?.addEventListener('click', finalizarPedido);

    // ----- F10 Cupom -----
    function atualizarBotaoCupom() {
        const btn = document.querySelector('.atalho[data-acao="cupom"]');
        if (btn) btn.disabled = !ultimaVendaId;
    }

    async function transmitirCupom() {
        if (!ultimaVendaId) return toast('Finalize o pedido (F9) antes de transmitir o cupom', 'aviso');
        const stop = loading('Transmitindo cupom fiscal…');
        try {
            const r = await api.transmitirCupom(ultimaVendaId);
            toast(r.mensagem || 'Cupom transmitido', 'sucesso');
            ultimaVendaId = null;
            atualizarBotaoCupom();
        } catch (err) {
            toast('Falha: ' + err.message, 'erro', 6000);
        } finally { stop(); }
    }

    // ----- F11 Fechar caixa -----
    async function abrirFechamento() {
        if (!carrinho.vazio()) {
            return toast('Há itens no carrinho. Finalize ou cancele a venda antes de fechar o caixa.', 'aviso');
        }
        const stop = loading('Carregando totais do caixa…');
        try {
            const r = await api.caixaStatus();
            if (!r.aberta) return toast('Caixa já está fechado', 'aviso');
            preencherFechamento(r.totais);
            modal.abrir('modal-fechar-caixa');
        } catch (err) {
            toast(err.message, 'erro');
        } finally { stop(); }
    }

    function preencherFechamento(t) {
        const v = (k) => fmt.moeda((t.por_forma?.[k]?.total) ?? 0);
        document.getElementById('fc-abertura').textContent   = fmt.moeda(t.abertura);
        document.getElementById('fc-vd-dinheiro').textContent= v('dinheiro');
        document.getElementById('fc-reforco').textContent    = fmt.moeda(t.reforco);
        document.getElementById('fc-sangria').textContent    = fmt.moeda(t.sangria);
        document.getElementById('fc-esperado').textContent   = fmt.moeda(t.saldo_dinheiro);
        document.getElementById('fc-debito').textContent     = v('debito');
        document.getElementById('fc-credito').textContent    = v('credito');
        document.getElementById('fc-pix').textContent        = v('pix');
        document.getElementById('fc-outros').textContent     = v('outros');
        document.getElementById('fc-total').textContent      = fmt.moeda(t.vendas_total);

        const inp = document.getElementById('fc-informado');
        inp.value = t.saldo_dinheiro.toFixed(2);
        atualizarDiferenca(t.saldo_dinheiro);
        inp.oninput = () => atualizarDiferenca(t.saldo_dinheiro);
    }

    function atualizarDiferenca(esperado) {
        const informado = Number(document.getElementById('fc-informado').value) || 0;
        const dif = informado - esperado;
        const wrap = document.getElementById('fc-diferenca-wrap');
        const el   = document.getElementById('fc-diferenca');
        wrap.hidden = false;
        el.textContent = fmt.moeda(dif);
        wrap.classList.toggle('positiva', dif > 0.001);
        wrap.classList.toggle('negativa', dif < -0.001);
        wrap.classList.toggle('exata',    Math.abs(dif) <= 0.001);
    }

    async function confirmarFechamento() {
        const informado = Number(document.getElementById('fc-informado').value);
        const obs = document.getElementById('fc-obs').value.trim();
        const ok = await confirmar({
            titulo:    'Fechar o caixa?',
            mensagem:  'Esta ação encerra a sessão. Não é possível abrir novas vendas após o fechamento sem reabrir o caixa.',
            confirmar: 'Fechar caixa',
        });
        if (!ok) return;
        const stop = loading('Fechando caixa…');
        try {
            const r = await api.caixaFechar({ valor_informado: informado, observacao: obs });
            // Após fechar o caixa também encerramos a sessão do operador. Sem
            // isso a próxima abertura "pula" a tela de saldo inicial porque o
            // navegador ainda volta logado para a splash.
            try { await api.logout(); } catch {}

            // Feedback do envio ao ERP: o fechamento sempre é salvo localmente
            // (com snapshot completo). Quando o ERP está offline, fica em fila
            // e o badge da topbar aparece com pendência até o próximo sync.
            const envio = r?.envio_erp || {};
            if (envio.sucesso) {
                const numero = envio.numero_fechamento ? ` (nº ${envio.numero_fechamento})` : '';
                toast(`Caixa fechado e enviado ao ERP${numero}`, 'sucesso', 5000);
            } else {
                toast('Caixa fechado. ERP indisponível — fechamento ficou pendente para sync.', 'aviso', 6000);
            }
            setTimeout(() => window.location.reload(), 1000);
        } catch (err) {
            toast(err.message, 'erro');
        } finally { stop(); }
    }
    document.getElementById('fc-confirmar')?.addEventListener('click', confirmarFechamento);
    // Enter no valor informado avança pra observação; Enter na observação
    // confirma o fechamento.
    document.getElementById('fc-informado')?.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            document.getElementById('fc-obs')?.focus();
        }
    });
    document.getElementById('fc-obs')?.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            confirmarFechamento();
        }
    });
}

// ---------- Helpers compartilhados ----------
// Converte string em número aceitando formato pt-BR ("2,5" → 2.5) e milhar.
function parseNumBR(s) {
    const n = parseFloat(String(s).replace(/\./g, '').replace(',', '.'));
    return isNaN(n) ? 0 : n;
}

// Interpreta um texto de desconto pelo símbolo (sem checkbox de tipo):
//   contém "%"  → percentual (ex.: "10%" ou "%10" → 10%)
//   senão        → valor em R$ (ex.: "$5", "R$5" ou "5" → R$ 5)
// Retorna { tipo: 'valor'|'percentual', valor: Number }.
function parseDesconto(str) {
    const s = String(str ?? '');
    const tipo = s.includes('%') ? 'percentual' : 'valor';
    const valor = parseNumBR(s.replace(/[%$rR\s]/g, ''));
    return { tipo, valor };
}

function escapar(s) {
    return String(s ?? '').replace(/[<>&"']/g, c => ({
        '<':'&lt;','>':'&gt;','&':'&amp;','"':'&quot;','\'':'&#39;'
    }[c]));
}
