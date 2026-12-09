<?php
/**
 * FIM DE SPRINT — o resumo da liga (pedido do Marcos, 08/12/2026).
 *
 * É O RESUMO DE FINAL DE SPRINT, não de temporada: a tela que o GM vê quando
 * o ciclo da liga dele fecha (a ROOKIE foi a primeira). Tela cheia, SEM menu
 * lateral — a edição acabou, não há mais nada pra operar ali — e com a
 * jornada do PRÓPRIO time em destaque antes do resto da liga.
 *
 * LOGO EM TUDO ("use logos, SEMPRE use LOGOS", 08/12/2026): time que aparece
 * na tela aparece com escudo. A fonte é teams.photo_url — a mesma do resto do
 * app —, com /img/default-team.png quando falta (1 time da NEXT não tem), e
 * onerror no <img> pro caso de arquivo sumido. O mapa de escudos é carregado
 * de uma vez pra TODOS os times, não só os da liga: campeão de edição antiga
 * pode ter mudado de liga, e sem isso ele apareceria sem escudo.
 *
 * CHEGADA AUTOMÁTICA (pedido de 08/12/2026): liga SEM SPRINT ATIVA manda o GM
 * pra cá em vez do painel — ver o desvio no dashboard.php. Não é prisão: o
 * "Dashboard" do topo volta com ?painel=1 e a sessão para de desviar.
 *
 * ADMIN NUNCA FICA PRESO: o desvio do dashboard PULA quem tem hasAdminAccess()
 * — admin cai no painel normal, sempre. Aqui ele ganha três controles
 * discretos no topo direito, e só ele: as pílulas de liga pra espiar o resumo
 * de qualquer uma (?league=), o "Painel admin" (o admin.php, que é o que
 * comanda as outras ligas) e o "The Pathetic" — o jornal é o que se escreve
 * quando um ciclo fecha, e sem menu lateral esta tela seria uma porta sem
 * maçaneta pra ele. GM comum não vê nada disso.
 *
 * Tudo lido do que o registro de temporada já preenche (team_season_points,
 * season_history, player_season_stats, trades). A página não grava nada.
 */
require_once __DIR__ . '/backend/auth.php';
require_once __DIR__ . '/backend/db.php';
require_once __DIR__ . '/backend/helpers.php';
requireAuth();
$user = getUserSession();
$pdo  = db();
$uid  = (int)($user['id'] ?? 0);

$LIGAS = ['ELITE', 'NEXT', 'RISE', 'ROOKIE'];

$team = null;
try {
    $st = $pdo->prepare('SELECT * FROM teams WHERE user_id = ? LIMIT 1');
    $st->execute([$uid]);
    $team = $st->fetch(PDO::FETCH_ASSOC) ?: null;
} catch (Throwable) {}
$minhaLiga = strtoupper((string)($team['league'] ?? $user['league'] ?? 'ROOKIE'));
if (!in_array($minhaLiga, $LIGAS, true)) $minhaLiga = 'ROOKIE';

$ehAdmin = hasAdminAccess($pdo, $uid);

/* O "Dashboard" do topo leva ?painel=1 quando a liga do GM está sem edição
   ativa — é o que destrava o desvio do dashboard.php. Sem isso o clique
   voltaria pra cá na hora, e o botão viraria um laço. */
$semSprintAtiva = sprintAtualDaLiga($pdo, $minhaLiga) === null;
$urlPainel = $semSprintAtiva ? '/dashboard.php?painel=1' : '/dashboard.php';

$liga = $minhaLiga;
if ($ehAdmin) {
    $pedida = strtoupper(trim((string)($_GET['league'] ?? '')));
    if (in_array($pedida, $LIGAS, true)) $liga = $pedida;
}

/* ── Dados da edição mais recente da liga ────────────────────────────── */

$q = function (string $sql, array $p = []) use ($pdo): array {
    try { $st = $pdo->prepare($sql); $st->execute($p); return $st->fetchAll(PDO::FETCH_ASSOC); }
    catch (Throwable $e) { error_log('[resumo-liga] ' . $e->getMessage()); return []; }
};

// O mapa de escudos e nomes, de TODOS os times (ver cabeçalho).
$TIMES = [];
foreach ($q("SELECT id, TRIM(CONCAT(city,' ',name)) AS nome, photo_url, public_primary_color FROM teams") as $t) {
    $TIMES[(int)$t['id']] = [
        'nome' => (string)$t['nome'],
        'logo' => trim((string)$t['photo_url']) !== '' ? (string)$t['photo_url'] : '/img/default-team.png',
        'cor'  => trim((string)$t['public_primary_color']),
    ];
}
$nomeTime = fn(int $id) => $TIMES[$id]['nome'] ?? ('Time #' . $id);
$logoTime = fn(int $id) => $TIMES[$id]['logo'] ?? '/img/default-team.png';

$sprint = $q("SELECT * FROM sprints WHERE league = ? ORDER BY sprint_number DESC LIMIT 1", [$liga])[0] ?? null;
$sprintId  = (int)($sprint['id'] ?? 0);
$sprintNum = (int)($sprint['sprint_number'] ?? 0);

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

$pos = 0; $vistos = 0; $ant = null;
foreach ($ranking as &$r) {
    $vistos++;
    if ((int)$r['pontos'] !== $ant) { $pos = $vistos; $ant = (int)$r['pontos']; }
    $r['pos'] = $pos;
}
unset($r);

$historia = $q("
    SELECT * FROM season_history
     WHERE league = ? AND sprint_number = ?
  ORDER BY season_number", [$liga, $sprintNum]);

$titulos = []; $vices = [];
$PREMIOS_DEF = [
    'mvp'       => ['campo' => 'mvp_player',       'time' => 'mvp_team_id',       'rotulo' => 'MVP',             'icone' => 'bi-trophy-fill'],
    'dpoy'      => ['campo' => 'dpoy_player',      'time' => 'dpoy_team_id',      'rotulo' => 'Defensor do Ano', 'icone' => 'bi-shield-fill'],
    'roy'       => ['campo' => 'roy_player',       'time' => 'roy_team_id',       'rotulo' => 'Calouro do Ano',  'icone' => 'bi-stars'],
    'sixth_man' => ['campo' => 'sixth_man_player', 'time' => 'sixth_man_team_id', 'rotulo' => '6º Homem',        'icone' => 'bi-person-plus-fill'],
    'mip'       => ['campo' => 'mip_player',       'time' => 'mip_team_id',       'rotulo' => 'Evolução (MIP)',  'icone' => 'bi-graph-up-arrow'],
];
// Por prêmio: quantas vezes cada jogador levou e por qual time (o último —
// jogador premiado em times diferentes aparece com o escudo do mais recente).
$premios = array_fill_keys(array_keys($PREMIOS_DEF), []);
foreach ($historia as $h) {
    if (!empty($h['champion_team_id']))  $titulos[(int)$h['champion_team_id']] = ($titulos[(int)$h['champion_team_id']] ?? 0) + 1;
    if (!empty($h['runner_up_team_id'])) $vices[(int)$h['runner_up_team_id']]  = ($vices[(int)$h['runner_up_team_id']] ?? 0) + 1;
    foreach ($PREMIOS_DEF as $k => $def) {
        $nome = trim((string)($h[$def['campo']] ?? ''));
        if ($nome === '') continue;
        if (!isset($premios[$k][$nome])) $premios[$k][$nome] = ['n' => 0, 'time' => 0];
        $premios[$k][$nome]['n']++;
        if (!empty($h[$def['time']])) $premios[$k][$nome]['time'] = (int)$h[$def['time']];
    }
}
foreach ($premios as &$pl) uasort($pl, fn($a, $b) => $b['n'] <=> $a['n']);
unset($pl);

/* AS CARAS DOS PREMIADOS. season_history guarda o NOME do jogador, não o id —
 * então a foto sai de um casamento por nome com players. Duas armadilhas:
 *
 *  1. COLLATE EXPLÍCITO. season_history é utf8mb4_uca1400_ai_ci e players é
 *     utf8mb4_unicode_ci; comparar as duas colunas sem COLLATE derruba a
 *     consulta inteira com "Illegal mix of collations".
 *  2. O NOME VOLTA DO BANCO, não do PHP. O casamento é feito com o próprio
 *     season_history à esquerda, então a chave do mapa é byte a byte a mesma
 *     string que indexa $premios — comparar em PHP erraria no acento.
 *
 * Quem não casa (nome abreviado como "K. Martin", que tanto pode ser Kevin
 * quanto Kenyon) fica sem foto e aparece com as iniciais. Adivinhar o jogador
 * seria estampar a cara errada no prêmio de alguém.
 */
$FOTOS = [];
if ($historia) {
    $un = [];
    foreach ($PREMIOS_DEF as $def) {
        $un[] = "SELECT TRIM({$def['campo']}) AS premiado FROM season_history
                  WHERE league = ? AND sprint_number = ? AND TRIM(COALESCE({$def['campo']},'')) <> ''";
    }
    $par = [];
    foreach ($PREMIOS_DEF as $_) { $par[] = $liga; $par[] = $sprintNum; }
    foreach ($q("SELECT x.premiado,
                        MAX(NULLIF(TRIM(p.foto_adicional), '')) AS foto,
                        MAX(NULLIF(TRIM(p.nba_player_id), '')) AS nba
                   FROM (" . implode(' UNION ', $un) . ") x
              LEFT JOIN players p
                     ON p.name COLLATE utf8mb4_unicode_ci = x.premiado COLLATE utf8mb4_unicode_ci
               GROUP BY x.premiado", $par) as $r) {
        $FOTOS[(string)$r['premiado']] = ['foto' => (string)$r['foto'], 'nba' => (string)$r['nba']];
    }
}

$quadro = [];
foreach ($titulos as $tid => $n) $quadro[$tid] = ['titulos' => $n, 'vices' => $vices[$tid] ?? 0];
foreach ($vices as $tid => $n) if (!isset($quadro[$tid])) $quadro[$tid] = ['titulos' => 0, 'vices' => $n];
uasort($quadro, fn($a, $b) => ($b['titulos'] <=> $a['titulos']) ?: ($b['vices'] <=> $a['vices']));

$campanhas = $q("
    SELECT tsp.team_id, tsp.team_name, tsp.points, s.season_number
      FROM team_season_points tsp JOIN seasons s ON s.id = tsp.season_id
     WHERE s.sprint_id = ? ORDER BY tsp.points DESC LIMIT 3", [$sprintId]);
// Aqui a foto vem pelo id do jogador — sem casar nome, porque
// player_season_stats guarda player_id.
$cestinhas = $q("
    SELECT COALESCE(p.name, '—') AS jogador, pss.pts_pg, pss.season_number, pss.team_id,
           NULLIF(TRIM(p.foto_adicional), '') AS foto, NULLIF(TRIM(p.nba_player_id), '') AS nba
      FROM player_season_stats pss
      JOIN seasons s ON s.id = pss.season_id
 LEFT JOIN players p ON p.id = pss.player_id
     WHERE s.sprint_id = ? AND pss.games > 0
  ORDER BY pss.pts_pg DESC LIMIT 3", [$sprintId]);

// Os cestinhas entram no mesmo mapa de caras — pela porta do id, que é mais
// confiável que o nome. Assim o retrato deles usa o caminho dos premiados.
foreach ($cestinhas as $c) {
    $nm = (string)$c['jogador'];
    if ($nm !== '' && $nm !== '—' && empty($FOTOS[$nm]['foto']) && empty($FOTOS[$nm]['nba'])) {
        $FOTOS[$nm] = ['foto' => (string)$c['foto'], 'nba' => (string)$c['nba']];
    }
}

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

/* ── A jornada do MEU time nesta edição (só se ele é desta liga) ─────── */

$meu = null;
if ($team && strtoupper((string)$team['league']) === $liga) {
    $tid = (int)$team['id'];
    foreach ($ranking as $r) if ((int)$r['id'] === $tid) { $meu = $r; break; }
    if ($meu) {
        $meu['titulos'] = $titulos[$tid] ?? 0;
        $meu['vices']   = $vices[$tid] ?? 0;
        $meu['melhor']  = $q("
            SELECT tsp.points, s.season_number
              FROM team_season_points tsp JOIN seasons s ON s.id = tsp.season_id
             WHERE s.sprint_id = ? AND tsp.team_id = ?
          ORDER BY tsp.points DESC LIMIT 1", [$sprintId, $tid])[0] ?? null;
        $meu['trocas'] = (int)($q("
            SELECT COUNT(*) AS n FROM trades
             WHERE league = ? AND status = 'accepted'
               AND COALESCE(resolved_at, created_at) >= ?
               AND (from_team_id = ? OR to_team_id = ?)", [$liga, $desde, $tid, $tid])[0]['n'] ?? 0);
        $meu['conquistas'] = [];
        foreach ($historia as $h) {
            if ((int)$h['champion_team_id'] === $tid)
                $meu['conquistas'][] = ['t' => (int)$h['season_number'], 'oq' => 'CAMPEÃO', 'quem' => '', 'icone' => 'bi-trophy-fill', 'ouro' => true];
            elseif ((int)$h['runner_up_team_id'] === $tid)
                $meu['conquistas'][] = ['t' => (int)$h['season_number'], 'oq' => 'Vice', 'quem' => '', 'icone' => 'bi-award', 'ouro' => false];
            foreach ($PREMIOS_DEF as $def) {
                if ((int)($h[$def['time']] ?? 0) === $tid && trim((string)$h[$def['campo']]) !== '')
                    $meu['conquistas'][] = ['t' => (int)$h['season_number'], 'oq' => $def['rotulo'],
                                            'quem' => trim((string)$h[$def['campo']]), 'icone' => $def['icone'], 'ouro' => false];
            }
        }
    }
}

$CORES = ['ELITE' => '#fbbf24', 'NEXT' => '#818cf8', 'RISE' => '#4ade80', 'ROOKIE' => '#c084fc'];
$cor = $CORES[$liga];
$esc = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$podio = array_slice($ranking, 0, 3);

/** O escudo de um time, na classe pedida. Sempre com rede de segurança. */
$escudo = function (int $id, string $classe = 'lg') use ($esc, $logoTime, $nomeTime): string {
    return '<img class="' . $classe . '" src="' . $esc($logoTime($id)) . '" alt="'
         . $esc($nomeTime($id)) . '" loading="lazy" onerror="this.src=\'/img/default-team.png\'">';
};

/**
 * A CARA DO PREMIADO, com o escudo do time dele por selo.
 *
 * A ordem da foto é a mesma do resto do app (@see getPlayerPhotoUrl, em
 * players.php): foto que o dono subiu primeiro, headshot oficial da NBA
 * depois. Sem nenhuma das duas vai um círculo com as iniciais — desenhado
 * aqui, e não pedido a um gerador de avatar de fora: é mais rápido e não
 * manda nome nenhum pra serviço de terceiro.
 */
$retrato = function (string $nome, int $timeId, bool $grande = false) use ($esc, $FOTOS, $escudo): string {
    $f = $FOTOS[$nome] ?? null;
    $url = '';
    if ($f) {
        if ($f['foto'] !== '')     $url = $f['foto'];
        elseif ($f['nba'] !== '')  $url = 'https://cdn.nba.com/headshots/nba/latest/260x190/' . rawurlencode($f['nba']) . '.png';
    }

    if ($url !== '') {
        $cara = '<img class="pj-foto" src="' . $esc($url) . '" alt="' . $esc($nome)
              . '" loading="lazy" onerror="this.src=\'/img/default-avatar.png\'">';
    } else {
        $ini = '';
        foreach (array_slice(preg_split('/\s+/', trim($nome)) ?: [], 0, 2) as $parte) {
            $ini .= mb_strtoupper(mb_substr($parte, 0, 1));
        }
        $cara = '<span class="pj-foto pj-ini">' . $esc($ini ?: '?') . '</span>';
    }

    return '<span class="pj' . ($grande ? ' pj-g' : '') . '">' . $cara
         . ($timeId ? $escudo($timeId, 'pj-escudo') : '') . '</span>';
};
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Fim da Edição <?= $sprintNum ?> · <?= $esc($liga) ?> · FBA</title>
<link rel="icon" type="image/png" href="/games/fbagames.png">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
<link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600;700;800&family=Oswald:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
:root{--liga:<?= $cor ?>;--bg:#07070b;--panel:#101016;--panel-2:#17171f;--border:rgba(255,255,255,.08);--border-md:rgba(255,255,255,.14);--text:#f2f2f6;--text-2:#9b9ba6;--text-3:#6f6f7a;--amber:#f5b60b;--font:'Montserrat',sans-serif;--osw:'Oswald',sans-serif}
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
html{scroll-behavior:smooth}
body{font-family:var(--font);background:var(--bg);color:var(--text);-webkit-font-smoothing:antialiased;overflow-x:hidden}
body::before{content:'';position:fixed;inset:0;pointer-events:none;z-index:0;background:
  radial-gradient(1000px 520px at 50% -12%, color-mix(in srgb, var(--liga) 22%, transparent), transparent 62%),
  radial-gradient(700px 420px at 108% 42%, color-mix(in srgb, var(--liga) 8%, transparent), transparent 60%),
  radial-gradient(640px 400px at -8% 78%, color-mix(in srgb, var(--liga) 7%, transparent), transparent 60%)}
.pagina{position:relative;z-index:1;max-width:1060px;margin:0 auto;padding:0 22px 90px}

/* ESCUDOS — a mesma peça em quatro tamanhos */
.lg,.lg-md,.lg-g,.lg-xg{object-fit:cover;background:#0d0d12;border:1px solid var(--border-md);flex-shrink:0;display:block}
.lg{width:24px;height:24px;border-radius:7px}
.lg-md{width:34px;height:34px;border-radius:9px}
.lg-g{width:62px;height:62px;border-radius:16px;border-width:2px}
.lg-xg{width:104px;height:104px;border-radius:26px;border:2px solid color-mix(in srgb, var(--liga) 55%, transparent);
  box-shadow:0 14px 40px -12px color-mix(in srgb, var(--liga) 70%, transparent)}

/* topo mínimo */
.topo{display:flex;align-items:center;gap:10px;padding:18px 0 0}
.topo a,.topo .pill{text-decoration:none}
.volta{display:inline-flex;align-items:center;gap:7px;font-size:12px;font-weight:600;color:var(--text-2);border:1px solid var(--border);background:rgba(255,255,255,.03);border-radius:999px;padding:7px 14px;transition:.2s}
.volta:hover{color:var(--text);border-color:var(--border-md)}
.topo-dir{margin-left:auto;display:flex;align-items:center;gap:6px;flex-wrap:wrap;justify-content:flex-end}
.pill{font-family:var(--osw);font-size:10.5px;font-weight:600;letter-spacing:.8px;color:var(--text-3);border:1px solid var(--border);border-radius:999px;padding:5px 11px;transition:.2s}
.pill:hover{color:var(--text);border-color:var(--border-md)}
.pill.on{color:#0b0b10;background:var(--liga);border-color:var(--liga)}
.pill.adm{color:var(--text-2);display:inline-flex;align-items:center;gap:5px}
.pill.adm:hover{color:var(--text)}

/* HERO */
.hero{text-align:center;padding:48px 0 38px}
.hero-eyebrow{display:inline-flex;align-items:center;gap:10px;font-family:var(--osw);font-size:12px;font-weight:600;letter-spacing:4px;color:var(--text-2);text-transform:uppercase;margin-bottom:18px}
.hero-eyebrow::before,.hero-eyebrow::after{content:'';width:46px;height:1px;background:linear-gradient(90deg,transparent,color-mix(in srgb, var(--liga) 60%, transparent));display:block}
.hero-eyebrow::after{transform:scaleX(-1)}
.hero-liga{font-family:var(--osw);font-weight:700;font-size:clamp(54px,9vw,96px);line-height:.95;letter-spacing:2px;background:linear-gradient(180deg,#fff 20%, var(--liga) 90%);-webkit-background-clip:text;background-clip:text;color:transparent;filter:drop-shadow(0 10px 42px color-mix(in srgb, var(--liga) 36%, transparent))}
.hero-fim{font-family:var(--osw);font-size:clamp(19px,3.2vw,28px);font-weight:500;letter-spacing:9px;color:var(--text);text-transform:uppercase;margin-top:6px}
.hero-fim b{color:var(--liga)}
.hero-sub{font-size:13.5px;color:var(--text-2);margin-top:14px}
.hero-nums{display:flex;justify-content:center;align-items:center;gap:30px;flex-wrap:wrap;margin-top:28px}
.hn{text-align:center}
.hn b{display:block;font-family:var(--osw);font-size:34px;font-weight:700;line-height:1;color:var(--text)}
.hn span{display:block;font-size:9.5px;font-weight:700;letter-spacing:1.6px;text-transform:uppercase;color:var(--text-3);margin-top:6px}
.hn-dono{display:flex;align-items:center;gap:12px;padding:9px 18px 9px 10px;border:1px solid color-mix(in srgb, var(--liga) 36%, transparent);border-radius:999px;background:color-mix(in srgb, var(--liga) 8%, transparent)}
/* O b/span aqui precisam do display:block que só .hn b tinha — sem isso o
   nome do dono da edição e o rótulo saíam colados na mesma linha. */
.hn-dono .txt{text-align:left}
.hn-dono .txt b{display:block;font-family:var(--osw);font-size:19px;font-weight:700;line-height:1.1;color:var(--liga)}
.hn-dono .txt span{display:block;font-size:9.5px;font-weight:700;letter-spacing:1.6px;text-transform:uppercase;color:var(--text-3);margin-top:4px}

/* seções */
.sec{margin-top:46px}
.sec-h{display:flex;align-items:baseline;gap:12px;margin-bottom:18px}
.sec-h h2{font-family:var(--osw);font-size:21px;font-weight:600;letter-spacing:.5px;text-transform:uppercase}
.sec-h h2 i{color:var(--liga);margin-right:8px;font-size:18px}
.sec-h small{font-size:11px;color:var(--text-3)}
.card{background:linear-gradient(180deg, rgba(255,255,255,.025), rgba(255,255,255,0)) , var(--panel);border:1px solid var(--border);border-radius:18px}

/* MEU TIME — o palco */
.meu{position:relative;overflow:hidden;border:1px solid color-mix(in srgb, var(--liga) 36%, transparent);border-radius:22px;background:
  radial-gradient(640px 300px at 12% -30%, color-mix(in srgb, var(--liga) 26%, transparent), transparent 62%),
  linear-gradient(180deg,#14141c,#0e0e14);box-shadow:0 24px 70px -30px color-mix(in srgb, var(--liga) 45%, transparent)}
.meu-corpo{position:relative;display:flex;align-items:center;gap:26px;padding:28px 34px 24px;flex-wrap:wrap}
.meu-pos{text-align:center;flex-shrink:0}
.meu-pos .num{font-family:var(--osw);font-weight:700;font-size:clamp(66px,8vw,98px);line-height:.9;background:linear-gradient(180deg,#fff 18%, var(--liga) 85%);-webkit-background-clip:text;background-clip:text;color:transparent}
.meu-pos .num small{font-size:.38em;vertical-align:super}
.meu-pos .leg{font-size:9.5px;font-weight:700;letter-spacing:2px;color:var(--text-3);text-transform:uppercase;margin-top:2px}
.meu-info{flex:1;min-width:230px}
.meu-info .tag{display:inline-block;font-family:var(--osw);font-size:10.5px;font-weight:600;letter-spacing:2.5px;color:var(--liga);text-transform:uppercase;margin-bottom:7px}
.meu-info h3{font-family:var(--osw);font-size:clamp(26px,4vw,38px);font-weight:700;line-height:1.05}
.meu-info .gm{font-size:12.5px;color:var(--text-2);margin-top:5px}
.meu-nums{display:flex;gap:24px;flex-wrap:wrap;margin-top:16px}
.mn b{display:block;font-family:var(--osw);font-size:24px;font-weight:700;line-height:1}
.mn b i{font-size:17px;color:var(--amber)}
.mn span{display:block;font-size:9px;font-weight:700;letter-spacing:1.4px;text-transform:uppercase;color:var(--text-3);margin-top:5px}
.meu-conq{border-top:1px solid color-mix(in srgb, var(--liga) 18%, transparent);padding:16px 34px 20px;display:flex;gap:9px;flex-wrap:wrap;align-items:center}
.meu-conq .rot{font-size:9.5px;font-weight:700;letter-spacing:1.6px;text-transform:uppercase;color:var(--text-3);margin-right:4px}
.conq{display:inline-flex;align-items:center;gap:7px;font-size:11.5px;font-weight:600;color:var(--text);background:rgba(255,255,255,.04);border:1px solid var(--border);border-radius:999px;padding:6px 13px}
.conq i{color:var(--liga);font-size:11px}
.conq.ouro{border-color:color-mix(in srgb, var(--amber) 55%, transparent);background:color-mix(in srgb, var(--amber) 10%, transparent)}
.conq.ouro i{color:var(--amber)}
.conq small{color:var(--text-3);font-weight:600}
.meu-vazio{font-size:11.5px;color:var(--text-3)}

/* PÓDIO */
.podio{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:16px;align-items:end}
.pod{position:relative;text-align:center;border-radius:18px;padding:24px 16px 22px;background:linear-gradient(180deg, rgba(255,255,255,.03), rgba(255,255,255,0)), var(--panel);border:1px solid var(--border)}
.pod .lg-g,.pod .lg-xg{margin:0 auto 12px}
.pod .medal{font-family:var(--osw);font-size:13px;font-weight:700;letter-spacing:2px;color:var(--text-3)}
.pod .nome{font-family:var(--osw);font-size:19px;font-weight:600;line-height:1.15;margin-top:8px}
.pod .gm{font-size:11px;color:var(--text-2);margin-top:4px}
.pod .pts{font-family:var(--osw);font-size:30px;font-weight:700;margin-top:12px}
.pod .pts small{font-size:10px;color:var(--text-3);letter-spacing:1px}
.pod.p1{order:2;padding:34px 16px 28px;border-color:color-mix(in srgb, var(--liga) 50%, transparent);background:
  radial-gradient(420px 200px at 50% -22%, color-mix(in srgb, var(--liga) 26%, transparent), transparent 64%),
  linear-gradient(180deg,#15151d,#0e0e14);box-shadow:0 26px 60px -28px color-mix(in srgb, var(--liga) 55%, transparent)}
.pod.p1 .coroa{font-size:22px;color:var(--liga);display:block;margin-bottom:10px;filter:drop-shadow(0 4px 14px color-mix(in srgb, var(--liga) 60%, transparent))}
.pod.p1 .medal{color:var(--liga)}
.pod.p1 .nome{font-size:24px}
.pod.p1 .pts{font-size:40px;color:var(--liga)}
.pod.p2{order:1}
.pod.p3{order:3}

/* grid 2 colunas */
.duo{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px;align-items:start}

/* tabela */
table.tb{width:100%;border-collapse:collapse;font-size:12.5px}
/* A CLASSIFICAÇÃO PRECISA DE LARGURA FIXA. Com o escudo, o nome do GM e o
   selo "VOCÊ" na mesma célula, o cálculo automático da tabela usa a largura
   MÍNIMA do conteúdo — e `width:100%` perde pra ela. A tabela passava 33px
   do card e os pontos saíam cortados na borda. Com table-layout:fixed quem
   manda são estas larguras: o resto sobra pro nome, e o `text-overflow` do
   .nm finalmente tem onde cortar (ellipsis só funciona com largura dada). */
.tb-cls{table-layout:fixed}
.tb-cls th:nth-child(1){width:44px}
.tb-cls th:nth-child(3){width:76px}
.tb-cls th:nth-child(4){width:54px}
.tb-cls td.time{overflow:hidden}
/* Na linha do próprio time o selo "VOCÊ" já diz quem é o GM; mantendo o nome
   dele ali, era a única linha da tabela que cortava com reticências. */
.tb-cls tr.meu-tr .gm{display:none}
.tb-cls th,.tb-cls td{padding-left:14px;padding-right:14px}
.tb th{font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:var(--text-3);text-align:left;padding:10px 18px;border-bottom:1px solid var(--border)}
.tb td{padding:8px 18px;border-bottom:1px solid var(--border);color:var(--text-2)}
.tb tr:last-child td{border-bottom:none}
.tb td.n{font-family:var(--osw);font-weight:600;color:var(--text-3);width:40px}
.tb tr.top3 td.n{color:var(--liga)}
.tb td.time{color:var(--text);font-weight:600}
.tb td.time .cel{display:flex;align-items:center;gap:9px;min-width:0}
.tb td.time .cel span.nm{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.tb td.num{font-family:var(--osw);font-weight:600;color:var(--text);text-align:right;white-space:nowrap}
.tb tr.meu-tr td{background:color-mix(in srgb, var(--liga) 9%, transparent)}
.tb tr.meu-tr td.time .cel::after{content:'VOCÊ';font-size:8px;font-weight:800;letter-spacing:1px;color:var(--liga);border:1px solid color-mix(in srgb, var(--liga) 50%, transparent);border-radius:99px;padding:2px 7px;flex-shrink:0}
.tb .gm{font-weight:500;color:var(--text-3);font-size:11px}
.taco{display:inline-flex;align-items:center;gap:4px;color:var(--amber);font-weight:700}
.taco i{font-size:11px}

/* linha do tempo de campeões */
.tl{padding:6px 0}
.tl-i{display:flex;align-items:center;gap:12px;padding:8px 20px;border-bottom:1px solid var(--border)}
.tl-i:last-child{border-bottom:none}
.tl-t{font-family:var(--osw);font-size:12px;font-weight:600;color:var(--liga);width:30px;flex-shrink:0}
.tl-c{min-width:0;flex:1}
.tl-c b{display:flex;align-items:center;gap:6px;font-size:12.5px;font-weight:700;color:var(--text)}
.tl-c b i{color:var(--amber);font-size:11px;flex-shrink:0}
.tl-c b span{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.tl-vice{display:flex;align-items:center;gap:6px;font-size:10.5px;color:var(--text-3);margin-top:4px;min-width:0;flex-wrap:wrap}
.tl-vice .lg{width:15px;height:15px;border-radius:5px}
.tl-vice > span{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.tl-vice .tl-mvp{display:flex;align-items:center;gap:5px}
.tl-vice .pj{width:18px;height:18px}
.tl-vice .pj-escudo{display:none}
.conq .pj{width:19px;height:19px;margin-right:1px}
.conq .pj-escudo{display:none}

/* RETRATO DO JOGADOR — foto redonda com o escudo do time por selo */
.pj{position:relative;display:inline-block;width:26px;height:26px;flex-shrink:0;vertical-align:middle}
.pj-foto{width:100%;height:100%;border-radius:50%;object-fit:cover;object-position:center 18%;
  background:#1a1a22;border:1px solid var(--border-md);display:block}
.pj-ini{display:flex!important;align-items:center;justify-content:center;font-family:var(--osw);
  font-size:9px;font-weight:600;letter-spacing:.3px;color:var(--text-2)}
.pj-escudo{position:absolute;right:-3px;bottom:-3px;width:13px;height:13px;border-radius:4px;
  object-fit:cover;background:#0d0d12;border:1.5px solid #12121a}
.pj-g{width:74px;height:74px}
.pj-g .pj-foto{border:2px solid color-mix(in srgb, var(--liga) 50%, transparent);
  box-shadow:0 10px 26px -10px color-mix(in srgb, var(--liga) 70%, transparent)}
.pj-g .pj-ini{font-size:24px}
.pj-g .pj-escudo{right:-2px;bottom:0;width:26px;height:26px;border-radius:8px;border-width:2px}

/* prêmios */
.premios{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:16px}
.premio{text-align:center;padding:16px 12px 16px}
.premio h4{display:flex;align-items:center;justify-content:center;gap:5px;font-size:9.5px;font-weight:700;letter-spacing:1.4px;text-transform:uppercase;color:var(--text-3);margin-bottom:14px}
.premio h4 i{color:var(--liga);font-size:12px}
.premio .pj-g{margin-bottom:10px}
.premio .p1l{font-size:13px;font-weight:700;color:var(--text);line-height:1.3}
.premio .p1l b{display:block;font-family:var(--osw);font-size:15px;color:var(--liga);margin-top:2px}
.premio .resto{font-size:10.5px;color:var(--text-3);margin-top:12px;padding-top:10px;border-top:1px solid var(--border);display:flex;flex-direction:column;gap:7px}
.premio .resto div{display:flex;align-items:center;justify-content:center;gap:6px}
.premio .resto span{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}

.rodape{text-align:center;margin-top:60px;font-family:var(--osw);font-size:11px;letter-spacing:3px;color:var(--text-3);text-transform:uppercase}
.rodape b{color:var(--liga)}

.vazio{padding:34px 18px;text-align:center;color:var(--text-3);font-size:12.5px}
.vazio i{display:block;font-size:24px;margin-bottom:8px;opacity:.5}

@keyframes sobe{from{opacity:0;transform:translateY(16px)}to{opacity:1;transform:none}}
.hero,.sec{animation:sobe .5s var(--d,0s) cubic-bezier(.2,.7,.3,1) both}

@media(max-width:860px){
  .duo{grid-template-columns:minmax(0,1fr)}
  .premios{grid-template-columns:repeat(2,minmax(0,1fr))}
  .premio:last-child{grid-column:1/-1}
}
@media(max-width:640px){
  .pagina{padding:0 14px 70px}
  .podio{grid-template-columns:minmax(0,1fr)}
  .pod.p1{order:1}.pod.p2{order:2}.pod.p3{order:3}
  .meu-corpo{flex-direction:column;text-align:center;padding:26px 20px 20px;gap:14px}
  .meu-info{min-width:0}
  .meu-nums{justify-content:center}
  .meu-conq{justify-content:center;padding:14px 16px 18px}
  .hero{padding:36px 0 28px}
  .hero-nums{gap:20px}
  .premios{grid-template-columns:minmax(0,1fr)}
  .tb td.time .cel span.nm{white-space:normal}
  /* A linha do próprio time era a pior do celular: o selo "VOCÊ" fica do lado
     do nome e sobravam uns 60px pra ele, então "Las Vegas Coyotes" descia em
     três pedaços e ainda cortava. Pedindo ao nome a linha quase inteira, o
     selo não cabe mais ao lado e desce inteiro pra linha de baixo. */
  .tb-cls td.time .cel{flex-wrap:wrap}
  .tb-cls td.time .cel span.nm{flex:1 1 calc(100% - 34px)}
  .tb-cls tr.meu-tr td.time .cel::after{margin-left:34px}
  /* Título e explicação lado a lado espremem os dois: no celular a
     explicação desce pra linha de baixo. */
  .sec-h{flex-direction:column;align-items:flex-start;gap:3px}
  .sec-h h2{font-size:18px}
}
</style>
</head>
<body>
<div class="pagina">

<div class="topo">
    <a class="volta" href="<?= $esc($urlPainel) ?>"><i class="bi bi-arrow-left"></i> Dashboard</a>
    <?php if ($ehAdmin): ?>
    <div class="topo-dir">
        <?php foreach ($LIGAS as $lg): ?>
        <a class="pill <?= $lg === $liga ? 'on' : '' ?>" href="?league=<?= $lg ?>"><?= $lg ?></a>
        <?php endforeach; ?>
        <a class="pill adm" href="/admin.php" title="O painel continua aberto pra comandar as outras ligas"><i class="bi bi-sliders"></i> Painel admin</a>
        <a class="pill adm" href="/thepathetic.php" title="O jornal da liga — sem menu lateral, este é o caminho"><i class="bi bi-newspaper"></i> The Pathetic</a>
    </div>
    <?php endif; ?>
</div>

<?php if (!$sprint || !$ranking): ?>
<div class="sec card"><div class="vazio"><i class="bi bi-hourglass-split"></i>
    A <?= $esc($liga) ?> ainda não tem edição com temporadas registradas — o resumo nasce com elas.
</div></div>
<?php else: ?>

<header class="hero">
    <div class="hero-eyebrow">FBA Brasil</div>
    <div class="hero-liga"><?= $esc($liga) ?></div>
    <div class="hero-fim">Fim da <b>Edição <?= $sprintNum ?></b></div>
    <div class="hero-sub">O ciclo fechou. Isto é tudo o que aconteceu — temporada por temporada, troféu por troféu.</div>
    <div class="hero-nums">
        <div class="hn"><b><?= count($historia) ?></b><span>temporadas</span></div>
        <div class="hn"><b><?= count($ranking) ?></b><span>times</span></div>
        <div class="hn"><b><?= $totalTrocas ?></b><span>trocas</span></div>
        <div class="hn-dono">
            <?= $escudo((int)$podio[0]['id'], 'lg-md') ?>
            <div class="txt"><b><?= $esc($podio[0]['nome']) ?></b><span>dono da edição</span></div>
        </div>
    </div>
</header>

<?php if ($meu): ?>
<section class="sec" style="--d:.08s">
    <div class="meu">
        <div class="meu-corpo">
            <?= $escudo((int)$meu['id'], 'lg-xg') ?>
            <div class="meu-pos">
                <div class="num"><?= (int)$meu['pos'] ?><small>º</small></div>
                <div class="leg">na edição</div>
            </div>
            <div class="meu-info">
                <span class="tag">A sua jornada</span>
                <h3><?= $esc($meu['nome']) ?></h3>
                <div class="gm"><i class="bi bi-person-fill"></i> <?= $esc($meu['gm'] ?: '—') ?></div>
                <div class="meu-nums">
                    <div class="mn"><b><?= (int)$meu['pontos'] ?></b><span>pontos</span></div>
                    <div class="mn"><b><?= (int)$meu['temporadas'] ?></b><span>temporadas</span></div>
                    <div class="mn"><b><?= $meu['titulos'] ? '<i class="bi bi-trophy-fill"></i> ' . (int)$meu['titulos'] : '0' ?></b><span>títulos</span></div>
                    <div class="mn"><b><?= (int)$meu['vices'] ?></b><span>vices</span></div>
                    <?php if ($meu['melhor']): ?>
                    <div class="mn"><b><?= (int)$meu['melhor']['points'] ?> <small style="font-size:.5em;color:var(--text-3)">T<?= (int)$meu['melhor']['season_number'] ?></small></b><span>melhor temporada</span></div>
                    <?php endif; ?>
                    <div class="mn"><b><?= (int)$meu['trocas'] ?></b><span>trocas</span></div>
                </div>
            </div>
        </div>
        <div class="meu-conq">
            <span class="rot">Conquistas</span>
            <?php if (!$meu['conquistas']): ?>
                <span class="meu-vazio">A edição passou em branco nos troféus — a próxima é sua.</span>
            <?php else: foreach ($meu['conquistas'] as $c): ?>
                <span class="conq <?= $c['ouro'] ? 'ouro' : '' ?>">
                    <?= $c['quem'] !== '' ? $retrato($c['quem'], (int)$meu['id']) : '<i class="bi ' . $c['icone'] . '"></i>' ?>
                    <?= $esc($c['oq']) ?><?= $c['quem'] !== '' ? ' · ' . $esc($c['quem']) : '' ?> <small>T<?= $c['t'] ?></small></span>
            <?php endforeach; endif; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<section class="sec" style="--d:.14s">
    <div class="sec-h"><h2><i class="bi bi-award-fill"></i>O pódio da edição</h2><small>soma dos pontos de todas as temporadas</small></div>
    <div class="podio">
        <?php foreach ($podio as $i => $p): ?>
        <div class="pod p<?= $i + 1 ?>">
            <?php if ($i === 0): ?><i class="bi bi-trophy-fill coroa"></i><?php endif; ?>
            <?= $escudo((int)$p['id'], $i === 0 ? 'lg-xg' : 'lg-g') ?>
            <div class="medal"><?= (int)$p['pos'] ?>º LUGAR</div>
            <div class="nome"><?= $esc($p['nome']) ?></div>
            <div class="gm"><?= $esc($p['gm'] ?: '—') ?></div>
            <div class="pts"><?= (int)$p['pontos'] ?> <small>PTS</small></div>
        </div>
        <?php endforeach; ?>
    </div>
</section>

<section class="sec duo" style="--d:.2s">
    <div>
        <div class="sec-h"><h2><i class="bi bi-list-ol"></i>Classificação</h2></div>
        <div class="card">
            <table class="tb tb-cls">
                <tr><th></th><th>Time</th><th style="text-align:right">Títulos</th><th style="text-align:right">PTS</th></tr>
                <?php foreach ($ranking as $r): ?>
                <tr class="<?= (int)$r['pos'] <= 3 ? 'top3' : '' ?><?= $meu && (int)$r['id'] === (int)$meu['id'] ? ' meu-tr' : '' ?>">
                    <td class="n"><?= (int)$r['pos'] ?>º</td>
                    <td class="time"><div class="cel"><?= $escudo((int)$r['id']) ?><span class="nm"><?= $esc($r['nome']) ?> <span class="gm"><?= $esc($r['gm'] ?: '') ?></span></span></div></td>
                    <td class="num"><?php $nt = $titulos[(int)$r['id']] ?? 0; echo $nt ? '<span class="taco"><i class="bi bi-trophy-fill"></i>' . $nt . '</span>' : '—'; ?></td>
                    <td class="num"><?= (int)$r['pontos'] ?></td>
                </tr>
                <?php endforeach; ?>
            </table>
        </div>
    </div>
    <div>
        <div class="sec-h"><h2><i class="bi bi-trophy-fill"></i>Campeão a campeão</h2></div>
        <div class="card tl">
            <?php if (!$historia): ?><div class="vazio"><i class="bi bi-trophy"></i>Nenhuma temporada registrada.</div>
            <?php else: foreach ($historia as $h): $cid = (int)$h['champion_team_id']; $vid = (int)$h['runner_up_team_id']; ?>
            <div class="tl-i">
                <span class="tl-t">T<?= (int)$h['season_number'] ?></span>
                <?= $escudo($cid, 'lg-md') ?>
                <div class="tl-c">
                    <b><i class="bi bi-trophy-fill"></i><span><?= $esc($cid ? $nomeTime($cid) : '—') ?></span></b>
                    <div class="tl-vice">
                        <?php if ($vid): ?><?= $escudo($vid) ?><span>vice · <?= $esc($nomeTime($vid)) ?></span><?php endif; ?>
                        <?php $mvp = trim((string)$h['mvp_player']); if ($mvp !== ''): ?>
                        <span class="tl-mvp"><?= $retrato($mvp, (int)($h['mvp_team_id'] ?? 0)) ?>MVP <?= $esc($mvp) ?></span>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <?php endforeach; endif; ?>
        </div>
    </div>
</section>

<section class="sec" style="--d:.26s">
    <div class="sec-h"><h2><i class="bi bi-stars"></i>Os donos dos prêmios</h2><small>quem mais levou cada um na edição</small></div>
    <div class="premios">
        <?php foreach ($PREMIOS_DEF as $k => $def): $lista = $premios[$k]; ?>
        <div class="card premio">
            <h4><i class="bi <?= $def['icone'] ?>"></i><?= $def['rotulo'] ?></h4>
            <?php if (!$lista): ?><div class="p1l" style="color:var(--text-3)">—</div>
            <?php else:
                $nomes = array_keys($lista); $primeiro = $nomes[0]; ?>
            <?= $retrato($primeiro, (int)$lista[$primeiro]['time'], true) ?>
            <div class="p1l"><?= $esc($primeiro) ?><b><?= $lista[$primeiro]['n'] ?>×</b></div>
            <?php if (count($nomes) > 1): ?>
            <div class="resto">
                <?php foreach (array_slice($nomes, 1, 2) as $nm): ?>
                <div><?= $retrato($nm, (int)$lista[$nm]['time']) ?><span><?= $esc($nm) ?> <?= $lista[$nm]['n'] ?>×</span></div>
                <?php endforeach; ?>
            </div>
            <?php endif; endif; ?>
        </div>
        <?php endforeach; ?>
    </div>
</section>

<section class="sec duo" style="--d:.32s">
    <div>
        <div class="sec-h"><h2><i class="bi bi-bar-chart-fill"></i>Recordes da edição</h2></div>
        <div class="card">
            <table class="tb">
                <tr><th colspan="2">Melhor campanha · pontos numa temporada</th></tr>
                <?php foreach ($campanhas as $c): ?>
                <tr><td class="time"><div class="cel"><?= $escudo((int)$c['team_id']) ?><span class="nm"><?= $esc($c['team_name']) ?> <span class="gm">T<?= (int)$c['season_number'] ?></span></span></div></td>
                    <td class="num"><?= (int)$c['points'] ?> pts</td></tr>
                <?php endforeach; ?>
                <?php if ($cestinhas): ?>
                <tr><th colspan="2">Maior média de pontos numa temporada</th></tr>
                <?php foreach ($cestinhas as $c): ?>
                <tr><td class="time"><div class="cel"><?= $retrato((string)$c['jogador'], (int)$c['team_id']) ?><span class="nm"><?= $esc($c['jogador']) ?> <span class="gm"><?= $esc($nomeTime((int)$c['team_id'])) ?> · T<?= (int)$c['season_number'] ?></span></span></div></td>
                    <td class="num"><?= number_format((float)$c['pts_pg'], 1, ',', '') ?> ppg</td></tr>
                <?php endforeach; endif; ?>
            </table>
        </div>
    </div>
    <div>
        <div class="sec-h"><h2><i class="bi bi-arrow-left-right"></i>O mercado</h2><small><?= $totalTrocas ?> trocas aceitas</small></div>
        <div class="card">
            <?php if (!$maisTrocas): ?><div class="vazio"><i class="bi bi-arrow-left-right"></i>Nenhuma troca aceita no período.</div>
            <?php else: ?>
            <table class="tb">
                <tr><th>Quem mais se mexeu</th><th style="text-align:right">Trocas</th></tr>
                <?php foreach ($maisTrocas as $m): ?>
                <tr><td class="time"><div class="cel"><?= $escudo((int)$m['tid']) ?><span class="nm"><?= $esc($nomeTime((int)$m['tid'])) ?></span></div></td><td class="num"><?= (int)$m['n'] ?></td></tr>
                <?php endforeach; ?>
            </table>
            <?php endif; ?>
        </div>
        <div class="sec-h" style="margin-top:22px"><h2><i class="bi bi-flag-fill"></i>Quadro de títulos</h2></div>
        <div class="card">
            <?php if (!$quadro): ?><div class="vazio"><i class="bi bi-trophy"></i>Ainda sem campeões registrados.</div>
            <?php else: ?>
            <table class="tb">
                <tr><th>Time</th><th style="text-align:right">Títulos</th><th style="text-align:right">Vices</th></tr>
                <?php foreach ($quadro as $tid => $qd): ?>
                <tr><td class="time"><div class="cel"><?= $escudo((int)$tid) ?><span class="nm"><?= $esc($nomeTime((int)$tid)) ?></span></div></td>
                    <td class="num"><?= $qd['titulos'] ? '<span class="taco"><i class="bi bi-trophy-fill"></i>' . $qd['titulos'] . '</span>' : '—' ?></td>
                    <td class="num"><?= $qd['vices'] ?: '—' ?></td></tr>
                <?php endforeach; ?>
            </table>
            <?php endif; ?>
        </div>
    </div>
</section>

<div class="rodape">FBA Brasil · <b><?= $esc($liga) ?></b> · Edição <?= $sprintNum ?> encerrada</div>

<?php endif; ?>
</div>
</body>
</html>
