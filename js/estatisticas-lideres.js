/* OS LÍDERES DE CADA TEMPORADA (09/12/2026)
 *
 * Cestinha, reboteiro, garçom, tocos e roubos — em pódio de três, porque o
 * segundo e o terceiro são o que dá tamanho ao primeiro: 24 pontos lidera
 * folgado numa temporada e empata na outra.
 *
 * A foto do jogador aparece quando existe (294 dos 1343 têm); quem não tem
 * fica com o escudo do time. Um retrato vazio num card de destaque fica
 * pior do que o escudo de quem ele defendeu.
 */
(function () {
  'use strict';

  const $ = id => document.getElementById(id);
  const esc = s => (s == null ? '' : String(s))
    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

  const raiz = $('ldPainel');
  if (!raiz) return;

  let liga = raiz.dataset.liga || 'ELITE';
  let temporada = 0;

  const ICONE = {
    pts: '🏀', reb: '💪', ast: '🎯', stl: '🖐️', blk: '🚫', fg: '📈',
  };

  async function carregar(lg, temp) {
    const box = $('ldGrid');
    box.innerHTML = '<div class="ld-vazio">Carregando…</div>';
    try {
      const url = `/api/stats-lideres.php?league=${encodeURIComponent(lg)}`
                + (temp ? `&temporada=${encodeURIComponent(temp)}` : '');
      const d = await (await fetch(url, { credentials: 'same-origin' })).json();
      if (!d.success) throw d;

      liga = d.league;
      temporada = d.temporada;
      pintarSeletor(d.temporadas);

      /* A NOTA VEM ANTES DO CASO VAZIO.
         Escrita só no fim, ela ficava com a liga anterior quando a nova não
         tinha dados: abrir a ROOKIE mostrava "ELITE · temporada 16" em cima
         de uma lista vazia. */
      const nota = $('ldNota');
      if (nota) {
        nota.textContent = temporada
          ? `${liga} · temporada ${temporada} · mínimo de ${d.min_jogos || 20} jogos`
          : `${liga} · sem estatística lançada nesta edição`;
      }

      if (!d.lideres.length) {
        const recado = !temporada
          ? `A ${esc(liga)} ainda não teve estatística lançada nesta edição.
             Os líderes aparecem assim que a primeira temporada for registrada.`
          : d.motivo === 'sem_jogador'
            ? `A temporada ${temporada} tem estatística registrada, mas os jogadores
               da ${esc(liga)} dessa edição não estão mais no sistema — e o pódio
               precisa do nome deles. Escolha outra temporada.`
            : 'Esta temporada ainda não tem estatística lançada.';
        box.innerHTML = `<div class="ld-vazio">${recado}</div>`;
        return;
      }

      box.innerHTML = d.lideres.map(l => {
        const [um, ...resto] = l.podio;
        const retrato = um.foto
          ? `<img class="ld-foto" src="${esc(um.foto)}" alt="" onerror="this.src='${esc(um.logo)}'">`
          : `<img class="ld-foto escudo" src="${esc(um.logo)}" alt="" onerror="this.src='/img/default-team.png'">`;
        return `<div class="ld-card">
            <div class="ld-cab"><span class="ld-ico">${ICONE[l.chave] || '⭐'}</span>${esc(l.label)}</div>
            <div class="ld-primeiro">
              ${retrato}
              <div class="ld-quem">
                <b>${esc(um.nome)}</b>
                <span><img src="${esc(um.logo)}" alt="" onerror="this.src='/img/default-team.png'">${esc(um.time || '')}</span>
              </div>
              <div class="ld-num">${um.valor.toFixed(1)}<i>${esc(l.curto)}</i></div>
            </div>
            ${resto.length ? `<div class="ld-resto">${resto.map((r, i) => `
              <div class="ld-linha">
                <span class="ld-pos">${i + 2}</span>
                <img src="${esc(r.logo)}" alt="" onerror="this.src='/img/default-team.png'">
                <span class="ld-nome">${esc(r.nome)}</span>
                <span class="ld-v">${r.valor.toFixed(1)}</span>
              </div>`).join('')}</div>` : ''}
          </div>`;
      }).join('');

    } catch (e) {
      box.innerHTML = '<div class="ld-vazio">Não deu pra carregar os líderes.</div>';
    }
  }

  function pintarSeletor(temps) {
    const sel = $('ldTemporada');
    if (!sel) return;
    /* Lista vazia esvazia o seletor: deixá-lo com as temporadas da liga
       anterior oferecia escolher a T16 numa liga que não tem T16. */
    const lista = temps || [];
    sel.innerHTML = lista.map(t =>
      `<option value="${t}"${t === temporada ? ' selected' : ''}>Temporada ${t}</option>`).join('');
    sel.style.display = lista.length ? '' : 'none';
  }

  $('ldTemporada')?.addEventListener('change', e => carregar(liga, Number(e.target.value)));

  /* A aba de liga troca o conteúdo inteiro. A temporada volta ao padrão: a
     12 da ELITE e a 12 da RISE não são a mesma temporada, e manter o número
     faria a tela responder por outra coisa sem avisar. */
  document.querySelectorAll('.league-tab').forEach(b =>
    b.addEventListener('click', () => {
      if (b.dataset.league && b.dataset.league !== liga) carregar(b.dataset.league, 0);
    }));

  carregar(liga, 0);
})();
