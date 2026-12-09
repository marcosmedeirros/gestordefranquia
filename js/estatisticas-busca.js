/* A BUSCA DE ESTATÍSTICAS (09/12/2026)
 *
 * A página tinha 29 rankings fixos. Eles respondem bem as 29 perguntas que
 * alguém escolheu um dia — e nenhuma outra. "Mais rebotes na temporada 5"
 * era um dado que existia no banco sem caminho até ele.
 *
 * Aqui a pessoa pergunta com as próprias palavras. Quando não entendemos, a
 * tela diz o que sabe responder em vez de devolver nada: uma busca que falha
 * calada ensina a pessoa a não usá-la.
 *
 * @see api/stats-busca.php  quem interpreta a frase
 */
(function () {
  'use strict';

  const $ = id => document.getElementById(id);
  const esc = s => (s == null ? '' : String(s))
    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

  const campo = $('bqCampo');
  if (!campo) return;

  const caixa  = $('bqResultado');
  const chips  = $('bqChips');
  const raiz   = $('bqPainel');
  let liga = raiz.dataset.liga || 'ELITE';
  let emVoo = null;

  /* O número vem como float do banco: 16.9 é média, 6 é contagem. Mostrar
     "6.0 vezes" faria a contagem parecer uma média. */
  const CONTAGENS = new Set(['vezes', 'OVR', 'J']);
  const num = (v, unidade) => {
    const n = Number(v);
    /* Contagem é inteira; média não. Deixar o Number.isInteger decidir fazia
       uma média de 14.0 rebotes virar "14" no meio de uma lista de 16.9 e
       15.3, como se fosse outra coisa que se mede. */
    return CONTAGENS.has(unidade) ? String(Math.round(n)) : n.toFixed(1);
  };

  function pintarChips() {
    if (!chips) return;
    chips.innerHTML = (window.__BQ_SUGESTOES || []).map(s =>
      `<button class="bq-chip" type="button">${esc(s)}</button>`).join('');
    chips.querySelectorAll('.bq-chip').forEach(b =>
      b.addEventListener('click', () => { campo.value = b.textContent; buscar(); }));
  }

  function pintar(d) {
    if (!d.entendi) {
      caixa.innerHTML = `<div class="bq-nada">
          <b>${esc(d.erro || 'Não entendi a pergunta.')}</b>
          <div>Dá pra perguntar por pontos, rebotes, assistências, roubos, tocos, minutos,
               aproveitamento, jogos e OVR — de toda a história ou de uma temporada
               ("na temporada 5"). E sobre times: quem mais terminou em 1º, mais títulos,
               mais vices, mais idas ao playoff.</div>
        </div>`;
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
    const q = campo.value.trim();
    if (!q) { caixa.innerHTML = ''; return; }

    caixa.innerHTML = '<div class="bq-nada">Procurando…</div>';
    /* Cada tecla dispara uma busca; sem cancelar a anterior, a resposta de
       "pont" pode chegar depois da de "pontos" e sobrescrever o certo. */
    if (emVoo) emVoo.abort();
    const meu = emVoo = new AbortController();
    try {
      const r = await fetch(`/api/stats-busca.php?league=${encodeURIComponent(liga)}&q=${encodeURIComponent(q)}`,
                            { credentials: 'same-origin', signal: meu.signal });
      const d = await r.json();
      if (meu.signal.aborted) return;
      if (d.sugestoes) { window.__BQ_SUGESTOES = d.sugestoes; pintarChips(); }
      pintar(d);
    } catch (e) {
      if (e.name === 'AbortError') return;
      caixa.innerHTML = '<div class="bq-nada">Não deu pra buscar agora.</div>';
    }
  }

  let t = null;
  campo.addEventListener('input', () => { clearTimeout(t); t = setTimeout(buscar, 350); });
  campo.addEventListener('keydown', e => { if (e.key === 'Enter') { clearTimeout(t); buscar(); } });

  // A aba de liga manda na busca: ver o ranking da ELITE com resposta da NEXT
  // seriam duas telas no mesmo lugar.
  document.querySelectorAll('.league-tab').forEach(b =>
    b.addEventListener('click', () => {
      if (b.dataset.league && b.dataset.league !== liga) { liga = b.dataset.league; if (campo.value.trim()) buscar(); }
    }));

  // As sugestões iniciais vêm do servidor, que é quem sabe o que sabe responder.
  fetch('/api/stats-busca.php?q=', { credentials: 'same-origin' })
    .then(r => r.json())
    .then(d => { window.__BQ_SUGESTOES = d.sugestoes || []; pintarChips(); })
    .catch(() => {});
})();
