/* PERGUNTAR À LIGA (09/12/2026 · virou lista em 10/12/2026)
 *
 * Nasceu como campo de texto: a pessoa escrevia "mais rebotes na temporada
 * 5" e recebia um top 5. Funcionava — pra quem já sabia o que podia pedir.
 * Quem abre a página pela primeira vez não tem como saber que existe
 * "tocos" e não existe "duplo-duplo", e uma busca que não acha ensina a não
 * usá-la. A lista diz tudo que a liga sabe responder, de uma vez.
 *
 * Os campos extras só aparecem quando a pergunta escolhida precisa deles:
 * temporada não cabe em "times com mais títulos", e posição só cabe em
 * "quem mais terminou em Nº". Um formulário com campos que não valem pra
 * pergunta da vez é um formulário que mente sobre o que vai usar.
 *
 * @see api/stats-busca.php · backend/stats_catalogo.php (o catálogo)
 */
(function () {
  'use strict';

  const $ = id => document.getElementById(id);
  const esc = s => (s == null ? '' : String(s))
    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

  const raiz = $('bqPainel');
  if (!raiz) return;

  const caixa = $('bqResultado');
  let liga = raiz.dataset.liga || 'ELITE';
  let OPCOES = [];
  let emVoo = null;

  /* O número vem como float do banco: 16.9 é média, 6 é contagem. Mostrar
     "6.0 vezes" faria a contagem parecer uma média. */
  const CONTAGENS = new Set(['vezes', 'OVR', 'J']);
  const num = (v, unidade) => {
    const n = Number(v);
    return CONTAGENS.has(unidade) ? String(Math.round(n)) : n.toFixed(1);
  };

  const opAtual = () => OPCOES.find(o => o.id === $('bqOp')?.value);

  /* ─── Montar os campos ────────────────────────────────────────────── */

  function montar(d) {
    OPCOES = d.opcoes || [];

    const grupos = [];
    OPCOES.forEach(o => {
      let g = grupos.find(x => x.nome === o.grupo);
      if (!g) grupos.push(g = { nome: o.grupo, itens: [] });
      g.itens.push(o);
    });

    const sel = $('bqOp');
    const antes = sel.value;
    sel.innerHTML = grupos.map(g =>
      `<optgroup label="${esc(g.nome)}">` +
      g.itens.map(o => `<option value="${esc(o.id)}">${esc(o.label)}</option>`).join('') +
      '</optgroup>').join('');
    if (antes && OPCOES.some(o => o.id === antes)) sel.value = antes;

    const selT = $('bqTemporada');
    selT.innerHTML = '<option value="0">Todas as temporadas</option>'
      + (d.temporadas || []).map(t => `<option value="${t}">Temporada ${t}</option>`).join('');

    const selP = $('bqPos');
    const max = Math.max(2, Number(d.max_posicao) || 16);
    selP.innerHTML = Array.from({ length: max }, (_, i) =>
      `<option value="${i + 1}">${i + 1}º lugar</option>`).join('');

    ajustarCampos();
  }

  /** Esconde o que não vale pra pergunta da vez. */
  function ajustarCampos() {
    const o = opAtual();
    const mostrar = (id, sim) => { const e = $(id); if (e) e.style.display = sim ? '' : 'none'; };
    mostrar('bqTemporada', !!o?.pede_temporada);
    mostrar('bqPos',       !!o?.pede_posicao);
    mostrar('bqOrdem',     !!o?.tem_inverso);
  }

  /* ─── Buscar e mostrar ───────────────────────────────────────────── */

  function pintar(d) {
    if (!d.entendi) {
      caixa.innerHTML = `<div class="bq-nada"><b>${esc(d.erro || 'Não consegui montar essa resposta.')}</b></div>`;
      return;
    }
    if (!d.linhas.length) {
      caixa.innerHTML = `<div class="bq-nada"><b>${esc(d.titulo)}</b>
          <div>Nenhum registro bate com isso. ${esc(d.subtitulo)}</div></div>`;
      return;
    }

    const linhas = d.linhas.map((l, i) => `
      <div class="bq-linha${i === 0 ? ' top' : ''}">
        <span class="bq-pos">${i + 1}</span>
        <img src="${esc(l.logo)}" alt="" onerror="this.src='/img/default-team.png'">
        <div class="bq-nome">
          <b>${esc(l.nome)}</b>
          ${l.extra ? `<span>${esc(l.extra)}</span>` : ''}
        </div>
        <span class="bq-valor">${num(l.valor, d.unidade)}<i>${esc(d.unidade || '')}</i></span>
      </div>`).join('');

    caixa.innerHTML = `<div class="bq-cab">
          <h3>${esc(d.titulo)}</h3>
          <div class="bq-sub">${esc(d.subtitulo)}</div>
        </div>
        <div class="bq-lista">${linhas}</div>`;
  }

  async function buscar() {
    const o = opAtual();
    if (!o) return;

    const p = new URLSearchParams({ league: liga, op: o.id });
    if (o.pede_temporada) {
      const t = Number($('bqTemporada')?.value || 0);
      if (t > 0) p.set('temporada', String(t));
    }
    if (o.pede_posicao) p.set('pos', $('bqPos')?.value || '1');
    if (o.tem_inverso && $('bqOrdem')?.value === 'asc') p.set('ordem', 'asc');

    caixa.innerHTML = '<div class="bq-nada">Procurando…</div>';
    /* Trocar de opção duas vezes rápido deixava a resposta da primeira
       chegar por último e sobrescrever a certa. */
    if (emVoo) emVoo.abort();
    const meu = emVoo = new AbortController();
    try {
      const d = await (await fetch('/api/stats-busca.php?' + p.toString(),
                                   { credentials: 'same-origin', signal: meu.signal })).json();
      if (meu.signal.aborted) return;
      pintar(d);
    } catch (e) {
      if (e.name === 'AbortError') return;
      caixa.innerHTML = '<div class="bq-nada">Não deu pra buscar agora.</div>';
    }
  }

  async function carregarCatalogo(lg) {
    try {
      const d = await (await fetch(`/api/stats-busca.php?league=${encodeURIComponent(lg)}&opcoes=1`,
                                   { credentials: 'same-origin' })).json();
      liga = d.league || lg;
      montar(d);
      buscar();
    } catch (e) {
      caixa.innerHTML = '<div class="bq-nada">Não deu pra carregar as opções.</div>';
    }
  }

  $('bqOp')?.addEventListener('change', () => { ajustarCampos(); buscar(); });
  ['bqTemporada', 'bqPos', 'bqOrdem'].forEach(id =>
    $(id)?.addEventListener('change', buscar));

  /* A aba de liga troca o catálogo inteiro: as temporadas de uma liga não
     são as da outra, e manter o número escolhido faria a tela responder por
     outra coisa sem avisar. */
  document.querySelectorAll('.league-tab').forEach(b =>
    b.addEventListener('click', () => {
      if (b.dataset.league && b.dataset.league !== liga) carregarCatalogo(b.dataset.league);
    }));

  carregarCatalogo(liga);
})();
