<?php
/**
 * RESUMO DA LIGA — página paralela (pedido do Marcos, 08/12/2026).
 *
 * "A ROOKIE terminou: quem está na ROOKIE vê um resumo da liga, tudo o que
 * aconteceu." Esta é a TELA DE MOSTRUÁRIO desse sistema — uma página solta,
 * fora do fluxo normal, pra ele ver como ficaria antes de decidir ligar.
 *
 * O QUE ELA MOSTRA: o sprint mais recente da liga inteiro — classificação de
 * pontos com pódio, campeão temporada a temporada, quadro de títulos, os
 * prêmios acumulados (MVP, DPOY, ROY, 6º homem, MIP), recordes e as trocas.
 * Tudo lido das tabelas que o registro de temporada já preenche
 * (team_season_points, season_history, player_season_stats, trades) — a
 * página não grava nada.
 *
 * ADMIN NÃO FICA PRESO AQUI (cuidado que o Marcos pediu): isto é só uma
 * página — ela não intercepta o dashboard nem nada. No dia em que virar a
 * tela de chegada de uma liga encerrada, a regra é: o REDIRECIONAMENTO pula
 * quem tem hasAdminAccess(), porque admin de outra liga precisa do painel
 * normal pra seguir comandando as ligas vivas. Aqui, admins ganham as abas
 * de liga (veem o resumo de qualquer uma); GM comum vê só a da sua.
 *
 * URL: /resumo-liga.php — admins podem passar ?league=ELITE|NEXT|RISE|ROOKIE.
 */
require_once __DIR__ . '/backend/auth.php';
require_once __DIR__ . '/backend/db.php';
require_once __DIR__ . '/backend/helpers.php';
requireAuth();
$user = getUserSession();
$pdo  = db();
$uid  = (int)($user['id'] ?? 0);

$LIGAS = ['ELITE', 'NEXT', 'RISE', 'ROOKIE'];

// Time do usuário (sidebar + liga padrão)
$team = null;
try {
    $st = $pdo->prepare('SELECT * FROM teams WHERE user_id = ? LIMIT 1');
    $st->execute([$uid]);
    $team = $st->fetch(PDO::FETCH_ASSOC) ?: null;
} catch (Throwable) {}
$minhaLiga = strtoupper((string)($team['league'] ?? $user['league'] ?? 'ROOKIE'));
if (!in_array($minhaLiga, $LIGAS, true)) $minhaLiga = 'ROOKIE';

$ehAdmin = hasAdminAccess($pdo, $uid);

// GM comum só vê a própria liga; admin escolhe pela aba (?league=).
$liga = $minhaLiga;
if ($ehAdmin) {
    $pedida = strtoupper(trim((string)($_GET['league'] ?? '')));
    if (in_array($pedida, $LIGAS, true)) $liga = $pedida;
}

/* ── Dados — tudo do sprint mais recente da liga ─────────────────────── */

$q = function (string $sql, array $p = []) use ($pdo): array {
    try { $st = $pdo->prepare($sql); $st->execute($p); return $st->fetchAll(PDO::FETCH_ASSOC); }
    catch (Throwable $e) { error_log('[resumo-liga] ' . $e->getMessage()); return []; }
};

$sprint = $q("SELECT * FROM sprints WHERE league = ? ORDER BY sprint_number DESC LIMIT 1", [$liga])[0] ?? null;
$sprintId  = (int)($sprint['id'] ?? 0);
$sprintNum = (int)($sprint['sprint_number'] ?? 0);

// Classificação do sprint: soma de pontos por time, nome e GM de agora.
$ranking = $q("
    SELECT t.id, TRIM(CONCAT(t.city, ' ', t.name)) AS nome, u.name AS gm,
           COALESCE(SUM(tsp.points), 0) AS pontos, COUNT(tsp.id) AS temporadas
      FROM team_season_points tsp
      JOIN seasons s ON s.id = tsp.season_id
      JOIN teams t   ON t.id = tsp.team_id
 LEFT JOIN users u   ON u.id = t.user_id
     WHERE s.sprint_id = ?
  GROUP BY t.id
  ORDER BY pontos DESC, nome", [$sprintId]);

// Posição compartilhada no empate, como numa classificação de verdade.
$pos = 0; $vistos = 0; $ant = null;
foreach ($ranking as &$r) {
    $vistos++;
    if ((int)$r['pontos'] !== $ant) { $pos = $vistos; $ant = (int)$r['pontos']; }
    $r['pos'] = $pos;
}
unset($r);

// Temporada a temporada: campeão, vice e MVP (season_history já guarda tudo).
$historia = $q("
    SELECT sh.season_number,
           TRIM(CONCAT(tc.city,' ',tc.name)) AS campeao, sh.champion_team_id,
           TRIM(CONCAT(tv.city,' ',tv.name)) AS vice,
           sh.mvp_player
      FROM season_history sh
 LEFT JOIN teams tc ON tc.id = sh.champion_team_id
 LEFT JOIN teams tv ON tv.id = sh.runner_up_team_id
     WHERE sh.league = ? AND sh.sprint_number = ?
  ORDER BY sh.season_number", [$liga, $sprintNum]);

// Quadro de títulos e contagens de prêmios, dos mesmos registros.
$titulos = []; $vices = []; $premios = [
    'mvp_player' => [], 'dpoy_player' => [], 'roy_player' => [],
    'sixth_man_player' => [], 'mip_player' => [],
];
$historiaBruta = $q("SELECT * FROM season_history WHERE league = ? AND sprint_number = ?", [$liga, $sprintNum]);
foreach ($historiaBruta as $h) {
    if (!empty($h['champion_team_id']))  $titulos[(int)$h['champion_team_id']]  = ($titulos[(int)$h['champion_team_id']] ?? 0) + 1;
    if (!empty($h['runner_up_team_id'])) $vices[(int)$h['runner_up_team_id']] = ($vices[(int)$h['runner_up_team_id']] ?? 0) + 1;
    foreach ($premios as $campo => $_) {
        $nome = trim((string)($h[$campo] ?? ''));
        if ($nome !== '') $premios[$campo][$nome] = ($premios[$campo][$nome] ?? 0) + 1;
    }
}
foreach ($premios as &$pLista) arsort($pLista);
unset($pLista);

$nomesTimes = [];
foreach ($ranking as $r) $nomesTimes[(int)$r['id']] = $r['nome'];
$nomeTime = fn(int $id) => $nomesTimes[$id] ?? ('Time #' . $id);

$quadro = [];
foreach ($titulos as $tid => $n) $quadro[$tid] = ['titulos' => $n, 'vices' => $vices[$tid] ?? 0];
foreach ($vices as $tid => $n) if (!isset($quadro[$tid])) $quadro[$tid] = ['titulos' => 0, 'vices' => $n];
uasort($quadro, fn($a, $b) => ($b['titulos'] <=> $a['titulos']) ?: ($b['vices'] <=> $a['vices']));

// Recordes: melhores campanhas (pontos numa temporada) e melhores médias.
$campanhas = $q("
    SELECT tsp.team_name, tsp.points, s.season_number
      FROM team_season_points tsp JOIN seasons s ON s.id = tsp.season_id
     WHERE s.sprint_id = ? ORDER BY tsp.points DESC LIMIT 3", [$sprintId]);
$cestinhas = $q("
    SELECT COALESCE(p.name, '—') AS jogador, pss.pts_pg, pss.season_number,
           TRIM(CONCAT(t.city,' ',t.name)) AS time
      FROM player_season_stats pss
      JOIN seasons s ON s.id = pss.season_id
 LEFT JOIN players p ON p.id = pss.player_id
 LEFT JOIN teams t ON t.id = pss.team_id
     WHERE s.sprint_id = ? AND pss.games > 0
  ORDER BY pss.pts_pg DESC LIMIT 3", [$sprintId]);

// Trocas do período do sprint (aceitas). O recorte por data existe porque a
// tabela de trades não conhece sprint — e sem ele a ELITE somaria a vida toda.
$desde = (string)($sprint['start_date'] ?? '') ?: '2000-01-01';
$trocas = $q("SELECT COUNT(*) AS n FROM trades
               WHERE league = ? AND status = 'accepted'
                 AND COALESCE(resolved_at, created_at) >= ?", [$liga, $desde]);
$totalTrocas = (int)($trocas[0]['n'] ?? 0);
$maisTrocas = $q("
    SELECT tid, COUNT(*) AS n FROM (
        SELECT from_team_id AS tid FROM trades
         WHERE league = ? AND status = 'accepted' AND COALESCE(resolved_at, created_at) >= ?
        UNION ALL
        SELECT to_team_id FROM trades
         WHERE league = ? AND status = 'accepted' AND COALESCE(resolved_at, created_at) >= ?
    ) x GROUP BY tid ORDER BY n DESC LIMIT 3", [$liga, $desde, $liga, $desde]);

$periodo = '';
if (!empty($sprint['start_date'])) {
    $periodo = date('d/m/Y', strtotime($sprint['start_date']))
             . (!empty($sprint['end_date']) ? ' a ' . date('d/m/Y', strtotime($sprint['end_date'])) : '');
}
$encerrado = ($sprint['status'] ?? '') === 'completed';

$CORES = ['ELITE' => '#fbbf24', 'NEXT' => '#818cf8', 'RISE' => '#4ade80', 'ROOKIE' => '#c084fc'];
$cor = $CORES[$liga];
$esc = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$ROTULO_PREMIO = ['mvp_player' => 'MVP', 'dpoy_player' => 'Defensor do Ano',
                  'roy_player' => 'Calouro do Ano', 'sixth_man_player' => '6º Homem', 'mip_player' => 'Evolução (MIP)'];
$ICONE_PREMIO = ['mvp_player' => 'bi-trophy-fill', 'dpoy_player' => 'bi-shield-fill',
                 'roy_player' => 'bi-stars', 'sixth_man_player' => 'bi-person-plus-fill', 'mip_player' => 'bi-graph-up-arrow'];
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<script>document.documentElement.dataset.theme = localStorage.getItem('fba-theme') || 'dark';</script>
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Resumo da <?= $esc($liga) ?> · FBA</title>
<link rel="icon" type="image/png" href="/games/fbagames.png">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
<link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@300;400;500;600;700;800;900&family=Inter:wght@400;500;600;700&family=Oswald:wght@400;600;700&display=swap" rel="stylesheet">
<style>
:root{--red:#fc0025;--red-soft:color-mix(in srgb, var(--red) 10%, transparent);--border-red:color-mix(in srgb, var(--red) 25%, transparent);--bg:#07070a;--panel:#101013;--panel-2:#16161a;--border:rgba(255,255,255,.07);--border-md:rgba(255,255,255,.12);--text:#f0f0f3;--text-2:#868690;--text-3:#7d7d85;--amber:#f59e0b;--green:#22c55e;--purple:#a855f7;--blue:#60a5fa;--radius-sm:10px;--font:'Montserrat', sans-serif;--sidebar-w:260px;--t:.2s;--ease:cubic-bezier(.4,0,.2,1);--liga:<?= $cor ?>}
:root[data-theme="light"]{--bg:#f6f7fb;--panel:#ffffff;--panel-2:#f2f4f8;--border:#e3e6ee;--border-md:#d7dbe6;--border-red:color-mix(in srgb, var(--red) 18%, transparent);--text:#111217;--text-2:#5b6270;--text-3:#657080}
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
body{font-family:var(--font);background:var(--bg);color:var(--text);-webkit-font-smoothing:antialiased}
.sidebar{position:fixed;top:0;left:0;width:260px;height:100vh;background:var(--panel);border-right:1px solid var(--border);display:flex;flex-direction:column;z-index:300;transition:transform var(--t) var(--ease);overflow-y:auto;scrollbar-width:none}
.sidebar::-webkit-scrollbar{display:none}
.sb-brand{padding:22px 18px 18px;border-bottom:1px solid var(--border);display:flex;align-items:center;gap:12px;flex-shrink:0}
.sb-logo{width:34px;height:34px;border-radius:9px;background:var(--red);display:flex;align-items:center;justify-content:center;font-weight:800;font-size:13px;color:#fff;flex-shrink:0}
.sb-brand-text{font-weight:700;font-size:15px;line-height:1.1}
.sb-brand-text span{display:block;font-size:11px;font-weight:400;color:var(--text-2)}
.sb-team{margin:14px 14px 0;background:var(--panel-2);border:1px solid var(--border);border-radius:var(--radius-sm);padding:14px;display:flex;align-items:center;gap:10px;flex-shrink:0}
.sb-team img{width:40px;height:40px;border-radius:9px;object-fit:cover;border:1px solid var(--border-md);flex-shrink:0}
.sb-team-name{font-size:13px;font-weight:600;color:var(--text);line-height:1.2}
.sb-team-league{font-size:11px;color:var(--red);font-weight:600}
.sb-nav{flex:1;padding:12px 10px 8px}
.sb-section{font-size:10px;font-weight:600;letter-spacing:1.2px;text-transform:uppercase;color:var(--text-3);padding:12px 10px 5px}
.sb-nav a{font-family:'Inter',sans-serif;display:flex;align-items:center;gap:10px;padding:10px 10px;border-radius:var(--radius-sm);color:var(--text-2);font-size:13px;font-weight:500;text-decoration:none;margin-bottom:2px;transition:all var(--t) var(--ease)}
.sb-nav a i{font-size:15px;width:18px;text-align:center;flex-shrink:0}
.sb-nav a:hover{background:var(--panel-2);color:var(--text)}
.sb-nav a.active{background:var(--red-soft);color:var(--red);font-weight:600}
.sb-nav a.active i{color:var(--red)}
.sb-theme-toggle{margin:0 14px 12px;padding:8px 10px;border-radius:10px;border:1px solid var(--border);background:var(--panel-2);color:var(--text);display:flex;align-items:center;justify-content:center;gap:8px;font-size:12px;font-weight:600;cursor:pointer;transition:all var(--t) var(--ease)}
.sb-theme-toggle:hover{border-color:var(--border-red);color:var(--red)}
.sb-footer{padding:12px 14px;border-top:1px solid var(--border);display:flex;align-items:center;gap:10px;flex-shrink:0}
.sb-avatar{width:30px;height:30px;border-radius:50%;object-fit:cover;border:1px solid var(--border-md);flex-shrink:0}
.sb-username{font-size:12px;font-weight:500;color:var(--text);flex:1;min-width:0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.sb-logout{width:26px;height:26px;border-radius:7px;background:transparent;border:1px solid var(--border);color:var(--text-2);display:flex;align-items:center;justify-content:center;font-size:12px;cursor:pointer;transition:all var(--t) var(--ease);text-decoration:none;flex-shrink:0}
.sb-logout:hover{background:var(--red-soft);border-color:var(--red);color:var(--red)}
.topbar{display:none;position:fixed;top:0;left:0;right:0;height:54px;background:var(--panel);border-bottom:1px solid var(--border);align-items:center;padding:0 16px;gap:12px;z-index:240}
.topbar-title{font-weight:700;font-size:15px;flex:1}
.topbar-title em{color:var(--red);font-style:normal}
.menu-btn{width:34px;height:34px;border-radius:9px;background:var(--panel-2);border:1px solid var(--border);color:var(--text);display:flex;align-items:center;justify-content:center;cursor:pointer;font-size:17px}
.sb-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.65);backdrop-filter:blur(4px);z-index:250}
.sb-overlay.show{display:block}
.main{margin-left:var(--sidebar-w);min-height:100vh;width:calc(100% - var(--sidebar-w))}
.main-inner{max-width:1100px;margin:0 auto;padding:28px 24px 80px}
@media(max-width:992px){
  :root{--sidebar-w:0px}
  .sidebar{transform:translateX(-260px)}
  .sidebar.open{transform:translateX(0)}
  .main{margin-left:0;width:100%;padding-top:54px}
  .topbar{display:flex}
}

/* ── O resumo em si ── */
.rl-hero{position:relative;overflow:hidden;border-radius:16px;border:1px solid color-mix(in srgb, var(--liga) 35%, transparent);background:
  radial-gradient(900px 300px at 15% -40%, color-mix(in srgb, var(--liga) 22%, transparent), transparent 60%),
  var(--panel);padding:30px 26px 24px;margin-bottom:18px}
.rl-hero-tag{display:inline-flex;align-items:center;gap:7px;font-family:'Oswald',sans-serif;font-size:12px;font-weight:700;letter-spacing:1px;color:var(--liga);border:1px solid color-mix(in srgb, var(--liga) 40%, transparent);background:color-mix(in srgb, var(--liga) 10%, transparent);border-radius:999px;padding:4px 14px;margin-bottom:12px}
.rl-hero h1{font-family:'Oswald',sans-serif;font-size:30px;font-weight:700;line-height:1.15;margin-bottom:6px}
.rl-hero h1 em{color:var(--liga);font-style:normal}
.rl-hero-sub{font-size:13px;color:var(--text-2);margin-bottom:18px}
.rl-chips{display:flex;flex-wrap:wrap;gap:10px}
.rl-chip{background:var(--panel-2);border:1px solid var(--border);border-radius:12px;padding:10px 16px;min-width:110px}
.rl-chip b{display:block;font-family:'Oswald',sans-serif;font-size:21px;font-weight:700;color:var(--text)}
.rl-chip span{font-size:10px;font-weight:700;letter-spacing:.6px;text-transform:uppercase;color:var(--text-3)}
.rl-chip.ouro b{color:var(--liga)}

.rl-admin{display:flex;align-items:center;gap:10px;flex-wrap:wrap;background:color-mix(in srgb, var(--blue) 8%, transparent);border:1px solid color-mix(in srgb, var(--blue) 25%, transparent);border-radius:12px;padding:10px 14px;margin-bottom:18px;font-size:12px;color:var(--text-2)}
.rl-admin i{color:var(--blue)}
.rl-admin .abas{display:flex;gap:6px;margin-left:auto;flex-wrap:wrap}
.rl-admin .abas a{font-family:'Oswald',sans-serif;font-size:11px;font-weight:700;letter-spacing:.5px;padding:5px 13px;border-radius:999px;border:1px solid var(--border-md);background:var(--panel-2);color:var(--text-2);text-decoration:none}
.rl-admin .abas a.on{background:var(--liga);border-color:var(--liga);color:#0b0b10}

.rl-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px;align-items:start}
.rl-cheia{grid-column:1/-1}
@media(max-width:860px){.rl-grid{grid-template-columns:minmax(0,1fr);gap:14px}}

.rl-card{background:var(--panel);border:1px solid var(--border);border-radius:14px;overflow:hidden}
.rl-card-h{display:flex;align-items:center;gap:9px;padding:13px 16px;border-bottom:1px solid var(--border)}
.rl-card-h i{width:30px;height:30px;border-radius:9px;background:color-mix(in srgb, var(--liga) 12%, transparent);color:var(--liga);display:flex;align-items:center;justify-content:center;font-size:14px;flex-shrink:0}
.rl-card-h h2{font-family:'Oswald',sans-serif;font-size:15px;font-weight:700}
.rl-card-h small{margin-left:auto;font-size:10.5px;color:var(--text-3)}

.rl-podio{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;padding:16px}
@media(max-width:620px){.rl-podio{grid-template-columns:minmax(0,1fr)}}
.rl-podio-t{border:1px solid var(--border);border-radius:12px;padding:16px 14px;text-align:center;background:var(--panel-2)}
.rl-podio-t.p1{border-color:color-mix(in srgb, var(--liga) 45%, transparent);background:color-mix(in srgb, var(--liga) 8%, var(--panel-2))}
.rl-podio-pos{font-family:'Oswald',sans-serif;font-size:13px;font-weight:700;color:var(--text-3);margin-bottom:6px}
.rl-podio-t.p1 .rl-podio-pos{color:var(--liga)}
.rl-podio-nome{font-size:14px;font-weight:700;line-height:1.25}
.rl-podio-gm{font-size:11px;color:var(--text-2);margin-top:3px}
.rl-podio-pts{font-family:'Oswald',sans-serif;font-size:22px;font-weight:700;margin-top:8px}
.rl-podio-t.p1 .rl-podio-pts{color:var(--liga)}
.rl-podio-pts small{font-size:10px;font-weight:600;color:var(--text-3);letter-spacing:.5px}

table.rl-tab{width:100%;border-collapse:collapse;font-size:12px}
.rl-tab th{font-size:9.5px;font-weight:700;text-transform:uppercase;letter-spacing:.6px;color:var(--text-3);text-align:left;padding:8px 14px;border-bottom:1px solid var(--border)}
.rl-tab td{padding:8px 14px;border-bottom:1px solid var(--border);color:var(--text-2)}
.rl-tab tr:last-child td{border-bottom:none}
.rl-tab td.n{font-family:'Oswald',sans-serif;font-weight:700;color:var(--text-3);width:34px}
.rl-tab tr.top3 td.n{color:var(--liga)}
.rl-tab td.time{color:var(--text);font-weight:600}
.rl-tab td.num{font-family:'Oswald',sans-serif;font-weight:700;color:var(--text);text-align:right}
.rl-tab tr.meu td{background:color-mix(in srgb, var(--liga) 7%, transparent)}
.rl-tab .gm{font-weight:400;color:var(--text-3);font-size:11px}
.rl-taco{display:inline-flex;align-items:center;gap:3px;font-size:10.5px;color:var(--amber);font-weight:700}

.rl-linha{display:flex;align-items:center;gap:10px;padding:8px 16px;border-bottom:1px solid var(--border);font-size:12px}
.rl-linha:last-child{border-bottom:none}
.rl-linha .t{font-family:'Oswald',sans-serif;font-size:11px;font-weight:700;color:var(--text-3);width:30px;flex-shrink:0}
.rl-linha .campeao{font-weight:700;color:var(--text);min-width:0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.rl-linha .resto{margin-left:auto;text-align:right;font-size:11px;color:var(--text-3);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.rl-linha i{color:var(--amber);font-size:11px;flex-shrink:0}

.rl-premios{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:0;padding:4px 0}
.rl-premio{padding:12px 16px;border-right:1px solid var(--border)}
.rl-premio:last-child{border-right:none}
@media(max-width:620px){.rl-premio{border-right:none;border-bottom:1px solid var(--border)}.rl-premio:last-child{border-bottom:none}}
.rl-premio-h{display:flex;align-items:center;gap:6px;font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:var(--text-3);margin-bottom:8px}
.rl-premio-h i{color:var(--liga)}
.rl-premio-l{display:flex;justify-content:space-between;gap:8px;font-size:11.5px;padding:2px 0;color:var(--text-2)}
.rl-premio-l:first-of-type{color:var(--text);font-weight:600}
.rl-premio-l b{font-family:'Oswald',sans-serif;color:var(--liga)}

.rl-vazio{padding:26px 16px;text-align:center;color:var(--text-3);font-size:12px}
.rl-vazio i{display:block;font-size:22px;margin-bottom:6px;opacity:.5}
</style>
<?php include __DIR__ . '/includes/accent-color.php'; ?>
</head>
<body>

<?php include __DIR__ . '/includes/sidebar.php'; ?>
<div class="sb-overlay" id="sbOverlay"></div>

<header class="topbar">
  <button class="menu-btn" id="menuBtn"><i class="bi bi-list"></i></button>
  <div class="topbar-title">Resumo da <em><?= $esc($liga) ?></em></div>
</header>

<div class="main">
<div class="main-inner">

<?php if ($ehAdmin): ?>
<div class="rl-admin">
    <i class="bi bi-shield-check"></i>
    <span><b>Modo admin:</b> você vê o resumo de qualquer liga, e o painel segue aberto pra comandar as outras — esta tela nunca prende o admin.</span>
    <span class="abas">
        <?php foreach ($LIGAS as $lg): ?>
        <a href="?league=<?= $lg ?>" class="<?= $lg === $liga ? 'on' : '' ?>"><?= $lg ?></a>
        <?php endforeach; ?>
    </span>
</div>
<?php endif; ?>

<?php if (!$sprint || !$ranking): ?>
<div class="rl-card"><div class="rl-vazio"><i class="bi bi-hourglass-split"></i>
    A <?= $esc($liga) ?> ainda não tem sprint com temporadas registradas — o resumo nasce com elas.
</div></div>
<?php else: ?>

<div class="rl-hero">
    <span class="rl-hero-tag"><i class="bi bi-flag-fill"></i> SPRINT <?= $sprintNum ?><?= $encerrado ? ' · ENCERRADO' : '' ?></span>
    <h1><?= $encerrado ? 'A <em>' . $esc($liga) . '</em> chegou ao fim.' : 'O resumo da <em>' . $esc($liga) . '</em> até aqui.' ?></h1>
    <div class="rl-hero-sub">
        <?= count($historia) ?> temporada<?= count($historia) === 1 ? '' : 's' ?> registrada<?= count($historia) === 1 ? '' : 's' ?>
        · <?= count($ranking) ?> times<?= $periodo ? ' · ' . $esc($periodo) : '' ?> — isto é tudo o que aconteceu por aqui.
    </div>
    <div class="rl-chips">
        <div class="rl-chip ouro"><b><?= $esc($ranking[0]['nome']) ?></b><span>1º no ranking do sprint</span></div>
        <div class="rl-chip"><b><?= (int)$ranking[0]['pontos'] ?></b><span>pontos do líder</span></div>
        <div class="rl-chip"><b><?= $totalTrocas ?></b><span>trocas aceitas</span></div>
        <div class="rl-chip"><b><?= count($historiaBruta) ?></b><span>campeões coroados</span></div>
    </div>
</div>

<div class="rl-grid">

    <div class="rl-card rl-cheia">
        <div class="rl-card-h"><i class="bi bi-award-fill"></i><h2>O pódio do sprint</h2><small>soma de pontos das temporadas</small></div>
        <div class="rl-podio">
            <?php foreach (array_slice($ranking, 0, 3) as $i => $r): ?>
            <div class="rl-podio-t <?= $i === 0 ? 'p1' : '' ?>">
                <div class="rl-podio-pos"><?= (int)$r['pos'] ?>º LUGAR</div>
                <div class="rl-podio-nome"><?= $esc($r['nome']) ?></div>
                <div class="rl-podio-gm"><?= $esc($r['gm'] ?: 'sem GM') ?></div>
                <div class="rl-podio-pts"><?= (int)$r['pontos'] ?> <small>PTS</small></div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="rl-card">
        <div class="rl-card-h"><i class="bi bi-list-ol"></i><h2>Classificação final</h2></div>
        <table class="rl-tab">
            <tr><th></th><th>Time</th><th style="text-align:right">Títulos</th><th style="text-align:right">Pontos</th></tr>
            <?php foreach ($ranking as $r): ?>
            <tr class="<?= (int)$r['pos'] <= 3 ? 'top3' : '' ?><?= $team && (int)$r['id'] === (int)$team['id'] ? ' meu' : '' ?>">
                <td class="n"><?= (int)$r['pos'] ?>º</td>
                <td class="time"><?= $esc($r['nome']) ?> <span class="gm"><?= $esc($r['gm'] ?: '') ?></span></td>
                <td class="num"><?php $nt = $titulos[(int)$r['id']] ?? 0; echo $nt ? '<span class="rl-taco"><i class="bi bi-trophy-fill"></i>' . $nt . '</span>' : '—'; ?></td>
                <td class="num"><?= (int)$r['pontos'] ?></td>
            </tr>
            <?php endforeach; ?>
        </table>
    </div>

    <div class="rl-card">
        <div class="rl-card-h"><i class="bi bi-trophy-fill"></i><h2>Campeão a campeão</h2><small>temporada por temporada</small></div>
        <?php if (!$historia): ?><div class="rl-vazio"><i class="bi bi-trophy"></i>Nenhuma temporada registrada ainda.</div>
        <?php else: foreach ($historia as $h): ?>
        <div class="rl-linha">
            <span class="t">T<?= (int)$h['season_number'] ?></span>
            <i class="bi bi-trophy-fill"></i>
            <span class="campeao"><?= $esc($h['campeao'] ?: '—') ?></span>
            <span class="resto"><?= $h['vice'] ? 'vice ' . $esc($h['vice']) : '' ?><?= $h['mvp_player'] ? ' · MVP ' . $esc($h['mvp_player']) : '' ?></span>
        </div>
        <?php endforeach; endif; ?>
    </div>

    <div class="rl-card rl-cheia">
        <div class="rl-card-h"><i class="bi bi-stars"></i><h2>Os donos dos prêmios</h2><small>quem mais levou cada um</small></div>
        <div class="rl-premios">
            <?php foreach ($premios as $campo => $lista): ?>
            <div class="rl-premio">
                <div class="rl-premio-h"><i class="bi <?= $ICONE_PREMIO[$campo] ?>"></i><?= $ROTULO_PREMIO[$campo] ?></div>
                <?php if (!$lista): ?><div class="rl-premio-l">—</div>
                <?php else: foreach (array_slice($lista, 0, 3, true) as $nome => $n): ?>
                <div class="rl-premio-l"><span><?= $esc($nome) ?></span><b><?= $n ?>×</b></div>
                <?php endforeach; endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="rl-card">
        <div class="rl-card-h"><i class="bi bi-bar-chart-fill"></i><h2>Recordes do sprint</h2></div>
        <table class="rl-tab">
            <tr><th colspan="2">Melhor campanha (pontos numa temporada)</th></tr>
            <?php foreach ($campanhas as $c): ?>
            <tr><td class="time"><?= $esc($c['team_name']) ?> <span class="gm">T<?= (int)$c['season_number'] ?></span></td>
                <td class="num"><?= (int)$c['points'] ?> pts</td></tr>
            <?php endforeach; ?>
            <?php if ($cestinhas): ?>
            <tr><th colspan="2">Maior média de pontos numa temporada</th></tr>
            <?php foreach ($cestinhas as $c): ?>
            <tr><td class="time"><?= $esc($c['jogador']) ?> <span class="gm"><?= $esc($c['time']) ?> · T<?= (int)$c['season_number'] ?></span></td>
                <td class="num"><?= number_format((float)$c['pts_pg'], 1, ',', '') ?> ppg</td></tr>
            <?php endforeach; endif; ?>
        </table>
    </div>

    <div class="rl-card">
        <div class="rl-card-h"><i class="bi bi-arrow-left-right"></i><h2>O mercado</h2><small><?= $totalTrocas ?> trocas aceitas no sprint</small></div>
        <?php if (!$maisTrocas): ?><div class="rl-vazio"><i class="bi bi-arrow-left-right"></i>Nenhuma troca aceita no período.</div>
        <?php else: ?>
        <table class="rl-tab">
            <tr><th>Quem mais se mexeu</th><th style="text-align:right">Trocas</th></tr>
            <?php foreach ($maisTrocas as $m): ?>
            <tr><td class="time"><?= $esc($nomeTime((int)$m['tid'])) ?></td><td class="num"><?= (int)$m['n'] ?></td></tr>
            <?php endforeach; ?>
        </table>
        <?php endif; ?>
    </div>

    <div class="rl-card rl-cheia">
        <div class="rl-card-h"><i class="bi bi-flag-fill"></i><h2>Quadro de títulos</h2><small>títulos e vices no sprint</small></div>
        <?php if (!$quadro): ?><div class="rl-vazio"><i class="bi bi-trophy"></i>Ainda sem campeões registrados.</div>
        <?php else: ?>
        <table class="rl-tab">
            <tr><th>Time</th><th style="text-align:right">Títulos</th><th style="text-align:right">Vices</th></tr>
            <?php foreach ($quadro as $tid => $qd): ?>
            <tr><td class="time"><?= $esc($nomeTime((int)$tid)) ?></td>
                <td class="num"><?= $qd['titulos'] ? '<span class="rl-taco"><i class="bi bi-trophy-fill"></i>' . $qd['titulos'] . '</span>' : '—' ?></td>
                <td class="num"><?= $qd['vices'] ?: '—' ?></td></tr>
            <?php endforeach; ?>
        </table>
        <?php endif; ?>
    </div>

</div>
<?php endif; ?>

</div><!-- .main-inner -->
</div><!-- .main -->

<script>
const themeToggle = document.getElementById('themeToggle');
const themeKey = 'fba-theme';
const applyTheme = (theme) => {
    if (theme === 'light') {
        document.documentElement.setAttribute('data-theme', 'light');
        if (themeToggle) themeToggle.innerHTML = '<i class="bi bi-sun"></i><span>Modo claro</span>';
    } else {
        document.documentElement.removeAttribute('data-theme');
        if (themeToggle) themeToggle.innerHTML = '<i class="bi bi-moon"></i><span>Modo escuro</span>';
    }
};
applyTheme(localStorage.getItem(themeKey) || 'dark');
if (themeToggle) themeToggle.addEventListener('click', () => {
    const next = document.documentElement.getAttribute('data-theme') === 'light' ? 'dark' : 'light';
    localStorage.setItem(themeKey, next);
    applyTheme(next);
});
const sidebar = document.getElementById('sidebar');
const menuBtn = document.getElementById('menuBtn');
const overlay = document.getElementById('sbOverlay');
if (menuBtn) menuBtn.addEventListener('click', () => { sidebar.classList.toggle('open'); overlay.classList.toggle('show'); });
if (overlay) overlay.addEventListener('click', () => { sidebar.classList.remove('open'); overlay.classList.remove('show'); });
</script>
</body>
</html>
