<?php
require_once __DIR__ . '/backend/auth.php';
require_once __DIR__ . '/backend/db.php';
require_once __DIR__ . '/backend/helpers.php';
require_once __DIR__ . '/backend/salary_cap.php';
require_once __DIR__ . '/backend/pendencias.php';
require_once __DIR__ . '/backend/team-feed-helpers.php'; // FEED_DATA_CORTE + tabelas do feed
require_once __DIR__ . '/backend/queridometro.php';
require_once __DIR__ . '/backend/pontuacao_ranking.php'; // a régua do card de pontuação
require_once __DIR__ . '/backend/observador.php';        // ver o site por outra liga
requireAuth();

$user = getUserSession();
$pdo = db();
// A liga sai do time no banco, não da que ficou na sessão desde o login: quando
// o admin move o time de liga, o GM tem que ver a liga nova sem deslogar. Como
// isto também corrige a sessão, o resto do app já carrega certo em seguida.
$user['league'] = ligaAtualDoUsuario($pdo, $user);

/* ── SPRINT ENCERRADA: a chegada vira o resumo (08/12/2026) ──────────────
   Liga SEM sprint ativa não tem mais nada pra operar no painel — o ciclo
   fechou. Então a porta de entrada do GM passa a ser /resumo-liga.php.

   Não é prisão: o "Dashboard" de lá volta com ?painel=1, que marca a sessão
   e desliga o desvio dali em diante. O desvio renasce no próximo login, que
   é o que se quer — a primeira coisa que ele vê é o fim da edição.

   ADMIN NUNCA É DESVIADO (hasAdminAccess): é com o painel que ele comanda as
   outras ligas, e tirá-lo de lá justo no dia em que o ciclo fecha seria o
   contrário do que se quer. Só no GET da página, e tolerante a falha: se a
   consulta da edição cair, sprintAtualDaLiga() devolve null — por isso o
   hasAdminAccess() e a checagem de edição vêm DEPOIS do ?painel=1, e o
   desvio só acontece com a liga do GM em mãos. */
$__ligaDoGm = strtoupper((string)$user['league']);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    if (isset($_GET['painel'])) {
        $_SESSION['resumo_sprint_pulado'][$__ligaDoGm] = true;
    } elseif (empty($_SESSION['resumo_sprint_pulado'][$__ligaDoGm])
              && sprintAtualDaLiga($pdo, $__ligaDoGm) === null
              && !hasAdminAccess($pdo, (int)$user['id'])) {
        header('Location: /resumo-liga.php');
        exit;
    }
}

ensureTeamDirectiveProfileColumns($pdo);

$dashboardShortcuts = getUserShortcuts($user['dashboard_shortcuts'] ?? null);

/* A Retrospectiva 2026: liberada pra todo mundo em 04/12, ia sair sozinha em
   15/12, e o Marcos pediu pra tirar antes, em 08/12. O banner e o popup saem
   juntos (esconder o botão deixando o popup era porta sem fechadura). Pra
   reativar numa próxima edição: volte isto pra uma comparação de data. */
$retroLiberado = false;

// No modo observador o "meu time" é o da liga que está na tela — sem isto
// esta página mostraria o time do admin, de outra liga, embaixo da barra
// roxa dizendo o contrário. Fora do modo, nada muda.
$__tid = idDoTimeDaTela($pdo, (int)$user['id']);
$stmtTeam = $pdo->prepare('
  SELECT t.*, COUNT(p.id) as player_count
  FROM teams t
  LEFT JOIN players p ON p.team_id = t.id
  WHERE t.id = ?
  GROUP BY t.id
');
$stmtTeam->execute([$__tid]);
$team = $stmtTeam->fetch();

// Cobranca da atualizacao de elenco: depois que o draft da temporada fecha, o
// GM precisa atualizar o time (OVR/idade/skills) — e so entao as trades liberam
// para ele. Enquanto nao atualiza, o dashboard cobra a cada carregamento.
$precisaAtualizarElenco = false;
$temporadaPendente = null;
if ($team) {
    $temporadaPendente = temporadaAtivaDaLiga($pdo, (string)($team['league'] ?? ''));
    if ($temporadaPendente) {
        $sid = (int)$temporadaPendente['id'];
        $precisaAtualizarElenco = draftConcluidoNaTemporada($pdo, $sid)
            && !elencoAtualizadoNaTemporada($pdo, (int)$team['id'], $sid);
    }
}

// Cobranca da logo do time: todo time novo entra com a logo padrao do FBA
// (photo_url vazio, cai no fallback getTeamPhoto()) — cobra até o GM subir
// uma de verdade, mesmo padrão do popup de atualizar elenco acima.
// Além do vazio, confere se o arquivo de um caminho local realmente existe —
// times antigos podem ter um photo_url "fantasma" (upload que se perdeu),
// que não é vazio mas também não mostra logo nenhuma de verdade.
$precisaLogo = false;
if ($team) {
    $fotoAtual = trim((string)($team['photo_url'] ?? ''));
    if ($fotoAtual === '') {
        $precisaLogo = true;
    } elseif (str_starts_with($fotoAtual, '/img/') && !is_file(__DIR__ . '/' . ltrim($fotoAtual, '/'))) {
        $precisaLogo = true;
    }
}

// Revisão de dados no início de cada edição: na primeira vez que o GM entra
// numa edição nova, cobra uma conferida em nome/cidade/mascote/GM/e-mail/logo.
// O que marca "já revisou" é o id da edição ativa da liga gravado no time —
// quando o admin abre a edição seguinte, o id muda e a cobrança volta sozinha,
// sem precisar resetar flag nenhuma. (Desde 09/12/2026 quem cria a edição nova
// é o "Iniciar Edição", não mais o finalizar — o id novo chega mais tarde, mas
// chega igual.)
$precisaRevisarSprint = false;
$sprintAtual = null;
if ($team) {
    try {
        $stmtColRv = $pdo->prepare("SHOW COLUMNS FROM teams LIKE ?");
        $stmtColRv->execute(['sprint_review_sprint_id']);
        if (!$stmtColRv->fetch()) {
            $pdo->exec("ALTER TABLE teams ADD COLUMN sprint_review_sprint_id INT NULL DEFAULT NULL");
        }
        $stmtSprint = $pdo->prepare("SELECT id, sprint_number FROM sprints WHERE league = ? AND status = 'active' ORDER BY id DESC LIMIT 1");
        $stmtSprint->execute([(string)($team['league'] ?? '')]);
        $sprintAtual = $stmtSprint->fetch();
        if ($sprintAtual) {
            $stmtRv = $pdo->prepare("SELECT sprint_review_sprint_id FROM teams WHERE id = ?");
            $stmtRv->execute([(int)$team['id']]);
            $revisadaEm = $stmtRv->fetchColumn();
            $precisaRevisarSprint = ((int)$revisadaEm !== (int)$sprintAtual['id']);
        }
    } catch (Throwable $e) {
        error_log('[dashboard sprint_review] ' . $e->getMessage());
        $precisaRevisarSprint = false;
    }
}

// Enquanto a revisão da edição não for feita, ela é a única cobrança na tela
// (é bloqueante) — as outras voltam a aparecer no carregamento seguinte.
if ($precisaRevisarSprint) {
    $precisaLogo = false;
    $precisaAtualizarElenco = false;
}

// A ponte com o antigo banco do games saiu na fusão: agora é tudo um banco
// só e o acesso é a própria sessão do site, então não existe mais
// "conectar ao games" nem sincronização de tapas por carregamento.

// Tudo que tem prazo ou trava alguma coisa, reunido num lugar só — é o
// primeiro bloco da página. Ver backend/pendencias.php.
$pendencias = pendenciasDoGm($pdo, $user, $team ?: null);

// Queridômetro da temporada: MVP, MIP, Fraco, Cobra e Planta, votados
// pelos próprios GMs. É um voto por temporada: o popup aparece uma vez só e
// tanto o voto quanto o placar zeram quando a temporada vira.
$queridoLeague = '';
$queridoSeasonKey = '';
$precisaVotarQuerido = false;
$queridoTimes = [];
$queridoTop3 = [];
$queridoBloqueados = [];
if ($team) {
    ensureQuerdometroTable($pdo);
    $queridoLeague = strtoupper((string)($team['league'] ?? ''));
    $queridoSeasonKey = $queridoLeague !== '' ? queridometroSeasonKey($pdo, $queridoLeague) : '';
    $precisaVotarQuerido = $queridoLeague !== '' && !queridometroJaVotou($pdo, $queridoLeague, (int)$team['id'], $queridoSeasonKey);
    // O voto é no GM, não no time — id continua sendo o do time (é o que vai
    // pro banco), mas o que aparece pra escolher é o dono dele.
    $stmtQTimes = $pdo->prepare("
        SELECT t.id, u.name, u.photo_url
        FROM teams t
        INNER JOIN users u ON u.id = t.user_id
        WHERE t.league = ? AND t.id != ?
        ORDER BY u.name
    ");
    $stmtQTimes->execute([$queridoLeague, (int)$team['id']]);
    $queridoTimes = $stmtQTimes->fetchAll(PDO::FETCH_ASSOC);
    $queridoTop3 = queridometroTop3($pdo, $queridoLeague, $queridoSeasonKey);
    /* Quem levou o voto deste GM na temporada passada fica de fora desta —
       um ano de intervalo por nome. @see queridometroBloqueados */
    $queridoBloqueados = $queridoLeague !== ''
        ? queridometroBloqueados($pdo, $queridoLeague, (int)$team['id'])
        : [];
}
// A revisão de edição é bloqueante — enquanto ela não sai da tela, o popup
// do Queridômetro espera o próximo carregamento (mesma regra da logo/elenco acima).
if ($precisaRevisarSprint) {
    $precisaVotarQuerido = false;
}

$hasActiveTactic = false;
if ($team) {
    try {
        $stmtActiveTactic = $pdo->prepare('SELECT 1 FROM team_tactics WHERE team_id = ? AND is_active = 1 LIMIT 1');
        $stmtActiveTactic->execute([(int)$team['id']]);
        $hasActiveTactic = (bool)$stmtActiveTactic->fetchColumn();
    } catch (Exception $e) { error_log('dashboard active_tactic: ' . $e->getMessage()); }
}

if (!$team) {
    header('Location: /onboarding.php');
    exit;
}

$stmtPlayers = $pdo->prepare('SELECT COUNT(*) as total, SUM(ovr) as total_ovr FROM players WHERE team_id = ?');
$stmtPlayers->execute([$team['id']]);
$stats = $stmtPlayers->fetch();

$totalPlayers = $stats['total'] ?? 0;
$avgOvr = $totalPlayers > 0 ? round($stats['total_ovr'] / $totalPlayers, 1) : 0;
$minPlayers = ELENCO_MIN;
$maxPlayers = ELENCO_MAX;
$playersOutOfRange = $totalPlayers < $minPlayers || $totalPlayers > $maxPlayers;

$stmtTitulares = $pdo->prepare("SELECT * FROM players WHERE team_id = ? AND role = 'Titular' ORDER BY ovr DESC");
$stmtTitulares->execute([$team['id']]);
$titulares = $stmtTitulares->fetchAll();

$teamCap = 0;
$stmtCap = $pdo->prepare('SELECT SUM(ovr) as cap FROM (SELECT ovr FROM players WHERE team_id = ? ORDER BY ovr DESC LIMIT ' . CAP_TOP_N . ') as top_n');
$stmtCap->execute([$team['id']]);
$capData = $stmtCap->fetch();
$teamCap = $capData['cap'] ?? 0;

$capMin = 0; $capMax = 999;
try {
    $stmtCapLimits = $pdo->prepare('SELECT cap_min, cap_max FROM league_settings WHERE league = ?');
    $stmtCapLimits->execute([$team['league']]);
    $capLimits = $stmtCapLimits->fetch();
    if ($capLimits) { $capMin = $capLimits['cap_min'] ?? 0; $capMax = $capLimits['cap_max'] ?? 999; }
} catch (Exception $e) { error_log('dashboard cap_limits: ' . $e->getMessage()); }

// O edital da liga DESTE GM, e só dele: o card de download só existe se o
// admin já tiver subido o arquivo, e cada liga tem o seu.
$editalArquivo = '';
try {
    $stmtEdital = $pdo->prepare('SELECT edital_file FROM league_settings WHERE league = ?');
    $stmtEdital->execute([$team['league']]);
    $editalArquivo = (string)($stmtEdital->fetchColumn() ?: '');
} catch (Exception $e) { error_log('dashboard edital: ' . $e->getMessage()); }

$capBonus = restrictedCapBonus($pdo, (int)$team['id']);
$capMaxBase = $capMax;
$capMax = capMaxWithRestrictedBonus($pdo, (int)$team['id'], (int)$capMax);

$capOk = $teamCap >= $capMin && $teamCap <= $capMax;

// Novo Salary Cap (folha em dinheiro) — só para ligas em modo 'salary' (hoje, ELITE).
$salaryCapMode = false;
$salCap = null;
try {
    $stmtCapMode = $pdo->prepare("SELECT cap_mode FROM league_settings WHERE league = ?");
    $stmtCapMode->execute([$team['league']]);
    $salaryCapMode = (($stmtCapMode->fetchColumn() ?: 'ovr_sum') === 'salary');
    if ($salaryCapMode) {
        $salCap = getTeamCapSummary($pdo, (int)$team['id']);
    }
} catch (Exception $e) { $salaryCapMode = false; }

// De onde sao os GMs, pro mapa de densidade. Vem de users.state, que e
// preenchido em Minha Conta — enquanto ninguem preencher, o card se explica
// sozinho em vez de mostrar um Brasil apagado sem motivo aparente.
$mapaGMs = gmsPorEstado($pdo);
// Os contornos de verdade dos 27 estados. Arquivo gerado — ver o cabeçalho
// dele antes de mexer.
require_once __DIR__ . '/includes/mapa-brasil.php';

// A lista ao lado do mapa, uma linha por GM. Por pessoa e nao agrupado por
// cidade porque a busca por NOME precisa de algo em que bater, e clicar num
// estado tem que mostrar quem sao — contar o mapa ja faz.
$mapaGente = gmsNoMapa($pdo);

// O SEU estado sai do banco e não da sessão. A coluna é nova: quem está
// logado desde antes da migração tem um $user sem ela, e o mapa dizia
// "você é um dos que não preencheram" pra quem tinha acabado de preencher.
$meuUf = null;
try {
    $stUf = $pdo->prepare('SELECT state FROM users WHERE id = ? LIMIT 1');
    $stUf->execute([(int)$user['id']]);
    $meuUf = normalizarUF($stUf->fetchColumn() ?: null);
} catch (Throwable $e) {
    // Banco ainda sem a coluna: o mapa aparece sem o contorno do seu estado.
}

// O edital saiu daqui: virou link em Minha Conta, embaixo do Guia do GM. A
// consulta foi junto — ela existia só pra decidir se mostrava aquele link.


/* ── O DIA DA LIVE ───────────────────────────────────────────────────────
   Um card que só existe HOJE, e só se hoje tem live da regular da liga do
   GM. Junta as três coisas que a pessoa procura em dia de live: a hora, o
   jogo que foi comprado na semana e quem levou os slots de tela.

   É por isso que ele fica acima do "Rolando na": sorteio aberto dura dias,
   live é hoje — e o que é de hoje tem que vir primeiro. */
$liveHoje = null;
if (($ligaDoTimeLive = strtoupper((string)($team['league'] ?? ''))) !== '') {
    try {
        require_once __DIR__ . '/backend/slots_tela.php';
        require_once __DIR__ . '/backend/leilao_semana.php';

        $est = slotsTelaEstado($pdo, $ligaDoTimeLive, (int)($team['id'] ?? 0));
        // SÓ HOJE. Uma live marcada pra quinta não é notícia na segunda, e o
        // card viraria mais um aviso permanente que ninguém lê.
        if ($est['live'] && $est['live']['data'] === date('Y-m-d')) {
            $leilao = leilaoSemanaDaLiga($pdo, $ligaDoTimeLive, (int)($user['id'] ?? 0));

            /* O DUELO DA SEMANA NUM FORMATO SÓ.
               Ele vem de dois lugares com chaves diferentes: do histórico,
               quando o leilão já fechou (time1_nome/time1_logo), e do pódio
               dos lances, quando ainda está aberto (time_nome/logo). Os dois
               desenham exatamente a mesma coisa na tela, então viram um par
               [nome, escudo] aqui — com o markup duplicado, o escudo entraria
               num dos casos e no outro não. */
            $duelo = [];
            if (!empty($leilao['fechado'])) {
                $f = $leilao['fechado'];
                $duelo[] = ['nome' => (string)$f['time1_nome'], 'logo' => $f['time1_logo'] ?? null];
                if (!empty($f['time2_nome'])) {
                    $duelo[] = ['nome' => (string)$f['time2_nome'], 'logo' => $f['time2_logo'] ?? null];
                }
            } else {
                foreach (array_slice($leilao['podio'] ?? [], 0, 2) as $p) {
                    $duelo[] = ['nome' => (string)$p['time_nome'], 'logo' => $p['logo'] ?? null];
                }
            }

            $liveHoje = [
                'liga'      => $ligaDoTimeLive,
                'hora'      => slotsTelaHora($est['live']['inicio']),
                'titulo'    => $est['live']['titulo'],
                'slots'     => $est['lista'],
                'restam'    => $est['restam'],
                'total'     => $est['total'],
                'venda'     => $est['motivo'],
                'abre'      => slotsTelaHora($est['abre_em']),
                // Os segundos até a venda abrir, contados AQUI: o relógio de
                // quem está olhando não serve de referência — adiantado, o
                // card abriria antes da hora e o servidor recusaria a compra.
                'faltam'    => max(0, strtotime($est['abre_em']) - time()),
                // O jogo da semana pode estar decidido (leilão fechado) ou
                // ainda em disputa — as duas coisas interessam em dia de
                // live, e a tela diz qual das duas é.
                'duelo'     => $duelo,
                'fechado'   => !empty($leilao['fechado']),
            ];
        }
    } catch (Throwable $e) { error_log('dashboard live do dia: ' . $e->getMessage()); }
}

// As roletas, loterias e drafts aleatórios saíram do dashboard em 08/09/2026:
// eram três consultas por carregamento pra um aviso que ninguém pediu. Cada
// sorteio continua na própria página, e quem participa recebe o link.

// O card do último post da Timeline saiu do dashboard em 31/08/2026, e as
// duas consultas que o alimentavam foram junto: sem ninguém pra ler, elas
// eram duas idas ao banco por carregamento da tela. A Timeline em si
// continua igual, no menu lateral.


$currentSeason = null;
try {
    $stmtSeason = $pdo->prepare("SELECT s.season_number, s.year, s.status, sp.sprint_number, sp.start_year FROM seasons s INNER JOIN sprints sp ON s.sprint_id = sp.id WHERE s.league = ? AND (s.status IS NULL OR s.status NOT IN ('completed')) ORDER BY s.created_at DESC LIMIT 1");
    $stmtSeason->execute([$team['league']]);
    $currentSeason = $stmtSeason->fetch();
} catch (Exception $e) { error_log('dashboard current_season: ' . $e->getMessage()); }

$seasonDisplayYear = null;
if ($currentSeason && isset($currentSeason['start_year'], $currentSeason['season_number'])) {
    $seasonDisplayYear = (int)$currentSeason['start_year'] + (int)$currentSeason['season_number'] - 1;
} elseif ($currentSeason && isset($currentSeason['year'])) {
    $seasonDisplayYear = (int)$currentSeason['year'];
}

// Secundária e lugar na quadra: o quinteto da cópia sai com o titular no lugar
// em que o GM escalou (Giannis SF/PF no PF), igual à quadra do Meu Elenco.
require_once __DIR__ . '/backend/tatica_posicoes.php';
$colLugar = ', secondary_position' . (ensurePlayerLineupSlotColumn($pdo) ? ', lineup_slot' : '');
try {
    $stmtAllPlayers = $pdo->prepare("SELECT id, name, position, role, ovr, age, player_tag, player_tag_color, player_tag_copy{$colLugar} FROM players WHERE team_id = ? ORDER BY ovr DESC, name ASC");
    $stmtAllPlayers->execute([$team['id']]);
    $allPlayers = $stmtAllPlayers->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $stmtAllPlayers = $pdo->prepare("SELECT id, name, position, role, ovr, age{$colLugar} FROM players WHERE team_id = ? ORDER BY ovr DESC, name ASC");
    $stmtAllPlayers->execute([$team['id']]);
    $allPlayers = $stmtAllPlayers->fetchAll(PDO::FETCH_ASSOC);
}

// Salário por jogador (só ELITE), pra copiar time. Vazio nas outras ligas.
$salariosDoElenco = capSalariosDoTime($pdo, (int)$team['id'], (string)($team['league'] ?? ''));
if ($salariosDoElenco) {
    foreach ($allPlayers as &$_p) { $_p['salary'] = $salariosDoElenco[(int)$_p['id']] ?? null; }
    unset($_p);
}

require_once __DIR__ . '/backend/pick_protection.php';
ensurePickProtectionSchema($pdo);
/* Quais picks ainda valem: régua única em backend/picks_visiveis.php. Aqui
   era `>= $copySeasonYear`, no Meu Elenco era `>`, e na aba Times era outro
   — o mesmo time saía com listas diferentes dependendo de onde se copiava.
   E nenhum deles via a pick já usada no draft do ano corrente. */
require_once __DIR__ . '/backend/picks_visiveis.php';
$copySeasonYear = picksAnoCorrenteDaLiga($pdo, (string)($team['league'] ?? ''));
$teamPicks = picksVisiveisDoTime($pdo, (int)$team['id'], $copySeasonYear);
// O parenteses da linha de copia sai do PHP: e a MESMA funcao das outras
// telas, entao swap e protecao nao podem aparecer numa e sumir na outra.
foreach ($teamPicks as &$__pk) { $__pk['copia'] = pickCopiaParenteses($__pk); } unset($__pk);
$teamPicksForCopy = $teamPicks;
$firstRoundPicksCount = count(array_filter($teamPicks, fn($p) => (int)($p['round'] ?? 0) === 1));

function syncTeamTradeCounterDashboard(PDO $pdo, int $teamId): int {
    try {
        $stmt = $pdo->prepare('SELECT current_cycle, trades_cycle, trades_used FROM teams WHERE id = ?');
        $stmt->execute([$teamId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return 0;
        $currentCycle = (int)($row['current_cycle'] ?? 0);
        $tradesCycle = (int)($row['trades_cycle'] ?? 0);
        $tradesUsed = (int)($row['trades_used'] ?? 0);
        if ($currentCycle > 0 && $tradesCycle !== $currentCycle) {
            $pdo->prepare('UPDATE teams SET trades_used = 0, trades_cycle = ? WHERE id = ?')->execute([$currentCycle, $teamId]);
            return 0;
        }
        if ($currentCycle > 0 && $tradesCycle <= 0) $pdo->prepare('UPDATE teams SET trades_cycle = ? WHERE id = ?')->execute([$currentCycle, $teamId]);
        return $tradesUsed;
    } catch (Exception $e) { return 0; }
}
$tradesCount = syncTeamTradeCounterDashboard($pdo, (int)$team['id']);

$lastTrade = null; $lastTradeFromPlayers = []; $lastTradeToPlayers = []; $lastTradeFromPicks = []; $lastTradeToPicks = [];
try {
    $stmtLastTrade = $pdo->prepare("SELECT t.*, t1.city as from_city, t1.name as from_name, t1.photo_url as from_photo, t2.city as to_city, t2.name as to_name, t2.photo_url as to_photo, u1.name as from_owner, u2.name as to_owner FROM trades t JOIN teams t1 ON t.from_team_id = t1.id JOIN teams t2 ON t.to_team_id = t2.id LEFT JOIN users u1 ON t1.user_id = u1.id LEFT JOIN users u2 ON t2.user_id = u2.id WHERE t.status = 'accepted' AND t1.league = ? ORDER BY t.updated_at DESC LIMIT 1");
    $stmtLastTrade->execute([$team['league']]);
    $lastTrade = $stmtLastTrade->fetch();
    if ($lastTrade) {
        $q = fn($col) => $pdo->prepare("SELECT p.name, p.position, p.ovr FROM players p JOIN trade_items ti ON p.id = ti.player_id WHERE ti.trade_id = ? AND ti.from_team = $col AND ti.player_id IS NOT NULL");
        $q2 = fn($col) => $pdo->prepare("SELECT pk.season_year, pk.round FROM picks pk JOIN trade_items ti ON pk.id = ti.pick_id WHERE ti.trade_id = ? AND ti.from_team = $col AND ti.pick_id IS NOT NULL");
        foreach ([['lastTradeFromPlayers','TRUE'],['lastTradeToPlayers','FALSE']] as [$var, $col]) { $s = $q($col); $s->execute([$lastTrade['id']]); $$var = $s->fetchAll(); }
        foreach ([['lastTradeFromPicks','TRUE'],['lastTradeToPicks','FALSE']] as [$var, $col]) { $s = $q2($col); $s->execute([$lastTrade['id']]); $$var = $s->fetchAll(); }
    }
} catch (Exception $e) { error_log('dashboard last_trade: ' . $e->getMessage()); }

$maxTrades = 3; $tradesEnabled = 1;
try {
    $s = $pdo->prepare('SELECT max_trades, trades_enabled FROM league_settings WHERE league = ?');
    $s->execute([$team['league']]); $r = $s->fetch();
    if ($r) { if (isset($r['max_trades'])) $maxTrades = (int)$r['max_trades']; if (isset($r['trades_enabled'])) $tradesEnabled = (int)$r['trades_enabled']; }
} catch (Exception $e) { error_log('dashboard trade_settings: ' . $e->getMessage()); }

$topRanking = [];
try {
    $s = $pdo->prepare("SELECT t.id, t.city, t.name, t.photo_url, t.ranking_points, u.name as owner_name FROM teams t LEFT JOIN users u ON t.user_id = u.id WHERE t.league = ? ORDER BY t.ranking_points DESC LIMIT 5");
    $s->execute([$team['league']]); $topRanking = $s->fetchAll();
} catch (Exception $e) { error_log('dashboard top_ranking: ' . $e->getMessage()); }

// Posição atual no ranking da liga (dado já existente) + última posição registrada por temporada
$leagueRank = null; $leagueTeamCount = null; $lastSeasonPos = null;
try {
    $s = $pdo->prepare("SELECT COUNT(*) FROM teams WHERE league = ?");
    $s->execute([$team['league']]); $leagueTeamCount = (int)$s->fetchColumn();
    $s = $pdo->prepare("SELECT COUNT(*) + 1 FROM teams WHERE league = ? AND ranking_points > ?");
    $s->execute([$team['league'], (int)($team['ranking_points'] ?? 0)]); $leagueRank = (int)$s->fetchColumn();
} catch (Exception $e) { error_log('dashboard league_rank: ' . $e->getMessage()); }
try {
    if ($pdo->query("SHOW TABLES LIKE 'season_standings'")->fetch()) {
        $confCol = $pdo->query("SHOW COLUMNS FROM season_standings LIKE 'conference'")->fetch() ? 'ss.conference' : 'NULL AS conference';
        $s = $pdo->prepare("SELECT ss.position, {$confCol}, se.year FROM season_standings ss JOIN seasons se ON se.id = ss.season_id WHERE ss.team_id = ? ORDER BY se.year DESC, se.season_number DESC LIMIT 1");
        $s->execute([$team['id']]); $lastSeasonPos = $s->fetch(PDO::FETCH_ASSOC) ?: null;
    }
} catch (Exception $e) { error_log('dashboard last_season_position: ' . $e->getMessage()); }

// Watchlist: jogadores favoritados do usuário (tabela player_favorites)
$watchlist = [];
try {
    $s = $pdo->prepare("
        SELECT p.id, p.name, p.position, p.age, p.ovr, p.nba_player_id, p.foto_adicional,
               t.city, t.name AS team_name
        FROM player_favorites pf
        JOIN players p ON p.id = pf.player_id
        LEFT JOIN teams t ON t.id = p.team_id
        WHERE pf.user_id = ?
        ORDER BY p.ovr DESC, p.name ASC
        LIMIT 6
    ");
    $s->execute([$user['id']]);
    $watchlist = $s->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) { error_log('dashboard watchlist: ' . $e->getMessage()); }

// O card do Último Rumor saiu do painel, e a consulta dele foi junto. O feed
// continua inteiro em /mercado.php — o que saiu foi a vitrine de um rumor só.

// Vencedores da última temporada FECHADA — e só da edição atual. Antes a busca
// pegava a temporada mais recente da liga inteira, então no começo de uma edição
// o card ficava exibindo o campeão da edição anterior como se fosse o atual.
// Sem temporada fechada nesta edição ainda, o card mostra "em breve".
$lastChampion = null; $lastRunnerUp = null; $lastMVP = null; $lastSprintInfo = null;
try {
    $sprintIdAtual = (int)($sprintAtual['id'] ?? 0);
    if (!$sprintIdAtual) {
        $stmtSpFallback = $pdo->prepare("SELECT id FROM sprints WHERE league = ? ORDER BY sprint_number DESC, id DESC LIMIT 1");
        $stmtSpFallback->execute([$team['league']]);
        $sprintIdAtual = (int)($stmtSpFallback->fetchColumn() ?: 0);
    }

    $s = $pdo->prepare("SELECT sh.*, t1.id as champion_id, t1.city as champion_city, t1.name as champion_name, t1.photo_url as champion_photo, u1.name as champion_owner, t2.id as runner_up_id, t2.city as runner_up_city, t2.name as runner_up_name, t2.photo_url as runner_up_photo, u2.name as runner_up_owner
                        FROM season_history sh
                        INNER JOIN seasons se ON se.id = sh.season_id
                        LEFT JOIN teams t1 ON sh.champion_team_id = t1.id LEFT JOIN users u1 ON t1.user_id = u1.id
                        LEFT JOIN teams t2 ON sh.runner_up_team_id = t2.id LEFT JOIN users u2 ON t2.user_id = u2.id
                        WHERE sh.league = ? AND se.sprint_id = ?
                        ORDER BY sh.season_number DESC, sh.season_id DESC LIMIT 1");
    $s->execute([$team['league'], $sprintIdAtual]);
    $lastSprintInfo = $sprintIdAtual ? $s->fetch() : false;
    if ($lastSprintInfo) {
        if ($lastSprintInfo['champion_id']) $lastChampion = ['id'=>$lastSprintInfo['champion_id'],'city'=>$lastSprintInfo['champion_city'],'name'=>$lastSprintInfo['champion_name'],'photo_url'=>$lastSprintInfo['champion_photo'],'owner_name'=>$lastSprintInfo['champion_owner']];
        if ($lastSprintInfo['runner_up_id']) $lastRunnerUp = ['id'=>$lastSprintInfo['runner_up_id'],'city'=>$lastSprintInfo['runner_up_city'],'name'=>$lastSprintInfo['runner_up_name'],'photo_url'=>$lastSprintInfo['runner_up_photo'],'owner_name'=>$lastSprintInfo['runner_up_owner']];
        if (!empty($lastSprintInfo['mvp_player'])) {
            $lastMVP = ['name'=>$lastSprintInfo['mvp_player'],'position'=>null,'ovr'=>null,'team_city'=>null,'team_name'=>null];
            if (!empty($lastSprintInfo['mvp_team_id'])) { $sm = $pdo->prepare("SELECT city, name FROM teams WHERE id = ?"); $sm->execute([$lastSprintInfo['mvp_team_id']]); $mvpTeam = $sm->fetch(); if ($mvpTeam) { $lastMVP['team_city']=$mvpTeam['city']; $lastMVP['team_name']=$mvpTeam['name']; } }
        }
    }
} catch (Exception $e) { error_log('dashboard last_sprint_info: ' . $e->getMessage()); }

$activeInitDraftSession = null; $currentDraftPick = null; $nextDraftPick = null;
$remainingDraftPicks = 0; $initDraftTeamsPerRound = 0;
try {
    $s = $pdo->prepare("SELECT * FROM initdraft_sessions WHERE league = ? AND status = 'in_progress' ORDER BY id DESC LIMIT 1");
    $s->execute([$team['league']]); $activeInitDraftSession = $s->fetch(PDO::FETCH_ASSOC);
    if ($activeInitDraftSession) {
        $sid = (int)$activeInitDraftSession['id'];
        $s = $pdo->prepare("SELECT io.*, t.city, t.name AS team_name, t.photo_url, u.name AS owner_name FROM initdraft_order io JOIN teams t ON io.team_id = t.id LEFT JOIN users u ON t.user_id = u.id WHERE io.initdraft_session_id = ? AND io.picked_player_id IS NULL ORDER BY io.round ASC, io.pick_position ASC LIMIT 1");
        $s->execute([$sid]); $currentDraftPick = $s->fetch(PDO::FETCH_ASSOC);
        if ($currentDraftPick) {
            $s = $pdo->prepare("SELECT io.*, t.city, t.name AS team_name, t.photo_url FROM initdraft_order io JOIN teams t ON io.team_id = t.id WHERE io.initdraft_session_id = ? AND io.picked_player_id IS NULL ORDER BY io.round ASC, io.pick_position ASC LIMIT 1 OFFSET 1");
            $s->execute([$sid]); $nextDraftPick = $s->fetch(PDO::FETCH_ASSOC);
            $s = $pdo->prepare('SELECT COUNT(*) FROM initdraft_order WHERE initdraft_session_id = ? AND picked_player_id IS NULL'); $s->execute([$sid]); $remainingDraftPicks = (int)$s->fetchColumn();
            $s = $pdo->prepare('SELECT COUNT(*) FROM initdraft_order WHERE initdraft_session_id = ? AND round = 1'); $s->execute([$sid]); $initDraftTeamsPerRound = (int)$s->fetchColumn();
        }
    }
} catch (Exception $e) { error_log('dashboard init_draft_session: ' . $e->getMessage()); }

$activeDraft = $activeInitDraftSession && $currentDraftPick;
$currentDraftOverallNumber = null; $nextDraftOverallNumber = null;
if ($currentDraftPick && $initDraftTeamsPerRound > 0) $currentDraftOverallNumber = (($currentDraftPick['round'] - 1) * $initDraftTeamsPerRound) + $currentDraftPick['pick_position'];
if ($nextDraftPick && $initDraftTeamsPerRound > 0) $nextDraftOverallNumber = (($nextDraftPick['round'] - 1) * $initDraftTeamsPerRound) + $nextDraftPick['pick_position'];

/*
 * A FILA DE QUEM FAZ OS UNIFORMES.
 *
 * Carregado só pra quem é fornecedor: a lista mora em código
 * (lojaFornecedores) e o teste é um isset, então quem não produz uniforme não
 * paga nem uma query por isso.
 *
 * Existe porque o pedido de City Edition só aparecia no card do admin, em
 * /admin → Games → Uniformes. Quem tinha que DESENHAR o uniforme não via nada
 * em lugar nenhum — descobria pelo WhatsApp, se alguém lembrasse de avisar.
 */
require_once __DIR__ . '/backend/loja.php';
$uniFornecedor = [];
$uniPendentes = 0;
if (isset(lojaFornecedores()[(int)$user['id']])) {
    $uniFornecedor = lojaUniformesDoFornecedor($pdo, (int)$user['id']);
    foreach ($uniFornecedor as $u) if ($u['situacao'] === 'pendente') $uniPendentes++;
}

$capPct = $capMax > 0 ? min(100, round(($teamCap / $capMax) * 100)) : 0;
$tradesPct = $maxTrades > 0 ? min(100, round(($tradesCount / $maxTrades) * 100)) : 0;
$playersPct = $maxPlayers > 0 ? min(100, round(($totalPlayers / $maxPlayers) * 100)) : 0;
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <script>document.documentElement.dataset.theme = localStorage.getItem('fba-theme') || 'dark';</script>
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=5.0">
    <meta name="theme-color" content="#fc0025">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="FBA Manager">
    <link rel="manifest" href="/manifest.json?v=3">
    <link rel="apple-touch-icon" href="/img/fba-logo.png?v=3">
    <title>Dashboard - FBA Manager</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@300;400;500;600;700;800;900&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/css/styles.css">
    <?php if ($retroLiberado): ?>
    <link rel="stylesheet" href="<?= assetUrl('/css/retrospectiva.css') ?>">
    <?php endif; ?>

    <style>
        /* ── Tokens ──────────────────────────────────── */
        :root {
            --red:        #fc0025;
            --red-2:      color-mix(in srgb, var(--red) 85%, white);
            --red-soft:   color-mix(in srgb, var(--red) 10%, transparent);
            --red-glow:   color-mix(in srgb, var(--red) 18%, transparent);
            --bg:         #07070a;
            --panel:      #101013;
            --panel-2:    #16161a;
            --panel-3:    #1c1c21;
            --border:     rgba(255,255,255,.06);
            --border-md:  rgba(255,255,255,.10);
            --border-red: color-mix(in srgb, var(--red) 22%, transparent);
            --text:       #f0f0f3;
            --text-2:     #868690;
            --text-3:     #7d7d85;
            --green:      #22c55e;
            --amber:      #f59e0b;
            --blue:       #3b82f6;
            --sidebar-w:  260px;
            --font:       'Montserrat', sans-serif;
            --radius:     14px;
            --radius-sm:  10px;
            --radius-xs:  6px;
            --ease:       cubic-bezier(.2,.8,.2,1);
            --t:          200ms;
        }

        :root[data-theme="light"] {
            --bg: #f6f7fb;
            --panel: #ffffff;
            --panel-2: #f2f4f8;
            --panel-3: #e9edf4;
            --border: #e3e6ee;
            --border-md: #d7dbe6;
            --border-red: color-mix(in srgb, var(--red) 18%, transparent);
            --text: #111217;
            --text-2: #5b6270;
            --text-3: #657080;
        }

        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        html, body { height: 100%; }
        body {
            font-family: var(--font);
            background: var(--bg);
            color: var(--text);
            -webkit-font-smoothing: antialiased;
        }

        /* ── Shell ───────────────────────────────────── */
        .app { display: flex; min-height: 100vh; }

        /* ── Sidebar ─────────────────────────────────── */
        .sidebar {
            position: fixed; top: 0; left: 0;
            width: 260px; height: 100vh;
            background: var(--panel);
            border-right: 1px solid var(--border);
            display: flex; flex-direction: column;
            z-index: 300;
            transition: transform var(--t) var(--ease);
            overflow-y: auto;
            scrollbar-width: none;
        }
        .sidebar::-webkit-scrollbar { display: none; }

        .sb-brand {
            padding: 22px 18px 18px;
            border-bottom: 1px solid var(--border);
            display: flex; align-items: center; gap: 12px;
            flex-shrink: 0;
        }
        .sb-logo {
            width: 34px; height: 34px; border-radius: 9px;
            background: var(--red);
            display: flex; align-items: center; justify-content: center;
            font-weight: 800; font-size: 13px; color: #fff;
            flex-shrink: 0;
        }
        .sb-brand-text { font-weight: 700; font-size: 15px; line-height: 1.1; }
        .sb-brand-text span { display: block; font-size: 11px; font-weight: 400; color: var(--text-2); }

        /* Team card in sidebar */
        .sb-team {
            margin: 14px 14px 0;
            background: var(--panel-2);
            border: 1px solid var(--border);
            border-radius: var(--radius-sm);
            padding: 14px;
            display: flex; align-items: center; gap: 10px;
            flex-shrink: 0;
        }
        .sb-team img { width: 40px; height: 40px; border-radius: 9px; object-fit: cover; border: 1px solid var(--border-md); flex-shrink: 0; }
        .sb-team-name { font-size: 13px; font-weight: 600; color: var(--text); line-height: 1.2; }
        .sb-team-league { font-size: 11px; color: var(--red); font-weight: 600; }

        /* Season badge */
        .sb-season {
            margin: 10px 14px 0;
            background: var(--red-soft);
            border: 1px solid var(--border-red);
            border-radius: 8px;
            padding: 8px 12px;
            display: flex; align-items: center; justify-content: space-between;
            flex-shrink: 0;
        }
        .sb-season-label { font-size: 10px; font-weight: 600; letter-spacing: .8px; text-transform: uppercase; color: var(--text-2); }
        .sb-season-val { font-size: 14px; font-weight: 700; color: var(--red); }

        /* Nav */
        .sb-nav { flex: 1; padding: 12px 10px 8px; }
        .sb-section { font-size: 10px; font-weight: 600; letter-spacing: 1.2px; text-transform: uppercase; color: var(--text-3); padding: 12px 10px 6px; }
        .sb-nav a { font-family:'Inter',sans-serif;
            display: flex; align-items: center; gap: 10px;
            padding: 10px 10px; border-radius: var(--radius-sm);
            color: var(--text-2); font-size: 13px; font-weight: 500;
            text-decoration: none; margin-bottom: 2px;
            transition: all var(--t) var(--ease);
        }
        .sb-nav a i { font-size: 15px; width: 18px; text-align: center; flex-shrink: 0; }
        .sb-nav a:hover { background: var(--panel-2); color: var(--text); }
        .sb-nav a.active { background: var(--red-soft); color: var(--red); font-weight: 600; }
        .sb-nav a.active i { color: var(--red); }

        .sb-theme-toggle {
            margin: 0 14px 12px;
            padding: 8px 10px;
            border-radius: 10px;
            border: 1px solid var(--border);
            background: var(--panel-2);
            color: var(--text);
            display: flex; align-items: center; justify-content: center; gap: 8px;
            font-size: 12px; font-weight: 600;
            cursor: pointer;
            transition: all var(--t) var(--ease);
        }
        .sb-theme-toggle:hover { border-color: var(--border-red); color: var(--red); }

        /* Footer */
        .sb-footer {
            padding: 12px 14px;
            border-top: 1px solid var(--border);
            display: flex; align-items: center; gap: 10px;
            flex-shrink: 0;
        }
        .sb-avatar { width: 30px; height: 30px; border-radius: 50%; object-fit: cover; border: 1px solid var(--border-md); flex-shrink: 0; }
        .sb-username { font-size: 12px; font-weight: 500; color: var(--text); flex: 1; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .sb-logout {
            width: 26px; height: 26px; border-radius: 7px;
            background: transparent; border: 1px solid var(--border);
            color: var(--text-2); display: flex; align-items: center; justify-content: center;
            font-size: 12px; cursor: pointer; transition: all var(--t) var(--ease);
            text-decoration: none; flex-shrink: 0;
        }
        .sb-logout:hover { background: var(--red-soft); border-color: var(--red); color: var(--red); }

        /* ── Topbar mobile ───────────────────────────── */
        .topbar {
            display: none; position: fixed; top: 0; left: 0; right: 0;
            height: 54px; background: var(--panel);
            border-bottom: 1px solid var(--border);
            align-items: center; padding: 0 16px; gap: 12px; z-index: 240;
        }
        .topbar-title { font-weight: 700; font-size: 15px; flex: 1; }
        .topbar-title em { color: var(--red); font-style: normal; }
        .menu-btn {
            width: 34px; height: 34px; border-radius: 9px;
            background: var(--panel-2); border: 1px solid var(--border);
            color: var(--text); display: flex; align-items: center; justify-content: center;
            cursor: pointer; font-size: 17px;
        }
        .sb-overlay { display: none; position: fixed; inset: 0; background: rgba(0,0,0,.65); backdrop-filter: blur(4px); z-index: 250; }
        .sb-overlay.show { display: block; }

        /* ── Main ────────────────────────────────────── */
        .main {
            margin-left: var(--sidebar-w);
            min-height: 100vh;
            width: calc(100% - var(--sidebar-w));
            display: flex; flex-direction: column;
        }

        /* ── Hero header ─────────────────────────────── */
        .dash-hero {
            padding: 32px 32px 0;
            display: flex; align-items: flex-start; justify-content: space-between;
            gap: 16px; flex-wrap: wrap;
        }
        .dash-ident { display:flex; align-items:center; gap:16px; min-width:0; }
        .dash-liga-logo { width:54px; height:54px; object-fit:contain; flex:none; }
        @media (max-width: 560px) { .dash-liga-logo { width:42px; height:42px; } .dash-ident { gap:12px; } }

        /* ── MAPA DE DENSIDADE ──────────────────────────────────────────
           O contorno de verdade dos 27 estados, de includes/mapa-brasil.php.
           O traco separador e a COR DO CARD e nao uma linha clara: assim os
           estados vizinhos escuros nao ganham contorno visivel, e o Brasil
           inteiro le como uma forma so. */
        /* Mapa a esquerda, lista a direita. O mapa nao encolhe abaixo de
           280px: menor que isso o Distrito Federal some e os estados do
           Nordeste viram uma faixa continua. */
        .mapa-dupla { display:flex; gap:20px; align-items:flex-start; }
        .mapa-quadro { flex:1 1 300px; min-width:0; }
        .mapa-svg { width:100%; max-width:440px; display:block; margin:0 auto; }

        .mapa-lista { flex:1 1 260px; min-width:0; display:flex; flex-direction:column; }
        .mapa-lista-topo { margin-bottom:10px; }
        .mapa-lista-tit { font-size:10.5px; font-weight:800; letter-spacing:.9px;
                          text-transform:uppercase; color:var(--text-3); margin-bottom:8px; }
        .mapa-busca { position:relative; }
        .mapa-busca i { position:absolute; left:10px; top:50%; transform:translateY(-50%);
                        font-size:12px; color:var(--text-3); pointer-events:none; }
        .mapa-busca input { width:100%; background:var(--panel-2); border:1px solid var(--border-md);
                            color:var(--text); font-family:var(--font); font-size:12.5px;
                            border-radius:9px; padding:8px 10px 8px 30px; }
        .mapa-busca input:focus { outline:none; border-color:var(--border-red); }

        .mapa-gm { display:flex; align-items:center; gap:9px; padding:5px 7px; border-radius:8px; }
        .mapa-gm:hover { background:var(--panel-2); }
        .mapa-gm.oculta { display:none; }
        .mapa-gm-foto { width:28px; height:28px; border-radius:50%; object-fit:cover;
                        flex:none; border:1px solid var(--border-md); }
        .mapa-gm-txt { flex:1; min-width:0; }
        .mapa-gm-nome { font-size:12.5px; font-weight:700; white-space:nowrap;
                        overflow:hidden; text-overflow:ellipsis; }
        .mapa-gm-local { font-size:11px; color:var(--text-3); white-space:nowrap;
                         overflow:hidden; text-overflow:ellipsis; }
        .mapa-gm-fora { font-size:12px; color:var(--text-3); flex:none; }
        /* Rolagem propria: a lista cresce com a liga e, sem teto, um dia ela
           estica o card e o mapa fica com metros de branco do lado. */
        .mapa-lista-rolo { overflow-y:auto; max-height:300px; display:flex;
                           flex-direction:column; gap:2px; padding-right:4px; }
        .mapa-lista-vazio { font-size:12px; color:var(--text-3); padding:14px 8px; }
        @media (max-width: 720px) {
            .mapa-dupla { flex-direction:column; }
            .mapa-quadro, .mapa-lista { flex:1 1 auto; width:100%; }
            .mapa-lista-rolo { max-height:220px; }
        }
        .mapa-svg path { fill:var(--panel-2); stroke:var(--panel); stroke-width:3;
                         stroke-linejoin:round; transition:fill .15s ease; cursor:default; }
        /* A escala vai do vazio ao cheio na cor de destaque. O zero tem faixa
           propria porque "nenhum GM" nao e "poucos GMs" — e a diferenca entre
           o mapa estar vazio ali e quase vazio, e ela tem que aparecer de longe. */
        .mapa-svg path.d1 { fill:color-mix(in srgb, var(--red) 22%, var(--panel-2)); }
        .mapa-svg path.d2 { fill:color-mix(in srgb, var(--red) 45%, var(--panel-2)); }
        .mapa-svg path.d3 { fill:color-mix(in srgb, var(--red) 70%, var(--panel-2)); }
        .mapa-svg path.d4 { fill:var(--red); }
        /* O SEU estado. Duas coisas fazem isso funcionar:
           1. Desenhado por ULTIMO no HTML — em SVG quem vem depois cobre quem
              veio antes, e o vizinho comeria a borda.
           2. paint-order:stroke — o traco vai ANTES do preenchimento, entao o
              preenchimento cobre a metade de dentro e sobra so o anel de fora.
              Sem isso, o traco centrado na borda comia metade de Pernambuco,
              que tem 45 unidades de altura: o destaque virava um rabisco
              branco no lugar do estado. */
        .mapa-svg path.eu, .mapa-svg path.sel {
            stroke:var(--text); stroke-width:5; paint-order:stroke fill; }
        .mapa-svg path:hover { fill:color-mix(in srgb, var(--red) 88%, var(--text)); }

        .mapa-topo { display:flex; flex-wrap:wrap; justify-content:center; gap:5px; margin-top:12px; }
        .mapa-topo span { background:var(--panel-2); border:1px solid var(--border);
                          border-radius:20px; padding:3px 10px; font-size:11px; font-weight:700; }
        .mapa-topo span b { color:var(--red); font-variant-numeric:tabular-nums; }
        .mapa-legenda { display:flex; align-items:center; justify-content:center; gap:6px;
                        margin-top:12px; font-size:10.5px; font-weight:700; color:var(--text-3); }
        .mapa-legenda span { width:15px; height:9px; border-radius:2px; border:1px solid var(--border); }
        .mapa-rodape { text-align:center; font-size:11.5px; color:var(--text-3);
                       margin-top:10px; line-height:1.5; }
        .mapa-rodape a { color:var(--red); text-decoration:none; font-weight:700; }
        .mapa-svg path { cursor:pointer; }

        .dash-eyebrow { font-size: 11px; font-weight: 600; letter-spacing: 1.4px; text-transform: uppercase; color: var(--red); margin-bottom: 4px; }
        .dash-title { font-size: 26px; font-weight: 800; line-height: 1.1; }
        .dash-sub { font-size: 13px; color: var(--text-2); margin-top: 4px; }

        .hero-badges { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; padding-top: 4px; }
        .hbadge {
            display: inline-flex; align-items: center; gap: 6px;
            padding: 6px 12px; border-radius: 999px;
            font-size: 12px; font-weight: 600;
            border: 1px solid var(--border-md);
            background: var(--panel);
        }
        .hbadge.red { background: var(--red-soft); border-color: var(--border-red); color: var(--red); }
        .hbadge.green { background: rgba(34,197,94,.10); border-color: rgba(34,197,94,.2); color: var(--green); }
        .hbadge.amber { background: rgba(245,158,11,.10); border-color: rgba(245,158,11,.2); color: var(--amber); }

        /* ── Alert banner (deadline) ─────────────────── */
        .deadline-banner {
            margin: 20px 32px 0;
            background: linear-gradient(90deg, color-mix(in srgb, var(--red) 12%, transparent), color-mix(in srgb, var(--red) 4%, transparent));
            border: 1px solid var(--border-red);
            border-left: 3px solid var(--red);
            border-radius: var(--radius-sm);
            padding: 14px 18px;
            display: flex; align-items: center; justify-content: space-between; gap: 12px;
            flex-wrap: wrap;
        }
        .deadline-left { display: flex; align-items: center; gap: 12px; }
        .deadline-icon { width: 36px; height: 36px; border-radius: 9px; background: var(--red); display: flex; align-items: center; justify-content: center; color: #fff; font-size: 16px; flex-shrink: 0; }
        .deadline-title { font-size: 14px; font-weight: 700; color: var(--text); }
        .deadline-sub { font-size: 12px; color: var(--text-2); }
        .deadline-sub strong { color: var(--red); }
        .deadline-btn {
            padding: 8px 16px; border-radius: 8px;
            background: var(--red); border: none; color: #fff;
            font-family: var(--font); font-size: 12px; font-weight: 600;
            cursor: pointer; transition: filter var(--t) var(--ease);
            text-decoration: none; white-space: nowrap;
            display: inline-flex; align-items: center; gap: 6px;
        }
        .deadline-btn:hover { filter: brightness(1.1); color: #fff; }

        /* ── Draft live banner ───────────────────────── */
        .draft-banner {
            margin: 12px 32px 0;
            background: linear-gradient(90deg, rgba(59,130,246,.12), rgba(59,130,246,.04));
            border: 1px solid rgba(59,130,246,.25);
            border-left: 3px solid var(--blue);
            border-radius: var(--radius-sm);
            padding: 14px 18px;
            display: flex; align-items: center; justify-content: space-between; gap: 12px;
            flex-wrap: wrap;
        }
        .draft-banner-left { display: flex; align-items: center; gap: 12px; }
        .draft-banner-avatar { width: 40px; height: 40px; border-radius: 50%; object-fit: cover; border: 2px solid var(--blue); flex-shrink: 0; }
        .draft-badge { display: inline-flex; align-items: center; gap: 6px; padding: 4px 8px; border-radius: 999px; background: rgba(59,130,246,.15); border: 1px solid rgba(59,130,246,.3); color: #93c5fd; font-size: 10px; font-weight: 700; letter-spacing: .5px; text-transform: uppercase; }
        .draft-banner-title { font-size: 14px; font-weight: 700; }
        .draft-banner-sub { font-size: 12px; color: var(--text-2); }

        /* ── Content grid ────────────────────────────── */
        .content { padding: 20px 32px 40px; flex: 1; }

        /* ── Atalhos ──────────────────────────────────── */
        /* ── Precisa de você ─────────────────────────────────────────── */
        .pend-bloco { margin-bottom: 22px; }
        .pend-titulo { display: flex; align-items: center; gap: 8px; font-size: 11px; font-weight: 800;
            letter-spacing: 1.2px; text-transform: uppercase; color: var(--text-3); margin-bottom: 12px; }
        .pend-titulo i { color: var(--red); font-size: 13px; }
        .pend-contador { background: var(--red); color: #fff; font-size: 10.5px; font-weight: 800;
            border-radius: 20px; padding: 1px 8px; letter-spacing: 0; }
        .pend-lista { display: flex; flex-direction: column; gap: 8px; }
        .pend-item { display: flex; align-items: center; gap: 13px; text-decoration: none;
            background: var(--panel); border: 1px solid var(--border); border-left: 3px solid var(--border-md);
            border-radius: var(--radius-sm); padding: 13px 16px; transition: all var(--t) var(--ease); }
        .pend-item:hover { border-color: var(--border-md); transform: translateX(2px); }
        /* A cor da borda esquerda é o que separa "tem relógio correndo" de
           "resolve quando puder" sem precisar ler nada. */
        .pend-item.alta  { border-left-color: var(--red); }
        .pend-item.media { border-left-color: var(--amber); }
        .pend-item.baixa { border-left-color: var(--text-3); }
        .pend-ico { width: 34px; height: 34px; border-radius: 10px; background: var(--panel-2);
            display: flex; align-items: center; justify-content: center; font-size: 15px; flex-shrink: 0; }
        .pend-item.alta  .pend-ico { color: var(--red);   background: var(--red-soft); }
        .pend-item.media .pend-ico { color: var(--amber); background: rgba(245,158,11,.10); }
        .pend-item.baixa .pend-ico { color: var(--text-2); }
        .pend-txt { flex: 1; min-width: 0; }
        .pend-item-titulo { font-size: 13.5px; font-weight: 700; color: var(--text); }
        .pend-item-sub { font-size: 11.5px; color: var(--text-3); margin-top: 1px; }
        .pend-prazo { display: inline-flex; align-items: center; gap: 5px; flex-shrink: 0;
            font-size: 11px; font-weight: 700; color: var(--amber);
            background: rgba(245,158,11,.10); border: 1px solid rgba(245,158,11,.28);
            border-radius: 20px; padding: 3px 10px; white-space: nowrap; }
        .pend-seta { color: var(--text-3); font-size: 13px; flex-shrink: 0; }
        .pend-vazio { display: flex; align-items: center; gap: 13px; background: var(--panel);
            border: 1px solid rgba(34,197,94,.22); border-left: 3px solid var(--green);
            border-radius: var(--radius-sm); padding: 13px 16px; }
        .pend-vazio > i { color: var(--green); font-size: 18px; flex-shrink: 0; }
        .pend-vazio b { display: block; font-size: 13.5px; font-weight: 700; color: var(--text); }
        .pend-vazio span { font-size: 11.5px; color: var(--text-3); }
        @media (max-width: 640px) {
            .pend-item { padding: 12px 13px; gap: 10px; }
            .pend-prazo { display: none; }
        }

        .shortcuts-row { display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; margin-bottom: 20px; }
        .shortcut-tile {
            display: flex; align-items: center; gap: 12px;
            background: var(--panel); border: 1px solid var(--border); border-radius: var(--radius);
            padding: 14px 16px; text-decoration: none; color: var(--text);
            transition: all var(--t) var(--ease);
        }
        .shortcut-tile:hover { border-color: var(--border-red); background: var(--panel-2); transform: translateY(-1px); }
        .shortcut-tile-icon {
            width: 38px; height: 38px; border-radius: 10px; flex-shrink: 0;
            background: var(--red-soft); color: var(--red);
            display: flex; align-items: center; justify-content: center; font-size: 17px;
        }
        .shortcut-tile span { font-size: 13px; font-weight: 600; }
        @media (max-width: 768px) { .shortcuts-row { grid-template-columns: repeat(2, 1fr); } }

        /* ── Banner de posição na liga ───────────────── */
        .rank-banner {
            display: flex; align-items: center; gap: 18px; flex-wrap: wrap;
            background: linear-gradient(135deg, color-mix(in srgb, var(--red) 8%, var(--panel)), var(--panel));
            border: 1px solid var(--border-red); border-radius: var(--radius);
            padding: 16px 20px; margin-bottom: 20px; text-decoration: none; color: var(--text);
            transition: border-color var(--t) var(--ease);
        }
        .rank-banner:hover { border-color: var(--red); }
        .rank-banner-main { display: flex; align-items: center; gap: 14px; }
        .rank-banner-num { font-size: 34px; font-weight: 900; line-height: 1; color: var(--red); font-variant-numeric: tabular-nums; }
        .rank-banner-label { font-size: 11px; font-weight: 700; letter-spacing: 1px; text-transform: uppercase; color: var(--text-3); }
        .rank-banner-sub { font-size: 13px; color: var(--text-2); margin-top: 2px; }
        .rank-banner-sep { width: 1px; align-self: stretch; background: var(--border); }
        .rank-banner-side { display: flex; align-items: center; gap: 10px; }
        .rank-banner-pos { display: flex; flex-direction: column; align-items: center; justify-content: center; min-width: 52px; height: 52px; border-radius: 12px; background: var(--red-soft); border: 1px solid var(--border-red); }
        .rank-banner-pos b { font-size: 18px; font-weight: 800; color: var(--red); line-height: 1; }
        .rank-banner-pos span { font-size: 9px; color: var(--red); opacity: .8; font-weight: 700; }
        .rank-banner-arrow { margin-left: auto; color: var(--text-3); font-size: 18px; }
        @media (max-width: 560px) {
            .rank-banner { gap: 12px; padding: 14px 16px; }
            .rank-banner-sep { display: none; }
            .rank-banner-arrow { display: none; }
        }

        /* ── Stat cards row ──────────────────────────── */
        .stats-row { display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; margin-bottom: 20px; }

        .stat-c {
            background: var(--panel);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            padding: 18px 20px;
            position: relative;
            overflow: hidden;
            transition: border-color var(--t) var(--ease), transform var(--t) var(--ease);
            text-decoration: none;
            display: block;
        }
        .stat-c::before {
            content: ''; position: absolute; top: 0; left: 0; right: 0; height: 2px;
            background: var(--accent, var(--red));
            opacity: 0; transition: opacity var(--t) var(--ease);
        }
        .stat-c:hover { border-color: var(--border-md); transform: translateY(-2px); }
        .stat-c:hover::before { opacity: 1; }
        .stat-c-top { display: flex; align-items: flex-start; justify-content: space-between; margin-bottom: 14px; }
        .stat-c-icon { width: 36px; height: 36px; border-radius: 9px; display: flex; align-items: center; justify-content: center; font-size: 16px; flex-shrink: 0; }
        .stat-c-val { font-size: 28px; font-weight: 800; line-height: 1; color: var(--text); }
        .stat-c-label { font-size: 11px; font-weight: 600; letter-spacing: .5px; text-transform: uppercase; color: var(--text-2); margin-bottom: 6px; }
        .stat-c-note { font-size: 11px; color: var(--text-3); }
        .stat-c-bar { height: 3px; background: var(--panel-3); border-radius: 999px; overflow: hidden; margin-top: 8px; }
        .stat-c-fill { height: 100%; border-radius: 999px; background: var(--accent, var(--red)); transition: width .6s var(--ease); }
        .stat-c.warn .stat-c-val { color: #ef4444; }
        .stat-c.ok .stat-c-val { color: var(--green); }

        /* ── Main bento grid ─────────────────────────── */
        .bento { display: grid; grid-template-columns: 1fr 1fr 1fr; grid-template-rows: auto; gap: 14px; }

        /* card base */
        .bc {
            background: var(--panel);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            overflow: hidden;
            display: flex; flex-direction: column;
        }
        .bc-head {
            padding: 16px 18px 14px;
            border-bottom: 1px solid var(--border);
            display: flex; align-items: center; justify-content: space-between; gap: 8px;
            flex-shrink: 0;
        }
        .bc-title { font-size: 13px; font-weight: 700; display: flex; align-items: center; gap: 8px; }
        .bc-title i { color: var(--red); font-size: 15px; }
        .bc-body { padding: 16px 18px; flex: 1; }
        .bc-foot { padding: 12px 18px; border-top: 1px solid var(--border); flex-shrink: 0; }

        .bc-link {
            font-size: 11px; font-weight: 600; letter-spacing: .3px;
            color: var(--text-2); text-decoration: none;
            display: inline-flex; align-items: center; gap: 4px;
            transition: color var(--t) var(--ease);
        }
        .bc-link:hover { color: var(--red); }

        /* ── Dia de live ────────────────────────────────────────────────
           Duas colunas: o que vai passar e quem vai aparecer. No celular
           viram duas linhas — a lista de times não cabe ao lado do jogo
           numa tela estreita sem quebrar os dois. */
        /* Tudo em token: o dashboard tem tema claro, e cor cravada não
           acompanha. O vermelho aqui é o --red da marca, não um #ef4444 solto
           — no tema claro o mesmo hex ficava lavado sobre fundo branco. */
        .live-card { border-color: var(--border-red); }

        /* ── Uniformes pra fazer (card do fornecedor) ── */
        .unif-card { border-color: color-mix(in srgb, var(--amber) 28%, transparent); }
        .unif-conta { font-size: 11px; font-weight: 700; color: var(--amber);
                      background: color-mix(in srgb, var(--amber) 12%, transparent);
                      border-radius: 999px; padding: 3px 10px; white-space: nowrap; }
        .unif-lista { display: flex; flex-direction: column; gap: 8px; }
        .unif-row { display: flex; align-items: center; gap: 12px; padding: 10px 12px;
                    background: var(--panel-2); border: 1px solid var(--border);
                    border-radius: var(--radius-sm); }
        .unif-row.e-pendente { border-color: color-mix(in srgb, var(--amber) 25%, transparent); }
        .unif-row.e-aplicado { opacity: .6; }
        .unif-logo { width: 34px; height: 34px; object-fit: contain; flex-shrink: 0; }
        .unif-info { flex: 1; min-width: 0; }
        .unif-time { font-size: 13.5px; font-weight: 700; overflow: hidden;
                     text-overflow: ellipsis; white-space: nowrap; }
        .unif-gm { font-size: 11.5px; color: var(--text-3); overflow: hidden;
                   text-overflow: ellipsis; white-space: nowrap; }
        .unif-btn { border: 0; border-radius: 999px; padding: 7px 14px; cursor: pointer;
                    font-family: var(--font); font-size: 11.5px; font-weight: 700;
                    color: #1a1205; background: var(--amber); white-space: nowrap;
                    transition: filter var(--t) var(--ease); }
        .unif-btn:hover { filter: brightness(1.08); }
        .unif-btn:disabled { opacity: .55; cursor: default; }
        .unif-tag { font-size: 10px; font-weight: 700; letter-spacing: .5px;
                    text-transform: uppercase; padding: 5px 10px; border-radius: 999px;
                    white-space: nowrap; }
        .unif-tag.t-feito { color: var(--blue); background: rgba(59,130,246,.12); }
        .unif-tag.t-aplicado { color: var(--green); background: rgba(34,197,94,.12); }
        .unif-nota { font-size: 11.5px; color: var(--text-3); margin-top: 10px; line-height: 1.5; }
        /* No celular o botão não disputa espaço com o nome do time: desce
           inteiro pra linha de baixo, que é onde o dedo acerta. */
        @media (max-width: 640px) {
            .unif-row { flex-wrap: wrap; }
            .unif-info { flex: 1 1 100%; order: 2; }
            .unif-logo { order: 1; }
            .unif-btn, .unif-tag { order: 3; flex: 1 1 100%; text-align: center; }
        }
        .live-hora {
            font-size: 15px; font-weight: 800; color: var(--red);
            font-variant-numeric: tabular-nums;
        }
        .live-grade { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
        @media (max-width: 640px) { .live-grade { grid-template-columns: 1fr; } }
        .live-bloco {
            background: var(--panel-2); border: 1px solid var(--border);
            border-radius: var(--radius-sm); padding: 12px 14px; min-width: 0;
        }
        .live-rot {
            font-size: 10.5px; font-weight: 800; letter-spacing: .06em;
            text-transform: uppercase; color: var(--text-3); margin-bottom: 7px;
            display: flex; align-items: center; gap: 7px;
        }
        .live-conta {
            font-size: 10px; font-weight: 800; letter-spacing: 0;
            padding: 1px 6px; border-radius: 999px;
            color: var(--amber);
            background: color-mix(in srgb, var(--amber) 12%, transparent);
            border: 1px solid color-mix(in srgb, var(--amber) 28%, transparent);
        }
        .live-copiar {
            margin-left: auto; display: inline-flex; align-items: center; gap: 4px;
            font-size: 10px; font-weight: 800; letter-spacing: .04em;
            text-transform: uppercase; padding: 2px 8px; border-radius: 999px;
            border: 1px solid var(--border); background: var(--panel-3);
            color: var(--text-3); cursor: pointer;
        }
        .live-copiar:hover { border-color: var(--amber); color: var(--amber); }
        .live-copiar.ok { border-color: var(--green); color: var(--green); }
        /* O JOGO É O CARTAZ DO DIA, e ocupa o bloco dele como tal: centrado,
           maior que o resto e com espaço em volta. Ao lado dele fica uma
           lista de oito etiquetas — se os dois tivessem o mesmo tamanho, o
           olho não saberia qual é a manchete. */
        .live-bloco-jogo {
            display: flex; flex-direction: column; align-items: center;
            justify-content: center; text-align: center; gap: 4px;
            padding: 16px 14px;
        }
        /* EMPILHADO SEMPRE, e não só no celular. O bloco é metade do card, e
           "Jacksonville Tritons × Utah Coyotes" não cabe numa linha nem em
           tela grande — deixando quebrar sozinho, o × ficava pendurado no fim
           da primeira linha, colado num time e longe do outro. Empilhado ele
           fica no meio, que é onde um × faz sentido, e o bloco vira cartaz. */
        .live-jogo {
            font-size: 18px; font-weight: 800; line-height: 1.35;
            display: flex; flex-direction: column; align-items: center;
            justify-content: center; gap: 2px; margin-top: 2px;
        }
        .live-lado { display: inline-flex; align-items: center; gap: 9px; min-width: 0; }
        /* O escudo do duelo é bem maior que o dos slots de propósito: é UM
           jogo, e não uma lista de oito — aqui ele é a informação, lá é
           etiqueta. */
        .live-lado img { width: 34px; height: 34px; object-fit: contain; flex: none; }
        .live-lado.vazio { color: var(--text-3); font-weight: 600; font-size: 14px; }
        .live-x { color: var(--text-3); margin: 2px 0; font-weight: 400; font-size: 15px; }
        @media (max-width: 560px) {
            .live-jogo { font-size: 16px; }
            .live-lado img { width: 30px; height: 30px; }
        }
        .live-nota { font-size: 11.5px; color: var(--text-3); }
        .live-times { display: flex; flex-wrap: wrap; gap: 6px; }
        .live-time {
            display: inline-flex; align-items: center; gap: 6px;
            font-size: 11.5px; font-weight: 600; padding: 3px 9px 3px 4px;
            border-radius: 999px; background: var(--panel-3);
            border: 1px solid var(--border); max-width: 100%;
            white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
        }
        .live-time img { width: 20px; height: 20px; object-fit: contain; flex: none; }
        .live-cta {
            display: inline-flex; align-items: center; gap: 6px; margin-top: 9px;
            font-size: 11.5px; font-weight: 700; text-decoration: none;
            color: var(--amber);
        }
        .live-cta:hover { text-decoration: underline; }

        /* ── Queridômetro da liga ── */
        .querido-lista { display: flex; flex-direction: column; gap: 10px; }
        .querido-row {
            display: flex; align-items: center; gap: 14px; flex-wrap: wrap;
            padding: 10px 12px; background: var(--panel-2); border: 1px solid var(--border);
            border-radius: var(--radius-sm);
        }
        .querido-cat {
            flex-shrink: 0; width: 92px; font-size: 12px; font-weight: 800;
            padding: 5px 0; text-align: center; border-radius: 999px;
            display: flex; align-items: center; justify-content: center; gap: 4px;
        }
        .querido-cat i { font-size: 12px; opacity: .65; }
        .querido-cat-mvp { color: var(--green); }
        .querido-cat-mip { color: var(--blue); }
        .querido-cat-air_ball { color: #ef4444; }
        .querido-cat-cobra { color: var(--purple); }
        .querido-cat-planta { color: var(--amber); }
        .querido-top3 { flex: 1; min-width: 0; display: flex; flex-wrap: wrap; gap: 8px; }
        .querido-vazio { font-size: 12px; color: var(--text-3); }
        /* O aviso de quem está de fora da votação desta temporada. */
        .quer-bloq-aviso {
            display: flex; align-items: flex-start; gap: 7px;
            background: rgba(245, 197, 24, .09);
            border: 1px solid rgba(245, 197, 24, .28);
            border-radius: 9px; padding: 9px 11px; margin-bottom: 14px;
        }
        .quer-bloq-aviso i { color: var(--amber); margin-top: 1px; flex-shrink: 0; }
        .querido-chip {
            display: flex; align-items: center; gap: 6px; background: var(--panel-3);
            border: 1px solid var(--border); border-radius: 999px; padding: 4px 10px 4px 4px;
        }
        .querido-chip img { width: 20px; height: 20px; border-radius: 50%; object-fit: cover; flex-shrink: 0; }
        .querido-nome { font-size: 11.5px; font-weight: 600; color: var(--text); white-space: nowrap; }
        .querido-votos {
            font-size: 10.5px; font-weight: 800; color: var(--text-2); background: var(--panel);
            border-radius: 999px; padding: 1px 6px;
        }
        .querido-btn {
            background: none; border: 1px solid var(--border-md); color: var(--text-2);
            font-size: 11px; font-weight: 600; letter-spacing: .3px; border-radius: 999px;
            padding: 5px 12px; cursor: pointer; display: inline-flex; align-items: center; gap: 4px;
            transition: color var(--t) var(--ease), border-color var(--t) var(--ease);
        }
        .querido-btn:hover { color: var(--red); border-color: var(--border-red); }
        a.querido-btn { text-decoration: none; }
        /* Dois botões onde cabia um: em tela estreita eles quebram pra baixo
           em vez de espremer o título do card. */
        .querido-acoes { display: flex; gap: 6px; flex-wrap: wrap; justify-content: flex-end; }

        .quer-overlay { position: fixed; inset: 0; z-index: 5100; background: rgba(0,0,0,.72); backdrop-filter: blur(4px);
            display: flex; align-items: flex-start; justify-content: center; padding: 24px 16px; overflow-y: auto; }
        .quer-box { width: 100%; max-width: 540px; background: var(--panel); border: 1px solid var(--border-md);
            border-radius: var(--radius); padding: 26px 24px; box-shadow: 0 30px 80px -30px rgba(0,0,0,.8); margin: auto; position: relative; }
        .quer-close { position: absolute; top: 14px; right: 14px; width: 30px; height: 30px; border-radius: 50%;
            background: var(--panel-2); border: 1px solid var(--border); color: var(--text-2); cursor: pointer;
            display: flex; align-items: center; justify-content: center; font-size: 14px; }
        .quer-close:hover { color: var(--text); }
        .quer-head { display: flex; align-items: center; gap: 12px; margin-bottom: 6px; }
        .quer-icon { width: 44px; height: 44px; flex-shrink: 0; border-radius: 50%; background: var(--red-soft); color: var(--red);
            display: flex; align-items: center; justify-content: center; font-size: 20px; }
        .quer-box h2 { font-size: 18px; font-weight: 800; margin: 0; }
        .quer-sub { font-size: 13px; color: var(--text-2); line-height: 1.6; margin: 10px 0 18px; }
        .quer-field { display: flex; flex-direction: column; gap: 5px; margin-bottom: 12px; }
        .quer-field label { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .5px; color: var(--text-3); }
        .quer-field select { background: var(--panel-2); border: 1px solid var(--border-md); color: var(--text);
            border-radius: var(--radius-sm); padding: 10px 12px; font-family: var(--font); font-size: 13.5px; width: 100%; }
        .quer-field select:focus { outline: none; border-color: var(--red); }
        .quer-erro { margin-top: 4px; padding: 10px 13px; border-radius: var(--radius-sm); font-size: 12.5px; display: none;
            background: rgba(239,68,68,.10); border: 1px solid rgba(239,68,68,.30); color: #ef4444; }
        .quer-actions { margin-top: 12px; }
        .quer-actions button { width: 100%; padding: 12px 16px; border-radius: var(--radius-sm); background: var(--red); border: none;
            color: #fff; font-family: var(--font); font-size: 14px; font-weight: 700; cursor: pointer; }
        .quer-actions button:disabled { opacity: .6; cursor: not-allowed; }
        .quer-ok { text-align: center; padding: 10px 0 4px; }
        .quer-ok i { font-size: 34px; color: var(--green); margin-bottom: 10px; display: block; }


        /* ── Watchlist (De olho em...) ───────────────── */
        .watch-row { display: flex; align-items: center; gap: 10px; padding: 8px 0; border-bottom: 1px solid var(--border); text-decoration: none; color: var(--text); transition: background var(--t) var(--ease); }
        .watch-row:last-child { border-bottom: none; }
        .watch-row:hover { background: var(--panel-2); }
        .watch-photo { width: 34px; height: 34px; border-radius: 50%; object-fit: cover; border: 1px solid var(--border-md); background: var(--panel-3); flex-shrink: 0; }
        .watch-name { font-size: 13px; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .watch-meta { font-size: 11px; color: var(--text-2); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .watch-ovr { font-family: 'Oswald', 'Montserrat', sans-serif; font-size: 16px; font-weight: 700; color: var(--red); flex-shrink: 0; }

        /* ── Starters card (full width) ──────────────── */
        .span-3 { grid-column: span 3; }
        .span-2 { grid-column: span 2; }

        /* ── Edital: card de linha inteira ──
           Numa coluna só ele ficava alto e deixava dois terços da fileira em
           branco, porque o conteúdo é uma frase e um botão. Ocupando a linha,
           o texto e o botão ficam lado a lado e a altura cai pra de uma
           faixa. O `wrap` é quem cuida do celular: quando os dois não cabem
           mais na mesma linha, o botão desce e vira largura cheia, sem media
           query. */
        .edital-corpo {
            display: flex; align-items: center; justify-content: space-between;
            gap: 18px; flex-wrap: wrap;
        }
        .edital-texto { flex: 1 1 320px; min-width: 0; }
        .edital-texto p { font-size: 12px; color: var(--text-3); line-height: 1.55; margin: 0; }
        .edital-arquivo {
            display: block; font-size: 11px; color: var(--text-3);
            opacity: .7; margin-top: 6px; word-break: break-all;
        }
        .edital-botao {
            display: inline-flex; align-items: center; justify-content: center;
            gap: 6px; text-decoration: none; flex-shrink: 0; white-space: nowrap;
        }
        @media (max-width: 640px) {
            .edital-botao { width: 100%; }
        }

        /* ── A régua de pontos ──
           Colunas que se acomodam sozinhas: são três blocos, quatro na ELITE,
           e no celular eles viram uma coluna só sem media query nenhuma. */
        .pt-regua { display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 14px 18px; }
        .pt-grupo { min-width: 0; }
        .pt-grupo-tit { font-size: 10px; font-weight: 800; letter-spacing: .8px; text-transform: uppercase;
            color: var(--red); margin-bottom: 6px; }
        .pt-linha { display: flex; align-items: baseline; justify-content: space-between; gap: 10px;
            font-size: 12px; color: var(--text-2); padding: 3px 0; }
        .pt-linha + .pt-linha { border-top: 1px solid var(--border); }
        .pt-linha span { min-width: 0; }
        .pt-linha b { flex: none; font-weight: 800; color: var(--text); font-variant-numeric: tabular-nums; }
        .pt-nota { margin-top: 12px; padding-top: 10px; border-top: 1px solid var(--border);
            font-size: 11px; line-height: 1.5; color: var(--text-3); }

        .starters-grid { display: flex; gap: 12px; flex-wrap: wrap; }
        .starter-chip {
            background: var(--panel-2);
            border: 1px solid var(--border);
            border-radius: var(--radius-sm);
            padding: 12px 14px;
            display: flex; align-items: center; gap: 12px;
            flex: 1; min-width: 160px;
            transition: border-color var(--t) var(--ease);
        }
        .starter-chip:hover { border-color: var(--border-red); }
        .starter-photo { width: 44px; height: 44px; border-radius: 50%; object-fit: cover; border: 2px solid var(--border-md); background: var(--panel-3); flex-shrink: 0; }
        .starter-pos { display: inline-flex; align-items: center; justify-content: center; width: 24px; height: 18px; border-radius: 4px; background: var(--red-soft); color: var(--red); font-size: 9px; font-weight: 800; letter-spacing: .3px; text-transform: uppercase; }
        .starter-name { font-size: 13px; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .starter-ovr { font-size: 12px; color: var(--text-2); }

        /* ── Ranking list ────────────────────────────── */
        .rank-row {
            display: flex; align-items: center; gap: 10px;
            padding: 10px 0;
            border-bottom: 1px solid var(--border);
            transition: all var(--t) var(--ease);
        }
        .rank-row:last-child { border-bottom: none; }
        .rank-row:hover { transform: translateX(3px); }
        .rank-num { width: 22px; font-size: 12px; font-weight: 800; color: var(--text-3); text-align: center; flex-shrink: 0; }
        .rank-num.gold { color: #f59e0b; }
        .rank-num.silver { color: #94a3b8; }
        .rank-num.bronze { color: #cd7c4a; }
        .rank-logo { width: 28px; height: 28px; border-radius: 7px; object-fit: cover; border: 1px solid var(--border-md); flex-shrink: 0; }
        .rank-name { flex: 1; min-width: 0; }
        .rank-team { font-size: 12px; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .rank-owner { font-size: 11px; color: var(--text-2); }
        .rank-pts { font-size: 14px; font-weight: 800; color: var(--red); }
        .rank-pts-label { font-size: 10px; color: var(--text-3); }
        .rank-row.me { background: var(--red-soft); border-radius: 8px; padding: 10px 8px; margin: 0 -8px; border-bottom: none; }

        /* ── Rumor card ──────────────────────────────── */
        .rumor-bubble {
            background: var(--panel-2);
            border: 1px solid var(--border);
            border-radius: 14px 14px 14px 4px;
            padding: 14px 16px;
            font-size: 13px; line-height: 1.55; color: var(--text);
        }
        .rumor-meta { display: flex; align-items: center; gap: 8px; margin-bottom: 12px; }
        .rumor-avatar { width: 32px; height: 32px; border-radius: 50%; object-fit: cover; border: 1px solid var(--border-md); flex-shrink: 0; }
        .rumor-team { font-size: 13px; font-weight: 600; }
        .rumor-gm { font-size: 11px; color: var(--text-2); }
        .rumor-date { margin-top: 10px; font-size: 11px; color: var(--text-3); display: flex; align-items: center; gap: 4px; }

        /* ── Trade card ──────────────────────────────── */
        .trade-teams { display: flex; align-items: center; gap: 8px; margin-bottom: 14px; }
        .trade-team { flex: 1; text-align: center; }
        .trade-team img { width: 42px; height: 42px; border-radius: 50%; object-fit: cover; border: 2px solid var(--border-md); display: block; margin: 0 auto 4px; }
        .trade-team-name { font-size: 11px; font-weight: 600; color: var(--text); }
        .trade-arrow { font-size: 18px; color: var(--red); flex-shrink: 0; }
        .trade-cols { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
        .trade-col { background: var(--panel-2); border: 1px solid var(--border); border-radius: 9px; padding: 10px 12px; }
        .trade-col-label { font-size: 10px; font-weight: 700; letter-spacing: .5px; text-transform: uppercase; color: var(--text-3); margin-bottom: 8px; }
        .trade-item { display: flex; align-items: center; gap: 6px; font-size: 11px; color: var(--text-2); margin-bottom: 6px; }
        .trade-item i { color: var(--red); font-size: 11px; flex-shrink: 0; }
        .trade-item strong { color: var(--text); }
        .trade-date { font-size: 11px; color: var(--text-3); text-align: center; margin-top: 10px; }

        /* ── League info card ────────────────────────── */
        .league-logo-img { width: 64px; height: 64px; object-fit: contain; display: block; margin: 0 auto 10px; }
        .league-stat-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-top: 12px; }
        .league-stat { background: var(--panel-2); border: 1px solid var(--border); border-radius: 9px; padding: 10px 12px; }
        .league-stat-label { font-size: 10px; font-weight: 600; letter-spacing: .5px; text-transform: uppercase; color: var(--text-3); margin-bottom: 4px; }
        .league-stat-val { font-size: 15px; font-weight: 700; color: var(--text); }

        /* ── Winners card ────────────────────────────── */
        .winner-row {
            display: flex; align-items: center; gap: 10px;
            padding: 10px 12px; border-radius: 9px;
            background: var(--panel-2); border: 1px solid var(--border);
            margin-bottom: 8px;
            transition: all var(--t) var(--ease);
        }
        .winner-row:last-child { margin-bottom: 0; }
        .winner-row:hover { transform: scale(1.01); }
        .winner-row.gold { border-color: rgba(245,158,11,.3); background: rgba(245,158,11,.06); }
        .winner-row.silver { border-color: rgba(148,163,184,.3); }
        .winner-row.mvp { border-color: var(--border-red); background: var(--red-soft); }
        .winner-icon { font-size: 18px; flex-shrink: 0; }
        .winner-logo { width: 32px; height: 32px; border-radius: 50%; object-fit: cover; border: 1px solid var(--border-md); flex-shrink: 0; }
        .winner-title { font-size: 10px; font-weight: 700; letter-spacing: .5px; text-transform: uppercase; color: var(--text-3); }
        .winner-name { font-size: 12px; font-weight: 600; color: var(--text); }
        .winner-owner { font-size: 11px; color: var(--text-2); }

        /* ── Quick actions ───────────────────────────── */
        .quick-grid { display: grid; grid-template-columns: repeat(6, 1fr); gap: 8px; }
        .quick-btn {
            background: var(--panel-2);
            border: 1px solid var(--border);
            border-radius: var(--radius-sm);
            padding: 14px 12px;
            text-align: center; cursor: pointer;
            text-decoration: none; color: var(--text);
            transition: all var(--t) var(--ease);
            display: block;
        }
        .quick-btn:hover { border-color: var(--border-red); background: var(--red-soft); color: var(--text); transform: translateY(-2px); }
        .quick-btn i { font-size: 20px; color: var(--red); display: block; margin-bottom: 6px; }
        .quick-btn-label { font-size: 11px; font-weight: 600; }

        /* ── Empty states ────────────────────────────── */
        .empty { padding: 24px 16px; text-align: center; color: var(--text-3); }
        .empty i { font-size: 28px; display: block; margin-bottom: 8px; }
        .empty p { font-size: 12px; }

        /* ── Footer strip ────────────────────────────── */
        .footer-strip {
            margin: 0 32px 32px;
            background: var(--panel);
            border: 1px solid var(--border);
            border-radius: var(--radius-sm);
            padding: 12px 18px;
            display: flex; gap: 20px; flex-wrap: wrap; align-items: center;
        }
        .footer-item { font-size: 12px; color: var(--text-2); }
        .footer-item strong { color: var(--text); font-weight: 600; }

        /* ── Animations ──────────────────────────────── */
        @keyframes fadeUp {
            from { opacity: 0; transform: translateY(12px); }
            to   { opacity: 1; transform: translateY(0); }
        }
        .stat-c, .bc { animation: fadeUp .4s var(--ease) both; }

        /* ── Responsive ──────────────────────────────── */
        @media (max-width: 1100px) {
            .stats-row { grid-template-columns: repeat(2, 1fr); }
            .bento { grid-template-columns: 1fr 1fr; }
            .span-3 { grid-column: span 2; }
        }
        @media (max-width: 992px) {
            :root { --sidebar-w: 0px; }
            .sidebar { transform: translateX(-260px); }
            .sidebar.open { transform: translateX(0); }
            .main { margin-left: 0; width: 100%; padding-top: 54px; }
            .topbar { display: flex; }
            .dash-hero, .deadline-banner, .draft-banner, .content, .footer-strip { padding-left: 16px; padding-right: 16px; }
            .footer-strip { margin-left: 16px; margin-right: 16px; }
            .bento { grid-template-columns: 1fr; }
            .span-2, .span-3 { grid-column: span 1; }
            .stats-row { grid-template-columns: 1fr 1fr; }
            .quick-grid { grid-template-columns: repeat(3, 1fr); }
            .dash-hero { padding-top: 18px; }
            /* Queridômetro: em tela estreita o nome não cabe do lado do rótulo
               da categoria, então empilha — rótulo em cima, GMs embaixo. */
            .querido-row { flex-direction: column; align-items: stretch; gap: 8px; }
            .querido-cat { width: auto; justify-content: flex-start; padding: 0; }
            .querido-top3 { width: 100%; }
            .querido-chip { flex: 1 1 auto; min-width: 0; }
            .querido-nome { overflow: hidden; text-overflow: ellipsis; }
        }
        @media (max-width: 480px) {
            .stats-row { grid-template-columns: 1fr 1fr; }
            .starters-grid { gap: 8px; }
            .starter-chip { min-width: calc(50% - 4px); }
        }

        /* Override bootstrap conflicts */
        .badge { font-family: var(--font); }
        a { color: inherit; }

        @media (prefers-reduced-motion: reduce) { *, *::before, *::after { animation-duration: 0.01ms !important; animation-delay: 0ms !important; animation-iteration-count: 1 !important; transition-duration: 0.01ms !important; transition-delay: 0ms !important; scroll-behavior: auto !important; } }
    <?php include __DIR__ . '/includes/accent-color.php'; ?>
    </style>
</head>
<body>
<div class="app">

    <!-- ══════════════════════════════════════════════
         SIDEBAR
    ══════════════════════════════════════════════ -->
    <?php include __DIR__ . '/includes/sidebar.php'; ?>

    <!-- Overlay mobile -->
    <div class="sb-overlay" id="sbOverlay"></div>

    <!-- Topbar mobile -->
    <header class="topbar">
        <button class="menu-btn" id="menuBtn"><i class="bi bi-list"></i></button>
        <div class="topbar-title">FBA <em>Manager</em></div>
        <?php if ($currentSeason): ?>
        <span style="font-size:11px;font-weight:700;color:var(--red)"><?= $seasonDisplayYear ?></span>
        <?php endif; ?>
    </header>

    <!-- ══════════════════════════════════════════════
         MAIN
    ══════════════════════════════════════════════ -->
    <main class="main">

        <!-- Hero header -->
        <div class="dash-hero">
            <!-- A logo da liga mora aqui desde que o card "Liga" saiu. Ao lado
                 do nome e nao acima dele: o cabecalho ja diz a liga por escrito
                 no olho-de-boi, e a logo confirma sem repetir. -->
            <div class="dash-ident">
                <img src="/img/logo-<?= strtolower($user['league']) ?>.png"
                     alt="<?= htmlspecialchars($user['league']) ?>"
                     class="dash-liga-logo"
                     onerror="this.style.display='none'">
                <div>
                    <div class="dash-eyebrow">Dashboard · <?= htmlspecialchars($user['league']) ?></div>
                    <h1 class="dash-title">Bem-vindo, <?= htmlspecialchars(explode(' ', $user['name'])[0]) ?> 👋</h1>
                    <p class="dash-sub"><?= htmlspecialchars($team['city'] . ' ' . $team['name']) ?></p>
                </div>
            </div>
            <div class="hero-badges">
                <span class="hbadge green">
                    <i class="bi bi-star-fill" style="font-size:10px"></i>
                    <?= (int)($team['ranking_points'] ?? 0) ?> pts
                </span>
                <span class="hbadge amber">
                    <i class="bi bi-coin" style="font-size:10px"></i>
                    <?= (int)($team['moedas'] ?? 0) ?> moedas
                </span>
                <button id="copyTeamBtn" class="hbadge" style="cursor:pointer;background:var(--panel-2);border-color:var(--border-md)">
                    <i class="bi bi-clipboard-check" style="font-size:10px"></i> Copiar time
                </button>
            </div>
        </div>


        <!-- Draft live banner -->
        <?php if ($activeDraft && $currentDraftPick): ?>
        <div class="draft-banner">
            <div class="draft-banner-left">
                <img class="draft-banner-avatar"
                     src="<?= htmlspecialchars($currentDraftPick['photo_url'] ?? '/img/default-team.png') ?>"
                     alt="" onerror="this.src='/img/default-team.png'">
                <div>
                    <div style="margin-bottom:4px"><span class="draft-badge"><i class="bi bi-broadcast-pin"></i> Draft ao vivo</span></div>
                    <div class="draft-banner-title"><?= htmlspecialchars($currentDraftPick['city'] . ' ' . $currentDraftPick['team_name']) ?> está na vez</div>
                    <div class="draft-banner-sub">
                        <?php if ($currentDraftOverallNumber): ?>Pick #<?= $currentDraftOverallNumber ?> · <?php endif; ?>
                        R<?= (int)$currentDraftPick['round'] ?> · Pick <?= (int)$currentDraftPick['pick_position'] ?> · <?= $remainingDraftPicks ?> restantes
                    </div>
                </div>
            </div>
            <?php if ($activeInitDraftSession && !empty($activeInitDraftSession['access_token'])): ?>
            <a href="/initdraftselecao.php?token=<?= htmlspecialchars($activeInitDraftSession['access_token']) ?>"
               style="padding:8px 14px;border-radius:8px;background:rgba(59,130,246,.15);border:1px solid rgba(59,130,246,.3);color:#93c5fd;font-size:12px;font-weight:600;text-decoration:none;display:inline-flex;align-items:center;gap:6px">
                <i class="bi bi-trophy"></i> Sala do Draft
            </a>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <!-- ── Content ── -->
        <div class="content">

            <!-- Retrospectiva do ano (em teste, só o dono vê).
                 Fica acima do "Precisa de você" porque é sazonal: é o card que
                 a pessoa quer ver UMA vez, agora, e isso só funciona se ele for
                 a primeira coisa na tela. Quando o ano virar, ele sai daqui. -->
            <?php if ($retroLiberado): ?>
            <div class="retro-banner">
                <div class="retro-banner-txt">
                    <span class="retro-banner-tag"><i>FBA <?= date('Y') ?></i></span>
                    <h3>A sua retrospectiva do ano está pronta</h3>
                    <p>Tudo o que você fez na FBA em <?= date('Y') ?>: temporadas, trocas, títulos,
                       elenco, moedas e cada hora que você passou no menu Games.</p>
                </div>
                <button type="button" class="retro-banner-bt" id="retroAbrir">
                    <i class="bi bi-play-circle-fill"></i> Veja sua retrospectiva
                </button>
            </div>
            <?php endif; ?>

            <!-- Precisa de você: tudo que tem prazo ou trava alguma coisa,
                 reunido num lugar só. Vem antes de qualquer outra coisa.
                 Aparece mesmo sem pendência: sem isso a pessoa que está em dia
                 nunca descobre que o painel existe, e fica sem a confirmação
                 de que não há nada esperando por ela. -->
            <?php if ($team): ?>
            <div class="pend-bloco">
                <div class="pend-titulo">
                    <i class="bi bi-bell-fill"></i> Precisa de você
                    <?php if (!empty($pendencias)): ?>
                    <span class="pend-contador"><?= count($pendencias) ?></span>
                    <?php endif; ?>
                </div>
                <?php if (empty($pendencias)): ?>
                <div class="pend-vazio">
                    <i class="bi bi-check-circle-fill"></i>
                    <div>
                        <b>Tudo em dia</b>
                        <span>Nenhuma proposta esperando, nenhum prazo correndo e nada travado no seu time.</span>
                    </div>
                </div>
                <?php else: ?>
                <div class="pend-lista">
                    <?php foreach ($pendencias as $p): ?>
                    <a class="pend-item <?= htmlspecialchars($p['urgencia']) ?>" href="<?= htmlspecialchars($p['url']) ?>">
                        <div class="pend-ico"><i class="bi <?= htmlspecialchars($p['icone']) ?>"></i></div>
                        <div class="pend-txt">
                            <div class="pend-item-titulo"><?= htmlspecialchars($p['titulo']) ?></div>
                            <?php if (!empty($p['detalhe'])): ?>
                            <div class="pend-item-sub"><?= htmlspecialchars($p['detalhe']) ?></div>
                            <?php endif; ?>
                        </div>
                        <?php if (!empty($p['prazo'])): ?>
                        <span class="pend-prazo"><i class="bi bi-clock"></i><?= htmlspecialchars($p['prazo']) ?></span>
                        <?php endif; ?>
                        <i class="bi bi-chevron-right pend-seta"></i>
                    </a>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <!-- Atalhos -->
            <?php if ($dashboardShortcuts): ?>
            <div class="shortcuts-row">
                <?php foreach ($dashboardShortcuts as $sc): ?>
                <a href="<?= htmlspecialchars($sc['href']) ?>" class="shortcut-tile">
                    <div class="shortcut-tile-icon"><i class="bi <?= htmlspecialchars($sc['icon']) ?>"></i></div>
                    <span><?= htmlspecialchars($sc['label']) ?></span>
                </a>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <!-- Posição na liga -->
            <?php if ($leagueRank && $leagueTeamCount): ?>
            <a href="/rankings.php" class="rank-banner">
                <div class="rank-banner-main">
                    <div class="rank-banner-num"><?= $leagueRank ?>º</div>
                    <div>
                        <div class="rank-banner-label">Sua posição na liga <?= htmlspecialchars($team['league']) ?></div>
                        <div class="rank-banner-sub"><?= (int)($team['ranking_points'] ?? 0) ?> pts · de <?= $leagueTeamCount ?> times</div>
                    </div>
                </div>
                <?php if ($lastSeasonPos): ?>
                <div class="rank-banner-sep"></div>
                <div class="rank-banner-side">
                    <div class="rank-banner-pos">
                        <b><?= (int)$lastSeasonPos['position'] ?>º</b>
                        <?php if (!empty($lastSeasonPos['conference'])): ?><span><?= $lastSeasonPos['conference'] === 'LESTE' ? 'LESTE' : 'OESTE' ?></span><?php endif; ?>
                    </div>
                    <div>
                        <div class="rank-banner-label">Última temporada registrada</div>
                        <div class="rank-banner-sub"><?= $lastSeasonPos['year'] ? htmlspecialchars((string)$lastSeasonPos['year']) : '' ?> · classificação final</div>
                    </div>
                </div>
                <?php endif; ?>
                <i class="bi bi-chevron-right rank-banner-arrow"></i>
            </a>
            <?php endif; ?>

            <!-- Stat cards -->
            <div class="stats-row">
                <a href="/my-roster.php" class="stat-c <?= $playersOutOfRange ? 'warn' : '' ?>"
                   style="--accent:<?= $playersOutOfRange ? '#ef4444' : 'var(--red)' ?>; animation-delay:.05s">
                    <div class="stat-c-top">
                        <div>
                            <div class="stat-c-label">Jogadores</div>
                            <div class="stat-c-val"><?= $totalPlayers ?></div>
                        </div>
                        <div class="stat-c-icon" style="background:color-mix(in srgb, var(--red) 10%, transparent)">
                            <i class="bi bi-people-fill" style="color:var(--red)"></i>
                        </div>
                    </div>
                    <div class="stat-c-note">Min <?= $minPlayers ?> · Max <?= $maxPlayers ?></div>
                    <div class="stat-c-bar"><div class="stat-c-fill" style="width:<?= $playersPct ?>%"></div></div>
                </a>

                <?php if ($salaryCapMode && $salCap):
                    $salColor = $salCap['status'] === 'over_the_cap' ? '#ef4444' : ($salCap['status'] === 'abaixo_do_piso' ? 'var(--amber)' : 'var(--green)');
                    $salStatusTxt = $salCap['status'] === 'over_the_cap' ? 'Acima do teto' : ($salCap['status'] === 'abaixo_do_piso' ? 'Abaixo do piso' : 'Dentro do cap');
                    $salPct = $salCap['cap_max'] > 0 ? min(100, round($salCap['payroll'] / $salCap['cap_max'] * 100)) : 0;
                ?>
                <a href="/cap.php" class="stat-c" style="--accent:<?= $salColor ?>;animation-delay:.1s;text-decoration:none">
                    <div class="stat-c-top">
                        <div>
                            <div class="stat-c-label">Salary Cap</div>
                            <div class="stat-c-val" style="color:<?= $salColor ?>"><?= (int)$salCap['payroll'] ?>M</div>
                        </div>
                        <div class="stat-c-icon" style="background:color-mix(in srgb, <?= $salColor ?> 12%, transparent)">
                            <i class="bi bi-cash-stack" style="color:<?= $salColor ?>"></i>
                        </div>
                    </div>
                    <div class="stat-c-note">Folha <?= (int)$salCap['payroll'] ?>M / <?= (int)$salCap['cap_max'] ?>M · <?= $salStatusTxt ?></div>
                    <div class="stat-c-bar"><div class="stat-c-fill" style="width:<?= $salPct ?>%;background:<?= $salColor ?>"></div></div>
                </a>
                <?php else: ?>
                <div class="stat-c <?= $capOk ? 'ok' : 'warn' ?>"
                     style="--accent:<?= $capOk ? 'var(--green)' : '#ef4444' ?>; animation-delay:.1s">
                    <div class="stat-c-top">
                        <div>
                            <div class="stat-c-label">CAP Top <?= CAP_TOP_N ?></div>
                            <div class="stat-c-val" style="color:<?= $capOk ? 'var(--green)' : '#ef4444' ?>"><?= $teamCap ?></div>
                        </div>
                        <div class="stat-c-icon" style="background:<?= $capOk ? 'rgba(34,197,94,.10)' : 'rgba(239,68,68,.10)' ?>">
                            <i class="bi bi-cash-stack" style="color:<?= $capOk ? 'var(--green)' : '#ef4444' ?>"></i>
                        </div>
                    </div>
                    <div class="stat-c-note">Faixa: <?= $capMin ?> – <?= $capMax ?></div>
                    <div class="stat-c-bar"><div class="stat-c-fill" style="width:<?= $capPct ?>%"></div></div>
                </div>
                <?php endif; ?>

                <a href="/picks.php" class="stat-c" style="--accent:var(--green);animation-delay:.15s">
                    <div class="stat-c-top">
                        <div>
                            <div class="stat-c-label">Picks 1ª Rodada</div>
                            <div class="stat-c-val"><?= $firstRoundPicksCount ?></div>
                        </div>
                        <div class="stat-c-icon" style="background:rgba(34,197,94,.10)">
                            <i class="bi bi-calendar-check-fill" style="color:var(--green)"></i>
                        </div>
                    </div>
                    <div class="stat-c-note"><?= $copySeasonYear ?> em diante</div>
                    <div class="stat-c-bar"><div class="stat-c-fill" style="width:<?= min(100, $firstRoundPicksCount * 20) ?>%"></div></div>
                </a>

                <a href="/trades.php" class="stat-c" style="--accent:var(--blue);animation-delay:.2s">
                    <div class="stat-c-top">
                        <div>
                            <div class="stat-c-label">Trades</div>
                            <div class="stat-c-val"><?= $tradesCount ?><span style="font-size:16px;color:var(--text-3);font-weight:400">/<?= $maxTrades ?></span></div>
                        </div>
                        <div class="stat-c-icon" style="background:rgba(59,130,246,.10)">
                            <i class="bi bi-arrow-left-right" style="color:var(--blue)"></i>
                        </div>
                    </div>
                    <div class="stat-c-note"><?= $tradesEnabled ? 'Trocas ativas' : '<span style="color:#ef4444">Bloqueadas</span>' ?></div>
                    <div class="stat-c-bar"><div class="stat-c-fill" style="width:<?= $tradesPct ?>%"></div></div>
                </a>
            </div>

            <!-- Bento grid -->
            <div class="bento">

                <?php if ($liveHoje): ?>
                <!-- ── Dia de live ── -->
                <div class="bc span-3 live-card" style="animation-delay:.20s">
                    <div class="bc-head">
                        <div class="bc-title">
                            <i class="bi bi-broadcast" style="color:var(--red)"></i>
                            Hoje tem live da <?= htmlspecialchars($liveHoje['liga']) ?>
                        </div>
                        <span class="live-hora"><?= htmlspecialchars($liveHoje['hora']) ?></span>
                    </div>
                    <div class="bc-body">
                        <div class="live-grade">
                            <div class="live-bloco live-bloco-jogo">
                                <div class="live-rot">Jogo da semana</div>
                                <?php if ($liveHoje['duelo']): ?>
                                    <div class="live-jogo">
                                        <?php foreach ($liveHoje['duelo'] as $i => $d): ?>
                                            <?php if ($i > 0): ?><span class="live-x">×</span><?php endif; ?>
                                            <span class="live-lado">
                                                <img src="<?= htmlspecialchars(getTeamPhoto($d['logo'])) ?>" alt=""
                                                     onerror="this.src='/img/default-team.png'">
                                                <?= htmlspecialchars($d['nome']) ?>
                                            </span>
                                        <?php endforeach; ?>
                                        <?php if (count($liveHoje['duelo']) === 1): ?>
                                            <span class="live-x">×</span>
                                            <span class="live-lado vazio">vaga aberta</span>
                                        <?php endif; ?>
                                    </div>
                                    <?php if (!$liveHoje['fechado']): ?>
                                        <div class="live-nota">leilão ainda aberto — pode mudar</div>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <div class="live-nota">ninguém deu lance nesta semana</div>
                                <?php endif; ?>
                            </div>

                            <div class="live-bloco">
                                <div class="live-rot">
                                    Na tela
                                    <span class="live-conta"><?= count($liveHoje['slots']) ?>/<?= (int)$liveHoje['total'] ?></span>
                                    <?php if ($liveHoje['slots']): ?>
                                    <button type="button" class="live-copiar"
                                            data-copiar="<?= htmlspecialchars(slotsTelaTextoCopiar($liveHoje['slots'])) ?>"
                                            title="Copiar a lista dos times">
                                        <i class="bi bi-clipboard"></i> copiar
                                    </button>
                                    <?php endif; ?>
                                </div>
                                <?php if ($liveHoje['slots']): ?>
                                    <div class="live-times">
                                        <?php foreach ($liveHoje['slots'] as $s): ?>
                                        <span class="live-time" title="<?= htmlspecialchars(trim(($s['time_cidade'] ?? '') . ' ' . ($s['time_nome'] ?? ''))) ?>">
                                            <img src="<?= htmlspecialchars(getTeamPhoto($s['logo'] ?? null)) ?>" alt=""
                                                 onerror="this.src='/img/default-team.png'">
                                            <?= htmlspecialchars((string)($s['time_nome'] ?? '')) ?>
                                        </span>
                                        <?php endforeach; ?>
                                    </div>
                                <?php else: ?>
                                    <div class="live-nota">
                                        <?php if ($liveHoje['venda'] === 'cedo'): ?>
                                            <span id="liveEspera" data-faltam="<?= (int)$liveHoje['faltam'] ?>">
                                                os slots abrem às <?= htmlspecialchars($liveHoje['abre']) ?>
                                            </span>
                                        <?php else: ?>
                                            nenhum slot comprado
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                                <?php if ($liveHoje['venda'] === 'live_passada'): ?>
                                    <!-- Convidar quem está de fora pelo rodízio é pior que não
                                         convidar: ele clica, atravessa duas telas e leva a recusa. -->
                                    <div class="live-cta" style="cursor:default;color:var(--text-3)">
                                        <i class="bi bi-arrow-repeat"></i>
                                        Você esteve na tela na live passada — o rodízio é semana sim, semana não
                                    </div>
                                <?php elseif ($liveHoje['restam'] > 0 && $liveHoje['venda'] !== 'comecou'): ?>
                                    <a class="live-cta" href="/games.php?aba=loja">
                                        <i class="bi bi-tv"></i>
                                        <?= $liveHoje['venda'] === 'cedo'
                                              ? 'Ver o slot de tela'
                                              : 'Pegar um slot — ' . (int)$liveHoje['restam'] . ' livre' . ($liveHoje['restam'] > 1 ? 's' : '') ?>
                                    </a>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
                <?php endif; ?>


                <?php if ($uniFornecedor): ?>
                <!-- ── Uniformes pra fazer (só pra quem produz) ── -->
                <div class="bc span-3 unif-card" id="uniformes-fornecedor" style="animation-delay:.18s">
                    <div class="bc-head">
                        <div class="bc-title">
                            <i class="bi bi-palette-fill" style="color:var(--amber)"></i>
                            Uniformes pra você fazer
                        </div>
                        <?php if ($uniPendentes > 0): ?>
                        <span class="unif-conta"><?= $uniPendentes ?> na fila</span>
                        <?php endif; ?>
                    </div>
                    <div class="bc-body">
                        <div class="unif-lista">
                            <?php foreach ($uniFornecedor as $u):
                                $quando = tempoRelativoCurto($u['comprado_em']);
                                /* tempoRelativoCurto vira DATA depois de uma semana ("20/10"),
                                   e "pedido há 20/10" não é português. */
                                $comoFoi = $quando === '' ? ''
                                         : (str_contains($quando, '/') ? ' · pedido em ' . $quando
                                                                       : ' · pedido há ' . $quando);
                                $linha = trim(($u['gm'] ?? '') . ($u['liga'] !== '' ? ' · ' . $u['liga'] : '') . $comoFoi);
                            ?>
                            <div class="unif-row e-<?= $u['situacao'] ?>" data-pedido="<?= (int)$u['id'] ?>">
                                <img class="unif-logo" src="<?= htmlspecialchars(getTeamPhoto($u['logo'])) ?>"
                                     alt="" onerror="this.src='/img/default-team.png'">
                                <div class="unif-info">
                                    <div class="unif-time"><?= htmlspecialchars($u['time'] !== '' ? $u['time'] : $u['gm']) ?></div>
                                    <div class="unif-gm"><?= htmlspecialchars($linha) ?></div>
                                </div>
                                <?php if ($u['situacao'] === 'pendente'): ?>
                                <button type="button" class="unif-btn"
                                        data-time="<?= htmlspecialchars($u['time'] !== '' ? $u['time'] : $u['gm']) ?>">
                                    Confirmar que fiz
                                </button>
                                <?php elseif ($u['situacao'] === 'feito'): ?>
                                <span class="unif-tag t-feito">feito · aguarda a liga</span>
                                <?php else: ?>
                                <span class="unif-tag t-aplicado">aplicado</span>
                                <?php endif; ?>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="unif-nota">
                            <?php if ($uniPendentes > 0): ?>
                            Combine o desenho com o GM e, quando entregar, confirme aqui — o GM é avisado
                            na hora e a organização aplica no site.
                            <?php else: ?>
                            Nada na fila. Quando alguém comprar uma City Edition com você, aparece aqui e
                            você recebe um aviso.
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <script>
                /* Um handler no card inteiro, e não um por botão: a lista é
                   redesenhada depois de cada confirmação, e listener preso em
                   botão morreria junto com o botão trocado. */
                document.getElementById('uniformes-fornecedor')?.addEventListener('click', async (ev) => {
                    const btn = ev.target.closest('.unif-btn');
                    if (!btn || btn.disabled) return;
                    const row = btn.closest('.unif-row');
                    const id = parseInt(row?.dataset.pedido || '0', 10);
                    if (!id) return;

                    const ok = await confirmarSite(
                        'Confirmar que o uniforme do ' + (btn.dataset.time || 'time') + ' está feito?' +
                        ' O GM vai ser avisado de que ficou pronto.',
                        { titulo: 'Uniforme feito', confirmar: 'Sim, está feito' }
                    );
                    if (!ok) return;

                    btn.disabled = true;
                    const antes = btn.textContent;
                    btn.textContent = 'Salvando…';
                    try {
                        const r = await fetch('/api/uniforme-feito.php', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({ id })
                        });
                        const j = await r.json();
                        if (!j.success) throw new Error(j.error || 'Não deu pra marcar.');
                        /* Troca só a linha: recarregar a página inteira pra mudar um
                           selo tira o fornecedor do lugar onde ele estava lendo. */
                        row.classList.remove('e-pendente');
                        row.classList.add('e-feito');
                        btn.outerHTML = '<span class="unif-tag t-feito">feito · aguarda a liga</span>';
                        const conta = document.querySelector('#uniformes-fornecedor .unif-conta');
                        if (conta) {
                            const n = Math.max(0, parseInt(conta.textContent, 10) - 1);
                            if (n > 0) conta.textContent = n + ' na fila'; else conta.remove();
                        }
                        avisarSite('Marcado como feito. O GM foi avisado.', 'ok', 'Pronto');
                    } catch (e) {
                        btn.disabled = false;
                        btn.textContent = antes;
                        avisarSite(e.message || 'Não deu pra marcar agora.', 'erro', 'Erro');
                    }
                });
                </script>
                <?php endif; ?>


                <?php if ($team && $queridoLeague !== ''): ?>
                <!-- ── Queridômetro da liga ── -->
                <div class="bc span-3" style="animation-delay:.25s">
                    <div class="bc-head">
                        <div class="bc-title"><i class="bi bi-emoji-heart-eyes-fill"></i> Queridômetro da <?= htmlspecialchars($queridoLeague) ?></div>
                        <div class="querido-acoes">
                            <?php /* A tier list mora aqui porque é a mesma pergunta do
                                     queridômetro — "o que você acha de quem?" —, só que
                                     sobre times em vez de pessoas. É pública e não pede
                                     login, mas quem chega por este card já está logado. */ ?>
                            <a class="querido-btn" href="/tierlist.php">
                                Tier list <i class="bi bi-bar-chart-steps"></i>
                            </a>
                            <button type="button" class="querido-btn" onclick="queridoAbrirModal()">
                                <?= $precisaVotarQuerido ? 'Votar' : 'Ver / votar' ?> <i class="bi bi-arrow-right"></i>
                            </button>
                        </div>
                    </div>
                    <div class="bc-body">
                        <div class="querido-lista">
                            <?php $queridoDescricoes = queridometroDescricoes();
                            foreach (queridometroCategorias() as $catKey => $catLabel):
                                $top = $queridoTop3[$catKey] ?? []; ?>
                            <div class="querido-row">
                                <div class="querido-cat querido-cat-<?= strtolower($catKey) ?>">
                                    <?= htmlspecialchars($catLabel) ?>
                                    <span tabindex="0" data-bs-toggle="tooltip" data-bs-placement="top"
                                          title="<?= htmlspecialchars($queridoDescricoes[$catKey] ?? '') ?>"
                                          style="cursor:help"><i class="bi bi-info-circle"></i></span>
                                </div>
                                <div class="querido-top3" id="querido-top3-<?= $catKey ?>">
                                    <?php if (!$top): ?>
                                    <span class="querido-vazio">Sem votos ainda essa temporada</span>
                                    <?php else: foreach ($top as $tt): ?>
                                    <div class="querido-chip">
                                        <img src="<?= htmlspecialchars(getUserPhoto($tt['photo_url'] ?? null)) ?>" alt="" onerror="this.src='/img/default-avatar.png'">
                                        <span class="querido-nome"><?= htmlspecialchars((string)($tt['name'] ?? '')) ?></span>
                                        <span class="querido-votos"><?= (int)$tt['votos'] ?></span>
                                    </div>
                                    <?php endforeach; endif; ?>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
                <?php endif; ?>


                <!-- ── Starters ── (full width) -->
                <div class="bc span-3" style="animation-delay:.25s">
                    <div class="bc-head">
                        <div class="bc-title"><i class="bi bi-trophy"></i> Quinteto Titular</div>
                        <a href="/my-roster.php" class="bc-link">Gerenciar elenco <i class="bi bi-arrow-right"></i></a>
                    </div>
                    <div class="bc-body">
                        <?php if (count($titulares) > 0): ?>
                        <div class="starters-grid">
                            <?php foreach ($titulares as $i => $player):
                                $pn = $player['name'] ?? '';
                                $cp = trim((string)($player['foto_adicional'] ?? ''));
                                if ($cp && !preg_match('#^https?://#i', $cp)) $cp = '/' . ltrim($cp, '/');
                                $nbId = $player['nba_player_id'] ?? null;
                                $photo = $cp ?: ($nbId ? "https://cdn.nba.com/headshots/nba/latest/260x190/{$nbId}.png" : "https://ui-avatars.com/api/?name=" . rawurlencode($pn) . "&background=1c1c21&color=" . accentColorHex($user['accent_color'] ?? null) . "&rounded=true&bold=true");
                            ?>
                            <div class="starter-chip" style="animation-delay:<?= .28 + $i * .04 ?>s">
                                <img class="starter-photo" src="<?= htmlspecialchars($photo) ?>"
                                     alt="<?= htmlspecialchars($pn) ?>"
                                     onerror="this.src='https://ui-avatars.com/api/?name=<?= rawurlencode($pn) ?>&background=1c1c21&color=<?= accentColorHex($user['accent_color'] ?? null) ?>&rounded=true&bold=true'">
                                <div style="min-width:0">
                                    <div style="margin-bottom:4px"><span class="starter-pos"><?= htmlspecialchars($player['position']) ?></span></div>
                                    <div class="starter-name"><?= htmlspecialchars($pn) ?></div>
                                    <div class="starter-ovr">OVR <?= $player['ovr'] ?> · <?= $player['age'] ?>y</div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php else: ?>
                        <div class="empty">
                            <i class="bi bi-exclamation-circle"></i>
                            <p>Nenhum titular definido. <a href="/my-roster.php" style="color:var(--red)">Adicionar jogadores</a></p>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- ── De olho em... (watchlist) ── -->
                <div class="bc" style="animation-delay:.28s">
                    <div class="bc-head">
                        <div class="bc-title"><i class="bi bi-star-fill"></i> De olho em...</div>
                        <a href="/players.php" class="bc-link">Jogadores <i class="bi bi-arrow-right"></i></a>
                    </div>
                    <div class="bc-body" style="padding-top:8px;padding-bottom:8px">
                        <?php if ($watchlist): ?>
                        <?php foreach ($watchlist as $w):
                            $wPhoto = trim((string)($w['foto_adicional'] ?? ''));
                            if ($wPhoto && !preg_match('#^https?://#i', $wPhoto)) $wPhoto = '/' . ltrim($wPhoto, '/');
                            if (!$wPhoto) $wPhoto = $w['nba_player_id']
                                ? "https://cdn.nba.com/headshots/nba/latest/260x190/{$w['nba_player_id']}.png"
                                : "https://ui-avatars.com/api/?name=" . rawurlencode($w['name']) . "&background=1c1c21&color=" . accentColorHex($user['accent_color'] ?? null) . "&rounded=true&bold=true";
                            $wOvr = (int)($w['ovr'] ?? 0);
                        ?>
                        <a href="/player.php?id=<?= (int)$w['id'] ?>" class="watch-row">
                            <img class="watch-photo" src="<?= htmlspecialchars($wPhoto) ?>" alt="" onerror="this.src='https://ui-avatars.com/api/?name=<?= rawurlencode($w['name']) ?>&background=1c1c21&color=<?= accentColorHex($user['accent_color'] ?? null) ?>&rounded=true&bold=true'">
                            <div style="min-width:0;flex:1">
                                <div class="watch-name"><?= htmlspecialchars($w['name']) ?></div>
                                <div class="watch-meta"><?= htmlspecialchars($w['position'] ?? '-') ?> · <?= (int)($w['age'] ?? 0) ?>a · <?= htmlspecialchars(trim(($w['city'] ?? '') . ' ' . ($w['team_name'] ?? ''))) ?: '—' ?></div>
                            </div>
                            <span class="watch-ovr"><?= $wOvr ?></span>
                        </a>
                        <?php endforeach; ?>
                        <?php else: ?>
                        <div class="empty" style="padding:20px 12px;text-align:center">
                            <i class="bi bi-star" style="font-size:26px;color:var(--text-3)"></i>
                            <p style="font-size:12px;color:var(--text-2);margin:8px 0 0">Favorite jogadores em <a href="/players.php" style="color:var(--red)">Jogadores</a> pra acompanhar seus alvos de troca aqui.</p>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- ── Ranking ── -->
                <div class="bc" style="animation-delay:.3s">
                    <div class="bc-head">
                        <div class="bc-title"><i class="bi bi-trophy-fill"></i> Top 5 Ranking</div>
                        <a href="/rankings.php" class="bc-link">Ver todos <i class="bi bi-arrow-right"></i></a>
                    </div>
                    <div class="bc-body" style="padding-top:8px;padding-bottom:8px">
                        <?php if (count($topRanking) > 0): ?>
                        <?php foreach ($topRanking as $idx => $rt): ?>
                        <div class="rank-row <?= $rt['id'] == $team['id'] ? 'me' : '' ?>">
                            <div class="rank-num <?= $idx === 0 ? 'gold' : ($idx === 1 ? 'silver' : ($idx === 2 ? 'bronze' : '')) ?>">
                                <?= $idx + 1 ?>
                            </div>
                            <img class="rank-logo"
                                 src="<?= htmlspecialchars($rt['photo_url'] ?? '/img/default-team.png') ?>"
                                 alt="" onerror="this.src='/img/default-team.png'">
                            <div class="rank-name">
                                <div class="rank-team"><?= htmlspecialchars($rt['city'] . ' ' . $rt['name']) ?></div>
                                <div class="rank-owner"><?= htmlspecialchars($rt['owner_name'] ?? '') ?></div>
                            </div>
                            <div style="text-align:right;flex-shrink:0">
                                <div class="rank-pts"><?= (int)$rt['ranking_points'] ?></div>
                                <div class="rank-pts-label">pts</div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                        <?php else: ?>
                        <div class="empty"><i class="bi bi-trophy"></i><p>Ranking em breve</p></div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- ── Última Temporada (só da edição atual) ── -->
                <div class="bc" style="animation-delay:.34s">
                    <div class="bc-head">
                        <div class="bc-title"><i class="bi bi-award-fill"></i> Última Temporada</div>
                        <?php if ($lastSprintInfo): ?>
                        <span style="font-size:11px;color:var(--text-2)">Temporada <?= (int)($lastSprintInfo['season_number'] ?? 0) ?></span>
                        <?php endif; ?>
                    </div>
                    <div class="bc-body">
                        <?php if ($lastChampion || $lastRunnerUp || $lastMVP): ?>
                        <?php if ($lastChampion): ?>
                        <div class="winner-row gold">
                            <i class="bi bi-trophy-fill winner-icon" style="color:var(--amber)"></i>
                            <img class="winner-logo" src="<?= htmlspecialchars($lastChampion['photo_url'] ?? '/img/default-team.png') ?>" alt="" onerror="this.src='/img/default-team.png'">
                            <div>
                                <div class="winner-title">Campeão</div>
                                <div class="winner-name"><?= htmlspecialchars($lastChampion['city'] . ' ' . $lastChampion['name']) ?></div>
                                <div class="winner-owner"><?= htmlspecialchars($lastChampion['owner_name'] ?? '') ?></div>
                            </div>
                        </div>
                        <?php endif; ?>
                        <?php if ($lastRunnerUp): ?>
                        <div class="winner-row silver">
                            <i class="bi bi-award winner-icon" style="color:#94a3b8"></i>
                            <img class="winner-logo" src="<?= htmlspecialchars($lastRunnerUp['photo_url'] ?? '/img/default-team.png') ?>" alt="" onerror="this.src='/img/default-team.png'">
                            <div>
                                <div class="winner-title">Vice-Campeão</div>
                                <div class="winner-name"><?= htmlspecialchars($lastRunnerUp['city'] . ' ' . $lastRunnerUp['name']) ?></div>
                                <div class="winner-owner"><?= htmlspecialchars($lastRunnerUp['owner_name'] ?? '') ?></div>
                            </div>
                        </div>
                        <?php endif; ?>
                        <?php if ($lastMVP): ?>
                        <div class="winner-row mvp">
                            <i class="bi bi-star-fill winner-icon" style="color:var(--red)"></i>
                            <div>
                                <div class="winner-title">MVP</div>
                                <div class="winner-name"><?= htmlspecialchars($lastMVP['name']) ?></div>
                                <?php if (!empty($lastMVP['team_city'])): ?>
                                <div class="winner-owner"><?= htmlspecialchars($lastMVP['team_city'] . ' ' . $lastMVP['team_name']) ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endif; ?>
                        <?php else: ?>
                        <div class="empty"><i class="bi bi-hourglass-split"></i><p>Em breve</p>
                            <span style="font-size:11px;color:var(--text-3)">Os vencedores aparecem quando a primeira temporada desta edição fechar.</span>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>



                <!-- ── Última Trade ── -->
                <div class="bc" style="animation-delay:.42s">
                    <div class="bc-head">
                        <div class="bc-title"><i class="bi bi-arrow-left-right"></i> Última Trade</div>
                        <a href="/trades.php" class="bc-link">Ver todas <i class="bi bi-arrow-right"></i></a>
                    </div>
                    <div class="bc-body">
                        <?php if ($tradesEnabled == 0): ?>
                        <div class="empty" style="color:#ef4444">
                            <i class="bi bi-x-circle-fill"></i>
                            <p>Trades desativadas pelo administrador</p>
                        </div>
                        <?php elseif ($lastTrade): ?>
                        <div class="trade-teams">
                            <div class="trade-team">
                                <img src="<?= htmlspecialchars($lastTrade['from_photo'] ?? '/img/default-team.png') ?>" alt="" onerror="this.src='/img/default-team.png'">
                                <div class="trade-team-name"><?= htmlspecialchars($lastTrade['from_city'] . ' ' . $lastTrade['from_name']) ?></div>
                            </div>
                            <i class="bi bi-arrow-left-right trade-arrow"></i>
                            <div class="trade-team">
                                <img src="<?= htmlspecialchars($lastTrade['to_photo'] ?? '/img/default-team.png') ?>" alt="" onerror="this.src='/img/default-team.png'">
                                <div class="trade-team-name"><?= htmlspecialchars($lastTrade['to_city'] . ' ' . $lastTrade['to_name']) ?></div>
                            </div>
                        </div>
                        <div class="trade-cols">
                            <div class="trade-col">
                                <div class="trade-col-label">Enviou</div>
                                <?php foreach ($lastTradeFromPlayers as $p): ?>
                                <div class="trade-item"><i class="bi bi-person-fill"></i><div><strong><?= htmlspecialchars($p['name']) ?></strong> <span>(<?= $p['position'] ?> · <?= $p['ovr'] ?>)</span></div></div>
                                <?php endforeach; ?>
                                <?php foreach ($lastTradeFromPicks as $p): ?>
                                <div class="trade-item"><i class="bi bi-calendar-check"></i>Pick <?= $p['season_year'] ?> R<?= $p['round'] ?></div>
                                <?php endforeach; ?>
                                <?php if (!$lastTradeFromPlayers && !$lastTradeFromPicks): ?><div class="trade-item" style="color:var(--text-3)">—</div><?php endif; ?>
                            </div>
                            <div class="trade-col">
                                <div class="trade-col-label">Recebeu</div>
                                <?php foreach ($lastTradeToPlayers as $p): ?>
                                <div class="trade-item"><i class="bi bi-person-fill"></i><div><strong><?= htmlspecialchars($p['name']) ?></strong> <span>(<?= $p['position'] ?> · <?= $p['ovr'] ?>)</span></div></div>
                                <?php endforeach; ?>
                                <?php foreach ($lastTradeToPicks as $p): ?>
                                <div class="trade-item"><i class="bi bi-calendar-check"></i>Pick <?= $p['season_year'] ?> R<?= $p['round'] ?></div>
                                <?php endforeach; ?>
                                <?php if (!$lastTradeToPlayers && !$lastTradeToPicks): ?><div class="trade-item" style="color:var(--text-3)">—</div><?php endif; ?>
                            </div>
                        </div>
                        <?php if (!empty($lastTrade['updated_at'])): ?>
                        <div class="trade-date">
                            <i class="bi bi-clock" style="margin-right:4px"></i>
                            <?php
                                $d = new DateTime($lastTrade['updated_at']);
                                $diff = (new DateTime())->diff($d);
                                if ($diff->days == 0) echo 'Hoje';
                                elseif ($diff->days == 1) echo 'Ontem';
                                elseif ($diff->days < 7) echo $diff->days . ' dias atrás';
                                else echo $d->format('d/m/Y');
                            ?>
                        </div>
                        <?php endif; ?>
                        <?php else: ?>
                        <div class="empty"><i class="bi bi-arrow-left-right"></i><p>Nenhuma trade realizada ainda</p></div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- ── Como pontua ──
                     Os números saem de backend/pontuacao_ranking.php, que é a
                     mesma régua que o registro da temporada usa pra somar. Aqui
                     é só pra quem joga saber o que está valendo. -->
                <div class="bc span-2" style="animation-delay:.5s">
                    <div class="bc-head">
                        <div class="bc-title"><i class="bi bi-calculator"></i> Como pontua no ranking</div>
                    </div>
                    <div class="bc-body">
                        <div class="pt-regua">
                            <?php foreach (reguaDePontos(($team['league'] ?? '') === 'ELITE') as $grupo => $linhas): ?>
                            <div class="pt-grupo">
                                <div class="pt-grupo-tit"><?= htmlspecialchars($grupo) ?></div>
                                <?php foreach ($linhas as [$rotulo, $pontos]): ?>
                                <div class="pt-linha">
                                    <span><?= htmlspecialchars($rotulo) ?></span>
                                    <b>+<?= (int)$pontos ?></b>
                                </div>
                                <?php endforeach; ?>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="pt-nota">Os pontos de playoff são acumulados — o campeão leva 7 no total,
                        não 7 além do resto. Cair na 1ª rodada não pontua. O total da temporada é a soma
                        dos três blocos<?= (($team['league'] ?? '') === 'ELITE') ? ' mais a NBA Cup' : '' ?>.</div>
                    </div>
                </div>


                <!-- ── Edital da liga ──
                     Só aparece pra quem tem edital: o arquivo é por liga, e o
                     GM da NEXT não tem o que fazer com o da ELITE. Sem arquivo
                     enviado, o card inteiro some em vez de virar um botão que
                     baixa um 404. -->
                <?php if ($editalArquivo !== ''): ?>
                <div class="bc span-3" style="animation-delay:.52s">
                    <div class="bc-head">
                        <div class="bc-title"><i class="bi bi-file-earmark-text"></i> Edital da <?= htmlspecialchars($team['league']) ?></div>
                    </div>
                    <div class="bc-body edital-corpo">
                        <div class="edital-texto">
                            <p>O regulamento oficial da sua liga, em arquivo. Dúvida rápida de regra também
                            dá pra tirar pelo <b>/duvida</b> no grupo.</p>
                            <span class="edital-arquivo"><?= htmlspecialchars($editalArquivo) ?></span>
                        </div>
                        <a class="btn-orange edital-botao"
                           href="/api/edital.php?action=download_edital&amp;league=<?= urlencode($team['league']) ?>" download>
                            <i class="bi bi-download"></i> Baixar edital
                        </a>
                    </div>
                </div>
                <?php endif; ?>


                <!-- ── GMs pelo Brasil ── -->
                <!-- Linha inteira: espremido numa coluna de 270px o Distrito
                     Federal virava meio pixel e a lista de cidades nao cabia
                     em lugar nenhum. Aqui o mapa respira e a lista fica do
                     lado, que e onde ela responde "quem sao essas pessoas". -->
                <div class="bc span-3" style="animation-delay:.54s">
                    <div class="bc-head">
                        <div class="bc-title"><i class="bi bi-geo-alt-fill"></i> GMs pelo Brasil</div>
                        <?php if ($mapaGMs['total'] > 0 && $mapaGMs['sem'] < $mapaGMs['total']): ?>
                        <span style="font-size:11px;color:var(--text-2)">
                            <?= $mapaGMs['total'] - $mapaGMs['sem'] ?> no mapa
                        </span>
                        <?php endif; ?>
                    </div>
                    <div class="bc-body">
                        <?php
                        $ufNomes = estadosBrasileiros();
                        $paths = mapaBrasilPaths();

                        // O SEU estado vai por último: em SVG quem vem depois
                        // cobre quem veio antes, e a borda dele ficaria comida
                        // pelo vizinho desenhado em seguida.
                        if ($meuUf && isset($paths[$meuUf])) {
                            $meu = $paths[$meuUf];
                            unset($paths[$meuUf]);
                            $paths[$meuUf] = $meu;
                        }

                        // Os três maiores, escritos. Num mapa de verdade o
                        // Distrito Federal tem meio pixel — sem essa linha,
                        // um estado pequeno e cheio de GMs some da leitura.
                        $topo = $mapaGMs['por_uf'];
                        arsort($topo);
                        $topo = array_slice($topo, 0, 3, true);
                        ?>
                        <div class="mapa-dupla">
                            <div class="mapa-quadro">
                        <svg class="mapa-svg" viewBox="<?= MAPA_BR_VIEWBOX ?>" role="img"
                             aria-label="Mapa do Brasil com a quantidade de GMs por estado">
                            <?php foreach ($paths as $uf => $d):
                                $n = $mapaGMs['por_uf'][$uf] ?? 0;
                            ?>
                            <path d="<?= $d ?>"
                                  data-uf="<?= $uf ?>"
                                  data-nome="<?= htmlspecialchars($ufNomes[$uf] ?? $uf) ?>"
                                  class="d<?= densidadeDoEstado($n, $mapaGMs['maior']) ?> <?= $meuUf === $uf ? 'eu' : '' ?>"
                            ><title><?= htmlspecialchars($ufNomes[$uf] ?? $uf) ?>: <?= $n ?> GM<?= $n === 1 ? '' : 's' ?></title></path>
                            <?php endforeach; ?>
                        </svg>


                            </div>

                            <aside class="mapa-lista" id="mapaLista">
                                <div class="mapa-lista-topo">
                                    <div class="mapa-lista-tit" id="mapaListaTit">
                                        <?= $mapaGente ? 'De onde são' : 'Ninguém no mapa ainda' ?>
                                    </div>
                                    <?php if ($mapaGente): ?>
                                    <div class="mapa-busca">
                                        <i class="bi bi-search"></i>
                                        <input type="search" id="mapaBusca" autocomplete="off"
                                               placeholder="Buscar por nome ou cidade">
                                    </div>
                                    <?php endif; ?>
                                </div>

                                <?php if ($mapaGente): ?>
                                <div class="mapa-lista-rolo" id="mapaListaRolo">
                                    <?php foreach ($mapaGente as $g): ?>
                                    <div class="mapa-gm" data-uf="<?= $g['uf'] ?>" data-busca="<?= htmlspecialchars($g['busca']) ?>">
                                        <img class="mapa-gm-foto" loading="lazy"
                                             src="<?= htmlspecialchars($g['foto'] ?: '/img/default-avatar.png') ?>"
                                             alt="" onerror="this.src='/img/default-avatar.png'">
                                        <div class="mapa-gm-txt">
                                            <div class="mapa-gm-nome"><?= htmlspecialchars($g['nome']) ?></div>
                                            <div class="mapa-gm-local"><?= htmlspecialchars($g['local']) ?></div>
                                        </div>
                                        <?php if ($g['uf'] === UF_EXTERIOR): ?>
                                        <!-- Quem mora fora não tem onde ser pintado no mapa, então
                                             ganha uma marca aqui: sem ela, clicar por todo o Brasil
                                             e nunca achar a pessoa pareceria a lista estar errada. -->
                                        <i class="bi bi-globe-americas mapa-gm-fora" title="Fora do Brasil"></i>
                                        <?php endif; ?>
                                    </div>
                                    <?php endforeach; ?>
                                </div>
                                <div class="mapa-lista-vazio" id="mapaListaVazio" hidden>
                                    Ninguém aqui.
                                </div>
                                <?php endif; ?>
                            </aside>
                        </div>

                        <div class="mapa-legenda">
                            nenhum
                            <span style="background:var(--panel-2)"></span>
                            <span style="background:color-mix(in srgb, var(--red) 22%, var(--panel-2))"></span>
                            <span style="background:color-mix(in srgb, var(--red) 45%, var(--panel-2))"></span>
                            <span style="background:color-mix(in srgb, var(--red) 70%, var(--panel-2))"></span>
                            <span style="background:var(--red)"></span>
                            mais GMs
                        </div>

                        <div class="mapa-rodape">
                            <?php if ($mapaGMs['sem'] >= $mapaGMs['total']): ?>
                                Ninguém preencheu o estado ainda.
                                <a href="/settings.php">Seja o primeiro</a>.
                            <?php elseif ($mapaGMs['sem'] > 0): ?>
                                <?= (int)$mapaGMs['sem'] ?> ainda não disseram de onde são<?= $meuUf ? '' : ', e você é um deles' ?>.
                                <a href="/settings.php">Preencher</a>.
                            <?php else: ?>
                                Todo mundo já disse de onde é.
                            <?php endif; ?>
                            <?php if ($mapaGMs['fora'] > 0): ?>
                                <!-- Fora do Brasil não tem estado pra pintar, e o mapa mudo
                                     sobre isso faria a soma da lista não bater com a do mapa. -->
                                · <?= (int)$mapaGMs['fora'] ?> fora do Brasil.
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

            </div><!-- /bento -->

            <script>
            /* ── O MAPA: clicar num estado filtra a lista do lado ───────────
             *
             * Tudo em cima do que já está na tela. As duas listas — os
             * caminhos do SVG e as linhas de cidade — vieram do servidor
             * juntas, então filtrar é esconder linha e não ir ao banco.
             *
             * Clicar de novo no mesmo estado limpa: sem isso, quem clica
             * sem querer num estado vazio fica olhando uma lista vazia sem
             * saber como voltar.
             */
            (function () {
                const svg   = document.querySelector('.mapa-svg');
                const lista = document.getElementById('mapaLista');
                if (!svg || !lista) return;

                const titulo = document.getElementById('mapaListaTit');
                const vazio  = document.getElementById('mapaListaVazio');
                const busca  = document.getElementById('mapaBusca');
                const linhas = [...lista.querySelectorAll('.mapa-gm')];
                const rotuloPadrao = titulo ? titulo.textContent.trim() : 'De onde são';
                let selecionado = null;

                /* Mesma normalização do servidor: minúsculo e sem acento.
                   Quem digita "sao paulo" ou "brasilia" — que é o que se
                   digita de fato — tem que achar. */
                const semAcento = (t) => t.toLowerCase()
                    .normalize('NFD').replace(/[\u0300-\u036f]/g, '');

                function aplicar(uf) {
                    selecionado = uf;
                    svg.querySelectorAll('path').forEach(p => p.classList.toggle('sel', !!uf && p.dataset.uf === uf));

                    // Manda o selecionado pro FIM do SVG. Em SVG quem vem
                    // depois cobre quem veio antes, entao sem isso o vizinho
                    // desenhado em seguida apagaria metade do contorno.
                    if (uf) {
                        const p = svg.querySelector('path[data-uf=\"' + uf + '\"]');
                        if (p) svg.appendChild(p);
                    }

                    // O estado e o texto filtram JUNTOS. Um zerando o outro
                    // faria clicar no mapa parecer que apagou a busca.
                    const termo = busca ? semAcento(busca.value.trim()) : '';
                    let visiveis = 0;
                    linhas.forEach(l => {
                        const mostra = (!uf || l.dataset.uf === uf)
                                    && (!termo || l.dataset.busca.includes(termo));
                        l.classList.toggle('oculta', !mostra);
                        if (mostra) visiveis++;
                    });

                    if (titulo) {
                        const nomeUf = uf
                            ? (svg.querySelector('path[data-uf="' + uf + '"]')?.dataset.nome || uf)
                            : null;
                        titulo.textContent = termo
                            ? visiveis + (visiveis === 1 ? ' resultado' : ' resultados')
                            : (nomeUf || rotuloPadrao);
                    }
                    if (vazio) vazio.hidden = visiveis > 0;
                }

                busca?.addEventListener('input', () => aplicar(selecionado));

                svg.addEventListener('click', (e) => {
                    const p = e.target.closest('path');
                    if (!p || !p.dataset.uf) return;
                    aplicar(selecionado === p.dataset.uf ? null : p.dataset.uf);
                });

                // Clicar fora do mapa, dentro do card, também limpa.
                // Clicar em qualquer canto do card, fora do mapa, limpa o
                // estado — MENOS na lista e na busca: clicar no campo pra
                // digitar não pode desfazer o estado que a pessoa escolheu.
                svg.closest('.bc-body')?.addEventListener('click', (e) => {
                    if (!selecionado) return;
                    if (e.target.closest('.mapa-svg') || e.target.closest('.mapa-lista')) return;
                    aplicar(null);
                });
            })();
            </script>

        </div><!-- /content -->


    </main>
</div>

<?php if ($retroLiberado): ?>
<!-- ── Retrospectiva do ano: a casca. Os cartões são montados no JS a partir
     do api/retrospectiva.php, que só responde pro mesmo e-mail do gate. ── -->
<div class="retro-fundo" id="retroFundo" role="dialog" aria-modal="true"
     aria-label="Retrospectiva FBA <?= date('Y') ?>">
    <header class="retro-topo">
        <div class="retro-marca">
            <span class="retro-losango" aria-hidden="true"></span>
            <span>Retrospectiva <i>FBA</i> <?= date('Y') ?></span>
        </div>
        <div class="retro-topo-bts">
            <button type="button" class="retro-som" id="retroSom" aria-label="Desligar a música">
                <i class="bi bi-volume-up-fill"></i>
            </button>
            <button type="button" class="retro-fechar" id="retroFechar" aria-label="Fechar">&times;</button>
        </div>
    </header>
    <div class="retro-deck" id="retroDeck" tabindex="0" aria-label="Retrospectiva, cartão por cartão"></div>
    <footer class="retro-pe">
        <button type="button" id="retroAnt" aria-label="Cartão anterior">&larr;</button>
        <div class="retro-pontos" id="retroPontos"></div>
        <span class="retro-conta" id="retroConta"></span>
        <button type="button" id="retroProx" aria-label="Próximo cartão">&rarr;</button>
    </footer>
</div>
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?= assetUrl('/js/pwa.js') ?>"></script>
<?php if ($retroLiberado): ?>
<script src="<?= assetUrl('/js/retrospectiva.js') ?>"></script>
<?php endif; ?>
<script>
    /* ── Sidebar mobile ──────────────────────────── */
        const themeToggle = document.getElementById('themeToggle');
        const themeKey = 'fba-theme';

        const applyTheme = (theme) => {
            if (theme === 'light') {
                document.documentElement.setAttribute('data-theme', 'light');
                if (themeToggle) {
                    themeToggle.innerHTML = '<i class="bi bi-sun"></i><span>Modo claro</span>';
                }
                return;
            }
            document.documentElement.removeAttribute('data-theme');
            if (themeToggle) {
                themeToggle.innerHTML = '<i class="bi bi-moon"></i><span>Modo escuro</span>';
            }
        };

        const savedTheme = localStorage.getItem(themeKey);
        applyTheme(savedTheme || 'dark');

        if (themeToggle) {
            themeToggle.addEventListener('click', () => {
                const current = document.documentElement.getAttribute('data-theme') === 'light' ? 'light' : 'dark';
                const next = current === 'light' ? 'dark' : 'light';
                localStorage.setItem(themeKey, next);
                applyTheme(next);
            });
        }

        const sidebar = document.getElementById('sidebar');
        const menuBtn = document.getElementById('menuBtn');
        const sbOverlay = document.getElementById('sbOverlay');
    const closeSidebar = () => {
        sidebar.classList.remove('open');
        sbOverlay.classList.remove('show');
    };
    menuBtn?.addEventListener('click', () => {
        const willOpen = !sidebar.classList.contains('open');
        sidebar.classList.toggle('open');
        sbOverlay.classList.toggle('show', willOpen);
    });
    sbOverlay?.addEventListener('click', closeSidebar);
    if (window.innerWidth <= 860) {
        document.querySelectorAll('.sb-nav a').forEach((link) => {
            link.addEventListener('click', closeSidebar);
        });
    }

    /* ── Stagger animation delays ────────────────── */
    document.querySelectorAll('.stat-c').forEach((el, i) => el.style.animationDelay = (i * 0.05 + 0.05) + 's');
    document.querySelectorAll('.bc').forEach((el, i) => el.style.animationDelay = (i * 0.04 + 0.25) + 's');

    /* ── Copy team ───────────────────────────────── */
    const rosterData = <?= json_encode($allPlayers) ?>;
    const picksData  = <?= json_encode($teamPicksForCopy) ?>;
    const PICK_TRADE_VALUES = <?= json_encode(CAP_PICK_TRADE_VALUE) ?>;
    const teamMeta   = {
        name: <?= json_encode($team['city'] . ' ' . $team['name']) ?>,
        userName: <?= json_encode($user['name']) ?>,
        cap: <?= (int)$teamCap ?>,
        capMin: <?= (int)$capMin ?>,
        capMax: <?= (int)$capMax ?>,
        trades: <?= (int)$tradesCount ?>,
        maxTrades: <?= (int)$maxTrades ?>,
        customHeader: <?= json_encode($team['custom_header'] ?? '') ?>,
        useCustomHeader: <?= !empty($team['use_custom_header']) ? 'true' : 'false' ?>,
        league: <?= json_encode($team['league'] ?? '') ?>,
        // Liga no salary cap (ELITE) copia a folha, não a soma de OVR do topo.
        salary: <?= ($salaryCapMode && $salCap) ? json_encode([
            'payroll'   => (int)$salCap['payroll'],
            'cap_max'   => (int)$salCap['cap_max'],
            'cap_floor' => (int)$salCap['cap_floor'],
            'space'     => (int)$salCap['space'],
            'status'    => $salCap['status'],
        ]) : 'null' ?>
    };

    /** Linha do CAP no texto copiado — salary cap na ELITE, soma de OVR nas demais. */
    function linhaCap(meta) {
        if (!meta.salary) return `_CAP_: ${meta.capMin} / *${meta.cap}* / ${meta.capMax}`;
        const s = meta.salary;
        const rotulo = s.status === 'over_the_cap' ? 'acima do teto'
                     : s.status === 'abaixo_do_piso' ? 'abaixo do piso'
                     : 'dentro do cap';
        const sobra = s.space >= 0 ? `${s.space}M livres` : `${Math.abs(s.space)}M acima`;
        return `_Salary Cap_: *${s.payroll}M* / ${s.cap_max}M — ${sobra} (${rotulo})`;
    }

    function buildTeamSummary() {
        const positions = ['PG','SG','SF','PF','C'];
        const startersMap = {};
        positions.forEach(p => startersMap[p] = null);
        const fmt = age => (Number.isFinite(age) && age > 0) ? `${age}y` : '-';
        // "Substituir nome" marcado: na cópia o jogador sai pelo texto da tag (no app continua o nome).
        const nomeDe = p => (p && p.player_tag && Number(p.player_tag_copy) === 1) ? p.player_tag : (p ? p.name : '');
        // Salário só existe na ELITE — o PHP só preenche p.salary lá.
        const fmtSal = p => (p && p.salary !== undefined && p.salary !== null) ? ` | ${p.salary}M` : '';
        const fmtLine = (label, p) => p ? `${label}: ${nomeDe(p)} - ${p.ovr ?? '-'} | ${fmt(p.age)}${fmtSal(p)}` : `${label}: -`;
        const fmtPlayer = p => `${p.position}: ${nomeDe(p)} - ${p.ovr??'-'} | ${fmt(p.age)}${fmtSal(p)}`;
        /* O BANCO SAI COM AS DUAS POSICOES ("SG/SF"), igual ao /time.
           Quem lê a cópia decide troca em cima dela, e saber que o reserva
           cobre duas vagas muda a leitura do elenco. Só o banco: os titulares
           já saem pelo lugar em que foram escalados, e Others/G-League não
           entram em rotação. */
        const posDupla = p => {
            const pri = String(p.position || '').toUpperCase();
            const sec = String(p.secondary_position || '').toUpperCase();
            return (!sec || sec === pri) ? (pri || '--') : `${pri}/${sec}`;
        };
        const fmtBench = p => `${posDupla(p)}: ${nomeDe(p)} - ${p.ovr??'-'} | ${fmt(p.age)}${fmtSal(p)}`;

        // Lugar na quadra: a secundária quando o GM escalou ele ali, senão a principal.
        const lugarDe = p => { const l = String(p.lineup_slot || '').toUpperCase(); return (l && (l === p.position || l === String(p.secondary_position || '').toUpperCase())) ? l : p.position; };
        rosterData.filter(p => p.role === 'Titular').forEach(p => { const l = lugarDe(p); if (positions.includes(l) && !startersMap[l]) startersMap[l] = p; });
        /* O BANCO SAI DE ARMADOR A PIVO, nao por OVR: quem le a copia procura
           quem cobre cada vaga, e a lista por OVR espalha os pivos no meio.
           Vale a posicao PRINCIPAL; o OVR so desempata dentro dela. */
        const ORDEM_POS = { PG: 0, SG: 1, SF: 2, PF: 3, C: 4 };
        const ordemBanco = (a, b) => {
            const o = p => ORDEM_POS[String(p.position || '').toUpperCase()] ?? 99;
            return (o(a) - o(b)) || (Number(b.ovr || 0) - Number(a.ovr || 0));
        };
        const bench   = rosterData.filter(p => p.role === 'Banco').sort(ordemBanco);
        const others  = rosterData.filter(p => p.role === 'Outro');
        const gleague = rosterData.filter(p => (p.role||'').toLowerCase() === 'g-league');
        const isElite = (teamMeta.league||'').toUpperCase() === 'ELITE';
        // Peso da pick na troca, mesmo sinal do elenco: só sai na ELITE.
        const temSal = rosterData.some(p => p.salary !== undefined && p.salary !== null);
        const pesoPick = round => temSal ? ` — ${PICK_TRADE_VALUES[Number(round)] || 0}M` : '';
        // O parenteses (time de origem, swap, protecao) vem pronto do PHP.
        const linhaPick = pk => `-${pk.season_year}${pk.copia ?? ''}${pesoPick(pk.round)} `;
        const r1 = picksData.filter(pk => pk.round == 1).map(linhaPick);
        const r2 = picksData.filter(pk => pk.round == 2).map(linhaPick);

        const headerLines = (teamMeta.useCustomHeader && teamMeta.customHeader.trim())
            ? teamMeta.customHeader.trim().split('\n')
            : [`*${teamMeta.name}*`, teamMeta.userName];

        const lines = [
            ...headerLines, '',
            '_Starters_', ...positions.map(p => fmtLine(p, startersMap[p])), '',
            '_Bench_', ...(bench.length ? bench.map(fmtBench) : ['-']), '',
            '_Others_', ...(others.length ? others.map(fmtPlayer) : ['-']), '',
        ];
        if (isElite) lines.push('_G-League_', ...(gleague.length ? gleague.map(fmtPlayer) : ['-']), '');
        lines.push(
            '_Picks 1º round_:', ...(r1.length ? r1 : ['-']), '',
            '_Picks 2º round_:', ...(r2.length ? r2 : ['-']), '',
            linhaCap(teamMeta),
            `_Trades_: ${teamMeta.trades} / ${teamMeta.maxTrades}`
        );
        return lines.join('\n');
    }

    document.getElementById('copyTeamBtn')?.addEventListener('click', async () => {
        const text = buildTeamSummary();
        try { await navigator.clipboard.writeText(text); alert('Time copiado!'); }
        catch { const t = document.createElement('textarea'); t.value = text; document.body.appendChild(t); t.select(); document.execCommand('copy'); document.body.removeChild(t); alert('Time copiado!'); }
    });

</script>

<?php if ($precisaRevisarSprint): ?>
<!-- Revisão obrigatória de início de edição: não dá pra fechar sem salvar. -->
<style>
.rev-overlay{position:fixed;inset:0;z-index:5200;background:rgba(0,0,0,.82);backdrop-filter:blur(5px);
  display:flex;align-items:flex-start;justify-content:center;padding:24px 16px;overflow-y:auto}
.rev-box{width:100%;max-width:520px;background:var(--panel);border:1px solid var(--border-md);
  border-radius:var(--radius);padding:26px 24px;box-shadow:0 30px 80px -30px rgba(0,0,0,.8);margin:auto}
.rev-head{display:flex;align-items:center;gap:12px;margin-bottom:6px}
.rev-icon{width:44px;height:44px;flex-shrink:0;border-radius:50%;background:var(--red-soft);color:var(--red);
  display:flex;align-items:center;justify-content:center;font-size:20px}
.rev-box h2{font-size:18px;font-weight:800;margin:0}
.rev-sub{font-size:13px;color:var(--text-2);line-height:1.6;margin:10px 0 18px}
.rev-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px}
.rev-field{display:flex;flex-direction:column;gap:5px}
.rev-field.full{grid-column:1 / -1}
.rev-field label{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:var(--text-3)}
.rev-field input{background:var(--panel-2);border:1px solid var(--border-md);color:var(--text);
  border-radius:var(--radius-sm);padding:10px 12px;font-family:var(--font);font-size:13.5px;width:100%}
.rev-field input:focus{outline:none;border-color:var(--red)}
.rev-logo{display:flex;align-items:center;gap:14px;margin-top:16px;padding:14px;border-radius:var(--radius-sm);
  border:1px dashed var(--border-md)}
.rev-logo img{width:56px;height:56px;object-fit:contain;border-radius:8px;background:var(--panel-2);flex-shrink:0}
.rev-logo-txt{flex:1;min-width:0}
.rev-logo-txt b{display:block;font-size:13px;margin-bottom:3px}
.rev-logo-txt span{font-size:11.5px;color:var(--text-3);line-height:1.5}
.rev-logo-btn{padding:8px 12px;border-radius:var(--radius-sm);border:1px solid var(--border-md);
  background:transparent;color:var(--text-2);font-size:12.5px;font-weight:700;cursor:pointer;white-space:nowrap}
.rev-logo-btn:hover{color:var(--text);border-color:var(--red)}
.rev-erro{margin-top:14px;padding:10px 13px;border-radius:var(--radius-sm);font-size:12.5px;display:none;
  background:rgba(239,68,68,.10);border:1px solid rgba(239,68,68,.30);color:#ef4444}
.rev-cor{margin-top:16px;padding:14px 15px;border-radius:var(--radius-sm);
  border:1px solid var(--border-md);background:var(--panel-2)}
.rev-cor-topo b{display:block;font-size:13px;font-weight:800;margin-bottom:3px}
.rev-cor-topo b i{color:var(--red);margin-right:6px}
.rev-cor-topo span{display:block;font-size:11.5px;color:var(--text-3);line-height:1.45}
.rev-cor-lista{display:flex;flex-wrap:wrap;gap:9px;margin:12px 0 9px}
.rev-cor-bola{width:30px;height:30px;border-radius:50%;border:2px solid transparent;cursor:pointer;
  padding:0;transition:transform .12s,border-color .12s;box-shadow:0 0 0 1px rgba(255,255,255,.10) inset}
.rev-cor-bola:hover{transform:scale(1.12)}
.rev-cor-bola.ativa{border-color:var(--text);transform:scale(1.12)}
.rev-cor-custom{width:30px;height:30px;border-radius:50%;border:1px dashed var(--border-md);
  display:flex;align-items:center;justify-content:center;cursor:pointer;color:var(--text-3);font-size:13px;position:relative}
.rev-cor-custom:hover{border-color:var(--red);color:var(--red)}
.rev-cor-custom input{position:absolute;inset:0;opacity:0;cursor:pointer;border:0;padding:0}
.rev-cor-nota{font-size:11.5px;color:var(--text-3)}
.rev-cor-nota b{color:var(--text-2)}
.rev-actions{margin-top:20px}
.rev-actions button{width:100%;padding:12px 16px;border-radius:var(--radius-sm);background:var(--red);border:none;
  color:#fff;font-family:var(--font);font-size:14px;font-weight:700;cursor:pointer}
.rev-actions button:disabled{opacity:.6;cursor:not-allowed}
@media (max-width:520px){ .rev-grid{grid-template-columns:1fr} }
</style>
<div class="rev-overlay" id="revOverlay" role="dialog" aria-modal="true" aria-labelledby="revTitle">
  <div class="rev-box">
    <div class="rev-head">
      <div class="rev-icon"><i class="bi bi-clipboard-check"></i></div>
      <h2 id="revTitle">Confira os dados do seu time</h2>
    </div>
    <p class="rev-sub">Começou a Edição <?= (int)($sprintAtual['sprint_number'] ?? 0) ?> da <?= htmlspecialchars((string)($team['league'] ?? ''), ENT_QUOTES, 'UTF-8') ?>. Antes de seguir, revise as informações abaixo e corrija o que estiver desatualizado.</p>

    <div class="rev-grid">
      <div class="rev-field full">
        <label for="revTeamName">Nome do time</label>
        <input type="text" id="revTeamName" maxlength="100" value="<?= htmlspecialchars((string)($team['name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
      </div>
      <div class="rev-field">
        <label for="revCity">Cidade</label>
        <input type="text" id="revCity" maxlength="100" value="<?= htmlspecialchars((string)($team['city'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
      </div>
      <div class="rev-field">
        <label for="revMascot">Mascote</label>
        <input type="text" id="revMascot" maxlength="100" value="<?= htmlspecialchars((string)($team['mascot'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
      </div>
      <div class="rev-field">
        <label for="revGm">Nome do GM</label>
        <input type="text" id="revGm" maxlength="100" value="<?= htmlspecialchars((string)($user['name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
      </div>
      <div class="rev-field">
        <label for="revEmail">E-mail</label>
        <input type="email" id="revEmail" maxlength="150" value="<?= htmlspecialchars((string)($user['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
      </div>
    </div>

    <div class="rev-logo">
      <img id="revLogoPreview" src="<?= htmlspecialchars(getTeamPhoto($team['photo_url'] ?? null), ENT_QUOTES, 'UTF-8') ?>" alt="Logo do time">
      <div class="rev-logo-txt">
        <b>Escudo do time</b>
        <span>PNG, JPG ou WEBP. Se não trocar agora, a gente continua cobrando depois.</span>
      </div>
      <label class="rev-logo-btn">
        Trocar
        <input type="file" id="revLogoInput" accept="image/png,image/jpeg,image/webp" style="display:none">
      </label>
    </div>

    <!-- Cor de destaque: aproveita o popup pra mostrar que o recurso existe.
         Clicar já recolore o app atrás do popup, então a pessoa vê o efeito
         antes de confirmar. -->
    <div class="rev-cor">
      <div class="rev-cor-topo">
        <b><i class="bi bi-palette-fill"></i> A cor do app é sua</b>
        <span>Escolha o tom dos detalhes — menus, botões e destaques mudam junto.</span>
      </div>
      <div class="rev-cor-lista" id="revCores">
        <?php
        $accentAtual = strtolower((string)($user['accent_color'] ?? '#fc0025'));
        $accentOpcoes = [
            '#fc0025' => 'Vermelho FBA', '#f97316' => 'Laranja', '#eab308' => 'Dourado',
            '#22c55e' => 'Verde',        '#06b6d4' => 'Ciano',   '#3b82f6' => 'Azul',
            '#a855f7' => 'Roxo',         '#ec4899' => 'Rosa',
        ];
        foreach ($accentOpcoes as $hex => $nome):
            $ativa = $accentAtual === $hex ? ' ativa' : '';
        ?>
        <button type="button" class="rev-cor-bola<?= $ativa ?>" data-cor="<?= $hex ?>"
                style="background:<?= $hex ?>" title="<?= htmlspecialchars($nome) ?>" aria-label="<?= htmlspecialchars($nome) ?>"></button>
        <?php endforeach; ?>
        <label class="rev-cor-custom" title="Escolher outra cor">
          <i class="bi bi-eyedropper"></i>
          <input type="color" id="revCorCustom" value="<?= htmlspecialchars($accentAtual) ?>">
        </label>
      </div>
      <span class="rev-cor-nota">Dá pra trocar quando quiser em <b>Minha Conta</b>.</span>
    </div>

    <div class="rev-erro" id="revErro"></div>
    <div class="rev-actions">
      <button type="button" id="revSalvar"><i class="bi bi-check-lg me-1"></i>Confirmar e continuar</button>
    </div>
  </div>
</div>
<script>
(function () {
  let revFotoBase64 = '';
  const erro = document.getElementById('revErro');
  const btn = document.getElementById('revSalvar');

  // Cor de destaque: aplica na hora em --red. Todo o resto do tema deriva
  // dessa variável, então a página inteira já muda por trás do popup — é o
  // jeito de mostrar o recurso em vez de só descrever.
  const corPadrao = '<?= htmlspecialchars(strtolower((string)($user['accent_color'] ?? '#fc0025')), ENT_QUOTES, 'UTF-8') ?>';
  let revCor = corPadrao;

  function revAplicarCor(hex) {
    revCor = hex;
    document.documentElement.style.setProperty('--red', hex);
    document.querySelectorAll('.rev-cor-bola').forEach(b => {
      b.classList.toggle('ativa', b.dataset.cor === hex);
    });
  }

  document.getElementById('revCores')?.addEventListener('click', (e) => {
    const bola = e.target.closest('.rev-cor-bola');
    if (bola) revAplicarCor(bola.dataset.cor);
  });
  document.getElementById('revCorCustom')?.addEventListener('input', (e) => {
    revAplicarCor(e.target.value.toLowerCase());
  });

  // Trava o scroll do dashboard atrás do modal (o modal rola sozinho).
  document.body.style.overflow = 'hidden';

  document.getElementById('revLogoInput')?.addEventListener('change', (e) => {
    const file = e.target.files && e.target.files[0];
    if (!file) return;
    if (file.size > 3 * 1024 * 1024) {
      erro.textContent = 'A imagem precisa ter no máximo 3 MB.';
      erro.style.display = 'block';
      e.target.value = '';
      return;
    }
    const reader = new FileReader();
    reader.onload = (ev) => {
      revFotoBase64 = ev.target.result;
      document.getElementById('revLogoPreview').src = revFotoBase64;
      erro.style.display = 'none';
    };
    reader.readAsDataURL(file);
  });

  btn?.addEventListener('click', async () => {
    erro.style.display = 'none';
    const payload = {
      action: 'sprint_review',
      name: document.getElementById('revTeamName').value.trim(),
      city: document.getElementById('revCity').value.trim(),
      mascot: document.getElementById('revMascot').value.trim(),
      gm_name: document.getElementById('revGm').value.trim(),
      email: document.getElementById('revEmail').value.trim(),
      photo_url: revFotoBase64,
    };

    if (!payload.name || !payload.city || !payload.mascot || !payload.gm_name || !payload.email) {
      erro.textContent = 'Preencha todos os campos antes de continuar.';
      erro.style.display = 'block';
      return;
    }
    btn.disabled = true;
    try {
      const res = await fetch('/api/team.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload),
      });
      const data = await res.json();
      if (!res.ok || data.error) throw new Error(data.error || 'Erro ao salvar.');

      // A cor é do usuário, não do time — vai por outra rota. Se falhar, não
      // segura a revisão: os dados do time já foram salvos e a cor pode ser
      // ajustada depois em Minha Conta.
      if (revCor !== corPadrao) {
        try {
          await fetch('/api/user.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ accent_color: revCor }),
          });
        } catch (e) { /* silencioso de propósito */ }
      }

      window.location.reload();
    } catch (e) {
      erro.textContent = e.message;
      erro.style.display = 'block';
      btn.disabled = false;
    }
  });
})();
</script>
<?php endif; ?>

<?php if ($precisaAtualizarElenco || $precisaLogo): ?>
<!-- Cobrancas que aparecem a cada carregamento ate o GM resolver (o servidor
     decide, "Agora não" só fecha aquela visita) -->
<style>
.upd-overlay{position:fixed;inset:0;z-index:5000;background:rgba(0,0,0,.72);backdrop-filter:blur(4px);
  display:flex;align-items:center;justify-content:center;padding:20px}
.upd-box{width:100%;max-width:440px;background:var(--panel);border:1px solid var(--border-md);
  border-radius:var(--radius);padding:28px 26px;text-align:center;box-shadow:0 30px 80px -30px rgba(0,0,0,.7)}
.upd-icon{width:60px;height:60px;border-radius:50%;background:var(--red-soft);color:var(--red);
  display:flex;align-items:center;justify-content:center;font-size:26px;margin:0 auto 16px}
.upd-box h2{font-size:19px;font-weight:800;margin-bottom:8px}
.upd-box p{font-size:13.5px;color:var(--text-2);line-height:1.6;margin-bottom:6px}
.upd-warn{margin:14px 0 18px;padding:10px 14px;border-radius:var(--radius-sm);font-size:12.5px;
  background:rgba(245,158,11,.10);border:1px solid rgba(245,158,11,.30);color:#f59e0b}
.upd-actions{display:flex;gap:10px;flex-wrap:wrap}
.upd-actions a,.upd-actions button{flex:1;min-width:130px;padding:11px 16px;border-radius:var(--radius-sm);
  font-family:var(--font);font-size:13.5px;font-weight:700;cursor:pointer;text-decoration:none;
  display:inline-flex;align-items:center;justify-content:center;gap:7px}
.upd-go{background:var(--red);border:none;color:#fff}
.upd-later{background:transparent;border:1px solid var(--border-md);color:var(--text-2)}
.upd-later:hover{color:var(--text)}
</style>
<?php if ($precisaLogo): ?>
<div class="upd-overlay" id="logoOverlay" role="dialog" aria-modal="true" aria-labelledby="logoTitle">
  <div class="upd-box">
    <div class="upd-icon"><i class="bi bi-image"></i></div>
    <h2 id="logoTitle">Coloque a logo do seu time</h2>
    <p>Seu time ainda está com a logo padrão do FBA. Suba o escudo de verdade pra aparecer certo pra todo mundo — no Timeline, nos confrontos, em todo lugar.</p>
    <div class="upd-actions">
      <a href="/settings.php#sec-time" class="upd-go"><i class="bi bi-arrow-right-circle"></i>Colocar logo agora</a>
      <button type="button" class="upd-later" id="logoLater">Agora não</button>
    </div>
  </div>
</div>
<script>
  document.getElementById('logoLater')?.addEventListener('click', () => {
    document.getElementById('logoOverlay')?.remove();
  });
</script>
<?php endif; ?>
<?php if ($precisaAtualizarElenco): ?>
<div class="upd-overlay" id="updOverlay" role="dialog" aria-modal="true" aria-labelledby="updTitle">
  <div class="upd-box">
    <div class="upd-icon"><i class="bi bi-clipboard-data"></i></div>
    <h2 id="updTitle">Atualize seu elenco</h2>
    <p>O draft da temporada <?= (int)($temporadaPendente['season_number'] ?? 0) ?> acabou. Antes de seguir, atualize OVR, idade e skills do seu time.</p>
    <div class="upd-warn"><i class="bi bi-exclamation-triangle-fill me-1"></i>Enquanto não atualizar, você não consegue enviar nem receber propostas de trade.</div>
    <div class="upd-actions">
      <a href="/atualizar-elenco.php" class="upd-go"><i class="bi bi-arrow-right-circle"></i>Atualizar agora</a>
      <button type="button" class="upd-later" id="updLater">Agora não</button>
    </div>
  </div>
</div>
<script>
  // "Agora não" só fecha nesta visita — a cobrança volta no próximo carregamento,
  // porque o que decide é o servidor (o elenco ainda não foi atualizado).
  document.getElementById('updLater')?.addEventListener('click', () => {
    document.getElementById('updOverlay')?.remove();
  });
</script>
<?php endif; ?>
<?php endif; ?>

<?php if ($team && $queridoLeague !== ''): ?>
<!-- ── Queridômetro: popup de voto da temporada ── -->
<div class="quer-overlay" id="queridoOverlay" role="dialog" aria-modal="true" aria-labelledby="queridoTitle" style="display:none">
  <div class="quer-box">
    <button type="button" class="quer-close" id="queridoClose" aria-label="Fechar"><i class="bi bi-x-lg"></i></button>
    <div class="quer-head">
      <div class="quer-icon"><i class="bi bi-emoji-heart-eyes-fill"></i></div>
      <h2 id="queridoTitle">Queridômetro da <?= htmlspecialchars($queridoLeague) ?></h2>
    </div>

    <?php if ($precisaVotarQuerido): ?>
    <p class="quer-sub">Escolha um GM diferente pra cada categoria — não dá pra repetir nem votar em você mesmo. É um voto por temporada, então escolha com calma.</p>
    <?php if ($queridoBloqueados): ?>
      <?php /* ── UM ANO DE INTERVALO POR NOME ────────────────────────────
           Pedido do Marcos (10/10/2026). O aviso vem antes das listas porque
           o nome aparece lá riscado e cinza: sem a frase aqui em cima, a
           primeira reação é achar que bugou. */ ?>
      <?php /* O aviso fala em CATEGORIA porque é assim que o freio funciona:
           quem levou seu voto de MIP está fora só do MIP, e segue valendo
           nas outras quatro. Dizer "está de fora da votação", como estava
           aqui, descrevia uma regra que não é a que roda. */
        $qbCats = count($queridoBloqueados); ?>
      <p class="quer-sub quer-bloq-aviso">
        <i class="bi bi-hourglass-split"></i>
        Em <?= $qbCats === 1 ? 'uma categoria' : $qbCats . ' categorias' ?>
        o GM que levou seu voto na temporada passada fica de fora desta —
        o mesmo nome na mesma categoria só volta a valer na próxima. Nas
        outras categorias ele continua valendo.
      </p>
    <?php endif; ?>
    <div>
      <?php foreach (queridometroCategorias() as $catKey => $catLabel): ?>
      <div class="quer-field">
        <label for="quer-<?= $catKey ?>">
          <?= htmlspecialchars($catLabel) ?>
          <span tabindex="0" data-bs-toggle="tooltip" data-bs-placement="top"
                title="<?= htmlspecialchars(queridometroDescricoes()[$catKey] ?? '') ?>"
                style="cursor:help;text-transform:none;letter-spacing:0"><i class="bi bi-info-circle"></i></span>
        </label>
        <select id="quer-<?= $catKey ?>" data-cat="<?= $catKey ?>">
          <option value="">Escolha um GM...</option>
          <?php foreach ($queridoTimes as $tt):
            /* O nome continua na lista, desabilitado e com o motivo ao lado.
               Tirá-lo deixaria a pessoa procurando quem não está mais ali. */
            /* Bloqueado NESTA categoria — o mesmo nome segue livre nas
               outras, e é por isso que a conferência leva $catKey. */
            $bloq = isset($queridoBloqueados[$catKey][(int)$tt['id']]); ?>
          <option value="<?= (int)$tt['id'] ?>"<?= $bloq ? ' disabled' : '' ?>><?=
            htmlspecialchars((string)($tt['name'] ?? '')) ?><?= $bloq ? ' — você votou nele nesta categoria' : '' ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <?php endforeach; ?>
      <div class="quer-erro" id="queridoErro"></div>
      <div class="quer-actions">
        <button type="button" id="queridoSalvar"><i class="bi bi-check-lg me-1"></i>Confirmar votos</button>
      </div>
    </div>
    <?php else: ?>
    <div class="quer-ok">
      <i class="bi bi-check-circle-fill"></i>
      <p class="quer-sub" style="margin-top:0">Você já votou nesta temporada. O placar no card mostra o Top 3 de cada categoria — o voto reabre quando a temporada virar.</p>
    </div>
    <?php endif; ?>
  </div>
</div>
<script>
(function () {
  const overlay = document.getElementById('queridoOverlay');
  const jaVotou = <?= json_encode(!$precisaVotarQuerido) ?>;

  window.queridoAbrirModal = function () {
    if (overlay) overlay.style.display = 'flex';
  };
  function queridoFechar() {
    if (overlay) overlay.style.display = 'none';
  }
  document.getElementById('queridoClose')?.addEventListener('click', queridoFechar);
  overlay?.addEventListener('click', (e) => { if (e.target === overlay) queridoFechar(); });

  // Placar ao vivo: atualiza o Top 3 do card sozinho conforme os votos vão
  // chegando, sem precisar recarregar a página. Roda pra todo mundo, tenha
  // ou não votado nesta temporada.
  function queridoEscapeHtml(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }
  function queridoRenderTop3(cat, lista) {
    const el = document.getElementById('querido-top3-' + cat);
    if (!el) return;
    if (!lista || !lista.length) {
      el.innerHTML = '<span class="querido-vazio">Sem votos ainda essa temporada</span>';
      return;
    }
    el.innerHTML = lista.map(t => {
      const nome = queridoEscapeHtml((t.name || '').trim());
      const foto = t.photo_url && String(t.photo_url).trim() !== '' ? t.photo_url : '/img/default-avatar.png';
      return '<div class="querido-chip">'
        + '<img src="' + queridoEscapeHtml(foto) + '" alt="" onerror="this.src=\'/img/default-avatar.png\'">'
        + '<span class="querido-nome">' + nome + '</span>'
        + '<span class="querido-votos">' + (parseInt(t.votos, 10) || 0) + '</span>'
        + '</div>';
    }).join('');
  }
  async function queridoAtualizarPlacar() {
    try {
      const res = await fetch('/api/queridometro.php?action=estado');
      const data = await res.json();
      if (!data.success) return;
      Object.keys(data.top3 || {}).forEach(cat => queridoRenderTop3(cat, data.top3[cat]));
    } catch (e) { /* silencioso: só não atualiza dessa vez, tenta de novo no próximo ciclo */ }
  }
  setInterval(queridoAtualizarPlacar, 20000);

  document.querySelectorAll('.querido-cat [data-bs-toggle="tooltip"], .quer-field [data-bs-toggle="tooltip"]')
    .forEach(el => bootstrap.Tooltip.getOrCreateInstance(el, { trigger: 'hover focus' }));

  if (!jaVotou) {
    const categorias = <?= json_encode(array_keys(queridometroCategorias())) ?>;

    function queridoAtualizarDisponibilidade() {
      const selecionados = categorias.map(c => document.getElementById('quer-' + c)?.value).filter(v => v);
      categorias.forEach(c => {
        const sel = document.getElementById('quer-' + c);
        if (!sel) return;
        Array.from(sel.options).forEach(opt => {
          if (!opt.value) return;
          opt.disabled = selecionados.includes(opt.value) && sel.value !== opt.value;
        });
      });
    }
    categorias.forEach(c => {
      document.getElementById('quer-' + c)?.addEventListener('change', queridoAtualizarDisponibilidade);
    });

    const erro = document.getElementById('queridoErro');
    const btn = document.getElementById('queridoSalvar');
    btn?.addEventListener('click', async () => {
      erro.style.display = 'none';
      const votos = {};
      for (const c of categorias) {
        const v = document.getElementById('quer-' + c)?.value;
        if (!v) {
          erro.textContent = 'Escolha um GM pra todas as categorias.';
          erro.style.display = 'block';
          return;
        }
        votos[c] = parseInt(v, 10);
      }
      btn.disabled = true;
      try {
        const res = await fetch('/api/queridometro.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ action: 'votar', votos }),
        });
        const data = await res.json();
        if (!res.ok || !data.success) throw new Error(data.error || 'Erro ao votar.');
        window.location.reload();
      } catch (e) {
        erro.textContent = e.message;
        erro.style.display = 'block';
        btn.disabled = false;
      }
    });

    // Popup automático ao entrar — uma vez por temporada, até o time votar.
    window.queridoAbrirModal();
  }
})();
</script>
<?php endif; ?>

<?php if ($liveHoje): ?>
<script>
/* ── Card do dia de live ────────────────────────────────────────────────
   Copiar a lista dos times da tela, e abrir o card sozinho quando a venda
   dos slots começar. */
(function () {
  document.querySelectorAll('[data-copiar]').forEach(function (bt) {
    bt.addEventListener('click', async function () {
      var txt = bt.dataset.copiar || '', ok = false;
      try {
        await navigator.clipboard.writeText(txt);
        ok = true;
      } catch (e) {
        // clipboard só existe em contexto seguro, e o site é aberto por http
        // de vez em quando. O caminho velho ainda funciona lá.
        try {
          var ta = document.createElement('textarea');
          ta.value = txt;
          ta.style.position = 'fixed';
          ta.style.opacity = '0';
          document.body.appendChild(ta);
          ta.select();
          ok = document.execCommand('copy');
          ta.remove();
        } catch (e2) { ok = false; }
      }
      var antes = bt.innerHTML;
      bt.innerHTML = ok ? '<i class="bi bi-check2"></i> copiado' : '<i class="bi bi-x"></i> não deu';
      bt.classList.toggle('ok', ok);
      setTimeout(function () { bt.innerHTML = antes; bt.classList.remove('ok'); }, 1800);
    });
  });

  /* A contagem vem em SEGUNDOS do servidor (data-faltam), não de uma conta
     com o relógio local: quem estiver adiantado recarregaria antes da hora e
     veria um card que o servidor ainda não abriu. */
  /* Enquanto a venda está aberta, o card relê o estado a cada dez segundos:
     são oito vagas por ordem de chegada, e um card parado mostra vaga que já
     foi. Quando esgota, o atalho de comprar sai da tela. */
  var card = document.querySelector('.live-card');
  var cta  = card && card.querySelector('.live-cta');
  if (cta) {
    var parado = false;
    (function olhar() {
      setTimeout(async function () {
        if (parado) return;
        try {
          var r = await fetch('/api/slots-tela.php', { cache: 'no-store' });
          var d = await r.json();
          if (d && d.ok && d.live) {
            var conta = card.querySelector('.live-conta');
            if (conta) conta.textContent = d.vendidos + '/' + d.total;

            var times = card.querySelector('.live-times');
            if (times && d.lista.length) {
              times.innerHTML = d.lista.map(function (t) {
                return '<span class="live-time" title="' + t.cheio + '">' +
                       '<img src="' + t.logo + '" alt="" onerror="this.src=\'/img/default-team.png\'">' +
                       t.nome + '</span>';
              }).join('');
            }

            var bt = card.querySelector('.live-copiar');
            if (bt && d.copiar) bt.dataset.copiar = d.copiar;

            if (d.restam <= 0 || d.motivo === 'comecou' || d.motivo === 'live_passada') {
              cta.remove();
              parado = true;
              return;
            }
            cta.innerHTML = '<i class="bi bi-tv"></i> Pegar um slot — ' + d.restam +
                            ' livre' + (d.restam > 1 ? 's' : '');
          }
        } catch (e) { /* rede caiu: o card fica como está */ }
        olhar();
      }, 10000);
    })();
  }

  var espera = document.getElementById('liveEspera');
  if (!espera) return;
  var faltam = parseInt(espera.dataset.faltam || '0', 10);
  if (faltam <= 0) return;
  var original = espera.innerHTML;

  (function tick() {
    setTimeout(function () {
      faltam--;
      if (faltam <= 0) { location.reload(); return; }
      // Cronômetro só na reta final: faltando duas horas ele seria ruído no
      // meio do dashboard.
      if (faltam <= 600) {
        var m = Math.floor(faltam / 60), s = faltam % 60;
        espera.innerHTML = 'os slots abrem em <b>' + m + ':' + String(s).padStart(2, '0') + '</b>';
      } else {
        espera.innerHTML = original;
      }
      tick();
    }, 1000);
  })();
})();
</script>
<?php endif; ?>
<?php
/* ── O PALPITE DA EDIÇÃO ─────────────────────────────────────────────────
   Popup de uma vez só: some pra sempre quando a pessoa responde ou diz "agora
   não". Fica por trás da revisão obrigatória de edição (que não dá pra
   dispensar) — as duas juntas empilhariam dois popups, e a revisão vem antes.
   @see backend/previsao_edicao.php */
require_once __DIR__ . '/backend/previsao_edicao.php';
$previsao = (!$precisaRevisarSprint && $team)
    ? previsaoPendente($pdo, (int)($user['id'] ?? 0), (string)($team['league'] ?? ''))
    : null;
if ($previsao):
    $prevRotulos = [
        'sobe' => ['titulo' => 'Vão subir', 'curto' => 'Sobem', 'icone' => 'bi-arrow-up-circle-fill',   'dica' => 'Os 4 times que você acha que sobem de liga'],
        'cai'  => ['titulo' => 'Vão cair',  'curto' => 'Caem',  'icone' => 'bi-arrow-down-circle-fill', 'dica' => 'Os 4 times que você acha que caem de liga'],
        'top3' => ['titulo' => 'Top 3',     'curto' => 'Top 3', 'icone' => 'bi-trophy-fill',             'dica' => 'Os 3 times que você acha que terminam no pódio'],
    ];
?>
<style>
.prev-overlay{position:fixed;inset:0;z-index:5100;background:rgba(0,0,0,.82);backdrop-filter:blur(5px);
  display:flex;align-items:flex-start;justify-content:center;padding:20px 14px;overflow-y:auto}
.prev-box{width:100%;max-width:560px;background:var(--panel);border:1px solid var(--border-md);
  border-radius:var(--radius);box-shadow:0 30px 80px -30px rgba(0,0,0,.8);margin:auto;overflow:hidden}
.prev-head{padding:22px 22px 12px;display:flex;gap:12px;align-items:flex-start}
.prev-icon{width:42px;height:42px;flex-shrink:0;border-radius:50%;background:var(--red-soft);color:var(--red);
  display:flex;align-items:center;justify-content:center;font-size:19px}
.prev-head h2{font-size:18px;font-weight:800;margin:0 0 4px}
.prev-head p{font-size:12.5px;color:var(--text-2);line-height:1.55;margin:0}
.prev-contagem{position:sticky;top:0;z-index:2;display:flex;gap:8px;flex-wrap:wrap;padding:10px 22px;
  background:var(--panel);border-top:1px solid var(--border);border-bottom:1px solid var(--border)}
.prev-chip{display:inline-flex;align-items:center;gap:6px;font-size:12px;font-weight:700;padding:5px 11px;border-radius:999px;
  border:1px solid var(--border-md);color:var(--text-2);background:var(--panel-2)}
.prev-chip.completo{color:var(--text);border-color:currentColor}
.prev-chip[data-bloco=sobe].completo{color:#22c55e}
.prev-chip[data-bloco=cai].completo{color:#ef4444}
.prev-chip[data-bloco=top3].completo{color:#f5c542}
.prev-lista{padding:6px 12px 4px}
.prev-linha{display:flex;align-items:center;gap:10px;padding:8px 10px;border-radius:var(--radius-sm);
  border:1px solid transparent}
.prev-linha.sel-sobe{background:rgba(34,197,94,.08);border-color:rgba(34,197,94,.30)}
.prev-linha.sel-cai{background:rgba(239,68,68,.08);border-color:rgba(239,68,68,.30)}
.prev-linha.sel-top3{background:rgba(245,197,66,.09);border-color:rgba(245,197,66,.35)}
.prev-linha img{width:30px;height:30px;object-fit:contain;border-radius:6px;background:var(--panel-2);flex-shrink:0}
.prev-nome{flex:1;min-width:0;font-size:13.5px;font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.prev-nome small{color:var(--text-3);font-weight:600;margin-left:6px;font-size:11px}
.prev-acoes{display:flex;gap:6px;flex-shrink:0}
.prev-btn{display:inline-flex;align-items:center;gap:5px;padding:6px 10px;border-radius:8px;border:1px solid var(--border-md);
  background:var(--panel-2);color:var(--text-2);font-family:var(--font);font-size:12px;font-weight:700;cursor:pointer}
.prev-btn:hover:not(:disabled){color:var(--text);border-color:var(--text-3)}
.prev-btn:disabled{opacity:.35;cursor:not-allowed}
.prev-btn[data-bloco=sobe].on{background:#22c55e;border-color:#22c55e;color:#06210f}
.prev-btn[data-bloco=cai].on{background:#ef4444;border-color:#ef4444;color:#2a0707}
.prev-btn[data-bloco=top3].on{background:#f5c542;border-color:#f5c542;color:#2a2105}
.prev-rodape{padding:14px 22px 18px;border-top:1px solid var(--border);background:var(--panel)}
.prev-erro{display:none;margin-bottom:10px;padding:9px 12px;border-radius:var(--radius-sm);font-size:12.5px;
  background:rgba(239,68,68,.10);border:1px solid rgba(239,68,68,.30);color:#ef4444}
.prev-botoes{display:flex;gap:10px}
.prev-enviar{flex:1;padding:12px 16px;border-radius:var(--radius-sm);background:var(--red);border:none;color:#fff;
  font-family:var(--font);font-size:14px;font-weight:700;cursor:pointer}
.prev-enviar:disabled{opacity:.45;cursor:not-allowed}
.prev-pular{padding:12px 16px;border-radius:var(--radius-sm);background:transparent;border:1px solid var(--border-md);
  color:var(--text-2);font-family:var(--font);font-size:13px;font-weight:700;cursor:pointer}
.prev-pular:hover{color:var(--text)}
.prev-nota{margin:10px 0 0;font-size:11.5px;color:var(--text-3);line-height:1.5}
@media (max-width:480px){
  .prev-btn span{display:none}
  .prev-btn{padding:7px 10px}
  .prev-head{padding:18px 16px 10px}
  .prev-contagem,.prev-rodape{padding-left:16px;padding-right:16px}
}
</style>

<div class="prev-overlay" id="prevOverlay" role="dialog" aria-modal="true" aria-labelledby="prevTitulo">
  <div class="prev-box">
    <div class="prev-head">
      <div class="prev-icon"><i class="bi bi-graph-up-arrow"></i></div>
      <div>
        <h2 id="prevTitulo">Seu palpite da edição</h2>
        <p>Na <b><?= htmlspecialchars($previsao['liga'], ENT_QUOTES, 'UTF-8') ?></b>,
           <?php if (isset($previsao['blocos']['top3'])): ?>
             quem você acha que fecha no <b>top 3</b> e quem <b>cai</b>.
           <?php elseif (isset($previsao['blocos']['cai'])): ?>
             quem você acha que <b>sobe</b> e quem <b>cai</b>.
           <?php else: ?>
             quem você acha que <b>sobe</b>.
           <?php endif; ?>
           Marque nos botões de cada time.</p>
      </div>
    </div>

    <div class="prev-contagem" id="prevContagem">
      <?php foreach ($previsao['blocos'] as $b => $n): ?>
        <span class="prev-chip" data-bloco="<?= $b ?>"><i class="bi <?= $prevRotulos[$b]['icone'] ?>"></i>
          <?= $prevRotulos[$b]['curto'] ?> <span data-conta="<?= $b ?>">0</span>/<?= (int)$n ?></span>
      <?php endforeach; ?>
    </div>

    <div class="prev-lista" id="prevLista"></div>

    <div class="prev-rodape">
      <div class="prev-erro" id="prevErro"></div>
      <div class="prev-botoes">
        <button type="button" class="prev-enviar" id="prevEnviar" disabled>Enviar palpite</button>
        <button type="button" class="prev-pular" id="prevPular">Agora não</button>
      </div>
      <p class="prev-nota"><i class="bi bi-incognito"></i> <b>O voto é secreto.</b> Ninguém vê o que você escolheu, nem a organização — só o total de cada time. Isso aparece uma vez só, e um time não pode estar em dois grupos.</p>
    </div>
  </div>
</div>

<script>
(function () {
  var D = <?= json_encode(['blocos' => $previsao['blocos'], 'times' => $previsao['times'], 'rotulos' => $prevRotulos],
                           JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  var overlay = document.getElementById('prevOverlay');
  var lista = document.getElementById('prevLista');
  var enviar = document.getElementById('prevEnviar');
  var erro = document.getElementById('prevErro');
  var meuTime = <?= (int)($team['id'] ?? 0) ?>;
  var escolha = {};            // time_id -> bloco
  var blocos = Object.keys(D.blocos);
  var limite = D.blocos;

  function conta(b) { var n = 0; for (var k in escolha) if (escolha[k] === b) n++; return n; }

  function atualizar() {
    var tudo = true;
    blocos.forEach(function (b) {
      var n = conta(b);
      var el = document.querySelector('[data-conta="' + b + '"]');
      if (el) el.textContent = n;
      var chip = document.querySelector('.prev-chip[data-bloco="' + b + '"]');
      if (chip) chip.classList.toggle('completo', n === limite[b]);
      if (n !== limite[b]) tudo = false;
    });
    lista.querySelectorAll('.prev-linha').forEach(function (li) {
      var id = li.dataset.id, atual = escolha[id] || null;
      li.className = 'prev-linha' + (atual ? ' sel-' + atual : '');
      li.querySelectorAll('.prev-btn').forEach(function (btn) {
        var b = btn.dataset.bloco, on = atual === b;
        btn.classList.toggle('on', on);
        btn.setAttribute('aria-pressed', on ? 'true' : 'false');
        // Bloco cheio não aceita mais gente — só deixa tirar quem já está nele.
        btn.disabled = !on && conta(b) >= limite[b];
      });
    });
    enviar.disabled = !tudo;
  }

  D.times.forEach(function (t) {
    var li = document.createElement('div');
    li.className = 'prev-linha';
    li.dataset.id = t.id;
    var img = document.createElement('img');
    img.src = t.escudo; img.alt = ''; img.loading = 'lazy';
    img.onerror = function () { this.onerror = null; this.src = '/img/default-team.png'; };
    var nome = document.createElement('div');
    nome.className = 'prev-nome';
    nome.textContent = t.nome;
    if (t.id === meuTime) { var s = document.createElement('small'); s.textContent = 'seu time'; nome.appendChild(s); }
    var acoes = document.createElement('div');
    acoes.className = 'prev-acoes';
    blocos.forEach(function (b) {
      var r = D.rotulos[b];
      var btn = document.createElement('button');
      btn.type = 'button'; btn.className = 'prev-btn'; btn.dataset.bloco = b;
      btn.title = r.titulo;
      btn.innerHTML = '<i class="bi ' + r.icone + '"></i><span>' + r.curto + '</span>';
      btn.addEventListener('click', function () {
        // Tocar de novo no mesmo botão tira; tocar em outro troca de grupo.
        if (escolha[t.id] === b) delete escolha[t.id]; else escolha[t.id] = b;
        erro.style.display = 'none';
        atualizar();
      });
      acoes.appendChild(btn);
    });
    li.appendChild(img); li.appendChild(nome); li.appendChild(acoes);
    lista.appendChild(li);
  });
  atualizar();

  function fechar() { overlay.parentNode && overlay.parentNode.removeChild(overlay); }
  function falha(msg) { erro.textContent = msg; erro.style.display = 'block'; }

  function post(corpo) {
    return fetch('/api/previsao-edicao.php', {
      method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(corpo)
    }).then(function (r) { return r.json().catch(function () { return { success: false, error: 'Resposta inválida do servidor.' }; }); });
  }

  enviar.addEventListener('click', function () {
    enviar.disabled = true;
    var picks = {};
    blocos.forEach(function (b) { picks[b] = []; });
    for (var id in escolha) picks[escolha[id]].push(parseInt(id, 10));
    post({ action: 'salvar', picks: picks }).then(function (d) {
      if (d.success) { fechar(); return; }
      falha(d.error || 'Não deu pra salvar agora. Tente de novo.');
      atualizar();
    }).catch(function () { falha('Sem conexão. Tente de novo.'); atualizar(); });
  });

  document.getElementById('prevPular').addEventListener('click', function () {
    post({ action: 'pular' }).then(function () { fechar(); }).catch(function () { fechar(); });
  });
})();
</script>
<?php endif; ?>
</body>
</html>