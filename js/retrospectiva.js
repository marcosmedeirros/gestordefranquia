/* ──────────────────────────────────────────────────────────────────────────
   RETROSPECTIVA DO ANO — o popup.
   Pega api/retrospectiva.php e monta os cartões. Não escreve nada em lugar
   nenhum: só lê, desenha, e no fim oferece um texto pronto pra copiar.

   A ORDEM DOS CARTÕES É DE PROPÓSITO: a retrospectiva é DELE. Os cartões
   pessoais vêm primeiro e são a maioria; os da liga entram depois, e sempre
   comparados com o número dele ("você entrou com X dos Y"). Trocar essa ordem
   transforma a coisa num relatório da liga, que é o que ela NÃO é.
   ────────────────────────────────────────────────────────────────────────── */
(function () {
  'use strict';

  var dados = null, atual = 0, total = 0;
  var fundo, deck, pontos, conta, btAnt, btProx;

  /* Até quando a rolagem é NOSSA e o ouvinte de scroll tem que ficar quieto.
     Sem isto, apertar a seta duas vezes rápido não anda dois cartões: a
     rolagem suave ainda está no meio do caminho, o ouvinte lê uma posição
     intermediária e devolve `atual` pra trás, engolindo a segunda tecla. */
  var nossaRolagemAte = 0;

  /* ── formatação ──────────────────────────────────────────────────────── */
  function n(v) { return Number(v || 0).toLocaleString('pt-BR'); }

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
    });
  }

  /* Segundos viram "981 h 14 min", "23 min 55 s" ou "48 s". */
  function dur(seg) {
    seg = Math.round(Number(seg) || 0);
    var h = Math.floor(seg / 3600), m = Math.floor((seg % 3600) / 60), s = seg % 60;
    if (h) return n(h) + ' h ' + m + ' min';
    if (m) return m + ' min ' + s + ' s';
    return s + ' s';
  }

  /* O relógio de um jogo na lista. Um jogo de um-por-dia não tem hora
     nenhuma gravada, e um jogo jogado UMA vez só não tem intervalo pra medir:
     nos dois casos escrever "0 s" seria mentira, então não escreve. */
  function tempoDoJogo(j) {
    if (j.diario) return 'uma por dia';
    if (!j.seg) return 'sem medida';
    return dur(j.seg);
  }

  function mes(mm) {
    var nomes = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho',
                 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
    return nomes[parseInt(mm, 10) - 1] || '';
  }

  /* ── pedaços de cartão ───────────────────────────────────────────────── */
  function card(o) {
    var num = o.num == null ? '' :
      '<div class="retro-num">' + o.num +
      (o.numSub ? '<small>' + o.numSub + '</small>' : '') + '</div>';
    return '<article class="retro-card' + (o.liga ? ' liga' : '') + '">' +
      '<div class="retro-faixa" aria-hidden="true"></div>' +
      '<div class="retro-conteudo">' +
      '<span class="retro-tag' + (o.liga ? ' cinza' : '') + '"><i>' + o.tag + '</i></span>' +
      (o.olho ? '<p class="retro-olho">' + o.olho + '</p>' : '') +
      num +
      (o.h1 ? '<h2 class="retro-h1">' + o.h1 + '</h2>' : '') +
      (o.h2 ? '<h3 class="retro-h2">' + o.h2 + '</h3>' : '') +
      (o.corpo || '') +
      (o.nota ? '<p class="retro-nota">' + o.nota + '</p>' : '') +
      '</div></article>';
  }

  /* Lista com barra proporcional atrás do número. */
  function rank(itens, limite) {
    itens = itens.slice(0, limite || 7);
    if (!itens.length) return '';
    var maior = Math.max.apply(null, itens.map(function (x) { return Number(x[2]) || 0; })) || 1;
    return '<ul class="retro-lista">' + itens.map(function (it, i) {
      var largura = ((Number(it[2]) || 0) / maior * 100).toFixed(1);
      return '<li class="' + (i ? '' : 'top') + '">' +
        '<span class="fundo" style="width:' + largura + '%"></span>' +
        '<span class="pos">' + (i + 1) + '</span>' +
        '<span class="quem">' + esc(it[0]) + (it[1] ? '<em>' + esc(it[1]) + '</em>' : '') + '</span>' +
        '<span class="val">' + (typeof it[2] === 'number' ? n(it[2]) : esc(it[2])) + '</span></li>';
    }).join('') + '</ul>';
  }

  function grade(itens) {
    return '<div class="retro-grade">' + itens.map(function (it) {
      return '<div><strong>' + (typeof it[0] === 'number' ? n(it[0]) : it[0]) +
        '</strong><span>' + esc(it[1]) + '</span></div>';
    }).join('') + '</div>';
  }

  /* O gráfico da pontuação, uma linha por temporada, cortada por sprint. */
  function spark(sprints) {
    var chaves = Object.keys(sprints || {}).sort(function (a, b) { return a - b; });
    var serie = [], cortes = [];
    chaves.forEach(function (k) {
      if (serie.length) cortes.push(serie.length);
      serie = serie.concat(sprints[k].map(Number));
    });
    if (serie.length < 2) return '';

    var L = 400, A = 80, passo = L / (serie.length - 1);
    var maior = Math.max.apply(null, serie) || 1;
    var pt = function (v, i) { return [i * passo, A - 8 - (v / maior) * (A - 20)]; };
    var d = serie.map(function (v, i) {
      var p = pt(v, i);
      return (i ? 'L' : 'M') + p[0].toFixed(1) + ' ' + p[1].toFixed(1);
    }).join(' ');
    var pico = pt(maior, serie.indexOf(maior));
    var divisores = cortes.map(function (c) {
      return '<path d="M' + ((c - .5) * passo).toFixed(1) + ' 0V' + A +
        '" stroke="#2a2a2a" stroke-width="1" stroke-dasharray="3 3"/>';
    }).join('');

    return '<div class="retro-spark">' +
      '<svg viewBox="0 0 ' + L + ' ' + A + '" preserveAspectRatio="none" role="img" ' +
      'aria-label="Pontuação temporada a temporada, pico de ' + maior + ' pontos">' +
      '<path d="' + d + ' L' + ((serie.length - 1) * passo).toFixed(1) + ' ' + A + ' L0 ' + A +
      ' Z" fill="rgba(252,0,37,.17)"/>' + divisores +
      '<path d="' + d + '" fill="none" stroke="#fc0025" stroke-width="2.6" stroke-linejoin="round"/>' +
      '<circle cx="' + pico[0].toFixed(1) + '" cy="' + pico[1].toFixed(1) + '" r="4.5" fill="#ff3d59"/>' +
      '</svg><div class="retro-spark-eixo">' +
      '<span>' + (chaves.length > 1 ? 'Sprint ' + chaves[0] : 'primeira temporada') + '</span>' +
      '<span>pico de ' + maior + ' pts</span>' +
      (chaves.length > 1 ? '<span>Sprint ' + chaves[chaves.length - 1] + '</span>' : '') +
      '</div></div>';
  }

  /* ── o texto de copiar ───────────────────────────────────────────────── */
  function textoDeCompartilhar(eu, lg) {
    var L = [];
    var maisJogado = eu.jogos[0];
    var maisTempo = eu.jogos.slice().sort(function (a, b) { return b.seg - a.seg; })[0];

    L.push('RETROSPECTIVA FBA ' + (lg.ano || 2026) + ' — ' + eu.gm);
    L.push(eu.time + ' · ' + eu.liga);
    L.push('');
    L.push(eu.temporadas + ' temporadas jogadas · ' + n(eu.pontos) + ' pontos (melhor: ' + eu.melhor + ')');
    L.push(eu.titulos + (eu.titulos === 1 ? ' título' : ' títulos') +
           ' · ' + eu.vices + (eu.vices === 1 ? ' vice' : ' vices') +
           ' · ' + eu.mvps + ' MVP' + (eu.mvps === 1 ? '' : 's'));
    L.push(n(eu.trocas) + ' trocas fechadas, com ' + eu.diferentes + ' dos ' + eu.times_na_liga + ' times da liga');
    if (eu.parceiros.length) {
      L.push('Parceiro de mesa: ' + eu.parceiros[0].time + ' (' + eu.parceiros[0].n + ' trocas)');
    }
    L.push('Elenco: ' + eu.elenco + ' jogadores, OVR médio ' +
           String(eu.ovr_medio).replace('.', ',') +
           (eu.estrela ? ' · ' + eu.estrela + ' (' + eu.estrela_ovr + ')' : ''));
    L.push(eu.picks + ' picks na mão');
    L.push('');
    L.push(dur(eu.seg) + ' no menu Games · ' + n(eu.jogadas) + ' partidas em ' + eu.jogos.length + ' jogos');
    if (maisJogado) L.push('Mais jogado: ' + maisJogado.nome + ' (' + n(maisJogado.jogadas) + ' partidas)');
    if (maisTempo && maisTempo.seg) L.push('Mais tempo: ' + maisTempo.nome + ' (' + dur(maisTempo.seg) + ')');
    if (eu.copero_gols) L.push('Copero: ' + n(eu.copero_gols) + ' gols em ' + eu.copero_carreiras + ' carreiras');
    L.push('');
    L.push('A liga em ' + (lg.ano || 2026) + ': ' + n(lg.gms) + ' GMs, ' + n(lg.fechadas) +
           ' trocas, ' + dur(lg.seg_games) + ' de Games.');
    L.push('fbabrasil.com.br');
    return L.join('\n');
  }

  /* ── os cartões ──────────────────────────────────────────────────────── */
  function montar(eu, lg) {
    var cards = [];
    var primeiro = esc(String(eu.gm).split(' ')[0]);
    var fav = eu.jogos[0];
    var favNaLiga = null;
    if (fav) {
      for (var i = 0; i < lg.jogos.length; i++) {
        if (lg.jogos[i].nome === fav.nome) { favNaLiga = lg.jogos[i]; break; }
      }
    }
    var diariosNomes = ['Termo', 'Bomba', 'Quem sou eu', 'Quiz do dia', 'Memória', 'Termo Dueto'];
    var diarios = eu.jogos.filter(function (j) { return diariosNomes.indexOf(j.nome) >= 0; });
    var somaDiarios = diarios.reduce(function (a, j) { return a + j.jogadas; }, 0);
    var maisTempo = eu.jogos.slice().sort(function (a, b) { return b.seg - a.seg; })[0];
    var meuCampeao = null;
    for (var k = 0; k < lg.campeoes.length; k++) {
      if (lg.campeoes[k].liga === eu.liga) { meuCampeao = lg.campeoes[k]; break; }
    }

    /* 1 — capa */
    cards.push(card({
      tag: String(lg.ano || 2026),
      olho: 'Fantasy Basketball Association',
      h1: 'A sua<br>retrospectiva',
      corpo: '<p class="retro-nota" style="font-size:16px"><b>' + esc(eu.gm) + '</b> ' +
             '<span class="retro-chip"><i>' + esc(eu.liga) + '</i></span><br>' +
             esc(eu.time) + ' — GM desde ' + esc(eu.entrou) + '.</p>',
      nota: 'Arraste pro lado, use as setas do teclado ou os botões embaixo. ' +
            'No último cartão tem um resumo pronto pra copiar.'
    }));

    /* 2 — quando chegou */
    cards.push(card({
      tag: 'Você', olho: 'Quando você chegou',
      num: n(eu.temporadas), numSub: 'temporadas que você jogou',
      h2: 'Você entrou em ' + mes(eu.entrou_mes) + ' e jogou ' +
          Object.keys(eu.sprints).length +
          (Object.keys(eu.sprints).length === 1 ? ' sprint' : ' sprints'),
      nota: 'A FBA fechou o ano com <b>' + n(lg.gms) + ' GMs</b>, ' + n(lg.times) +
            ' times e ' + n(lg.temporadas) + ' temporadas no sistema. Você está aqui desde ' +
            esc(eu.entrou) + '.'
    }));

    /* 3 — pontuação */
    var graf = spark(eu.sprints);
    cards.push(card({
      tag: 'Você', olho: 'Sua pontuação, temporada a temporada',
      num: n(eu.pontos), numSub: 'pontos somados no ranking',
      corpo: graf,
      nota: 'A sua melhor temporada rendeu <b>' + eu.melhor + ' pontos</b>. ' +
            'O teto de uma temporada é 5 pela campanha, 10 pelo playoff e o prêmio.'
    }));

    /* 4 — títulos */
    cards.push(card({
      tag: 'Você', olho: eu.titulos ? 'A sua estante' : 'A sua estante, por enquanto',
      num: n(eu.titulos), numSub: eu.titulos === 1 ? 'título' : 'títulos',
      h2: eu.titulos
        ? [eu.vices ? n(eu.vices) + (eu.vices === 1 ? ' final perdida' : ' finais perdidas') : '',
           eu.mvps ? n(eu.mvps) + ' MVP' + (eu.mvps === 1 ? '' : 's') + ' saíram do seu elenco' : ''
          ].filter(Boolean).join(' · ')
        : (eu.vices ? n(eu.vices) + (eu.vices === 1 ? ' final perdida' : ' finais perdidas') +
                      ' — a taça passou perto' : 'O ano foi de montar elenco, não de erguer taça.'),
      nota: meuCampeao
        ? 'Na ' + esc(eu.liga) + ', quem mais levantou taça em ' + (lg.ano || 2026) +
          ' foi o <b>' + esc(meuCampeao.time) + '</b>, de ' + esc(meuCampeao.gm) +
          ', com ' + meuCampeao.n + '.'
        : 'A liga registrou ' + n(lg.registradas) + ' temporadas no histórico.'
    }));

    /* 5 — mercado */
    cards.push(card({
      tag: 'Você', olho: 'O seu mercado',
      num: n(eu.trocas), numSub: 'trocas que você fechou',
      h2: n(eu.propostas) + (eu.propostas === 1 ? ' proposta saiu' : ' propostas saíram') + ' da sua mão',
      nota: 'Você fechou negócio com <b>' + eu.diferentes + ' dos ' + eu.times_na_liga +
            ' times</b> da ' + esc(eu.liga) + '. A liga inteira fechou ' + n(lg.fechadas) +
            ' trocas no ano, de ' + n(lg.propostas) + ' propostas.'
    }));

    /* 6 — parceiro de mesa */
    if (eu.parceiros.length) {
      cards.push(card({
        tag: 'Você', olho: 'O seu parceiro de mesa',
        h1: esc(eu.parceiros[0].time),
        corpo: rank(eu.parceiros.map(function (p) { return [p.time, p.gm, p.n]; }), 5),
        nota: 'Os times com quem você mais fechou negócio. ' + esc(eu.parceiros[0].gm) +
              ' atendeu o telefone ' + eu.parceiros[0].n + ' vezes.'
      }));
    }

    /* 7 — elenco */
    cards.push(card({
      tag: 'Você', olho: 'O seu elenco hoje',
      num: eu.estrela_ovr ? String(eu.estrela_ovr) : n(eu.elenco),
      numSub: eu.estrela ? esc(eu.estrela) + ' — a sua maior estrela' : 'jogadores no elenco',
      corpo: grade([
        [eu.elenco, 'jogadores'],
        [eu.ovr_medio != null ? String(eu.ovr_medio).replace('.', ',') : '—', 'OVR médio'],
        [eu.picks, 'picks na mão'],
        [eu.mvps, 'MVPs no elenco']
      ]),
      nota: 'Você tem ' + eu.picks + ' picks guardadas pro futuro' +
            (eu.estrela ? ' — e ' + esc(eu.estrela) + ' é o nome mais forte do seu vestiário.' : '.')
    }));

    /* 8 — caixa e ficha */
    cards.push(card({
      tag: 'Você', olho: 'O seu caixa e a sua ficha',
      num: n(eu.moedas_ganhas), numSub: 'moedas que você ganhou',
      corpo: grade([
        [eu.moedas_gastas, 'moedas gastas'],
        [eu.moedas_ganhas - eu.moedas_gastas, 'saldo'],
        [eu.punicoes, 'punições'],
        [eu.fba_points, 'FBA Points']
      ]),
      nota: eu.punicoes === 0
        ? 'Ano limpo: nenhuma punição de regulamento.' +
          (eu.avisos ? ' Você levou ' + n(eu.avisos) + ' aviso' + (eu.avisos === 1 ? '' : 's') +
                       ' de trade não respondida, que não contam no ranking.' : '')
        : n(eu.punicoes) + (eu.punicoes === 1 ? ' punição' : ' punições') +
          ' de regulamento no ano, e ' + n(eu.avisos) + ' avisos.'
    }));

    /* 9 — horas no Games */
    cards.push(card({
      tag: 'Você', olho: 'O seu tempo no menu Games',
      num: dur(eu.seg), numSub: 'de jogo em ' + (lg.ano || 2026),
      corpo: grade([
        [eu.jogadas, 'partidas jogadas'],
        [eu.jogos.length, 'jogos diferentes'],
        [eu.jogadas ? dur(eu.seg / eu.jogadas) : '—', 'por partida'],
        [lg.seg_games ? (eu.seg / lg.seg_games * 100).toFixed(1).replace('.', ',') + '%' : '—',
         'do tempo da liga']
      ]),
      nota: 'A FBA inteira passou <b>' + dur(lg.seg_games) + '</b> no menu Games, em ' +
            n(lg.jogadas_games) + ' partidas. Você entrou com ' + n(eu.jogadas) + ' delas.'
    }));

    /* 10 — ranking pessoal dos jogos */
    cards.push(card({
      tag: 'Você', olho: 'Os seus jogos mais jogados',
      h2: 'O ranking é seu, e só seu',
      corpo: rank(eu.jogos.map(function (j) { return [j.nome, tempoDoJogo(j), j.jogadas]; }), 8),
      nota: 'Você abriu <b>' + eu.jogos.length + ' dos ' + lg.jogos_no_menu + ' jogos</b> do menu. ' +
            'O número é de partidas; embaixo do nome, o tempo que você passou nele.'
    }));

    /* 11 — o vício do ano */
    if (fav) {
      var fatia = favNaLiga && favNaLiga.jogadas ? (fav.jogadas / favNaLiga.jogadas * 100) : 0;
      var fatiaTxt = fatia >= 1 ? fatia.toFixed(1).replace('.', ',') + '%' : 'menos de 1%';
      cards.push(card({
        tag: 'Você', olho: 'O seu vício do ano',
        h1: esc(fav.nome),
        num: n(fav.jogadas), numSub: 'partidas só nesse',
        corpo: grade([
          [fav.seg ? dur(fav.seg) : (fav.diario ? 'uma por dia' : '—'), 'tempo nele'],
          [fatia ? fatiaTxt : '—', 'de tudo que a liga jogou nele'],
          [favNaLiga ? favNaLiga.jogadas : '—', 'partidas na liga toda']
        ]),
        nota: fatia
          ? primeiro + ', você sozinho respondeu por ' + fatiaTxt +
            ' de todas as partidas de ' + esc(fav.nome) + ' da FBA em ' + (lg.ano || 2026) + '.'
          : 'O jogo que você mais abriu no ano.'
      }));
    }

    /* 12 — o que comeu mais tempo (só se for outro jogo) */
    if (maisTempo && maisTempo.seg && fav && maisTempo.nome !== fav.nome) {
      cards.push(card({
        tag: 'Você', olho: 'O que comeu mais do seu tempo',
        h1: esc(maisTempo.nome),
        num: dur(maisTempo.seg), numSub: 'só nesse jogo',
        nota: 'Não foi o que você abriu mais vezes — foi <b>' + esc(maisTempo.nome) +
              '</b>, em ' + n(maisTempo.jogadas) + ' partidas de ' +
              dur(maisTempo.seg / maisTempo.jogadas) + ' cada. ' +
              esc(fav.nome) + ' você abriu mais, mas é partida curta.'
      }));
    }

    /* 13 — rotina diária */
    cards.push(card({
      tag: 'Você', olho: 'A sua rotina de todo dia',
      num: n(somaDiarios), numSub: 'partidas dos jogos diários',
      corpo: diarios.length
        ? rank(diarios.map(function (j) { return [j.nome, 'uma por dia', j.jogadas]; }), 6)
        : '<p class="retro-nota">Você quase não entrou nos jogos de todo dia em ' +
          (lg.ano || 2026) + '.</p>',
      nota: somaDiarios >= 200
        ? 'Termo, Bomba, Quem sou eu, Quiz: você <b>não perdeu quase nenhum dia</b>. ' +
          'Esse é o tipo de número que ninguém alcança de última hora.'
        : 'Termo, Bomba, Quem sou eu, Memória e Quiz do dia abrem um desafio novo por dia. ' +
          'Dá pra pegar a sequência em ' + ((lg.ano || 2026) + 1) + '.'
    }));

    /* 14 — fora da quadra */
    cards.push(card({
      tag: 'Você', olho: eu.copero_gols ? 'A sua carreira no Copero' : 'Fora da quadra',
      num: eu.copero_gols ? n(eu.copero_gols) : n(eu.series + eu.votos_copa),
      numSub: eu.copero_gols ? 'gols nas suas carreiras' : 'coisas suas no Clube e na Copa',
      corpo: grade([
        [eu.copero_titulos, 'títulos no Copero'],
        [eu.copero_carreiras, 'carreiras criadas'],
        [eu.series, 'séries no Clube'],
        [eu.votos_copa, 'votos na Copa']
      ]),
      nota: eu.materias
        ? 'E você assinou <b>' + eu.materias + ' matéria' + (eu.materias === 1 ? '' : 's') +
          '</b> no The Pathetic, com ' + n(eu.materias_views) + ' leituras.'
        : 'A liga marcou ' + n(lg.copero_gols) + ' gols no Copero e deu ' +
          n(lg.votos_copa) + ' votos na Copa.'
    }));

    /* ── a liga, como régua ──────────────────────────────────────────── */

    /* 15 — o mercado da liga */
    cards.push(card({
      tag: 'A liga', liga: 1, olho: 'O mercado da FBA em ' + (lg.ano || 2026),
      num: n(lg.fechadas), numSub: 'trocas fechadas na liga',
      corpo: grade([
        [lg.propostas, 'propostas'],
        [lg.gms, 'GMs'],
        [lg.times, 'times'],
        [lg.sprints, 'sprints']
      ]),
      nota: 'Você respondeu por <b>' + n(eu.trocas) + '</b> dessas trocas — ' +
            (lg.fechadas ? (eu.trocas / lg.fechadas * 100).toFixed(1).replace('.', ',') : '0') +
            '% do mercado da liga inteira.'
    }));

    /* 16 — o menu Games da liga */
    cards.push(card({
      tag: 'A liga', liga: 1, olho: 'O menu Games em ' + (lg.ano || 2026),
      num: dur(lg.seg_games), numSub: 'de jogo somadas por todo mundo',
      corpo: grade([
        [lg.jogadas_games, 'partidas'],
        [lg.jogos_no_menu, 'jogos no menu'],
        [lg.gms_que_jogaram, 'GMs que jogaram'],
        [lg.copero_jogos, 'partidas simuladas no Copero']
      ]),
      nota: 'São ' + dur(lg.seg_games / Math.max(lg.gms_que_jogaram, 1)) +
            ' por GM, em média. ' + lg.gms_que_jogaram + ' dos ' + lg.gms +
            ' cadastrados abriram algum jogo no ano.'
    }));

    /* 17 — ranking de jogos da liga */
    cards.push(card({
      tag: 'A liga', liga: 1, olho: 'Os jogos mais jogados da FBA',
      h2: 'O que o grupo abriu em ' + (lg.ano || 2026),
      corpo: rank(lg.jogos.map(function (j) { return [j.nome, tempoDoJogo(j), j.jogadas]; }), 8),
      nota: 'Partidas no número; o tempo vem embaixo do nome. Os dois rankings não são o ' +
            'mesmo: o jogo que todo mundo abre não é o que come mais hora.'
    }));

    /* 18 — campeões */
    if (lg.campeoes.length) {
      cards.push(card({
        tag: 'A liga', liga: 1, olho: 'Os campeões de ' + (lg.ano || 2026),
        h2: 'Quem mais levantou taça em cada liga',
        corpo: '<ul class="retro-lista">' + lg.campeoes.map(function (c) {
          return '<li class="' + (c.liga === eu.liga ? 'top' : '') + '">' +
            '<span class="retro-chip' + (c.liga === eu.liga ? '' : ' vazio') + '"><i>' +
            esc(c.liga) + '</i></span>' +
            '<span class="quem">' + esc(c.time) + '<em>' + esc(c.gm) + '</em></span>' +
            '<span class="val">' + c.n + '</span></li>';
        }).join('') + '</ul>',
        nota: n(lg.registradas) + ' temporadas registradas, ' + n(lg.premios) +
              ' prêmios individuais e ' + lg.drafts + ' drafts concluídos no ano.'
      }));
    }

    /* 19 — o grupo do WhatsApp */
    if (lg.msgs) {
      cards.push(card({
        tag: 'A liga', liga: 1, olho: 'O grupo do WhatsApp',
        num: n(lg.msgs), numSub: 'mensagens que o bot mandou',
        corpo: rank(lg.top_comandos.map(function (c) { return ['/' + c.comando, '', Number(c.n)]; }), 6),
        nota: n(Math.round(lg.msgs / Math.max(lg.dias_bot, 1))) + ' mensagens por dia, ' +
              lg.dias_bot + ' dias seguidos, ' + n(lg.comandos) + ' comandos atendidos. ' +
              'O bot não guarda quem pediu cada um, então esse ranking é da liga, não seu.'
      }));
    }

    /* 20 — o fecho, com o texto de copiar */
    cards.push(card({
      tag: 'Você', olho: 'O seu ano em uma linha',
      h1: n(eu.trocas) + ' trocas.<br>' + n(eu.titulos) +
          (eu.titulos === 1 ? ' título.' : ' títulos.') + '<br>' + dur(eu.seg) + ' de jogo.',
      corpo: '<div class="retro-share" id="retroShare"></div>' +
             '<button type="button" class="retro-copiar" id="retroCopiar">' +
             '<i class="bi bi-clipboard"></i> Copiar pra mandar</button>',
      nota: 'O texto acima é o resumo do seu ano. O botão copia ele inteiro, pronto pra colar ' +
            'no grupo.'
    }));

    return cards.join('');
  }

  /* ── navegação ───────────────────────────────────────────────────────── */
  function marcar() {
    conta.textContent = (atual + 1) + '/' + total;
    for (var i = 0; i < pontos.children.length; i++) {
      pontos.children[i].className = i === atual ? 'on' : '';
    }
    btAnt.disabled = atual === 0;
    btProx.disabled = atual === total - 1;
  }

  function ir(i) {
    atual = Math.max(0, Math.min(total - 1, i));
    nossaRolagemAte = Date.now() + 700;
    deck.scrollTo({ left: deck.children[atual].offsetLeft });
    marcar();
  }

  function teclado(e) {
    if (!fundo.classList.contains('aberto')) return;
    if (e.key === 'ArrowRight') { e.preventDefault(); ir(atual + 1); }
    else if (e.key === 'ArrowLeft') { e.preventDefault(); ir(atual - 1); }
    else if (e.key === 'Escape') { e.preventDefault(); fechar(); }
  }

  function fechar() {
    fundo.classList.remove('aberto');
    document.body.classList.remove('retro-travado');
  }

  /* ── montagem ────────────────────────────────────────────────────────── */
  function desenhar() {
    deck.innerHTML = montar(dados.eu, dados.liga);
    total = deck.children.length;

    var bolinhas = '';
    for (var i = 0; i < total; i++) bolinhas += '<i></i>';
    pontos.innerHTML = bolinhas;

    deck.scrollLeft = 0;
    atual = 0;
    marcar();

    // O texto de compartilhar entra como texto, não como HTML: ele leva nome de
    // GM e de time, que são digitados por gente.
    var alvo = document.getElementById('retroShare');
    var txt = textoDeCompartilhar(dados.eu, dados.liga);
    if (alvo) alvo.textContent = txt;

    var bt = document.getElementById('retroCopiar');
    if (bt) {
      bt.addEventListener('click', function () {
        var pronto = function () {
          bt.classList.add('feito');
          bt.innerHTML = '<i class="bi bi-check-lg"></i> Copiado';
          setTimeout(function () {
            bt.classList.remove('feito');
            bt.innerHTML = '<i class="bi bi-clipboard"></i> Copiar pra mandar';
          }, 2200);
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(txt).then(pronto, selecionar);
        } else {
          selecionar();
        }
      });
    }

    // Plano B de quem não tem clipboard (http, navegador antigo): seleciona o
    // texto pra pessoa copiar na mão, em vez de só falhar calada.
    function selecionar() {
      var el = document.getElementById('retroShare');
      if (!el) return;
      var r = document.createRange();
      r.selectNodeContents(el);
      var s = window.getSelection();
      s.removeAllRanges();
      s.addRange(r);
      bt.innerHTML = '<i class="bi bi-exclamation-triangle"></i> Selecionado — use Ctrl+C';
    }
  }

  function erro(msg) {
    deck.innerHTML = '<div class="retro-erro"><i class="bi bi-emoji-frown"></i>' +
      esc(msg) + '</div>';
    total = 1; atual = 0;
    pontos.innerHTML = '';
    conta.textContent = '';
    btAnt.disabled = btProx.disabled = true;
  }

  function abrir(bt) {
    fundo.classList.add('aberto');
    document.body.classList.add('retro-travado');

    if (dados) { desenhar(); return; }

    deck.innerHTML = '<div class="retro-erro">' +
      '<i class="bi bi-hourglass-split"></i>Montando a sua retrospectiva…</div>';
    if (bt) bt.disabled = true;

    fetch('/api/retro-ano.php', { credentials: 'same-origin' })
      .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
      .then(function (res) {
        if (bt) bt.disabled = false;
        if (!res.ok || res.j.erro) { erro(res.j.erro || 'Não deu pra montar agora.'); return; }
        dados = res.j;
        desenhar();
      })
      .catch(function () {
        if (bt) bt.disabled = false;
        erro('A conexão caiu no meio. Tente de novo.');
      });
  }

  /* ── ligar ───────────────────────────────────────────────────────────── */
  document.addEventListener('DOMContentLoaded', function () {
    fundo = document.getElementById('retroFundo');
    if (!fundo) return;                       // o card não está nesta página
    deck = document.getElementById('retroDeck');
    pontos = document.getElementById('retroPontos');
    conta = document.getElementById('retroConta');
    btAnt = document.getElementById('retroAnt');
    btProx = document.getElementById('retroProx');

    var abridor = document.getElementById('retroAbrir');
    if (abridor) abridor.addEventListener('click', function () { abrir(abridor); });

    var x = document.getElementById('retroFechar');
    if (x) x.addEventListener('click', fechar);

    btAnt.addEventListener('click', function () { ir(atual - 1); });
    btProx.addEventListener('click', function () { ir(atual + 1); });

    deck.addEventListener('scroll', function () {
      if (!deck.clientWidth) return;
      if (Date.now() < nossaRolagemAte) return;   // a rolagem é nossa; não corrija
      var i = Math.round(deck.scrollLeft / deck.clientWidth);
      if (i !== atual && i >= 0 && i < total) { atual = i; marcar(); }
    }, { passive: true });

    window.addEventListener('keydown', teclado);
  });
})();
