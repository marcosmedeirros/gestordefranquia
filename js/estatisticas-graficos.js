/* A HISTÓRIA DE UM TIME, EM GRÁFICO (09/12/2026)
 *
 * A página tinha 29 rankings de top 5 — cada um um retrato parado de quem é
 * o maior em alguma coisa. Nenhum deles conta se um time subiu, caiu ou
 * ficou no meio a vida toda, que é a pergunta que a Agata fez.
 *
 * Os dois gráficos respondem coisas diferentes:
 *   TRAJETÓRIA — onde o time terminou cada temporada, com a liga inteira em
 *                cinza atrás. A linha sozinha não diz nada: 8º lugar é bom
 *                ou ruim depende de onde estavam os outros.
 *   PONTOS     — quanto ele fez e DE ONDE veio (campanha, playoff, prêmios),
 *                com a média da liga por cima. Duas temporadas de 5 pontos
 *                podem ser uma de campanha e outra de corrida no playoff.
 *
 * Tudo em SVG à mão: o projeto não tem biblioteca de gráficos, e colocar uma
 * por causa de duas telas custaria mais do que desenhar.
 */
(function () {
  'use strict';

  const $ = id => document.getElementById(id);
  const esc = s => (s == null ? '' : String(s))
    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

  /* As cores de cada estágio. Vermelho só pro título: se tudo for vermelho,
     nada se destaca. */
  const COR = {
    campeao:    '#fbbf24',
    vice:       '#cbd5e1',
    final_conf: '#a855f7',
    segunda:    '#60a5fa',
    primeira:   '#34d399',
    fora:       '#64748b',
  };

  let DADOS = null;
  let ligaAtual = '';
  let timeAtual = 0;

  const api = async (url) => {
    const r = await fetch(url, { credentials: 'same-origin' });
    const j = await r.json();
    if (!r.ok || j.success === false) throw j;
    return j;
  };

  /* ─── Gráfico 1: a trajetória ─────────────────────────────────────── */

  function desenharTrajetoria() {
    const box = $('gxTrajetoria');
    if (!box || !DADOS) return;

    const temps = DADOS.temporadas;
    if (!temps.length) { box.innerHTML = '<div class="gx-vazio">Sem temporadas nesta edição.</div>'; return; }

    /* O eixo vai até o maior número de times que a liga já teve na edição:
       uma liga que cresceu de 16 pra 32 mudaria de escala no meio do
       gráfico, e a linha pareceria despencar sem ninguém ter perdido nada. */
    const maxTimes = Math.max(...DADOS.liga.map(i => i.posicao || 1), 2);

    /* NO CELULAR O GRÁFICO PRECISA SER MAIS ALTO, não mais curto.
       O SVG acompanha a largura do container, então a mesma proporção que
       no desktop dá 760x320 dá 290x120 no telefone: dezesseis temporadas
       espremidas numa tira em que nenhuma subida se distingue de uma
       descida. Esticar o viewBox devolve a altura sem mexer no desenho. */
    const estreito = (box.clientWidth || 760) < 560;
    const W = 760, H = estreito ? 560 : 320, ML = 34, MR = 14, MT = 14, MB = 26;
    const px = t => ML + (temps.length < 2 ? (W - ML - MR) / 2
                        : (W - ML - MR) * (temps.indexOf(t)) / (temps.length - 1));
    const py = p => MT + (H - MT - MB) * ((p - 1) / Math.max(1, maxTimes - 1));

    /* UMA RÉGUA SÓ, O GRÁFICO INTEIRO.
       A posição geral só passou a ser gravada da 6ª temporada em diante.
       Usar "a geral quando existe" misturava duas escalas no mesmo eixo: 8º
       de 16 na conferência virava 12º de 32 na temporada seguinte, e todas
       as linhas despencavam de uma vez num degrau que ninguém jogou. A
       posição na conferência existe em todas as temporadas e é a que a
       tabela mostra — é essa que vale. A geral entra no balão, onde há. */
    const posDe = i => i.posicao;

    const porTime = {};
    DADOS.liga.forEach(i => { (porTime[i.team_id] = porTime[i.team_id] || []).push(i); });

    let fundo = '';
    Object.keys(porTime).forEach(tid => {
      if (Number(tid) === timeAtual) return;
      const pts = porTime[tid].filter(i => temps.includes(i.temporada))
        .sort((a, b) => a.temporada - b.temporada)
        .map(i => `${px(i.temporada).toFixed(1)},${py(posDe(i)).toFixed(1)}`);
      if (pts.length > 1) fundo += `<polyline points="${pts.join(' ')}" class="gx-outro"/>`;
    });

    const meus = (porTime[timeAtual] || []).filter(i => temps.includes(i.temporada))
      .sort((a, b) => a.temporada - b.temporada);

    let linha = '', bolas = '';
    if (meus.length) {
      linha = `<polyline points="${meus.map(i => `${px(i.temporada).toFixed(1)},${py(posDe(i)).toFixed(1)}`).join(' ')}" class="gx-meu"/>`;
      bolas = meus.map(i => {
        const x = px(i.temporada).toFixed(1), y = py(posDe(i)).toFixed(1);
        const cor = COR[i.estagio] || COR.fora;
        const r = i.estagio === 'campeao' ? 6.5 : 5;
        return `<circle cx="${x}" cy="${y}" r="${r}" fill="${cor}" stroke="#0b0b0f" stroke-width="1.5">
                  <title>Temporada ${i.temporada} — ${i.posicao}º${i.conferencia ? ' no ' + esc(i.conferencia) : ''}${i.geral ? ' (' + i.geral + 'º geral)' : ''} · ${esc(i.estagio_label)} · ${i.pontos} pts</title>
                </circle>`;
      }).join('');
    }

    // Linhas-guia: 1º, o corte do playoff e o último.
    const guias = [1, Math.round(maxTimes / 2), maxTimes].filter((v, i, a) => a.indexOf(v) === i);
    const grade = guias.map(p =>
      `<line x1="${ML}" y1="${py(p)}" x2="${W - MR}" y2="${py(p)}" class="gx-grade"/>
       <text x="${ML - 6}" y="${py(p) + 3.5}" class="gx-eixo" text-anchor="end">${p}º</text>`).join('');

    /* Só algumas temporadas no eixo: dezesseis rótulos colados viram uma
       mancha preta e ninguém lê nenhum. */
    const passo = Math.ceil(temps.length / 8);
    const eixoX = temps.filter((_, i) => i % passo === 0 || i === temps.length - 1)
      .map(t => `<text x="${px(t)}" y="${H - 8}" class="gx-eixo" text-anchor="middle">T${t}</text>`).join('');

    box.innerHTML = `<svg viewBox="0 0 ${W} ${H}" class="gx-svg" preserveAspectRatio="xMidYMid meet">
        ${grade}${eixoX}${fundo}${linha}${bolas}
      </svg>`;
  }

  /* ─── Gráfico 2: os pontos e de onde vieram ───────────────────────── */

  function desenharPontos() {
    const box = $('gxPontos');
    if (!box || !DADOS) return;

    const serie = DADOS.serie;
    if (!serie.length) {
      box.innerHTML = '<div class="gx-vazio">Este time não tem temporadas registradas nesta edição.</div>';
      return;
    }

    const maxPts = Math.max(...serie.map(i => i.pontos), ...DADOS.media_liga.map(m => m.media), 1);
    const estreito = (box.clientWidth || 760) < 560;
    const W = 760, H = estreito ? 500 : 300, ML = 30, MR = 14, MT = 14, MB = 26;
    const faixa = (W - ML - MR) / serie.length;
    const larg = Math.min(34, faixa * 0.62);
    const px = i => ML + faixa * i + (faixa - larg) / 2;
    const alt = v => (H - MT - MB) * (v / maxPts);
    const py = v => H - MB - alt(v);

    const barras = serie.map((it, i) => {
      const x = px(i);
      let y = H - MB, bloco = '';
      /* Empilhado de baixo pra cima na ordem em que os pontos são ganhos:
         campanha, depois playoff, depois prêmios. */
      [['p_regular', '#475569', 'campanha'],
       ['p_playoff', '#60a5fa', 'playoff'],
       ['p_premios', '#fbbf24', 'prêmios']].forEach(([k, cor, nome]) => {
        const v = it[k] || 0;
        if (v <= 0) return;
        const h = alt(v);
        y -= h;
        bloco += `<rect x="${x.toFixed(1)}" y="${y.toFixed(1)}" width="${larg.toFixed(1)}" height="${h.toFixed(1)}"
                        fill="${cor}" rx="2"><title>T${it.temporada} · ${v} de ${nome}</title></rect>`;
      });
      const rot = `<text x="${(x + larg / 2).toFixed(1)}" y="${H - 8}" class="gx-eixo" text-anchor="middle">T${it.temporada}</text>`;
      const tot = it.pontos > 0
        ? `<text x="${(x + larg / 2).toFixed(1)}" y="${(y - 5).toFixed(1)}" class="gx-total" text-anchor="middle">${it.pontos}</text>`
        : '';
      return bloco + tot + rot;
    }).join('');

    /* A média da liga por cima: sem ela, não dá pra saber se a barra alta é
       um time bem ou uma temporada em que todo mundo pontuou. */
    const mediaPorT = {};
    DADOS.media_liga.forEach(m => { mediaPorT[m.temporada] = m.media; });
    const ptsMedia = serie.map((it, i) =>
      `${(px(i) + larg / 2).toFixed(1)},${py(mediaPorT[it.temporada] || 0).toFixed(1)}`);
    const media = ptsMedia.length > 1
      ? `<polyline points="${ptsMedia.join(' ')}" class="gx-media"/>` : '';

    box.innerHTML = `<svg viewBox="0 0 ${W} ${H}" class="gx-svg" preserveAspectRatio="xMidYMid meet">
        <line x1="${ML}" y1="${H - MB}" x2="${W - MR}" y2="${H - MB}" class="gx-grade"/>
        ${barras}${media}
      </svg>`;
  }

  /* ─── O resumo em números ─────────────────────────────────────────── */

  function desenharResumo() {
    const box = $('gxResumo');
    if (!box || !DADOS) return;
    const s = DADOS.serie;
    if (!s.length) { box.innerHTML = ''; return; }

    const posDe = i => i.posicao;
    const melhor = s.reduce((a, b) => posDe(b) < posDe(a) ? b : a);
    const pior   = s.reduce((a, b) => posDe(b) > posDe(a) ? b : a);
    const medPos = (s.reduce((a, i) => a + posDe(i), 0) / s.length).toFixed(1);
    const titulos = s.filter(i => i.estagio === 'campeao').length;
    const playoffs = s.filter(i => i.estagio !== 'fora').length;
    const pts = s.reduce((a, i) => a + i.pontos, 0);

    const cartao = (v, r, extra = '') =>
      `<div class="gx-kpi"><div class="gx-kpi-n">${v}</div><div class="gx-kpi-r">${r}</div>${extra}</div>`;

    box.innerHTML =
      cartao(titulos, titulos === 1 ? 'título' : 'títulos') +
      cartao(`${playoffs}/${s.length}`, 'playoffs') +
      cartao(`${medPos}º`, 'posição média') +
      cartao(`${posDe(melhor)}º`, 'melhor', `<div class="gx-kpi-x">T${melhor.temporada}</div>`) +
      cartao(`${posDe(pior)}º`, 'pior', `<div class="gx-kpi-x">T${pior.temporada}</div>`) +
      cartao(pts, 'pontos somados');
  }

  /* ─── Carregar e trocar ───────────────────────────────────────────── */

  async function carregar(liga, teamId) {
    const alvo = $('gxTrajetoria');
    if (alvo) alvo.innerHTML = '<div class="gx-vazio">Carregando…</div>';
    try {
      DADOS = await api(`/api/stats-historico.php?league=${encodeURIComponent(liga)}&team_id=${encodeURIComponent(teamId || 0)}`);
      ligaAtual = liga;
      timeAtual = Number(teamId || 0);
      pintarSeletor();
      desenharResumo();
      desenharTrajetoria();
      desenharPontos();
    } catch (e) {
      if (alvo) alvo.innerHTML = '<div class="gx-vazio">Não deu pra carregar o histórico desta liga.</div>';
    }
  }

  function pintarSeletor() {
    const sel = $('gxTime');
    if (!sel || !DADOS) return;
    sel.innerHTML = DADOS.times.map(t =>
      `<option value="${t.id}"${t.id === timeAtual ? ' selected' : ''}>${esc(t.nome)}</option>`).join('');
    const img = $('gxLogo');
    const t = DADOS.times.find(x => x.id === timeAtual);
    if (img) { img.src = t ? t.logo : '/img/default-team.png'; img.style.visibility = t ? '' : 'hidden'; }
  }

  function iniciar() {
    const raiz = $('gxPainel');
    if (!raiz) return;

    const liga = raiz.dataset.liga || 'ELITE';
    const meu  = Number(raiz.dataset.meuTime || 0);

    $('gxTime')?.addEventListener('change', e => carregar(ligaAtual, Number(e.target.value)));

    /* As abas de liga da página mandam no gráfico também: ver o ranking de
       uma liga com o gráfico de outra seria duas telas no mesmo lugar. */
    document.querySelectorAll('.league-tab').forEach(b =>
      b.addEventListener('click', () => {
        const l = b.dataset.league;
        if (l && l !== ligaAtual) carregar(l, l === (raiz.dataset.minhaLiga || '') ? meu : 0);
      }));

    carregar(liga, meu);
  }

  /* Girar o telefone atravessa o corte de 560px: sem isto o gráfico fica
     com a altura da orientação anterior até alguém trocar de time. */
  let t = null;
  window.addEventListener('resize', () => {
    clearTimeout(t);
    t = setTimeout(() => { if (DADOS) { desenharTrajetoria(); desenharPontos(); } }, 180);
  });

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', iniciar);
  } else {
    iniciar();
  }
})();
