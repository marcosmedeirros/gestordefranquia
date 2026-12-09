/* CENTRAL DE CONTROLE DAS PUNIÇÕES (09/12/2026)
 *
 * A tela era um formulário só: liga, time, infração do edital, salvar. Pra
 * saber quem estava punido, era abrir time por time no histórico; e metade do
 * catálogo era rótulo que nenhum arquivo do projeto cumpria.
 *
 * Aqui estão as duas coisas que faltavam:
 *   1. PUNIR AGORA  — escolhe a pena, o time e aplica, sem procurar o artigo.
 *      O caminho do quadro continua logo abaixo e continua sendo o certo
 *      quando a infração está no edital: só ele conta reincidência.
 *   2. PAINEL POR TIME — a liga inteira de relance, com escudo e as tags do
 *      que pesa sobre cada um.
 *
 * A regra desta tela é não mentir: cada pena vem marcada como AUTOMÁTICA (o
 * sistema cumpre sozinho) ou REGISTRO (quem executa é o admin). Foi fingir o
 * contrário que deixou "proibido de usar o leilão" sem efeito por meses.
 */
(function () {
  'use strict';

  const $ = id => document.getElementById(id);
  const esc = s => (s == null ? '' : String(s))
    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

  const chamar = async (path, opts = {}) => {
    const res = await fetch('/api/' + path, {
      headers: { 'Content-Type': 'application/json' },
      credentials: 'same-origin',
      ...opts,
    });
    let body = {};
    try { body = await res.json(); } catch (e) {}
    if (!res.ok || body.success === false) throw body;
    return body;
  };

  const avisar = (tipo, msg) =>
    (typeof showAlert === 'function') ? showAlert(tipo, msg) : null;

  /* O ícone é só sinalização — a informação que vale é o selo de automático
     ou registro, logo abaixo do nome. */
  const ICONE = {
    ADVERTENCIA: 'bi-exclamation-circle', BAN_TRADES: 'bi-arrow-left-right',
    BAN_TRADES_PICKS: 'bi-ticket-detailed', BAN_FREE_AGENCY: 'bi-person-dash',
    PERDA_TRADES: 'bi-dash-circle', CICLO_SEM_TROCA: 'bi-slash-circle',
    PERDA_PICK_1R: 'bi-ticket-perforated', PERDA_PICK_ESPECIFICA: 'bi-ticket',
    RECUO_PICKS: 'bi-arrow-down-square', ROTACAO_AUTOMATICA: 'bi-cpu',
    TETO_MINUTOS: 'bi-stopwatch', BAN_LEILAO: 'bi-hammer',
    LEILAO_COMPULSORIO: 'bi-box-arrow-up', ANULACAO_TRADE: 'bi-x-octagon',
    PERDA_MOEDAS: 'bi-coin', MULTA_MOEDAS: 'bi-cash-stack',
    REDUCAO_ODDS: 'bi-dice-3', SUSPENSAO_CANAIS: 'bi-chat-dots',
    EXCLUSAO_LIGA: 'bi-door-closed',
  };

  let EFEITOS = [];
  let DURACOES = {};
  let TIMES = [];          // da liga aberta, pro select
  let ligaAtual = '';
  let escolhido = null;

  /* ─── Punir agora ─────────────────────────────────────────────────── */

  function pintarEfeitos() {
    const box = $('cenEfeitos');
    if (!box) return;
    box.innerHTML = EFEITOS.map(e => {
      const auto = e.modo === 'aplica';
      return `<button type="button" class="cen-efeito" data-efeito="${esc(e.efeito)}">
          <i class="bi ${ICONE[e.efeito] || 'bi-exclamation-triangle'}"></i>
          <span>
            <b>${esc(e.label)}</b>
            <span class="cen-selo ${auto ? 'auto' : 'reg'}">${auto ? 'automática' : 'só registro'}</span>
          </span>
        </button>`;
    }).join('');

    box.querySelectorAll('.cen-efeito').forEach(b => {
      b.addEventListener('click', () => abrirForm(b.dataset.efeito));
    });
  }

  function abrirForm(nome) {
    const e = EFEITOS.find(x => x.efeito === nome);
    const box = $('cenForm');
    if (!e || !box) return;

    escolhido = e;
    document.querySelectorAll('.cen-efeito').forEach(b =>
      b.classList.toggle('on', b.dataset.efeito === nome));

    const opcoesTimes = TIMES.map(t =>
      `<option value="${t.id}">${esc(t.nome)}</option>`).join('');

    const prazo = e.pede_prazo
      ? `<div class="col-md-4 mb-3">
           <label class="form-label">Até quando</label>
           <select id="cenPrazo" class="form-select">
             ${Object.entries(DURACOES).map(([k, v]) =>
               `<option value="${esc(k)}"${k === 'TEMPORADA' ? ' selected' : ''}>${esc(v)}</option>`).join('')}
           </select>
         </div>` : '';

    /* Pena de saldo ganha o botão "tudo" ao lado do número e o saldo do GM
       logo abaixo: dá pra levar o que ele tem sem o admin ter que ir
       conferir em outra tela e copiar o valor na mão. */
    const valor = e.pede_valor
      ? `<div class="col-md-4 mb-3">
           <label class="form-label">${esc(e.pede_valor)}</label>
           <div class="cen-valor-linha">
             <input type="number" min="1" id="cenValor" class="form-control" placeholder="ex.: 500">
             ${e.moeda ? '<button type="button" class="cen-tudo" id="cenTudo">tudo</button>' : ''}
           </div>
           ${e.moeda ? '<div class="cen-saldo" id="cenSaldo">Escolha o time pra ver o saldo.</div>' : ''}
         </div>` : '';

    const trade = e.pede_trade
      ? `<div class="col-12 mb-3">
           <label class="form-label">Qual troca anular</label>
           <select id="cenTroca" class="form-select"><option value="">Escolha o time primeiro…</option></select>
         </div>` : '';

    const pick = e.pede_pick
      ? `<div class="col-12 mb-3">
           <label class="form-label">Qual pick</label>
           <select id="cenPick" class="form-select"><option value="">Escolha o time primeiro…</option></select>
         </div>` : '';

    box.style.display = '';
    box.innerHTML = `
      <div class="cen-form-head">
        <i class="bi ${ICONE[e.efeito] || 'bi-exclamation-triangle'}" style="color:var(--red)"></i>
        ${esc(e.label)}
        <span class="cen-selo ${e.modo === 'aplica' ? 'auto' : 'reg'}">
          ${e.modo === 'aplica' ? 'automática' : 'só registro'}</span>
      </div>
      <div class="row">
        <div class="col-md-4 mb-3">
          <label class="form-label">Time</label>
          <select id="cenTime" class="form-select">
            <option value="">Escolha o time…</option>${opcoesTimes}
          </select>
        </div>
        ${valor}${prazo}
        ${trade}${pick}
        <div class="col-12 mb-3">
          <label class="form-label">Motivo <span style="text-transform:none;font-weight:400">(aparece no histórico do time)</span></label>
          <input type="text" id="cenMotivo" class="form-control" placeholder="ex.: elenco acima do cap na virada">
        </div>
        <div class="col-12 mb-3">
          <label class="form-label">Observações <span style="text-transform:none;font-weight:400">(opcional)</span></label>
          <textarea id="cenNotas" class="form-control" rows="2" placeholder="print, contexto, o que foi combinado no grupo…"></textarea>
        </div>
      </div>
      ${e.modo === 'registra'
        ? `<div class="cen-aviso"><i class="bi bi-info-circle"></i>
             Esta punição fica registrada e aparece na tag do time, mas <b>quem executa é você</b> —
             o sistema não sabe cumprir esta.</div>`
        : ''}
      <div class="d-flex gap-2 mt-2">
        <button id="cenAplicar" class="btn-submit" style="max-width:220px">
          <i class="bi bi-check2-circle"></i> Aplicar
        </button>
        <button id="cenCancelar" class="btn-submit-outline" style="max-width:140px">Cancelar</button>
      </div>
      <div id="cenResultado"></div>`;

    $('cenCancelar').addEventListener('click', fecharForm);
    $('cenAplicar').addEventListener('click', aplicar);
    $('cenTime').addEventListener('change', ev => {
      if (e.pede_trade) carregarTrocas(ev.target.value);
      if (e.pede_pick) carregarPicks(ev.target.value);
      if (e.moeda) carregarSaldo(ev.target.value, e.moeda);
    });
    $('cenTudo')?.addEventListener('click', () => {
      if (saldoAtual == null) {
        $('cenSaldo').textContent = 'Escolha o time primeiro.';
        return;
      }
      $('cenValor').value = saldoAtual;
    });

    box.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }

  function fecharForm() {
    escolhido = null;
    const box = $('cenForm');
    if (box) { box.style.display = 'none'; box.innerHTML = ''; }
    document.querySelectorAll('.cen-efeito').forEach(b => b.classList.remove('on'));
  }

  /* O saldo do GM escolhido, pra "tudo" saber quanto é tudo. */
  let saldoAtual = null;

  async function carregarSaldo(teamId, moeda) {
    const txt = $('cenSaldo');
    saldoAtual = null;
    if (!txt) return;
    if (!teamId) { txt.textContent = 'Escolha o time pra ver o saldo.'; return; }
    txt.textContent = 'Vendo o saldo…';
    try {
      const d = await chamar(`punicoes.php?action=saldo&team_id=${encodeURIComponent(teamId)}`);
      if (!d.tem_gm) {
        txt.textContent = 'Este time está sem GM — não há de quem tirar.';
        return;
      }
      saldoAtual = Number(d[moeda] || 0);
      const nome = moeda === 'moedas' ? 'moedas' : 'FBA Points';
      txt.textContent = `O GM tem ${saldoAtual.toLocaleString('pt-BR')} ${nome}.`;
    } catch (err) {
      txt.textContent = 'Não deu pra ver o saldo.';
    }
  }

  async function carregarTrocas(teamId) {
    const sel = $('cenTroca');
    if (!sel) return;
    if (!teamId) { sel.innerHTML = '<option value="">Escolha o time primeiro…</option>'; return; }
    sel.innerHTML = '<option value="">Carregando…</option>';
    try {
      const d = await chamar(`punicoes.php?action=trocas&team_id=${encodeURIComponent(teamId)}`);
      sel.innerHTML = d.trocas.length
        ? '<option value="">Escolha a troca…</option>' + d.trocas.map(t =>
            `<option value="${t.tipo}:${t.id}">${esc(t.quando)} — ${esc(t.rotulo)}</option>`).join('')
        : '<option value="">Este time não tem troca aceita pra anular</option>';
    } catch (err) {
      sel.innerHTML = '<option value="">Não deu pra carregar as trocas</option>';
    }
  }

  async function carregarPicks(teamId) {
    const sel = $('cenPick');
    if (!sel) return;
    if (!teamId) { sel.innerHTML = '<option value="">Escolha o time primeiro…</option>'; return; }
    sel.innerHTML = '<option value="">Carregando…</option>';
    try {
      const d = await chamar(`punicoes.php?action=picks&team_id=${encodeURIComponent(teamId)}`);
      const lista = d.picks || [];
      sel.innerHTML = lista.length
        ? '<option value="">A mais próxima que ele tiver</option>' + lista.map(p =>
            `<option value="${p.id}">${esc(p.label || (p.season_year + ' — ' + p.round + 'ª rodada'))}</option>`).join('')
        : '<option value="">Sem pick disponível</option>';
    } catch (err) {
      sel.innerHTML = '<option value="">Não deu pra carregar as picks</option>';
    }
  }

  async function aplicar() {
    if (!escolhido) return;
    const btn = $('cenAplicar');
    const saida = $('cenResultado');
    const teamId = $('cenTime').value;

    if (!teamId) {
      saida.innerHTML = '<div class="cen-aviso err">Escolha o time.</div>';
      return;
    }

    const corpo = {
      action: 'aplicar_direto',
      team_id: Number(teamId),
      efeito: escolhido.efeito,
      motivo: ($('cenMotivo')?.value || '').trim(),
      notes: ($('cenNotas')?.value || '').trim(),
    };
    if (escolhido.pede_valor) {
      const v = Number($('cenValor')?.value || 0);
      /* Pena de saldo aceita o campo vazio: significa levar tudo. Nas
         outras, número vazio não quer dizer nada — recuar o time em
         "nenhuma" posição não é uma pena, é um registro em branco. */
      if ((!v || v <= 0) && !escolhido.moeda) {
        saida.innerHTML = `<div class="cen-aviso err">Esta punição precisa de um número: ${esc(escolhido.pede_valor)}.</div>`;
        return;
      }
      if (v > 0) corpo.valor = v;
    }
    if (escolhido.pede_prazo) corpo.duracao = $('cenPrazo')?.value || 'TEMPORADA';
    if (escolhido.pede_pick && $('cenPick')?.value) corpo.pick_id = Number($('cenPick').value);
    if (escolhido.pede_trade) {
      const v = $('cenTroca')?.value || '';
      if (!v) {
        saida.innerHTML = '<div class="cen-aviso err">Escolha qual troca anular.</div>';
        return;
      }
      const [tipo, id] = v.split(':');
      corpo.trade_tipo = tipo;
      corpo.trade_id = Number(id);
    }

    const time = TIMES.find(t => String(t.id) === String(teamId));
    /* Pena de saldo diz na confirmação quanto sai: "tudo" sem número ao
       lado é o tipo de clique de que a gente se arrepende depois. */
    let quanto = '';
    if (escolhido.moeda) {
      const nome = escolhido.moeda === 'moedas' ? 'moedas' : 'FBA Points';
      quanto = corpo.valor
        ? ` Saem ${corpo.valor.toLocaleString('pt-BR')} ${nome}.`
        : ` Sai o saldo INTEIRO de ${nome}${saldoAtual != null ? ' (' + saldoAtual.toLocaleString('pt-BR') + ')' : ''}.`;
    }
    const pergunta = `Aplicar "${escolhido.label}" no ${time ? time.nome : 'time'}?${quanto}`;
    if (typeof confirmarSite === 'function' && !await confirmarSite(pergunta)) return;

    btn.disabled = true;
    btn.innerHTML = '<i class="bi bi-hourglass-split"></i> Aplicando…';
    try {
      const d = await chamar('punicoes.php', { method: 'POST', body: JSON.stringify(corpo) });
      /* Os avisos são o retorno honesto do que aconteceu de verdade: "recuo
         aplicado da 3 pra 8", ou "a liga não tem draft aberto, fica pendente".
         Engolir isso devolveria um "pronto!" que não quer dizer nada. */
      const avisos = (d.avisos || []).filter(Boolean);
      saida.innerHTML = `<div class="cen-aviso ok"><i class="bi bi-check2-circle"></i> Punição aplicada.</div>`
        + avisos.map(a => `<div class="cen-aviso">${esc(a)}</div>`).join('');
      avisar('success', 'Punição aplicada');
      await carregarPainel();
      if ($('cenMotivo')) $('cenMotivo').value = '';
      if ($('cenNotas')) $('cenNotas').value = '';
    } catch (err) {
      saida.innerHTML = `<div class="cen-aviso err">${esc(err.error || 'Não deu pra aplicar.')}</div>`;
    } finally {
      btn.disabled = false;
      btn.innerHTML = '<i class="bi bi-check2-circle"></i> Aplicar';
    }
  }

  /* ─── Painel por time ─────────────────────────────────────────────── */

  let PAINEL = [];

  async function carregarPainel() {
    const box = $('cenPainel');
    if (!box || !ligaAtual) return;
    box.className = 'cen-vazio';
    box.textContent = 'Carregando…';
    try {
      const d = await chamar(`punicoes.php?action=painel&league=${encodeURIComponent(ligaAtual)}`);
      PAINEL = d.times || [];
      TIMES = PAINEL.map(t => ({ id: t.team_id, nome: t.nome }));
      pintarPainel();
    } catch (err) {
      box.className = 'cen-vazio';
      box.textContent = 'Não deu pra carregar o painel desta liga.';
    }
  }

  function pintarPainel() {
    const box = $('cenPainel');
    if (!box) return;
    const soPunidos = $('cenSoPunidos')?.checked;
    const lista = soPunidos
      ? PAINEL.filter(t => t.ativos.length || t.pendentes.length)
      : PAINEL;

    if (!lista.length) {
      box.className = 'cen-vazio';
      box.textContent = soPunidos
        ? 'Ninguém cumprindo punição nesta liga.'
        : 'Esta liga não tem times.';
      return;
    }

    box.className = 'cen-times';
    box.innerHTML = lista.map(t => {
      const tags = [];
      // O que corre no tempo: a tag diz até quando.
      t.ativos.forEach(a => tags.push(
        `<span class="cen-tag" title="${esc(a.label)} — ${esc(a.texto || '')}">${esc(a.tag || a.label)}</span>`));
      /* Pena de evento, pela mesma régua da ficha: paga, esperando um
         gatilho que existe, na mão do admin, ou simplesmente não executada.
         O card e a ficha do mesmo time discordando é pior que os dois
         errados juntos — é não saber em qual acreditar. */
      t.pendentes.forEach(p => {
        const [classe, estado] = p.cobrada
          ? ['paga', 'cumprida']
          : p.modo === 'registra'  ? ['evento', 'você executa']
          : ESPERA_EVENTO.has(p.efeito) ? ['evento', 'esperando o momento']
          : ['falhou', 'não foi executada'];
        tags.push(
          `<span class="cen-tag ${classe}" title="${esc(p.rotulo || p.label)} — ${estado}">
             ${esc(p.tag || p.label)}${p.valor ? ' ' + p.valor : ''}${p.cobrada ? ' ✓' : ''}</span>`);
      });

      const logo = t.logo || '/img/default-team.png';
      /* A FICHA CORRIDA, em número grande.
         As tags dizem o que pesa agora; este número diz quantas vezes o time
         já foi punido — reincidência se lê de relance, sem abrir time por
         time. Conta tudo que não foi revertido, de qualquer temporada. */
      const n = Number(t.total || 0);
      return `<div class="cen-time${tags.length ? ' punido' : ''}" data-time="${t.team_id}" data-nome="${esc(t.nome)}" title="ver as punições deste time">
          <div class="cen-time-top">
            <img src="${esc(logo)}" alt="" onerror="this.src='/img/default-team.png'">
            <b>${esc(t.nome)}</b>
            <span class="cen-num${n ? '' : ' zero'}" title="${n} punição${n === 1 ? '' : 'ões'} no histórico">${n}</span>
          </div>
          ${tags.length
            ? `<div class="cen-tags">${tags.join('')}</div>`
            /* Com histórico e nada correndo, "Sem punição" contradiz o
               número ao lado. São coisas diferentes: o número é a ficha
               corrida, a linha é o que pesa hoje. */
            : `<span class="cen-limpo">${n ? 'Nada em aberto' : 'Nunca foi punido'}</span>`}
        </div>`;
    }).join('');

    box.querySelectorAll('[data-time]').forEach(c =>
      c.addEventListener('click', () => abrirFicha(c.dataset.time, c.dataset.nome)));
  }

  /* ─── A ficha do time ───────────────────────────────────────────────
     Clicar no card abre tudo que já pesou sobre aquele time, com o botão
     de reverter em cada uma. Antes isso era uma lista da liga inteira, em
     ordem de data, onde achar um time era rolar até ele. */

  /* Só duas penas têm gatilho futuro: o recuo espera o draft abrir, as
     bolinhas esperam a loteria rodar. Todas as outras são cobradas no
     instante em que são aplicadas — se não foram, ninguém vai cobrar. */
  const ESPERA_EVENTO = new Set(['RECUO_PICKS', 'REDUCAO_ODDS']);

  function estadoDa(p) {
    if (p.reverted_at) return ['revert', 'revertida'];
    if (p.cobrada) return ['fim', 'cumprida'];

    const tipo = String(p.effect_type || p.type || '').toUpperCase();
    const meta = EFEITOS.find(e => e.efeito === tipo);

    // Pena que o sistema nunca cumpriu: quem executa é ele, e a tag diz isso.
    if (meta && meta.modo === 'registra') return ['esperand', 'você executa'];
    if (meta && ESPERA_EVENTO.has(tipo)) return ['esperand', 'esperando o momento'];

    const v = (p.vigencia || '').toUpperCase();
    if (v && v !== 'EVENTO') return ['vale', 'valendo'];

    /* Automática, de evento, e não consta cobrada: é de antes de o efeito
       ganhar executor. Nada vai cobrá-la — dizer "esperando o momento"
       prometeria uma cobrança que não vem. */
    if (meta && meta.modo === 'aplica') return ['falhou', 'não foi executada'];
    return ['fim', 'registrada'];
  }

  async function abrirFicha(teamId, nome) {
    const painel = $('cenFichaPanel'), box = $('cenFicha');
    if (!painel || !box) return;
    painel.style.display = '';
    $('cenFichaNome').textContent = nome;
    box.className = 'cen-vazio';
    box.textContent = 'Carregando…';
    painel.scrollIntoView({ behavior: 'smooth', block: 'nearest' });

    try {
      const d = await chamar(`punicoes.php?action=punishments&team_id=${encodeURIComponent(teamId)}`);
      const lista = d.punishments || [];
      if (!lista.length) {
        box.className = 'cen-vazio';
        box.textContent = 'Este time nunca foi punido.';
        return;
      }
      box.className = '';
      box.innerHTML = lista.map(p => {
        const [classe, rotulo] = estadoDa(p);
        const quando = (p.created_at || '').slice(0, 10).split('-').reverse().join('/');
        /* Só o motivo: o punishment_label já é o título da linha, e repetir
           ele embaixo foi o que encheu a ficha de texto igual. */
        const detalhe = p.motive || '';
        /* Reverter uma punição já revertida não faz nada; cumprida ainda
           pode ser revertida, porque o revert sabe devolver pick e troca. */
        const podeReverter = !p.reverted_at;
        return `<div class="cen-ficha-item">
            <div class="cen-ficha-corpo">
              <div class="cen-ficha-titulo">${esc(p.punishment_label || p.effect_type || p.type)}</div>
              <div class="cen-ficha-meta">
                ${esc(quando)}${detalhe ? ' · ' + esc(detalhe) : ''}
                ${p.notes ? '<br>' + esc(p.notes) : ''}
              </div>
            </div>
            <span class="cen-ficha-estado ${classe}">${rotulo}</span>
            ${podeReverter
              ? `<button type="button" class="cen-btn-txt" data-reverter="${p.id}"
                         data-rotulo="${esc(p.punishment_label || p.effect_type || p.type)}">reverter</button>`
              : ''}
          </div>`;
      }).join('');

      box.querySelectorAll('[data-reverter]').forEach(b =>
        b.addEventListener('click', () => reverter(b.dataset.reverter, b.dataset.rotulo, teamId, nome)));
    } catch (err) {
      box.className = 'cen-vazio';
      box.textContent = 'Não deu pra carregar as punições deste time.';
    }
  }

  async function reverter(id, rotulo, teamId, nome) {
    const pergunta = `Reverter "${rotulo}"? O que a punição tirou volta — pick, troca, trocas do ciclo.`;
    if (typeof confirmarSite === 'function' && !await confirmarSite(pergunta)) return;
    try {
      const d = await chamar('punicoes.php', {
        method: 'POST',
        body: JSON.stringify({ action: 'revert', punishment_id: Number(id) }),
      });
      /* O revert também fala: a troca voltou, ou o recuo já estava na ordem
         do draft e precisa de mão. Mostrar isso é o que separa "revertido"
         de "revertido pela metade e ninguém avisou". */
      const avisos = (d.avisos || []).filter(Boolean);
      avisar('success', 'Punição revertida');
      if (avisos.length && typeof fbaAlert === 'function') fbaAlert(avisos.join('\n\n'));
      else avisos.forEach(a => avisar('info', a));
      await carregarPainel();
      await abrirFicha(teamId, nome);
    } catch (err) {
      avisar('error', err.error || 'Não deu pra reverter.');
    }
  }

  /* ─── Liga aberta ─────────────────────────────────────────────────── */

  async function trocarLiga(liga) {
    if (!liga || liga === ligaAtual) return;
    ligaAtual = liga;
    if ($('cenPainelLiga')) $('cenPainelLiga').textContent = liga;
    document.querySelectorAll('.cen-liga').forEach(b =>
      b.classList.toggle('on', b.dataset.liga === liga));
    fecharForm();
    if ($('cenFichaPanel')) $('cenFichaPanel').style.display = 'none';
    await carregarPainel();
  }

  async function iniciar() {
    if (!$('cenEfeitos')) return;   // não é a punicoes.php

    try {
      const d = await chamar('punicoes.php?action=efeitos');
      EFEITOS = d.efeitos || [];
      DURACOES = d.duracoes || {};
      pintarEfeitos();
    } catch (err) {
      $('cenEfeitos').innerHTML = '<div class="cen-vazio">Não deu pra carregar o catálogo de punições.</div>';
    }

    try {
      const d = await chamar('punicoes.php?action=leagues');
      const ligas = d.leagues || [];
      const box = $('cenLigas');
      if (box) {
        box.innerHTML = ligas.map(l =>
          `<button type="button" class="cen-liga" data-liga="${esc(l)}">${esc(l)}</button>`).join('');
        box.querySelectorAll('.cen-liga').forEach(b =>
          b.addEventListener('click', () => trocarLiga(b.dataset.liga)));
      }
      /* ?league= vem de quem chegou pelo admin: cai na liga que estava
         aberta lá, em vez de na primeira da lista. */
      const q = (new URLSearchParams(location.search).get('league') || '').toUpperCase();
      await trocarLiga(ligas.includes(q) ? q : (ligas[0] || ''));
    } catch (err) {
      const box = $('cenLigas');
      if (box) box.innerHTML = '<span class="cen-limpo">Não deu pra carregar as ligas.</span>';
    }

    $('cenSoPunidos')?.addEventListener('change', pintarPainel);
    $('cenFichaFechar')?.addEventListener('click', () => {
      $('cenFichaPanel').style.display = 'none';
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', iniciar);
  } else {
    iniciar();
  }
})();
