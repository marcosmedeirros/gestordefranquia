<?php
require_once __DIR__ . '/backend/auth.php';
require_once __DIR__ . '/backend/db.php';
require_once __DIR__ . '/backend/helpers.php';
require_once __DIR__ . '/backend/loteria_grupos.php';   // sprint ativa e regras da loteria

/* O MODO ENSAIO SAIU em 18/09/2026, a pedido do Marcos. A tela agora abre
   sorteando de verdade: quem entra aqui veio conduzir a cerimônia, e um
   ensaio ao lado do sorteio oficial só criava a dúvida de qual dos dois
   estava valendo. */
requireAuth();
$user = getUserSession() ?: ['id' => 0, 'user_type' => 'visitante', 'name' => 'Visitante', 'league' => ''];
$pdo  = db();
$ehVisitante = empty($user['id']);

$isGlobalAdmin = !$ehVisitante && ($user['user_type'] ?? 'jogador') === 'admin';
$adminLeagues  = $ehVisitante ? [] : getAdminLeagues($pdo, (int)$user['id']);
// Qualquer jogador pode ver a loteria (regras + ordem já sorteada); só quem
// administra ELITE/NEXT/RISE/ROOKIE consegue de fato rodar a cerimônia e confirmar.
$canRunLottery = $isGlobalAdmin || !empty($adminLeagues);

/* O TIME VEM DE timeDaTela, NÃO DE user_id.
   No modo observador, o admin continua sendo dono do time dele — que é de
   outra liga. Buscando por user_id, esta tela via a liga real e ignorava o
   óculos: quem observava a RISE caía na loteria da ELITE. timeDaTela é a
   mesma função que o drafts.php usa e devolve o time da liga observada. */
require_once __DIR__ . '/backend/observador.php';
$team = $ehVisitante ? null : timeDaTela($pdo, (int)$user['id']);

/* QUEM VÊ O QUÊ.
   Quem administra vê as ligas que administra. Quem não administra vê a
   própria — a prévia da loteria (quem entra, em que grupo, com que chance)
   é a mesma informação que o comunicado anuncia, e escondê-la dos GMs só
   fazia a pergunta chegar por mensagem. Editar e sortear seguem sendo do
   admin: quem não é vê a tela inteira sem um único controle. */
$LIGAS_LOTERIA = ['ELITE', 'NEXT', 'RISE', 'ROOKIE'];

/* A loteria é sempre a do draft em CONFIGURAÇÃO — é a única que ainda não
   aconteceu. Sem draft em configuração não há loteria pra sortear: é ele que
   diz de qual temporada é a ordem. */
$buscarSessoes = function (array $ligas) use ($pdo, $LIGAS_LOTERIA) {
    $ligas = array_values(array_intersect($LIGAS_LOTERIA, $ligas));
    if (!$ligas) return [];
    $ph = implode(',', array_fill(0, count($ligas), '?'));

    /* SÓ A SPRINT ATUAL. A liga recomeça a cada edição e as temporadas
       antigas ficam no banco com a numeração que tinham — sem este corte,
       a Temporada 20 de uma edição encerrada volta a disputar com a atual. */
    $sprints = [];
    foreach ($ligas as $lg) {
        $sp = loteriaSprintAtiva($pdo, $lg);
        if ($sp !== null) $sprints[] = $sp;
    }
    if (!$sprints) return [];
    $phSprint = implode(',', array_fill(0, count($sprints), '?'));

    /* Uma loteria por liga: a da temporada mais alta em configuração.
       Sem esse corte, uma sessão antiga esquecida nesse estado — e elas
       existem — disputa com a atual e pode vencer, colocando a liga diante
       da loteria de uma temporada que já passou. */
    $st = $pdo->prepare("
        SELECT ds.id, ds.status, ds.league, s.season_number, s.year
        FROM draft_sessions ds
        JOIN seasons s ON s.id = ds.season_id
        WHERE ds.league IN ($ph) AND ds.status = 'setup'
          AND s.sprint_id IN ($phSprint)
        ORDER BY FIELD(ds.league,'ELITE','NEXT','RISE','ROOKIE'), s.season_number DESC, ds.id DESC
    ");
    $st->execute(array_merge($ligas, $sprints));

    $porLiga = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s) {
        if (!isset($porLiga[$s['league']])) $porLiga[$s['league']] = $s;
    }
    return array_values($porLiga);
};

/* A PÁGINA É DE UMA LIGA POR VEZ, E DÁ PRA TROCAR.
   Antes a liga era imposta: o admin via só as que administra e o GM só a
   própria, sem escolha nenhuma. Quem administra a NEXT e queria conferir a
   loteria da ELITE encontrava a mensagem de "nenhuma sessão encontrada",
   como se nada existisse em lugar nenhum.

   Agora a liga entra na URL e vira aba. As abas são as ligas que a pessoa
   conduz: o admin geral vê as quatro, o admin de uma liga vê a dela, e quem
   não administra fica na própria — que é a única que lhe diz respeito, e
   por isso nem aba tem. */
$minhaLiga = strtoupper((string)($team['league'] ?? $user['league'] ?? ''));
/* ESTA TELA É A LOTERIA DE QUEM ESTÁ OLHANDO — a da liga onde a pessoa
   joga. Sem seletor, sem abas: um GM abre aqui pra acompanhar a cerimônia
   da própria liga, e não pra escolher qual quer ver.

   Quem administra uma liga onde não joga chega por outro caminho: o card
   Loteria dentro daquela liga, no painel de admin, que manda a liga na URL.
   Conduzir o sorteio é ato de administração de uma liga específica, e o
   lugar disso é o painel dela — não uma tela que todos os GMs abrem. */
$ligaPedida = strtoupper((string)($_GET['liga'] ?? ''));
$podeConduzirPedida = in_array($ligaPedida, $LIGAS_LOTERIA, true)
    && ($isGlobalAdmin || in_array($ligaPedida, $adminLeagues, true));

if ($podeConduzirPedida) {
    $ligaAtual = $ligaPedida;                                  // veio do painel de admin
} elseif (in_array($minhaLiga, $LIGAS_LOTERIA, true)) {
    $ligaAtual = $minhaLiga;                                   // a liga onde a pessoa joga
} else {
    // Sem franquia: cai na primeira que administra, se administrar alguma.
    $porAdmin  = array_values(array_intersect($LIGAS_LOTERIA, $adminLeagues));
    $ligaAtual = $isGlobalAdmin ? 'ELITE' : ($porAdmin[0] ?? '');
}

/* Conduzir continua sendo de quem administra a liga aberta. Como a tela abre
   na liga de quem olha, na prática só aparece pra quem administra a própria
   liga; nos outros casos, quem chega pelo painel de admin. */
$podeConduzirEstaLiga = $ligaAtual !== ''
    && ($isGlobalAdmin || in_array($ligaAtual, $adminLeagues, true));

/* ── ENSAIO (?ensaio=1) ──────────────────────────────────────────────
 * Reencena a ÚLTIMA loteria já transmitida da liga, com a cerimônia de
 * verdade — este mesmo arquivo, as mesmas funções —, só que sem gravar
 * absolutamente nada: nem a transmissão, nem as reveladas, nem a ordem no
 * draft. Serve pra conferir a cerimônia fora de uma noite de loteria, que
 * é quando não dá pra testar.
 *
 * Só para quem conduz a liga: a ordem de uma loteria encerrada já é
 * pública, mas o botão de revelar não precisa estar na mão de todo mundo.
 *
 * As travas são DUAS, e de propósito: aqui o PHP não chama nenhuma rota de
 * escrita, e lá embaixo o JS troca por função vazia tudo que escreve.
 * Uma só bastaria; duas é o que deixa dormir tranquilo.
 */
$ensaio = isset($_GET['ensaio']) && $podeConduzirEstaLiga;
$ensaioOrdem = null;
$ensaioQuando = null;
if ($ensaio) {
    try {
        $stE = $pdo->prepare("SELECT ordem, atualizado_em FROM lottery_broadcast
                               WHERE league = ? AND reveladas <> ''
                            ORDER BY atualizado_em DESC LIMIT 1");
        $stE->execute([$ligaAtual]);
        if ($linhaE = $stE->fetch(PDO::FETCH_ASSOC)) {
            $ensaioOrdem  = json_decode((string)$linhaE['ordem'], true) ?: null;
            $ensaioQuando = $linhaE['atualizado_em'];
        }
    } catch (Throwable $e) {
        error_log('[lottery ensaio] ' . $e->getMessage());
    }
    if (!$ensaioOrdem) $ensaio = false;
}

/* A tabela da ordem mudou depois da cerimônia? Desfaz antes de desenhar,
   pra tela já abrir com a loteria a sortear. @see loteriaSeguirTabela */
foreach (($ligaAtual ? $buscarSessoes([$ligaAtual]) : []) as $sSeg) {
    loteriaSeguirTabela($pdo, (int)$sSeg['id']);
}
$setupSessions = $ligaAtual ? $buscarSessoes([$ligaAtual]) : [];

// Ordem já confirmada (via "Confirmar e aplicar ao draft") da liga aberta na
// tela — é o que se mostra quando não há loteria em curso.
$myViewLeague = $ligaAtual;
$confirmedOrder = [];
$confirmedSessionInfo = null;
if (in_array($myViewLeague, $LIGAS_LOTERIA, true)) {
    // Também só da edição atual: a ordem de um draft de edição encerrada não
    // é "a ordem desta temporada" pra ninguém que esteja jogando hoje.
    $stmtLastSession = $pdo->prepare("
        SELECT ds.id, s.season_number, s.year
        FROM draft_sessions ds
        JOIN seasons s ON s.id = ds.season_id
        WHERE ds.league = ? AND s.sprint_id = ?
        ORDER BY s.season_number DESC, ds.id DESC
        LIMIT 1
    ");
    $stmtLastSession->execute([$myViewLeague, loteriaSprintAtiva($pdo, $myViewLeague) ?? 0]);
    $lastSession = $stmtLastSession->fetch(PDO::FETCH_ASSOC);
    if ($lastSession) {
        $stmtOrder = $pdo->prepare("
            SELECT do.pick_position, CONCAT(t.city,' ',t.name) AS team_name, t.photo_url, t.conference
            FROM draft_order do
            JOIN teams t ON t.id = do.team_id
            WHERE do.draft_session_id = ? AND do.round = 1
            ORDER BY do.pick_position ASC
        ");
        $stmtOrder->execute([(int)$lastSession['id']]);
        $confirmedOrder = $stmtOrder->fetchAll(PDO::FETCH_ASSOC);
        if ($confirmedOrder) {
            $confirmedSessionInfo = $lastSession;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<script>document.documentElement.dataset.theme = localStorage.getItem('fba-theme') || 'dark';</script>
<?php include __DIR__ . '/includes/head-pwa.php'; ?>
<meta name="theme-color" content="#fc0025">
<title>Loteria do Draft · FBA Manager</title>
<link rel="icon" type="image/png" href="/games/fbagames.png">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
<link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@300;400;500;600;700;800;900&family=Inter:wght@400;500;600;700&family=Oswald:wght@400;600;700&display=swap" rel="stylesheet">
<style>
:root{--red:#fc0025;--red-soft:color-mix(in srgb, var(--red) 10%, transparent);--red-glow:color-mix(in srgb, var(--red) 30%, transparent);--bg:#07070a;--panel:#101013;--panel-2:#16161a;--panel-3:#1c1c21;--border:rgba(255,255,255,.06);--border-md:rgba(255,255,255,.10);--text:#f0f0f3;--text-2:#868690;--text-3:#7d7d85;--amber:#f59e0b;--green:#22c55e;--font:'Montserrat', sans-serif;--radius:14px;--radius-sm:10px;--sidebar-w:260px;--ease:cubic-bezier(.2,.8,.2,1);--t:200ms;--border-red:color-mix(in srgb, var(--red) 22%, transparent)}
:root[data-theme="light"]{--bg:#f6f7fb;--panel:#ffffff;--panel-2:#f2f4f8;--panel-3:#e9edf4;--border:#e3e6ee;--border-md:#d7dbe6;--text:#111217;--text-2:#5b6270;--text-3:#657080}
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
body{font-family:var(--font);background:var(--bg);color:var(--text);-webkit-font-smoothing:antialiased}
.icon-btn{width:34px;height:34px;border-radius:10px;background:transparent;border:1px solid var(--border);color:var(--text-2);display:flex;align-items:center;justify-content:center;font-size:15px;cursor:pointer;text-decoration:none;transition:all .2s}
.icon-btn:hover{background:var(--red-soft);border-color:var(--red);color:var(--red)}
.content{padding:20px 32px 40px;width:100%}
/* Cabeçalho padrão do site (mesmo de trades.php) — plano, sem card.
   Fica dentro de .content, então já herda o max-width/padding lateral da coluna. */
.page-hero{display:flex;align-items:flex-start;justify-content:space-between;flex-wrap:wrap;gap:14px;margin-bottom:24px}
.page-hero-eyebrow{font-size:11px;font-weight:600;letter-spacing:1.4px;text-transform:uppercase;color:var(--red);margin-bottom:4px}
.page-hero-title{font-size:26px;font-weight:800;color:var(--text);line-height:1.1}
.page-hero-sub{font-size:13px;color:var(--text-2);margin-top:4px;line-height:1.5}
.page-hero-actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.section-title{font-family:'Oswald',sans-serif;font-size:13px;font-weight:700;text-transform:uppercase;letter-spacing:.8px;color:var(--text-2);margin:22px 0 12px;display:flex;align-items:center;gap:8px}
.section-title i{color:var(--red)}
.info-hint{color:var(--text-3);font-size:12px;cursor:help;margin-left:4px}
.info-hint:hover{color:var(--red)}
.panel{background:var(--panel);border:1px solid var(--border);border-radius:var(--radius);padding:18px 20px;margin-bottom:16px}
.form-row{display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end}
.form-field{flex:1;min-width:200px}
.form-field label{font-size:12px;color:var(--text-2);margin-bottom:6px;display:block}
.form-field select{width:100%;background:var(--panel-3);border:1px solid var(--border);border-radius:8px;padding:9px 10px;color:var(--text);font-size:13px}
.btn-red{background:var(--red);border:none;border-radius:12px;padding:11px 20px;color:#fff;font-family:var(--font);font-weight:700;font-size:13px;cursor:pointer;display:inline-flex;align-items:center;gap:8px;transition:opacity .2s,transform .1s}
.btn-red:hover{opacity:.9}
.btn-red:active{transform:scale(.98)}
.btn-red:disabled{opacity:.45;cursor:not-allowed}
.btn-ghost2{background:transparent;border:1px solid var(--border);border-radius:12px;padding:11px 20px;color:var(--text-2);font-family:var(--font);font-weight:600;font-size:13px;cursor:pointer}
.btn-ghost2:hover{border-color:var(--border-red);color:var(--red)}
.empty{text-align:center;padding:24px;color:var(--text-3);font-size:13px}

/* Palco de revelação */
.reveal-stage{background:linear-gradient(160deg,var(--panel-2),var(--panel));border:1px solid var(--border-md);border-radius:18px;padding:30px 22px;text-align:center;position:relative;overflow:hidden}
.reveal-stage.armed{border-color:var(--border-red);box-shadow:0 0 0 1px var(--red-soft),0 20px 60px -20px var(--red-glow)}
/* camada de efeitos */
.reveal-fx{position:absolute;inset:0;pointer-events:none;z-index:0;overflow:hidden}
.reveal-stage > .reveal-pick,.reveal-stage > .reveal-card,.reveal-stage > .reveal-actions,.reveal-stage > .reveal-hint{position:relative;z-index:1}
/* burst radial ao assentar */
.reveal-stage.flash::after{content:'';position:absolute;left:50%;top:44%;width:16px;height:16px;border-radius:50%;transform:translate(-50%,-50%);pointer-events:none;z-index:0;animation:burstRing .75s ease-out forwards}
@keyframes burstRing{0%{box-shadow:0 0 0 0 var(--red-glow);opacity:.85}100%{box-shadow:0 0 0 380px transparent;opacity:0}}
/* subiu: brilho verde ambiente */
.reveal-stage.rise{animation:riseGlow 1.15s ease-out}
@keyframes riseGlow{0%{box-shadow:0 0 0 2px rgba(34,197,94,.55),0 0 70px -4px rgba(34,197,94,.65)}100%{box-shadow:0 0 0 1px var(--red-soft),0 20px 60px -20px var(--red-glow)}}
/* finale (#1): brilho dourado */
.reveal-stage.finale{animation:finaleGlow 1.4s ease-out}
@keyframes finaleGlow{0%{box-shadow:0 0 0 2px rgba(245,158,11,.6),0 0 90px 0 rgba(245,158,11,.55)}100%{box-shadow:0 0 0 1px var(--red-soft),0 20px 60px -20px var(--red-glow)}}
/* partículas subindo */
.fx-particle{position:absolute;bottom:34%;font-size:20px;font-weight:900;opacity:0;will-change:transform,opacity;animation:floatUp 1.15s ease-out forwards;z-index:0;text-shadow:0 0 8px currentColor}
@keyframes floatUp{0%{opacity:0;transform:translateY(10px) scale(.5)}15%{opacity:1}100%{opacity:0;transform:translateY(-160px) scale(1.25)}}
/* punch no número */
.reveal-number.punch{animation:numPunch .55s cubic-bezier(.2,1.3,.4,1)}
@keyframes numPunch{0%{transform:scale(.55);opacity:.2}55%{transform:scale(1.22)}100%{transform:scale(1)}}
.reveal-pick{font-family:'Oswald',sans-serif;font-size:14px;font-weight:700;letter-spacing:2px;text-transform:uppercase;color:var(--red)}
.reveal-card{margin:16px auto 4px;min-height:200px;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:8px}
.reveal-logo{width:120px;height:120px;border-radius:20px;object-fit:contain;background:var(--panel-3);border:1px solid var(--border-md);padding:8px;transition:opacity .3s,transform .3s}
.reveal-logo.pop{animation:logoPop .5s var(--ease)}
@keyframes logoPop{0%{transform:scale(.7);opacity:.3}60%{transform:scale(1.08)}100%{transform:scale(1)}}
.reveal-number{font-family:'Oswald',sans-serif;font-size:40px;font-weight:800;line-height:1;color:var(--text);opacity:.18}
.reveal-number.on{opacity:1;color:var(--red)}
.reveal-team{font-family:'Oswald',sans-serif;font-size:34px;font-weight:800;line-height:1.1;min-height:38px}
.reveal-team.shuffling{color:var(--text-2);filter:blur(.4px)}
.reveal-team.landed{animation:landPop .4s var(--ease)}
@keyframes landPop{0%{transform:scale(.82) translateY(6px);opacity:.35}55%{transform:scale(1.11) translateY(0)}78%{transform:scale(.97)}100%{transform:scale(1)}}
.reveal-move.up.show{animation:moveUpPop .6s cubic-bezier(.2,1.5,.4,1)}
@keyframes moveUpPop{0%{transform:scale(.5) translateY(18px);opacity:0}50%{transform:scale(1.22) translateY(-5px);opacity:1}100%{transform:scale(1) translateY(0)}}
.reveal-conf{font-size:12px;font-weight:700;letter-spacing:.5px;color:var(--text-3);text-transform:uppercase}
.reveal-move{margin-top:8px;display:inline-flex;align-items:center;gap:6px;font-size:14px;font-weight:800;padding:7px 18px;border-radius:999px;opacity:0;transition:opacity .3s}
.reveal-move.show{opacity:1}
.reveal-move.up{background:rgba(34,197,94,.14);color:var(--green);border:1px solid rgba(34,197,94,.35)}
.reveal-move.down{background:rgba(239,68,68,.14);color:#ef4444;border:1px solid rgba(239,68,68,.35)}
.reveal-move.same{background:var(--panel-3);color:var(--text-2);border:1px solid var(--border-md)}
.reveal-passed{margin-top:10px;display:none;flex-direction:column;align-items:center;gap:6px}
.reveal-passed.show{display:flex}
.reveal-passed-label{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.6px;color:var(--text-3)}
.reveal-passed-teams{display:flex;gap:8px;flex-wrap:wrap;justify-content:center}
.reveal-passed-team{display:inline-flex;align-items:center;gap:6px;background:rgba(34,197,94,.10);border:1px solid rgba(34,197,94,.30);border-radius:999px;padding:4px 10px 4px 4px;font-size:12px;font-weight:700;color:var(--green)}
.reveal-passed-team img{width:20px;height:20px;border-radius:6px;object-fit:contain;background:var(--panel-3)}
.reveal-actions{margin-top:18px;display:flex;gap:10px;justify-content:center;flex-wrap:wrap}
.reveal-hint{font-size:11px;color:var(--text-3);margin-top:10px}

/* Globo de bolinhas — sorteio de cada pick */
.ball-machine{position:relative;width:min(210px,62vw);height:min(210px,62vw);margin:0 auto;display:none}
.ball-machine.on{display:block}
.ball-globe{position:absolute;inset:0;border-radius:50%;border:3px solid var(--border-md);overflow:hidden;
  background:radial-gradient(circle at 32% 26%, rgba(255,255,255,.10), transparent 58%), var(--panel-3);
  box-shadow:inset 0 0 42px rgba(0,0,0,.55), 0 0 0 1px var(--red-soft)}
.ball-globe::after{content:'';position:absolute;left:14%;top:10%;width:34%;height:22%;border-radius:50%;
  background:rgba(255,255,255,.09);filter:blur(6px);pointer-events:none}
/* ── A BOLINHA NÃO TEM ANIMAÇÃO CSS, E É DE PROPÓSITO ─────────────────
   Ela era posicionada por keyframes com `transform: rotate() translateX(--r)
   rotate()`, e a cerimônia trocava esse transform duas vezes no meio do
   caminho: ao frear (`animation-duration: 3.6s !important`, que recalcula o
   progresso do ciclo) e ao sortear (`ballDrawn`, que só tem scale e por isso
   perdia a órbita inteira). Como transform é uma propriedade só, cada troca
   era um teleporte. Medido: 73px em média ao frear, até 136px, num globo de
   79px de raio — mais que o próprio raio.

   Agora quem posiciona é o requestAnimationFrame em spinBalls(), integrando
   o ângulo: a velocidade pode cair a zero e a bolinha pode caminhar até o
   centro sem nunca pular. Medido depois: 4,2px entre quadros, que é o que
   uma bolinha rápida anda mesmo a 60fps. */
.lottery-ball{position:absolute;left:50%;top:50%;width:42px;height:42px;margin:-21px 0 0 -21px;border-radius:50%;
  background:var(--panel);border:2px solid var(--border-md);display:flex;align-items:center;justify-content:center;
  overflow:hidden;box-shadow:0 2px 6px rgba(0,0,0,.45);will-change:transform,opacity}
.lottery-ball img{width:30px;height:30px;object-fit:contain;pointer-events:none}
.lottery-ball.drawn{z-index:5;border-color:var(--red);
  box-shadow:0 0 0 4px var(--red-soft),0 0 34px var(--red-glow)}

/* Urna — quem ainda está concorrendo */
.bowl-head{display:flex;align-items:baseline;gap:8px;flex-wrap:wrap}
.bowl-count{font-family:'Oswald',sans-serif;font-size:13px;font-weight:800;color:var(--red)}
.bowl{display:grid;grid-template-columns:repeat(auto-fill,minmax(120px,1fr));gap:10px}
.bowl-tile{display:flex;flex-direction:column;align-items:center;gap:6px;background:var(--panel-2);border:1px solid var(--border);border-radius:12px;padding:12px 8px;text-align:center;transition:all .35s var(--ease)}
.bowl-tile.leaving{opacity:0;transform:scale(.6);filter:grayscale(1)}
.bowl-logo{width:52px;height:52px;border-radius:12px;object-fit:contain;background:var(--panel-3);border:1px solid var(--border-md);padding:4px}
.bowl-name{font-size:11px;font-weight:700;line-height:1.15;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:100%}
.bowl-odds{font-family:'Oswald',sans-serif;font-size:15px;font-weight:800;color:var(--red)}
.bowl-pos{font-size:9px;color:var(--text-3);font-weight:700}
/* De quem era a pick. Menor e apagado que o nome de quem escolhe: é contexto,
   não o dado principal do bloco. */
.bowl-via{font-size:9px;color:var(--amber);font-weight:600;line-height:1.2;
  white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:100%}
/* Swap tem cor própria, e não a do "via": as duas coisas se parecem na tela e
   significam o oposto — "via" é dono definido, swap é dono a definir. */
.bowl-swap{font-size:8.5px;color:#a855f7;font-weight:800;letter-spacing:.03em;line-height:1.2;
  white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:100%}
.bowl-empty{color:var(--text-3);font-size:13px;text-align:center;padding:10px}

/* Quadro da ordem */
.board{display:grid;grid-template-columns:repeat(2,1fr);gap:8px}
/* min-width:0 porque o slot é item de grid: sem ele o grid respeita a
   largura mínima do conteúdo e o nome de um time comprido estufa a coluna
   pra fora da tela em vez de truncar. */
.board-slot{display:flex;align-items:center;gap:10px;background:var(--panel-2);border:1px solid var(--border);border-radius:10px;padding:9px 12px;transition:all .3s var(--ease);min-width:0}
.board-slot.pending{opacity:.5;border-style:dashed}
/* Slot editável (só na prévia): opaco, porque aqui o time já é conhecido —
   o "aguardando" tracejado é pra depois do sorteio, antes de revelar. */
.board-slot.editavel{opacity:1;border-style:solid}
/* Com as setas ocupando a direita, o nome é quem tem que ceder — sem o
   min-width:0 ele se recusa a encolher e empurra o slot para fora da tela. */
.board-slot.editavel .board-team{color:var(--text-1);min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.board-move{display:flex;flex-direction:column;gap:2px;margin-left:auto}
.board-move button{width:22px;height:16px;display:flex;align-items:center;justify-content:center;background:var(--panel);border:1px solid var(--border);border-radius:4px;color:var(--text-3);cursor:pointer;font-size:9px;padding:0;line-height:1}
.board-move button:hover:not(:disabled){color:var(--text-1);border-color:var(--red)}
.board-move button:disabled{opacity:.25;cursor:default}
.board-slot.movido{border-color:var(--red);box-shadow:0 0 0 1px var(--red-soft)}
/* Sticky: a tabela de chances tem dezesseis linhas e o quadro trinta e duas.
   Um aviso que rola pra fora da tela é um aviso que ninguém lê — e o preço
   de não lê-lo é perder a edição inteira ao trocar de página. */
.ordem-bar{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;
  position:sticky;top:8px;z-index:30;
  margin-bottom:10px;padding:9px 12px;border-radius:10px;font-size:12px;
  /* Duas camadas: o tom de alerta é translúcido de propósito, então precisa
     de um fundo opaco atrás — grudada no topo, ela passa por cima da tabela,
     e o texto das linhas atravessando o aviso o torna ilegível. */
  background:linear-gradient(var(--red-soft),var(--red-soft)),var(--panel-2);
  border:1px solid var(--border-red);color:var(--text-1);
  box-shadow:0 4px 14px rgba(0,0,0,.35)}
.ordem-bar-acoes{display:flex;gap:8px;flex-shrink:0}
@media(max-width:640px){
  .ordem-bar{font-size:11px}.ordem-bar-acoes{width:100%}.ordem-bar-acoes button{flex:1}
  /* No dedo, 16px de altura é alvo de errar: as setas crescem. */
  .board-move button{width:34px;height:24px;font-size:11px}
  /* No celular o selo não cabe junto das setas, e a posição 17 em diante já
     diz que dali pra baixo é playoff. */
  .board-slot.editavel .board-tag.playoff{display:none}
  /* A tabela de chances rola dentro do próprio painel; um seletor de 230px
     empurra as colunas de porcentagem pra longe demais desse scroll. */
  .balls-table .grupo-sel{max-width:132px}
}
.board-slot.locked{opacity:.62}
.board-slot.just{border-color:var(--red);box-shadow:0 0 0 1px var(--red-soft);animation:slotIn .45s var(--ease)}
@keyframes slotIn{0%{transform:translateY(6px);opacity:.3}100%{transform:translateY(0);opacity:1}}
.board-pos{font-family:'Oswald',sans-serif;font-size:16px;font-weight:800;color:var(--red);width:26px;text-align:center;flex-shrink:0}
.board-slot.locked .board-pos{color:var(--text-3)}
.board-logo{width:26px;height:26px;border-radius:7px;object-fit:contain;background:var(--panel-3);border:1px solid var(--border-md);flex-shrink:0;padding:2px}
.board-team{flex:1;min-width:0;font-size:13px;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;display:flex;align-items:center;gap:6px}
.board-team.q{color:var(--text-3);font-weight:400}
.board-tag{font-size:9px;font-weight:800;padding:2px 7px;border-radius:999px;flex-shrink:0;text-transform:uppercase;letter-spacing:.4px}
.board-tag.lottery{background:var(--red-soft);color:var(--red);border:1px solid var(--border-red)}
.board-tag.playoff{background:rgba(34,197,94,.10);color:var(--green);border:1px solid rgba(34,197,94,.28)}
.board-move{font-size:10px;font-weight:800;flex-shrink:0}
.board-move.up{color:var(--green)}.board-move.down{color:#ef4444}.board-move.same{color:var(--text-3)}

/* Chances */
.balls-table{width:100%;border-collapse:collapse;font-size:12px}
.balls-table th{padding:7px 8px;text-align:left;color:var(--text-3);font-weight:600;border-bottom:1px solid var(--border);font-size:10px;text-transform:uppercase}
.balls-table td{padding:7px 8px;border-bottom:1px solid var(--border)}
.balls-table tr:last-child td{border-bottom:none}
.balls-table td.num,.balls-table th.num{text-align:right;font-family:'Oswald',sans-serif;font-weight:700;font-variant-numeric:tabular-nums}
.balls-rodape{margin-top:10px;padding-top:9px;border-top:1px solid var(--border);font-size:11px;color:var(--text-3);line-height:1.5}
.liga-vinda{display:flex;align-items:center;gap:9px;flex-wrap:wrap;margin-bottom:14px;padding:10px 14px;
  border-radius:10px;font-size:12.5px;background:var(--panel);border:1px solid var(--border-md);color:var(--text-2)}
.liga-vinda i{color:var(--red)}
.liga-vinda b{color:var(--text)}
.liga-vinda a{margin-left:auto;color:var(--text-3);font-size:12px}
/* UMA COR POR GRUPO. São quatro grupos com quatro chances diferentes, e a
   tabela inteira em cinza obriga a ler o rótulo linha a linha pra saber
   quem está com quem. A cor identifica o grupo, não a qualidade dele. */
.cor-g1{--g:#a5b4fc}   /* 3 piores */
.cor-g2{--g:#6ee7b7}   /* fora do play-in */
.cor-g3{--g:#fcd34d}   /* eliminados no play-in */
.cor-g4{--g:#fca5a5}   /* derrotados no 7x8 */
/* Os mesmos quatro tons, escurecidos pro tema claro: os de cima são feitos
   pra brilhar sobre fundo escuro e somem sobre branco. */
:root[data-theme="light"] .cor-g1{--g:#4338ca}
:root[data-theme="light"] .cor-g2{--g:#047857}
:root[data-theme="light"] .cor-g3{--g:#a16207}
:root[data-theme="light"] .cor-g4{--g:#b91c1c}
.conf-chip.cor-g1,.conf-chip.cor-g2,.conf-chip.cor-g3,.conf-chip.cor-g4{
  color:var(--g);border-color:color-mix(in srgb, var(--g) 34%, transparent);
  background:color-mix(in srgb, var(--g) 11%, transparent)}
.bolinhas{display:inline-flex;gap:3px;vertical-align:middle}
.bolinha{width:9px;height:9px;border-radius:50%;background:var(--g,var(--red));
  box-shadow:0 0 5px color-mix(in srgb, var(--g,var(--red)) 55%, transparent)}
.grupo-sel.cor-g1,.grupo-sel.cor-g2,.grupo-sel.cor-g3,.grupo-sel.cor-g4{
  color:var(--g);border-color:color-mix(in srgb, var(--g) 30%, transparent)}
.grupo-sel{background:var(--panel-2);border:1px solid var(--border);border-radius:6px;color:var(--text-2);
  font-size:11px;font-family:inherit;padding:4px 6px;max-width:230px;cursor:pointer}
.grupo-sel:hover{border-color:var(--red)}
/* Marcado pelo admin (fato de jogo) x deduzido da ordem — a diferença
   precisa se ver, senão ninguém sabe o que já foi conferido. */
.grupo-sel.marcado{border-color:var(--border-red);color:var(--text-1);background:var(--red-soft)}
.conf-chip{font-size:9px;font-weight:800;padding:1px 6px;border-radius:999px;background:var(--panel-3);border:1px solid var(--border-md);color:var(--text-3);margin-left:6px}
.adjustments{display:flex;flex-direction:column;gap:8px}
/* Acordos resolvidos pela ordem: proteção e swap. Verde quando a pick passou
   pro credor, âmbar quando a proteção segurou, azul pro swap — o admin lê a
   lista de relance e o que importa é distinguir "mudou de dono" de "ficou". */
.ev{display:flex;gap:10px;align-items:flex-start;padding:9px 11px;border-radius:8px;
  border:1px solid var(--border);background:var(--panel-3);margin-bottom:7px}
.ev-tag{flex-shrink:0;font-size:9px;font-weight:800;letter-spacing:.04em;padding:2px 7px;
  border-radius:999px;background:rgba(34,197,94,.15);color:#22c55e;border:1px solid rgba(34,197,94,.35)}
.ev.barrado .ev-tag{background:rgba(245,158,11,.15);color:#f59e0b;border-color:rgba(245,158,11,.35)}
.ev.swap .ev-tag{background:rgba(96,165,250,.15);color:#60a5fa;border-color:rgba(96,165,250,.35)}
.ev-txt{font-size:12.5px;line-height:1.45;color:var(--text)}
.ev-extra{font-size:11.5px;color:var(--text-2);margin-top:3px}
.adjustment-item{display:flex;gap:8px;background:rgba(245,158,11,.08);border:1px solid rgba(245,158,11,.25);border-radius:10px;padding:10px 12px;font-size:12px;color:var(--text-2)}
.adjustment-item i{color:var(--amber);flex-shrink:0}
.rules-panel details{margin-bottom:8px}
.rules-panel summary{cursor:pointer;font-size:13px;font-weight:600;color:var(--text);padding:6px 0}
.rules-panel summary:hover{color:var(--red)}
.rules-panel .rules-body{font-size:12px;color:var(--text-2);padding:6px 0 10px 4px;line-height:1.6}
@media(max-width:640px){
  .content{padding:20px 16px 40px}
  .panel{padding:16px 14px}
  .form-row{flex-direction:column;align-items:stretch}
  .board{grid-template-columns:1fr}
  .reveal-team{font-size:22px}
}

/* -- Layout com menu lateral -- */
.app { display: flex; min-height: 100vh; }
.sidebar { position: fixed; top: 0; left: 0; width: 260px; height: 100vh; background: var(--panel); border-right: 1px solid var(--border); display: flex; flex-direction: column; z-index: 300; transition: transform var(--t) var(--ease); overflow-y: auto; scrollbar-width: none; }
.sidebar::-webkit-scrollbar { display: none; }
.sb-brand { padding: 22px 18px 18px; border-bottom: 1px solid var(--border); display: flex; align-items: center; gap: 12px; flex-shrink: 0; }
.sb-logo { width: 34px; height: 34px; border-radius: 9px; background: var(--red); display: flex; align-items: center; justify-content: center; font-weight: 800; font-size: 13px; color: #fff; flex-shrink: 0; }
.sb-brand-text { font-weight: 700; font-size: 15px; line-height: 1.1; }
.sb-brand-text span { display: block; font-size: 11px; font-weight: 400; color: var(--text-2); }
.sb-team { margin: 14px 14px 0; background: var(--panel-2); border: 1px solid var(--border); border-radius: var(--radius-sm); padding: 14px; display: flex; align-items: center; gap: 10px; flex-shrink: 0; }
.sb-team img { width: 40px; height: 40px; border-radius: 9px; object-fit: cover; border: 1px solid var(--border-md); flex-shrink: 0; }
.sb-team-name { font-size: 13px; font-weight: 600; color: var(--text); line-height: 1.2; }
.sb-team-league { font-size: 11px; color: var(--red); font-weight: 600; }
.sb-nav { flex: 1; padding: 12px 10px 8px; }
.sb-section { font-size: 10px; font-weight: 600; letter-spacing: 1.2px; text-transform: uppercase; color: var(--text-3); padding: 12px 10px 6px; }
.sb-nav a { font-family:'Inter',sans-serif; display: flex; align-items: center; gap: 10px; padding: 10px 10px; border-radius: var(--radius-sm); color: var(--text-2); font-size: 13px; font-weight: 500; text-decoration: none; margin-bottom: 2px; transition: all var(--t) var(--ease); }
.sb-nav a i { font-size: 15px; width: 18px; text-align: center; flex-shrink: 0; }
.sb-nav a:hover { background: var(--panel-2); color: var(--text); }
.sb-nav a.active { background: var(--red-soft); color: var(--red); font-weight: 600; }
.sb-nav a.active i { color: var(--red); }
.sb-theme-toggle{margin:10px 14px;display:flex;align-items:center;gap:8px;background:var(--panel-2);border:1px solid var(--border);border-radius:var(--radius-sm);padding:9px 12px;color:var(--text-2);font-family:var(--font);font-size:12px;font-weight:600;cursor:pointer;flex-shrink:0}
.sb-theme-toggle:hover{color:var(--text)}
.sb-footer { padding: 12px 14px; border-top: 1px solid var(--border); display: flex; align-items: center; gap: 10px; flex-shrink: 0; }
.sb-avatar { width: 30px; height: 30px; border-radius: 50%; object-fit: cover; border: 1px solid var(--border-md); flex-shrink: 0; }
.sb-username { font-size: 12px; font-weight: 500; color: var(--text); flex: 1; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.sb-logout { width: 26px; height: 26px; border-radius: 7px; background: transparent; border: 1px solid var(--border); color: var(--text-2); display: flex; align-items: center; justify-content: center; font-size: 12px; cursor: pointer; transition: all var(--t) var(--ease); text-decoration: none; flex-shrink: 0; }
.sb-logout:hover { background: var(--red-soft); border-color: var(--red); color: var(--red); }
.topbar { display: none; position: fixed; top: 0; left: 0; right: 0; height: 54px; background: var(--panel); border-bottom: 1px solid var(--border); align-items: center; padding: 0 16px; gap: 12px; z-index: 260; }
.topbar-title { font-weight: 700; font-size: 15px; flex: 1; }
.topbar-title em { color: var(--red); font-style: normal; }
.menu-btn { width: 34px; height: 34px; border-radius: 9px; background: var(--panel-2); border: 1px solid var(--border); color: var(--text); display: flex; align-items: center; justify-content: center; cursor: pointer; font-size: 17px; }
.sb-overlay { display: none; position: fixed; inset: 0; background: rgba(0,0,0,.65); backdrop-filter: blur(4px); z-index: 250; }
.sb-overlay.show { display: block; }
.main { margin-left: var(--sidebar-w); min-height: 100vh; width: calc(100% - var(--sidebar-w)); display: flex; flex-direction: column; }
/* Sem menu lateral (visitante do ensaio), a coluna reservada a ele viraria
   uma faixa vazia à esquerda de tudo. */
body.sem-menu .main { margin-left: 0; width: 100%; }
body.sem-menu .menu-btn { display: none; }
@media (max-width: 992px) {
  :root { --sidebar-w: 0px; }
  .sidebar { transform: translateX(-260px); }
  .sidebar.open { transform: translateX(0); }
  .main { margin-left: 0; width: 100%; padding-top: 54px; }
  .topbar { display: flex; }
  .content { padding-left: 16px; padding-right: 16px; }
  .page-hero-title { font-size: 18px; }
}
/* selo de swap: pick que veio de outro time */
.via-badge{display:inline-flex;align-items:center;gap:3px;font-size:9px;font-weight:800;letter-spacing:.5px;padding:2px 7px;border-radius:999px;background:rgba(168,85,247,.14);border:1px solid rgba(168,85,247,.38);color:#a855f7;text-transform:uppercase;white-space:nowrap;flex-shrink:0}
.reveal-via{margin-top:6px}
.reveal-via .via-badge{font-size:12px;padding:4px 12px}
.podium-via{margin-top:6px}

/* ── Pódio do top-3 (aparece quando o sorteio termina) ── */
.podium{display:none;grid-template-columns:1fr 1.18fr 1fr;gap:14px;align-items:end;margin-bottom:16px}
body.bc-complete .podium{display:grid}
.podium-item{background:linear-gradient(180deg,var(--panel-2),var(--panel));border:1px solid var(--border-md);border-radius:16px;padding:18px 14px 20px;text-align:center;position:relative;overflow:hidden;animation:podiumIn .6s cubic-bezier(.2,1.2,.4,1) backwards}
.podium-item:nth-child(1){animation-delay:.05s}
.podium-item:nth-child(2){animation-delay:.2s}
.podium-item:nth-child(3){animation-delay:.35s}
@keyframes podiumIn{0%{opacity:0;transform:translateY(26px) scale(.94)}100%{opacity:1;transform:translateY(0) scale(1)}}
.podium-logo{width:92px;height:92px;border-radius:18px;object-fit:contain;background:var(--panel-3);border:1px solid var(--border-md);padding:6px;margin:0 auto 10px;display:block}
.podium-pos{font-family:'Oswald',sans-serif;font-size:34px;font-weight:800;line-height:1}
.podium-name{font-family:'Oswald',sans-serif;font-size:19px;font-weight:700;margin-top:6px;line-height:1.15}
.podium-conf{font-size:11px;color:var(--text-3);text-transform:uppercase;letter-spacing:.5px;margin-top:3px}
.podium-move{margin-top:8px;display:inline-flex;align-items:center;gap:5px;font-size:11px;font-weight:800;padding:3px 10px;border-radius:999px}
.podium-move.up{background:rgba(34,197,94,.14);color:var(--green);border:1px solid rgba(34,197,94,.35)}
.podium-move.down{background:rgba(239,68,68,.14);color:#ef4444;border:1px solid rgba(239,68,68,.35)}
.podium-move.same{background:var(--panel-3);color:var(--text-2);border:1px solid var(--border-md)}
/* medalhas */
.podium-item.gold{border-color:rgba(245,158,11,.55);box-shadow:0 0 0 1px rgba(245,158,11,.22),0 0 46px -12px rgba(245,158,11,.55);padding-top:28px;padding-bottom:30px}
.podium-item.gold .podium-pos{color:#f59e0b;font-size:42px}
.podium-item.gold .podium-logo{width:118px;height:118px}
.podium-item.gold .podium-name{font-size:23px}
.podium-item.silver{border-color:rgba(203,213,225,.42)}
.podium-item.silver .podium-pos{color:#cbd5e1}
.podium-item.bronze{border-color:rgba(217,119,6,.45)}
.podium-item.bronze .podium-pos{color:#d97706}
@media(max-width:700px){.podium{grid-template-columns:1fr;align-items:stretch}}

/* Destaque do top-4 (vale sempre; brilha mais na transmissão) */
.board-slot.top4{position:relative;border-color:rgba(245,158,11,.45);background:linear-gradient(180deg,rgba(245,158,11,.10),transparent)}
.board-slot.top4 .board-pos{color:var(--amber)}
.board-slot.top4::after{content:'★';position:absolute;top:-7px;right:-6px;font-size:12px;color:var(--amber);text-shadow:0 0 6px rgba(245,158,11,.6)}

<?php include __DIR__ . '/includes/accent-color.php'; ?>
</style>
</head>
<body<?= $ehVisitante ? ' class="sem-menu"' : '' ?>>
<div class="app">

<?php /* O menu lateral é o painel de quem tem conta. Um visitante que chegou
         pelo link do ensaio não tem o que navegar ali — e cada item levaria
         a uma tela que o manda fazer login. */ ?>
<?php if (!$ehVisitante) include __DIR__ . '/includes/sidebar.php'; ?>
<div class="sb-overlay" id="sbOverlay"></div>

<header class="topbar">
  <button class="menu-btn" id="menuBtn"><i class="bi bi-list"></i></button>
  <div class="topbar-title">Loteria do <em>Draft</em></div>
  <a href="admin.php" class="icon-btn"><i class="bi bi-arrow-left"></i></a>
</header>

<main class="main">
 <div class="content">

  <div class="page-hero">
    <div>
      <div class="page-hero-eyebrow">Liga · Loteria</div>
      <h1 class="page-hero-title"><i class="bi bi-shuffle" style="color:var(--red);margin-right:8px"></i>Loteria do Draft</h1>
      <p class="page-hero-sub">Modelo 3-2-1 anti-tanking: os 16 times fora do playoff disputam as primeiras picks em 4 grupos com chances diferentes.</p>
    </div>
  </div>

  <?php /* Quem chegou pelo painel de admin está numa liga que não é a dele.
           Sem isso, nada na tela diria de qual liga é a loteria que ele está
           prestes a sortear. */ ?>
  <?php if ($podeConduzirPedida && $ligaAtual !== $minhaLiga): ?>
  <div class="liga-vinda">
    <i class="bi bi-shield-lock"></i>
    <span>Você está na loteria da <b><?= htmlspecialchars($ligaAtual) ?></b>, que administra.</span>
    <a href="/admin.php">Voltar ao painel</a>
  </div>
  <?php endif; ?>

  <?php /* A ordem já confirmada só interessa quando não há loteria em curso:
           havendo sessão em configuração, o que a tela mostra abaixo é a
           desta temporada, e repetir a do ano passado no topo confundiria. */ ?>
  <?php if (!$setupSessions): ?>
  <div class="section-title"><i class="bi bi-list-ol"></i> Ordem do draft<?= $ligaAtual ? ' · ' . htmlspecialchars($ligaAtual) : '' ?><?= $confirmedSessionInfo ? ' — Temporada ' . (int)$confirmedSessionInfo['season_number'] : '' ?></div>
  <div class="panel">
    <?php if (!$confirmedOrder): ?>
    <div class="empty"><i class="bi bi-hourglass-split" style="font-size:22px;display:block;margin-bottom:8px"></i>
      <?= $ligaAtual
        ? 'A ' . htmlspecialchars($ligaAtual) . ' ainda não sorteou a ordem do draft desta temporada.'
        : 'A loteria é de cada liga, e você ainda não tem franquia em nenhuma. Assim que estiver numa, ela aparece aqui.' ?>
      <?php /* O caminho pra destravar só vale pra quem pode percorrê-lo. */ ?>
      <?php if ($podeConduzirEstaLiga): ?>
      <div style="font-size:11px;color:var(--text-3);margin-top:8px">
        A loteria aparece aqui quando existir uma sessão de draft em configuração — ela é criada na tela de Draft.
      </div>
      <?php endif; ?>
    </div>
    <?php else: ?>
    <div class="board">
      <?php foreach ($confirmedOrder as $o): ?>
      <div class="board-slot">
        <span class="board-pos"><?= (int)$o['pick_position'] ?></span>
        <img class="board-logo" src="<?= htmlspecialchars($o['photo_url'] ?: '/img/default-team.png') ?>" alt="" onerror="this.src='/img/default-team.png'">
        <span class="board-team"><?= htmlspecialchars($o['team_name']) ?></span>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <?php if ($setupSessions): ?>

  <?php
    /* COM UM DRAFT SÓ, NÃO HÁ O QUE ESCOLHER.
       A loteria é sempre do draft que está em configuração. Quando existe um
       só — que é o caso normal, e sempre o caso de quem administra uma liga —
       o passo "escolha a sessão" era uma pergunta de resposta única: o admin
       tinha que confirmar no seletor aquilo que a tela já sabia.

       O seletor continua existindo (escondido) porque o resto da página lê o
       id dele. E ele volta a aparecer quando há mais de um draft aberto, que
       é quando a pergunta passa a ser de verdade — o admin de várias ligas
       precisa dizer de qual delas é a loteria. */
    $umDraftSo = count($setupSessions) === 1;
    $draftUnico = $umDraftSo ? $setupSessions[0] : null;
  ?>

  <?php if ($umDraftSo): ?>
  <div class="panel" style="display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap">
    <div>
      <div style="font-size:11px;font-weight:700;letter-spacing:.5px;text-transform:uppercase;color:var(--text-3)">
        Draft em configuração
      </div>
      <div style="font-size:16px;font-weight:800;margin-top:2px">
        <?php /* Sem o ano entre parênteses: o ano do jogo é de outra contagem
                 que a do calendário e, ao lado do número da temporada, confunde
                 mais do que informa. O que identifica o draft aqui é a liga e a
                 temporada. */ ?>
        <?= htmlspecialchars($draftUnico['league']) ?> · Temporada <?= (int)$draftUnico['season_number'] ?>
      </div>
    </div>
    <?php /* Sem botão de sortear: quem abre esta tela veio conduzir a
             cerimônia, e o sorteio acontece sozinho ao abrir (ver o boot lá
             embaixo). Refazer continua existindo, no painel do resultado. */ ?>
  </div>
  <select id="sessionSelect" style="display:none">
    <option value="<?= (int)$draftUnico['id'] ?>" selected></option>
  </select>

  <?php else: ?>
  <div class="section-title"><i class="bi bi-calendar2-check"></i> 1. Escolha a sessão de draft</div>
  <div class="panel">
    <div class="form-row">
      <div class="form-field">
        <label>Sessão de draft</label>
        <select id="sessionSelect">
          <?php foreach ($setupSessions as $s): ?>
          <option value="<?= (int)$s['id'] ?>">[<?= htmlspecialchars($s['league']) ?>] Temporada <?= (int)$s['season_number'] ?><?= $s['year'] ? ' (' . htmlspecialchars($s['year']) . ')' : '' ?> — sessão #<?= (int)$s['id'] ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>
  </div>
  <?php endif; ?>
  <?php endif; ?>

  <?php /* Este aviso mora FORA do bloco de resultado. O de dentro nunca era
           lido quando mais importava: se a prévia não vem, o bloco inteiro
           fica oculto e leva o aviso junto — a pessoa via a página muda e
           não tinha como saber por quê. */ ?>
  <?php if ($ensaio): ?>
    <?php /* A faixa é gritante de propósito: ninguém pode confundir um
             ensaio com a cerimônia de verdade olhando a tela de longe. */ ?>
    <div class="panel" style="border-color:var(--red);background:var(--red-soft);margin-bottom:14px">
      <b style="color:var(--red)"><i class="bi bi-cone-striped"></i> ENSAIO</b> —
      reencenação da loteria da <?= htmlspecialchars($ligaAtual) ?> de
      <?= htmlspecialchars(date('d/m/Y \à\s H:i', strtotime((string)$ensaioQuando))) ?>.
      <b>Nada aqui é gravado</b>: nem a transmissão, nem a ordem do draft. Recarregue para repetir.
      <a href="/lottery.php" style="color:var(--red)">Sair do ensaio</a>
    </div>
  <?php endif; ?>
  <div id="semLoteria" class="panel" style="display:none;border-color:rgba(245,158,11,.42)">
    <i class="bi bi-info-circle" style="color:var(--amber)"></i>
    <span id="semLoteriaTexto"></span>
  </div>

  <div id="resultSection" style="display:none">

    <?php /* Sai da tela no instante em que o sorteio de verdade acontece —
             ver setupBoardAndOdds. Enquanto está aqui, o que se vê embaixo é
             a ordem da campanha, não um resultado. */ ?>
    <div id="previaAviso" class="panel" style="display:none;border-color:var(--border-red)">
      <i class="bi bi-eye" style="color:var(--red)"></i>
      <b>Prévia</b> — estes são os times que entram na loteria, com o grupo e as chances de cada um.
      A ordem abaixo é a da <b>campanha</b>; nada foi sorteado ainda.
      <?= $podeConduzirEstaLiga
        ? 'O sorteio começa em instantes — se houver algo a corrigir na ordem, use o <b>Desfazer</b> e o <b>Salvar</b> da barra acima.'
        : 'A cerimônia do sorteio é feita pela administração da liga.' ?>
    </div>

    <?php /* A BARRA DE SALVAR fica aqui em cima, grudada no topo, porque a
             edição acontece em dois lugares distantes um do outro: a tag do
             grupo é trocada nesta tabela e a ordem no quadro, lá embaixo.
             Enquanto ela morava só no quadro, dava pra editar as chances,
             sair da página e perder tudo sem nunca ver o aviso. */ ?>
    <?php if ($podeConduzirEstaLiga): ?>
    <div id="ordemBar" class="ordem-bar" style="display:none">
      <span id="ordemBarTexto"></span>
      <span class="ordem-bar-acoes">
        <button class="btn-ghost2" id="btnOrdemDesfazer" type="button"><i class="bi bi-arrow-counterclockwise"></i> Desfazer</button>
        <button class="btn-red" id="btnOrdemSalvar" type="button"><i class="bi bi-check-lg"></i> Salvar</button>
      </span>
    </div>
    <?php endif; ?>

    <?php /* O PALCO É DE TODOS; OS BOTÕES, NÃO.
             A cerimônia acontece uma vez por ano e a liga inteira quer ver.
             Enquanto o palco existia só pra quem conduz, o resto olhava uma
             tela parada enquanto as picks saíam. Agora ele aparece pra todo
             mundo e acompanha o que o admin revela; só os botões de revelar
             e confirmar seguem sendo de quem conduz. */ ?>
    <div class="section-title"><i class="bi bi-stars"></i> 2. Revelação<i class="bi bi-question-circle info-hint" title="Clique em 'Revelar próxima' para revelar uma pick de cada vez, da última até a #1. O badge mostra se o time subiu ou caiu em relação à posição que teria só pela campanha."></i></div>
    <div class="reveal-stage" id="revealStage">
      <div class="reveal-fx" id="revealFx" aria-hidden="true"></div>
      <div class="reveal-pick" id="revealPickLabel">Pronto para começar</div>
      <div class="reveal-card">
        <div class="ball-machine" id="ballMachine" aria-hidden="true">
          <div class="ball-globe" id="ballGlobe"></div>
        </div>
        <img class="reveal-logo" id="revealLogo" src="/img/default-team.png" alt="" style="visibility:hidden" onerror="this.src='/img/default-team.png'">
        <div class="reveal-number" id="revealNumber">#?</div>
        <div class="reveal-team q" id="revealTeam">—</div>
        <div class="reveal-conf" id="revealConf"></div>
        <div class="reveal-via" id="revealVia"></div>
        <div class="reveal-move" id="revealMove"></div>
        <div class="reveal-passed" id="revealPassed"></div>
      </div>
      <div class="reveal-actions">
        <?php if ($podeConduzirEstaLiga): ?>
        <button class="btn-red" id="btnReveal"><i class="bi bi-caret-right-fill"></i> Revelar próxima escolha</button>
        <?php endif; ?>
      </div>
      <div class="reveal-hint" id="revealHint">A revelação começa pela última pick e sobe até a #1.</div>
    </div>

    <div class="section-title"><i class="bi bi-collection-fill"></i> Ainda na urna <span class="bowl-count" id="bowlCount"></span><i class="bi bi-question-circle info-hint" title="Times que ainda não foram revelados — qualquer um deles ainda pode pegar as melhores picks. A urna esvazia a cada revelação."></i></div>
    <div class="panel">
      <div class="bowl" id="bowl"></div>
    </div>

    <div class="section-title bc-podium-title" id="podiumTitle" style="display:none"><i class="bi bi-trophy-fill"></i> Pódio da loteria</div>
    <div class="podium" id="podium"></div>

    <div class="section-title"><i class="bi bi-list-ol"></i> Ordem do draft<i class="bi bi-question-circle info-hint" id="boardHint" title="Antes do sorteio dá pra corrigir a ordem com as setas. Em cima estão os times de loteria, na ordem da campanha — é dela que saem os grupos de bolinhas. Embaixo, os times de playoff na ordem em que escolhem: quem foi menos longe pica antes, e o campeão por último."></i></div>
    <div class="panel">
      <div class="board" id="board"></div>
    </div>

    <div id="adjustmentsSection" style="display:none">
      <div class="section-title"><i class="bi bi-shield-exclamation"></i> Ajustes anti-tanking aplicados</div>
      <div class="panel"><div class="adjustments" id="adjustmentsList"></div></div>
    </div>

    <?php /* AS DUAS TABELAS DE CHANCE FICAM NO FIM, e isso é escolha.
             Elas são a consulta de quem quer conferir a conta; o que a liga
             inteira abre a página pra ver é a bolinha saindo. Em cima delas,
             a cerimônia nascia meia tela abaixo e quem chegava pelo celular
             via duas tabelas de dezesseis linhas antes do palco. Continuam
             disponíveis desde antes do sorteio — só deixaram de ser a
             primeira coisa. */ ?>
    <?php /* "Chances da loteria (3-2-1)" ESCONDIDO em 04/11/2026, a pedido do Marcos. Fica no DOM (display:none) e não é apagado de propósito: o JS lá embaixo ainda preenche #ballsBody e #ballsRodape, e sem os elementos ele quebraria. Pra voltar a mostrar, é só tirar o style do div abaixo. */ ?><div id="chancesLoteria" style="display:none"><div class="section-title"><i class="bi bi-percent"></i> Chances da loteria (3-2-1)<i class="bi bi-question-circle info-hint" title="Os 16 times fora do playoff entram em 4 grupos. Cada grupo tem uma chance própria de conseguir uma pick no Top 3 e no Top 5. Ficam disponíveis desde antes do sorteio, pra todos saberem as probabilidades."></i></div>
    <div class="panel">
      <div style="overflow-x:auto">
        <table class="balls-table" id="ballsTable">
          <thead><tr><th>Time</th><th>Grupo</th><th>Bolinhas</th><th class="num">Pos</th><th class="num">Nº 1</th><th class="num">Top 3</th><th class="num">Top 5</th></tr></thead>
          <tbody id="ballsBody"></tbody>
        </table>
      </div>
      <div id="ballsRodape" class="balls-rodape"></div>
    </div>

    </div><?php /* fim do #chancesLoteria (escondido) */ ?>

    <?php /* A MATRIZ DE "chance de cair em cada escolha" SAIU em 30/09/2026,
             a pedido dele. Era uma tabela de dezesseis linhas por dezesseis
             colunas com duas casas decimais em cada célula — informação
             correta e ilegível, que num celular virava um borrão que se
             arrasta de lado. O que a liga pergunta antes do sorteio é
             "qual a minha chance da 1", e isso a tabela das bolinhas
             responde em Nº 1, Top 3 e Top 5.

             O servidor CONTINUA mandando `matriz` no payload: ela é a mesma
             conta que alimenta o simulador (api/loteria-simulador.php), e
             não custa nada a mais aqui. @see loteriaMatriz */ ?>

    <?php /* SÓ O REVELAR. Não há botão de confirmar nem de sortear: a ordem
             já está definida desde o salvar da temporada regular, e é gravada
             no draft na primeira revelação (ver aplicarAoDraft) -- quando a
             bolinha sai, ela já vale. Botão de sortear aqui dava a impressão
             de que a ordem nascia na cerimônia, e ainda permitia repetir o
             sorteio até sair uma ordem do agrado de quem conduz. */ ?>
    <?php if ($podeConduzirEstaLiga): ?>
    <div class="panel" id="confirmPanel" style="display:none">
      <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">
        <span style="font-size:11px;color:var(--text-3)">A ordem revelada já vale nas duas rodadas do draft.</span>
      </div>
    </div>
    <?php endif; ?>

    <!-- O que a ordem decidiu além das posições: proteção que passou ou não,
         e onde cada swap parou. Só aparece quando houve algum caso. -->
    <div class="panel" id="painelEventos" style="display:none">
      <div style="font-weight:800;font-size:13px;margin-bottom:10px">
        <i class="bi bi-shield-check"></i> Acordos resolvidos por esta ordem
      </div>
      <div id="eventosCorpo"></div>
      <div style="font-size:11px;color:var(--text-3);margin-top:10px">
        Proteção e swap só se resolvem quando a ordem sai — as picks já foram movidas.
      </div>
    </div>
  </div>

  <div class="section-title"><i class="bi bi-journal-text"></i> Como funciona</div>
  <div class="panel rules-panel">
    <details>
      <summary><i class="bi bi-diagram-2"></i> Quem entra na loteria</summary>
      <div class="rules-body">Playoff = os 8 melhores de cada conferência (16 no total). Todos os outros — os 16 times
      fora do playoff (posições 9 a 16 de cada conferência) — entram na loteria e disputam as 16 primeiras picks. Os 16
      do playoff pegam as últimas picks, em ordem inversa do quão longe foram (o campeão escolhe por último).</div>
    </details>
    <details>
      <summary><i class="bi bi-circle-half"></i> Os 4 grupos e as chances</summary>
      <div class="rules-body">Os 16 times de loteria são divididos em 4 grupos (modelo 3-2-1), cada um com bolinhas e
      chances próprias:<br>
      • <strong>3 piores recordes da liga</strong> — 2 bolinhas · 16% Top 3 / 28% Top 5<br>
      • <strong>4º ao 10º pior recorde (fora do play-in)</strong> — 3 bolinhas · 24% / 39% (a <em>maior</em> chance)<br>
      • <strong>Eliminados no play-in (9º e 10º de cada conferência)</strong> — 2 bolinhas · 16% / 28%<br>
      • <strong>Perdeu Jogo 2 Playin (os 2 menos ruins)</strong> — ou, quando não houve play-in, os dois times que
      ficaram em 9º nas conferências — 1 bolinha · 8% / 15% (a <em>menor</em> chance)<br>
      Assim o pior time deixa de ser o favorito à Pick 1 — quem tentou competir até o fim é mais premiado.</div>
    </details>
    <details>
      <summary><i class="bi bi-shield-exclamation"></i> Piso de proteção</summary>
      <div class="rules-body">Os 3 piores times não podem cair além da Pick 12; os demais times da loteria podem cair
      até a Pick 16. Se o sorteio esbarrar nessa trava, o ajuste é aplicado e aparece listado.</div>
    </details>
    <details>
      <summary><i class="bi bi-shuffle"></i> Como o sorteio e a revelação acontecem</summary>
      <div class="rules-body">O modelo 3-2-1 anti-tanking vale para as quatro ligas (ELITE, NEXT, RISE e ROOKIE): o pior time
      deixa de ser o favorito à Pick 1. A ordem é sorteada de uma vez no servidor e você revela pick por pick no clique.
      Os times do playoff (8 de cada conferência) ficam travados no fim da ordem.</div>
    </details>
  </div>
 </div>
</main>
</div>

<script>
(function(){
  const sidebar = document.getElementById('sidebar');
  const overlay = document.getElementById('sbOverlay');
  const menuBtn = document.getElementById('menuBtn');
  if (menuBtn) menuBtn.addEventListener('click', () => { sidebar?.classList.add('open'); overlay?.classList.add('show'); });
  if (overlay) overlay.addEventListener('click', () => { sidebar?.classList.remove('open'); overlay.classList.remove('show'); });

  const themeToggle = document.getElementById('themeToggle');
  const themeKey = 'fba-theme';
  const applyTheme = (theme) => {
    if (theme === 'light') {
      document.documentElement.setAttribute('data-theme', 'light');
      if (themeToggle) themeToggle.innerHTML = '<i class="bi bi-sun"></i><span>Modo claro</span>';
      return;
    }
    document.documentElement.removeAttribute('data-theme');
    if (themeToggle) themeToggle.innerHTML = '<i class="bi bi-moon"></i><span>Modo escuro</span>';
  };
  applyTheme(localStorage.getItem(themeKey) || 'dark');
  if (themeToggle) {
    themeToggle.addEventListener('click', () => {
      const current = document.documentElement.getAttribute('data-theme') === 'light' ? 'light' : 'dark';
      const next = current === 'light' ? 'dark' : 'light';
      localStorage.setItem(themeKey, next);
      applyTheme(next);
    });
  }
})();

function esc(s){ if(!s) return ''; return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }

/* selo "via XXX" quando a pick veio de outro time (swap/troca) */
function viaTag(o){
  /* NO SWAP NÃO EXISTE "VIA".
     A vaga não veio de uma troca de dono: ela é uma das duas do par, e quem
     fica com ela depende de qual saiu melhor. Depois de resolvido, o "via"
     ou apontava o próprio time ("Miami via MIA") ou dizia que a pick veio de
     alguém de quem ela não veio. O selo diz o que a vaga é. */
  const tipo = (o && (o.swap_lado || o.swap_tipo) || '').toUpperCase();
  if (tipo === 'SB' || tipo === 'SW') {
    /* Numa ordem antiga (transmitida antes de existir `swap_com_id`) o par não
       é resolvido e sobra o `swap_com`, que é a ORIGEM da pick do outro lado —
       e nessa vaga costuma ser o próprio time da linha. "Calgary Mooses · SWAP
       SW · Calgary Mooses" não diz nada: melhor só o lado. */
    let outro = o.swap_par_nome || o.swap_com;
    if (outro && o.team_name && outro.trim() === String(o.team_name).trim()) outro = null;
    const par = outro ? ' · ' + esc(outro) : '';
    return `<span class="via-badge" title="SWAP ${esc(tipo)}${par}">🔁 SWAP ${esc(tipo)}${par}</span>`;
  }
  return (o && o.is_swap && o.origin_abbr)
    ? `<span class="via-badge" title="Pick originalmente do ${esc(o.origin_name || '')}">via ${esc(o.origin_abbr)}</span>`
    : '';
}

/* pódio do top-3 (montado quando o sorteio termina) */
function renderPodium(){
  if (!result) return;
  const byPos = p => result.order.find(o => o.position === p);
  const p1 = byPos(1), p2 = byPos(2), p3 = byPos(3);
  if (!p1) return;
  const item = (o, cls) => {
    if (!o) return '';
    const d = o.delta || 0;
    const mv = d > 0 ? `<span class="podium-move up"><i class="bi bi-arrow-up-short"></i> Subiu ${d}</span>`
             : d < 0 ? `<span class="podium-move down"><i class="bi bi-arrow-down-short"></i> Caiu ${Math.abs(d)}</span>`
             : `<span class="podium-move same"><i class="bi bi-dash"></i> Manteve</span>`;
    const src = o.photo_url || LOGO_FALLBACK;
    return `<div class="podium-item ${cls}">
      <img class="podium-logo" src="${esc(src)}" alt="" loading="eager" onerror="this.src='${LOGO_FALLBACK}'">
      <div class="podium-pos">#${o.position}</div>
      <div class="podium-name">${esc(o.team_name)}</div>
      <div class="podium-conf">${esc(o.conference || '')}</div>
      ${o.is_swap ? `<div class="podium-via">${viaTag(o)}</div>` : ''}
      ${mv}
    </div>`;
  };
  // pódio clássico: 2º à esquerda, 1º ao centro (maior), 3º à direita
  $('podium').innerHTML = item(p2, 'silver') + item(p1, 'gold') + item(p3, 'bronze');
  $('podiumTitle').style.display = 'flex';
}

/* partículas que sobem no palco de revelação */
function spawnParticles(symbol, color, count){
  const fx = document.getElementById('revealFx');
  if (!fx) return;
  for (let i = 0; i < count; i++){
    const p = document.createElement('span');
    p.className = 'fx-particle';
    p.textContent = symbol;
    p.style.color = color;
    p.style.left = (6 + Math.random() * 88) + '%';
    p.style.bottom = (26 + Math.random() * 18) + '%';
    p.style.fontSize = (14 + Math.random() * 16) + 'px';
    p.style.animationDelay = (Math.random() * 0.3) + 's';
    fx.appendChild(p);
    setTimeout(() => p.remove(), 1600);
  }
}

let result = null;       // resposta do run_lottery
let revealQueue = [];    // posições de loteria a revelar (da última pra #1)
let seloDaRevelacao = 0; // @see aplicarRevelacao: pouso atrasado não pinta
let palcoMostra = null;  // que escolha está no palco agora, pra não repintar igual
let revealed = new Set();
let busy = false;

const $ = (id) => document.getElementById(id);

/**
 * SORTEIA. Chamada sozinha ao abrir a tela (ver o boot) e pelo "Sortear de
 * novo" — o botão de sortear no topo saiu: quem abre a loteria veio sortear,
 * e o clique a mais só atrasava a cerimônia.
 */
async function prepare(){
  const sel = $('sessionSelect');
  const sessionId = sel ? sel.value : '';
  const btn = $('btnRedo');

  if (!sessionId) return;

  if (btn) {
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Sorteando...';
  }
  try {
    const payload = { action: 'run_lottery', draft_session_id: parseInt(sessionId, 10) };
    const res = await fetch('/api/draft.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    });
    const data = await res.json();
    if (!data.success) { alert(data.error || 'Erro ao sortear a loteria.'); return; }
    result = data;
    setupBoardAndOdds(data);
    // Coloca a cerimônia no ar antes de revelar a primeira: quem estiver
    // com a página aberta passa a ver o quadro desta ordem.
    transmitirSorteio(data);
    $('resultSection').style.display = 'block';
  } catch (e) {
    alert('Erro ao sortear a loteria.');
  } finally {
    if (btn) {
      btn.disabled = false;
      btn.innerHTML = '<i class="bi bi-arrow-repeat"></i> Sortear de novo';
    }
  }
}

const LOGO_FALLBACK = '/img/default-team.png';
let photoById = {};
function logo(url, cls){
  const src = url || LOGO_FALLBACK;
  return `<img class="${cls}" src="${esc(src)}" alt="" loading="lazy" onerror="this.src='${LOGO_FALLBACK}'">`;
}

/* ─── ORDEM DA CAMPANHA, EDITÁVEL NO QUADRO ───────────────────────────────
   Os grupos de bolinhas saem de quem terminou atrás de quem. Quando essa
   lista chega errada do registro da temporada, o time aparece no grupo
   errado — e antes disso só dava pra corrigir voltando ao card Pontuação,
   longe da tela onde o erro é visto.

   Cada movimento vai ao servidor como ordem PROVISÓRIA: ele devolve os
   grupos e as chances recalculados, sem gravar nada. Quem grava é o botão
   Salvar. Enquanto houver mudança pendente o sorteio fica bloqueado, porque
   ele sortearia pela ordem gravada, não pela que está na tela. */
const PODE_EDITAR_ORDEM = <?= $podeConduzirEstaLiga ? 'true' : 'false' ?>;
const LIGA_ATUAL = <?= json_encode($ligaAtual) ?>;
let ordemLoteria = [];    // origin_team_id na ordem do quadro (pior primeiro)
let ordemSalvaRef = [];   // como estava na última vez que gravou
/* A cauda de playoff também se edita, por um motivo diferente: quem foi
   eliminado na mesma fase empata em playoff_results, e esse empate é
   exatamente a diferença entre a pick 31 e a 32. */
let ordemPlayoff = [];
let ordemPlayoffSalvaRef = [];
let ordemPendente = false;

/* GRUPO DECLARADO. Os rótulos ficam aqui e as bolinhas vêm do servidor em
   group_meta, pra tela não ter a própria cópia dos pesos. */
let GRUPOS_OPCOES = [];
let gruposEditados = {};   // {team_id: 1..4}, ou 0 pra voltar ao automático

function mudarGrupo(teamId, valor){
  gruposEditados[teamId] = parseInt(valor, 10) || 0;
  ordemPendente = true;
  carregarPrevia(ordemLoteria, ordemPlayoff, gruposEditados);
}

function atualizarBarraOrdem(){
  const bar = $('ordemBar');
  if (!bar) return;
  bar.style.display = ordemPendente ? '' : 'none';
  const txt = $('ordemBarTexto');
  if (txt) txt.innerHTML = '<i class="bi bi-exclamation-triangle-fill"></i> '
      + '<b>Alterações não salvas.</b> As chances abaixo já refletem a mudança, mas ela ainda não foi gravada — '
      + 'sair da página agora perde a edição.';
  // Refazer o sorteio com edição pendente sortearia pela ordem GRAVADA, não
  // pela que está na tela.
  const btnRefazer = $('btnRedo');
  if (btnRefazer) {
    btnRefazer.disabled = ordemPendente;
    btnRefazer.title = ordemPendente ? 'Salve a ordem antes de sortear de novo' : '';
  }
}

function moverOrdem(bloco, i, dir){
  const lista = bloco === 'playoff' ? ordemPlayoff : ordemLoteria;
  const j = i + dir;
  if (i < 0 || j < 0 || j >= lista.length) return;
  const nova = lista.slice();
  [nova[i], nova[j]] = [nova[j], nova[i]];
  ordemPendente = true;
  // O outro bloco vai junto: sem ele, o servidor releria do banco e desfaria
  // uma edição anterior que ainda não foi salva.
  carregarPrevia(
    bloco === 'playoff' ? ordemLoteria : nova,
    bloco === 'playoff' ? nova : ordemPlayoff,
    gruposEditados
  );
}

function desfazerOrdem(){
  ordemPendente = false;
  carregarPrevia();   // sem ordem provisória: volta ao que está gravado
}

async function salvarOrdem(){
  if (!result || !result.standings_season_id) return;
  const btn = $('btnOrdemSalvar');
  const rotulo = btn.innerHTML;
  btn.disabled = true;
  btn.innerHTML = '<i class="bi bi-hourglass-split"></i> Salvando...';
  try {
    const res = await fetch('/api/draft.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        action: 'save_lottery_order',
        season_id: result.standings_season_id,
        ordem: ordemLoteria,
        ordem_playoff: ordemPlayoff,
        // Vai completo, com 0 pra quem voltou ao automático: uma lista só dos
        // marcados não teria como dizer "este aqui eu desmarquei".
        grupos: Object.fromEntries(ordemLoteria.map(t => [t, gruposEditados[t] || 0]))
      })
    });
    const data = await res.json();
    if (!data.success) { alert(data.error || 'Não foi possível gravar a ordem.'); return; }
    ordemPendente = false;
    await carregarPrevia();   // relê do banco: o que a tela mostra é o que está gravado
  } catch (e) {
    alert('Não foi possível gravar a ordem.');
  } finally {
    btn.disabled = false;
    btn.innerHTML = rotulo;
  }
}

/* AS BOLINHAS DESENHADAS.
   O número diz a mesma coisa, mas é vendo três bolinhas contra uma que se
   entende o modelo sem ler a regra — e a loteria existe pra ser entendida
   por quem está nela, não só conferida. */
function bolinhasDe(n, grupo){
  return '<span class="bolinhas">'
    + `<span class="bolinha cor-g${grupo}"></span>`.repeat(Math.max(0, n))
    + '</span>';
}

/**
 * O SWAP RESOLVIDO NA ORDEM.
 *
 * Um swap junta duas vagas: quem tem o SB fica com a MELHOR das duas, quem
 * tem o SW com a pior. Só que o `team_id` de cada vaga é o dono REGISTRADO da
 * pick daquela origem, e isso não sabe nada de qual das duas saiu melhor —
 * então o quadro mostrava os dois lados trocados: o SW na vaga boa e o SB na
 * ruim, exatamente o contrário do que o draft vai gravar.
 *
 * Aqui as duas vagas do par são postas no lugar certo, com a mesma regra que
 * o servidor aplica ao confirmar a ordem (draftSincronizarOrdem): a vaga de
 * número menor fica com o dono da pick SB.
 *
 * Só mexe em quem aparece; nada some e nada é inventado. E é idempotente:
 * rodar de novo na ordem já resolvida não muda nada.
 */
function resolverSwapsNaOrdem(order){
  if (!Array.isArray(order)) return order;
  const porOrigem = {};
  order.forEach(o => { if (o && o.origin_team_id) porOrigem[o.origin_team_id] = o; });

  const feitos = new Set();
  order.forEach(o => {
    const tipo = (o.swap_tipo || '').toUpperCase();
    if (tipo !== 'SB' && tipo !== 'SW') return;
    const par = porOrigem[o.swap_com_id];
    // Meio-swap (um lado sem par, ou o par fora deste draft) não vira troca.
    if (!par || par === o || feitos.has(o) || feitos.has(par)) return;
    feitos.add(o); feitos.add(par);

    const melhor = (o.position <= par.position) ? o : par;
    const pior   = (melhor === o) ? par : o;

    /* O LADO É DA VAGA, não da pick da origem.
       `swap_tipo` diz se a PICK daquela origem é SB ou SW — e depois de
       resolvido isso não é o que a linha mostra. A vaga melhor foi pro SB e a
       pior pro SW, ponto: é esse o selo. */
    melhor.swap_lado = 'SB';
    pior.swap_lado   = 'SW';
    // O dono da pick SB é o mesmo nos dois lados do par (`sb_id`), então a
    // pergunta é só se ele já está na vaga melhor.
    const sbId = o.sb_id || par.sb_id;
    if (sbId && melhor.team_id !== sbId) {
      // Troca só a identidade de quem escolhe. A vaga, a origem e o histórico
      // de cada posição continuam sendo os dela.
      ['team_id', 'team_name', 'photo_url'].forEach(c => {
        const t = melhor[c]; melhor[c] = pior[c]; pior[c] = t;
      });
    }

    /* Com quem é o swap: o time do OUTRO lado, já resolvido. É o que a linha
       precisa dizer — "SWAP SB · Buffalo Blues" responde as duas perguntas de
       quem olha, e sem a aula sobre a regra por cima dos cards vizinhos. */
    melhor.swap_par_nome = pior.team_name;
    pior.swap_par_nome   = melhor.team_name;
  });
  return order;
}

function setupBoardAndOdds(data){
  if (data && data.order) data.order = resolverSwapsNaOrdem(data.order);
  revealed = new Set();
  busy = false;
  photoById = {};
  // Vale pra tabela de chances e pro quadro, e a tabela vem primeiro.
  const editandoOrdem = !!data.preview && PODE_EDITAR_ORDEM;
  if (data.group_meta) {
    GRUPOS_OPCOES = Object.entries(data.group_meta)
      .map(([g, m]) => [parseInt(g, 10), m.label, m.balls + (m.balls === 1 ? ' bolinha' : ' bolinhas')]);
  }
  // O que o servidor devolve é a verdade: os marcados são os que vieram
  // marcados de lá, não o que a tela lembra de ter clicado.
  if (data.preview && !ordemPendente) {
    gruposEditados = {};
    data.balls.forEach(b => { if (b.group_declarado) gruposEditados[b.team_id] = b.group; });
  }
  /* Sorteou de verdade: o aviso de prévia sai. O refazer aparece junto, e não
     só no fim da revelação — quem sorteou a sessão errada precisa de saída no
     ato, sem esperar as dezesseis bolinhas. */
  const avisoPrevia = $('previaAviso');
  if (avisoPrevia) avisoPrevia.style.display = data.preview ? '' : 'none';
  data.order.forEach(o => { photoById[o.team_id] = o.photo_url; });

  /* Chances. O grupo vira um seletor enquanto a loteria é prévia: quem caiu
     no play-in e quem perdeu o 7x8 é resultado de jogo, e nenhuma ordenação
     da tabela revela isso — antes o sistema deduzia pela posição e acabava
     pendurando "derrotado no 7x8" em times que nem jogaram o play-in.

     Trocar uma tag muda o tamanho do grupo, o total de bolinhas e portanto a
     chance de todo mundo, então quem recalcula é o servidor. */
  const totalBolas = data.total_balls || 0;
  $('ballsBody').innerHTML = data.balls.map(b => `
    <tr>
      <td><span style="display:inline-flex;align-items:center;gap:8px">${logo(b.photo_url,'board-logo')}${esc(b.team_name)}${b.conference ? `<span class="conf-chip">${esc(b.conference)}</span>` : ''}</span></td>
      <td>${editandoOrdem
        ? `<select class="grupo-sel cor-g${b.group}${b.group_declarado ? ' marcado' : ''}" title="${b.balls} bolinha(s)" onchange="mudarGrupo(${b.team_id}, this.value)">
             <option value="0"${b.group_declarado ? '' : ' selected'}>Automático — ${esc(b.group_label || '')}</option>
             ${GRUPOS_OPCOES.map(([g, rotulo, bolas]) =>
               `<option value="${g}"${b.group_declarado && b.group === g ? ' selected' : ''}>${esc(rotulo)} (${bolas})</option>`).join('')}
           </select>`
        : `<span class="conf-chip cor-g${b.group}" title="${b.balls} bolinha(s)">${esc(b.group_label || '')}</span>`}</td>
      <td>${bolinhasDe(b.balls, b.group)} <span style="color:var(--text-3);font-size:10px">${b.balls}</span></td>
      <td class="num">${b.position_anterior}º</td>
      <td class="num">${b.top1_pct}%</td>
      <td class="num">${b.top3_pct}%</td>
      <td class="num">${b.top5_pct}%</td>
    </tr>
  `).join('');
  const rodape = $('ballsRodape');
  if (rodape) rodape.innerHTML = totalBolas
    ? `<b>${totalBolas} bolinhas</b> na urna. A coluna <b>Nº 1</b> é a única que soma 100% entre os times — `
      + `Top 3 soma 300% e Top 5 soma 500%, porque são três e cinco escolhas sendo distribuídas.`
    : '';

  // Ajustes anti-tanking
  const adjSection = $('adjustmentsSection');
  if (data.adjustments && data.adjustments.length) {
    adjSection.style.display = 'block';
    $('adjustmentsList').innerHTML = data.adjustments.map(a => `
      <div class="adjustment-item"><i class="bi bi-exclamation-triangle-fill"></i> ${esc(a)}</div>
    `).join('');
  } else {
    adjSection.style.display = 'none';
  }

  /* A URNA E O PALCO SÓ EXISTEM PRA QUEM CONDUZ.
     Quem não administra recebe a página sem esses elementos, e o resto
     desta função continua valendo pra ele — as chances e o quadro. Sem esta guarda, o primeiro innerHTML num elemento que não
     existe interrompia a montagem no meio e o quadro ficava vazio. */
  const temPalco = !!$('revealStage');

  // Urna: times de loteria ainda concorrendo (esvazia a cada revelação)
  const lotteryTeams = data.balls.slice(); // já vem do pior pro "menos pior"
  if (temPalco) {
  /* O NOME É DE QUEM VAI ESCOLHER, e não de quem fez a campanha.
     A bolinha nasce da campanha, mas a pick pode ter sido trocada — e quem
     abre a urna quer saber quem leva a escolha. O time da campanha vira o
     "(via ...)" logo abaixo, que é como a troca aparece no resto do site. */
  $('bowl').innerHTML = lotteryTeams.map(b => {
    /* SWAP NÃO TEM DONO ATÉ AS DUAS SAÍREM.
       O lado SB fica com a melhor das duas vagas e o SW com a pior — e isso só
       se sabe quando as duas forem reveladas. Mostrar o dono registrado aqui
       seria afirmar um resultado que o sorteio ainda não deu, e é o tipo de
       coisa que a liga cobra depois. Então o card mostra a bolinha pelo dono da
       CAMPANHA, com o selo do swap e o par ao lado. */
    const ehSwap = b.swap_tipo === 'SB' || b.swap_tipo === 'SW';
    /* No swap, quem aparece é o lado SB: é ele que fica com a MELHOR das duas
       vagas, então é o nome que faz sentido ver numa bolinha que ainda pode
       sair no topo. O SW só se resolve no fim, com a vaga que sobrar. */
    const nome  = ehSwap ? (b.sb_nome || b.team_name) : (b.escolhe_nome || b.team_name);
    const foto  = ehSwap ? (b.sb_photo || b.photo_url) : (b.escolhe_photo || b.photo_url);

    /* O SELO É O LADO DO TIME DO CARD, NÃO O DA VAGA.
       `swap_tipo` diz se a pick daquela ORIGEM é SB ou SW. O card, porém,
       mostra o nome do dono do SB — então a bolinha da vaga que saiu do
       Toronto aparecia com "Toronto" e "SWAP SW" juntos, afirmando que o
       Toronto é o lado pior justamente quando ele é o melhor. O Toronto tem
       as duas: a própria foi pro Austin (SW) e a do Austin veio pra ele (SB).
       Quem olha lê o selo como característica do time, não da vaga.

       Agora o selo acompanha o nome: card do dono do SB, selo SB. De qual
       vaga é aquela bolinha continua sendo dito — no tooltip, que é onde
       cabe (o card é estreito e o nome do par sairia cortado). */
    const ladoDoCard = ehSwap ? (b.sb_nome ? 'SB' : (b.swap_tipo || '')) : '';
    const dicaSwap = ehSwap
      ? `SWAP ${ladoDoCard}${b.swap_com ? ' · com ' + esc(b.swap_com) : ''}`
        + `${b.sb_nome && b.origin_name && b.sb_nome !== b.origin_name
             ? ' · esta bolinha é a vaga do ' + esc(b.origin_name) : ''}`
      : '';
    const rodape = ehSwap
      ? `<div class="bowl-swap" title="${dicaSwap}">
           🔁 SWAP ${esc(ladoDoCard)}
         </div>`
      : (b.via_nome ? `<div class="bowl-via" title="A campanha é do ${esc(b.via_nome)}">via ${esc(b.via_nome)}</div>` : '');
    return `
    <div class="bowl-tile" id="bowl-${b.team_id}">
      ${logo(foto,'bowl-logo')}
      <div class="bowl-name">${esc(nome)}</div>
      ${rodape}
      <div class="bowl-odds" title="Chance de Top 5: ${b.top5_pct}%">${b.top3_pct}% <span style="font-size:9px;color:var(--text-3);font-weight:600">Top 3</span></div>
      <div title="${b.balls} bolinha(s) na urna" style="margin-top:3px">${bolinhasDe(b.balls, b.group)}</div>
      <div class="bowl-pos">${b.position_anterior}º ${esc(b.conference || '')}</div>
    </div>
  `;
  }).join('');
  updateBowlCount(lotteryTeams.length);
  }

  /* QUADRO. Antes do sorteio ele mostra a ordem da CAMPANHA e deixa o admin
     corrigi-la, porque é dela que saem os grupos de bolinhas: um time no
     lugar errado aqui recebe a chance errada lá em cima. Depois do sorteio a
     ordem é resultado, e volta a ser o quadro de sempre — loteria oculta até
     a revelação, playoff travado embaixo. */
  if (data.preview) {
    ordemLoteria = data.order.filter(o => o.source !== 'playoff').map(o => o.origin_team_id);
    ordemPlayoff = data.order.filter(o => o.source === 'playoff').map(o => o.origin_team_id);
    if (!ordemPendente) {
      ordemSalvaRef = ordemLoteria.slice();
      ordemPlayoffSalvaRef = ordemPlayoff.slice();
    }
  } else {
    // Sorteado: a ordem virou resultado e não se edita mais.
    ordemPendente = false;
  }
  atualizarBarraOrdem();

  $('board').innerHTML = data.order.map(o => {
    const isPlayoff = o.source === 'playoff';
    const top4 = o.position <= 4 ? ' top4' : '';
    /* Os dois blocos se reordenam por dentro, nunca entre si: um time do
       playoff não vira time de loteria por causa de uma seta. */
    if (editandoOrdem) {
      const lista = isPlayoff ? ordemPlayoff : ordemLoteria;
      const ref   = isPlayoff ? ordemPlayoffSalvaRef : ordemSalvaRef;
      const bloco = isPlayoff ? 'playoff' : 'loteria';
      const i = lista.indexOf(o.origin_team_id);
      const mudou = ref[i] !== undefined && ref[i] !== o.origin_team_id;
      const titulos = isPlayoff
        ? ['Subir (escolhe antes)', 'Descer (escolhe depois)']
        : ['Subir (campanha pior)', 'Descer (campanha melhor)'];
      return `<div class="board-slot editavel${top4}${mudou ? ' movido' : ''}" id="board-slot-${o.position}">
        <span class="board-pos">${o.position}</span>
        ${logo(o.photo_url,'board-logo')}
        <span class="board-team">${esc(o.team_name)}${o.is_swap ? ' ' + viaTag(o) : ''}</span>
        ${isPlayoff ? '<span class="board-tag playoff"><i class="bi bi-lock-fill"></i> Playoff</span>' : ''}
        <span class="board-move">
          <button type="button" title="${titulos[0]}" onclick="moverOrdem('${bloco}',${i},-1)"${i === 0 ? ' disabled' : ''}><i class="bi bi-caret-up-fill"></i></button>
          <button type="button" title="${titulos[1]}" onclick="moverOrdem('${bloco}',${i},1)"${i === lista.length - 1 ? ' disabled' : ''}><i class="bi bi-caret-down-fill"></i></button>
        </span>
      </div>`;
    }
    if (isPlayoff) {
      return `<div class="board-slot locked${top4}" id="board-slot-${o.position}">
        <span class="board-pos">${o.position}</span>
        ${logo(o.photo_url,'board-logo')}
        <span class="board-team">${esc(o.team_name)}${o.is_swap ? ' ' + viaTag(o) : ''}</span>
        <span class="board-tag playoff"><i class="bi bi-lock-fill"></i> Playoff</span>
      </div>`;
    }
    return `<div class="board-slot pending${top4}" id="board-slot-${o.position}">
      <span class="board-pos">${o.position}</span>
      <img class="board-logo" id="board-logo-${o.position}" src="${LOGO_FALLBACK}" alt="" style="visibility:hidden" onerror="this.src='${LOGO_FALLBACK}'">
      <span class="board-team q" id="board-team-${o.position}">Aguardando...</span>
      <span class="board-tag lottery" style="visibility:hidden" id="board-tag-${o.position}">Loteria</span>
    </div>`;
  }).join('');

  // Fila de revelação: só picks de loteria, da última (maior posição) até a #1
  revealQueue = data.order
    .filter(o => o.source !== 'playoff')
    .sort((a, b) => b.position - a.position)
    .map(o => o.position);

  // Estado do palco
  if (!temPalco) return;
  /* O painel do refazer aparece assim que existe sorteio (some na prévia, que
     não tem o que refazer) — e não existe pra quem só assiste. */
  if ($('confirmPanel')) $('confirmPanel').style.display = data.preview ? 'none' : 'block';
  $('revealStage').classList.remove('armed');
  $('ballMachine')?.classList.remove('on');
  $('revealLogo').style.display = '';
  $('revealLogo').style.visibility = 'hidden';
  $('revealLogo').className = 'reveal-logo';
  $('revealNumber').className = 'reveal-number';
  $('revealNumber').textContent = '#?';
  $('revealTeam').className = 'reveal-team q';
  $('revealTeam').textContent = '—';
  $('revealConf').textContent = '';
  $('revealMove').className = 'reveal-move';
  $('revealMove').textContent = '';
  $('revealPassed').className = 'reveal-passed';
  $('revealPassed').innerHTML = '';
  $('revealVia').innerHTML = '';
  $('podium').innerHTML = '';
  $('podiumTitle').style.display = 'none';
  updateRevealButton();
}

function updateBowlCount(n){
  $('bowlCount').textContent = n > 0 ? `${n} ${n === 1 ? 'time concorrendo' : 'times concorrendo'}` : 'urna vazia';
}

let jaAplicouAoDraft = false;

function updateRevealButton(){
  // Quem assiste tem o palco, mas não o botão: aqui ele pode não existir.
  const btn = $('btnReveal');
  if (!revealQueue.length) {
    if (btn) btn.style.display = 'none';
    $('revealPickLabel').textContent = 'Sorteio completo';
    $('revealHint').textContent = PODE_EDITAR_ORDEM
      ? 'Todas as picks reveladas. A ordem já foi para o draft.'
      : 'Todas as picks reveladas.';
    if ($('confirmPanel')) $('confirmPanel').style.display = 'block';
    $('revealStage').classList.remove('armed');
    document.body.classList.add('bc-complete'); // esconde revelação/urna na transmissão
    renderPodium();                             // mostra o pódio do top-3

    /* A ÚLTIMA PICK SAIU: a ordem do draft é esta, e agora ela vai inteira —
       inclusive as vagas de playoff, que a revelação não cobre. Enquanto a
       cerimônia rolava, cada bolinha já tinha gravado a sua (ver revealNext);
       aqui o resto entra e a ordem fica fechada. */
    if (PODE_EDITAR_ORDEM && !jaAplicouAoDraft && result && result.preview === false) {
      jaAplicouAoDraft = true;
      aplicarAoDraft(false);
    }
    return;
  }
  // Sorteou de novo: há o que aplicar outra vez, e o painel volta ao começo.
  if (jaAplicouAoDraft) restaurarConfirmPanel();
  jaAplicouAoDraft = false;
  document.body.classList.remove('bc-complete');
  const nextPos = revealQueue[0];
  if (btn) {
    btn.style.display = 'inline-flex';
    btn.disabled = false;
    btn.innerHTML = `<i class="bi bi-caret-right-fill"></i> Revelar pick #${nextPos}`;
  }
  $('revealPickLabel').textContent = revealQueue.length === 1 ? 'A escolha nº 1 — grande final' : `Faltam ${revealQueue.length} escolhas`;
}

const REDUCED_MOTION = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

/**
 * Cerimônia da bolinha: joga no globo uma bolinha por time ainda na urna,
 * gira todas, desacelera e "puxa" a do time sorteado. O resultado já veio
 * pronto do servidor — isto é só a encenação. Chama onDone() no fim.
 */
const GIRO_MS   = 1400;   // rodando solto
const FREIO_MS  = 800;    // a velocidade cai até zero, continuamente
const VIAGEM_MS = 650;    // a sorteada caminha da órbita até o centro

/**
 * AS BOLINHAS GIRANDO.
 *
 * O ângulo de cada bolinha é integrado quadro a quadro (ang += vel*k*dt), e o
 * freio é um fator `k` que vai de 1 a 0. Por construção não existe salto: a
 * posição do quadro seguinte é sempre vizinha da do anterior. A sorteada
 * parte de onde ela está de verdade e caminha até o centro.
 *
 * @see .lottery-ball no CSS, que por isso não tem animation nenhuma
 */
function spinBalls(pool, entry, onDone){
  const machine = $('ballMachine'), globe = $('ballGlobe');
  if (!machine || !globe || REDUCED_MOTION) { onDone(); return; }

  machine.classList.add('on');   // precisa estar visível antes de medir o raio
  globe.innerHTML = pool.map(o =>
    `<div class="lottery-ball" id="lb-${o.team_id}">
      <img src="${esc(o.photo_url || LOGO_FALLBACK)}" alt="" onerror="this.src='${LOGO_FALLBACK}'">
    </div>`).join('');

  const raio = Math.max(Math.min(machine.clientWidth, machine.clientHeight) / 2 - 26, 20);
  const bolas = pool.map(o => ({
    el: document.getElementById('lb-' + o.team_id),
    sorteada: o.team_id === entry.team_id,
    r: 10 + Math.random() * raio,
    ang: Math.random() * Math.PI * 2,
    // rad/s, para os dois lados: órbitas e sentidos diferentes dão movimento
    // de urna, não de carrossel.
    vel: (1.6 + Math.random() * 1.8) * (Math.random() < .5 ? 1 : -1),
    // um sobe-e-desce no raio, pra bolinha não parecer presa num trilho
    bobA: 3 + Math.random() * 5, bobV: 1.2 + Math.random() * 1.6, bobF: Math.random() * 6.28,
    x: 0, y: 0, escala: 1
  })).filter(b => b.el);

  const t0 = performance.now();
  let anterior = t0, saida = null;

  function frame(agora){
    // Aba em segundo plano devolve dt enorme; limitar evita o pulo na volta.
    const dt = Math.min((agora - anterior) / 1000, .05);
    anterior = agora;
    const t = agora - t0;

    let k = 1;
    if (t > GIRO_MS) k = Math.max(0, 1 - (t - GIRO_MS) / FREIO_MS);
    k = k * k * (3 - 2 * k);              // suaviza a entrada e a saída do freio

    for (const b of bolas) {
      b.ang += b.vel * k * dt;
      const r = b.r + Math.sin(agora / 1000 * b.bobV + b.bobF) * b.bobA * k;
      b.x = Math.cos(b.ang) * r;
      b.y = Math.sin(b.ang) * r;
    }

    const tv = t - (GIRO_MS + FREIO_MS);
    if (tv >= 0 && !saida) {
      saida = bolas.filter(b => b.sorteada).map(b => ({ b, x0: b.x, y0: b.y }));
      saida.forEach(s => s.b.el.classList.add('drawn'));
    }
    let p = 0;
    if (saida) {
      p = Math.min(1, tv / VIAGEM_MS);
      const e = 1 - Math.pow(1 - p, 3);                      // desacelera chegando
      const respiro = 1 + Math.sin(p * Math.PI) * .12;
      saida.forEach(s => {
        s.b.x = s.x0 * (1 - e);
        s.b.y = s.y0 * (1 - e);
        s.b.escala = (1 + .9 * e) * respiro;
      });
    }

    for (const b of bolas) {
      b.el.style.transform = `translate(${b.x.toFixed(2)}px, ${b.y.toFixed(2)}px) scale(${b.escala.toFixed(3)})`;
      if (!b.sorteada && t > GIRO_MS) {
        b.el.style.opacity = String(Math.max(.18, 1 - (t - GIRO_MS) / (FREIO_MS + 200) * .82));
      }
    }

    if (saida && p >= 1) { machine.classList.remove('on'); onDone(); return; }
    requestAnimationFrame(frame);
  }
  requestAnimationFrame(frame);
}

/* ─── A CERIMÔNIA AO VIVO ──────────────────────────────────────────────
   O sorteio vivia no navegador de quem apertou o botão: quem conduzia via
   as picks saírem e a liga inteira olhava uma tela parada. Agora quem
   conduz publica a ordem ao sortear e avisa a cada revelação; quem assiste
   pergunta de poucos em poucos segundos e vê a mesma bolinha girar.

   Nada disso aplica a ordem ao draft — quem faz isso é o Confirmar. */
const SESSAO_ID = () => parseInt(($('sessionSelect') || {}).value || 0, 10);

/* O ANÚNCIO NO GRUPO DEPENDE DE A CERIMÔNIA ESTAR NO AR.
   Transmitir e revelar eram "dispara e esquece": quando o servidor recusava,
   a escolha saía só na tela de quem conduzia, e o Gameplay nunca sabia — foi
   o que aconteceu com a loteria da RISE em 11/09. Agora a resposta é lida:
   falhou, a tela diz; revelou sem cerimônia no ar, ela é posta no ar de novo
   e a revelação é repetida uma vez. */
let cerimoniaNoAr = false;
let avisouFalhaDoGrupo = false;

async function transmitirSorteio(data){
  if (!PODE_EDITAR_ORDEM || !data || data.preview !== false) return false;
  try {
    const res = await fetch('/api/draft.php', {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        action: 'lottery_transmitir',
        draft_session_id: SESSAO_ID(),
        ordem: data.order,
        ajustes: data.adjustments || [],
      })
    });
    const d = await res.json().catch(() => ({}));
    cerimoniaNoAr = !!d.success;
    if (!cerimoniaNoAr) {
      alert('A loteria foi sorteada, mas não entrou no ar: ' + (d.error || 'erro no servidor') +
            '.\nAs escolhas não vão pro grupo do WhatsApp. Sorteie de novo ou fale com o suporte.');
    }
    return cerimoniaNoAr;
  } catch (e) {
    cerimoniaNoAr = false;
    alert('Sem conexão pra colocar a loteria no ar. As escolhas não vão pro grupo do WhatsApp — confira a internet e sorteie de novo.');
    return false;
  }
}

/* ── UMA DE CADA VEZ, NA ORDEM EM QUE SAIRAM ───────────────────────────
   `revealNext` dispara o aviso SEM esperar, de propósito: a bolinha começa a
   girar na hora, e quem conduz não fica olhando pro botão travado. Só que
   isso deixava duas chamadas correndo juntas quando a anterior demorava — e
   demorava: cada `lottery_revelar` passava ~18s mandando push (corrigido em
   23/11/2026). Quem chegava primeiro no servidor entrava primeiro no
   `reveladas` e primeiro na fila do grupo, e a ordem saía trocada.

   Dá pra ver no banco, sempre em pares vizinhos invertidos:
     ELITE 18/11   16,15,14,13,12,11,[9,10],8,7,6,[4,5],[2,3],1
     NEXT  17/11   14,13,12,[10,11],[8,9],7,6,[4,5],2,1,3
   No grupo isso virou "Escolha #9" antes da "#10".

   Agora cada revelação espera a anterior responder. A TELA não espera nada —
   a animação continua solta, como antes —, mas o servidor recebe na ordem
   certa, e a fila do WhatsApp sai do jeito que a liga viu acontecer. */
let filaDoAviso = Promise.resolve();

function transmitirRevelada(pos){
  if (!PODE_EDITAR_ORDEM) return filaDoAviso;
  // O .catch antes de guardar: uma falha não pode partir a corrente e deixar
  // as escolhas seguintes sem aviso nenhum.
  filaDoAviso = filaDoAviso.then(() => avisarRevelada(pos)).catch(() => {});
  return filaDoAviso;
}

async function avisarRevelada(pos){
  const revelar = async () => {
    const res = await fetch('/api/draft.php', {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ action: 'lottery_revelar', draft_session_id: SESSAO_ID(), position: pos })
    });
    return res.json().catch(() => ({}));
  };
  try {
    let d = await revelar();
    // Sem cerimônia no ar: põe no ar com a ordem da tela e tenta de novo.
    if (!d.success && result && result.preview === false && await transmitirSorteio(result)) {
      d = await revelar();
    }
    if (!d.success && !avisouFalhaDoGrupo) {
      avisouFalhaDoGrupo = true;
      alert(`A escolha #${pos} apareceu aqui, mas não foi registrada nem anunciada no grupo: ` +
            (d.error || 'erro no servidor') + '.');
    }
  } catch (e) {
    if (!avisouFalhaDoGrupo) {
      avisouFalhaDoGrupo = true;
      alert(`Sem conexão: a escolha #${pos} não foi registrada nem anunciada no grupo.`);
    }
  }
}

let acompanhandoEm = null;   // carimbo da última mudança já aplicada

/**
 * Lê o sorteio e põe na tela. UMA VEZ, ao abrir a página.
 *
 * Isto já rodou de três em três segundos, pra todo mundo, e era o que
 * fazia a cerimônia se desfazer na frente da liga. Hoje roda uma vez só:
 * para quem assiste é o retrato do sorteio no instante em que abriu, e
 * para quem conduz é o que devolve a cerimônia depois de um F5 — sem isto
 * o próprio admin recarregava e encontrava uma tela dizendo que nada tinha
 * sido sorteado, com metade da liga vendo as picks saírem.
 *
 * Quem quiser ver o que saiu depois disso recarrega. É o combinado, e é o
 * que garante que duas telas nunca discordem: nenhuma delas tenta adivinhar
 * o que a outra está fazendo.
 */
/**
 * Diz a quem assiste que a tela não se atualiza sozinha.
 *
 * Sem isto, a página parada no meio da cerimônia parece travada — e a
 * pessoa fica olhando uma pick que já saiu faz cinco minutos sem saber
 * que basta recarregar.
 */
function avisarQueEhRetrato(){
  const alvo = $('revealStage');
  if (!alvo || $('avisoRetrato')) return;
  const aviso = document.createElement('div');
  aviso.id = 'avisoRetrato';
  aviso.className = 'reveal-hint';
  aviso.style.cssText = 'margin-top:14px;display:flex;align-items:center;justify-content:center;gap:10px;flex-wrap:wrap';
  aviso.innerHTML = '<span><i class="bi bi-camera-fill"></i> Esta tela mostra o sorteio como ele estava quando você abriu.</span>'
    + '<button type="button" class="btn-ghost2" id="btnAtualizarRetrato">'
    + '<i class="bi bi-arrow-clockwise"></i> Ver as próximas</button>';
  alvo.appendChild(aviso);
  const b = $('btnAtualizarRetrato');
  if (b) b.addEventListener('click', () => location.reload());
}

async function acompanharCerimonia(){
  const sid = SESSAO_ID();
  if (!sid) return;
  try {
    const res = await fetch(`/api/draft.php?action=lottery_transmissao&draft_session_id=${sid}`);
    const d = await res.json();
    if (!d.success || !d.no_ar) return;
    if (d.em === acompanhandoEm) return;      // nada mudou desde a última olhada
    /* Nunca no meio de uma bolinha girando. Redesenhar o quadro agora
       cortaria a revelação em curso pela metade — e a próxima olhada, três
       segundos depois, encontra a mesma novidade esperando. */
    if (busy) return;
    const primeiraVez = acompanhandoEm === null;
    acompanhandoEm = d.em;

    /* RECONSTRUIR O QUADRO É PRA QUANDO A ORDEM MUDA, NÃO A CADA OLHADA.
       `setupBoardAndOdds` zera o `revealed` e redesenha tudo — rodando a cada
       três segundos, o quadro voltava ao "Aguardando" e repopulava na frente
       de quem assistia. Era o "glitch visual, meio que voltando".

       A comparação é VAGA A VAGA, e só onde os DOIS lados já conhecem o dono.
       Para quem assiste, a vaga ainda na urna chega sem `team_id` — comparar a
       ordem inteira acusaria mudança a cada revelação, que é justamente o que
       não se quer. Vaga que ganhou dono é revelação; vaga que TROCOU de dono é
       re-sorteio, e aí sim o quadro tem que ser refeito. */
    const antes = result.order || [];
    const donoAntes = {};
    antes.forEach(o => { if (o.team_id) donoAntes[o.position] = o.team_id; });
    const mudouAOrdem = antes.length !== d.ordem.length
      || d.ordem.some(o => o.team_id && donoAntes[o.position] && donoAntes[o.position] !== o.team_id);

    // A ordem sorteada substitui a prévia: daqui pra frente o quadro é
    // resultado, não retrato da campanha.
    result = Object.assign({}, result, { order: d.ordem, adjustments: d.ajustes, preview: false });

    /* O QUADRO NUNCA VOLTA ATRÁS. `setupBoardAndOdds` zera o `revealed` e
       redesenha tudo como "Aguardando" — depois que a primeira pick saiu,
       isso é o quadro desandando na frente da liga. Daqui pra frente ele só
       é montado enquanto nada foi revelado ainda. */
    if ((primeiraVez || mudouAOrdem) && !revealed.size) {
      setupBoardAndOdds(result);
      revealQueue = d.ordem.filter(o => o.source !== 'playoff')
                           .map(o => o.position).sort((a, b) => b - a);
    }

    /* ── QUEM ASSISTE NÃO ANIMA ───────────────────────────────────────
       A bolinha girando é só de quem conduz. Para todo mundo mais, a
       escolha entra no quadro já preenchida, alguns segundos depois — que
       é o combinado: "deixa somente na que a pessoa tá sorteando, e aí
       demora um pouco pros demais".

       Isso não é só simplificação. A animação de quem assistia começava a
       partir do relógio dele, não do de quem conduz, e duas podiam se
       sobrepor quando chegavam juntas — era mais uma porta pro palco
       mostrar um time embaixo do número de outro. Porta fechada. */
    d.reveladas.forEach(pos => {
      revealQueue = revealQueue.filter(p => p !== pos);
      fixarNoQuadro(pos);
    });

    /* O palco de quem assiste mostra a última que saiu, parada, do mesmo
       jeito que a de quem conduz fica entre um clique e outro. Sem brilho:
       não houve sorteio aqui, houve notícia. */
    if (!busy && d.reveladas.length) {
      const ultima = d.reveladas[d.reveladas.length - 1];
      const entry = (result.order || []).find(o => o.position === ultima);
      if (entry && entry.team_name) {
        pintarNoPalco(entry, false);
        const rot = $('revealPickLabel');
        if (rot) {
          rot.textContent = revealQueue.length
            ? 'Próxima: escolha #' + revealQueue[0] : 'Ordem completa';
        }
      }
    }

    /* A tela sai do estado de prévia: o que está embaixo é resultado.
       Sem isso, quem conduz recarregava a página e encontrava o aviso de
       "nada foi sorteado ainda" por cima da própria cerimônia. */
    const aviso = $('previaAviso');
    if (aviso) aviso.style.display = 'none';
    $('resultSection').style.display = 'block';
    if ($('confirmPanel')) $('confirmPanel').style.display = 'block';
  } catch (e) { /* próxima olhada tenta de novo */ }
}


async function revealNext(){
  if (busy || !revealQueue.length) return;

  /* REVELAR É O ÚNICO BOTÃO. A urna já fechou no salvar da temporada
     regular — a ordem existe desde então e não muda —, então "sortear" não é
     mais um ato que alguém pratica na cerimônia: no primeiro Revelar a tela
     busca a ordem que já está guardada e põe a transmissão no ar, calada.
     Sem isto era preciso apertar um botão de sortear antes, e esse botão era
     justamente o que dava a impressão de que a ordem nascia ali. */
  if (PODE_EDITAR_ORDEM && (!result || result.preview !== false)) {
    busy = true;
    try { await prepare(); } finally { busy = false; }
    if (!result || result.preview !== false) {
      alert('Não deu pra abrir a cerimônia. Confira a internet e tente de novo.');
      return;
    }
  }
  /* CADA BOLINHA JÁ VALE — UMA POR VEZ.
     A revelação grava no draft a vaga que acabou de sair (transmitirRevelada
     → lottery_revelar), e é isso que faz o "já vale". Aqui houve, em
     18/09/2026, uma tentativa de adiantar a ordem INTEIRA no primeiro clique:
     ela gravava também as picks que ainda estavam na urna, e a Trade Machine
     passou a mostrar "Escolha 2" de quem ninguém tinha revelado ainda —
     a loteria vazava pelo picker. O que falta (as vagas de playoff e o
     fechamento) entra quando a última pick sai, logo abaixo. */
  const pos = revealQueue[0];
  // Quem conduz avisa o servidor ANTES da animação: quem assiste tem os
  // mesmos segundos de bolinha girando, não o resultado já pronto.
  transmitirRevelada(pos);
  aplicarRevelacao(pos, true);
}

/**
 * REVELA UMA ESCOLHA — a mesma função pra quem conduz e pra quem assiste.
 *
 * Com encenação, é a bolinha girando. Sem, o quadro simplesmente aparece
 * preenchido: é o caso de quem abre a página no meio da cerimônia, que não
 * ganharia nada assistindo a dezesseis giros seguidos de uma vez.
 */
/**
 * PÕE A ESCOLHA NO QUADRO, SEM ENCENAR NADA.
 *
 * É o caminho de quem chega no meio da cerimônia e de quem recebe uma
 * atualização: o que já saiu precisa estar no quadro, mas não pode sair de
 * novo do globo. Antes isto passava pelo `land()` com `comEncenacao=false`,
 * e esse `false` só pulava as bolinhas girando — o resto do show (flash,
 * partículas, "Subiu 3 posições", o palco inteiro) disparava igual, uma vez
 * por escolha já revelada, em sequência. Era o "sorteou e fica sorteando de
 * novo": a cerimônia inteira reencenada a cada três segundos.
 *
 * Aqui não se toca no palco. Só a urna e o quadro, que é o que o estado
 * precisa dizer.
 */
function fixarNoQuadro(pos){
  if (revealed.has(pos)) return;
  const entry = (result.order || []).find(o => o.position === pos);
  if (!entry) return;
  revealQueue = revealQueue.filter(p => p !== pos);

  const tile = $('bowl-' + (entry.origin_team_id || entry.team_id));
  if (tile) tile.remove();                 // sem a saidinha: ninguém viu entrar
  updateBowlCount(revealQueue.length);

  const d = entry.delta || 0;
  const slot = $('board-slot-' + pos);
  const teamSlot = $('board-team-' + pos);
  const tagSlot = $('board-tag-' + pos);
  const logoSlot = $('board-logo-' + pos);
  if (slot) slot.classList.remove('pending');
  if (logoSlot) { logoSlot.src = entry.photo_url || LOGO_FALLBACK; logoSlot.style.visibility = 'visible'; }
  if (teamSlot) {
    teamSlot.classList.remove('q');
    const badge = d > 0 ? ` <span class="board-move up">▲${d}</span>` : (d < 0 ? ` <span class="board-move down">▼${Math.abs(d)}</span>` : '');
    teamSlot.innerHTML = esc(entry.team_name) + (entry.is_swap ? ' ' + viaTag(entry) : '') + badge;
  }
  if (tagSlot) tagSlot.style.visibility = 'visible';

  revealed.add(pos);
  updateRevealButton();
}

function aplicarRevelacao(pos, comEncenacao){
  if (revealed.has(pos)) return;
  const entry = (result.order || []).find(o => o.position === pos);
  if (!entry) return;
  /* Sem encenação é só estado: não passa pelo palco nem mexe em `busy`. */
  if (!comEncenacao) { fixarNoQuadro(pos); return; }
  busy = true;
  revealQueue = revealQueue.filter(p => p !== pos);
  const btn = $('btnReveal');
  if (btn) btn.disabled = true;
  $('revealStage').classList.add('armed');

  /* O SEGUNDO CINTO. `busy` já impede começar duas revelações, mas se alguma
     escapar, o pouso da antiga não pode pintar por cima da nova: ele confere
     o selo antes de escrever qualquer coisa. */
  const meuSelo = ++seloDaRevelacao;

  // decoys = times de loteria ainda não revelados (as outras bolinhas do globo)
  const decoys = result.order
    .filter(o => o.source !== 'playoff' && !revealed.has(o.position) && o.position !== pos);

  /* ── NADA DO RESULTADO É ESCRITO AQUI, E É O CONSERTO PRINCIPAL ──────
     O número da pick saía neste ponto e o nome só no pouso, três segundos
     depois. Bastava uma segunda revelação começar nesse meio pra tela ficar
     com o número de uma pick e o time de outra — foi o "Kansas 16" da
     loteria de 21/10, com a ordem gravada certa o tempo todo.

     Agora quem fala durante o giro é só o rótulo, que é texto de estado e
     não resultado. Número, escudo e nome nascem juntos no pouso, em
     pintarNoPalco(), ou não nascem. */
  const rotulo = $('revealPickLabel');
  if (rotulo) rotulo.textContent = 'Sorteando a escolha #' + pos;
  /* O card do anterior sai de cena só agora, quando as bolinhas começam a
     girar — e volta preenchido com o novo. No intervalo entre uma pick e
     outra ele fica na tela, parado. */
  mostrarCardDoPalco(false);

  // Todas as bolinhas que ainda estão na urna, com a sorteada entre elas.
  spinBalls([entry].concat(decoys), entry, land);

  function land(){
    /* Pouso de um sorteio que o palco já não mostra: não escreve. */
    if (meuSelo !== seloDaRevelacao) return;
    pintarNoPalco(entry, true);

    // ── Efeitos da revelação ──
    const stage = $('revealStage');
    const isFinale = pos === 1;
    stage.classList.remove('flash','rise','finale');
    void stage.offsetWidth; // reinicia animações
    stage.classList.add(isFinale ? 'finale' : 'flash');
    setTimeout(() => stage.classList.remove('flash','finale'), 1500);
    /* o punch do numero agora sai junto com o resto, em pintarNoPalco */

    const d = entry.delta || 0;

    // Subiu: brilho verde + partículas ▲ (mais intensas quanto maior o salto)
    if (d > 0) {
      stage.classList.add('rise');
      setTimeout(() => stage.classList.remove('rise'), 1200);
      spawnParticles('▲', '#22c55e', Math.min(4 + d, 14));
    }
    // Finale (#1): chuva dourada de estrelas
    if (isFinale) spawnParticles('★', '#f59e0b', 16);

    /* Tira o time da urna (esvazia).
       PELO DONO DA BOLINHA, não por quem escolhe. O card nasce com o id da
       bolinha, e numa pick trocada quem sai na revelação é outro time — aí a
       busca não achava nada e a bolinha sorteada continuava na urna, com a
       lista mostrando mais times do que o contador. */
    const tile = $('bowl-' + (entry.origin_team_id || entry.team_id));
    if (tile) { tile.classList.add('leaving'); setTimeout(() => tile.remove(), 360); }
    updateBowlCount(revealQueue.length); // quantos ainda faltam revelar = ainda na urna

    // preenche o quadro
    const slot = $('board-slot-' + pos);
    const teamSlot = $('board-team-' + pos);
    const tagSlot = $('board-tag-' + pos);
    const logoSlot = $('board-logo-' + pos);
    if (slot) { slot.classList.remove('pending'); slot.classList.add('just'); setTimeout(()=>slot.classList.remove('just'), 700); }
    if (logoSlot) { logoSlot.src = entry.photo_url || LOGO_FALLBACK; logoSlot.style.visibility = 'visible'; }
    if (teamSlot) {
      teamSlot.classList.remove('q');
      const badge = d > 0 ? ` <span class="board-move up">▲${d}</span>` : (d < 0 ? ` <span class="board-move down">▼${Math.abs(d)}</span>` : '');
      teamSlot.innerHTML = esc(entry.team_name) + (entry.is_swap ? ' ' + viaTag(entry) : '') + badge;
    }
    if (tagSlot) tagSlot.style.visibility = 'visible';

    revealed.add(pos);
    busy = false;
    updateRevealButton();

    /* O PALCO AGORA FICA PARADO. Enquanto quem conduz comenta a pick, a
       tela não tem mais nada a fazer: o escudo e o nome ficam onde estão
       até o próximo clique. O rótulo é a única coisa que muda, e só uma
       vez, pra dizer qual é a próxima. */
    if (rotulo) {
      rotulo.textContent = revealQueue.length
        ? 'Próxima: escolha #' + revealQueue[0]
        : 'Ordem completa';
    }
  }
}

/**
 * PINTA O RESULTADO NO PALCO — número, escudo e nome, de uma vez só.
 *
 * É a ÚNICA função que escreve esses três. Enquanto eles eram escritos em
 * momentos diferentes, duas revelações sobrepostas deixavam o número de uma
 * com o time de outra; nascendo juntos, isso deixa de ser possível.
 */
function pintarNoPalco(entry, comBrilho){
  const numEl = $('revealNumber'), teamEl = $('revealTeam'), confEl = $('revealConf'),
        moveEl = $('revealMove'), logoEl = $('revealLogo'), passedEl = $('revealPassed');
  if (!numEl || !teamEl || !logoEl) return;

  /* REPINTAR O QUE JÁ ESTÁ NA TELA É O QUE FAZIA A CERIMÔNIA "SE REFAZER".
     Quem conduz comenta a pick por um minuto, e nesse minuto o poll bate
     vinte vezes. Se cada uma reescrevesse o mesmo escudo, as animações de
     entrada disparariam de novo a cada três segundos. Sem novidade, o palco
     não é tocado. */
  if (palcoMostra === entry.position && !comBrilho) return;
  palcoMostra = entry.position;

  mostrarCardDoPalco(true);
  numEl.className = 'reveal-number on' + (comBrilho ? ' punch' : '');
  numEl.textContent = '#' + entry.position;
  logoEl.src = entry.photo_url || LOGO_FALLBACK;
  logoEl.style.display = '';
  logoEl.style.visibility = 'visible';
  logoEl.className = 'reveal-logo' + (comBrilho ? ' pop' : '');
  teamEl.className = 'reveal-team landed';
  teamEl.textContent = entry.team_name;
  if (confEl) confEl.textContent = entry.conference || '';
  if ($('revealVia')) $('revealVia').innerHTML = viaTag(entry);

  const d = entry.delta || 0;
  if (moveEl) {
    if (d > 0)      { moveEl.className = 'reveal-move up show';   moveEl.innerHTML = `<i class="bi bi-arrow-up-short"></i> Subiu ${d} ${d===1?'posição':'posições'}`; }
    else if (d < 0) { moveEl.className = 'reveal-move down show'; moveEl.innerHTML = `<i class="bi bi-arrow-down-short"></i> Caiu ${Math.abs(d)} ${Math.abs(d)===1?'posição':'posições'}`; }
    else            { moveEl.className = 'reveal-move same show'; moveEl.innerHTML = `<i class="bi bi-dash"></i> Manteve a posição`; }
  }

  const passed = entry.passed_by || [];
  if (passedEl) {
    if (d < 0 && passed.length) {
      passedEl.innerHTML = `<div class="reveal-passed-label"><i class="bi bi-arrow-up"></i> Ultrapassado por</div>
        <div class="reveal-passed-teams">${passed.map(t => `<span class="reveal-passed-team">${logo(t.photo_url,'')}${esc(t.team_name)}</span>`).join('')}</div>`;
      passedEl.className = 'reveal-passed show';
    } else {
      passedEl.className = 'reveal-passed';
      passedEl.innerHTML = '';
    }
  }
}

/** Mostra ou esconde o card inteiro do palco, sem mexer no que ele diz. */
function mostrarCardDoPalco(visivel){
  ['revealLogo','revealNumber','revealTeam','revealConf','revealVia','revealMove','revealPassed']
    .forEach(id => { const el = $(id); if (el) el.style.visibility = visivel ? 'visible' : 'hidden'; });
}

/**
 * GRAVA A ORDEM NO DRAFT.
 *
 * Roda sozinha na primeira revelação: a ordem inteira já saiu no sorteio, e
 * a cerimônia só conta ela devagar. Pedir um clique de "confirmar" no fim era
 * um passo a mais entre a loteria e o draft aberto — e o jeito de a liga
 * ficar com a ordem na tela e nenhuma ordem gravada.
 *
 * A ordem esta travada desde o salvar da temporada regular: nao ha novo
 * sorteio que substitua o que foi gravado.
 */
async function aplicarAoDraft(){
  if (!result || !PODE_EDITAR_ORDEM) return;
  try {
    /* VAI O TIME DE ORIGEM, NÃO QUEM ESCOLHE.
       O slot pertence a quem fez a campanha; quem escolhe pode ser outro,
       se a pick foi trocada. O servidor grava a ordem pelas origens e só
       então resolve dono atual, swap e proteção — mandando o dono já
       resolvido, ele resolvia de novo sobre o resultado, e a pick comprada
       voltava pro time de origem. */
    const teamOrder = result.order.map(o => o.origin_team_id ?? o.team_id);
    const res = await fetch('/api/draft.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ action: 'set_draft_order', draft_session_id: result.draft_session_id, team_order: teamOrder })
    });
    const data = await res.json();
    if (!data.success) { avisarAplicada(false, data.error); return; }
    mostrarEventos(data.eventos || []);
    avisarAplicada(true);
  } catch (e) {
    avisarAplicada(false);
  }
}

/* O aviso fica onde estava o botão de confirmar: é a resposta à pergunta
   "e agora?" que a pessoa faz quando a última pick sai. O conteúdo original
   é guardado antes de ser trocado — sortear de novo devolve o painel ao
   começo, senão a tela continua dizendo "ordem aplicada" sobre a cerimônia
   nova, que ainda não terminou. */
let confirmPanelOriginal = null;
function restaurarConfirmPanel(){
  const painel = $('confirmPanel');
  if (!painel || confirmPanelOriginal === null) return;
  painel.innerHTML = confirmPanelOriginal;
}

function avisarAplicada(ok, erro){
  const painel = $('confirmPanel');
  if (!painel) return;
  if (confirmPanelOriginal === null) confirmPanelOriginal = painel.innerHTML;
  /* Aviso de SUCESSO removido em 04/11/2026, a pedido do Marcos ("tire isso tb"): o painel fica escondido. A FALHA continua aparecendo logo abaixo — ela avisa que a ordem não foi gravada. */
  if (ok) { painel.style.display = 'none'; return; }
  painel.style.display = 'block';
  painel.innerHTML = ok
    ? `<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
         <i class="bi bi-check-circle-fill" style="color:var(--green);font-size:20px"></i>
         <div style="flex:1;min-width:200px">
           <b>Ordem aplicada ao draft.</b>
           <div style="font-size:11px;color:var(--text-3)">Vale para as duas rodadas do draft.</div>
         </div>
         <a class="btn-ghost2" href="/controledrafts.php?league=${encodeURIComponent(LIGA_ATUAL)}"><i class="bi bi-box-arrow-up-right"></i> Ir para o Controle de Drafts</a>
       </div>`
    : `<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
         <i class="bi bi-exclamation-triangle-fill" style="color:var(--amber);font-size:20px"></i>
         <div style="flex:1;min-width:200px">
           <b>A ordem não foi gravada no draft.</b>
           <div style="font-size:11px;color:var(--text-3)">${esc(erro || 'Tente pelo botão abaixo.')}</div>
         </div>
         <button class="btn-red" onclick="aplicarAoDraft(true)"><i class="bi bi-check-lg"></i> Aplicar ao draft</button>
       </div>`;
}

/**
 * O que a loteria decidiu além da ordem.
 *
 * Proteção e swap só se resolvem QUANDO a ordem sai — antes disso são
 * apostas. Se isso não for mostrado agora, ninguém mais vai saber que
 * houve acordo: a ordem final mostra o resultado sem a explicação, e a
 * pergunta "por que o Coyotes escolhe na vaga do Kings?" fica sem resposta.
 *
 * SEM POP-UP. A ordem passou a ir pro draft na primeira revelação, e um
 * "ordem aplicada com sucesso" no meio da cerimônia é um clique a mais entre
 * o sorteio e a bolinha — ainda mais quando ninguém pediu nada. Não havendo
 * acordo pra explicar, o painel simplesmente não aparece; o aviso discreto de
 * que a ordem foi aplicada já está no lugar do antigo botão de confirmar.
 */
function mostrarEventos(eventos) {
  const cx = document.getElementById('painelEventos');
  const corpo = document.getElementById('eventosCorpo');
  if (!eventos.length || !cx || !corpo) return;

  const escE = (s) => String(s ?? '').replace(/[&<>"']/g, (c) =>
    ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

  corpo.innerHTML = eventos.map((e) => `
    <div class="ev ${e.tipo}${e.passou ? '' : ' barrado'}">
      <div class="ev-tag">${e.tipo === 'swap' ? 'SWAP' : (e.passou ? 'PASSOU' : 'PROTEGIDA')}</div>
      <div>
        <div class="ev-txt">${escE(e.texto)}</div>
        ${e.extra ? `<div class="ev-extra">${escE(e.extra)}</div>` : ''}
      </div>
    </div>`).join('');
  cx.style.display = 'block';
  cx.scrollIntoView({ behavior: 'smooth', block: 'center' });
}

// Quem não administra loteria nenhuma não tem esses controles na página
// (só vê a ordem já confirmada), então todos os binds ficam guardados.
if ($('btnReveal')) $('btnReveal').addEventListener('click', revealNext);
/* NÃO EXISTE MAIS "sortear de novo". A ordem está travada desde o salvar da
   temporada regular, então um novo sorteio devolveria exatamente a mesma
   ordem -- e o botão só servia pra sugerir que daria outra. */

/* A PRÉVIA CARREGA SOZINHA.
   Quem abre esta tela quer ver quem entra na loteria, em que grupo e com
   quantas bolinhas — e até agora isso só aparecia depois de apertar o botão,
   que já é o sorteio. Então o quadro vem montado de saída, com a ordem
   natural (pior campanha primeiro) e as chances de cada um.

   É PRÉVIA, não sorteio: pedir o sorteio pra preencher a tela faria sair uma
   ordem nova a cada vez que a página abrisse, e a que vale seria a última —
   o admin veria um resultado que não é o resultado. */
async function carregarPrevia(ordemProvisoria, caudaProvisoria, gruposProvisorios){
  const sel = $('sessionSelect');
  if (!sel || !sel.value) return;
  try {
    const corpo = { action: 'run_lottery', draft_session_id: parseInt(sel.value, 10), preview: true };
    // No ensaio até a prévia vai marcada: é o que permite a página funcionar
    // pra quem chegou pelo link sem ter conta.
        // Ordem ainda não gravada: o servidor recalcula os grupos com ela e
    // devolve as chances de verdade, em vez de a tela adivinhar a regra.
    if (Array.isArray(ordemProvisoria)) corpo.ordem = ordemProvisoria;
    if (Array.isArray(caudaProvisoria)) corpo.ordem_playoff = caudaProvisoria;
    if (gruposProvisorios) corpo.grupos = gruposProvisorios;
    const res = await fetch('/api/draft.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(corpo)
    });
    const data = await res.json();
    if (!data.success) {
      /* A pessoa escolheu a liga clicando numa aba e merece saber por que
         não veio nada — calar aqui deixa a tela em branco sem explicação. */
      const box = $('semLoteria'), txt = $('semLoteriaTexto');
      if (box && txt) {
        txt.textContent = data.error || 'Esta liga não tem uma loteria pra mostrar agora.';
        box.style.display = '';
      }
      $('resultSection').style.display = 'none';
      return;
    }
    if ($('semLoteria')) $('semLoteria').style.display = 'none';
    result = data;
    setupBoardAndOdds(data);
    $('resultSection').style.display = 'block';
    const aviso = $('previaAviso');
    if (aviso) aviso.style.display = '';
  } catch (e) { /* o sorteio automático do boot tenta de novo */ }
}
// Trocar de sessão zera a edição pendente: a ordem é de outra temporada.
if ($('sessionSelect')) $('sessionSelect').addEventListener('change', () => { ordemPendente = false; carregarPrevia(); });
$('btnOrdemSalvar')?.addEventListener('click', salvarOrdem);
$('btnOrdemDesfazer')?.addEventListener('click', desfazerOrdem);
/* Última barreira antes de perder o trabalho. A barra já avisa na tela, mas
   quem trocou uma tag e foi conferir outra coisa sai sem olhar pra cima. */
window.addEventListener('beforeunload', (e) => {
  if (!ordemPendente) return;   // no ensaio não há nada a perder
  e.preventDefault();
  e.returnValue = '';
});
<?php if ($ensaio): ?>
/* ── O ENSAIO, DO LADO DO NAVEGADOR ──────────────────────────────────
   As funções que falam com o servidor são trocadas por função vazia ANTES
   de qualquer uma delas poder rodar. Daqui pra frente o botão Revelar
   chama exatamente o mesmo código de sempre — aplicarRevelacao, spinBalls,
   pintarNoPalco —, só que nada sai do navegador. */
const ENSAIO_ORDEM = <?= json_encode($ensaioOrdem, JSON_UNESCAPED_UNICODE) ?>;
transmitirSorteio    = async () => true;
transmitirRevelada   = async () => true;
acompanharCerimonia  = async () => {};
prepare              = async () => {};

(function ensaiar(){
  result = { order: ENSAIO_ORDEM, adjustments: [], preview: false };
  try { setupBoardAndOdds(result); } catch (e) { console.warn('[ensaio] quadro:', e); }
  /* A fila é só de quem foi sorteado: as vagas de playoff não passam pela
     urna. Da última pick até a #1, como na cerimônia. */
  revealQueue = ENSAIO_ORDEM.filter(o => o.source !== 'playoff')
                            .map(o => o.position).sort((a, b) => b - a);
  revealed = new Set();
  palcoMostra = null;
  const sec = document.getElementById('resultSection');
  if (sec) sec.style.display = 'block';
  const aviso = document.getElementById('previaAviso');
  if (aviso) aviso.style.display = 'none';
  /* O Confirmar não tem o que fazer num ensaio. */
  const conf = document.getElementById('confirmPanel');
  if (conf) conf.style.display = 'none';
  if (typeof updateRevealButton === 'function') updateRevealButton();
})();
<?php else: ?>
carregarPrevia().then(async () => {
  /* ── A TELA LÊ O SORTEIO UMA VEZ, AO ABRIR. E SÓ. ───────────────────
     Havia aqui um `setInterval(acompanharCerimonia, 3000)`: toda página
     aberta relia o sorteio de três em três segundos e redesenhava a
     cerimônia em cima do que já estava na tela. Era de onde vinham os
     defeitos que a liga viu em 21/10 — o quadro voltando pra "Aguardando",
     a revelação reencenando sozinha, e o palco mostrando o número de uma
     pick com o time de outra, porque uma atualização chegava no meio de
     uma bolinha girando.

     A troca é deliberada e foi decidida assim: "se outro usuário estiver
     com a tela aberta, ele não tenta sincronizar nada, porque isso que dá
     o bug; só atualiza na tela da pessoa se ela der F5". Quem assiste vê
     um retrato do sorteio no instante em que abriu, e atualiza quando
     quiser — o aviso logo abaixo diz isso com todas as letras.

     Quem conduz continua sendo a única fonte: cada revelação dele é
     gravada no servidor na hora (@see transmitirRevelada), e é esse
     registro que o F5 de todo mundo lê. Nada do que a liga vê depende de
     uma tela adivinhar o que a outra está fazendo. */
  await acompanharCerimonia();
  if (!PODE_EDITAR_ORDEM) avisarQueEhRetrato();

  /* ABRIU, SORTEOU.
     O botão "Sortear a loteria" saiu do topo: quem entra aqui veio conduzir
     a cerimônia, e o clique só adiava o que ele já tinha decidido fazer.

     Mas só sorteia quando não há NADA no ar: recarregar a página no meio da
     revelação não pode embaralhar a ordem que a liga está vendo sair — nesse
     caso acompanharCerimonia() acabou de retomar a cerimônia em curso, e o
     que a tela mostra é ela. Também não sorteia com edição de ordem pendente
     (sortearia pela ordem gravada, não pela da tela) nem pra quem só assiste.
     Refazer de propósito é o "Sortear de novo", que pergunta antes. */
  const cerimoniaEmCurso = result && result.preview === false;
  if (PODE_EDITAR_ORDEM && !ordemPendente && !cerimoniaEmCurso && SESSAO_ID()) {
    prepare();
  }
});
<?php endif; ?>
</script>
</body>
</html>
