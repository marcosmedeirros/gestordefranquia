/* ──────────────────────────────────────────────────────────────────────────
   RETROSPECTIVA DO ANO — o popup.
   Pega api/retro-ano.php e monta os cartões. Não escreve em lugar nenhum: só
   lê, desenha, e no fim gera uma imagem pronta pra mandar.

   ── TRÊS REGRAS QUE O MARCOS PEDIU, E QUE MANDAM NO ARQUIVO INTEIRO ────────

   1. A RETROSPECTIVA É DELE. Cartão pessoal vem primeiro e é a maioria; o da
      liga entra depois e sempre comparado com o número dele. Inverter isso
      transforma a coisa num relatório da liga, que é o que ela NÃO é.

   2. NADA DE TEXTINHO EXPLICATIVO EMBAIXO DO CARTÃO PESSOAL. "A sua melhor
      temporada rendeu 14 pontos. O teto de uma temporada é 5 pela campanha,
      10 pelo playoff e o prêmio" — isso é manual de regra, não retrospectiva.
      O número já diz. Só sobrevive o rodapé que carrega DADO DA LIGA, porque
      aí ele não está explicando: está comparando ("você entrou com 1.343 das
      113.646 partidas"). É por isso que a função card() só aceita `liga` no
      rodapé, e não um `nota` solto.

   3. LISTA É TOP 6, SEM ROLAGEM. Cartão que rola não é cartão, é página. Seis
      linhas cabem em tela de celular com o título e o rodapé.

   ── O QUE SAIU E NÃO VOLTA SEM DADO NOVO ───────────────────────────────────

   Não existe mais cartão de MOEDA DO GAMES nem de FBA POINTS. As colunas
   games_usuarios.pontos e .fba_points são SALDO (o código soma e subtrai nas
   duas), não total do ano, e não há log de moeda do Games pra reconstruir:
   somando o que cada jogo credita sobra menos da metade do saldo real. Total
   geral do ano não existe no banco, então o cartão foi retirado em vez de
   mostrar número inventado. A moeda da LIGA (team_coins_log) é outra coisa —
   essa tem log e dá total de verdade, se um dia ele pedir. E DESDE 04/12/2026
   o dado novo existe: migrations/migrate-games-moedas-log.php armou triggers
   que gravam cada mudança em games_moedas_log — a retrospectiva de 2027 pode
   trazer o cartão de volta somando os deltas de lá.
   ────────────────────────────────────────────────────────────────────────── */
(function () {
  'use strict';

  var dados = null, atual = 0, total = 0;
  var fundo, deck, pontos, conta, btAnt, btProx;
  var observador = null;

  /* Até quando a rolagem é NOSSA e o ouvinte de scroll tem que ficar quieto.
     Sem isto, apertar a seta duas vezes rápido não anda dois cartões: a
     rolagem suave ainda está no meio do caminho, o ouvinte lê uma posição
     intermediária e devolve `atual` pra trás, engolindo a segunda tecla. */
  var nossaRolagemAte = 0;

  var TOPO = 6;   // o teto de toda lista (ver regra 3)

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

  /* O relógio de um jogo na lista. Um jogo de um-por-dia não tem hora gravada,
     e um jogo jogado UMA vez só não tem intervalo pra medir: nos dois casos
     escrever "0 s" seria mentira, então não escreve. */
  function tempoDoJogo(j) {
    if (j.diario) return 'uma por dia';
    if (!j.seg) return 'sem medida';
    return dur(j.seg);
  }

  function mesNome(mm) {
    var nomes = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho',
                 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
    return nomes[parseInt(mm, 10) - 1] || '';
  }

  function pct(parte, todo) {
    if (!todo) return '0';
    var v = parte / todo * 100;
    return (v >= 10 ? v.toFixed(0) : v.toFixed(1)).replace('.', ',');
  }

  /* ── pedaços de cartão ───────────────────────────────────────────────── */

  /* o.num aceita número puro (anima contando) ou texto já formatado.
     o.liga é o rodapé — e, por decisão, SÓ ele (ver regra 2). */
  function card(o) {
    /* Número puro vira contagem animada (data-alvo); texto já formatado como
       "10 h 39 min" entra como está — contar aquilo daria "1039". */
    var cru = (typeof o.num === 'number' && isFinite(o.num)) ? o.num : null;
    var txt = cru !== null ? n(cru) : (o.num == null ? '' : o.num);
    var num = o.num == null ? '' :
      '<div class="retro-num an" style="--d:140ms"' +
      (cru !== null ? ' data-alvo="' + cru + '"' : '') + '>' +
      '<span class="n">' + txt + '</span>' +
      (o.numSub ? '<small>' + o.numSub + '</small>' : '') + '</div>';

    return '<article class="retro-card' + (o.daLiga ? ' liga' : '') + '">' +
      '<div class="retro-faixa" aria-hidden="true"></div>' +
      '<div class="retro-conteudo">' +
      '<span class="retro-tag' + (o.daLiga ? ' cinza' : '') + ' an" style="--d:0ms"><i>' +
        (o.daLiga ? 'A liga' : 'Você') + '</i></span>' +
      (o.olho ? '<p class="retro-olho an" style="--d:70ms">' + o.olho + '</p>' : '') +
      num +
      (o.h1 ? '<h2 class="retro-h1 an" style="--d:200ms">' + o.h1 + '</h2>' : '') +
      (o.h2 ? '<h3 class="retro-h2 an" style="--d:200ms">' + o.h2 + '</h3>' : '') +
      (o.corpo ? '<div class="an" style="--d:260ms">' + o.corpo + '</div>' : '') +
      (o.liga ? '<p class="retro-liga an" style="--d:330ms">' + o.liga + '</p>' : '') +
      '</div></article>';
  }

  /* Lista com barra proporcional atrás do número. Sempre no teto de TOPO. */
  function rank(itens) {
    itens = itens.slice(0, TOPO);
    if (!itens.length) return '';
    var maior = Math.max.apply(null, itens.map(function (x) { return Number(x[2]) || 0; })) || 1;
    return '<ul class="retro-lista">' + itens.map(function (it, i) {
      var largura = ((Number(it[2]) || 0) / maior * 100).toFixed(1);
      return '<li class="' + (i ? '' : 'top') + '" style="--d:' + (i * 55) + 'ms">' +
        '<span class="fundo" style="width:' + largura + '%"></span>' +
        '<span class="pos">' + (i + 1) + '</span>' +
        '<span class="quem">' + esc(it[0]) + (it[1] ? '<em>' + esc(it[1]) + '</em>' : '') + '</span>' +
        '<span class="val">' + (typeof it[2] === 'number' ? n(it[2]) : esc(it[2])) + '</span></li>';
    }).join('') + '</ul>';
  }

  function grade(itens) {
    /* data-n deixa o CSS saber quantas células são. Serve pro celular: com
       quatro, o auto-fit cabia três numa linha e deixava a quarta órfã
       embaixo; marcado assim, vira 2x2 e o rótulo para de quebrar. */
    return '<div class="retro-grade" data-n="' + itens.length + '">' + itens.map(function (it, i) {
      return '<div style="--d:' + (i * 55) + 'ms"><strong>' +
        (typeof it[0] === 'number' ? n(it[0]) : it[0]) +
        '</strong><span>' + esc(it[1]) + '</span></div>';
    }).join('') + '</div>';
  }

  /* O gráfico da pontuação, uma linha por temporada, cortada por edição.
     A linha se desenha da esquerda pra direita quando o cartão entra. */
  function spark(sprints) {
    var chaves = Object.keys(sprints || {}).sort(function (a, b) { return a - b; });
    var serie = [], cortes = [];
    chaves.forEach(function (k) {
      if (serie.length) cortes.push(serie.length);
      serie = serie.concat(sprints[k].map(Number));
    });
    if (serie.length < 2) return '';

    var L = 400, A = 86, passo = L / (serie.length - 1);
    var maior = Math.max.apply(null, serie) || 1;
    var pt = function (v, i) { return [i * passo, A - 8 - (v / maior) * (A - 22)]; };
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
      '<path class="area" d="' + d + ' L' + ((serie.length - 1) * passo).toFixed(1) + ' ' + A +
      ' L0 ' + A + ' Z" fill="rgba(252,0,37,.17)"/>' + divisores +
      '<path class="linha" d="' + d + '" fill="none" stroke="#fc0025" stroke-width="2.6" ' +
      'stroke-linejoin="round" stroke-linecap="round"/>' +
      '<circle class="pico" cx="' + pico[0].toFixed(1) + '" cy="' + pico[1].toFixed(1) +
      '" r="4.5" fill="#ff3d59"/></svg>' +
      '<div class="retro-spark-eixo"><span>' +
      (chaves.length > 1 ? 'Edição ' + chaves[0] : 'T1') + '</span>' +
      '<span>pico de ' + maior + ' pts</span>' +
      (chaves.length > 1 ? '<span>Edição ' + chaves[chaves.length - 1] + '</span>' : '') +
      '</div></div>';
  }

  /* ── os cartões ──────────────────────────────────────────────────────── */
  function montar(eu, lg) {
    var c = [];
    var ano = lg.ano || 2026;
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
    c.push(card({
      olho: 'Fantasy Basketball Association · ' + ano,
      h1: 'A sua<br>retrospectiva',
      corpo: '<p class="retro-capa"><b>' + esc(eu.gm) + '</b> ' +
             '<span class="retro-chip"><i>' + esc(eu.liga) + '</i></span><br>' +
             esc(eu.time) + ' — GM desde ' + esc(eu.entrou) + '.</p>' +
             '<p class="retro-dica">Arraste pro lado, use as setas ou os botões embaixo.</p>'
    }));

    /* 2 — quando chegou */
    c.push(card({
      olho: 'Você entrou em ' + mesNome(eu.entrou_mes),
      num: eu.temporadas, numSub: 'temporadas que você jogou',
      liga: 'A FBA fechou o ano com <b>' + n(lg.gms) + ' GMs</b> em ' + n(lg.times) +
            ' times, e ' + n(lg.temporadas) + ' temporadas rodadas nas quatro ligas.'
    }));

    /* 3 — pontuação */
    c.push(card({
      olho: 'Sua pontuação, temporada a temporada',
      num: eu.pontos, numSub: 'pontos somados no ranking',
      corpo: spark(eu.sprints)
    }));

    /* 3b — por onde o time andou (só pra quem já mudou de liga) */
    if ((eu.ligas || []).length > 1) {
      c.push(card({
        olho: 'Por onde o seu time andou',
        h1: eu.ligas.map(esc).join(' → '),
        num: eu.ligas.length, numSub: 'ligas no caminho até aqui',
        liga: n(lg.mudaram) + ' times já mudaram de liga na história da FBA — subir e descer faz parte.'
      }));
    }

    /* 4 — títulos */
    c.push(card({
      olho: eu.titulos ? 'A sua estante' : 'A sua estante, por enquanto',
      num: eu.titulos, numSub: eu.titulos === 1 ? 'título' : 'títulos',
      corpo: grade([
        [eu.vices, eu.vices === 1 ? 'final perdida' : 'finais perdidas'],
        [eu.conf_primeiro, 'vezes em 1º'],
        [eu.premios, 'prêmios no elenco'],
        [eu.melhor, 'pts na melhor temporada']
      ]),
      liga: meuCampeao
        ? 'Na ' + esc(eu.liga) + ', quem mais levantou taça foi o <b>' + esc(meuCampeao.time) +
          '</b>, de ' + esc(meuCampeao.gm) + ', com ' + meuCampeao.n + '.'
        : n(lg.registradas) + ' temporadas entraram no histórico da liga.'
    }));

    /* 5 — mercado */
    c.push(card({
      olho: 'O seu mercado',
      num: eu.trocas, numSub: 'trocas que você fechou',
      corpo: grade([
        [eu.propostas, 'propostas enviadas'],
        [eu.pecas, 'peças negociadas'],
        [eu.diferentes, 'times diferentes'],
        [eu.times_na_liga, 'times na liga']
      ]),
      liga: 'A liga fechou ' + n(lg.fechadas) + ' trocas e moveu ' + n(lg.pecas) +
            ' peças no ano. Você respondeu por <b>' + pct(eu.trocas, lg.fechadas) + '%</b> delas.'
    }));

    /* 6 — parceiro de mesa */
    if (eu.parceiros.length) {
      c.push(card({
        olho: 'O seu parceiro de mesa',
        h1: esc(eu.parceiros[0].time),
        corpo: rank(eu.parceiros.map(function (p) { return [p.time, p.gm, p.n]; })),
        liga: lg.mais_trocado
          ? 'O jogador mais trocado da FBA foi <b>' + esc(lg.mais_trocado.nome) + '</b>, que mudou de camisa ' +
            lg.mais_trocado.n + ' vezes.' : ''
      }));
    }

    /* 7 — jogadores destaques do ano (no lugar da estrela de hoje) */
    if (eu.premiados.length) {
      c.push(card({
        olho: 'Jogadores destaques do seu ano',
        h2: eu.artilheiro
          ? esc(eu.artilheiro.jogador) + ' fez ' +
            String(eu.artilheiro.pts).replace('.', ',') + ' pts por jogo na T' + eu.artilheiro.temp
          : 'Quem ganhou prêmio vestindo a sua camisa',
        corpo: rank(eu.premiados.map(function (p) {
          return [p.jogador, p.premios.join(' · '), p.n];
        })),
        liga: 'A FBA distribuiu ' + n(lg.premios) + ' prêmios individuais no ano, em ' +
              n(lg.registradas) + ' temporadas.'
      }));
    }

    /* 8 — as apostas.
       Sem tempo de jogo: palpite é clique avulso, não partida (pedido do
       Marcos). O que mede a pessoa aqui é a taxa de acerto. */
    if (eu.palpites) {
      c.push(card({
        olho: 'Os seus palpites',
        num: eu.palpites, numSub: 'palpites no ano',
        corpo: grade([
          [eu.acertos, 'acertos'],
          [pct(eu.acertos, eu.palpites) + '%', 'taxa de acerto'],
          [eu.palpites - eu.acertos, 'palpites errados'],
          [pct(eu.palpites, lg.palpites) + '%', 'dos palpites da FBA']
        ]),
        liga: 'A FBA deu ' + n(lg.palpites) + ' palpites no ano e acertou ' + n(lg.acertos) +
              ' deles — <b>' + pct(lg.acertos, lg.palpites) + '%</b> de acerto na liga inteira.'
      }));
    }

    /* 9 — a mesa de trabalho: leilão, FA, queridômetro, draft */
    c.push(card({
      olho: 'O resto da sua mesa',
      num: eu.leilao + eu.querido_deu, numSub: 'lances e votos que você deu',
      corpo: grade([
        [eu.leilao, 'propostas no leilão'],
        [eu.querido_deu, 'votos que você deu'],
        [eu.picks, 'picks na mão'],
        [eu.draft_escolhas, 'escolhas no draft']
      ]),
      liga: 'A FBA registrou ' + n(lg.leiloes) + ' propostas de leilão, ' + n(lg.fa) +
            ' ofertas de free agency, ' + n(lg.querido) + ' votos no queridômetro e ' +
            n(lg.escolhas) + ' escolhas de draft em ' + n(lg.vagas_draft) + ' vagas.'
    }));

    /* 10 — você e o bot do zap */
    if (eu.bot_pedidos) {
      c.push(card({
        olho: 'Você e o bot',
        num: eu.bot_pedidos, numSub: 'comandos que você pediu no zap',
        corpo: grade([
          ['/' + esc(eu.bot_favorito || '?'), 'o seu comando'],
          [eu.bot_favorito_n, 'vezes só nele'],
          [eu.bot_posicao + 'º', 'entre quem mais pede'],
          [pct(eu.bot_pedidos, lg.comandos) + '%', 'de tudo que ele atendeu']
        ]),
        liga: 'O bot atendeu ' + n(lg.comandos) + ' comandos de ' + n(lg.bot_pessoas) +
              ' pessoas diferentes no ano.'
      }));
    }

    /* 10 — horas no Games */
    c.push(card({
      olho: 'O seu tempo no menu Games',
      num: dur(eu.seg), numSub: 'de jogo em ' + ano,
      corpo: grade([
        [eu.jogadas, 'partidas jogadas'],
        [eu.jogos.length, 'jogos diferentes'],
        [eu.jogadas ? dur(eu.seg / eu.jogadas) : '—', 'por partida'],
        [pct(eu.seg, lg.seg_games) + '%', 'do tempo da liga']
      ]),
      liga: 'A FBA passou <b>' + dur(lg.seg_games) + '</b> no menu Games, em ' +
            n(lg.jogadas_games) + ' partidas. Você entrou com ' + n(eu.jogadas) + ' delas.'
    }));

    /* 11 — ranking pessoal dos jogos */
    c.push(card({
      olho: 'Os seus jogos mais jogados',
      h2: 'O ranking é seu, e só seu',
      corpo: rank(eu.jogos.map(function (j) { return [j.nome, tempoDoJogo(j), j.jogadas]; })),
      liga: 'Você abriu <b>' + eu.jogos.length + ' dos ' + lg.jogos_no_menu +
            ' jogos</b> do menu. ' + lg.gms_que_jogaram + ' dos ' + lg.gms + ' GMs jogaram algum.'
    }));

    /* 12 — o vício do ano */
    if (fav) {
      c.push(card({
        olho: 'O seu vício do ano',
        h1: esc(fav.nome),
        num: fav.jogadas, numSub: 'partidas só nesse',
        corpo: grade([
          [tempoDoJogo(fav), fav.seg ? 'tempo nele' : 'como ele conta'],
          [favNaLiga ? favNaLiga.jogadas : '—', 'partidas na liga'],
          [favNaLiga ? pct(fav.jogadas, favNaLiga.jogadas) + '%' : '—', 'é seu']
        ]),
        liga: favNaLiga
          ? '<b>' + esc(fav.nome) + '</b> teve ' + n(favNaLiga.jogadas) + ' partidas na FBA, de ' +
            favNaLiga.gms + ' GMs diferentes.' : ''
      }));
    }

    /* 13 — o que comeu mais tempo, se for outro */
    if (maisTempo && maisTempo.seg && fav && maisTempo.nome !== fav.nome) {
      c.push(card({
        olho: 'O que comeu mais do seu tempo',
        h1: esc(maisTempo.nome),
        num: dur(maisTempo.seg), numSub: 'em ' + n(maisTempo.jogadas) + ' partidas',
        /* A última célula só compara com o vício quando o vício TEM tempo.
           Com um jogo diário no topo (Apostas), "tempo no Apostas: —" não
           compara nada; aí a célula vira o número de partidas dele. */
        corpo: grade([
          [dur(maisTempo.seg / maisTempo.jogadas), 'por partida'],
          [pct(maisTempo.seg, eu.seg) + '%', 'do seu tempo no Games'],
          fav.seg ? [dur(fav.seg), 'tempo no ' + esc(fav.nome)]
                  : [n(fav.jogadas), 'partidas no ' + esc(fav.nome)]
        ])
      }));
    }

    /* 14 — rotina diária */
    if (diarios.length) {
      c.push(card({
        olho: 'A sua rotina de todo dia',
        num: somaDiarios, numSub: 'partidas dos jogos diários',
        corpo: rank(diarios.map(function (j) { return [j.nome, 'uma por dia', j.jogadas]; }))
      }));
    }

    /* ── a liga, como régua ──────────────────────────────────────────── */

    /* 15 — a FBA em números */
    c.push(card({
      daLiga: 1, olho: 'A FBA em ' + ano,
      num: lg.temporadas, numSub: 'temporadas rodadas no ano',
      corpo: grade([
        [lg.gms, 'GMs'], [lg.times, 'times'], [lg.sprints, 'sprints'],
        [lg.jogadores, 'jogadores'], [lg.premios, 'prêmios'], [lg.drafts, 'drafts']
      ]),
      liga: n(lg.linhas_stats) + ' linhas de estatística de jogador foram gravadas no ano, e ' +
            n(lg.registradas) + ' temporadas entraram no histórico.'
    }));

    /* 16 — quem mexeu o mercado */
    if (lg.mercadores.length) {
      c.push(card({
        daLiga: 1, olho: 'Quem mais mexeu o mercado',
        h2: n(lg.fechadas) + ' trocas, ' + n(lg.pecas) + ' peças',
        corpo: rank(lg.mercadores.map(function (m) { return [m.time, m.gm, Number(m.n)]; })),
        liga: 'Você fechou <b>' + n(eu.trocas) + '</b> — ' +
              pct(eu.trocas, lg.fechadas) + '% do mercado da FBA.'
      }));
    }

    /* 17 — menu Games da liga */
    c.push(card({
      daLiga: 1, olho: 'O menu Games da FBA',
      num: dur(lg.seg_games), numSub: 'de jogo somadas por todo mundo',
      corpo: rank(lg.jogos.map(function (j) { return [j.nome, tempoDoJogo(j), j.jogadas]; })),
      liga: n(lg.jogadas_games) + ' partidas em ' + lg.jogos_no_menu + ' jogos, de ' +
            lg.gms_que_jogaram + ' GMs. Dá ' + dur(lg.seg_games / Math.max(lg.gms_que_jogaram, 1)) +
            ' por cabeça.'
    }));

    /* 18 — campeões */
    if (lg.campeoes.length) {
      c.push(card({
        daLiga: 1, olho: 'Os campeões de ' + ano,
        h2: 'Quem mais levantou taça em cada liga',
        corpo: '<ul class="retro-lista">' + lg.campeoes.map(function (cm, i) {
          return '<li class="' + (cm.liga === eu.liga ? 'top' : '') + '" style="--d:' + (i * 55) + 'ms">' +
            '<span class="retro-chip' + (cm.liga === eu.liga ? '' : ' vazio') + '"><i>' +
            esc(cm.liga) + '</i></span>' +
            '<span class="quem">' + esc(cm.time) + '<em>' + esc(cm.gm) + '</em></span>' +
            '<span class="val">' + cm.n + '</span></li>';
        }).join('') + '</ul>'
      }));
    }

    /* 19 — o grupo do WhatsApp */
    if (lg.msgs) {
      c.push(card({
        daLiga: 1, olho: 'O grupo do WhatsApp',
        num: lg.msgs, numSub: 'mensagens que o bot mandou',
        corpo: rank(lg.top_comandos.map(function (cm) { return ['/' + cm.comando, '', Number(cm.n)]; })),
        liga: n(Math.round(lg.msgs / Math.max(lg.dias_bot, 1))) + ' mensagens por dia, ' +
              lg.dias_bot + ' dias seguidos, ' + n(lg.comandos) + ' comandos atendidos.'
      }));
    }

    /* 19b — o bot, liga por liga */
    if ((lg.bot_por_liga || []).length) {
      c.push(card({
        daLiga: 1, olho: 'O bot, liga por liga',
        num: lg.bot_pessoas, numSub: 'pessoas pediram comando no ano',
        corpo: rank(lg.bot_por_liga.map(function (r) { return [r.liga, '', r.n]; })),
        liga: 'Mensagens do bot nos grupos de cada liga — Chat-Off, Trade Block, Gameplay e ADM somados.'
      }));
    }

    /* 20 — o fecho: a imagem de compartilhar */
    c.push(card({
      olho: 'O seu ano em uma imagem',
      h1: n(eu.trocas) + ' trocas.<br>' + n(eu.pontos) + ' pontos.<br>' + dur(eu.seg) + ' de jogo.',
      corpo: '<div class="retro-img"><canvas id="retroCanvas" width="1080" height="1350"></canvas></div>' +
             '<div class="retro-acoes">' +
             '<button type="button" class="retro-bt" id="retroBaixar">' +
             '<i class="bi bi-download"></i> Baixar</button>' +
             '<button type="button" class="retro-bt fantasma" id="retroCopiarImg">' +
             '<i class="bi bi-clipboard"></i> Copiar imagem</button></div>'
    }));

    return c.join('');
  }

  /* ──────────────────────────────────────────────────────────────────────
     A IMAGEM DE COMPARTILHAR
     1080x1350 (o formato de story), desenhada no canvas com a identidade da
     logo: vermelho, preto, e o losango enviesado. Vai como PNG.
     ────────────────────────────────────────────────────────────────────── */
  function desenharImagem(cv, eu, lg) {
    var x = cv.getContext('2d');
    var L = cv.width, A = cv.height, M = 84;          // M = margem
    var VERM = '#fc0025', CLARO = '#ff3d59', BRANCO = '#fff', CINZA = '#8b8b93';
    var PE = 78, TOPO_PE = A - PE;                    // onde a faixa vermelha começa
    var F = function (p, t) { return (t || 800) + ' ' + p + 'px Montserrat, system-ui, sans-serif'; };

    /* Texto que não cabe sai com reticências, medido de verdade. Cortar por
       contagem de letra (slice) partia "All-Defensive 1º Time" no meio. */
    function corta(txt, largura) {
      txt = String(txt);
      if (x.measureText(txt).width <= largura) return txt;
      while (txt.length > 1 && x.measureText(txt + '…').width > largura) {
        txt = txt.slice(0, -1);
      }
      return txt.replace(/[\s·-]+$/, '') + '…';
    }

    /* Fonte que encolhe até o texto caber na largura dada. */
    function cabe(txt, largura, inicio, peso, minimo) {
      var p = inicio;
      x.font = F(p, peso);
      while (p > (minimo || 20) && x.measureText(txt).width > largura) {
        p -= 2; x.font = F(p, peso);
      }
      return p;
    }

    x.fillStyle = '#0a0a0c'; x.fillRect(0, 0, L, A);

    /* O losango da logo, cortando o fundo. */
    x.save();
    x.translate(L * 0.66, 0);
    x.transform(1, 0, Math.tan(-12 * Math.PI / 180), 1, 0, 0);
    var g = x.createLinearGradient(0, 0, 0, A);
    g.addColorStop(0, 'rgba(252,0,37,.26)'); g.addColorStop(1, 'rgba(252,0,37,.04)');
    x.fillStyle = g; x.fillRect(0, -40, 460, A + 80);
    x.fillStyle = 'rgba(252,0,37,.55)'; x.fillRect(0, -40, 7, A + 80);
    x.restore();

    /* Cabeçalho: o losango pequeno + o nome. */
    x.save();
    x.transform(1, 0, Math.tan(-12 * Math.PI / 180), 1, M, 0);
    x.fillStyle = VERM; x.fillRect(0, 70, 30, 46);
    x.restore();
    x.fillStyle = BRANCO; x.font = F(27, 800);
    x.fillText('RETROSPECTIVA', M + 50, 104);
    var larg = x.measureText('RETROSPECTIVA').width;
    x.fillStyle = CINZA;
    x.fillText('FBA ' + (lg.ano || 2026), M + 50 + larg + 14, 104);

    /* Nome e time. */
    x.fillStyle = BRANCO;
    cabe(String(eu.gm), L - M * 2, 76, 900, 40);
    x.fillText(String(eu.gm), M, 252);

    x.fillStyle = CLARO;
    cabe(String(eu.time), L - M * 2, 31, 700, 20);
    x.fillText(String(eu.time), M, 304);

    x.fillStyle = CINZA; x.font = F(24, 600);
    x.fillText(eu.liga + ' · GM desde ' + eu.entrou, M, 346);

    /* A grade dos seis números. */
    var itens = [
      [String(eu.temporadas), 'TEMPORADAS'],
      [n(eu.pontos), 'PONTOS'],
      [n(eu.trocas), 'TROCAS'],
      [String(eu.titulos), eu.titulos === 1 ? 'TÍTULO' : 'TÍTULOS'],
      [n(eu.bot_pedidos), 'COMANDOS NO BOT'],
      [dur(eu.seg).replace(/ h /, 'h ').replace(/ min/, 'min'), 'DE JOGO']
    ];
    var cw = (L - M * 2) / 3, y0 = 400, ch = 158;
    itens.forEach(function (it, i) {
      var cx = M + (i % 3) * cw, cy = y0 + Math.floor(i / 3) * ch;
      x.fillStyle = '#141414'; x.fillRect(cx, cy, cw - 10, ch - 14);
      x.fillStyle = CLARO;
      cabe(it[0], cw - 40, 50, 900, 26);
      x.fillText(it[0], cx + 18, cy + 72);
      x.fillStyle = CINZA; x.font = F(19, 700);
      x.fillText(it[1], cx + 18, cy + 110);
    });

    /* ── Daqui pra baixo, tudo é ancorado NO RODAPÉ, não no topo. ──────────
       Antes era somado de cima pra baixo, e a última linha ("Mais jogado…")
       acabava escondida atrás da faixa vermelha quando um nome era mais
       comprido. Medindo de baixo pra cima isso não acontece mais. */

    var ALT_LINHA = 72, QUANTOS = Math.min((eu.premiados || []).length, 4);
    var yFav   = TOPO_PE - 42;                         // "Mais jogado: ..."
    var yGames = yFav - 42;                            // a linha de horas
    var yRotG  = yGames - 40;                          // "NO MENU GAMES"
    var yLista = yRotG - 44 - QUANTOS * ALT_LINHA;     // onde as linhas começam
    var yRotL  = yLista - 22;                          // "O MELHOR TIME..."

    /* O melhor time que ele teve. */
    if (QUANTOS) {
      x.fillStyle = CINZA; x.font = F(21, 700);
      x.fillText('JOGADORES DESTAQUES DO SEU ANO', M, yRotL);

      eu.premiados.slice(0, 4).forEach(function (p, i) {
        var ly = yLista + i * ALT_LINHA, alt = ALT_LINHA - 10;
        x.fillStyle = i ? '#141414' : '#1a1a1a';
        x.fillRect(M, ly, L - M * 2, alt);
        x.fillStyle = i ? '#2a2a2a' : VERM;
        x.fillRect(M, ly, 5, alt);

        x.fillStyle = i ? BRANCO : CLARO; x.font = F(32, 900);
        var q = p.n + 'x';
        var qLarg = x.measureText(q).width;
        x.fillText(q, L - M - qLarg - 18, ly + 40);

        var espaco = (L - M * 2) - 26 - qLarg - 40;
        x.fillStyle = BRANCO; x.font = F(28, 700);
        x.fillText(corta(p.jogador, espaco), M + 26, ly + 28);
        x.fillStyle = CINZA; x.font = F(19, 500);
        x.fillText(corta(p.premios.join(' · '), espaco), M + 26, ly + 52);
      });
    }

    /* O que ele fez no menu Games. */
    var fav = eu.jogos[0];
    x.fillStyle = CINZA; x.font = F(21, 700);
    x.fillText('NO MENU GAMES', M, yRotG);

    x.fillStyle = BRANCO;
    var linhaG = dur(eu.seg) + ' · ' + n(eu.jogadas) + ' partidas em ' + eu.jogos.length + ' jogos';
    cabe(linhaG, L - M * 2, 34, 800, 22);
    x.fillText(linhaG, M, yGames);

    if (fav) {
      x.fillStyle = CLARO;
      var linhaF = 'Mais jogado: ' + fav.nome + ' (' + n(fav.jogadas) + ')';
      cabe(linhaF, L - M * 2, 27, 700, 18);
      x.fillText(linhaF, M, yFav);
    }

    /* Rodapé. */
    x.fillStyle = VERM; x.fillRect(0, TOPO_PE, L, PE);
    x.fillStyle = BRANCO; x.font = F(26, 800);
    x.fillText('fbabrasil.com.br', M, A - 30);
    x.font = F(21, 600);
    var dir = n(lg.gms) + ' GMs · ' + n(lg.fechadas) + ' trocas · ' + dur(lg.seg_games);
    x.fillText(dir, L - M - x.measureText(dir).width, A - 30);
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
    somPara();
  }

  /* ── a musiquinha de fundo ───────────────────────────────────────────────
     O tema que o Marcos escolheu, servido de /audio/retrospectiva.mp3 em
     loop. O navegador só deixa tocar depois de um gesto, e o play() nasce
     do clique no botão de abrir — então pode. O botão de som do topo
     desliga, e a escolha fica guardada no localStorage. */
  var somEl = null, somFade = null;
  var SOM_LEMBRA = 'retroSomDesligado';
  var SOM_VOLUME = 0.35;

  function somToca() {
    if (localStorage.getItem(SOM_LEMBRA) === '1') { somBotao(); return; }
    if (!somEl) {
      somEl = document.createElement('audio');
      somEl.id = 'retroAudio';
      somEl.src = '/audio/retrospectiva.mp3';
      somEl.loop = true;
      somEl.preload = 'auto';
      somEl.volume = 0;                           // o fade-in sobe daqui
      document.body.appendChild(somEl);
    }
    clearInterval(somFade);
    var p = somEl.play();
    if (p && p.catch) p.catch(function () { /* autoplay barrado? segue muda */ });
    somFade = setInterval(function () {           // sobe suave até o volume
      somEl.volume = Math.min(SOM_VOLUME, somEl.volume + 0.03);
      if (somEl.volume >= SOM_VOLUME) clearInterval(somFade);
    }, 90);
    somBotao();
  }

  function somPara() {
    if (!somEl) return;
    clearInterval(somFade);
    var passos = 0;
    somFade = setInterval(function () {           // desce suave e pausa
      passos++;
      somEl.volume = Math.max(0, somEl.volume - 0.05);
      /* O teto de passos é por causa do iPhone: lá audio.volume é só-leitura
         (fica em 1 pra sempre), o fade nunca chegava a zero e a música NÃO
         PARAVA NUNCA — aconteceu de verdade, 04/12. Aqui ela pausa de
         qualquer jeito depois de ~1,5 s. */
      if (somEl.volume <= 0 || passos > 24) { clearInterval(somFade); somEl.pause(); }
    }, 60);
  }

  function somBotao() {
    var bt = document.getElementById('retroSom');
    if (!bt) return;
    var mudo = localStorage.getItem(SOM_LEMBRA) === '1';
    bt.innerHTML = '<i class="bi bi-volume-' + (mudo ? 'mute' : 'up') + '-fill"></i>';
    bt.setAttribute('aria-label', mudo ? 'Ligar a música' : 'Desligar a música');
    bt.classList.toggle('mudo', mudo);
  }

  function somTroca() {
    var mudo = localStorage.getItem(SOM_LEMBRA) === '1';
    if (mudo) { localStorage.removeItem(SOM_LEMBRA); somToca(); }
    else { localStorage.setItem(SOM_LEMBRA, '1'); somPara(); somBotao(); }
  }

  /* ── animação ────────────────────────────────────────────────────────── */

  /* Cada cartão só ganha vida quando chega na tela: a classe `vivo` solta as
     animações do CSS, e os números grandes contam até o valor. Fazer isso na
     montagem gastaria a animação de 21 cartões de uma vez, e a pessoa só veria
     a do primeiro. */
  function animar() {
    var parado = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (observador) observador.disconnect();

    if (parado) {
      Array.prototype.forEach.call(deck.children, function (el) { el.classList.add('vivo'); });
      return;
    }

    observador = new IntersectionObserver(function (ents) {
      ents.forEach(function (e) {
        if (!e.isIntersecting) return;
        var cartao = e.target;
        if (cartao.classList.contains('vivo')) return;
        cartao.classList.add('vivo');
        var alvo = cartao.querySelector('.retro-num[data-alvo]');
        if (alvo) contar(alvo);
      });
    }, { root: deck, threshold: 0.55 });

    Array.prototype.forEach.call(deck.children, function (el) { observador.observe(el); });
  }

  function contar(el) {
    var fim = Number(el.dataset.alvo), span = el.querySelector('.n');
    if (!span || !isFinite(fim) || fim < 10) return;
    var t0 = performance.now(), ms = 900;
    (function passo(t) {
      var k = Math.min((t - t0) / ms, 1);
      span.textContent = n(Math.round(fim * (1 - Math.pow(1 - k, 3))));
      if (k < 1) requestAnimationFrame(passo);
    })(performance.now());
  }

  /* ── a imagem: desenhar, baixar, copiar ──────────────────────────────── */
  function ligarImagem(eu, lg) {
    var cv = document.getElementById('retroCanvas');
    if (!cv) return;

    var desenha = function () {
      try { desenharImagem(cv, eu, lg); }
      catch (e) { if (window.console) console.error('[retrospectiva] imagem:', e); }
    };
    // As fontes do site chegam depois do HTML; desenhar antes delas sai com a
    // fonte do sistema e o texto encolhe na hora que a boa carrega.
    if (document.fonts && document.fonts.ready) document.fonts.ready.then(desenha);
    else desenha();
    desenha();

    var nomeArq = 'retrospectiva-fba-' + (lg.ano || 2026) + '-' +
      String(eu.gm).toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '')
        .replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') + '.png';

    var baixar = document.getElementById('retroBaixar');
    if (baixar) baixar.addEventListener('click', function () {
      var a = document.createElement('a');
      a.download = nomeArq;
      a.href = cv.toDataURL('image/png');
      a.click();
      feito(baixar, '<i class="bi bi-check-lg"></i> Baixado', '<i class="bi bi-download"></i> Baixar');
    });

    var copiar = document.getElementById('retroCopiarImg');
    if (copiar) copiar.addEventListener('click', function () {
      var volta = '<i class="bi bi-clipboard"></i> Copiar imagem';
      if (!cv.toBlob || !navigator.clipboard || !window.ClipboardItem) {
        feito(copiar, '<i class="bi bi-download"></i> Use o Baixar', volta);
        return;
      }
      cv.toBlob(function (b) {
        if (!b) { feito(copiar, '<i class="bi bi-x-lg"></i> Não deu', volta); return; }
        navigator.clipboard.write([new window.ClipboardItem({ 'image/png': b })]).then(
          function () { feito(copiar, '<i class="bi bi-check-lg"></i> Copiada', volta); },
          function () { feito(copiar, '<i class="bi bi-download"></i> Use o Baixar', volta); }
        );
      }, 'image/png');
    });
  }

  function feito(bt, agora, depois) {
    bt.classList.add('feito');
    bt.innerHTML = agora;
    setTimeout(function () { bt.classList.remove('feito'); bt.innerHTML = depois; }, 2400);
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
    animar();
    ligarImagem(dados.eu, dados.liga);
  }

  function erro(msg, comBotao) {
    deck.innerHTML = '<div class="retro-erro"><i class="bi bi-emoji-frown"></i>' + esc(msg) +
      (comBotao
        ? '<br><button type="button" class="retro-bt" id="retroDenovo">' +
          '<i class="bi bi-arrow-clockwise"></i> Tentar de novo</button>'
        : '') + '</div>';
    total = 1; atual = 0;
    pontos.innerHTML = '';
    conta.textContent = '';
    btAnt.disabled = btProx.disabled = true;
    var b = document.getElementById('retroDenovo');
    if (b) b.addEventListener('click', function () { abrir(null); });
  }

  function abrir(bt) {
    fundo.classList.add('aberto');
    document.body.classList.add('retro-travado');
    somToca();

    if (dados) { desenhar(); return; }

    deck.innerHTML = '<div class="retro-erro"><i class="bi bi-hourglass-split"></i>' +
      'Montando a sua retrospectiva…</div>';
    if (bt) bt.disabled = true;
    buscar(bt, 0);
  }

  /* A busca com paciência. Quando a liga inteira abre junto (aconteceu no
     lançamento, 04/12: o servidor recusou conexão de MySQL no pico), o erro
     é passageiro — então espera um pouco e tenta de novo sozinha, duas
     vezes, antes de entregar a tela triste. 401 não re-tenta: é login. */
  var ESPERAS = [1800, 4200];

  function buscar(bt, tent) {
    var denovo = function (msg) {
      if (tent < ESPERAS.length) {
        deck.innerHTML = '<div class="retro-erro"><i class="bi bi-hourglass-split"></i>' +
          'Muita gente abrindo a retrospectiva agora… tentando de novo.</div>';
        setTimeout(function () { buscar(bt, tent + 1); }, ESPERAS[tent]);
        return;
      }
      if (bt) bt.disabled = false;
      erro(msg, true);
    };

    fetch('/api/retro-ano.php', { credentials: 'same-origin' })
      .then(function (r) {
        return r.json()
          .then(function (j) { return { s: r.status, ok: r.ok, j: j }; })
          .catch(function () { return { s: r.status, ok: false, j: {} }; });
      })
      .then(function (res) {
        if (res.ok && !res.j.erro) {
          if (bt) bt.disabled = false;
          dados = res.j;
          desenhar();
          return;
        }
        if (!res.ok && res.s !== 401) { denovo(res.j.erro || 'Não deu pra montar agora.'); return; }
        if (bt) bt.disabled = false;
        erro(res.j.erro || 'Não deu pra montar agora.');   // login, ou recado do servidor
      })
      .catch(function () { denovo('A conexão caiu no meio.'); });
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

    var fx = document.getElementById('retroFechar');
    if (fx) fx.addEventListener('click', fechar);

    var som = document.getElementById('retroSom');
    if (som) som.addEventListener('click', somTroca);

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
