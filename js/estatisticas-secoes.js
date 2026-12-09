/* AS 28 SEÇÕES, EM CATEGORIAS (09/12/2026)
 *
 * Os rankings nasceram um a um e foram ficando empilhados: vinte e oito
 * quadros em sequência, do playoff à disciplina, sem nada dizendo onde um
 * assunto acaba e outro começa. Achar "sweeps sofridos" era rolar até ver.
 *
 * A barra agrupa por assunto e mostra um de cada vez. Quem quer tudo clica
 * em Tudo — o comportamento antigo continua a um clique de distância, que é
 * o mínimo que se deve a quem já conhecia a página.
 *
 * O mapa mora aqui, no cliente, porque as seções são escritas por
 * renderSection() no PHP e marcá-las lá seria editar 28 chamadas para um
 * agrupamento que é de navegação, não de dado.
 */
(function () {
  'use strict';

  const CATEGORIAS = [
    { id: 'tudo', nome: 'Tudo', secoes: null },
    { id: 'playoff', nome: 'Playoff e títulos', secoes:
      ['playoffs', 'streak', 'jejum', 'titulos', 'dinastia', 'eterno-vice', 'seed-medio',
       'margem-finais', 'sweeps-dados', 'sweeps-sofridos', 'jogo7', 'rivais', 'dominio'] },
    { id: 'trades', nome: 'Trades', secoes:
      ['trade-pairs', 'trade-dir', 'parceiros', 'ofertas', 'trades-aceitas',
       'picks-1a-rodada', 'trades-recusadas'] },
    { id: 'draft', nome: 'Draft e Free Agency', secoes:
      ['draftados', 'draft-ovr', 'fa', 'orig-top5', 'top5picks'] },
    { id: 'elenco', nome: 'Elenco', secoes: ['jovem', 'velho'] },
    { id: 'disciplina', nome: 'Disciplina', secoes: ['punicoes'] },
  ];

  function iniciar() {
    const blocos = [...document.querySelectorAll('.section-block[id]')];
    if (blocos.length < 4) return;   // página mudou de forma: não force nada

    const barra = document.createElement('div');
    barra.className = 'sec-barra';
    barra.innerHTML = CATEGORIAS.map((c, i) =>
      `<button type="button" class="sec-cat${i === 0 ? ' on' : ''}" data-cat="${c.id}">${c.nome}</button>`).join('');
    blocos[0].parentNode.insertBefore(barra, blocos[0]);

    /* O filtro de liga já esconde seções (as de liga única). Mexer no
       display delas aqui faria uma seção da NEXT reaparecer na ELITE: por
       isso a categoria usa uma classe própria e deixa o display em paz. */
    const aplicar = catId => {
      const cat = CATEGORIAS.find(c => c.id === catId);
      blocos.forEach(b => b.classList.toggle('sec-fora', !!(cat.secoes && !cat.secoes.includes(b.id))));
      barra.querySelectorAll('.sec-cat').forEach(b => b.classList.toggle('on', b.dataset.cat === catId));
      try { localStorage.setItem('fbaStatsCat', catId); } catch (e) {}
    };

    barra.querySelectorAll('.sec-cat').forEach(b =>
      b.addEventListener('click', () => {
        aplicar(b.dataset.cat);
        barra.scrollIntoView({ block: 'start', behavior: 'smooth' });
      }));

    // Quem escolheu uma categoria não quer voltar pra "Tudo" a cada visita.
    let salvo = 'tudo';
    try { salvo = localStorage.getItem('fbaStatsCat') || 'tudo'; } catch (e) {}
    if (CATEGORIAS.some(c => c.id === salvo)) aplicar(salvo);
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', iniciar);
  else iniciar();
})();
