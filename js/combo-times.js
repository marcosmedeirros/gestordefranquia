/* BUSCAR O TIME DIGITANDO, na tela de pontuação (09/12/2026)
 *
 * A ordem da temporada é preenchida vaga por vaga num <select> com a liga
 * inteira dentro. Numa liga de 30 times, pôr o Coyotes no 14º lugar é abrir
 * a lista e rolar até achar — e repetir isso trinta vezes, duas conferências
 * mais a geral. Digitar "coy" e ele aparecer é o que faltava.
 *
 * O <select> CONTINUA SENDO A FONTE DA VERDADE. Ele só fica escondido atrás
 * do campo de busca: continua no formulário, continua com o mesmo `name`,
 * e `_updateStandingsUnique` continua sumindo com o time já usado mexendo
 * nas options dele. Trocar o select por um input quebraria o salvamento, o
 * rascunho, o contador do play-in e a regra de não repetir time — tudo isso
 * lê `select.value`. Aqui nada disso muda de lugar.
 *
 * Escolher um time dispara o `change` do select, então os onchange que já
 * estavam no HTML (unicidade, ordem geral, cache do rascunho) rodam como
 * sempre rodaram.
 */
(function () {
  'use strict';

  /* SÓ OS SELETORES DE TIME.
     São as duas listas longas da tela: as vagas da ordem (leste_rank_N,
     oeste_rank_N, geral_rank_N) e o time de cada prêmio, campeão e vice
     (*_team_id) — todas com a liga inteira dentro.
     O seletor de JOGADOR fica como está, de propósito: ele já abre com o
     elenco de um time só, que é curto, e lá a lista pronta é mais rápida
     que digitar. */
  const ALVO = 'select[name*="_rank_"], select[name$="_team_id"]';

  /* "Pererês" tem que achar com "pereres", e "COY" com "coy". */
  const limpo = s => String(s || '')
    .normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim();

  /* A seta do form-select, redesenhada aqui porque ela também precisa ir
     inline nos campos que herdam `background:` de um style do HTML. */
  const CARET = "url(\"data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3e%3cpath fill='none' stroke='%23999' stroke-linecap='round' stroke-linejoin='round' stroke-width='2' d='m2 5 6 6 6-6'/%3e%3c/svg%3e\")";

  function estilo() {
    if (document.getElementById('cbtCss')) return;
    const st = document.createElement('style');
    st.id = 'cbtCss';
    /* O CSS anda junto do componente de propósito: ele é usado numa tela só
       e some inteiro se este arquivo sair. */
    st.textContent = `
      .cbt { position: relative; flex: 1 1 auto; min-width: 0; }
      /* A seta é o que diz "isto é um seletor, não uma caixa de texto" —
         sem ela o campo some no meio dos outros e ninguém clica. É o mesmo
         desenho do form-select, pra linha ficar igual às de cima. */
      .cbt-input {
        width: 100%; border-radius: 10px; padding: .25rem 1.9rem .25rem .5rem;
        font-size: .875rem; line-height: 1.5;
        background: #1a1a1a; color: #fff; cursor: pointer;
        border: 1px solid var(--border-orange, rgba(249,115,22,.35));
        background-image: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3e%3cpath fill='none' stroke='%23999' stroke-linecap='round' stroke-linejoin='round' stroke-width='2' d='m2 5 6 6 6-6'/%3e%3c/svg%3e");
        background-repeat: no-repeat;
        background-position: right .6rem center;
        background-size: 13px 10px;
      }
      .cbt.cbt-aberto .cbt-input { cursor: text; }
      .cbt-input::placeholder { color: #6b7280; }
      .cbt-input:focus {
        outline: none; border-color: var(--orange, #f97316);
        box-shadow: 0 0 0 2px rgba(249,115,22,.15);
      }
      .cbt-input.cbt-vazio { color: #6b7280; }
      .cbt-lista {
        position: absolute; z-index: 1080; left: 0; right: 0; top: calc(100% + 3px);
        max-height: 260px; overflow-y: auto;
        background: #15151a; border: 1px solid rgba(255,255,255,.14);
        border-radius: 10px; box-shadow: 0 10px 28px rgba(0,0,0,.55);
        padding: 4px;
      }
      .cbt-item {
        display: block; width: 100%; text-align: left; border: 0; background: none;
        color: #e5e7eb; font-size: 13px; padding: 7px 9px; border-radius: 7px;
        cursor: pointer; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
      }
      .cbt-item:hover, .cbt-item.cbt-ativo { background: rgba(249,115,22,.16); color: #fff; }
      .cbt-item b { color: var(--orange, #f97316); font-weight: 700; }
      .cbt-nada { padding: 9px; font-size: 12.5px; color: #6b7280; }
    `;
    document.head.appendChild(st);
  }

  function enfeitar(sel) {
    if (sel._cbt) return;
    if (sel.multiple) return;
    sel._cbt = true;
    estilo();

    const box = document.createElement('div');
    box.className = 'cbt';
    const input = document.createElement('input');
    input.type = 'text';
    input.placeholder = '— escolha ou digite —';
    input.autocomplete = 'off';

    /* O CAMPO VESTE A ROUPA DO SELECT QUE ELE COBRE.
       A tela tem dois visuais: as vagas da ordem usam classe (form-select
       bg-dark border-orange) e os prêmios usam style inline (panel-3, borda
       cinza, cantos menores). Herdar os dois é o que faz a busca passar
       despercebida — um campo com cara própria no meio da coluna pareceria
       outra coisa, de outra tela. */
    input.className = 'cbt-input' + (sel.className ? ' ' + sel.className : '');
    const styleDoSelect = sel.getAttribute('style') || '';
    if (styleDoSelect) {
      input.style.cssText = styleDoSelect;
      /* A seta vem por último, senão o `background:` do style inline a
         apaga — shorthand limpa o background-image. */
      input.style.backgroundImage = CARET;
      input.style.backgroundRepeat = 'no-repeat';
      input.style.backgroundPosition = 'right .6rem center';
      input.style.backgroundSize = '13px 10px';
      input.style.paddingRight = '1.9rem';
      input.style.cursor = 'pointer';
    }
    box.appendChild(input);

    /* O select continua no DOM, logo ao lado: é ele que o formulário manda
       e que o resto do código lê. Só não aparece. */
    sel.parentNode.insertBefore(box, sel);
    sel.style.display = 'none';
    /* O select tinha o flex da linha; agora quem ocupa o espaço é a caixa. */
    box.style.flex = sel.style.flex || '1 1 auto';
    if (/width\s*:\s*100%/.test(styleDoSelect)) box.style.width = '100%';

    let lista = null;
    let marcado = -1;

    /* Vaga vazia é vazia: a option de valor nulo tem texto ("—" na ordem,
       "Selecione..." nos prêmios) e escrevê-lo no campo faria o placeholder
       nunca aparecer — e pior, "Selecione..." parece um time escolhido. */
    const nomeDe = v => {
      if (!v) return '';
      const o = Array.from(sel.options).find(x => x.value === String(v));
      return o ? o.textContent : '';
    };

    const sincronizar = () => {
      const n = nomeDe(sel.value);
      input.value = n;
      input.dataset.v = sel.value || '';
      input.classList.toggle('cbt-vazio', !n);
      if (!n) input.value = '';
    };

    /* Só o que dá pra escolher: option sem valor é o travessão, e option
       hidden é time que já está em outra vaga — quem sumiu da lista do
       select tem que sumir daqui também, senão a busca ofereceria um time
       que o select recusa. */
    const disponiveis = () => Array.from(sel.options)
      .filter(o => o.value && !o.hidden && !o.disabled)
      .map(o => ({ v: o.value, n: o.textContent }));

    const fechar = () => {
      if (lista) { lista.remove(); lista = null; }
      box.classList.remove('cbt-aberto');
      marcado = -1;
    };

    const escolher = (v) => {
      sel.value = v;
      sincronizar();
      fechar();
      /* É aqui que a tela inteira reage: os onchange do HTML original
         (unicidade, ordem geral, cache do rascunho) escutam este evento. */
      sel.dispatchEvent(new Event('change', { bubbles: true }));
    };

    const abrir = (texto) => {
      box.classList.add('cbt-aberto');
      const busca = limpo(texto);
      const achados = disponiveis()
        .filter(t => !busca || limpo(t.n).includes(busca))
        /* Quem COMEÇA com o que foi digitado vem primeiro: "car" deve
           trazer Carpinteros antes de Vancouver Caribous. */
        .sort((a, b) => {
          if (!busca) return 0;
          const pa = limpo(a.n).startsWith(busca) ? 0 : 1;
          const pb = limpo(b.n).startsWith(busca) ? 0 : 1;
          return pa - pb;
        });

      if (!lista) {
        lista = document.createElement('div');
        lista.className = 'cbt-lista';
        box.appendChild(lista);
      }
      marcado = achados.length ? 0 : -1;

      if (!achados.length) {
        lista.innerHTML = '<div class="cbt-nada">Nenhum time com esse nome aqui.</div>';
        return;
      }

      lista.innerHTML = achados.map((t, i) => {
        let rotulo = t.n.replace(/[<>&]/g, c => ({ '<': '&lt;', '>': '&gt;', '&': '&amp;' }[c]));
        if (busca) {
          // Marca em laranja o pedaço que ele digitou.
          const pos = limpo(t.n).indexOf(busca);
          if (pos >= 0) {
            rotulo = rotulo.slice(0, pos) + '<b>' + rotulo.slice(pos, pos + busca.length)
                   + '</b>' + rotulo.slice(pos + busca.length);
          }
        }
        return `<button type="button" class="cbt-item${i === 0 ? ' cbt-ativo' : ''}" data-v="${t.v}">${rotulo}</button>`;
      }).join('');

      lista.querySelectorAll('.cbt-item').forEach(b => {
        // mousedown, não click: o blur do input chega antes do click e
        // fecharia a lista debaixo do dedo.
        b.addEventListener('mousedown', ev => { ev.preventDefault(); escolher(b.dataset.v); });
      });
    };

    const mover = (passo) => {
      if (!lista) return;
      const itens = Array.from(lista.querySelectorAll('.cbt-item'));
      if (!itens.length) return;
      marcado = (marcado + passo + itens.length) % itens.length;
      itens.forEach((b, i) => b.classList.toggle('cbt-ativo', i === marcado));
      itens[marcado].scrollIntoView({ block: 'nearest' });
    };

    input.addEventListener('focus', () => { sincronizar(); input.select(); abrir(''); });
    input.addEventListener('input', () => abrir(input.value));
    input.addEventListener('blur', () => {
      // Texto solto não vira time: volta pro que estava escolhido.
      setTimeout(() => { fechar(); sincronizar(); }, 120);
    });
    input.addEventListener('keydown', ev => {
      if (ev.key === 'ArrowDown') { ev.preventDefault(); if (!lista) abrir(input.value); else mover(1); }
      else if (ev.key === 'ArrowUp') { ev.preventDefault(); mover(-1); }
      else if (ev.key === 'Enter') {
        ev.preventDefault();
        const alvo = lista?.querySelector('.cbt-item.cbt-ativo');
        if (alvo) escolher(alvo.dataset.v);
      } else if (ev.key === 'Escape') { fechar(); sincronizar(); input.blur(); }
      else if (ev.key === 'Tab') { fechar(); }
      else if (ev.key === 'Backspace' && !input.value && sel.value) {
        // Campo vazio e apagou de novo: solta a vaga.
        escolher('');
      }
    });

    sel.addEventListener('change', sincronizar);
    sincronizar();
  }

  function varrer(raiz) {
    (raiz || document).querySelectorAll?.(ALVO).forEach(enfeitar);
  }

  /* As vagas são remontadas em vários momentos — ao trocar de liga, ao
     restaurar um rascunho, ao mudar o número de times. Em vez de caçar cada
     um desses pontos, o observador pega qualquer select novo que apareça, e
     reacerta o texto quando o valor muda por código (restaurar rascunho não
     dispara `change`). */
  let agendado = false;
  const obs = new MutationObserver(() => {
    if (agendado) return;
    agendado = true;
    requestAnimationFrame(() => {
      agendado = false;
      varrer(document);
      document.querySelectorAll(ALVO).forEach(sel => {
        const campo = sel.parentNode?.querySelector('.cbt-input');
        if (campo && campo.dataset.v !== (sel.value || '')) {
          sel.dispatchEvent(new Event('cbt-sync'));
          campo.dataset.v = sel.value || '';
          const o = Array.from(sel.options).find(x => x.value === sel.value);
          campo.value = o && o.value ? o.textContent : '';
        }
      });
    });
  });

  function iniciar() {
    varrer(document);
    obs.observe(document.body, { childList: true, subtree: true });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', iniciar);
  } else {
    iniciar();
  }
})();
