/* A HISTÓRIA DE UM TIME, EM GRÁFICO (09/12/2026 · ampliado 10/12/2026)
 *
 * A página tinha 29 rankings de top 5 — cada um um retrato parado de quem é
 * o maior em alguma coisa. Nenhum deles conta se um time subiu, caiu ou
 * ficou no meio a vida toda, que é a pergunta que a Agata fez.
 *
 * Três gráficos, três perguntas diferentes:
 *   TRAJETÓRIA — onde o time terminou cada temporada, com a liga inteira em
 *                cinza atrás. A linha sozinha não diz nada: 8º lugar é bom
 *                ou ruim depende de onde estavam os outros.
 *   ELENCO     — a posição diz como terminou; o OVR diz com o que jogou.
 *   PONTOS     — quanto fez e DE ONDE veio (campanha, playoff, prêmios).
 *
 * O QUE MUDOU EM 10/12: o `<title>` do SVG era o único jeito de ver um
 * número — e ele demora um segundo a aparecer, some sozinho e mostra um
 * ponto de cada vez, o que é justamente o contrário do que serve num
 * gráfico de comparação. Agora uma faixa segue o mouse e mostra a temporada
 * inteira de todos os times em jogo de uma vez. E dá pra comparar até
 * quatro: acima disso a nuvem da liga vira sopa e nenhuma linha se lê.
 *
 * Tudo em SVG à mão: o projeto não tem biblioteca de gráficos, e colocar uma
 * por causa de três telas custaria mais do que desenhar.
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

  /* As cores dos comparados. Três, e não mais: a quarta linha já disputa
     atenção com a nuvem da liga, e aí ninguém lê nenhuma. O time principal
     fica no vermelho do site, sempre. */
  const CORES_CMP = ['#60a5fa', '#34d399', '#fbbf24'];
  const MAX_CMP = 3;

  /* Quem pediu menos movimento no sistema não quer um gráfico que se
     desenha sozinho toda vez que troca de time. */
  const SEM_ANIMACAO = window.matchMedia
    && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  let DADOS = null;
  let ligaAtual = '';
  let timeAtual = 0;
  let comparados = [];          // ids, no máximo MAX_CMP

  const api = async (url) => {
    const r = await fetch(url, { credentials: 'same-origin' });
    const j = await r.json();
    if (!r.ok || j.success === false) throw j;
    return j;
  };

  const timePorId = id => (DADOS?.times || []).find(t => t.id === Number(id));
  const corDe = id => id === timeAtual ? 'var(--red)' : CORES_CMP[comparados.indexOf(Number(id))] || '#94a3b8';

  /* ─── O balão que segue o mouse ───────────────────────────────────── */

  let tip = null;
  function balao() {
    if (tip) return tip;
    tip = document.createElement('div');
    tip.className = 'gx-tip';
    tip.setAttribute('role', 'status');
    document.body.appendChild(tip);
    return tip;
  }
  function mostrarBalao(html, ev) {
    const b = balao();
    b.innerHTML = html;
    b.classList.add('on');
    /* Perto da borda direita o balão sairia da tela; perto do topo, cobriria
       o próprio ponto. Ele vira de lado antes de qualquer um dos dois. */
    const larg = b.offsetWidth || 200, alt = b.offsetHeight || 80;
    let x = ev.clientX + 16, y = ev.clientY - alt - 12;
    if (x + larg > window.innerWidth - 8) x = ev.clientX - larg - 16;
    if (y < 8) y = ev.clientY + 18;
    b.style.left = Math.max(8, x) + 'px';
    b.style.top  = Math.max(8, y) + 'px';
  }
  function esconderBalao() { if (tip) tip.classList.remove('on'); }

  /**
   * Liga o balão num SVG: faixas invisíveis, uma por temporada, que pegam o
   * mouse em qualquer altura do gráfico.
   *
   * Pendurar o evento em cada bolinha obrigaria a acertar um alvo de 5px —
   * no celular, impossível; no desktop, irritante. A faixa inteira responde.
   */
  function ligarBalao(box, temps, px, conteudo, W, H, MT, MB) {
    const svg = box.querySelector('svg');
    if (!svg || !temps.length) return;

    const meia = temps.length > 1 ? (px(temps[1]) - px(temps[0])) / 2 : (W / 2);
    const ns = 'http://www.w3.org/2000/svg';
    const g = document.createElementNS(ns, 'g');

    const guia = document.createElementNS(ns, 'line');
    guia.setAttribute('class', 'gx-guia');
    guia.setAttribute('y1', MT); guia.setAttribute('y2', H - MB);
    guia.style.opacity = '0';
    g.appendChild(guia);

    temps.forEach(t => {
      const r = document.createElementNS(ns, 'rect');
      r.setAttribute('x', Math.max(0, px(t) - meia));
      r.setAttribute('y', MT);
      r.setAttribute('width', meia * 2);
      r.setAttribute('height', Math.max(1, H - MT - MB));
      r.setAttribute('fill', 'transparent');
      r.style.cursor = 'crosshair';
      const entrar = ev => {
        const html = conteudo(t);
        if (!html) return;
        guia.setAttribute('x1', px(t)); guia.setAttribute('x2', px(t));
        guia.style.opacity = '1';
        mostrarBalao(html, ev);
      };
      r.addEventListener('mouseenter', entrar);
      r.addEventListener('mousemove', entrar);
      r.addEventListener('mouseleave', () => { guia.style.opacity = '0'; esconderBalao(); });

      /* NO CELULAR NÃO HÁ MOUSE. Sem isto, o balão só existia pra quem está
         no computador — e metade da liga abre a página no telefone. O toque
         arrasta pelo gráfico como o mouse arrastaria; o preventDefault
         impede que o dedo role a página enquanto lê os números. */
      const doDedo = ev => {
        const p = ev.touches && ev.touches[0];
        if (!p) return;
        ev.preventDefault();
        entrar({ clientX: p.clientX, clientY: p.clientY });
      };
      r.addEventListener('touchstart', doDedo, { passive: false });
      r.addEventListener('touchmove',  doDedo, { passive: false });
      r.addEventListener('touchend', () => {
        // Some sozinho: no toque não existe "tirar o dedo de cima" devagar.
        setTimeout(() => { guia.style.opacity = '0'; esconderBalao(); }, 2200);
      });
      g.appendChild(r);
    });
    svg.appendChild(g);
  }

  /** A linha que se desenha ao entrar. Sem isso, três linhas aparecem de uma
   *  vez e não se sabe qual é qual até ler a legenda. */
  function animarLinhas(box) {
    if (SEM_ANIMACAO) return;
    box.querySelectorAll('polyline').forEach((p, i) => {
      let comp = 0;
      try { comp = p.getTotalLength(); } catch (e) { return; }
      if (!comp) return;
      p.style.strokeDasharray = comp;
      p.style.strokeDashoffset = comp;
      p.style.transition = 'stroke-dashoffset .75s cubic-bezier(.22,.61,.36,1)';
      p.style.transitionDelay = (i * 0.06) + 's';
      requestAnimationFrame(() => requestAnimationFrame(() => { p.style.strokeDashoffset = '0'; }));
    });
    box.querySelectorAll('circle').forEach((c, i) => {
      c.style.opacity = '0';
      c.style.transition = 'opacity .3s ease';
      c.style.transitionDelay = (0.3 + i * 0.03) + 's';
      requestAnimationFrame(() => requestAnimationFrame(() => { c.style.opacity = '1'; }));
    });
  }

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

    const estreito = (box.clientWidth || 760) < 560;
    const W = 760, H = estreito ? 700 : 320, ML = 34, MR = 14, MT = 14, MB = 26;
    const px = t => ML + (temps.length < 2 ? (W - ML - MR) / 2
                        : (W - ML - MR) * (temps.indexOf(t)) / (temps.length - 1));
    const py = p => MT + (H - MT - MB) * ((p - 1) / Math.max(1, maxTimes - 1));

    /* UMA RÉGUA SÓ, O GRÁFICO INTEIRO.
       A posição geral só passou a ser gravada da 6ª temporada em diante.
       Usar "a geral quando existe" misturava duas escalas no mesmo eixo. A
       posição na conferência existe em todas e é a que a tabela mostra. */
    const posDe = i => i.posicao;

    const porTime = {};
    DADOS.liga.forEach(i => { (porTime[i.team_id] = porTime[i.team_id] || []).push(i); });
    const serieDe = tid => (porTime[tid] || []).filter(i => temps.includes(i.temporada))
      .sort((a, b) => a.temporada - b.temporada);

    const emJogo = [timeAtual, ...comparados].filter(Boolean);

    /* A nuvem clareia quando há comparação: ela existe pra dar escala, não
       pra disputar com as linhas que a pessoa escolheu ver. */
    let fundo = '';
    Object.keys(porTime).forEach(tid => {
      if (emJogo.includes(Number(tid))) return;
      const pts = serieDe(tid).map(i => `${px(i.temporada).toFixed(1)},${py(posDe(i)).toFixed(1)}`);
      if (pts.length > 1) fundo += `<polyline points="${pts.join(' ')}" class="gx-outro${comparados.length ? ' fraco' : ''}"/>`;
    });

    // Os comparados primeiro, pro time principal ficar por cima de todos.
    let linhasCmp = '';
    comparados.forEach((tid, idx) => {
      const dele = serieDe(tid);
      if (dele.length < 2) return;
      const cor = CORES_CMP[idx];
      linhasCmp += `<polyline points="${dele.map(i => `${px(i.temporada).toFixed(1)},${py(posDe(i)).toFixed(1)}`).join(' ')}"
                      class="gx-cmp" style="stroke:${cor}"/>`
        + dele.map(i => `<circle cx="${px(i.temporada).toFixed(1)}" cy="${py(posDe(i)).toFixed(1)}" r="3.5"
                          fill="${cor}" stroke="#0b0b0f" stroke-width="1.2"/>`).join('');
    });

    const meus = serieDe(timeAtual);
    let linha = '', bolas = '';
    if (meus.length) {
      linha = `<polyline points="${meus.map(i => `${px(i.temporada).toFixed(1)},${py(posDe(i)).toFixed(1)}`).join(' ')}" class="gx-meu"/>`;
      bolas = meus.map(i => {
        const cor = COR[i.estagio] || COR.fora;
        const r = i.estagio === 'campeao' ? 6.5 : 5;
        return `<circle cx="${px(i.temporada).toFixed(1)}" cy="${py(posDe(i)).toFixed(1)}" r="${r}"
                  fill="${cor}" stroke="#0b0b0f" stroke-width="1.5"/>`;
      }).join('');
    }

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
        ${grade}${eixoX}${fundo}${linhasCmp}${linha}${bolas}
      </svg>`;

    animarLinhas(box);
    ligarBalao(box, temps, px, t => {
      const linhas = emJogo.map(tid => {
        const i = serieDe(tid).find(x => x.temporada === t);
        if (!i) return '';
        const nome = timePorId(tid)?.nome || '';
        return `<div class="gx-tip-linha">
            <i style="background:${corDe(tid)}"></i>
            <b>${esc(nome)}</b>
            <span>${i.posicao}º de ${i.times_na_liga}${i.geral ? ` · ${i.geral}º geral` : ''} · ${esc(i.estagio_label)}</span>
          </div>`;
      }).filter(Boolean).join('');
      return linhas ? `<div class="gx-tip-cab">Temporada ${t}</div>${linhas}` : '';
    }, W, H, MT, MB);
  }

  /* ─── Gráfico 2: a força do elenco ────────────────────────────────── */

  /* A posição final diz como o time TERMINOU; o OVR diz com o que ele
     JOGOU. Separar as duas perguntas é o ponto de ter os dois gráficos. */
  function desenharOvr() {
    const box = $('gxOvr');
    if (!box || !DADOS) return;
    const dados = DADOS.ovr || [];
    if (!dados.length) { box.innerHTML = '<div class="gx-vazio">Sem histórico de elenco nesta edição.</div>'; return; }

    const temps = DADOS.temporadas;
    const doTime = tid => dados.filter(o => o.team_id === tid).sort((a, b) => a.temporada - b.temporada);
    const meus = doTime(timeAtual);
    if (!meus.length) { box.innerHTML = '<div class="gx-vazio">Este time não tem elenco registrado nesta edição.</div>'; return; }

    // A média da liga por temporada: o OVR sobe com a liga inteira ao longo
    // das edições, então subir sozinho não quer dizer nada sem ela.
    const soma = {}, cont = {};
    dados.forEach(o => { soma[o.temporada] = (soma[o.temporada] || 0) + o.media; cont[o.temporada] = (cont[o.temporada] || 0) + 1; });

    const emJogo = [timeAtual, ...comparados].filter(Boolean);
    const vals = dados.map(o => o.media).concat(meus.map(o => o.teto));
    const min = Math.floor(Math.min(...vals) - 1), max = Math.ceil(Math.max(...vals) + 1);

    const estreito = (box.clientWidth || 760) < 560;
    const W = 760, H = estreito ? 560 : 280, ML = 32, MR = 14, MT = 14, MB = 26;
    const px = t => ML + (temps.length < 2 ? (W - ML - MR) / 2
                        : (W - ML - MR) * temps.indexOf(t) / (temps.length - 1));
    const py = v => MT + (H - MT - MB) * (1 - (v - min) / Math.max(1, max - min));

    const linhaDe = (pts, cls, estilo) => pts.length > 1
      ? `<polyline points="${pts.join(' ')}" class="${cls}"${estilo ? ` style="${estilo}"` : ''}/>` : '';

    const pMedia = temps.filter(t => cont[t]).map(t => `${px(t).toFixed(1)},${py(soma[t] / cont[t]).toFixed(1)}`);
    const pMeu   = meus.map(o => `${px(o.temporada).toFixed(1)},${py(o.media).toFixed(1)}`);
    const pTeto  = meus.map(o => `${px(o.temporada).toFixed(1)},${py(o.teto).toFixed(1)}`);

    let cmp = '';
    comparados.forEach((tid, idx) => {
      const d = doTime(tid);
      if (d.length < 2) return;
      cmp += linhaDe(d.map(o => `${px(o.temporada).toFixed(1)},${py(o.media).toFixed(1)}`),
                     'gx-cmp', `stroke:${CORES_CMP[idx]}`);
    });

    const bolas = meus.map(o => `<circle cx="${px(o.temporada).toFixed(1)}" cy="${py(o.media).toFixed(1)}" r="4" class="gx-bolaOvr"/>`).join('');

    const guias = [min, Math.round((min + max) / 2), max].filter((v, i, a) => a.indexOf(v) === i);
    const grade = guias.map(v =>
      `<line x1="${ML}" y1="${py(v)}" x2="${W - MR}" y2="${py(v)}" class="gx-grade"/>
       <text x="${ML - 6}" y="${py(v) + 3.5}" class="gx-eixo" text-anchor="end">${v}</text>`).join('');

    const passo = Math.ceil(temps.length / 8);
    const eixoX = temps.filter((_, i) => i % passo === 0 || i === temps.length - 1)
      .map(t => `<text x="${px(t)}" y="${H - 8}" class="gx-eixo" text-anchor="middle">T${t}</text>`).join('');

    box.innerHTML = `<svg viewBox="0 0 ${W} ${H}" class="gx-svg" preserveAspectRatio="xMidYMid meet">
        ${grade}${eixoX}
        ${linhaDe(pMedia, 'gx-media')}
        ${linhaDe(pTeto, 'gx-teto')}
        ${cmp}
        ${linhaDe(pMeu, 'gx-meu')}
        ${bolas}
      </svg>`;

    animarLinhas(box);
    ligarBalao(box, temps, px, t => {
      const linhas = emJogo.map(tid => {
        const o = doTime(tid).find(x => x.temporada === t);
        if (!o) return '';
        const nome = timePorId(tid)?.nome || '';
        const ehMeu = tid === timeAtual;
        return `<div class="gx-tip-linha">
            <i style="background:${corDe(tid)}"></i>
            <b>${esc(nome)}</b>
            <span>elenco ${o.media.toFixed(1)}${ehMeu ? ` · melhor ${o.teto}` : ''} · ${o.jogadores} jogadores</span>
          </div>`;
      }).filter(Boolean).join('');
      const m = cont[t] ? (soma[t] / cont[t]).toFixed(1) : null;
      return linhas
        ? `<div class="gx-tip-cab">Temporada ${t}</div>${linhas}`
          + (m ? `<div class="gx-tip-rodape">média da liga: ${m}</div>` : '')
        : '';
    }, W, H, MT, MB);
  }

  /* ─── Gráfico 3: os pontos e de onde vieram ───────────────────────── */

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
    const W = 760, H = estreito ? 640 : 300, ML = 30, MR = 14, MT = 14, MB = 26;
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
      [['p_regular', '#475569'], ['p_playoff', '#60a5fa'], ['p_premios', '#fbbf24']].forEach(([k, cor]) => {
        const v = it[k] || 0;
        if (v <= 0) return;
        const h = alt(v);
        y -= h;
        bloco += `<rect x="${x.toFixed(1)}" y="${y.toFixed(1)}" width="${larg.toFixed(1)}" height="${h.toFixed(1)}"
                        fill="${cor}" rx="2" class="gx-barra" style="transform-origin:${(x + larg / 2).toFixed(1)}px ${(H - MB)}px"/>`;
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

    // As barras sobem do chão, na ordem das temporadas.
    if (!SEM_ANIMACAO) {
      box.querySelectorAll('.gx-barra').forEach((r, i) => {
        r.style.transform = 'scaleY(0)';
        r.style.transition = 'transform .5s cubic-bezier(.22,.61,.36,1)';
        r.style.transitionDelay = (i * 0.025) + 's';
        requestAnimationFrame(() => requestAnimationFrame(() => { r.style.transform = 'scaleY(1)'; }));
      });
    }
    animarLinhas(box);

    const temps = serie.map(s => s.temporada);
    const pxT = t => px(temps.indexOf(t)) + larg / 2;
    ligarBalao(box, temps, pxT, t => {
      const it = serie.find(x => x.temporada === t);
      if (!it) return '';
      const m = mediaPorT[t];
      const parte = (rot, v, cor) => v > 0
        ? `<div class="gx-tip-linha"><i style="background:${cor}"></i><b>${rot}</b><span>${v}</span></div>` : '';
      return `<div class="gx-tip-cab">Temporada ${t} — ${it.pontos} pontos</div>`
        + parte('Campanha', it.p_regular, '#475569')
        + parte('Playoff', it.p_playoff, '#60a5fa')
        + parte('Prêmios', it.p_premios, '#fbbf24')
        + (m != null ? `<div class="gx-tip-rodape">média da liga: ${Number(m).toFixed(1)}</div>` : '');
    }, W, H, MT, MB);
  }


  /* ─── Gráfico 4: a subida no ranking geral ────────────────────────── */

  /* A TRAJETÓRIA DIZ COMO FOI CADA TEMPORADA; ISTO DIZ ONDE ISSO DEIXOU O
     TIME. São perguntas diferentes: dá pra terminar em 3º e continuar caindo
     no ranking, porque o ranking é a soma da edição inteira e os outros não
     pararam. É a tela de Rankings, temporada a temporada.
     
     A régua é a mesma de lá (api/history-points.php): pontos acumulados,
     desempate por títulos e depois pelo nome. Calculado aqui porque o
     payload já traz tudo — pedir de novo ao servidor seria perguntar o que
     já está em mãos, e com o risco de as duas contas divergirem um dia. */
  function rankingPorTemporada() {
    if (!DADOS) return { linhas: {}, total: 0 };
    const temps = DADOS.temporadas;
    const nomeDe = id => timePorId(id)?.nome || String(id);

    const acc = {};      // team_id -> { pts, titulos }
    const linhas = {};   // team_id -> [{temporada, posicao, pontos, titulos}]
    let total = 0;

    temps.forEach(t => {
      DADOS.liga.filter(i => i.temporada === t).forEach(i => {
        const a = acc[i.team_id] || (acc[i.team_id] = { pts: 0, titulos: 0 });
        a.pts += i.pontos;
        if (i.estagio === 'campeao') a.titulos += 1;
      });

      const ordem = Object.keys(acc).map(Number).sort((x, y) =>
        acc[y].pts - acc[x].pts
        || acc[y].titulos - acc[x].titulos
        || nomeDe(x).localeCompare(nomeDe(y)));

      total = Math.max(total, ordem.length);
      ordem.forEach((tid, idx) => {
        (linhas[tid] = linhas[tid] || []).push({
          temporada: t, posicao: idx + 1, pontos: acc[tid].pts, titulos: acc[tid].titulos,
        });
      });
    });
    return { linhas, total };
  }

  function desenharRanking() {
    const box = $('gxRanking');
    if (!box || !DADOS) return;

    const temps = DADOS.temporadas;
    if (!temps.length) { box.innerHTML = '<div class="gx-vazio">Sem temporadas nesta edição.</div>'; return; }

    const { linhas, total } = rankingPorTemporada();
    if (!linhas[timeAtual]) {
      box.innerHTML = '<div class="gx-vazio">Este time não pontuou nesta edição.</div>';
      return;
    }

    const emJogo = [timeAtual, ...comparados].filter(Boolean);
    const estreito = (box.clientWidth || 760) < 560;
    const W = 760, H = estreito ? 700 : 320, ML = 34, MR = 14, MT = 14, MB = 26;
    const px = t => ML + (temps.length < 2 ? (W - ML - MR) / 2
                        : (W - ML - MR) * temps.indexOf(t) / (temps.length - 1));
    const py = p => MT + (H - MT - MB) * ((p - 1) / Math.max(1, total - 1));

    const pontos = arr => arr.map(r => `${px(r.temporada).toFixed(1)},${py(r.posicao).toFixed(1)}`);

    let fundo = '';
    Object.keys(linhas).forEach(tid => {
      if (emJogo.includes(Number(tid))) return;
      const p = pontos(linhas[tid]);
      if (p.length > 1) fundo += `<polyline points="${p.join(' ')}" class="gx-outro${comparados.length ? ' fraco' : ''}"/>`;
    });

    let cmp = '';
    comparados.forEach((tid, idx) => {
      const d = linhas[tid];
      if (!d || d.length < 2) return;
      const cor = CORES_CMP[idx];
      cmp += `<polyline points="${pontos(d).join(' ')}" class="gx-cmp" style="stroke:${cor}"/>`;
    });

    const meus = linhas[timeAtual];
    const linha = meus.length > 1
      ? `<polyline points="${pontos(meus).join(' ')}" class="gx-meu"/>` : '';
    /* O pódio ganha cor: subir de 20º pra 12º é bom, mas a pergunta que o
       GM faz é se chegou em cima. */
    const bolas = meus.map(r => {
      const cor = r.posicao === 1 ? '#fbbf24' : r.posicao <= 3 ? '#cbd5e1' : 'var(--red)';
      return `<circle cx="${px(r.temporada).toFixed(1)}" cy="${py(r.posicao).toFixed(1)}"
                r="${r.posicao === 1 ? 6 : 4.5}" fill="${cor}" stroke="#0b0b0f" stroke-width="1.4"/>`;
    }).join('');

    const guias = [1, Math.round(total / 2), total].filter((v, i, a) => a.indexOf(v) === i);
    const grade = guias.map(p =>
      `<line x1="${ML}" y1="${py(p)}" x2="${W - MR}" y2="${py(p)}" class="gx-grade"/>
       <text x="${ML - 6}" y="${py(p) + 3.5}" class="gx-eixo" text-anchor="end">${p}º</text>`).join('');

    const passo = Math.ceil(temps.length / 8);
    const eixoX = temps.filter((_, i) => i % passo === 0 || i === temps.length - 1)
      .map(t => `<text x="${px(t)}" y="${H - 8}" class="gx-eixo" text-anchor="middle">T${t}</text>`).join('');

    box.innerHTML = `<svg viewBox="0 0 ${W} ${H}" class="gx-svg" preserveAspectRatio="xMidYMid meet">
        ${grade}${eixoX}${fundo}${cmp}${linha}${bolas}
      </svg>`;

    animarLinhas(box);
    ligarBalao(box, temps, px, t => {
      const corpo = emJogo.map(tid => {
        const r = (linhas[tid] || []).find(x => x.temporada === t);
        if (!r) return '';
        return `<div class="gx-tip-linha">
            <i style="background:${corDe(tid)}"></i>
            <b>${esc(timePorId(tid)?.nome || '')}</b>
            <span>${r.posicao}º de ${total} · ${r.pontos} pts${r.titulos ? ` · ${r.titulos} título${r.titulos > 1 ? 's' : ''}` : ''}</span>
          </div>`;
      }).filter(Boolean).join('');
      return corpo ? `<div class="gx-tip-cab">Ranking ao fim da T${t}</div>${corpo}` : '';
    }, W, H, MT, MB);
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

  /* ─── Os times em comparação ──────────────────────────────────────── */

  function pintarComparados() {
    const faixa = $('gxCmp');
    if (!faixa) return;

    const chips = comparados.map((tid, i) => {
      const t = timePorId(tid);
      if (!t) return '';
      return `<span class="gx-chip" style="--c:${CORES_CMP[i]}">
          <img src="${esc(t.logo)}" alt="" onerror="this.src='/img/default-team.png'">
          ${esc(t.curto || t.nome)}
          <button type="button" data-tira="${tid}" title="tirar da comparação">×</button>
        </span>`;
    }).join('');

    const podeMais = comparados.length < MAX_CMP;
    const opcoes = (DADOS?.times || [])
      .filter(t => t.id !== timeAtual && !comparados.includes(t.id))
      .map(t => `<option value="${t.id}">${esc(t.nome)}</option>`).join('');

    faixa.innerHTML = chips + (podeMais
      ? `<select id="gxAdd" class="gx-add"><option value="0">+ comparar com…</option>${opcoes}</select>`
      : `<span class="gx-limite">máximo de ${MAX_CMP + 1} times</span>`);

    faixa.querySelectorAll('[data-tira]').forEach(b =>
      b.addEventListener('click', () => {
        comparados = comparados.filter(x => x !== Number(b.dataset.tira));
        redesenhar();
      }));

    $('gxAdd')?.addEventListener('change', e => {
      const id = Number(e.target.value);
      if (id && !comparados.includes(id) && comparados.length < MAX_CMP) {
        comparados.push(id);
        redesenhar();
      }
    });
  }

  /** Comparar não precisa de outra ida ao servidor: a liga inteira já veio. */
  function redesenhar() {
    pintarComparados();
    desenharTrajetoria();
    desenharRanking();
    desenharOvr();
  }

  /* ─── A liga inteira, temporada a temporada ────────────────────────
     Uma célula por time e temporada, com a posição escrita dentro. A cor é
     uma rampa divergente — azul em cima, cinza no meio, vermelho embaixo —
     e não carrega informação sozinha: o número está sempre lá.

     As duas rampas foram conferidas uma a uma pelo contraste do número
     contra a própria célula (pior caso 4,7:1 no claro, 4,65:1 no escuro).
     A escura não é a clara invertida: no fundo escuro o meio precisa
     RECUAR, senão um 8º lugar brilha mais que um 1º. */
  const GD_CLARA  = ["#0e3d7e","#314c89","#495d95","#5e6da0","#737fac","#8790b7","#9ba2c3","#afb5cf","#c3c8da","#d8dbe6","#eceff2","#e6dadb","#e0c5c4","#d8b1ad","#d09d97","#c78982","#bd756d","#ad5c53","#a84d45","#9c3732","#8f1f20"];
  const GD_TCLARA = ["#ffffff","#ffffff","#ffffff","#ffffff","#141414","#141414","#141414","#141414","#141414","#141414","#141414","#141414","#141414","#141414","#141414","#141414","#141414","#ffffff","#ffffff","#ffffff","#ffffff"];
  const GD_ESCURA = ["#84b9f3","#7dabde","#769dca","#6e90b6","#6782a3","#607590","#58687d","#505c6b","#48505a","#404448","#383838","#4a3d3c","#5b4240","#6d4745","#7e4b49","#90504d","#a25451","#b45856","#cc605f","#d85f5f","#eb6263"];
  const GD_TESC   = ["#141414","#141414","#141414","#141414","#141414","#ffffff","#ffffff","#ffffff","#ffffff","#ffffff","#ffffff","#ffffff","#ffffff","#ffffff","#ffffff","#ffffff","#ffffff","#ffffff","#141414","#141414","#141414"];

  let gdModo = 'conf', gdOrd = 'conf';

  /* O tema sai da luminância do próprio painel: assim vale pra qualquer
     jeito que o site use pra trocar de tema, hoje e depois. */
  function gdEscuro() {
    const el = $('gxGrade') || document.body;
    const m = getComputedStyle(el).backgroundColor.match(/[\d.]+/g);
    if (!m) return true;
    const [r, g, b] = m.map(Number).map(v => { v /= 255; return v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; });
    return (0.2126 * r + 0.7152 * g + 0.0722 * b) < 0.35;
  }

  function desenharGrade() {
    const caixa = $('gxGrade');
    if (!caixa || !DADOS || !DADOS.liga) return;

    const esc2 = DADOS && gdEscuro();
    const RAMPA = esc2 ? GD_ESCURA : GD_CLARA;
    const TINTA = esc2 ? GD_TESC : GD_TCLARA;

    const temps = (DADOS.temporadas || []).slice().sort((a, b) => a - b);
    if (!temps.length) { caixa.innerHTML = '<div class="gx-vazio">Sem temporadas nesta edição.</div>'; return; }

    /* No modo ranking a posição não vem da temporada: vem do acumulado da
       edição até ali. É a mesma conta do gráfico de subida no ranking. */
    const rk = gdModo === 'rank' ? rankingPorTemporada() : null;
    const noRank = (tid, n) => rk?.linhas[tid]?.find(x => x.temporada === n)?.posicao ?? null;

    /* Indexa por time e temporada. */
    const porTime = new Map();
    DADOS.liga.forEach(r => {
      if (!porTime.has(r.team_id)) porTime.set(r.team_id, {});
      porTime.get(r.team_id)[r.temporada] = r;
    });

    const linhas = DADOS.times.map(t => {
      const m = porTime.get(t.id) || {};
      const conf = temps.map(n => m[n]?.posicao).filter(Boolean);
      const ger  = temps.map(n => m[n]?.geral).filter(Boolean);
      const rnk  = temps.map(n => noRank(t.id, n)).filter(Boolean);
      const ult  = temps.slice(-5).map(n => m[n]?.geral ?? m[n]?.posicao).filter(Boolean);
      const med = a => a.length ? a.reduce((x, y) => x + y, 0) / a.length : null;
      return {
        ...t, cels: m,
        lado: (temps.map(n => m[n]?.conferencia).find(Boolean) || ''),
        medConf: med(conf), medGer: med(ger), medRank: med(rnk), recente: med(ult),
      };
    }).filter(t => Object.keys(t.cels).length || noRank(t.id, temps[temps.length - 1]));

    if (!linhas.length) { caixa.innerHTML = '<div class="gx-vazio">Esta edição ainda não tem classificação registrada.</div>'; return; }

    if (gdOrd === 'conf')    linhas.sort((a, b) => String(a.lado).localeCompare(String(b.lado)) || (a.medConf ?? 99) - (b.medConf ?? 99));
    if (gdOrd === 'media')   linhas.sort((a, b) => {
      const v = x => gdModo === 'rank' ? (x.medRank ?? 99) : gdModo === 'conf' ? (x.medConf ?? 99) : (x.medGer ?? x.medConf ?? 99);
      return v(a) - v(b);
    });
    if (gdOrd === 'recente') linhas.sort((a, b) => (a.recente ?? 99) - (b.recente ?? 99));

    /* O máximo da escala é o tamanho real da liga, não um número fixo:
       a conferência tem metade dos times, o geral tem todos. */
    const nTimes = linhas.length;
    const max = gdModo === 'conf' ? Math.max(2, Math.ceil(nTimes / 2))
              : gdModo === 'rank' ? Math.max(2, rk?.total || nTimes)
              : Math.max(2, nTimes);
    const passo = v => Math.max(0, Math.min(20, Math.round((v - 1) / (max - 1) * 20)));

    const cab = '<th class="gd-t">Time</th>' + temps.map(n => '<th>T' + n + '</th>').join('')
      + '<th class="gd-md">Média</th>';

    const corpo = linhas.map(t => {
      const cels = temps.map(n => {
        const r = t.cels[n];
        const rp = gdModo === 'rank' ? noRank(t.id, n) : null;
        const v = gdModo === 'rank' ? rp : r ? (gdModo === 'conf' ? r.posicao : r.geral) : null;
        if (!v) return '<td class="gd-c vz" title="' + esc(t.nome) + ' · T' + n + ' · sem registro">–</td>';
        const p = passo(v);
        const tit = esc(t.nome) + ' · T' + n + ' · '
          + (gdModo === 'rank'
             ? rp + 'º no ranking da liga'
             : r.posicao + 'º' + (r.conferencia ? ' no ' + esc(r.conferencia) : '')
               + (r.geral ? ' · ' + r.geral + 'º geral' : ''));
        return '<td class="gd-c" title="' + tit + '" style="background:' + RAMPA[p] + ';color:' + TINTA[p] + '">' + v + '</td>';
      }).join('');
      const md = gdModo === 'conf' ? t.medConf : gdModo === 'rank' ? t.medRank : t.medGer;
      return '<tr><td class="gd-t"><span class="gd-tm">'
        + '<img src="' + esc(t.logo) + '" alt="" onerror="this.src=\'/img/default-team.png\'">'
        + '<span class="gd-nm">' + esc(t.nome) + '</span>'
        + (t.lado ? '<span class="gd-lado">' + esc(String(t.lado).slice(0, 1)) + '</span>' : '')
        + '</span></td>' + cels
        + '<td class="gd-md">' + (md ? md.toFixed(1) + 'º' : '–') + '</td></tr>';
    }).join('');

    caixa.innerHTML = '<table><thead><tr>' + cab + '</tr></thead><tbody>' + corpo + '</tbody></table>';

    const barra = $('gdBarra');
    if (barra) barra.innerHTML = RAMPA.map(c => '<i style="background:' + c + '"></i>').join('');
  }

  /* ─── Carregar e trocar ───────────────────────────────────────────── */

  /* SÓ A ELITE TEM GRÁFICO (10/12/2026).
   *
   * Decisão da liga: se todo mundo tem tudo, ninguém batalha pra subir. A
   * história do time vira uma das coisas que se ganha chegando na principal.
   *
   * O painel não some: fica o aviso dizendo que é da ELITE. Sumir em silêncio
   * não premeia ninguém — quem está na NEXT precisa ver o que está perdendo
   * pra querer subir. E os rankings e o "Perguntar à liga" continuam valendo
   * pras quatro ligas. */
  const LIGA_COM_GRAFICO = 'ELITE';

  function mostrarAviso(liga) {
    const bloqueada = liga !== LIGA_COM_GRAFICO;
    const so = $('gxSoElite'), corpo = $('gxCorpo');
    if (so)    so.hidden = !bloqueada;
    if (corpo) corpo.hidden = bloqueada;
    /* O título fica — é ele que mostra o que se ganha subindo. O seletor de
       time, não: escolher um time pra ver um gráfico que não vai aparecer. */
    const sel = document.querySelector('#gxPainel .gx-sel');
    if (sel) sel.style.display = bloqueada ? 'none' : '';
    return bloqueada;
  }

  async function carregar(liga, teamId) {
    ligaAtual = liga;
    /* Nem chega a pedir o histórico: liga sem gráfico não gasta consulta. */
    if (mostrarAviso(liga)) { DADOS = null; comparados = []; return; }

    const alvo = $('gxTrajetoria');
    if (alvo) alvo.innerHTML = '<div class="gx-vazio">Carregando…</div>';
    try {
      DADOS = await api(`/api/stats-historico.php?league=${encodeURIComponent(liga)}&team_id=${encodeURIComponent(teamId || 0)}`);
      ligaAtual = liga;
      timeAtual = Number(teamId || 0);
      pintarSeletor();
      pintarComparados();
      desenharResumo();
      desenharTrajetoria();
      desenharRanking();
      desenharOvr();
      desenharPontos();
      desenharGrade();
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

    $('gdModo')?.addEventListener('click', e => {
      const b = e.target.closest('button'); if (!b) return;
      gdModo = b.dataset.m;
      [...e.currentTarget.children].forEach(x => x.setAttribute('aria-pressed', x === b));
      desenharGrade();
    });
    $('gdOrd')?.addEventListener('click', e => {
      const b = e.target.closest('button'); if (!b) return;
      gdOrd = b.dataset.o;
      [...e.currentTarget.children].forEach(x => x.setAttribute('aria-pressed', x === b));
      desenharGrade();
    });

    $('gxTime')?.addEventListener('change', e => {
      comparados = [];   // trocar de time zera a comparação: era com o outro
      carregar(ligaAtual, Number(e.target.value));
    });

    /* As abas de liga mandam no gráfico também: ver o ranking de uma liga
       com o gráfico de outra seria duas telas no mesmo lugar. */
    document.querySelectorAll('.league-tab').forEach(b =>
      b.addEventListener('click', () => {
        const l = b.dataset.league;
        if (l && l !== ligaAtual) {
          comparados = [];
          carregar(l, l === (raiz.dataset.minhaLiga || '') ? meu : 0);
        }
      }));

    /* Girar o telefone atravessa o corte de 560px: sem isto o gráfico fica
       com a altura da orientação anterior até alguém trocar de time. */
    let t = null;
    window.addEventListener('resize', () => {
      clearTimeout(t);
      t = setTimeout(() => { if (DADOS) { desenharTrajetoria(); desenharRanking(); desenharOvr(); desenharPontos(); } }, 180);
    });
    window.addEventListener('scroll', esconderBalao, { passive: true });

    carregar(liga, meu);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', iniciar);
  } else {
    iniciar();
  }
})();
