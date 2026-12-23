<?php
header('Content-Type: application/json');

require_once dirname(__DIR__) . '/backend/auth.php';
require_once dirname(__DIR__) . '/backend/db.php';
require_once dirname(__DIR__) . '/backend/helpers.php'; // congelarRankingDaSprint()
require_once dirname(__DIR__) . '/backend/checklist_temporada.php';
require_once dirname(__DIR__) . '/backend/playoff_series.php';   // salvarPlayoffSeries()
require_once dirname(__DIR__) . '/backend/pontuacao_ranking.php'; // a régua de pontos do ranking
require_once dirname(__DIR__) . '/backend/pontos_parciais.php';   // pontuação ao vivo da temporada em andamento
require_once dirname(__DIR__) . '/backend/loteria_grupos.php';    // colunas e grupos da loteria
require_once dirname(__DIR__) . '/backend/draft_swaps.php';       // draftAbertoDaLiga()
require_once dirname(__DIR__) . '/backend/power_projecao.php';    // powerProjecaoGravar(): a projeção de cada temporada, guardada

$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];

$config = loadConfig();
$runPicksToken = (string)($config['app']['run_picks_token'] ?? (getenv('FBA_RUN_PICKS_TOKEN') ?: ''));
$providedRunPicksToken = (string)($_GET['token'] ?? '');
$hasValidRunPicksToken = $action === 'run_picks'
    && $runPicksToken !== ''
    && $providedRunPicksToken !== ''
    && hash_equals($runPicksToken, $providedRunPicksToken);

function columnExists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare("SHOW COLUMNS FROM `$table` LIKE ?");
    $stmt->execute([$column]);
    return (bool) $stmt->fetch();
}

$user = getUserSession();
if (!$user && !$hasValidRunPicksToken) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Não autenticado']);
    exit;
}

if (!$user && $hasValidRunPicksToken) {
    $user = ['id' => 0, 'user_type' => 'admin', 'name' => 'run_picks_token'];
}

// Libera o lock da sessão imediatamente após ler os dados do usuário.
// Isso evita bloqueios quando múltiplas requisições são feitas em paralelo
// (ex.: salvar histórico e, em seguida, carregar o histórico na aba).
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

function resolveSeasonYear(PDO $pdo, string $league): int {
    $currentYear = (int)date('Y');

    try {
        $hasSeasons = $pdo->query("SHOW TABLES LIKE 'seasons'")->fetch();
        if (!$hasSeasons) {
            return $currentYear;
        }

        $stmtIndexes = $pdo->query('SHOW INDEX FROM seasons');
        $hasYearUnique = false;
        $hasYearLeagueUnique = false;

        if ($stmtIndexes) {
            $uniqueIndexes = [];
            while ($index = $stmtIndexes->fetch(PDO::FETCH_ASSOC)) {
                if ((int)($index['Non_unique'] ?? 1) === 0) {
                    $keyName = $index['Key_name'] ?? '';
                    if (!isset($uniqueIndexes[$keyName])) {
                        $uniqueIndexes[$keyName] = [];
                    }
                    $uniqueIndexes[$keyName][] = $index['Column_name'] ?? '';
                }
            }

            foreach ($uniqueIndexes as $columns) {
                sort($columns);
                if (count($columns) === 1 && $columns[0] === 'year') {
                    $hasYearUnique = true;
                }
                if (count($columns) === 2 && in_array('year', $columns, true) && in_array('league', $columns, true)) {
                    $hasYearLeagueUnique = true;
                }
            }
        }

        $yearCandidate = $currentYear;

        if ($hasYearUnique) {
            $stmtMaxYear = $pdo->query('SELECT COALESCE(MAX(year), 0) as max_year FROM seasons');
            $maxYear = (int)($stmtMaxYear->fetch()['max_year'] ?? 0);
            $yearCandidate = max($yearCandidate, $maxYear + 1);
        }

        if ($hasYearLeagueUnique) {
            $stmtMaxLeagueYear = $pdo->prepare('SELECT COALESCE(MAX(year), 0) as max_year FROM seasons WHERE league = ?');
            $stmtMaxLeagueYear->execute([$league]);
            $maxLeagueYear = (int)($stmtMaxLeagueYear->fetch()['max_year'] ?? 0);
            $yearCandidate = max($yearCandidate, $maxLeagueYear + 1);
        }

        // Só empurra o ano pra frente se o banco de fato exigir ano único. Sem
        // o índice, sprints diferentes podem repetir o ano de propósito (um
        // ciclo novo recomeçando o calendário da liga).
        if ($hasYearUnique || $hasYearLeagueUnique) {
            $stmtExists = $pdo->prepare('SELECT COUNT(*) FROM seasons WHERE league = ? AND year = ?');
            while (true) {
                $stmtExists->execute([$league, $yearCandidate]);
                if ((int)$stmtExists->fetchColumn() === 0) {
                    break;
                }
                $yearCandidate++;
            }
        }

        return $yearCandidate;
    } catch (Exception $ignored) {
        // Mantém ano atual se não for possível inspecionar os índices
    }

    return $currentYear;
}

function resolveLeagueId(PDO $pdo, string $league): ?int
{
    try {
        $stmt = $pdo->prepare('SELECT id FROM leagues WHERE name = ? LIMIT 1');
        $stmt->execute([$league]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row && !empty($row['id']) ? (int)$row['id'] : null;
    } catch (Exception $e) {
        return null;
    }
}

function buildTeamsLeagueFilter(PDO $pdo, string $league): array
{
    if (columnExists($pdo, 'teams', 'league_id')) {
        $leagueId = resolveLeagueId($pdo, $league);
        if ($leagueId) {
            return [
                'clause' => 'league = ? OR league_id = ?',
                'params' => [$league, $leagueId]
            ];
        }
    }

    return [
        'clause' => 'league = ?',
        'params' => [$league]
    ];
}

function fetchLeagueTeams(PDO $pdo, string $league): array
{
    $filter = buildTeamsLeagueFilter($pdo, $league);
    $stmt = $pdo->prepare("SELECT id FROM teams WHERE {$filter['clause']}");
    $stmt->execute($filter['params']);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function ensureLeagueSprintDefaults(PDO $pdo): void
{
    try {
        // INSERT IGNORE: só semeia o padrão pra liga sem linha nenhuma ainda —
        // nunca sobrescreve um max_seasons já existente (seja o seed anterior ou
        // uma configuração manual feita em Admin).
        $pdo->exec("
            INSERT IGNORE INTO league_sprint_config (league, max_seasons) VALUES
            ('ELITE', 25),
            ('NEXT', 20),
            ('RISE', 15),
            ('ROOKIE', 15)
        ");
    } catch (Exception $e) {
        error_log('Erro ao garantir league_sprint_config: ' . $e->getMessage());
    }
}

function ensureSprintStartYear(PDO $pdo, array $sprint, ?int $requestedStartYear, ?int $currentSeasonYear = null, ?int $currentSeasonNumber = null): int
{
    $startYear = (int)($sprint['start_year'] ?? 0);

    // Sprint que ainda não tem nenhuma temporada não começou de verdade: o ano
    // que o admin informar em "Iniciar Edição" manda, mesmo que a linha já
    // tenha sido criada antes com outro ano. Com temporada já criada, o ano é
    // fixo — mexer nele bagunçaria os anos das temporadas existentes.
    if ($requestedStartYear && $requestedStartYear > 0 && $requestedStartYear !== $startYear) {
        $stmtTem = $pdo->prepare("SELECT COUNT(*) FROM seasons WHERE sprint_id = ?");
        $stmtTem->execute([$sprint['id']]);
        if ((int)$stmtTem->fetchColumn() === 0) {
            $pdo->prepare("UPDATE sprints SET start_year = ? WHERE id = ?")
                ->execute([$requestedStartYear, $sprint['id']]);
            return $requestedStartYear;
        }
    }

    if ($startYear > 0) {
        return $startYear;
    }

    if ($requestedStartYear && $requestedStartYear > 0) {
        $startYear = $requestedStartYear;
    } elseif ($currentSeasonYear && $currentSeasonNumber) {
        $startYear = $currentSeasonYear - $currentSeasonNumber + 1;
    } else {
        $startYear = (int)date('Y');
    }

    $stmtUpdate = $pdo->prepare("UPDATE sprints SET start_year = ? WHERE id = ?");
    $stmtUpdate->execute([$startYear, $sprint['id']]);

    return $startYear;
}

function calculateSeasonYear(int $startYear, int $seasonNumber): int
{
    return $startYear + $seasonNumber - 1;
}

/**
 * Congela a tática ativa de cada time da liga e desmarca "feito no jogo".
 *
 * O snapshot é o "antes": na temporada seguinte, o Admin compara a tática
 * atual com ele pra mostrar em vermelho o que o time mexeu. Sem isso não há
 * como saber o que mudou de uma temporada pra outra.
 */
function snapshotTaticasDaLiga(PDO $pdo, string $league): void
{
    $linhas = taticasAtivasDaLiga($pdo, $league);
    if (!$linhas) return;

    // O retrato do fim da regular sai de cena junto: a temporada virou, os
    // playoffs acabaram, e comparar com ele passaria a pintar de vermelho uma
    // diferença que não interessa mais a ninguém. A coluna pode não existir
    // ainda em instalação que nunca rodou as migrations — sem ela o resto do
    // snapshot continua funcionando, que é o que não pode faltar.
    $temOffs = columnExists($pdo, 'team_tactics', 'snapshot_offs_json');
    $upd = $pdo->prepare($temOffs
        ? "UPDATE team_tactics SET snapshot_json = ?, snapshot_offs_json = NULL, feito_no_jogo = 0
            WHERE team_id = ? AND slot = ?"
        : "UPDATE team_tactics SET snapshot_json = ?, feito_no_jogo = 0
            WHERE team_id = ? AND slot = ?");
    // As posições do elenco entram no retrato: mudar de posição depois acende vermelho no admin.
    require_once __DIR__ . '/../backend/tatica_posicoes.php';
    foreach ($linhas as $l) {
        $retrato = taticaCampos($l) + ['posicoes' => taticaPosicoesDoTime($pdo, (int)$l['team_id'])];
        $upd->execute([json_encode($retrato, JSON_UNESCAPED_UNICODE), (int)$l['team_id'], $l['slot']]);
    }
}

/**
 * Congela a tática de cada time no FIM DA TEMPORADA REGULAR.
 *
 * Sai quando o admin salva a classificação, e é o que permite separar as duas
 * táticas: a partir daqui, o que o time mexer é tática de playoff, e a tela do
 * admin passa a comparar contra este retrato em vez do da virada de temporada.
 * Antes disso as duas se misturavam — o card mostrava os 32 times iguais, sem
 * dizer quem tinha mexido pra decidir a série que ia começar.
 *
 * `feito_no_jogo` NÃO é zerado aqui de propósito: quem já foi aplicado no jogo
 * continua aplicado, e o que muda pros playoffs a tela avisa em vermelho.
 */
function snapshotTaticasOffs(PDO $pdo, string $league): void
{
    if (!columnExists($pdo, 'team_tactics', 'snapshot_offs_json')) return;
    $linhas = taticasAtivasDaLiga($pdo, $league);
    if (!$linhas) return;

    $upd = $pdo->prepare("UPDATE team_tactics SET snapshot_offs_json = ? WHERE team_id = ? AND slot = ?");
    require_once __DIR__ . '/../backend/tatica_posicoes.php';
    foreach ($linhas as $l) {
        $retrato = taticaCampos($l) + ['posicoes' => taticaPosicoesDoTime($pdo, (int)$l['team_id'])];
        $upd->execute([json_encode($retrato, JSON_UNESCAPED_UNICODE), (int)$l['team_id'], $l['slot']]);
    }
}

/** Os tipos de prêmio estendido. Bônus de cap na temporada seguinte, zero ponto. */
const PREMIOS_ESTENDIDOS = ['finals_mvp', 'all_nba_1', 'all_nba_2', 'all_nba_3', 'all_def_1', 'all_def_2'];

/**
 * Substitui os prêmios estendidos de uma temporada.
 *
 * `$tipos` é o escopo: só esses são apagados antes de gravar os novos. Existe
 * porque o preenchimento acontece em duas etapas — All-NBA e All-Defensive na
 * temporada regular, Finals MVP depois da Grande Final. Apagar os seis tipos a
 * cada salvamento faria a etapa 1 varrer o Finals MVP toda vez que alguém
 * voltasse pra corrigir uma posição.
 *
 * Escopo vazio = os seis, que é o que um salvamento com o formulário inteiro
 * na tela quer dizer.
 */
function substituirPremiosEstendidos(PDO $pdo, int $seasonId, $premios, $tipos): void
{
    $escopo = array_values(array_intersect(
        is_array($tipos) && $tipos ? array_map('strval', $tipos) : PREMIOS_ESTENDIDOS,
        PREMIOS_ESTENDIDOS
    ));
    if (!$escopo) return;

    $ph = implode(',', array_fill(0, count($escopo), '?'));
    $pdo->prepare("DELETE FROM season_awards WHERE season_id = ? AND award_type IN ($ph)")
        ->execute(array_merge([$seasonId], $escopo));

    if (!is_array($premios) || !$premios) return;
    $ins = $pdo->prepare("INSERT INTO season_awards (season_id, team_id, award_type, player_name) VALUES (?,?,?,?)");
    foreach ($premios as $ex) {
        $tp  = (string)($ex['award_type'] ?? '');
        $tid = (int)($ex['team_id'] ?? 0);
        $pn  = trim((string)($ex['player_name'] ?? ''));
        // Fora do escopo não entra: gravar um tipo que não foi apagado antes
        // criaria duplicata na próxima passada.
        if (!in_array($tp, $escopo, true) || $tid <= 0 || $pn === '') continue;
        $ins->execute([$seasonId, $tid, $tp, $pn]);
    }
}

/** As táticas ativas da liga, cruas — a base dos dois retratos acima. */
function taticasAtivasDaLiga(PDO $pdo, string $league): array
{
    $stmt = $pdo->prepare("
        SELECT tt.* FROM team_tactics tt
        JOIN teams t ON t.id = tt.team_id
        WHERE t.league = ? AND tt.is_active = 1
    ");
    $stmt->execute([$league]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/** Os campos que entram num retrato de tática. A lista mora só aqui. */
function taticaCampos(array $linha): array
{
    $campos = [
        'starter_1_id', 'starter_2_id', 'starter_3_id', 'starter_4_id', 'starter_5_id',
        'bench_1_id', 'bench_2_id', 'bench_3_id', 'gleague_1_id', 'gleague_2_id',
        'pace', 'offensive_rebound', 'offensive_aggression', 'defensive_focus',
        'defensive_rebound', 'rotation_style', 'game_style', 'offense_style',
        'rotation_players', 'veteran_focus', 'technical_model', 'playbook', 'notes',
    ];
    $snap = [];
    foreach ($campos as $c) $snap[$c] = $linha[$c] ?? null;
    return $snap;
}

/**
 * Os anos de pick que existem enquanto a liga está numa temporada.
 *
 * A janela começa no ANO CORRENTE. Começava no seguinte, e o efeito
 * aparecia toda virada de temporada: a pick do ano que acabava de começar
 * saía da janela e era apagada pela sincronização — justamente a pick do
 * draft que ainda ia acontecer. A liga entrava no draft sem ter o que
 * trocar por ele.
 *
 * O ano corrente ENTRA, e os $horizon anos futuros continuam os mesmos: a
 * janela ganha um ano em vez de deslizar. Fazê-la deslizar cortaria o ano
 * mais distante, e picks futuras já negociadas seriam apagadas.
 */
function getPickWindowYears(int $startYear, int $seasonNumber, int $maxSeasons, int $horizon = 5): array
{
    $windowStart = $startYear + $seasonNumber - 1;    // o ano desta temporada
    $windowEnd = $windowStart + $horizon;             // + os anos futuros de sempre

    if ($maxSeasons > 0) {
        $endYear = $startYear + $maxSeasons - 1;
        $lastPickYear = $endYear;

        if ($windowStart > $lastPickYear) {
            return [];
        }

        $windowEnd = min($windowEnd, $lastPickYear);
    }

    if ($windowEnd < $windowStart) {
        return [];
    }

    return range($windowStart, $windowEnd);
}

function syncAutoGeneratedPicks(PDO $pdo, string $league, array $teams, int $seasonId, array $targetYears, bool $reuseOutsideWindow = false): array
{
    $stats = ['created' => 0, 'renamed' => 0, 'deleted' => 0, 'kept' => 0, 'anos' => $targetYears];

    if (empty($teams) || empty($targetYears)) {
        return $stats;
    }

    /*
     * O ANO DO DRAFT ABERTO NÃO SE RECICLA.
     *
     * A janela começa no ano da temporada corrente. Quando a temporada avança
     * antes de o draft terminar — que é o normal, o draft acontece depois da
     * virada —, o ano que o draft está distribuindo cai fora da janela, e cada
     * pick PRÓPRIA daquele ano era realocada para um ano futuro ou apagada.
     *
     * Só as picks trocadas escapavam, porque a troca marca auto_generated = 0.
     * O efeito na tela era exatamente esse: na Trade Machine o time via as
     * escolhas do draft em andamento que tinha COMPRADO, e não via a própria.
     *
     * Incluir o ano na janela basta: ele passa a ser um alvo ocupado, e o
     * laço de baixo conta a pick como mantida em vez de sobra.
     */
    $anoDoDraft = 0;
    try {
        $draftAberto = draftAbertoDaLiga($pdo, $league);
        $anoDoDraft = (int)($draftAberto['ano'] ?? 0);
        if ($anoDoDraft > 0 && in_array($anoDoDraft, $targetYears, true)) {
            $anoDoDraft = 0;   // já está na janela, nada de especial a fazer
        }
        if ($anoDoDraft > 0) $stats['anos'] = array_merge([$anoDoDraft], $targetYears);
    } catch (Throwable $e) {
        error_log('[seasons/picks_do_draft_aberto] ' . $e->getMessage());
    }

    $minTarget = min($targetYears);
    $maxTarget = max($targetYears);

    $teamFilter = buildTeamsLeagueFilter($pdo, $league);
    $stmtSelect = $pdo->prepare("
        SELECT * FROM picks
        WHERE original_team_id = ? AND round = ? AND team_id IN (SELECT id FROM teams WHERE {$teamFilter['clause']})
        ORDER BY season_year ASC, id ASC
    ");
    $stmtUpdate = $pdo->prepare("UPDATE picks SET season_year = ?, season_id = ?, auto_generated = 1 WHERE id = ?");
    $stmtInsert = $pdo->prepare("
        INSERT INTO picks (team_id, original_team_id, season_year, round, season_id, auto_generated, last_owner_team_id)
        VALUES (?, ?, ?, ?, ?, 1, ?)
    ");
    $stmtDelete = $pdo->prepare("DELETE FROM picks WHERE id = ?");

    foreach ($teams as $team) {
        foreach (['1', '2'] as $round) {
            $params = array_merge([$team['id'], $round], $teamFilter['params']);
            $stmtSelect->execute($params);
            $allPicks = $stmtSelect->fetchAll(PDO::FETCH_ASSOC);

            $occupiedYears = [];
            foreach ($allPicks as $pick) {
                $occupiedYears[(int)$pick['season_year']] = $pick;
            }

            $autoPicks = array_values(array_filter($allPicks, function ($p) use ($reuseOutsideWindow, $minTarget, $maxTarget) {
                if ((int)($p['auto_generated'] ?? 0) !== 1) {
                    return false;
                }

                if ($reuseOutsideWindow) {
                    return true;
                }

                $year = (int)$p['season_year'];
                return $year >= $minTarget && $year <= $maxTarget;
            }));

            $autoPicksOutside = [];
            if (!$reuseOutsideWindow) {
                foreach ($allPicks as $pick) {
                    if ((int)($pick['auto_generated'] ?? 0) === 1) {
                        $year = (int)$pick['season_year'];
                        if ($year < $minTarget || $year > $maxTarget) {
                            $autoPicksOutside[] = $pick;
                        }
                    }
                }
            }

            /*
             * A pick do ano que o draft está distribuindo sai das duas listas
             * de sobra. Em $autoPicks ela seria candidata a ser realocada pra
             * outro ano; em $autoPicksOutside ela seria APAGADA, por estar
             * fora da janela — que é como ela sumia antes de tudo isso.
             * Ela não é sobra: é a escolha que está prestes a acontecer.
             */
            if ($anoDoDraft > 0) {
                $naoEDoDraft = fn($p) => (int)$p['season_year'] !== $anoDoDraft;
                $autoPicks = array_values(array_filter($autoPicks, $naoEDoDraft));
                $autoPicksOutside = array_values(array_filter($autoPicksOutside, $naoEDoDraft));
            }

            $usedAutoIds = [];

            /*
             * O ANO DO DRAFT ABERTO É INTOCÁVEL, E NÃO CANIBALIZA NINGUÉM.
             *
             * Ele fica FORA de $targetYears de propósito. Quando eu o coloquei
             * lá dentro, ele virou um alvo a preencher — e como é mais antigo
             * que a janela, entrava primeiro no laço: o "candidato" era a pick
             * do ano seguinte, que era REALOCADA pra trás. Pior, $occupiedYears
             * não era limpo no ano de origem, então esse ano continuava
             * marcado como ocupado e ficava vazio para sempre. Foi assim que
             * as picks de 2027 sumiram: viraram picks de 2026.
             *
             * O que ele precisa é só de proteção: a pick daquele ano, se
             * existir, não é sobra pra realocar nem pra apagar; se não
             * existir, nasce uma nova — nunca tirada de outro ano.
             */
            if ($anoDoDraft > 0) {
                if (isset($occupiedYears[$anoDoDraft])) {
                    if ((int)$occupiedYears[$anoDoDraft]['auto_generated'] === 1) {
                        $usedAutoIds[] = (int)$occupiedYears[$anoDoDraft]['id'];
                        $stats['kept']++;
                    }
                } else {
                    $stmtInsert->execute([$team['id'], $team['id'], $anoDoDraft, $round, $seasonId, $team['id']]);
                    $stats['created']++;
                }
            }

            foreach ($targetYears as $year) {
                if (isset($occupiedYears[$year])) {
                    if ((int)$occupiedYears[$year]['auto_generated'] === 1) {
                        $usedAutoIds[] = (int)$occupiedYears[$year]['id'];
                        $stats['kept']++;
                    }
                    continue;
                }

                $candidate = null;
                foreach ($autoPicks as $pick) {
                    if (!in_array((int)$pick['id'], $usedAutoIds, true)) {
                        $candidate = $pick;
                        break;
                    }
                }

                if ($candidate) {
                    $stmtUpdate->execute([$year, $seasonId, $candidate['id']]);
                    $usedAutoIds[] = (int)$candidate['id'];
                    // O ano DE ONDE ela saiu deixa de estar ocupado. Sem isto,
                    // realocar deixava um buraco permanente: o ano de origem
                    // seguia marcado, o laço o pulava como "mantido", e
                    // ninguém era criado no lugar.
                    unset($occupiedYears[(int)$candidate['season_year']]);
                    $candidate['season_year'] = $year;
                    $occupiedYears[$year] = $candidate;
                    $stats['renamed']++;
                } else {
                    $stmtInsert->execute([$team['id'], $team['id'], $year, $round, $seasonId, $team['id']]);
                    $stats['created']++;
                }
            }

            foreach ($autoPicks as $pick) {
                if (!in_array((int)$pick['id'], $usedAutoIds, true)) {
                    $stmtDelete->execute([$pick['id']]);
                    $stats['deleted']++;
                }
            }

            foreach ($autoPicksOutside as $pick) {
                $stmtDelete->execute([$pick['id']]);
                $stats['deleted']++;
            }
        }
    }

    return $stats;
}

$pdo = db();
// Garante que a tabela de configuração esteja com os valores atualizados
ensureLeagueSprintDefaults($pdo);

// ==================== ADMIN ONLY ACTIONS ====================
$adminActions = ['create_season', 'end_season', 'start_draft', 'end_draft', 'add_draft_player',
                 'update_draft_player', 'edit_draft_player', 'delete_draft_player', 'clear_draft_pool', 'assign_draft_pick',
                 'set_standings', 'set_playoff_results', 'set_awards', 'reset_teams', 'reset_sprint',
                 'adjust_picks', 'run_picks', 'register_pontuacao', 'advance_season', 'finalize_sprint',
                 'resync_season_points', 'audit_points_integrity', 'recalculate_points_check', 'debug_team_season_raw',
                 'save_temporada_regular', 'registro_rascunho', 'salvar_rascunho',
                 'recalcular_pontos_campanha'];

/**
 * A liga sobre a qual a ação age: pela temporada (season_id, na URL ou no
 * corpo) ou pelo campo league. Vazio quando não dá pra saber.
 */
function seasonsLigaDaAcao(PDO $pdo): string
{
    static $liga = null;
    if ($liga !== null) return $liga;
    $corpo = json_decode((string)file_get_contents('php://input'), true);
    $corpo = is_array($corpo) ? $corpo : [];
    $liga = strtoupper(trim((string)($_GET['league'] ?? $_POST['league'] ?? $corpo['league'] ?? '')));
    $sid = (int)($_GET['season_id'] ?? $_POST['season_id'] ?? $corpo['season_id'] ?? 0);
    if ($sid > 0) {
        try {
            $st = $pdo->prepare('SELECT league FROM seasons WHERE id = ?');
            $st->execute([$sid]);
            $daTemporada = strtoupper((string)($st->fetchColumn() ?: ''));
            if ($daTemporada !== '') $liga = $daTemporada;   // a temporada manda
        } catch (Throwable $e) {}
    }
    return $liga;
}

/**
 * ADMIN GERAL OU ADMIN DA LIGA DA AÇÃO.
 *
 * Era só user_type = 'admin': admin de liga abria o card Pontuação, preenchia
 * tudo e levava "Apenas administradores" no Salvar (11/09/2026). O critério
 * passa a ser o do resto do painel — quem administra a liga daquela temporada
 * pode registrar nela; de outra liga, não.
 */
function seasonsEhAdminDaLiga(PDO $pdo, ?array $user): bool
{
    if (($user['user_type'] ?? 'jogador') === 'admin') return true;
    if (empty($user['id'])) return false;
    $liga = seasonsLigaDaAcao($pdo);
    if ($liga === '') return false;
    if (!function_exists('getAdminLeagues')) require_once __DIR__ . '/../backend/auth.php';
    return in_array($liga, getAdminLeagues($pdo, (int)$user['id']), true);
}

if (in_array($action, $adminActions) && !seasonsEhAdminDaLiga($pdo, $user ?? null)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Apenas administradores']);
    exit;
}

/**
 * Sincroniza team_season_points com a soma de pontos de team_ranking_points
 * (regular_season + playoff + awards) para a temporada/liga indicada.
 * Chamada após set_standings e save_history para manter o card "Pontuação" atualizado.
 */
function syncTeamSeasonPoints(PDO $pdo, int $seasonId, string $league, int $sprintNumber, int $seasonNumber): void {
    // Pontos já gravados para esta temporada (necessário para calcular o delta em re-registros)
    $stmtOld = $pdo->prepare("SELECT team_id, points FROM team_season_points WHERE season_id = ?");
    $stmtOld->execute([$seasonId]);
    $oldPoints = [];
    foreach ($stmtOld->fetchAll(PDO::FETCH_ASSOC) as $r) $oldPoints[(int)$r['team_id']] = (int)$r['points'];

    $stmt = $pdo->prepare("
        SELECT trp.team_id,
               CONCAT(t.city, ' ', t.name) AS team_name,
               SUM(COALESCE(trp.regular_season_points, 0)) AS regular_points,
               SUM(COALESCE(trp.playoff_points,         0)) AS playoff_points_sum,
               SUM(COALESCE(trp.awards_points,          0)) AS awards_points_sum,
               SUM(
                   COALESCE(trp.regular_season_points, 0) +
                   COALESCE(trp.playoff_points,         0) +
                   COALESCE(trp.awards_points,          0)
               ) AS total_points
        FROM team_ranking_points trp
        LEFT JOIN teams t ON t.id = trp.team_id
        WHERE trp.season_id = ? AND trp.league = ?
        GROUP BY trp.team_id, t.city, t.name
        HAVING total_points > 0
    ");
    $stmt->execute([$seasonId, $league]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($rows)) return;

    // Garante que as colunas de detalhamento existem em team_season_points (mesmo padrao do history-points.php)
    foreach (['points_regular', 'points_playoffs', 'points_prizes'] as $col) {
        if (!columnExists($pdo, 'team_season_points', $col)) {
            $pdo->exec("ALTER TABLE team_season_points ADD COLUMN {$col} INT NOT NULL DEFAULT 0");
        }
    }

    $stmtUpsert = $pdo->prepare("
        INSERT INTO team_season_points
            (team_id, team_name, league, season_id, sprint_number, season_number, points, points_regular, points_playoffs, points_prizes)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            points           = VALUES(points),
            points_regular   = VALUES(points_regular),
            points_playoffs  = VALUES(points_playoffs),
            points_prizes    = VALUES(points_prizes),
            team_name        = VALUES(team_name),
            updated_at       = NOW()
    ");
    $newPoints = [];
    foreach ($rows as $row) {
        $tid = (int)$row['team_id'];
        $pts = (int)$row['total_points'];
        $newPoints[$tid] = $pts;
        $stmtUpsert->execute([
            $tid, $row['team_name'] ?? 'Time Desconhecido', $league, $seasonId, $sprintNumber, $seasonNumber,
            $pts, (int)$row['regular_points'], (int)$row['playoff_points_sum'], (int)$row['awards_points_sum'],
        ]);
    }

    /* QUEM PERDEU OS PONTOS TAMBÉM PRECISA SER ESCRITO.
       A consulta acima descarta quem ficou com zero, então um time que caiu
       do 9º pro 11º entre um registro e outro simplesmente não aparecia aqui
       — e continuava exibindo os pontos do registro anterior, com o
       detalhamento zerado e o total antigo. O acumulado já era corrigido
       pelo delta logo abaixo; faltava a linha da temporada. */
    if ($newPoints || $oldPoints) {
        $zerar = array_diff(array_keys($oldPoints), array_keys($newPoints));
        if ($zerar) {
            $ph = implode(',', array_fill(0, count($zerar), '?'));
            $pdo->prepare("UPDATE team_season_points
                              SET points = 0, points_regular = 0, points_playoffs = 0, points_prizes = 0, updated_at = NOW()
                            WHERE season_id = ? AND team_id IN ($ph)")
                ->execute(array_merge([$seasonId], array_values($zerar)));
        }
    }

    // Incrementa teams.ranking_points pelo delta (novo - antigo desta temporada).
    // Nunca recalcula do zero — o histórico é opcional e não afeta o acumulado.
    if (!columnExists($pdo, 'teams', 'ranking_points')) return;
    $stmtInc = $pdo->prepare("UPDATE teams SET ranking_points = GREATEST(0, COALESCE(ranking_points,0) + ?) WHERE id = ?");
    foreach (array_unique(array_merge(array_keys($newPoints), array_keys($oldPoints))) as $tid) {
        $delta = ($newPoints[$tid] ?? 0) - ($oldPoints[$tid] ?? 0);
        if ($delta !== 0) $stmtInc->execute([$delta, $tid]);
    }
}

/**
 * Recalcula teams.ranking_points como acumulado histórico de team_season_points.
 * Seguro para chamar múltiplas vezes — nunca duplica pontos.
 */
function recalcTeamsRankingPoints(PDO $pdo, string $league): void {
    if (!columnExists($pdo, 'teams', 'ranking_points')) return;
    // Recalcula como soma acumulada de todas as temporadas do time (idempotente).
    $pdo->prepare("
        UPDATE teams t
        SET t.ranking_points = COALESCE((
            SELECT SUM(tsp.points)
            FROM team_season_points tsp
            WHERE tsp.team_id = t.id
        ), 0)
        WHERE t.league = ?
    ")->execute([$league]);
}

/**
 * Deixa team_ranking_points com UMA linha por time/temporada.
 *
 * A tabela nasceu sem chave única em (team_id, season_id), mas metade do
 * código grava nela com `ON DUPLICATE KEY UPDATE` — que, sem a chave, nunca
 * dispara. Cada gravação virava uma linha NOVA, e como o total é a SOMA das
 * linhas da temporada, registrar a mesma temporada duas vezes dobrava os
 * pontos de todo mundo. Passava despercebido porque o caminho normal era
 * registrar uma vez só.
 *
 * Com o registro em duas etapas isso deixa de ser exceção: salvar a campanha,
 * corrigir uma posição e salvar de novo é o uso esperado. Então aqui as
 * duplicatas existentes são fundidas numa linha só (somando, pra não mudar
 * nenhum total já publicado) e a chave entra pra que o upsert passe a
 * funcionar como o código sempre supôs.
 *
 * Idempotente e barata depois da primeira vez: se a chave já existe, sai logo.
 */
function ensureRankingPointsSchema(PDO $pdo): void
{
    static $ok = false;
    if ($ok) return;
    // DDL comita sozinho no MySQL — nunca de dentro de uma transação.
    if ($pdo->inTransaction()) return;
    $ok = true;

    try {
        // A coluna de posição só existe no script de instalação; em banco
        // antigo ela nunca foi criada, e é por isso que set_standings
        // estourava com "Unknown column" em vez de gravar.
        if (!columnExists($pdo, 'team_ranking_points', 'regular_season_position')) {
            $pdo->exec("ALTER TABLE team_ranking_points ADD COLUMN regular_season_position INT NULL AFTER league");
        }

        $temChave = $pdo->query("SHOW INDEX FROM team_ranking_points WHERE Key_name = 'uq_trp_team_season'")->fetch();
        if ($temChave) return;

        // Funde as duplicatas antes da chave — com elas no lugar o ALTER falha.
        $dups = $pdo->query("SELECT team_id, season_id FROM team_ranking_points
                          GROUP BY team_id, season_id HAVING COUNT(*) > 1")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($dups as $d) {
            $st = $pdo->prepare("SELECT MIN(id) AS keeper,
                                        SUM(COALESCE(regular_season_points,0)) AS reg,
                                        MAX(COALESCE(playoff_champion,0)) AS pc,
                                        MAX(COALESCE(playoff_runner_up,0)) AS pr,
                                        MAX(COALESCE(playoff_conference_finals,0)) AS pcf,
                                        MAX(COALESCE(playoff_second_round,0)) AS psr,
                                        MAX(COALESCE(playoff_first_round,0)) AS pfr,
                                        SUM(COALESCE(playoff_points,0)) AS pp,
                                        SUM(COALESCE(awards_count,0)) AS ac,
                                        SUM(COALESCE(awards_points,0)) AS ap
                                   FROM team_ranking_points WHERE team_id = ? AND season_id = ?");
            $st->execute([$d['team_id'], $d['season_id']]);
            $m = $st->fetch(PDO::FETCH_ASSOC);
            if (!$m) continue;
            $pdo->prepare("UPDATE team_ranking_points
                              SET regular_season_points = ?, playoff_champion = ?, playoff_runner_up = ?,
                                  playoff_conference_finals = ?, playoff_second_round = ?, playoff_first_round = ?,
                                  playoff_points = ?, awards_count = ?, awards_points = ?
                            WHERE id = ?")
                ->execute([$m['reg'], $m['pc'], $m['pr'], $m['pcf'], $m['psr'], $m['pfr'],
                           $m['pp'], $m['ac'], $m['ap'], $m['keeper']]);
            $pdo->prepare("DELETE FROM team_ranking_points WHERE team_id = ? AND season_id = ? AND id <> ?")
                ->execute([$d['team_id'], $d['season_id'], $m['keeper']]);
        }

        $pdo->exec("ALTER TABLE team_ranking_points ADD UNIQUE KEY uq_trp_team_season (team_id, season_id)");
    } catch (Throwable $e) {
        // Sem a chave o comportamento volta a ser o de antes — errado, mas
        // não pior. Registrar pontuação não pode falhar por causa disto.
        error_log('[seasons] ensureRankingPointsSchema: ' . $e->getMessage());
    }
}

/**
 * O rascunho do registro de pontuação.
 *
 * O registro deixou de ser um formulário de uma sentada só: a temporada
 * regular é preenchida num dia e os playoffs no outro, e no meio disso a
 * pessoa fecha a aba. O localStorage já guardava algo, mas morre com o
 * navegador — trocar de máquina ou limpar o histórico custava o
 * preenchimento inteiro. Aqui o rascunho fica no banco, então ele
 * atravessa a troca de aparelho.
 *
 * `etapa` é o que a tela usa pra saber onde parou: 'regular' enquanto a
 * campanha ainda não foi salva, 'playoffs' depois que foi.
 */
function ensureRegistroRascunhoTable(PDO $pdo): void
{
    // DDL faz commit implícito no MySQL — nunca de dentro de transação.
    if ($pdo->inTransaction()) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS season_registro_rascunho (
        season_id  INT NOT NULL PRIMARY KEY,
        league     VARCHAR(20) NOT NULL,
        etapa      VARCHAR(20) NOT NULL DEFAULT 'regular',
        dados      LONGTEXT NULL,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    /* A ORDEM GERAL dos que ficaram fora dos playoffs (17º em diante).
       A posição por conferência não distingue o 15º de um lado do 15º do
       outro, e a loteria precisa dessa ordem pra montar os grupos de
       bolinhas. Fica numa coluna própria: `position` continua sendo a
       colocação na conferência, que é o que o chaveamento e a pontuação de
       seed usam. Nulo pra quem se classificou e pras temporadas antigas. */
    if (!$pdo->query("SHOW COLUMNS FROM season_standings LIKE 'overall_position'")->fetch()) {
        $pdo->exec("ALTER TABLE season_standings ADD COLUMN overall_position INT NULL AFTER position");
    }
}

/** Grava (ou atualiza) o rascunho de uma temporada. */
function salvarRegistroRascunho(PDO $pdo, int $seasonId, string $league, ?string $etapa, $dados): void
{
    ensureRegistroRascunhoTable($pdo);
    $json = is_string($dados) ? $dados : json_encode($dados, JSON_UNESCAPED_UNICODE);
    // Sem etapa informada, a que já está gravada continua valendo: o autosave
    // do formulário não pode empurrar quem já salvou a campanha de volta.
    if ($etapa === null) {
        $pdo->prepare("INSERT INTO season_registro_rascunho (season_id, league, etapa, dados)
                       VALUES (?, ?, 'regular', ?)
                       ON DUPLICATE KEY UPDATE league = VALUES(league), dados = VALUES(dados)")
            ->execute([$seasonId, $league, $json]);
        return;
    }
    $pdo->prepare("INSERT INTO season_registro_rascunho (season_id, league, etapa, dados)
                   VALUES (?, ?, ?, ?)
                   ON DUPLICATE KEY UPDATE league = VALUES(league), etapa = VALUES(etapa), dados = VALUES(dados)")
        ->execute([$seasonId, $league, $etapa, $json]);
}

const PLAYER_SKILL_COLS = ['skill_in','skill_mid','skill_3pt','skill_post_d','skill_per_d',
                           'skill_play','skill_reb','skill_athl','skill_iq','skill_pot'];

function ensurePlayerSeasonLogTable(PDO $pdo): void {
    // DDL comita sozinho no meio de uma transação (MySQL/MariaDB) — mesmo um
    // CREATE/ALTER que não muda nada, só de rodar. snapshotPlayersForSeason()
    // chama esta função de novo mais abaixo, e ela pode ser invocada de dentro
    // de uma transação já aberta por quem chamou (create_season, advance_season).
    // Quem abre a transação já tem que ter garantido o schema antes.
    if ($pdo->inTransaction()) return;

    $pdo->exec("CREATE TABLE IF NOT EXISTS player_season_log (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        player_id   INT NOT NULL,
        player_name VARCHAR(120),
        league      VARCHAR(20),
        season_id   INT,
        season_number INT,
        sprint_number INT,
        year        INT,
        team_id     INT,
        team_name   VARCHAR(200),
        ovr         INT,
        age         INT,
        position    VARCHAR(20),
        created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_player_season (player_id, season_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Pode já existir de uma instalação anterior sem as colunas de skill
    // (migrations.php cobre isso também — aqui é só reforço idempotente,
    // pra esta função nunca depender de ordem de execução das migrations).
    foreach (PLAYER_SKILL_COLS as $col) {
        $existe = $pdo->query("SHOW COLUMNS FROM player_season_log LIKE '{$col}'")->fetch();
        if (!$existe) $pdo->exec("ALTER TABLE player_season_log ADD COLUMN {$col} VARCHAR(3) NULL");
    }
}

/**
 * Congela OVR, idade, posição E as letras de skill do elenco na temporada.
 *
 * Chamada tanto ao avançar temporada (congela a que terminou) quanto ao criar
 * uma nova (semeia a que começa com os valores atuais dos jogadores — que já
 * são os mesmos de antes, porque skill/OVR/idade não têm reset nenhum entre
 * temporadas). Sem isso, um jogador que não mudou nada ficava sem entrada
 * nessa temporada na comparação do perfil, até o GM clicar em "Salvar
 * Atributos" na tela de atualizar elenco.
 *
 * As skills ficavam de fora daqui até esta correção — só a versão chamada
 * pela tela de atualizar elenco (api/player_stats.php, save_snapshot) as
 * gravava. Toda chamada automática (ex: advance_season) perdia essa parte.
 */
function snapshotPlayersForSeason(PDO $pdo, int $seasonId, string $league): void {
    ensurePlayerSeasonLogTable($pdo);

    $stmtS = $pdo->prepare("
        SELECT s.season_number, s.year, sp.sprint_number, sp.start_year
        FROM seasons s LEFT JOIN sprints sp ON s.sprint_id = sp.id
        WHERE s.id = ? LIMIT 1
    ");
    $stmtS->execute([$seasonId]);
    $s = $stmtS->fetch(PDO::FETCH_ASSOC);
    if (!$s) return;

    $seasonNumber = (int)($s['season_number'] ?? 0);
    $sprintNumber = (int)($s['sprint_number'] ?? 0);
    $year         = $s['year'] ?? $s['start_year'] ?? null;

    $skillSelect = implode(', ', array_map(fn($c) => "p.{$c}", PLAYER_SKILL_COLS));
    $stmtP = $pdo->prepare("
        SELECT p.id AS player_id, p.name AS player_name, p.ovr, p.age, p.position, {$skillSelect},
               t.id AS team_id, CONCAT(t.city, ' ', t.name) AS team_name
        FROM players p JOIN teams t ON p.team_id = t.id
        WHERE t.league = ?
    ");
    $stmtP->execute([$league]);
    $players = $stmtP->fetchAll(PDO::FETCH_ASSOC);

    $skillCols   = implode(', ', PLAYER_SKILL_COLS);
    $skillPh     = implode(', ', array_fill(0, count(PLAYER_SKILL_COLS), '?'));
    $skillUpdate = implode(', ', array_map(fn($c) => "{$c}=VALUES({$c})", PLAYER_SKILL_COLS));

    $ins = $pdo->prepare("
        INSERT INTO player_season_log
            (player_id, player_name, league, season_id, season_number, sprint_number, year, team_id, team_name, ovr, age, position, {$skillCols})
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, {$skillPh})
        ON DUPLICATE KEY UPDATE
            team_id=VALUES(team_id), team_name=VALUES(team_name),
            ovr=VALUES(ovr), age=VALUES(age), position=VALUES(position), {$skillUpdate}
    ");
    foreach ($players as $p) {
        $params = [
            (int)$p['player_id'], $p['player_name'], $league,
            $seasonId, $seasonNumber, $sprintNumber, $year,
            (int)$p['team_id'], $p['team_name'], (int)($p['ovr'] ?? 0), (int)($p['age'] ?? 0), $p['position'] ?? null,
        ];
        foreach (PLAYER_SKILL_COLS as $col) $params[] = $p[$col] ?? null;
        $ins->execute($params);
    }
}

/**
 * QUANTAS TEMPORADAS CADA JOGADOR JÁ DISPUTOU.
 *
 * `players.seasons_in_league` existia, era mostrada no perfil e no /jogadores,
 * e NUNCA era atualizada por ninguém: nascia 0 no draft e na free agency e
 * ficava 0 pra sempre. Os 1.773 jogadores das quatro ligas estavam todos
 * zerados, com três delas já tendo temporada concluída.
 *
 * A conta sai do `player_season_log`, que é o registro do que cada jogador
 * era em cada temporada — quem aparece no log de N temporadas CONCLUÍDAS
 * disputou N. Temporada em andamento não conta: ela ainda não foi disputada.
 *
 * RECALCULA em vez de incrementar, de propósito: incremento erra pra sempre
 * se rodar duas vezes ou deixar de rodar uma. Assim, rodar de novo não muda
 * nada, e uma correção no log se reflete sozinha na próxima virada.
 *
 * @param ?string $league Só uma liga, ou null pra todas.
 * @return int Quantos jogadores mudaram de número.
 */
function recalcularTemporadasNaLiga(PDO $pdo, ?string $league = null): int
{
    try {
        /* SHOW COLUMNS na mão: `columnExists()` mora em admin.php, free-agency.php
           e punicoes.php, mas NÃO neste arquivo — chamá-la aqui lançava
           "undefined function", o catch engolia e a função devolvia 0 como se
           não houvesse nada a corrigir. */
        if (!$pdo->query("SHOW COLUMNS FROM players LIKE 'seasons_in_league'")->fetch()) return 0;

        $sql = "UPDATE players p
                   SET p.seasons_in_league = (
                       SELECT COUNT(DISTINCT l.season_id)
                         FROM player_season_log l
                         JOIN seasons se ON se.id = l.season_id
                        WHERE l.player_id = p.id AND se.status = 'completed')
                 WHERE p.seasons_in_league <> (
                       SELECT COUNT(DISTINCT l.season_id)
                         FROM player_season_log l
                         JOIN seasons se ON se.id = l.season_id
                        WHERE l.player_id = p.id AND se.status = 'completed')";

        // Filtrar por liga é pelo time: jogador sem time não pertence a liga
        // nenhuma, e o número dele fica como está.
        $params = [];
        if ($league !== null) {
            $sql .= " AND p.team_id IN (SELECT id FROM teams WHERE league = ?)";
            $params[] = strtoupper($league);
        }

        $st = $pdo->prepare($sql);
        $st->execute($params);
        return $st->rowCount();
    } catch (Throwable $e) {
        error_log('[seasons] recalcularTemporadasNaLiga: ' . $e->getMessage());
        return 0;
    }
}

try {
    switch ($action) {
        // ========== ASSINATURA DE ESTADO (para auto-refresh de telas ao vivo) ==========
        // Combina o timestamp mais recente de mudança de temporada (seasons) com o
        // timestamp de mudança da janela de trocas (league_settings.trades_enabled).
        // Front-end faz polling e recarrega a tela quando a assinatura muda.
        case 'state_signature':
            $leagues = ['ELITE', 'NEXT', 'RISE', 'ROOKIE'];
            $signatures = [];
            $stmtSeason = $pdo->prepare("SELECT GREATEST(COALESCE(MAX(created_at),0), COALESCE(MAX(updated_at),0)) AS ts FROM seasons WHERE league = ?");
            $stmtSettings = $pdo->prepare("SELECT trades_enabled, updated_at FROM league_settings WHERE league = ?");
            foreach ($leagues as $lg) {
                $stmtSeason->execute([$lg]);
                $seasonTs = $stmtSeason->fetchColumn() ?: '';
                $stmtSettings->execute([$lg]);
                $settingsRow = $stmtSettings->fetch();
                $tradesEnabled = $settingsRow['trades_enabled'] ?? 1;
                $settingsTs = $settingsRow['updated_at'] ?? '';
                $signatures[$lg] = md5($seasonTs . '|' . $tradesEnabled . '|' . $settingsTs);
            }
            echo json_encode(['success' => true, 'signatures' => $signatures]);
            break;

        // ========== DEFINIR CLASSIFICAÇÃO (STANDINGS) E PONTOS DA TEMPORADA REGULAR ==========
        case 'set_standings':
            if ($method !== 'POST') throw new Exception('Método inválido');

            // Somente admin
            if (!seasonsEhAdminDaLiga($pdo, $user ?? null)) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Apenas administradores']);
                exit;
            }

            $input = json_decode(file_get_contents('php://input'), true);
            $seasonId = isset($input['season_id']) ? (int)$input['season_id'] : null;
            $standings = isset($input['standings']) && is_array($input['standings']) ? $input['standings'] : [];

            if (!$seasonId) throw new Exception('season_id é obrigatório');
            if (empty($standings)) throw new Exception('standings (array) é obrigatório');

            // Buscar liga da temporada
            $stmtSeason = $pdo->prepare("
                SELECT s.league, s.season_number,
                       COALESCE(sp.sprint_number, 1) AS sprint_number
                FROM seasons s
                LEFT JOIN sprints sp ON s.sprint_id = sp.id
                WHERE s.id = ?
            ");
            $stmtSeason->execute([$seasonId]);
            $seasonRow = $stmtSeason->fetch(PDO::FETCH_ASSOC);
            if (!$seasonRow) throw new Exception('Temporada não encontrada');
            $league       = $seasonRow['league'];
            $seasonNumber = (int)($seasonRow['season_number'] ?? 1);
            $sprintNumber = (int)($seasonRow['sprint_number'] ?? 1);

            // Garantir tabela season_standings
            $pdo->exec("CREATE TABLE IF NOT EXISTS season_standings (
                id INT AUTO_INCREMENT PRIMARY KEY,
                season_id INT NOT NULL,
                team_id INT NOT NULL,
                position INT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_season_team (season_id, team_id),
                INDEX idx_season_pos (season_id, position),
                FOREIGN KEY (season_id) REFERENCES seasons(id) ON DELETE CASCADE,
                FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

            $pdo->beginTransaction();
            try {
                // Limpar standings anteriores desta temporada
                $pdo->prepare('DELETE FROM season_standings WHERE season_id = ?')->execute([$seasonId]);

                // A régua mora em backend/pontuacao_ranking.php.
                $pointsByPosition = fn (int $pos): int => pontosPorPosicao($pos);

                $stmtInsertStanding = $pdo->prepare('INSERT INTO season_standings (season_id, team_id, position) VALUES (?, ?, ?)');

                // Inserir standings e atualizar pontos da temporada regular
                $stmtUpsertPoints = $pdo->prepare("INSERT INTO team_ranking_points (
                        team_id, season_id, league, regular_season_position, regular_season_points
                    ) VALUES (?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE 
                        league = VALUES(league),
                        regular_season_position = VALUES(regular_season_position),
                        regular_season_points = VALUES(regular_season_points)");

                // Aceita array de IDs (ordenado) ou array de objetos {team_id, position}
                $position = 1;
                foreach ($standings as $item) {
                    if (is_array($item)) {
                        $teamId = (int)($item['team_id'] ?? 0);
                        $pos = isset($item['position']) ? (int)$item['position'] : $position;
                    } else {
                        // item simples (id) indica ordem
                        $teamId = (int)$item;
                        $pos = $position;
                    }
                    if ($teamId <= 0) { $position++; continue; }

                    $stmtInsertStanding->execute([$seasonId, $teamId, $pos]);
                    $regularPoints = $pointsByPosition($pos);
                    $stmtUpsertPoints->execute([$teamId, $seasonId, $league, $pos, $regularPoints]);
                    $position++;
                }

                $pdo->commit();

                // Sincronizar team_season_points com o total acumulado
                syncTeamSeasonPoints($pdo, $seasonId, $league, $sprintNumber, $seasonNumber);

                echo json_encode(['success' => true, 'message' => 'Standings e pontos de temporada regular salvos']);
            } catch (Exception $e) {
                $pdo->rollBack();
                throw $e;
            }
            break;
        // ========== MOEDAS POR TEMPORADA ==========
        case 'season_coins':
            $seasonId = $_GET['season_id'] ?? null;
            if (!$seasonId) throw new Exception('Season ID não especificado');

            if ($method === 'GET') {
                // Buscar times da temporada
                $stmt = $pdo->prepare('SELECT league FROM seasons WHERE id = ?');
                $stmt->execute([$seasonId]);
                $season = $stmt->fetch();
                if (!$season) throw new Exception('Temporada não encontrada');
                $league = $season['league'];

                $stmtTeams = $pdo->prepare('SELECT id, city, name, moedas FROM teams WHERE league = ? ORDER BY city, name');
                $stmtTeams->execute([$league]);
                $teams = $stmtTeams->fetchAll(PDO::FETCH_ASSOC);

                echo json_encode(['success' => true, 'teams' => $teams, 'league' => $league]);
                break;
            }

            if ($method === 'POST') {
                if (!seasonsEhAdminDaLiga($pdo, $user ?? null)) {
                    http_response_code(403);
                    echo json_encode(['success' => false, 'error' => 'Apenas administradores']);
                    exit;
                }
                $data = json_decode(file_get_contents('php://input'), true);
                $updates = $data['updates'] ?? [];
                if (!is_array($updates) || empty($updates)) throw new Exception('Nenhuma atualização enviada');

                $pdo->beginTransaction();
                try {
                    foreach ($updates as $item) {
                        $teamId = $item['team_id'] ?? null;
                        $moedas = $item['moedas'] ?? null;
                        if (!$teamId || $moedas === null) continue;
                        $stmt = $pdo->prepare('UPDATE teams SET moedas = ? WHERE id = ?');
                        $stmt->execute([(int)$moedas, $teamId]);
                    }
                    $pdo->commit();
                } catch (Exception $e) {
                    $pdo->rollBack();
                    throw $e;
                }
                echo json_encode(['success' => true, 'message' => 'Moedas atualizadas']);
                break;
            }
            throw new Exception('Método não suportado');

        // ========== BUSCAR TEMPORADA ATUAL ==========
        case 'season_checklist':
            // O que ainda falta pra poder virar a temporada desta liga.
            $league = strtoupper((string)($_GET['league'] ?? ''));
            if (!in_array($league, ['ELITE', 'NEXT', 'RISE', 'ROOKIE'], true)) {
                throw new Exception('Liga inválida');
            }
            $stmtCk = $pdo->prepare("
                SELECT s.id, s.season_number, s.year, sp.sprint_number
                FROM seasons s JOIN sprints sp ON sp.id = s.sprint_id
                WHERE s.league = ? AND s.status != 'completed'
                ORDER BY s.id DESC LIMIT 1
            ");
            $stmtCk->execute([$league]);
            $seasonCk = $stmtCk->fetch(PDO::FETCH_ASSOC);
            if (!$seasonCk) {
                echo json_encode(['success' => true, 'season' => null, 'itens' => [], 'completo' => false]);
                break;
            }
            $itensCk = checklistDaTemporada($pdo, $league, $seasonCk);
            echo json_encode([
                'success'  => true,
                'season'   => $seasonCk,
                'itens'    => $itensCk,
                'completo' => checklistCompleto($itensCk),
            ]);
            break;

        case 'current_season':
            $league = $_GET['league'] ?? null;
            if (!$league) {
                throw new Exception('Liga não especificada');
            }
            
            $stmt = $pdo->prepare("
                SELECT s.*, sp.sprint_number, sp.status as sprint_status,
                       sp.start_year,
                       lsc.max_seasons as sprint_max_seasons
                FROM seasons s
                INNER JOIN sprints sp ON s.sprint_id = sp.id
                INNER JOIN league_sprint_config lsc ON s.league = lsc.league
                WHERE s.league = ? AND s.status != 'completed'
                ORDER BY s.id DESC LIMIT 1
            ");

            // Substituir por UPSERT para mesclar com pontos da temporada regular (se já existirem)
            $stmtInsertRanking = $pdo->prepare("
                INSERT INTO team_ranking_points 
                (team_id, season_id, league, 
                 playoff_champion, playoff_runner_up, playoff_conference_finals, 
                 playoff_second_round, playoff_first_round, playoff_points,
                 awards_count, awards_points)
                VALUES 
                (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    league = VALUES(league),
                    playoff_champion = VALUES(playoff_champion),
                    playoff_runner_up = VALUES(playoff_runner_up),
                    playoff_conference_finals = VALUES(playoff_conference_finals),
                    playoff_second_round = VALUES(playoff_second_round),
                    playoff_first_round = VALUES(playoff_first_round),
                    playoff_points = VALUES(playoff_points),
                    awards_count = VALUES(awards_count),
                    awards_points = VALUES(awards_points)
            ");
            $stmt->execute([$league]);
            $season = $stmt->fetch();
            
            echo json_encode(['success' => true, 'season' => $season]);
            break;

        // ========== LISTAR TODAS AS TEMPORADAS ==========
        case 'list_seasons':
            $league = $_GET['league'] ?? null;
            $where = $league ? "WHERE s.league = ?" : "";
            $params = $league ? [$league] : [];
            
            $stmt = $pdo->prepare("
                SELECT s.*, sp.sprint_number, sp.start_year,
                       lsc.max_seasons as sprint_max_seasons,
                       (SELECT COUNT(*) FROM draft_pool WHERE season_id = s.id) as draft_players_count
                FROM seasons s
                INNER JOIN sprints sp ON s.sprint_id = sp.id
                LEFT JOIN league_sprint_config lsc ON s.league = lsc.league
                $where
                ORDER BY s.id DESC
            ");
            $stmt->execute($params);
            $seasons = $stmt->fetchAll();
            
            echo json_encode(['success' => true, 'seasons' => $seasons]);
            break;

        // ========== CRIAR NOVA TEMPORADA (ADMIN) ==========
        case 'create_season':
            if ($method !== 'POST') throw new Exception('Método inválido');
            
            $data = json_decode(file_get_contents('php://input'), true);
            $league = isset($data['league']) ? strtoupper($data['league']) : null;
            
            if (!$league || !in_array($league, ['ELITE', 'NEXT', 'RISE', 'ROOKIE'])) {
                throw new Exception('Liga inválida');
            }

            // ensurePlayerSeasonLogTable() faz ALTER TABLE (DDL) se as colunas de
            // skill ainda não existirem. DDL dentro de transação comita sozinho no
            // MySQL/MariaDB — rodar isso DEPOIS do beginTransaction() abaixo quebrava
            // o resto do fluxo com "There is no active transaction" no primeiro
            // COMMIT/ROLLBACK que aparecesse. Garantir antes evita qualquer DDL
            // acontecer no meio da transação.
            ensurePlayerSeasonLogTable($pdo);
            // Mesma razão da linha acima: CREATE TABLE comita sozinho no MySQL.
            powerProjecaoGarantirEsquema($pdo);

            $pdo->beginTransaction();
            
            $requestedYear = isset($data['season_year']) ? (int)$data['season_year'] : 0;
            $requestedStartYear = isset($data['start_year']) ? (int)$data['start_year'] : 0;
            
            // Buscar ou criar sprint atual
            $stmtSprint = $pdo->prepare("
                SELECT id, sprint_number, start_year FROM sprints
                WHERE league = ? AND status = 'active'
                ORDER BY id DESC LIMIT 1
            ");
            $stmtSprint->execute([$league]);
            $sprint = $stmtSprint->fetch();

            // "Iniciar Edição" (o admin clica quando não há temporada em
            // andamento) pede uma edição NOVO. Sem isto, o código achava o
            // sprint antigo ainda marcado como ativo e tentava só acrescentar
            // mais uma temporada nele — com o ano preso ao ano dele, o que
            // rejeitava o ano informado e virava "Erro interno do servidor".
            if ($sprint && !empty($data['new_sprint'])) {
                $stmtTemAtiva = $pdo->prepare("
                    SELECT COUNT(*) FROM seasons WHERE sprint_id = ? AND status != 'completed'
                ");
                $stmtTemAtiva->execute([$sprint['id']]);

                // Só encerra a edição anterior se ela de fato não tem mais
                // temporada em andamento — senão isto viraria um jeito
                // silencioso de abandonar uma edição no meio.
                if ((int)$stmtTemAtiva->fetchColumn() === 0) {
                    $pdo->prepare("UPDATE sprints SET status = 'completed', end_date = CURDATE() WHERE id = ?")
                        ->execute([$sprint['id']]);
                    $sprint = false; // cai no ramo de criação abaixo
                } else {
                    // Sem isto o fluxo seguia adiante e falhava lá na frente com
                    // "o ano informado não bate", que não diz o que está errado.
                    $pdo->rollBack();
                    http_response_code(400);
                    echo json_encode([
                        'success' => false,
                        'error' => "A liga {$league} ainda tem uma temporada em andamento nesta edição. "
                                 . 'Use "Avançar Temporada" ou finalize a edição antes de começar outra.',
                    ]);
                    exit;
                }
            }

            if (!$sprint) {
                $startYear = $requestedStartYear ?: $requestedYear;
                if (!$startYear) {
                    throw new Exception('Informe o ano inicial da edição (ex: 2016).');
                }

                // Numeração continua de onde a liga parou — fixar em 1 batia no
                // UNIQUE(league, sprint_number) quando a liga já teve sprints.
                $stmtProx = $pdo->prepare("SELECT COALESCE(MAX(sprint_number), 0) + 1 FROM sprints WHERE league = ?");
                $stmtProx->execute([$league]);
                $sprintNumber = (int)$stmtProx->fetchColumn();

                $stmtCreate = $pdo->prepare("
                    INSERT INTO sprints (league, sprint_number, start_year, start_date)
                    VALUES (?, ?, ?, CURDATE())
                ");
                $stmtCreate->execute([$league, $sprintNumber, $startYear]);
                $sprintId = $pdo->lastInsertId();
                $sprint = ['id' => $sprintId, 'start_year' => $startYear, 'sprint_number' => $sprintNumber];
            } else {
                $sprintId = $sprint['id'];
                $sprintNumber = $sprint['sprint_number'];
                $stmtLastSeason = $pdo->prepare("SELECT year, season_number FROM seasons WHERE sprint_id = ? ORDER BY id DESC LIMIT 1");
                $stmtLastSeason->execute([$sprintId]);
                $lastSeason = $stmtLastSeason->fetch(PDO::FETCH_ASSOC);
                $startYear = ensureSprintStartYear(
                    $pdo,
                    $sprint,
                    $requestedStartYear,
                    $lastSeason['year'] ?? null,
                    $lastSeason['season_number'] ?? null
                );
            }
            
            // Contar temporadas na edição atual
            $stmtCount = $pdo->prepare("
                SELECT COUNT(*) as count FROM seasons WHERE sprint_id = ?
            ");
            $stmtCount->execute([$sprintId]);
            $seasonCount = $stmtCount->fetch()['count'];
            
            // Buscar limite de temporadas
            $stmtConfig = $pdo->prepare("SELECT max_seasons FROM league_sprint_config WHERE league = ?");
            $stmtConfig->execute([$league]);
            $maxSeasons = $stmtConfig->fetch()['max_seasons'];
            
            if ($seasonCount >= $maxSeasons) {
                throw new Exception("A edição já completou o máximo de {$maxSeasons} temporadas. Inicie uma nova edição.");
            }
            
            // Criar nova temporada
            $seasonNumber = $seasonCount + 1;
            $year = calculateSeasonYear($startYear, $seasonNumber);

            if ($requestedYear > 0 && $requestedYear !== $year) {
                throw new Exception("O ano informado ({$requestedYear}) não bate com o ano esperado para esta edição ({$year}). Ajuste o ano inicial da edição se necessário.");
            }

            // Ano repetido entre sprints é permitido (um ciclo novo pode
            // recomeçar o calendário da liga). O que não pode repetir é a
            // temporada dentro do mesma edição.
            $stmtVerify = $pdo->prepare("SELECT COUNT(*) FROM seasons WHERE sprint_id = ? AND season_number = ?");
            $stmtVerify->execute([$sprintId, $seasonNumber]);
            if ((int)$stmtVerify->fetchColumn() > 0) {
                throw new Exception("A temporada {$seasonNumber} já existe nesta edição da liga {$league}.");
            }
            
            $stmtSeason = $pdo->prepare("
                INSERT INTO seasons (sprint_id, league, season_number, year, start_date, status, current_phase)
                VALUES (?, ?, ?, ?, CURDATE(), 'draft', 'draft')
            ");
            $stmtSeason->execute([$sprintId, $league, $seasonNumber, $year]);
            $seasonId = $pdo->lastInsertId();

            /*
             * O snapshot de skill/OVR/idade fica: ele registra o que JÁ está
             * valendo, e continua valendo na temporada nova.
             *
             * A ESTATÍSTICA DE JOGO NÃO É CLONADA. Ela era, "como ponto de
             * partida" pra tela de atualizar elenco não abrir em branco — mas
             * o efeito era o card do jogador mostrar os números da temporada
             * passada como se fossem da nova, que sequer foi disputada. Na
             * ELITE isso deu 444 linhas na temporada 2, todas clonadas,
             * nenhuma jogada.
             *
             * Estatística de partida que não aconteceu não existe. A tabela
             * fica vazia até alguém lançar, e as telas já sabem lidar com isso
             * ("Sem estatística lançada", traço em vez de zero).
             */
            $statsClonadas = 0;
            try {
                snapshotPlayersForSeason($pdo, (int)$seasonId, $league);
                // O log desta temporada acabou de ser gravado: agora a conta fecha.
                recalcularTemporadasNaLiga($pdo, $league);
            } catch (Throwable $e) {
                error_log('[create_season] snapshot de temporada: ' . $e->getMessage());
            }

            $teams = fetchLeagueTeams($pdo, $league);
            $pickStats = !empty($teams)
                ? syncAutoGeneratedPicks($pdo, $league, $teams, $seasonId, getPickWindowYears($startYear, $seasonNumber, (int)$maxSeasons))
                : ['created' => 0, 'renamed' => 0, 'deleted' => 0, 'kept' => 0];

            // Tática: guarda como ela está agora (o "antes" pra comparar depois)
            // e desmarca o "feito no jogo" — cada temporada começa do zero e o
            // admin precisa aplicar de novo dentro do jogo.
            try {
                snapshotTaticasDaLiga($pdo, $league);
            } catch (Throwable $e) {
                error_log('[create_season] snapshot de taticas: ' . $e->getMessage());
            }

            // Resetar moedas e contadores de FA (dispensas/contratações) da liga ao avançar temporada
            $pdo->prepare("UPDATE teams SET moedas = 0 WHERE league = ?")->execute([$league]);

            /* E JÁ REPÕE PELA CLASSIFICAÇÃO, no mesmo passo em que zerou.
               Aqui é o único momento em que as duas coisas que a distribuição
               precisa estão prontas ao mesmo tempo: a pontuação da temporada
               que acabou já entrou em ranking_points (advance_season exige o
               registro antes de deixar avançar) e as moedas acabaram de ir a
               zero. Zerar e repor viraram um passo só justamente pra não
               existir o intervalo em que a liga fica sem moeda nenhuma
               esperando alguém lembrar do botão.

               Como o saldo é zero aqui, grava o valor puro ($somar = false):
               somar a zero daria o mesmo número, mas deixaria o log dizendo
               "somei" quando na verdade definiu.

               A ELITE não usa moedas de Free Agency, então fica de fora. E
               primeira temporada da edição tem a liga inteira zerada — a
               função devolve aplicado=false e nada é gravado, que é o certo:
               sem classificação, a ordem sairia por nome. */
            if ($league !== 'ELITE') {
                try {
                    $r = distribuirMoedasPorClassificacao(
                        $pdo, $league, 2, 2, 'worst_most',
                        'Moedas por classificação (temporada ' . $seasonNumber . ')',
                        (int)($user['id'] ?? 0) ?: null, true, false
                    );
                    error_log('[create_season] moedas por classificação ' . $league . ': '
                        . ($r['aplicado'] ? $r['times'] . ' times' : 'nao aplicado - ' . $r['motivo']));
                } catch (Throwable $e) {
                    // Distribuir é acessório: não pode derrubar a criação da temporada.
                    error_log('[create_season] moedas por classificação: ' . $e->getMessage());
                }
            }
            // Zera dispensas e contratações a cada temporada
            try {
                $pdo->prepare("UPDATE teams SET waivers_used = 0, waivers_extra = 0, fa_signings_used = 0 WHERE league = ?")->execute([$league]);
            } catch (Exception $e) {
                // Colunas podem não existir em instalações antigas; ignorar silenciosamente
            }

            /* OBSERVAÇÕES DA TÁTICA LIMPAM NA VIRADA.
               O campo é recado pro simulador daquela temporada — "esse aqui só
               como SF", "usar o pick and roll do 12". Na temporada seguinte o
               elenco é outro e o recado velho continuava lá, valendo pra
               jogador que já saiu. O resto da tática fica: rotação, minutos e
               modelo técnico são escolha do GM, não bilhete de um ano.
               Só as observações, e em todos os slots — o GM tem mais de um. */
            try {
                $pdo->prepare("UPDATE team_tactics tt
                                 JOIN teams t ON t.id = tt.team_id
                                  SET tt.notes = NULL
                                WHERE t.league = ? AND tt.notes IS NOT NULL AND tt.notes <> ''")
                    ->execute([$league]);
            } catch (Exception $e) {
                error_log('[create_season] limpar observações da tática: ' . $e->getMessage());
            }

            /* CONTRATO DE LEILÃO VALE UMA TEMPORADA.
               O lance que o time deu no waiver/FA vira o salário dele naquele
               ano; virando o ano, ele volta pra tabela por OVR como todo
               mundo. Sem zerar aqui, um 71 arrematado por 65M carregaria
               esses 65M pra sempre. */
            try {
                $pdo->prepare("UPDATE players p JOIN teams t ON t.id = p.team_id
                                  SET p.contract_salary = NULL
                                WHERE t.league = ? AND p.contract_salary IS NOT NULL")
                    ->execute([$league]);
            } catch (Exception $e) {
                error_log('[avancar/contratos] ' . $e->getMessage());
            }

            // Zerar (resetar) o ciclo de trades a cada 2 temporadas
            // Definimos current_cycle = ceil(season_number / 2) para todos os times da liga
            // Assim, temporadas 1-2 usam ciclo 1, 3-4 ciclo 2, etc.
            try {
                $tradeCycle = (int)ceil($seasonNumber / 2);
                $stmtCycle = $pdo->prepare("UPDATE teams SET current_cycle = ? WHERE league = ?");
                $stmtCycle->execute([$tradeCycle, $league]);

                // Sincronizar trades_cycle sem zerar quando ainda nao inicializado
                $pdo->prepare("UPDATE teams SET trades_cycle = ? WHERE league = ? AND (trades_cycle IS NULL OR trades_cycle = 0)")
                    ->execute([$tradeCycle, $league]);

                // Resetar contador de trades somente quando o ciclo muda
                $pdo->prepare("UPDATE teams SET trades_used = 0, trades_cycle = ? WHERE league = ? AND trades_cycle <> ?")
                    ->execute([$tradeCycle, $league, $tradeCycle]);
            } catch (Exception $e) {
                // Se a coluna current_cycle/trades_* não existir, ignorar
            }

            $pdo->commit();

            /* A PROJEÇÃO DA TEMPORADA QUE NASCE, guardada agora.
               O power é calculado do elenco de agora e nunca foi salvo: no
               fim da temporada, o elenco que gerou a projeção já não existe
               e não havia registro de que ela tivesse existido. Aqui, com os
               elencos montados e antes da primeira trade, é o único momento
               em que esse número é a projeção — depois vira outra coisa.
               Fora da transação e dentro de try: acessório não derruba a
               criação da temporada. */
            $projecaoGravada = 0;
            try {
                $projecaoGravada = powerProjecaoGravar($pdo, $league, (int)$seasonId, (int)$seasonNumber);
            } catch (Throwable $e) {
                error_log('[create_season] projecao do power: ' . $e->getMessage());
            }

            $msgStats = $statsClonadas > 0 ? " Estatísticas: {$statsClonadas} clonadas da temporada anterior." : '';
            echo json_encode([
                'success' => true,
                'season_id' => $seasonId,
                'stats_clonadas' => $statsClonadas,
                'projecao_power' => $projecaoGravada,
                'message' => "Temporada {$seasonNumber} criada! Picks: {$pickStats['created']} novas, {$pickStats['renamed']} ajustadas, {$pickStats['deleted']} removidas.{$msgStats}"
            ]);
            break;

        // ========== AJUSTAR PICKS DO SPRINT (ADMIN) ==========
        case 'adjust_picks':
        case 'run_picks':
            if (!in_array($method, ['POST', 'GET'], true)) throw new Exception('Método inválido');

            $data = [];
            if ($method === 'POST') {
                $data = json_decode(file_get_contents('php://input'), true) ?: [];
            } else {
                $data = $_GET;
            }

            $league = isset($data['league']) ? strtoupper((string)$data['league']) : null;
            $seasonId = isset($data['season_id']) ? (int)$data['season_id'] : 0;
            $requestedStartYear = isset($data['start_year']) ? (int)$data['start_year'] : 0;

            if (!$league) {
                throw new Exception('Liga não especificada');
            }

            $whereClause = $seasonId ? "s.id = ?" : "s.league = ? AND s.status != 'completed'";
            $params = $seasonId ? [$seasonId] : [$league];

            $stmtSeason = $pdo->prepare("
                SELECT s.*, sp.start_year, sp.id as sprint_id, sp.sprint_number
                FROM seasons s
                LEFT JOIN sprints sp ON s.sprint_id = sp.id
                WHERE $whereClause
                ORDER BY s.id DESC
                LIMIT 1
            ");
            $stmtSeason->execute($params);
            $season = $stmtSeason->fetch(PDO::FETCH_ASSOC);

            // Fallback: quando season_id vier com id da edição por engano.
            if (!$season && $seasonId > 0) {
                $stmtSeasonBySprint = $pdo->prepare("
                    SELECT s.*, sp.start_year, sp.id as sprint_id, sp.sprint_number
                    FROM seasons s
                    LEFT JOIN sprints sp ON s.sprint_id = sp.id
                    WHERE s.sprint_id = ? AND s.league = ?
                    ORDER BY s.id DESC
                    LIMIT 1
                ");
                $stmtSeasonBySprint->execute([$seasonId, $league]);
                $season = $stmtSeasonBySprint->fetch(PDO::FETCH_ASSOC);
            }

            if (!$season) {
                throw new Exception('Temporada não encontrada para ajustar picks.');
            }

            if (!empty($season['league']) && strtoupper($season['league']) !== strtoupper($league)) {
                throw new Exception('A temporada informada não pertence à liga selecionada.');
            }

            $startYear = ensureSprintStartYear(
                $pdo,
                ['id' => $season['sprint_id'], 'start_year' => $season['start_year']],
                $requestedStartYear,
                $season['year'] ?? null,
                $season['season_number'] ?? null
            );

            $stmtConfig = $pdo->prepare("SELECT max_seasons FROM league_sprint_config WHERE league = ?");
            $stmtConfig->execute([$league]);
            $maxSeasons = (int)($stmtConfig->fetch()['max_seasons'] ?? 0);

            $targetYears = getPickWindowYears($startYear, (int)$season['season_number'], $maxSeasons);
            $teams = fetchLeagueTeams($pdo, $league);
            $stats = syncAutoGeneratedPicks($pdo, $league, $teams, (int)$season['id'], $targetYears, true);

            echo json_encode([
                'success' => true,
                'message' => 'Picks da edição ajustadas.',
                'action' => $action,
                'target_years' => $stats['anos'] ?? $targetYears,
                'stats' => $stats
            ]);
            break;

        // ========== BUSCAR JOGADORES DO DRAFT ==========
        case 'draft_players':
            $seasonId = $_GET['season_id'] ?? null;
            if (!$seasonId) throw new Exception('Season ID não especificado');
            
            $stmt = $pdo->prepare("
                SELECT 
                    dp.*,
                    CONCAT(t.city, ' ', t.name) as team_name
                FROM draft_pool dp
                LEFT JOIN teams t ON dp.drafted_by_team_id = t.id
                WHERE dp.season_id = ? 
                ORDER BY dp.draft_status ASC, dp.draft_order ASC, dp.ovr DESC, dp.name ASC
            ");
            $stmt->execute([$seasonId]);
            $players = $stmt->fetchAll();
            
            echo json_encode(['success' => true, 'players' => $players]);
            break;

        // ========== ADICIONAR JOGADOR NO DRAFT POOL (ADMIN) ==========
        case 'add_draft_player':
            if ($method !== 'POST') throw new Exception('Método inválido');
            
            $data = json_decode(file_get_contents('php://input'), true);
            
            $seasonId = isset($data['season_id']) ? (int)$data['season_id'] : 0;
            $name = trim((string)($data['name'] ?? ''));
            $position = trim((string)($data['position'] ?? ''));
            $age = isset($data['age']) ? (int)$data['age'] : 0;
            $ovr = isset($data['ovr']) ? (int)$data['ovr'] : 0;

            if ($seasonId <= 0 || $name === '' || $position === '' || $age <= 0 || $ovr <= 0) {
                throw new Exception('season_id, name, position, age e ovr são obrigatórios');
            }

            $columns = ['season_id', 'name', 'position', 'age', 'ovr'];
            $values = [$seasonId, $name, $position, $age, $ovr];

            if (columnExists($pdo, 'draft_pool', 'secondary_position')) {
                $columns[] = 'secondary_position';
                $secondary = trim((string)($data['secondary_position'] ?? ''));
                $values[] = $secondary !== '' ? $secondary : null;
            }
            if (columnExists($pdo, 'draft_pool', 'photo_url')) {
                $columns[] = 'photo_url';
                $photoUrl = trim((string)($data['photo_url'] ?? ''));
                $values[] = $photoUrl !== '' ? $photoUrl : null;
            }
            if (columnExists($pdo, 'draft_pool', 'bio')) {
                $columns[] = 'bio';
                $values[] = $data['bio'] ?? null;
            }
            if (columnExists($pdo, 'draft_pool', 'strengths')) {
                $columns[] = 'strengths';
                $values[] = $data['strengths'] ?? null;
            }
            if (columnExists($pdo, 'draft_pool', 'weaknesses')) {
                $columns[] = 'weaknesses';
                $values[] = $data['weaknesses'] ?? null;
            }
            if (columnExists($pdo, 'draft_pool', 'pick_hint')) {
                $columns[] = 'pick_hint';
                $hint = isset($data['pick_hint']) && $data['pick_hint'] !== '' ? (int)$data['pick_hint'] : null;
                $values[] = $hint && $hint > 0 ? $hint : null;
            }

            $columnList = implode(', ', array_map(static fn($col) => "`{$col}`", $columns));
            $placeholders = implode(', ', array_fill(0, count($columns), '?'));

            $stmt = $pdo->prepare("INSERT INTO draft_pool ({$columnList}) VALUES ({$placeholders})");
            $stmt->execute($values);
            
            echo json_encode(['success' => true, 'id' => $pdo->lastInsertId()]);
            break;

            // ========== ATRIBUIR JOGADOR DRAFTADO A UM TIME (ADMIN) ==========
            case 'assign_draft_pick':
                if ($method !== 'POST') throw new Exception('Método inválido');
            
                $data = json_decode(file_get_contents('php://input'), true);
            
                if (!isset($data['team_id']) || !isset($data['player_id'])) {
                    throw new Exception('team_id e player_id são obrigatórios');
                }
            
                $pdo->beginTransaction();
            
                // Buscar próximo draft_order
                $stmtOrder = $pdo->prepare("SELECT COALESCE(MAX(draft_order), 0) + 1 as next_order FROM draft_pool WHERE draft_status = 'drafted'");
                $stmtOrder->execute();
                $nextOrder = $stmtOrder->fetch()['next_order'];
            
                // Atualizar draft_pool
                $stmt = $pdo->prepare("
                    UPDATE draft_pool 
                    SET draft_status = 'drafted', drafted_by_team_id = ?, draft_order = ?
                    WHERE id = ?
                ");
                $stmt->execute([$data['team_id'], $nextOrder, $data['player_id']]);
            
                // Adicionar jogador ao elenco do time
                $stmtPlayer = $pdo->prepare("SELECT * FROM draft_pool WHERE id = ?");
                $stmtPlayer->execute([$data['player_id']]);
                $draftPlayer = $stmtPlayer->fetch();
            
                $stmtInsert = $pdo->prepare("
                    INSERT INTO players (team_id, name, position, age, ovr, role, available_for_trade)
                    VALUES (?, ?, ?, ?, ?, 'Banco', 0)
                ");
                $stmtInsert->execute([
                    $data['team_id'],
                    $draftPlayer['name'],
                    $draftPlayer['position'],
                    $draftPlayer['age'],
                    $draftPlayer['ovr']
                ]);
            
                $pdo->commit();
            
                echo json_encode(['success' => true]);
                break;
            if ($method !== 'POST') throw new Exception('Método inválido');
            
            $data = json_decode(file_get_contents('php://input'), true);
            
            if (!isset($data['team_id']) || !isset($data['player_id'])) {
                throw new Exception('team_id e player_id são obrigatórios');
            }
            
            $pdo->beginTransaction();
            
            // Buscar próximo draft_order
            $stmtOrder = $pdo->prepare("SELECT COALESCE(MAX(draft_order), 0) + 1 as next_order FROM draft_pool WHERE draft_status = 'drafted'");
            $stmtOrder->execute();
            $nextOrder = $stmtOrder->fetch()['next_order'];
            
            // Atualizar draft_pool
            $stmt = $pdo->prepare("
                UPDATE draft_pool 
                SET draft_status = 'drafted', drafted_by_team_id = ?, draft_order = ?
                WHERE id = ?
            ");
            $stmt->execute([$data['team_id'], $nextOrder, $data['player_id']]);
            
            // Adicionar jogador ao elenco do time
            $stmtPlayer = $pdo->prepare("SELECT * FROM draft_pool WHERE id = ?");
            $stmtPlayer->execute([$data['player_id']]);
            $draftPlayer = $stmtPlayer->fetch();
            
            $stmtInsert = $pdo->prepare("
                INSERT INTO players (team_id, name, position, age, ovr, role, available_for_trade)
                VALUES (?, ?, ?, ?, ?, 'Banco', 0)
            ");
            $stmtInsert->execute([
                $data['team_id'],
                $draftPlayer['name'],
                $draftPlayer['position'],
                $draftPlayer['age'],
                $draftPlayer['ovr']
            ]);
            
            $pdo->commit();
            
            echo json_encode(['success' => true]);
            break;

        // ========== ATUALIZAR PICK_HINT DE JOGADOR DO DRAFT (ADMIN) ==========
        case 'update_draft_player':
            if ($method !== 'POST') throw new Exception('Método inválido');
            $data = json_decode(file_get_contents('php://input'), true);
            $playerId = (int)($data['player_id'] ?? 0);
            if (!$playerId) throw new Exception('player_id é obrigatório');
            $hint = isset($data['pick_hint']) && $data['pick_hint'] !== '' ? (int)$data['pick_hint'] : null;
            $hint = ($hint && $hint > 0) ? $hint : null;
            $pdo->prepare('UPDATE draft_pool SET pick_hint = ? WHERE id = ?')->execute([$hint, $playerId]);
            echo json_encode(['success' => true]);
            break;

        // ========== EDITAR JOGADOR DO POOL (ADMIN) ==========
        /* O popup do lápis, ao lado da lixeira, no card Draft do admin (pedido
           do Marcos, 05/11/2026). Edita tudo o que a classe guarda: nome,
           posições, idade, OVR, ordem e as letras (notas). As letras seguem o
           formato da classe — JSON só com as chaves preenchidas, ATHL e POT
           opcionais — e vazio em todas vira NULL.
           Só jogador ainda DISPONÍVEL: depois de escolhido ele já virou jogador
           de um time, e mudar a linha do pool não mudaria o jogador. */
        case 'edit_draft_player':
            if ($method !== 'POST') throw new Exception('Método inválido');
            $data = json_decode(file_get_contents('php://input'), true) ?: [];
            $playerId = (int)($data['player_id'] ?? 0);
            if (!$playerId) throw new Exception('player_id é obrigatório');

            $stAtual = $pdo->prepare('SELECT id, draft_status FROM draft_pool WHERE id = ?');
            $stAtual->execute([$playerId]);
            $atual = $stAtual->fetch(PDO::FETCH_ASSOC);
            if (!$atual) throw new Exception('Jogador não encontrado no pool');
            if (($atual['draft_status'] ?? 'available') !== 'available') {
                throw new Exception('Esse jogador já foi escolhido no draft e não pode mais ser editado aqui');
            }

            $nome = trim((string)($data['name'] ?? ''));
            if ($nome === '' || mb_strlen($nome) > 100) throw new Exception('Informe o nome do jogador (até 100 letras)');

            $posicoesOk = ['PG', 'SG', 'SF', 'PF', 'C'];
            $posicao = strtoupper(trim((string)($data['position'] ?? '')));
            if (!in_array($posicao, $posicoesOk, true)) throw new Exception('Posição inválida. Use PG, SG, SF, PF ou C');
            $secundaria = strtoupper(trim((string)($data['secondary_position'] ?? '')));
            if ($secundaria === '' || $secundaria === $posicao) {
                $secundaria = null;   // "C/C" não é posição dupla
            } elseif (!in_array($secundaria, $posicoesOk, true)) {
                throw new Exception('Posição secundária inválida. Use PG, SG, SF, PF ou C');
            }

            $idade = (int)($data['age'] ?? 0);
            if ($idade < 15 || $idade > 50) throw new Exception('Idade fora do intervalo (15 a 50)');
            $ovrNovo = (int)($data['ovr'] ?? 0);
            if ($ovrNovo < 1 || $ovrNovo > 99) throw new Exception('OVR fora do intervalo (1 a 99)');

            $ordem = isset($data['pick_hint']) && $data['pick_hint'] !== '' ? (int)$data['pick_hint'] : null;
            $ordem = ($ordem && $ordem > 0) ? $ordem : null;

            $chavesNota = ['IN', 'MID', '3PT', 'POST D', 'PER D', 'PLAY', 'REB', 'ATHL', 'IQ', 'POT'];
            $notasOk = ['A+', 'A', 'A-', 'B+', 'B', 'B-', 'C+', 'C', 'C-', 'D+', 'D', 'D-', 'F'];
            $entrada = is_array($data['notas'] ?? null) ? $data['notas'] : [];
            $notas = [];
            foreach ($chavesNota as $k) {
                $v = strtoupper(trim((string)($entrada[$k] ?? '')));
                if ($v === '') continue;
                if (!in_array($v, $notasOk, true)) throw new Exception("Nota inválida em {$k}: {$v}");
                $notas[$k] = $v;
            }

            $sets = ['name = ?', 'position = ?', 'age = ?', 'ovr = ?'];
            $vals = [$nome, $posicao, $idade, $ovrNovo];
            if (columnExists($pdo, 'draft_pool', 'secondary_position')) { $sets[] = 'secondary_position = ?'; $vals[] = $secundaria; }
            if (columnExists($pdo, 'draft_pool', 'pick_hint'))          { $sets[] = 'pick_hint = ?';          $vals[] = $ordem; }
            if (columnExists($pdo, 'draft_pool', 'notas'))              { $sets[] = 'notas = ?';              $vals[] = $notas ? json_encode($notas, JSON_UNESCAPED_UNICODE) : null; }
            $vals[] = $playerId;
            $pdo->prepare('UPDATE draft_pool SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);

            echo json_encode(['success' => true, 'message' => 'Jogador atualizado']);
            break;

        // ========== REMOVER JOGADOR DO DRAFT (ADMIN) ==========
        case 'delete_draft_player':
            if ($method === 'DELETE') {
                $playerId = (int)($_GET['id'] ?? 0);
            } elseif ($method === 'POST') {
                $payload = json_decode(file_get_contents('php://input'), true);
                $playerId = isset($payload['player_id']) ? (int)$payload['player_id'] : 0;
            } else {
                throw new Exception('Método inválido');
            }

            if (!$playerId) {
                throw new Exception('player_id é obrigatório');
            }

            $stmtDelete = $pdo->prepare('DELETE FROM draft_pool WHERE id = ?');
            $stmtDelete->execute([$playerId]);

            echo json_encode(['success' => true, 'message' => 'Jogador removido do draft']);
            break;

        case 'clear_draft_pool':
            $payload = json_decode(file_get_contents('php://input'), true);
            $seasonId = isset($payload['season_id']) ? (int)$payload['season_id'] : 0;
            if (!$seasonId) throw new Exception('season_id é obrigatório');
            $pdo->prepare("DELETE FROM draft_pool WHERE season_id = ? AND draft_status = 'available'")->execute([$seasonId]);
            echo json_encode(['success' => true, 'message' => 'Pool limpo']);
            break;

        // ========== BUSCAR RANKING GLOBAL ==========
        case 'global_ranking':
            $stmt = $pdo->query("SELECT * FROM vw_global_ranking LIMIT 100");
            $ranking = $stmt->fetchAll();
            
            echo json_encode(['success' => true, 'ranking' => $ranking]);
            break;

        // ========== BUSCAR RANKING POR LIGA ==========
        case 'league_ranking':
            $league = $_GET['league'] ?? null;
            if (!$league) throw new Exception('Liga não especificada');
            
            $stmt = $pdo->prepare("SELECT * FROM vw_league_ranking WHERE league = ?");
            $stmt->execute([$league]);
            $ranking = $stmt->fetchAll();
            
            echo json_encode(['success' => true, 'ranking' => $ranking]);
            break;

        // ========== HISTÓRICO DE CAMPEÕES ==========
        case 'champions_history':
            $league = $_GET['league'] ?? null;
            $where = $league ? "WHERE league = ?" : "";
            $params = $league ? [$league] : [];
            
            $stmt = $pdo->prepare("SELECT * FROM vw_champions_history $where");
            $stmt->execute($params);
            $history = $stmt->fetchAll();
            
            echo json_encode(['success' => true, 'history' => $history]);
            break;

        // ========== HISTÓRICO COMPLETO COM PRÊMIOS ==========
        case 'full_history':
            $league = $_GET['league'] ?? null;
            
            // Buscar temporadas completas
            $whereClause = $league ? "WHERE s.league = ? AND s.status = 'completed'" : "WHERE s.status = 'completed'";
            $params = $league ? [$league] : [];
            
            $stmt = $pdo->prepare("
                SELECT s.id as season_id, s.season_number, s.year, s.league
                FROM seasons s
                $whereClause
                ORDER BY s.id DESC
            ");
            $stmt->execute($params);
            $seasons = $stmt->fetchAll();
            
            $result = [];
            foreach ($seasons as $season) {
                $seasonData = [
                    'id' => $season['season_id'],
                    'number' => $season['season_number'],
                    'year' => $season['year'],
                    'league' => $season['league'],
                    'champion' => null,
                    'runner_up' => null,
                    'awards' => []
                ];
                
                // Buscar campeão e vice
                $stmtPlayoffs = $pdo->prepare("
                    SELECT pr.position, t.id as team_id, t.city, t.name as team_name
                    FROM playoff_results pr
                    JOIN teams t ON pr.team_id = t.id
                    WHERE pr.season_id = ?
                ");
                $stmtPlayoffs->execute([$season['season_id']]);
                $playoffs = $stmtPlayoffs->fetchAll();
                
                foreach ($playoffs as $p) {
                    if ($p['position'] === 'champion') {
                        $seasonData['champion'] = ['team_id' => $p['team_id'], 'city' => $p['city'], 'name' => $p['team_name']];
                    } else if ($p['position'] === 'runner_up') {
                        $seasonData['runner_up'] = ['team_id' => $p['team_id'], 'city' => $p['city'], 'name' => $p['team_name']];
                    }
                }
                
                // Buscar prêmios individuais
                $stmtAwards = $pdo->prepare("
                    SELECT sa.award_type, sa.player_name, t.id as team_id, t.city, t.name as team_name
                    FROM season_awards sa
                    JOIN teams t ON sa.team_id = t.id
                    WHERE sa.season_id = ?
                ");
                $stmtAwards->execute([$season['season_id']]);
                $awards = $stmtAwards->fetchAll();
                
                foreach ($awards as $award) {
                    $seasonData['awards'][] = [
                        'type' => $award['award_type'],
                        'player' => $award['player_name'],
                        'team_id' => $award['team_id'],
                        'team_city' => $award['city'],
                        'team_name' => $award['team_name']
                    ];
                }
                
                $result[] = $seasonData;
            }
            
            echo json_encode(['success' => true, 'history' => $result]);
            break;

        // ========== SALVAR HISTÓRICO DA TEMPORADA ==========
            case 'save_history':
            if ($method !== 'POST') throw new Exception('Método inválido');
            
            $input = json_decode(file_get_contents('php://input'), true);
            $seasonId = isset($input['season_id']) ? (int)$input['season_id'] : null;
            $champion = isset($input['champion']) ? (int)$input['champion'] : null;
            $runnerUp = isset($input['runner_up']) ? (int)$input['runner_up'] : null;
            
            // Arrays de IDs dos times eliminados
            $firstRound = isset($input['first_round_losses']) && is_array($input['first_round_losses']) ? array_map('intval', array_filter($input['first_round_losses'])) : [];
            $secondRound = isset($input['second_round_losses']) && is_array($input['second_round_losses']) ? array_map('intval', array_filter($input['second_round_losses'])) : [];
            $confFinal = isset($input['conference_final_losses']) && is_array($input['conference_final_losses']) ? array_map('intval', array_filter($input['conference_final_losses'])) : [];
            
            if (!$seasonId || !$champion || !$runnerUp) {
                throw new Exception('Dados incompletos: season_id, champion e runner_up são obrigatórios');
            }

            // Validar duplicações lógicas
            $allEliminated = array_merge($firstRound, $secondRound, $confFinal);
            if (count(array_unique($allEliminated)) !== count($allEliminated)) {
                throw new Exception('Um time não pode ser marcado em mais de uma fase eliminada');
            }
            if (in_array($champion, $allEliminated) || in_array($runnerUp, $allEliminated)) {
                throw new Exception('Não inclua campeão ou vice nas fases de eliminados');
            }

            // DDL fora da transação (ALTER/CREATE causam commit implícito no MySQL)
            ensurePlayerSeasonLogTable($pdo); // CREATE TABLE dentro de snapshotPlayersForSeason
            if (!columnExists($pdo, 'teams', 'ranking_titles')) {
                $pdo->exec("ALTER TABLE teams ADD COLUMN ranking_titles INT NOT NULL DEFAULT 0");
            }
            $stmtShCheck = $pdo->query("SHOW TABLES LIKE 'season_history'");
            if (!$stmtShCheck->fetch()) {
                $pdo->exec("CREATE TABLE IF NOT EXISTS season_history (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    season_id INT NOT NULL,
                    league VARCHAR(20),
                    sprint_number INT,
                    season_number INT,
                    year INT,
                    champion_team_id INT NULL,
                    runner_up_team_id INT NULL,
                    mvp_player VARCHAR(100) NULL,
                    mvp_team_id INT NULL,
                    dpoy_player VARCHAR(100) NULL,
                    dpoy_team_id INT NULL,
                    mip_player VARCHAR(100) NULL,
                    mip_team_id INT NULL,
                    sixth_man_player VARCHAR(100) NULL,
                    sixth_man_team_id INT NULL,
                    roy_player VARCHAR(100) NULL,
                    roy_team_id INT NULL,
                    UNIQUE KEY unique_season_history (season_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            }
            try {
                $chkRoy = $pdo->query("SHOW COLUMNS FROM season_history LIKE 'roy_player'");
                if (!$chkRoy->fetch()) {
                    $pdo->exec("ALTER TABLE season_history ADD COLUMN roy_player VARCHAR(100) NULL AFTER sixth_man_team_id");
                    $pdo->exec("ALTER TABLE season_history ADD COLUMN roy_team_id INT NULL AFTER roy_player");
                }
            } catch (Exception $ignored) {}

            // A tabela de series precisa existir ANTES da transacao: CREATE TABLE
            // faz commit implicito no MySQL, e o ensure sai calado se ja houver
            // transacao aberta — na primeira gravacao o INSERT nao acharia a tabela.
            ensurePlayoffSeriesTable($pdo);

            $pdo->beginTransaction();
            
            // 1. Buscar informações da Liga (necessário para a tabela team_ranking_points)
            $stmtSeason = $pdo->prepare("
                SELECT s.league, s.season_number, s.year,
                       COALESCE(sp.sprint_number, 1) AS sprint_number
                FROM seasons s
                LEFT JOIN sprints sp ON s.sprint_id = sp.id
                WHERE s.id = ?
            ");
            $stmtSeason->execute([$seasonId]);
            $seasonData = $stmtSeason->fetch();

            if (!$seasonData) throw new Exception('Temporada não encontrada');
            $league        = $seasonData['league'];
            $seasonNumber  = (int)($seasonData['season_number'] ?? 1);
            $sprintNumber  = (int)($seasonData['sprint_number'] ?? 1);

            // 2. Salvar Tabelas Auxiliares (Playoff Results e Awards)
            // (Mantemos essa parte pois ela alimenta a exibição visual do histórico)
            $pdo->prepare("DELETE FROM playoff_results WHERE season_id = ?")->execute([$seasonId]);
            // Só limpa os prêmios simples; os estendidos (finals_mvp, all_nba_*, all_def_*)
            // têm cadastro próprio e não podem ser apagados aqui.
            $pdo->prepare("DELETE FROM season_awards WHERE season_id = ? AND award_type IN ('mvp','dpoy','mip','6th_man','roy')")->execute([$seasonId]);
            
            $stmtPlayoff = $pdo->prepare("INSERT INTO playoff_results (season_id, team_id, position) VALUES (?, ?, ?)");
            $stmtPlayoff->execute([$seasonId, $champion, 'champion']);
            $stmtPlayoff->execute([$seasonId, $runnerUp, 'runner_up']);
            foreach ($firstRound as $tid) $stmtPlayoff->execute([$seasonId, $tid, 'first_round']);
            foreach ($secondRound as $tid) $stmtPlayoff->execute([$seasonId, $tid, 'second_round']);
            foreach ($confFinal as $tid) $stmtPlayoff->execute([$seasonId, $tid, 'conference_final']);

            // Ver o comentario do outro ponto de gravacao: a serie guarda
            // o confronto, nao so a posicao final.
            if (!empty($input['series']) && is_array($input['series'])) {
                salvarPlayoffSeries($pdo, (int)$seasonId, (string)$league, $input['series']);
            }
            
            // Inserir prêmios na tabela auxiliar
            $stmtAward = $pdo->prepare("INSERT INTO season_awards (season_id, team_id, award_type, player_name) VALUES (?, ?, ?, ?)");
            $awardTypes = ['mvp', 'dpoy', 'mip', 'sixth_man', 'roy'];
            $awardsMap = []; // Para usar no cálculo de pontos depois
            
            foreach ($awardTypes as $type) {
                $teamKey = $type . '_team_id'; // ex: mvp_team_id
                if (!empty($input[$type]) && !empty($input[$teamKey])) {
                    $tId = (int)$input[$teamKey];
                    $stmtAward->execute([$seasonId, $tId, ($type == 'sixth_man' ? '6th_man' : $type), $input[$type]]);
                    
                    // Contabilizar para o ranking
                    if (!isset($awardsMap[$tId])) {
                        $awardsMap[$tId] = 0;
                    }
                    $awardsMap[$tId]++; // +1 prêmio para este time
                }
            }

            // 3. Pontuação do ranking: removida do fluxo automático.
            //    Use o endpoint 'set_season_points' para registrar pontos manualmente.

            // Função helper para iniciar o time no array se não existir
            $initTeam = function($tId) use (&$teamStats) {
                if (!isset($teamStats[$tId])) {
                    $teamStats[$tId] = [
                        'playoff_champion' => 0,
                        'playoff_runner_up' => 0,
                        'playoff_conference_finals' => 0,
                        'playoff_second_round' => 0,
                        'playoff_first_round' => 0,
                        'playoff_points' => 0,
                        'awards_count' => 0,
                        'awards_points' => 0
                    ];
                }
            };

            // Os totais de playoff saem da régua única. Cair na 1ª rodada
            // não pontua — só entrar nos playoffs não vale ponto.
            $initTeam($champion);
            $teamStats[$champion]['playoff_champion'] = 1;
            $teamStats[$champion]['playoff_points'] = pontosDePlayoff('champion');

            $initTeam($runnerUp);
            $teamStats[$runnerUp]['playoff_runner_up'] = 1;
            $teamStats[$runnerUp]['playoff_points'] = pontosDePlayoff('runner_up');

            foreach ($confFinal as $tid) {
                $initTeam($tid);
                $teamStats[$tid]['playoff_conference_finals'] = 1;
                $teamStats[$tid]['playoff_points'] = pontosDePlayoff('conference_final');
            }

            foreach ($secondRound as $tid) {
                $initTeam($tid);
                $teamStats[$tid]['playoff_second_round'] = 1;
                $teamStats[$tid]['playoff_points'] = pontosDePlayoff('second_round');
            }

            foreach ($firstRound as $tid) {
                $initTeam($tid);
                $teamStats[$tid]['playoff_first_round'] = 1;
                $teamStats[$tid]['playoff_points'] = pontosDePlayoff('first_round');
            }

            foreach ($awardsMap as $tid => $count) {
                $initTeam($tid);
                $teamStats[$tid]['awards_count'] = $count;
                $teamStats[$tid]['awards_points'] = $count * PONTOS_POR_PREMIO;
            }

            // Agora fazemos o INSERT final para cada time
            $stmtInsertRanking = $pdo->prepare("
                INSERT INTO team_ranking_points 
                (team_id, season_id, league, 
                 playoff_champion, playoff_runner_up, playoff_conference_finals, 
                 playoff_second_round, playoff_first_round, playoff_points,
                 awards_count, awards_points)
                VALUES 
                (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            foreach ($teamStats as $tid => $stats) {
                $stmtInsertRanking->execute([
                    $tid, 
                    $seasonId, 
                    $league,
                    $stats['playoff_champion'],
                    $stats['playoff_runner_up'],
                    $stats['playoff_conference_finals'],
                    $stats['playoff_second_round'],
                    $stats['playoff_first_round'],
                    $stats['playoff_points'],
                    $stats['awards_count'],
                    $stats['awards_points']
                ]);
            }

            // 4. Somar +1 título ao time campeão.
            $pdo->prepare("UPDATE teams SET ranking_titles = COALESCE(ranking_titles, 0) + 1 WHERE id = ?")
                ->execute([$champion]);

            // Atualizar Hall da Fama: +1 título para o campeão
            $stmtHofCheck = $pdo->prepare("SHOW TABLES LIKE 'hall_of_fame'");
            $stmtHofCheck->execute();
            if ($stmtHofCheck->rowCount() > 0) {
                $stmtHofTeam = $pdo->prepare("
                    SELECT CONCAT(t.city, ' ', t.name) AS team_name, u.name AS gm_name
                    FROM teams t
                    LEFT JOIN users u ON u.id = t.user_id
                    WHERE t.id = ? LIMIT 1
                ");
                $stmtHofTeam->execute([$champion]);
                $hofTeam = $stmtHofTeam->fetch(PDO::FETCH_ASSOC);

                if ($hofTeam) {
                    $stmtHofExists = $pdo->prepare("SELECT id FROM hall_of_fame WHERE team_id = ? AND league = ? LIMIT 1");
                    $stmtHofExists->execute([$champion, $league]);
                    if ($stmtHofExists->fetch()) {
                        $pdo->prepare("UPDATE hall_of_fame SET titles = titles + 1 WHERE team_id = ? AND league = ?")
                            ->execute([$champion, $league]);
                    } else {
                        $pdo->prepare("INSERT INTO hall_of_fame (team_id, team_name, league, gm_name, titles, is_active) VALUES (?, ?, ?, ?, 1, 1)")
                            ->execute([$champion, $hofTeam['team_name'], $league, $hofTeam['gm_name'] ?? '']);
                    }
                }
            }
            
            // 5. Salvar no season_history (histórico oficial: campeão, vice e prêmios individuais)
            $pdo->prepare("
                INSERT INTO season_history
                    (season_id, league, sprint_number, season_number, year,
                     champion_team_id, runner_up_team_id,
                     mvp_player, mvp_team_id,
                     dpoy_player, dpoy_team_id,
                     mip_player, mip_team_id,
                     sixth_man_player, sixth_man_team_id,
                     roy_player, roy_team_id)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    league              = VALUES(league),
                    sprint_number       = VALUES(sprint_number),
                    season_number       = VALUES(season_number),
                    year                = VALUES(year),
                    champion_team_id    = VALUES(champion_team_id),
                    runner_up_team_id   = VALUES(runner_up_team_id),
                    mvp_player          = VALUES(mvp_player),
                    mvp_team_id         = VALUES(mvp_team_id),
                    dpoy_player         = VALUES(dpoy_player),
                    dpoy_team_id        = VALUES(dpoy_team_id),
                    mip_player          = VALUES(mip_player),
                    mip_team_id         = VALUES(mip_team_id),
                    sixth_man_player    = VALUES(sixth_man_player),
                    sixth_man_team_id   = VALUES(sixth_man_team_id),
                    roy_player          = VALUES(roy_player),
                    roy_team_id         = VALUES(roy_team_id)
            ")->execute([
                $seasonId,
                $league,
                $sprintNumber,
                $seasonNumber,
                (int)($seasonData['year'] ?? date('Y')),
                $champion,
                $runnerUp,
                $input['mvp']       ?? null,
                !empty($input['mvp_team_id'])       ? (int)$input['mvp_team_id']       : null,
                $input['dpoy']      ?? null,
                !empty($input['dpoy_team_id'])      ? (int)$input['dpoy_team_id']      : null,
                $input['mip']       ?? null,
                !empty($input['mip_team_id'])       ? (int)$input['mip_team_id']       : null,
                $input['sixth_man'] ?? null,
                !empty($input['sixth_man_team_id']) ? (int)$input['sixth_man_team_id'] : null,
                $input['roy']       ?? null,
                !empty($input['roy_team_id'])       ? (int)$input['roy_team_id']       : null,
            ]);

            // Marcar temporada como completa
            $pdo->prepare("UPDATE seasons SET status = 'completed' WHERE id = ?")->execute([$seasonId]);

            $pdo->commit();

            // Fora da transação: snapshot usa CREATE TABLE IF NOT EXISTS (DDL = commit implícito)
            snapshotPlayersForSeason($pdo, $seasonId, $league);
            // O log desta temporada acabou de ser gravado: agora a conta fecha.
            recalcularTemporadasNaLiga($pdo, $league);

            // Sincronizar team_season_points com total acumulado (regular + playoff + prêmios)
            syncTeamSeasonPoints($pdo, $seasonId, $league, $sprintNumber, $seasonNumber);

            echo json_encode(['success' => true, 'message' => 'Histórico salvo!']);
            break;

        // ========== VERIFICAR SE HISTÓRICO FOI REGISTRADO ==========
        // ========== RASCUNHO DO REGISTRO (autosave do formulário) ==========
        // Só leitura/escrita do que está digitado. Nada aqui pontua nem
        // registra nada — é o que permite fechar a aba no meio e voltar.
        /* A CLASSIFICAÇÃO QUE JÁ ESTÁ SALVA, pro card de Pontuação.
           O card só se preenchia com rascunho (do navegador ou do servidor).
           Temporada salva sem rascunho — outro admin, outro aparelho, rascunho
           limpo — abria com tudo "—", inclusive a ordem geral da loteria,
           como se nada tivesse sido registrado. */
        case 'classificacao_salva': {
            $seasonId = isset($_GET['season_id']) ? (int)$_GET['season_id'] : 0;
            if (!$seasonId) throw new Exception('season_id é obrigatório');
            $cols = ['team_id', 'position'];
            foreach (['conference', 'overall_position', 'lottery_group'] as $c) {
                $cols[] = columnExists($pdo, 'season_standings', $c) ? $c : "NULL AS {$c}";
            }
            $stmtC = $pdo->prepare("SELECT " . implode(', ', $cols) . " FROM season_standings WHERE season_id = ? ORDER BY position");
            $stmtC->execute([$seasonId]);
            $times = array_map(fn($r) => [
                'team_id'          => (int)$r['team_id'],
                'position'         => $r['position'] !== null ? (int)$r['position'] : null,
                'conference'       => $r['conference'] !== null ? strtoupper((string)$r['conference']) : null,
                'overall_position' => $r['overall_position'] !== null ? (int)$r['overall_position'] : null,
                'lottery_group'    => $r['lottery_group'] !== null ? (int)$r['lottery_group'] : null,
            ], $stmtC->fetchAll(PDO::FETCH_ASSOC));
            echo json_encode(['success' => true, 'times' => $times]);
            break;
        }

        case 'registro_rascunho': {
            $seasonId = isset($_GET['season_id']) ? (int)$_GET['season_id'] : 0;
            if (!$seasonId) throw new Exception('season_id é obrigatório');
            ensureRegistroRascunhoTable($pdo);
            $stmtR = $pdo->prepare("SELECT etapa, dados, updated_at FROM season_registro_rascunho WHERE season_id = ?");
            $stmtR->execute([$seasonId]);
            $row = $stmtR->fetch(PDO::FETCH_ASSOC);
            echo json_encode([
                'success' => true,
                'etapa'   => $row['etapa'] ?? 'regular',
                'dados'   => $row && $row['dados'] ? json_decode($row['dados'], true) : null,
                'updated_at' => $row['updated_at'] ?? null,
            ]);
            break;
        }

        case 'salvar_rascunho': {
            if ($method !== 'POST') throw new Exception('Método inválido');
            $input = json_decode(file_get_contents('php://input'), true) ?: [];
            $seasonId = (int)($input['season_id'] ?? 0);
            if (!$seasonId) throw new Exception('season_id é obrigatório');
            $stmtL = $pdo->prepare("SELECT league FROM seasons WHERE id = ?");
            $stmtL->execute([$seasonId]);
            $lgRasc = $stmtL->fetchColumn();
            if (!$lgRasc) throw new Exception('Temporada não encontrada');
            // A etapa NÃO vem do autosave: quem a muda é o salvamento da
            // campanha. Assim um autosave atrasado não desfaz o avanço.
            salvarRegistroRascunho($pdo, $seasonId, (string)$lgRasc, null, $input['dados'] ?? null);
            // Regular já salva: a rodada marcada no chaveamento entra no ranking agora.
            $aoVivo = pontosParciaisLancar($pdo, $seasonId);
            echo json_encode(['success' => true, 'pontos_ao_vivo' => $aoVivo]);
            break;
        }

        // ========== ETAPA 1: TEMPORADA REGULAR ==========
        //
        // A campanha e os prêmios são preenchidos num dia; os playoffs, no
        // outro. Este é o primeiro dos dois salvamentos: grava a
        // classificação (que é de onde saem a tabela e a loteria) e os
        // prêmios estendidos, e deixa o resto guardado no rascunho até o
        // bracket fechar. Nenhum ponto de playoff ou de prêmio individual é
        // lançado aqui — esses só entram no registro final.
        case 'save_temporada_regular': {
            if ($method !== 'POST') throw new Exception('Método inválido');
            $input = json_decode(file_get_contents('php://input'), true) ?: [];
            $seasonId = (int)($input['season_id'] ?? 0);
            if (!$seasonId) throw new Exception('season_id é obrigatório');

            $stmtSR = $pdo->prepare("SELECT league FROM seasons WHERE id = ?");
            $stmtSR->execute([$seasonId]);
            $leagueR = $stmtSR->fetchColumn();
            if (!$leagueR) throw new Exception('Temporada não encontrada');
            $leagueR = (string)$leagueR;

            $stdLeste = (isset($input['standings_leste']) && is_array($input['standings_leste'])) ? $input['standings_leste'] : [];
            $stdOeste = (isset($input['standings_oeste']) && is_array($input['standings_oeste'])) ? $input['standings_oeste'] : [];
            if (count($stdLeste) < 8 || count($stdOeste) < 8) {
                throw new Exception('Preencha ao menos os 8 primeiros de cada conferência — é deles que sai o chaveamento.');
            }
            // Time repetido viraria duas posições pra um só e uma posição
            // vazia pra outro, e a loteria sairia da campanha errada.
            $todosStd = array_map('intval', array_merge($stdLeste, $stdOeste));
            if (count(array_unique($todosStd)) !== count($todosStd)) {
                throw new Exception('Um time aparece em mais de uma posição. Revise a classificação.');
            }

            /* OS DOIS DO JOGO 2 DO PLAY-IN SÃO OBRIGATÓRIOS.
               É este clique que fecha a urna da loteria (ver loteriaTravarOrdem
               no fim do handler), e o grupo 4 é o único que o sistema não tem
               como deduzir — ter perdido aquele jogo é resultado, não posição.
               Salvando sem marcar, os dois times ficam no grupo automático com
               uma bolinha a mais do que deviam e a ordem é sorteada errada;
               corrigir depois não reabre o sorteio. Foi exatamente o que
               aconteceu na T5 da ELITE.

               A checagem é aqui e não só na tela: esconder o botão não protege
               nada, e este endpoint é o que grava. */
            $perdedores7x8 = array_values(array_unique(array_filter(array_map('intval',
                (isset($input['perdedores_7x8']) && is_array($input['perdedores_7x8']))
                    ? $input['perdedores_7x8'] : []
            ), fn($t) => $t > 0)));

            $classificados = array_map('intval', array_merge(
                array_slice($stdLeste, 0, 8), array_slice($stdOeste, 0, 8)
            ));
            $stTimes = $pdo->prepare('SELECT COUNT(*) FROM teams WHERE league = ?');
            $stTimes->execute([$leagueR]);
            // Liga pequena demais pra ter dois times fora não pode ser travada
            // por uma exigência que ela não tem como cumprir.
            $foraDosPlayoffs = (int)$stTimes->fetchColumn() - count(array_unique($classificados));

            if ($foraDosPlayoffs >= 2 && count($perdedores7x8) !== 2) {
                throw new Exception(
                    'Marque os DOIS times que perderam o Jogo 2 do play-in (marcados: '
                    . count($perdedores7x8) . ' de 2). É o que define quem entra na loteria com '
                    . '1 bolinha, e a ordem do draft é sorteada neste salvamento — depois não dá pra refazer.'
                );
            }
            $intrusos = array_intersect($perdedores7x8, $classificados);
            if ($intrusos) {
                throw new Exception('Time classificado aos playoffs não pode ser marcado como derrotado no Jogo 2 do play-in. Revise a marcação.');
            }

            // DDL fora da transação: no MySQL um CREATE/ALTER comita sozinho.
            $pdo->exec("CREATE TABLE IF NOT EXISTS season_standings (
                id INT AUTO_INCREMENT PRIMARY KEY,
                season_id INT NOT NULL,
                team_id INT NOT NULL,
                position INT NOT NULL,
                conference VARCHAR(20) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_season_team (season_id, team_id),
                INDEX idx_season_pos (season_id, position)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            if (!columnExists($pdo, 'season_standings', 'conference')) {
                $pdo->exec("ALTER TABLE season_standings ADD COLUMN conference VARCHAR(20) NULL AFTER position");
            }
            // O retrato da tática no fim da regular precisa da coluna existindo
            // antes da transação abrir — ALTER comita sozinho no MySQL.
            if (!columnExists($pdo, 'team_tactics', 'snapshot_offs_json')) {
                $pdo->exec("ALTER TABLE team_tactics ADD COLUMN snapshot_offs_json TEXT NULL");
            }
            ensureRegistroRascunhoTable($pdo);

            // Já havia classificação salva? Então este salvamento é uma
            // CORREÇÃO, não o fim da temporada regular. A diferença importa
            // pro retrato das táticas logo abaixo — ver o comentário lá.
            $stJa = $pdo->prepare("SELECT COUNT(*) FROM season_standings WHERE season_id = ?");
            $stJa->execute([$seasonId]);
            $ehCorrecao = (int)$stJa->fetchColumn() > 0;

            /* O QUE A LOTERIA AJUSTOU SOBREVIVE AO SALVAMENTO.
               Este bloco apaga a classificação inteira e reinsere, então tudo
               que mora nessas linhas e não vem deste formulário seria perdido
               junto: a ordem de escolha do playoff e os grupos marcados na
               tela da loteria. Guardado aqui, reaplicado depois dos inserts —
               e o que o formulário traz sobrescreve na sequência. */
            loteriaGarantirColunas($pdo);

            /* ALTER fora da transação, de propósito: no MySQL ele provoca um
               commit implícito, e rodando lá dentro derruba a transação sem
               aviso — o gravar termina, o commit falha e o admin recebe um
               erro genérico com metade do trabalho salvo. */
            if (!columnExists($pdo, 'team_ranking_points', 'regular_season_position')) {
                try { $pdo->exec("ALTER TABLE team_ranking_points ADD COLUMN regular_season_position INT NULL AFTER league"); } catch (Throwable $e) { /* já existe */ }
            }
            $stmtGuarda = $pdo->prepare("SELECT team_id, overall_position, draft_tail_position, lottery_group
                                           FROM season_standings WHERE season_id = ?");
            $stmtGuarda->execute([$seasonId]);
            $ajustesLoteria = $stmtGuarda->fetchAll(PDO::FETCH_ASSOC);

            $pdo->beginTransaction();
            try {
                $pdo->prepare("DELETE FROM season_standings WHERE season_id = ?")->execute([$seasonId]);
                $stmtStd = $pdo->prepare("INSERT INTO season_standings (season_id, team_id, position, conference) VALUES (?,?,?,?)
                                          ON DUPLICATE KEY UPDATE position = VALUES(position), conference = VALUES(conference)");
                // Só a POSIÇÃO é gravada aqui, não os pontos dela. Quem lança
                // pontuação é o segundo salvamento, que soma seeds, prêmios e
                // playoffs (parciais incluídos, @see backend/pontos_parciais.php).
                $vistos = [];
                $gravaConf = function (array $lista, string $conf) use ($stmtStd, $seasonId, &$vistos) {
                    $pos = 1;
                    foreach ($lista as $tid) {
                        $tid = (int)$tid;
                        if ($tid <= 0 || isset($vistos[$tid])) continue;
                        $vistos[$tid] = true;
                        $stmtStd->execute([$seasonId, $tid, $pos, $conf]);
                        $pos++;
                    }
                };
                $gravaConf($stdLeste, 'LESTE');
                $gravaConf($stdOeste, 'OESTE');

                /* OS PONTOS DA CAMPANHA, que ninguém estava gravando.
                   Este bloco salvava só a colocação. Os pontos de posição —
                   5 pro 1º e 2º, 4 pro 3º e 4º, e assim por diante — só eram
                   escritos por outro caminho, que o card não usa. Resultado:
                   o admin lançava a temporada inteira e o total saía sem a
                   parte da temporada regular, somando apenas playoffs e
                   prêmios.

                   A régua é a de backend/pontuacao_ranking.php, a mesma que
                   a tela desenha. O UPDATE preserva playoff e prêmios: são
                   da etapa 2 e podem já estar gravados. */
                $stmtTemporada = $pdo->prepare("SELECT s.league, s.season_number, sp.sprint_number
                                                  FROM seasons s
                                             LEFT JOIN sprints sp ON sp.id = s.sprint_id
                                                 WHERE s.id = ?");
                $stmtTemporada->execute([$seasonId]);
                $dadosTemporada = $stmtTemporada->fetch(PDO::FETCH_ASSOC) ?: [];
                $ligaDaTemporada = (string)($dadosTemporada['league'] ?? '');

                /* A tabela não tem chave única em (time, temporada) — um
                   INSERT com ON DUPLICATE KEY não atualizaria nada, criaria
                   uma linha nova a cada salvamento e o time apareceria com
                   os pontos contados duas vezes. Por isso: UPDATE primeiro,
                   INSERT só se não houver linha. */
                $stmtAtualizaPts = $pdo->prepare("UPDATE team_ranking_points
                                                     SET league = ?, regular_season_position = ?, regular_season_points = ?
                                                   WHERE team_id = ? AND season_id = ?");
                $stmtCriaPts = $pdo->prepare("INSERT INTO team_ranking_points
                                                (team_id, season_id, league, regular_season_position, regular_season_points)
                                              VALUES (?, ?, ?, ?, ?)");
                $stmtTemPts = $pdo->prepare("SELECT COUNT(*) FROM team_ranking_points WHERE team_id = ? AND season_id = ?");

                foreach ([$stdLeste, $stdOeste] as $lista) {
                    $posicao = 1;
                    foreach ($lista as $tid) {
                        $tid = (int)$tid;
                        if ($tid > 0 && $ligaDaTemporada !== '') {
                            $pontos = pontosPorPosicao($posicao);
                            $stmtTemPts->execute([$tid, $seasonId]);
                            if ((int)$stmtTemPts->fetchColumn() > 0) {
                                $stmtAtualizaPts->execute([$ligaDaTemporada, $posicao, $pontos, $tid, $seasonId]);
                            } else {
                                $stmtCriaPts->execute([$tid, $seasonId, $ligaDaTemporada, $posicao, $pontos]);
                            }
                        }
                        $posicao++;
                    }
                }

                // Devolve os ajustes da loteria às linhas recém-criadas.
                if ($ajustesLoteria) {
                    $stmtVolta = $pdo->prepare("UPDATE season_standings
                                                   SET overall_position = ?, draft_tail_position = ?, lottery_group = ?
                                                 WHERE season_id = ? AND team_id = ?");
                    foreach ($ajustesLoteria as $ant) {
                        if ($ant['overall_position'] === null && $ant['draft_tail_position'] === null && $ant['lottery_group'] === null) continue;
                        $stmtVolta->execute([
                            $ant['overall_position'], $ant['draft_tail_position'], $ant['lottery_group'],
                            $seasonId, (int)$ant['team_id'],
                        ]);
                    }
                }

                /* A ORDEM GERAL DOS NÃO CLASSIFICADOS.
                   A posição por conferência não separa quem terminou no mesmo
                   degrau nos dois lados: o 15º do Leste e o 15º do Oeste são
                   iguais na tabela, e a loteria precisa saber qual dos dois
                   teve a campanha pior pra montar os grupos de bolinhas. Como
                   vitórias deixaram de ser cadastradas, essa informação não
                   existia em lugar nenhum — e o desempate acabava saindo da
                   ordem interna de uma consulta.

                   Então ela passa a ser DECLARADA: o admin ordena os que
                   ficaram de fora, do melhor pro pior, e isso vira
                   overall_position (17 em diante). É gravado por cima da
                   classificação de conferência, que continua valendo pro
                   chaveamento e pra pontuação de seed. */
                /* A ORDEM GERAL COMPLETA, do 1º ao último (16/09/2026).
                   Passou a valer pra liga inteira porque é ela que define as
                   moedas da FA e a ordem das picks de quem não vai pra
                   loteria. Chega como mapa posição → time: vaga em branco
                   fica em branco, sem empurrar os de baixo pra cima.

                   Antes de gravar, a ordem restaurada lá em cima é apagada: um
                   número antigo esquecido num time que não está no mapa
                   empataria com a posição nova de outro. */
                /* MAPA VAZIO NÃO APAGA NADA. Um salvamento feito com a seção
                   da ordem geral fora da tela (etapa 2, tela antiga em cache)
                   manda `{}` — e o UPDATE que limpa antes de gravar zerava a
                   ordem inteira da temporada, levando as moedas da FA de volta
                   pro ranking. Sem conteúdo, o que está gravado fica. */
                $posicoesGeral = is_array($input['ordem_geral_posicoes'] ?? null)
                    && $input['ordem_geral_posicoes'] !== []
                    ? $input['ordem_geral_posicoes'] : null;
                if ($posicoesGeral !== null) {
                    $pdo->prepare("UPDATE season_standings SET overall_position = NULL WHERE season_id = ?")
                        ->execute([$seasonId]);
                    $stmtGeral = $pdo->prepare("UPDATE season_standings SET overall_position = ?
                                                 WHERE season_id = ? AND team_id = ?");
                    ksort($posicoesGeral, SORT_NUMERIC);
                    $vistosGeral = [];
                    foreach ($posicoesGeral as $pos => $tid) {
                        $pos = (int)$pos; $tid = (int)$tid;
                        if ($pos <= 0 || $tid <= 0 || isset($vistosGeral[$tid])) continue;
                        $vistosGeral[$tid] = true;
                        $stmtGeral->execute([$pos, $seasonId, $tid]);
                    }
                }

                // O formato antigo (só quem ficou fora, a partir do 17º) segue
                // valendo pra uma tela que ainda não recarregou o JS novo.
                $ordemGeral = is_array($input['ordem_geral'] ?? null) ? $input['ordem_geral'] : [];
                if ($posicoesGeral === null && $ordemGeral) {
                    /* O primeiro de fora vem logo depois dos classificados — os
                       8 primeiros de cada conferência, contados no que acabou
                       de ser gravado. Era "total − tamanho da lista + 1": com as
                       vagas do 17º ao 30º sempre visíveis, uma lista preenchida
                       pela metade começaria no 21º em vez do 17º. */
                    $stClass = $pdo->prepare("SELECT COUNT(*) FROM season_standings WHERE season_id = ? AND position <= 8");
                    $stClass->execute([$seasonId]);
                    $primeiroDeFora = (int)$stClass->fetchColumn() + 1;

                    $stmtGeral = $pdo->prepare("UPDATE season_standings SET overall_position = ?
                                                 WHERE season_id = ? AND team_id = ?");
                    $numero = $primeiroDeFora;
                    $vistosGeral = [];
                    foreach ($ordemGeral as $tid) {
                        $tid = (int)$tid;
                        if ($tid <= 0 || isset($vistosGeral[$tid])) continue;
                        $vistosGeral[$tid] = true;
                        $stmtGeral->execute([$numero, $seasonId, $tid]);
                        $numero++;
                    }
                }

                /* QUEM PERDEU O 7x8.
                   É o único grupo da loteria que não se deduz de posição
                   nenhuma — ter perdido aquele jogo é resultado. Enquanto a
                   loteria adivinhava, pegando "os 2 menos ruins que
                   sobraram", times que sequer foram ao play-in apareciam
                   como derrotados nele, com a menor chance da urna.

                   Só o grupo 4 é escrito aqui. Os outros podem ter sido
                   marcados na tela da loteria, e um salvamento de campanha
                   não pode apagar o que foi ajustado lá. */
                if (array_key_exists('perdedores_7x8', $input)) {
                    if (!$pdo->query("SHOW COLUMNS FROM season_standings LIKE 'lottery_group'")->fetch()) {
                        $pdo->exec("ALTER TABLE season_standings ADD COLUMN lottery_group INT NULL AFTER overall_position");
                    }
                    // Já lido e validado lá em cima, antes da transação abrir —
                    // é o mesmo valor, e refazer o parse aqui abriria espaço
                    // pras duas leituras discordarem.
                    $perdedores = $perdedores7x8;

                    // Desmarcar é tão importante quanto marcar: quem saiu da
                    // lista precisa perder o rótulo, e só quem tinha o 4.
                    if ($perdedores) {
                        $ph = implode(',', array_fill(0, count($perdedores), '?'));
                        $pdo->prepare("UPDATE season_standings SET lottery_group = NULL
                                        WHERE season_id = ? AND lottery_group = 4 AND team_id NOT IN ($ph)")
                            ->execute(array_merge([$seasonId], $perdedores));
                        $stmt7x8 = $pdo->prepare("UPDATE season_standings SET lottery_group = 4
                                                   WHERE season_id = ? AND team_id = ?");
                        foreach ($perdedores as $tid) $stmt7x8->execute([$seasonId, $tid]);
                    } else {
                        $pdo->prepare("UPDATE season_standings SET lottery_group = NULL
                                        WHERE season_id = ? AND lottery_group = 4")->execute([$seasonId]);
                    }
                }

                // Prêmios estendidos: exclusivos da ELITE, porque é lá que o
                // bônus de cap existe. Nas outras ligas o campo nem aparece na
                // tela, e aqui a checagem fecha a porta pelo outro lado.
                //
                // `extended_tipos` diz QUAIS tipos esta etapa substitui. Sem
                // ele a etapa 1 apagaria o Finals MVP, que é preenchido só na
                // etapa 2 — o DELETE varria os seis tipos e o INSERT só
                // devolvia cinco.
                if ($leagueR === 'ELITE') {
                    substituirPremiosEstendidos(
                        $pdo, $seasonId,
                        $input['extended_awards'] ?? [],
                        $input['extended_tipos'] ?? []
                    );
                }

                // A regular acabou: congela a tática de cada time como ela
                // está agora. Daqui pra frente, o que o time mexer é tática de
                // playoff, e é isso que o card de Táticas passa a mostrar.
                //
                // SÓ NA PRIMEIRA VEZ. Num salvamento de correção — voltar dias
                // depois pra arrumar uma posição — as equipes já montaram
                // tática de playoff, e refazer o retrato congelaria essas
                // táticas como se fossem as da temporada regular. O card
                // zeraria o vermelho de todo mundo e a informação de quem
                // mexeu pros playoffs se perderia sem aviso. Retrato é
                // registro de um instante: tirado uma vez, vale como está.
                if (!$ehCorrecao) snapshotTaticasOffs($pdo, $leagueR);

                salvarRegistroRascunho($pdo, $seasonId, $leagueR, 'playoffs', $input['dados'] ?? null);
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }

            /* O RANKING ANDA JÁ NESTE BOTÃO: posição, prêmios e NBA Cup.
               Até 23/12/2026 ele esperava o registro final, pra não mostrar
               temporada pela metade; o Marcos pediu ao vivo. A conta é refeita
               inteira a cada gravação, então corrigir e salvar de novo não
               soma duas vezes. @see backend/pontos_parciais.php */
            $aoVivo = pontosParciaisLancar($pdo, $seasonId);

            /* A urna fecha aqui. @see loteriaTravarOrdem, em
               backend/loteria_grupos.php — grava uma vez e nunca mais, então
               a correção de dias depois não reabre o sorteio. Fora da
               transação de propósito: se ela falhar, a classificação salva
               continua salva, e a cerimônia volta a sortear na hora. */
            try {
                require_once dirname(__DIR__) . '/backend/loteria_grupos.php';
                loteriaTravarOrdem($pdo, $seasonId, (string)$leagueR);
            } catch (Throwable $e) {
                error_log('[seasons/loteria] travar ordem: ' . $e->getMessage());
            }

            /* OS ENVIOS DE IMAGEM VOLTAM A ZERO AQUI, no primeiro botão.
               Ficavam no registro da pontuação final (a etapa 2), e isso
               chegava tarde: é ao registrar a regular que o GM quer mandar as
               estatísticas da temporada, e os envios dela já tinham sido
               gastos durante o ano — o upload ficava travado no meio do
               trabalho. Em 07/10/2026 o Marcos pediu no primeiro botão.

               Chamado SEMPRE, inclusive numa correção: quem decide é a marca
               em `vision_envios_zerados`, que garante uma vez por temporada.
               Condicionar ao `$ehCorrecao` seria pior — se a primeira chamada
               falhasse, nenhuma correção tentaria de novo.
               @see backend/vision_uso.php */
            try {
                require_once dirname(__DIR__) . '/backend/vision_uso.php';
                $zerados = visionZerarNoRegistroDaRegular($pdo, (string)$leagueR, (int)$seasonId);
                if ($zerados !== null) {
                    error_log("[save_temporada_regular] envios de imagem zerados na {$leagueR}: {$zerados} time(s)");
                }
            } catch (Throwable $e) {
                // Acessório: não pode derrubar uma classificação já gravada.
                error_log('[save_temporada_regular] zerar envios de imagem: ' . $e->getMessage());
            }

            /* AS APOSTAS DO PLAYOFF NASCEM AQUI, e não no cron do dia.
               O chaveamento sai da classificação (1x8, 2x7, 3x6, 4x5), e é
               ESTE salvamento que a torna definitiva — antes dele seria chute.
               O calendário não resolveria: a RISE tem Regular e Playoffs na
               mesma sexta, então o dia não distingue as duas, e a ROOKIE não
               tem entrada de Playoffs nenhuma.

               SÓ NA PRIMEIRA VEZ. Numa correção a classificação muda, mas a
               aposta já pode ter palpite de meia liga dentro — recriar não
               recria (a trava é por liga+temporada+tipo), e trocar os times
               por baixo de quem já apostou seria pior que deixar o admin
               ajustar à mão.

               Fora da transação e engolindo o erro, igual à urna acima: se
               isto falhar, a classificação salva continua salva. Aposta é
               consequência do registro, não parte dele. */
            if (!$ehCorrecao) {
                try {
                    /* AS APOSTAS DE PLAYOFF NÃO NASCEM MAIS SOZINHAS.
                       Decisão do Marcos (19/10/2026). Eram elas a maior parte
                       do que o robô criava — 121 das 160 — e também a maior
                       parte do que foi cancelado depois: 15 das 90 séries e 2
                       dos 8 seed1 viraram lixo, cada uma depois de passar pelo
                       grupo com @todos.

                       O chaveamento registrado continua sendo a deixa certa
                       pra criar as apostas da fase — só que agora quem decide
                       é quem registrou, no botão "Criar apostas do dia" do
                       admin, que monta o catálogo inteiro incluindo as de
                       playoff. @see cron/apostas.php */
                } catch (Throwable $e) {
                    error_log('[seasons/apostas] criar playoffs: ' . $e->getMessage());
                }
            }

            echo json_encode([
                'success'   => true,
                'correcao'  => $ehCorrecao,
                'message'   => $ehCorrecao
                    ? 'Classificação atualizada. A Tabela e a loteria já leem os novos números.'
                    : 'Temporada regular salva. A tabela e a loteria já enxergam esta classificação.',
                'pontos_ao_vivo' => $aoVivo,
            ]);
            break;
        }

        case 'check_season_history':
            $seasonId = isset($_GET['season_id']) ? (int)$_GET['season_id'] : 0;
            if (!$seasonId) throw new Exception('season_id é obrigatório');
            $stmtChk = $pdo->prepare("SELECT id FROM season_history WHERE season_id = ? LIMIT 1");
            $stmtChk->execute([$seasonId]);
            echo json_encode(['success' => true, 'registered' => (bool)$stmtChk->fetch()]);
            break;

        // ========== REGISTRAR PONTUAÇÃO (SEM AVANÇAR TEMPORADA) ==========
        case 'register_pontuacao':
            if ($method !== 'POST') throw new Exception('Método inválido');

            $input = json_decode(file_get_contents('php://input'), true);
            $seasonId = isset($input['season_id']) ? (int)$input['season_id'] : null;
            $champion = isset($input['champion']) ? (int)$input['champion'] : null;
            $runnerUp = isset($input['runner_up']) ? (int)$input['runner_up'] : null;

            $firstRound  = isset($input['first_round_losses'])       && is_array($input['first_round_losses'])       ? array_map('intval', array_filter($input['first_round_losses']))       : [];
            $secondRound = isset($input['second_round_losses'])      && is_array($input['second_round_losses'])      ? array_map('intval', array_filter($input['second_round_losses']))      : [];
            $confFinal   = isset($input['conference_final_losses'])  && is_array($input['conference_final_losses'])  ? array_map('intval', array_filter($input['conference_final_losses']))  : [];

            if (!$seasonId || !$champion || !$runnerUp) throw new Exception('Dados incompletos: season_id, champion e runner_up são obrigatórios');

            $allEliminated = array_merge($firstRound, $secondRound, $confFinal);
            if (count(array_unique($allEliminated)) !== count($allEliminated)) throw new Exception('Um time não pode ser marcado em mais de uma fase eliminada');
            if (in_array($champion, $allEliminated) || in_array($runnerUp, $allEliminated)) throw new Exception('Não inclua campeão ou vice nas fases de eliminados');

            ensurePlayerSeasonLogTable($pdo);
            // Uma linha por time/temporada. Sem a chave, corrigir um registro
            // inseria uma segunda linha e o total dobrava — ver a função.
            ensureRankingPointsSchema($pdo);
            if (!columnExists($pdo, 'teams', 'ranking_titles')) $pdo->exec("ALTER TABLE teams ADD COLUMN ranking_titles INT NOT NULL DEFAULT 0");
            $stmtShCheck = $pdo->query("SHOW TABLES LIKE 'season_history'");
            if (!$stmtShCheck->fetch()) {
                $pdo->exec("CREATE TABLE IF NOT EXISTS season_history (
                    id INT AUTO_INCREMENT PRIMARY KEY, season_id INT NOT NULL, league VARCHAR(20),
                    sprint_number INT, season_number INT, year INT,
                    champion_team_id INT NULL, runner_up_team_id INT NULL,
                    mvp_player VARCHAR(100) NULL, mvp_team_id INT NULL,
                    dpoy_player VARCHAR(100) NULL, dpoy_team_id INT NULL,
                    mip_player VARCHAR(100) NULL, mip_team_id INT NULL,
                    sixth_man_player VARCHAR(100) NULL, sixth_man_team_id INT NULL,
                    roy_player VARCHAR(100) NULL, roy_team_id INT NULL,
                    nba_cup_team_id INT NULL,
                    UNIQUE KEY unique_season_history (season_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            }
            try {
                $chkRoy = $pdo->query("SHOW COLUMNS FROM season_history LIKE 'roy_player'");
                if (!$chkRoy->fetch()) {
                    $pdo->exec("ALTER TABLE season_history ADD COLUMN roy_player VARCHAR(100) NULL AFTER sixth_man_team_id");
                    $pdo->exec("ALTER TABLE season_history ADD COLUMN roy_team_id INT NULL AFTER roy_player");
                }
                $chkNbaCup = $pdo->query("SHOW COLUMNS FROM season_history LIKE 'nba_cup_team_id'");
                if (!$chkNbaCup->fetch()) {
                    $afterColumn = columnExists($pdo, 'season_history', 'roy_team_id') ? 'roy_team_id' : 'sixth_man_team_id';
                    $pdo->exec("ALTER TABLE season_history ADD COLUMN nba_cup_team_id INT NULL AFTER {$afterColumn}");
                }
            } catch (Exception $ignored) {}

            // Índice do Hall da Fama: também é DDL, e o registro do campeão lá
            // embaixo depende dele — tem que sair antes da transação abrir.
            ensureHallOfFameLeagueUnique($pdo);

            // Garantir tabela de classificação (posição final de TODOS os times por temporada).
            // DDL causa commit implícito no MySQL, então roda antes de beginTransaction.
            // As colunas da loteria entram aqui pelo mesmo motivo: o guard que as
            // preserva mais abaixo faz SELECT nelas, e num banco sem elas a
            // consulta quebraria o lançamento inteiro.
            loteriaGarantirColunas($pdo);
            $pdo->exec("CREATE TABLE IF NOT EXISTS season_standings (
                id INT AUTO_INCREMENT PRIMARY KEY,
                season_id INT NOT NULL,
                team_id INT NOT NULL,
                position INT NOT NULL,
                conference VARCHAR(20) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_season_team (season_id, team_id),
                INDEX idx_season_pos (season_id, position)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            try {
                $chkConf = $pdo->query("SHOW COLUMNS FROM season_standings LIKE 'conference'");
                if (!$chkConf->fetch()) {
                    $pdo->exec("ALTER TABLE season_standings ADD COLUMN conference VARCHAR(20) NULL AFTER position");
                }
            } catch (Exception $ignored) {}

            // A tabela de series precisa existir ANTES da transacao: CREATE TABLE
            // faz commit implicito no MySQL, e o ensure sai calado se ja houver
            // transacao aberta — na primeira gravacao o INSERT nao acharia a tabela.
            ensurePlayoffSeriesTable($pdo);

            // Uma conta ao vivo ainda rodando não pode gravar por cima deste
            // registro. Solta sozinha no fim da requisição se algo falhar.
            pontosTrancar($pdo, $seasonId);

            $pdo->beginTransaction();
            $stmtSeason2 = $pdo->prepare("SELECT s.league, s.season_number, s.year, COALESCE(sp.sprint_number, 1) AS sprint_number FROM seasons s LEFT JOIN sprints sp ON s.sprint_id = sp.id WHERE s.id = ?");
            $stmtSeason2->execute([$seasonId]);
            $seasonData2 = $stmtSeason2->fetch();
            if (!$seasonData2) throw new Exception('Temporada não encontrada');
            $league2       = $seasonData2['league'];
            $seasonNumber2 = (int)($seasonData2['season_number'] ?? 1);
            $sprintNumber2 = (int)($seasonData2['sprint_number'] ?? 1);
            $nbaCupTeamId2 = ($league2 === 'ELITE' && !empty($input['nba_cup_team_id'])) ? (int)$input['nba_cup_team_id'] : null;

            /* Já tinha resultado de playoffs? Então isto é CORREÇÃO de uma temporada já
               registrada, e não o registro dela. A trava de troca por elenco só liga no
               registro de verdade (lá embaixo): reabrir uma temporada antiga pra consertar
               um prêmio não pode religar uma trava que o admin desligou de propósito. */
            $stmtJaReg = $pdo->prepare("SELECT 1 FROM playoff_results WHERE season_id = ? LIMIT 1");
            $stmtJaReg->execute([$seasonId]);
            $jaRegistrada2 = (bool)$stmtJaReg->fetchColumn();

            $pdo->prepare("DELETE FROM playoff_results WHERE season_id = ?")->execute([$seasonId]);
            // Só limpa os prêmios simples; os estendidos (finals_mvp, all_nba_*, all_def_*)
            // têm cadastro próprio e não podem ser apagados aqui.
            $pdo->prepare("DELETE FROM season_awards WHERE season_id = ? AND award_type IN ('mvp','dpoy','mip','6th_man','roy')")->execute([$seasonId]);

            $stmtPO2 = $pdo->prepare("INSERT INTO playoff_results (season_id, team_id, position) VALUES (?, ?, ?)");
            $stmtPO2->execute([$seasonId, $champion, 'champion']);
            $stmtPO2->execute([$seasonId, $runnerUp, 'runner_up']);
            foreach ($firstRound  as $tid) $stmtPO2->execute([$seasonId, $tid, 'first_round']);
            foreach ($secondRound as $tid) $stmtPO2->execute([$seasonId, $tid, 'second_round']);
            foreach ($confFinal   as $tid) $stmtPO2->execute([$seasonId, $tid, 'conference_final']);

            // Alem de ONDE cada time parou, guarda a serie inteira: quem
            // enfrentou quem, quem passou e em quantos jogos. E o que
            // permite responder "o X ja passou pelo Y?".
            if (!empty($input['series']) && is_array($input['series'])) {
                salvarPlayoffSeries($pdo, (int)$seasonId, (string)$league2, $input['series']);
            }

            $stmtAw2 = $pdo->prepare("INSERT INTO season_awards (season_id, team_id, award_type, player_name) VALUES (?, ?, ?, ?)");
            $awardsMap2 = [];
            foreach (['mvp', 'dpoy', 'mip', 'sixth_man', 'roy'] as $atype) {
                $tKey = $atype . '_team_id';
                if (!empty($input[$tKey])) {
                    $tId2 = (int)$input[$tKey];
                    $playerName = !empty($input[$atype]) ? $input[$atype] : null;
                    $stmtAw2->execute([$seasonId, $tId2, ($atype === 'sixth_man' ? '6th_man' : $atype), $playerName]);
                    $awardsMap2[$tId2] = ($awardsMap2[$tId2] ?? 0) + 1;
                }
            }

            $teamStats2 = [];
            $initT2 = function($tid) use (&$teamStats2) {
                if (!isset($teamStats2[$tid])) $teamStats2[$tid] = ['playoff_champion'=>0,'playoff_runner_up'=>0,'playoff_conference_finals'=>0,'playoff_second_round'=>0,'playoff_first_round'=>0,'playoff_points'=>0,'awards_count'=>0,'awards_points'=>0];
            };
            $initT2($champion); $teamStats2[$champion]['playoff_champion'] = 1; $teamStats2[$champion]['playoff_points'] = pontosDePlayoff('champion');
            $initT2($runnerUp); $teamStats2[$runnerUp]['playoff_runner_up'] = 1; $teamStats2[$runnerUp]['playoff_points'] = pontosDePlayoff('runner_up');
            foreach ($confFinal   as $tid) { $initT2($tid); $teamStats2[$tid]['playoff_conference_finals'] = 1; $teamStats2[$tid]['playoff_points'] = pontosDePlayoff('conference_final'); }
            foreach ($secondRound as $tid) { $initT2($tid); $teamStats2[$tid]['playoff_second_round'] = 1;      $teamStats2[$tid]['playoff_points'] = pontosDePlayoff('second_round'); }
            foreach ($firstRound  as $tid) { $initT2($tid); $teamStats2[$tid]['playoff_first_round'] = 1;       $teamStats2[$tid]['playoff_points'] = pontosDePlayoff('first_round'); }
            foreach ($awardsMap2  as $tid => $cnt) { $initT2($tid); $teamStats2[$tid]['awards_count'] = $cnt; $teamStats2[$tid]['awards_points'] = $cnt * PONTOS_POR_PREMIO; }
            if ($nbaCupTeamId2) {
                $initT2($nbaCupTeamId2);
                $teamStats2[$nbaCupTeamId2]['awards_count'] += 1;
                $teamStats2[$nbaCupTeamId2]['awards_points'] += PONTOS_NBA_CUP;
            }

            /* ZERA O PARCIAL ANTES. O upsert abaixo só passa por quem tem
               playoff ou prêmio no registro final: um prêmio trocado de time
               depois do 1º botão continuaria contando pro time antigo. A
               posição fica — ela não é escrita aqui. */
            $pdo->prepare("UPDATE team_ranking_points
                              SET playoff_champion = 0, playoff_runner_up = 0, playoff_conference_finals = 0,
                                  playoff_second_round = 0, playoff_first_round = 0, playoff_points = 0,
                                  awards_count = 0, awards_points = 0
                            WHERE season_id = ?")->execute([$seasonId]);

            $stmtRk2 = $pdo->prepare("INSERT INTO team_ranking_points (team_id,season_id,league,playoff_champion,playoff_runner_up,playoff_conference_finals,playoff_second_round,playoff_first_round,playoff_points,awards_count,awards_points) VALUES (?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE playoff_champion=VALUES(playoff_champion),playoff_runner_up=VALUES(playoff_runner_up),playoff_conference_finals=VALUES(playoff_conference_finals),playoff_second_round=VALUES(playoff_second_round),playoff_first_round=VALUES(playoff_first_round),playoff_points=VALUES(playoff_points),awards_count=VALUES(awards_count),awards_points=VALUES(awards_points)");
            foreach ($teamStats2 as $tid => $s2) $stmtRk2->execute([$tid,$seasonId,$league2,$s2['playoff_champion'],$s2['playoff_runner_up'],$s2['playoff_conference_finals'],$s2['playoff_second_round'],$s2['playoff_first_round'],$s2['playoff_points'],$s2['awards_count'],$s2['awards_points']]);

            $pdo->prepare("UPDATE teams SET ranking_titles = COALESCE(ranking_titles,0)+1 WHERE id = ?")->execute([$champion]);

            // Campeão já registrado anteriormente pra essa temporada (se houver), pra manter o
            // Hall da Fama consistente mesmo se o admin corrigir o campeão depois de já ter registrado.
            $stmtPrevChampion = $pdo->prepare("SELECT champion_team_id FROM season_history WHERE season_id = ?");
            $stmtPrevChampion->execute([$seasonId]);
            $prevChampionRaw = $stmtPrevChampion->fetchColumn();
            $prevChampion = ($prevChampionRaw !== false && $prevChampionRaw !== null) ? (int)$prevChampionRaw : null;

            $pdo->prepare("INSERT INTO season_history (season_id,league,sprint_number,season_number,year,champion_team_id,runner_up_team_id,mvp_player,mvp_team_id,dpoy_player,dpoy_team_id,mip_player,mip_team_id,sixth_man_player,sixth_man_team_id,roy_player,roy_team_id,nba_cup_team_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE league=VALUES(league),sprint_number=VALUES(sprint_number),season_number=VALUES(season_number),year=VALUES(year),champion_team_id=VALUES(champion_team_id),runner_up_team_id=VALUES(runner_up_team_id),mvp_player=VALUES(mvp_player),mvp_team_id=VALUES(mvp_team_id),dpoy_player=VALUES(dpoy_player),dpoy_team_id=VALUES(dpoy_team_id),mip_player=VALUES(mip_player),mip_team_id=VALUES(mip_team_id),sixth_man_player=VALUES(sixth_man_player),sixth_man_team_id=VALUES(sixth_man_team_id),roy_player=VALUES(roy_player),roy_team_id=VALUES(roy_team_id),nba_cup_team_id=VALUES(nba_cup_team_id)")->execute([$seasonId,$league2,$sprintNumber2,$seasonNumber2,(int)($seasonData2['year']??date('Y')),$champion,$runnerUp,$input['mvp']??null,!empty($input['mvp_team_id'])?(int)$input['mvp_team_id']:null,$input['dpoy']??null,!empty($input['dpoy_team_id'])?(int)$input['dpoy_team_id']:null,$input['mip']??null,!empty($input['mip_team_id'])?(int)$input['mip_team_id']:null,$input['sixth_man']??null,!empty($input['sixth_man_team_id'])?(int)$input['sixth_man_team_id']:null,$input['roy']??null,!empty($input['roy_team_id'])?(int)$input['roy_team_id']:null,$nbaCupTeamId2]);

            // Hall da Fama: soma o título pro campeão (por liga), e se o campeão dessa
            // temporada estiver sendo corrigido, tira o título do campeão antigo primeiro.
            if ($prevChampion !== $champion) {
                if ($prevChampion !== null) {
                    hallOfFameRemoveTitle($pdo, $prevChampion, $league2);
                }
                hallOfFameAddTitle($pdo, $champion, $league2);
            }

            // Classificação final de TODOS os times (não só os 8 do playoff).
            // standings_leste / standings_oeste chegam ordenados (1º, 2º, ...) por conferência.
            $standingsLeste = (isset($input['standings_leste']) && is_array($input['standings_leste'])) ? $input['standings_leste'] : [];
            $standingsOeste = (isset($input['standings_oeste']) && is_array($input['standings_oeste'])) ? $input['standings_oeste'] : [];
            if ($standingsLeste || $standingsOeste) {
                /* O QUE A LOTERIA DECLAROU NÃO PODE MORRER AQUI.
                 *
                 * Este DELETE recria as linhas só com posição e conferência, e
                 * leva junto três colunas que ninguém consegue recalcular:
                 * overall_position, draft_tail_position e lottery_group. Elas
                 * são declaração do admin, não resultado de jogo.
                 *
                 * Em 27/09/2026 isso apagou a loteria da ROOKIE. Às 19:55 os
                 * grupos foram marcados — Minnesota e Toronto no G4, com uma
                 * bolinha cada; às 19:57 a pontuação da temporada foi lançada,
                 * este bloco rodou, e às 20:08 o sorteio saiu com os dois
                 * valendo duas bolinhas. Não houve erro em lugar nenhum: com o
                 * grupo vazio o sistema deduz que os dois só caíram no
                 * play-in, e a urna fica errada em silêncio.
                 *
                 * O salvamento da classificação já guardava e devolvia essas
                 * colunas; aqui faltava. Mesmo cuidado, mesma razão.
                 */
                $stmtGuardaPtos = $pdo->prepare("SELECT team_id, overall_position, draft_tail_position, lottery_group
                                                   FROM season_standings WHERE season_id = ?");
                $stmtGuardaPtos->execute([$seasonId]);
                $ajustesLoteriaPtos = $stmtGuardaPtos->fetchAll(PDO::FETCH_ASSOC);

                $pdo->prepare("DELETE FROM season_standings WHERE season_id = ?")->execute([$seasonId]);
                $stmtStanding = $pdo->prepare("INSERT INTO season_standings (season_id, team_id, position, conference) VALUES (?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE position = VALUES(position), conference = VALUES(conference)");
                $seenStandingTeams = [];
                $insertStandings = function(array $list, string $conf) use ($stmtStanding, $seasonId, &$seenStandingTeams) {
                    $pos = 1;
                    foreach ($list as $tid) {
                        $tid = (int)$tid;
                        if ($tid <= 0 || isset($seenStandingTeams[$tid])) continue;
                        $seenStandingTeams[$tid] = true;
                        $stmtStanding->execute([$seasonId, $tid, $pos, $conf]);
                        $pos++;
                    }
                };
                $insertStandings($standingsLeste, 'LESTE');
                $insertStandings($standingsOeste, 'OESTE');

                // Devolve o que a loteria declarou às linhas recém-criadas.
                if ($ajustesLoteriaPtos) {
                    $stmtVoltaPtos = $pdo->prepare("UPDATE season_standings
                                                       SET overall_position = ?, draft_tail_position = ?, lottery_group = ?
                                                     WHERE season_id = ? AND team_id = ?");
                    foreach ($ajustesLoteriaPtos as $ant) {
                        if ($ant['overall_position'] === null
                            && $ant['draft_tail_position'] === null
                            && $ant['lottery_group'] === null) continue;
                        $stmtVoltaPtos->execute([
                            $ant['overall_position'], $ant['draft_tail_position'], $ant['lottery_group'],
                            $seasonId, (int)$ant['team_id'],
                        ]);
                    }
                }
            }

            // Prêmios estendidos (só ELITE). Aqui vêm os SEIS tipos: o Finals
            // MVP, que é desta etapa, mais os da etapa 1 — o formulário
            // inteiro está na tela, então uma correção feita aqui num All-NBA
            // também precisa valer. Sem escopo informado a função entende
            // "todos", que é exatamente o caso.
            if ($league2 === 'ELITE' && !empty($input['extended_awards']) && is_array($input['extended_awards'])) {
                substituirPremiosEstendidos($pdo, (int)$seasonId, $input['extended_awards'], []);
            }

            $pdo->commit();
            snapshotPlayersForSeason($pdo, $seasonId, $league2);
            // O log desta temporada acabou de ser gravado: agora a conta fecha.
            recalcularTemporadasNaLiga($pdo, $league2);
            syncTeamSeasonPoints($pdo, $seasonId, $league2, $sprintNumber2, $seasonNumber2);
            // A hora em que a temporada foi pontuada é ESTA, não a do parcial:
            // o ranking por GM compara com ela pra saber de quem são os pontos.
            if (!$jaRegistrada2) {
                $pdo->prepare('UPDATE team_season_points SET created_at = NOW() WHERE season_id = ?')->execute([$seasonId]);
            }
            pontosDestrancar($pdo, $seasonId);
            // O registro fechou: o rascunho cumpriu o papel dele e sai de
            // cena, senão reabrir a tela mostraria o formulário meio cheio
            // de uma temporada que já está lançada.
            try {
                ensureRegistroRascunhoTable($pdo);
                $pdo->prepare("DELETE FROM season_registro_rascunho WHERE season_id = ?")->execute([$seasonId]);
            } catch (Throwable $ignored) {}

            /* TRAVA DE TROCA POR ELENCO: registrou a pontuação, a trava da liga LIGA
               (pedido do Marcos, 06/11/2026). A temporada acabou de ser fechada, então é
               a hora em que o time passa a ter que estar com as estatísticas dela
               lançadas pra trocar. Só no primeiro registro (correção não religa), e só se
               ela estava desligada — quem já ligou não muda nada. Falhar aqui NUNCA
               atrapalha o registro, que já foi gravado. @see backend/trava_elenco.php */
            $travaLigada2 = false;
            if (!$jaRegistrada2) {
                try {
                    require_once __DIR__ . '/../backend/trava_elenco.php';
                    if (empty(travaElencoConfig($pdo, (string)$league2)['ativa'])) {
                        travaElencoDefinirAtiva($pdo, (string)$league2, true, (int)($user['id'] ?? 0));
                        $travaLigada2 = true;
                    }
                } catch (Throwable $e) {
                    error_log('[seasons] ligar trava de elenco: ' . $e->getMessage());
                }
            }

            /* Os envios de imagem já voltaram a zero no PRIMEIRO botão, lá no
               registro da temporada regular — quando o GM de fato precisa
               deles. @see save_temporada_regular */
            echo json_encode(['success' => true, 'message' => 'Pontuação registrada!' . ($travaLigada2 ? ' Trava de troca por elenco ligada na ' . $league2 . '.' : ''),
                              'trava_elenco_ligada' => $travaLigada2]);
            break;

        // ========== RE-SINCRONIZAR PONTOS JA REGISTRADOS (BACKFILL) ==========
        // Reaproveita os dados ja corretos em team_ranking_points para preencher/corrigir
        // o detalhamento (points_regular/points_playoffs/points_prizes) em team_season_points,
        // sem precisar re-registrar campeao/vice/premiacoes.
        /* CONSERTO DAS TEMPORADAS JÁ REGISTRADAS.
           Enquanto o card não gravava os pontos de posição, cada temporada
           fechou com o total sem a parte da campanha. A classificação está
           salva — o que falta é aplicar a régua sobre ela.

           Só a edição em andamento: as anteriores estão encerradas e mexer
           no que já virou história é outro assunto. Roda quantas vezes
           quiser, porque reescreve pela colocação em vez de somar. */
        case 'recalcular_pontos_campanha':
            if ($method !== 'POST') throw new Exception('Método inválido');
            $input = json_decode(file_get_contents('php://input'), true);
            $league = strtoupper(trim((string)($input['league'] ?? '')));
            if (!in_array($league, ['ELITE', 'NEXT', 'RISE', 'ROOKIE'], true)) {
                throw new Exception('Informe a liga (ELITE, NEXT, RISE ou ROOKIE).');
            }

            if (!columnExists($pdo, 'team_ranking_points', 'regular_season_position')) {
                try { $pdo->exec("ALTER TABLE team_ranking_points ADD COLUMN regular_season_position INT NULL AFTER league"); } catch (Throwable $e) { /* já existe */ }
            }

            $stmtSprintAtiva = $pdo->prepare("SELECT id, sprint_number FROM sprints
                                               WHERE league = ? AND status = 'active'
                                            ORDER BY sprint_number DESC, id DESC LIMIT 1");
            $stmtSprintAtiva->execute([$league]);
            $sprintAtual = $stmtSprintAtiva->fetch(PDO::FETCH_ASSOC);
            if (!$sprintAtual) throw new Exception("A {$league} não tem uma edição em andamento.");

            // Só temporadas com classificação lançada: sem ela não há de onde tirar a colocação.
            $stmtTemps = $pdo->prepare("SELECT s.id, s.season_number FROM seasons s
                                         WHERE s.league = ? AND s.sprint_id = ?
                                           AND EXISTS (SELECT 1 FROM season_standings ss WHERE ss.season_id = s.id)
                                      ORDER BY s.season_number ASC");
            $stmtTemps->execute([$league, (int)$sprintAtual['id']]);
            $temporadas = $stmtTemps->fetchAll(PDO::FETCH_ASSOC);

            /* RECALCULA OS TRÊS BLOCOS, não só a campanha.
               Recalcular só a classificação bastava enquanto a régua de
               playoff não mudava. Mudou (o campeão passou a levar a final de
               conferência junto), e temporada já registrada guarda o número
               velho — o campeão continuaria valendo 7 pra sempre. Aqui a
               pontuação inteira é refeita a partir do que ficou REGISTRADO:
               a classificação, onde cada time parou no playoff e os prêmios.
               Ajuste manual feito no painel de revisão se perde nisto — é o
               que "recalcular" quer dizer. */
            $stmtStd = $pdo->prepare("SELECT ss.team_id, ss.position FROM season_standings ss WHERE ss.season_id = ?");
            $stmtPO  = $pdo->prepare("SELECT team_id, position FROM playoff_results WHERE season_id = ?");
            $stmtAw  = $pdo->prepare("SELECT team_id, COUNT(*) AS n FROM season_awards
                                       WHERE season_id = ? AND award_type IN ('mvp','dpoy','mip','6th_man','roy')
                                    GROUP BY team_id");
            $stmtCup = $pdo->prepare("SELECT nba_cup_team_id FROM season_history WHERE season_id = ?");

            $colunaDaFase = [
                'champion'         => 'playoff_champion',
                'runner_up'        => 'playoff_runner_up',
                'conference_final' => 'playoff_conference_finals',
                'second_round'     => 'playoff_second_round',
                'first_round'      => 'playoff_first_round',
            ];
            $stmtAtualiza = $pdo->prepare("UPDATE team_ranking_points
                                              SET league = ?, regular_season_position = ?, regular_season_points = ?,
                                                  playoff_champion = ?, playoff_runner_up = ?, playoff_conference_finals = ?,
                                                  playoff_second_round = ?, playoff_first_round = ?, playoff_points = ?,
                                                  awards_count = ?, awards_points = ?
                                            WHERE team_id = ? AND season_id = ?");
            $stmtCria = $pdo->prepare("INSERT INTO team_ranking_points
                                         (team_id, season_id, league, regular_season_position, regular_season_points,
                                          playoff_champion, playoff_runner_up, playoff_conference_finals,
                                          playoff_second_round, playoff_first_round, playoff_points,
                                          awards_count, awards_points)
                                       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)");
            $stmtTem = $pdo->prepare("SELECT COUNT(*) FROM team_ranking_points WHERE team_id = ? AND season_id = ?");

            $relatorio = [];
            foreach ($temporadas as $t) {
                $sid = (int)$t['id'];
                // No meio dos playoffs, prêmio e chave ainda moram no rascunho:
                // recalcular pelo registrado zeraria os dois.
                if (pontosParciaisEmAndamento($pdo, $sid)) { pontosParciaisLancar($pdo, $sid); continue; }
                $stmtStd->execute([$sid]);
                $linhas = $stmtStd->fetchAll(PDO::FETCH_ASSOC);
                $somaAntes = (int)$pdo->query("SELECT COALESCE(SUM(COALESCE(regular_season_points,0) + COALESCE(playoff_points,0) + COALESCE(awards_points,0)),0) FROM team_ranking_points WHERE season_id = {$sid}")->fetchColumn();

                // Onde cada time parou no playoff.
                $stmtPO->execute([$sid]);
                $fase = [];
                foreach ($stmtPO->fetchAll(PDO::FETCH_ASSOC) as $r) $fase[(int)$r['team_id']] = (string)$r['position'];

                // Prêmios individuais, mais a NBA Cup (só a ELITE tem).
                $stmtAw->execute([$sid]);
                $premios = [];
                foreach ($stmtAw->fetchAll(PDO::FETCH_ASSOC) as $r) $premios[(int)$r['team_id']] = (int)$r['n'];
                $stmtCup->execute([$sid]);
                $cupTeam = (int)($stmtCup->fetchColumn() ?: 0);

                $soma = 0;
                foreach ($linhas as $l) {
                    $tid = (int)$l['team_id'];
                    $pos = (int)$l['position'];
                    $ptsReg = pontosPorPosicao($pos);

                    $etapa = $fase[$tid] ?? null;
                    $ptsPO = $etapa ? pontosDePlayoff($etapa) : 0;
                    $flags = ['playoff_champion' => 0, 'playoff_runner_up' => 0, 'playoff_conference_finals' => 0,
                              'playoff_second_round' => 0, 'playoff_first_round' => 0];
                    if ($etapa && isset($colunaDaFase[$etapa])) $flags[$colunaDaFase[$etapa]] = 1;

                    $nPremios = $premios[$tid] ?? 0;
                    $ptsAw = $nPremios * PONTOS_POR_PREMIO;
                    if ($cupTeam && $cupTeam === $tid) { $nPremios++; $ptsAw += PONTOS_NBA_CUP; }

                    $soma += $ptsReg + $ptsPO + $ptsAw;
                    $stmtTem->execute([$tid, $sid]);
                    if ((int)$stmtTem->fetchColumn() > 0) {
                        $stmtAtualiza->execute([$league, $pos, $ptsReg,
                            $flags['playoff_champion'], $flags['playoff_runner_up'], $flags['playoff_conference_finals'],
                            $flags['playoff_second_round'], $flags['playoff_first_round'], $ptsPO,
                            $nPremios, $ptsAw, $tid, $sid]);
                    } else {
                        $stmtCria->execute([$tid, $sid, $league, $pos, $ptsReg,
                            $flags['playoff_champion'], $flags['playoff_runner_up'], $flags['playoff_conference_finals'],
                            $flags['playoff_second_round'], $flags['playoff_first_round'], $ptsPO,
                            $nPremios, $ptsAw]);
                    }
                }

                syncTeamSeasonPoints($pdo, $sid, $league, (int)$sprintAtual['sprint_number'], (int)$t['season_number']);
                $relatorio[] = [
                    'temporada' => (int)$t['season_number'],
                    'times'     => count($linhas),
                    'antes'     => $somaAntes,
                    'depois'    => $soma,
                ];
            }

            echo json_encode([
                'success'    => true,
                'liga'       => $league,
                'sprint'     => (int)$sprintAtual['sprint_number'],
                'temporadas' => $relatorio,
                'message'    => count($relatorio) . ' temporada(s) recalculada(s).',
            ]);
            break;

        case 'resync_season_points':
            if ($method !== 'POST') throw new Exception('Método inválido');
            $input = json_decode(file_get_contents('php://input'), true);
            $seasonId = isset($input['season_id']) ? (int)$input['season_id'] : 0;
            if (!$seasonId) throw new Exception('season_id é obrigatório');

            $stmtSeason3 = $pdo->prepare("SELECT s.league, s.season_number, COALESCE(sp.sprint_number, 1) AS sprint_number FROM seasons s LEFT JOIN sprints sp ON s.sprint_id = sp.id WHERE s.id = ?");
            $stmtSeason3->execute([$seasonId]);
            $seasonData3 = $stmtSeason3->fetch(PDO::FETCH_ASSOC);
            if (!$seasonData3) throw new Exception('Temporada não encontrada');

            syncTeamSeasonPoints($pdo, $seasonId, $seasonData3['league'], (int)$seasonData3['sprint_number'], (int)$seasonData3['season_number']);
            echo json_encode(['success' => true, 'message' => 'Pontuação re-sincronizada']);
            break;

        // ========== AUDITORIA — SOMENTE LEITURA, NÃO ALTERA NADA ==========
        // 1) Times/temporadas com linhas duplicadas em team_ranking_points (causa de soma inflada)
        // 2) Times cujo total acumulado (teams.ranking_points) nao bate com a soma de team_season_points
        case 'audit_points_integrity':
            $league = $_REQUEST['league'] ?? null;
            if (!$league) throw new Exception('league é obrigatória');

            $stmtDup = $pdo->prepare("
                SELECT trp.season_id, s.season_number, COALESCE(sp.sprint_number,1) AS sprint_number, s.year,
                       trp.team_id, CONCAT(t.city,' ',t.name) AS team_name,
                       COUNT(*) AS row_count,
                       SUM(COALESCE(trp.regular_season_points,0)) AS reg_sum,
                       SUM(COALESCE(trp.playoff_points,0)) AS po_sum,
                       SUM(COALESCE(trp.awards_points,0)) AS pr_sum
                FROM team_ranking_points trp
                LEFT JOIN teams t ON t.id = trp.team_id
                LEFT JOIN seasons s ON s.id = trp.season_id
                LEFT JOIN sprints sp ON s.sprint_id = sp.id
                WHERE trp.league = ?
                GROUP BY trp.season_id, trp.team_id, s.season_number, sp.sprint_number, s.year, t.city, t.name
                HAVING row_count > 1
                ORDER BY trp.season_id, row_count DESC
            ");
            $stmtDup->execute([$league]);
            $duplicates = $stmtDup->fetchAll(PDO::FETCH_ASSOC);

            $rankingMismatches = [];
            if (columnExists($pdo, 'teams', 'ranking_points')) {
                $stmtMis = $pdo->prepare("
                    SELECT t.id AS team_id, CONCAT(t.city,' ',t.name) AS team_name,
                           COALESCE(t.ranking_points,0) AS current_total,
                           COALESCE(SUM(tsp.points),0) AS sum_season_points
                    FROM teams t
                    LEFT JOIN team_season_points tsp ON tsp.team_id = t.id
                    WHERE t.league = ?
                    GROUP BY t.id, t.city, t.name, t.ranking_points
                    HAVING COALESCE(t.ranking_points,0) <> COALESCE(SUM(tsp.points),0)
                    ORDER BY ABS(COALESCE(t.ranking_points,0) - COALESCE(SUM(tsp.points),0)) DESC
                ");
                $stmtMis->execute([$league]);
                $rankingMismatches = $stmtMis->fetchAll(PDO::FETCH_ASSOC);
            }

            // Temporadas registradas cujo team_season_points.points diverge do que team_ranking_points somaria hoje.
            // So considera temporadas que REALMENTE tem linhas em team_ranking_points (registradas pelo wizard novo);
            // temporadas antigas registradas pelo sistema legado (sem linhas em team_ranking_points) sao ignoradas
            // aqui, pois recomputed_points=0 nesse caso nao indica bug, so um caminho de registro diferente.
            $stmtSeasonDrift = $pdo->prepare("
                SELECT tsp.season_id, tsp.team_id, CONCAT(t.city,' ',t.name) AS team_name,
                       tsp.points AS stored_points,
                       SUM(COALESCE(trp.regular_season_points,0)+COALESCE(trp.playoff_points,0)+COALESCE(trp.awards_points,0)) AS recomputed_points,
                       COUNT(trp.id) AS trp_row_count
                FROM team_season_points tsp
                LEFT JOIN teams t ON t.id = tsp.team_id
                INNER JOIN team_ranking_points trp ON trp.season_id = tsp.season_id AND trp.team_id = tsp.team_id
                WHERE tsp.league = ?
                GROUP BY tsp.season_id, tsp.team_id, t.city, t.name, tsp.points
                HAVING tsp.points <> SUM(COALESCE(trp.regular_season_points,0)+COALESCE(trp.playoff_points,0)+COALESCE(trp.awards_points,0))
                ORDER BY tsp.season_id
            ");
            $stmtSeasonDrift->execute([$league]);
            $seasonDrift = $stmtSeasonDrift->fetchAll(PDO::FETCH_ASSOC);

            // Cobertura por categoria: quais temporadas tem cada categoria (seed/playoff/premios) zerada
            // em team_ranking_points, para confirmar que a divergencia vem de uma categoria nunca preenchida.
            $stmtCoverage = $pdo->prepare("
                SELECT trp.season_id, s.season_number, COALESCE(sp.sprint_number,1) AS sprint_number, s.year,
                       SUM(COALESCE(trp.regular_season_points,0)) AS regular_total,
                       SUM(COALESCE(trp.playoff_points,0)) AS playoff_total,
                       SUM(COALESCE(trp.awards_points,0)) AS awards_total
                FROM team_ranking_points trp
                LEFT JOIN seasons s ON s.id = trp.season_id
                LEFT JOIN sprints sp ON s.sprint_id = sp.id
                WHERE trp.league = ?
                GROUP BY trp.season_id, s.season_number, sp.sprint_number, s.year
                ORDER BY trp.season_id
            ");
            $stmtCoverage->execute([$league]);
            $seasonCoverage = $stmtCoverage->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode([
                'success' => true,
                'league' => $league,
                'duplicate_rows' => $duplicates,
                'ranking_mismatches' => $rankingMismatches,
                'season_drift' => $seasonDrift,
                'season_coverage' => $seasonCoverage,
            ]);
            break;

        // ========== RECALCULO OFICIAL (SOMENTE LEITURA) ==========
        // Recalcula os pontos do zero a partir das tabelas de origem (season_standings,
        // playoff_results, season_awards, season_history) usando a formula oficial das
        // diretrizes, e compara com o total ja salvo em team_season_points. Nao altera nada.
        case 'recalculate_points_check':
            $league = $_REQUEST['league'] ?? null;
            if (!$league) throw new Exception('league é obrigatória');

            $stmtSeasons = $pdo->prepare("
                SELECT s.id AS season_id, s.season_number, COALESCE(sp.sprint_number,1) AS sprint_number, s.year
                FROM seasons s
                LEFT JOIN sprints sp ON s.sprint_id = sp.id
                WHERE s.league = ?
                ORDER BY s.id
            ");
            $stmtSeasons->execute([$league]);
            $seasonsList = $stmtSeasons->fetchAll(PDO::FETCH_ASSOC);

            $stmtStored = $pdo->prepare("SELECT team_id, points FROM team_season_points WHERE season_id = ? AND league = ?");
            $stmtStanding = $pdo->prepare("SELECT team_id, position FROM season_standings WHERE season_id = ?");
            $stmtPlayoff = $pdo->prepare("SELECT team_id, position FROM playoff_results WHERE season_id = ?");
            $stmtAwards = $pdo->prepare("SELECT team_id, COUNT(*) AS c FROM season_awards WHERE season_id = ? GROUP BY team_id");
            $stmtCup = $pdo->prepare("SELECT nba_cup_team_id FROM season_history WHERE season_id = ?");
            $stmtTeamName = $pdo->prepare("SELECT CONCAT(city,' ',name) AS nm FROM teams WHERE id = ?");

            $seedPts = function (int $pos): int {
                if ($pos === 1) return 4;
                if ($pos >= 2 && $pos <= 4) return 3;
                if ($pos >= 5 && $pos <= 8) return 2;
                return 0;
            };
            $playoffPts = ['champion' => 11, 'runner_up' => 8, 'conference_final' => 6, 'second_round' => 3, 'first_round' => 1];

            $results = [];
            $teamNameCache = [];
            foreach ($seasonsList as $season) {
                $seasonId = (int)$season['season_id'];

                $stmtStored->execute([$seasonId, $league]);
                $stored = [];
                foreach ($stmtStored->fetchAll(PDO::FETCH_ASSOC) as $r) $stored[(int)$r['team_id']] = (int)$r['points'];
                if (empty($stored)) continue; // temporada nao registrada, nada a comparar

                $stmtStanding->execute([$seasonId]);
                $standingRows = $stmtStanding->fetchAll(PDO::FETCH_ASSOC);

                $stmtPlayoff->execute([$seasonId]);
                $playoffRows = $stmtPlayoff->fetchAll(PDO::FETCH_ASSOC);

                $stmtAwards->execute([$seasonId]);
                $awardsRows = $stmtAwards->fetchAll(PDO::FETCH_ASSOC);

                // Temporada legada sem nenhum dado bruto (playoff/standings/premios) -- nao ha o que comparar,
                // pular para nao gerar falsos positivos de divergencia.
                if (empty($standingRows) && empty($playoffRows) && empty($awardsRows)) continue;

                $stmtCup->execute([$seasonId]);
                $cupTeamId = $stmtCup->fetchColumn();

                $recomputed = [];
                foreach ($standingRows as $r) {
                    $tid = (int)$r['team_id'];
                    $recomputed[$tid] = ($recomputed[$tid] ?? 0) + $seedPts((int)$r['position']);
                }
                foreach ($playoffRows as $r) {
                    $tid = (int)$r['team_id'];
                    $recomputed[$tid] = ($recomputed[$tid] ?? 0) + ($playoffPts[$r['position']] ?? 0);
                }
                foreach ($awardsRows as $r) {
                    $tid = (int)$r['team_id'];
                    $recomputed[$tid] = ($recomputed[$tid] ?? 0) + (int)$r['c'];
                }
                if ($league === 'ELITE' && $cupTeamId) {
                    $tid = (int)$cupTeamId;
                    $recomputed[$tid] = ($recomputed[$tid] ?? 0) + 2;
                }

                $allTeamIds = array_unique(array_merge(array_keys($stored), array_keys($recomputed)));
                foreach ($allTeamIds as $tid) {
                    $storedPts = $stored[$tid] ?? 0;
                    $recomputedPts = $recomputed[$tid] ?? 0;
                    if ($storedPts === $recomputedPts) continue;
                    if (!isset($teamNameCache[$tid])) {
                        $stmtTeamName->execute([$tid]);
                        $teamNameCache[$tid] = $stmtTeamName->fetchColumn() ?: "Time #$tid";
                    }
                    $results[] = [
                        'season_id' => $seasonId,
                        'sprint_number' => (int)$season['sprint_number'],
                        'season_number' => (int)$season['season_number'],
                        'year' => $season['year'],
                        'team_id' => $tid,
                        'team_name' => $teamNameCache[$tid],
                        'stored_points' => $storedPts,
                        'recomputed_points' => $recomputedPts,
                        'diff' => $storedPts - $recomputedPts,
                        'has_standing_data' => !empty($standingRows),
                    ];
                }
            }

            echo json_encode(['success' => true, 'league' => $league, 'divergences' => $results]);
            break;

        // ========== DEBUG — DADOS BRUTOS DE UM TIME/TEMPORADA (SOMENTE LEITURA) ==========
        case 'debug_team_season_raw':
            $seasonId = (int)($_REQUEST['season_id'] ?? 0);
            $teamId = (int)($_REQUEST['team_id'] ?? 0);
            if (!$seasonId || !$teamId) throw new Exception('season_id e team_id são obrigatórios');

            $stmtA = $pdo->prepare('SELECT * FROM season_standings WHERE season_id = ? AND team_id = ?');
            $stmtA->execute([$seasonId, $teamId]);
            $standing = $stmtA->fetchAll(PDO::FETCH_ASSOC);

            $stmtB = $pdo->prepare('SELECT * FROM playoff_results WHERE season_id = ? AND team_id = ?');
            $stmtB->execute([$seasonId, $teamId]);
            $playoff = $stmtB->fetchAll(PDO::FETCH_ASSOC);

            $stmtC = $pdo->prepare('SELECT * FROM season_awards WHERE season_id = ? AND team_id = ?');
            $stmtC->execute([$seasonId, $teamId]);
            $awards = $stmtC->fetchAll(PDO::FETCH_ASSOC);

            $stmtD = $pdo->prepare('SELECT * FROM team_ranking_points WHERE season_id = ? AND team_id = ?');
            $stmtD->execute([$seasonId, $teamId]);
            $rankingPoints = $stmtD->fetchAll(PDO::FETCH_ASSOC);

            $stmtE = $pdo->prepare('SELECT * FROM team_season_points WHERE season_id = ? AND team_id = ?');
            $stmtE->execute([$seasonId, $teamId]);
            $seasonPoints = $stmtE->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode([
                'success' => true,
                'season_standings' => $standing,
                'playoff_results' => $playoff,
                'season_awards' => $awards,
                'team_ranking_points' => $rankingPoints,
                'team_season_points' => $seasonPoints,
            ]);
            break;

        // ========== AVANÇAR TEMPORADA (MARCAR COMO COMPLETA) ==========
        case 'advance_season':
            if ($method !== 'POST') throw new Exception('Método inválido');
            $input = json_decode(file_get_contents('php://input'), true);
            $seasonId = isset($input['season_id']) ? (int)$input['season_id'] : 0;
            if (!$seasonId) throw new Exception('season_id é obrigatório');
            $stmtAdv = $pdo->prepare("SELECT id, league, season_number, year, sprint_id FROM seasons WHERE id = ? LIMIT 1");
            $stmtAdv->execute([$seasonId]);
            $advSeason = $stmtAdv->fetch(PDO::FETCH_ASSOC);
            if (!$advSeason) throw new Exception('Temporada não encontrada');
            // Verificar se histórico foi registrado
            $stmtHistCheck = $pdo->prepare("SELECT id FROM season_history WHERE season_id = ? LIMIT 1");
            $stmtHistCheck->execute([$seasonId]);
            if (!$stmtHistCheck->fetch()) throw new Exception('Registre a pontuação antes de avançar a temporada');

            /* O CHECKLIST VOLTA A SER PAINEL, NÃO PORTEIRO.
               Ele bloqueava o avanço enquanto houvesse item obrigatório em
               aberto, e a lista nem sempre reflete o que a liga de fato
               fez: um draft encerrado por fora, uma etapa pulada de comum
               acordo, e a temporada ficava presa sem que houvesse nada
               errado. Quem administra sabe quando a temporada acabou.

               A pontuação continua sendo exigida logo acima: sem ela a
               temporada avança sem ter pontuado ninguém, e isso não se
               desfaz sozinho. */
            $itensAdv = checklistDaTemporada($pdo, $advSeason['league'], $advSeason);
            $pendentes = array_values(array_filter(
                $itensAdv,
                fn($i) => !empty($i['obrigatorio']) && ($i['feito'] ?? null) !== true
            ));

            $pdo->prepare("UPDATE seasons SET status = 'completed' WHERE id = ?")->execute([$seasonId]);
            snapshotPlayersForSeason($pdo, $seasonId, $advSeason['league']);
            // O log desta temporada acabou de ser gravado: agora a conta fecha.
            recalcularTemporadasNaLiga($pdo, $advSeason["league"]);
            // Tática reabre automaticamente pra todos ao virar a temporada — remove
            // qualquer fechamento manual anterior do admin, volta pro corte diário padrão.
            try {
                $pdo->prepare("UPDATE tactic_edit_windows SET manual_closed = 0, manual_open_until = NULL WHERE league = ?")
                    ->execute([$advSeason['league']]);
            } catch (Throwable $e) {
                error_log('[advance_season] reset tactic_edit_windows: ' . $e->getMessage());
            }
            try {
                require_once dirname(__DIR__) . '/backend/queridometro.php';
                resetQueridometroDaLiga($pdo, $advSeason['league']);
            } catch (Throwable $e) {
                error_log('[advance_season] reset queridometro: ' . $e->getMessage());
            }

            /* ── A G-LEAGUE ESVAZIA A CADA VIRADA ─────────────────────
             *
             * Pedido do Marcos, 18/11/2026.
             *
             * A vaga é de jogador com menos de 25 anos (a trava está em
             * api/players.php, no set_lineup), e a idade sobe na virada:
             * quem desceu com 24 vira 25 e fica num lugar onde já não
             * poderia entrar. Pior que o enfeite, ele some da rotação de
             * minutos — quem está em G-League fica fora de sugerirMinutos
             * — e o GM não tem como saber por quê.
             *
             * Em vez de caçar quem passou da idade, a lista inteira volta
             * pra 'Outro' e o GM escolhe de novo quem desce na temporada
             * nova. É a mesma ideia do reset da tática e do queridômetro
             * logo acima: a virada limpa o que é de uma temporada só.
             *
             * Só a ELITE tem G-League (@see ligaUsaGLeague). */
            $gleagueLiberados = 0;
            if (ligaUsaGLeague($advSeason['league'])) {
                try {
                    $stmtGL = $pdo->prepare("UPDATE players p
                                               JOIN teams t ON t.id = p.team_id
                                                SET p.role = 'Outro'
                                              WHERE t.league = ? AND p.role = 'G-League'");
                    $stmtGL->execute([$advSeason['league']]);
                    $gleagueLiberados = $stmtGL->rowCount();
                } catch (Throwable $e) {
                    error_log('[advance_season] esvaziar G-League: ' . $e->getMessage());
                }
            }
            /* O que ficou em aberto vai junto na resposta. A temporada
               avança de qualquer jeito, mas quem clicou merece saber o que
               o checklist ainda apontava — pode ter sido esquecimento. */
            echo json_encode([
                'success'   => true,
                'message'   => 'Temporada marcada como concluída'
                    . ($gleagueLiberados > 0
                        ? ' · G-League esvaziada: ' . $gleagueLiberados . ' jogador'
                          . ($gleagueLiberados > 1 ? 'es voltaram' : ' voltou') . ' para Outro'
                        : ''),
                'gleague_liberados' => $gleagueLiberados,
                'pendentes' => array_map(fn($i) => $i['titulo'], $pendentes),
            ]);
            break;

        // ========== FINALIZAR SPRINT (fecha o ciclo, congela o histórico, abre um novo) ==========
        case 'finalize_sprint':
            if ($method !== 'POST') throw new Exception('Método inválido');
            $input = json_decode(file_get_contents('php://input'), true);
            $league = isset($input['league']) ? strtoupper((string)$input['league']) : null;
            if (!$league || !in_array($league, ['ELITE', 'NEXT', 'RISE', 'ROOKIE'], true)) {
                throw new Exception('Liga inválida');
            }
            /* FINALIZAR NÃO COMEÇA NADA (decisão do Marcos, 09/12/2026).
               Até aqui este passo fechava a edição E já criava a seguinte com a
               temporada 1 e as picks dele — o admin era jogado direto no Draft
               Inicial, sem ter dito que queria outro ciclo. Agora a liga só
               fica LIMPA e sem edição ativa; quem decide quando (e com que ano)
               começar o próximo é o admin, pelo "Iniciar Edição", que já existe
               e já pede o ano (@see o ramo new_sprint do create_season).

               Com isso o `start_year` deixou de ser usado aqui. Continua aceito
               e ignorado em silêncio: uma tela velha em cache que ainda mande o
               campo não pode virar erro no passo mais destrutivo do sistema.

               A liga sem edição ativa é um estado previsto — é ele que leva o
               GM pro /resumo-liga.php. @see dashboard.php */

            /* UMA FINALIZAÇÃO POR VEZ, POR LIGA.
               Se o clique repetido chegar enquanto a primeira ainda roda, as
               duas acham a mesma temporada aberta e saem apagando elenco em
               paralelo. Este lock é do MySQL e vale entre processos: a segunda
               espera até 30s, e quando entrar vai encontrar a liga já
               finalizada e responder sucesso (ver logo abaixo).

               Não precisa de RELEASE_LOCK: o MySQL solta o lock sozinho quando
               a conexão termina, que é o fim desta requisição. Se o banco não
               responder ao GET_LOCK (NULL), segue em frente — o lock é uma
               proteção a mais, não pode virar o motivo de a liga não fechar. */
            $stLock = $pdo->prepare('SELECT GET_LOCK(?, 30)');
            $stLock->execute(['fba_finalize_' . $league]);
            if ((int)$stLock->fetchColumn() === 0) {
                throw new Exception('Já existe uma finalização desta liga em andamento. '
                                  . 'Espere ela terminar e recarregue a página.');
            }

            // A última temporada ativa da liga — deve ser de fato a última da edição atual
            $stmtFinSeason = $pdo->prepare("
                SELECT s.id, s.season_number, s.sprint_id, s.year, sp.sprint_number
                FROM seasons s
                JOIN sprints sp ON sp.id = s.sprint_id
                WHERE s.league = ? AND s.status != 'completed'
                ORDER BY s.id DESC LIMIT 1
            ");
            $stmtFinSeason->execute([$league]);
            $finSeason = $stmtFinSeason->fetch(PDO::FETCH_ASSOC);

            /* JÁ FINALIZADA NÃO É ERRO (09/12/2026, ao fechar a ROOKIE).
               O Marcos levou um 400 e, ao olhar, a liga estava finalizada do
               mesmo jeito. Este passo é longo (snapshot do elenco, congelar
               ranking, meia dúzia de DELETEs); quem espera e não vê resposta
               manda de novo — e a segunda chamada não achava temporada aberta
               e virava erro vermelho POR CIMA de um trabalho que deu certo.

               Então, quando a liga está no estado de destino — nenhuma
               temporada aberta E nenhuma edição ativa —, a resposta é SUCESSO,
               dizendo que já estava feito. É o mesmo princípio dos INSERTs
               idempotentes que este arquivo já usa: repetir o pedido não pode
               ser pior que fazê-lo uma vez.

               Se existe edição ativa sem temporada aberta, aí é outra coisa
               (liga no meio do caminho) e o erro continua — ele é informação
               de verdade. */
            if (!$finSeason) {
                $stmtJaFim = $pdo->prepare("SELECT sprint_number, status FROM sprints
                                             WHERE league = ? ORDER BY sprint_number DESC LIMIT 1");
                $stmtJaFim->execute([$league]);
                $ultima = $stmtJaFim->fetch(PDO::FETCH_ASSOC) ?: null;

                if ($ultima && $ultima['status'] !== 'active') {
                    echo json_encode([
                        'success'       => true,
                        'ja_estava'     => true,
                        'season_id'     => null,
                        'sprint_number' => (int)$ultima['sprint_number'],
                        'message'       => "A edição {$ultima['sprint_number']} da {$league} já estava finalizada. "
                                         . 'A liga está limpa e sem edição ativa — use "Iniciar Edição" quando quiser começar a próxima.',
                    ]);
                    break;
                }
                throw new Exception('Nenhuma temporada ativa encontrada para esta liga');
            }

            $stmtMaxSeasons = $pdo->prepare("SELECT max_seasons FROM league_sprint_config WHERE league = ?");
            $stmtMaxSeasons->execute([$league]);
            $maxSeasons = (int)($stmtMaxSeasons->fetchColumn() ?: 0);
            if ($maxSeasons <= 0 || (int)$finSeason['season_number'] < $maxSeasons) {
                throw new Exception('Esta liga ainda não chegou na última temporada da edição — use "Avançar Temporada".');
            }

            $stmtHistCheck = $pdo->prepare("SELECT id FROM season_history WHERE season_id = ? LIMIT 1");
            $stmtHistCheck->execute([$finSeason['id']]);
            if (!$stmtHistCheck->fetch()) throw new Exception('Registre a pontuação antes de finalizar a edição');

            $seasonId = (int)$finSeason['id'];
            $sprintId = (int)$finSeason['sprint_id'];
            $finishedSprintNumber = (int)$finSeason['sprint_number'];

            /* A checagem do ano do nova edição saiu daqui junto com a criação
               dele: não há mais ano novo pra validar. Ela não se perdeu — o
               "Iniciar Edição" (ramo new_sprint do create_season) faz a mesma
               conferência, no momento em que o ano é de fato escolhido. */

            // congelarRankingDaSprint() e snapshotPlayersForSeason() fazem CREATE TABLE IF NOT
            // EXISTS (ranking_snapshots / player_season_log) — DDL sempre causa commit implícito
            // no MySQL/InnoDB, mesmo quando a tabela já existe e o CREATE não muda nada (mesma
            // razão pela qual save_history, mais acima neste arquivo, já chama snapshotPlayers-
            // ForSeason fora de qualquer transação). As duas rodam ANTES da transação — e antes
            // do DELETE FROM players — porque snapshotam o estado atual (elenco/ranking) que a
            // transação abaixo vai apagar/zerar.
            snapshotPlayersForSeason($pdo, $seasonId, $league);
            // O log desta temporada acabou de ser gravado: agora a conta fecha.
            recalcularTemporadasNaLiga($pdo, $league);
            congelarRankingDaSprint($pdo, $league, 'Fim da edição');

            /* A tabela de punições, garantida AQUI FORA.
               Era isto que quebrava a finalização: resetPunicoesEAvisosDaLiga
               roda lá dentro da transação e trazia junto um CREATE TABLE IF
               NOT EXISTS. DDL faz commit implícito no MySQL mesmo sem alterar
               nada, então a transação morria no meio e o commit() estourava
               "There is no active transaction" — com tudo já gravado e um 400
               na cara do admin (09/12/2026, edição 1 da ROOKIE). */
            require_once dirname(__DIR__) . '/backend/team_punishments.php';
            garantirTabelaPunicoes($pdo);

            $pdo->beginTransaction();
            try {
                // 1. Fecha a última temporada da edição (mesmo passo que advance_season já faz)
                $pdo->prepare("UPDATE seasons SET status = 'completed' WHERE id = ?")->execute([$seasonId]);

                // 2. Fecha a edição
                $pdo->prepare("UPDATE sprints SET status = 'completed', end_date = CURDATE() WHERE id = ?")->execute([$sprintId]);

                // 3. Zera o estado "vivo" da liga pro novo ciclo. NÃO apaga seasons/sprints
                // antigos nem season_history/playoff_results/season_awards/team_ranking_points/
                // ranking_snapshots/player_season_log — tudo isso fica como histórico consultável.
                $pdo->prepare("DELETE p FROM players p INNER JOIN teams t ON p.team_id = t.id WHERE t.league = ?")
                    ->execute([$league]);
                $pdo->prepare("DELETE FROM trades WHERE from_team_id IN (SELECT id FROM teams WHERE league = ?)
                                                   OR to_team_id IN (SELECT id FROM teams WHERE league = ?)")
                    ->execute([$league, $league]);
                $pdo->prepare("DELETE dp FROM draft_pool dp INNER JOIN seasons s ON dp.season_id = s.id WHERE s.sprint_id = ?")
                    ->execute([$sprintId]);
                $pdo->prepare("DELETE ss FROM season_standings ss INNER JOIN seasons s ON ss.season_id = s.id WHERE s.sprint_id = ?")
                    ->execute([$sprintId]);
                $pdo->prepare("DELETE fao FROM free_agent_offers fao INNER JOIN free_agents fa ON fao.free_agent_id = fa.id WHERE fa.league = ?")
                    ->execute([$league]);
                $pdo->prepare("DELETE FROM free_agents WHERE league = ?")->execute([$league]);
                // picks não tem coluna league própria — escopo pelo dono atual da pick
                $pdo->prepare("DELETE p FROM picks p INNER JOIN teams t ON p.team_id = t.id WHERE t.league = ?")
                    ->execute([$league]);

                // Tática de cada time referencia diretamente os player_id do elenco que
                // acabou de ser apagado (titulares/banco/G-League) — sem isso, a config
                // antiga (inclusive estilo de jogo/playbook) carregaria pro nova edição.
                try {
                    $pdo->prepare("DELETE tt FROM team_tactics tt INNER JOIN teams t ON tt.team_id = t.id WHERE t.league = ?")
                        ->execute([$league]);
                } catch (Throwable $e) {
                    error_log('[finalize_sprint] limpar team_tactics: ' . $e->getMessage());
                }

                // moedas é a única destas colunas que create_season já mexe sem
                // proteção (prova de que sempre existe) — as demais variam entre
                // instalações, então checa antes de incluir no UPDATE.
                $teamUpdates = ['moedas = 0'];
                foreach (['waivers_used', 'waivers_extra', 'fa_signings_used', 'tapas', 'ranking_points', 'ranking_titles', 'current_cycle', 'trades_cycle', 'trades_used'] as $col) {
                    if (columnExists($pdo, 'teams', $col)) $teamUpdates[] = "{$col} = 0";
                }
                $pdo->prepare('UPDATE teams SET ' . implode(', ', $teamUpdates) . ' WHERE league = ?')->execute([$league]);

                // O Queridômetro é por temporada — e fechar a edição fecha a
                // última temporada dela, então o placar zera aqui também
                // (advance_season já faz o mesmo nas viradas normais).
                try {
                    require_once dirname(__DIR__) . '/backend/queridometro.php';
                    resetQueridometroDaLiga($pdo, $league);
                } catch (Throwable $e) {
                    error_log('[finalize_sprint] reset queridometro: ' . $e->getMessage());
                }

                // Punições e avisos (FBA SERASA) também zeram a cada edição nova —
                // ninguém deveria começar a edição carregando bagagem da anterior.
                // (resetPunicoesEAvisosDaLiga apaga de vez o histórico de
                // punições/avisos da liga, ativos e antigos, e limpa os
                // banimentos vigentes.)
                try {
                    require_once dirname(__DIR__) . '/backend/team_punishments.php';
                    resetPunicoesEAvisosDaLiga($pdo, $league, $user['id'] ?? null);
                } catch (Throwable $e) {
                    error_log('[finalize_sprint] zerar punições/avisos: ' . $e->getMessage());
                }

                /* 4. NÃO EXISTE MAIS: aqui o código criava a edição seguinte,
                   a temporada 1 dele e as picks. A liga agora para aqui, limpa
                   e sem edição ativa — é o admin que decide quando começar o
                   próximo, pelo "Iniciar Edição". Ver o comentário no topo
                   deste case. */

                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('[finalize_sprint] ' . $e->getMessage());
                // DIAGNÓSTICO TEMPORÁRIO: expõe a mensagem real (o catch externo do
                // arquivo sempre troca por "Erro interno do servidor.") — reverter
                // depois de identificar a causa do 400 em produção.
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Erro ao finalizar a edição: ' . $e->getMessage()]);
                exit;
            }

            /* season_id continua na resposta, agora sempre null: a tela antiga
               usava ele pra abrir o Draft Inicial da temporada nova, e um
               navegador com o JS velho em cache precisa receber "não tem" em
               vez de um campo que sumiu. */
            echo json_encode([
                'success'       => true,
                'season_id'     => null,
                'sprint_number' => $finishedSprintNumber,
                'message'       => "Edição {$finishedSprintNumber} da {$league} finalizada. A liga está limpa e sem edição ativa — "
                                 . 'use "Iniciar Edição" quando quiser começar a próxima.',
            ]);
            break;

            // ========== DEFINIR PONTOS MANUAIS DA TEMPORADA (ADMIN) ==========
            case 'set_season_points':
                if ($method !== 'POST') throw new Exception('Método inválido');

                // Somente admin pode ajustar
                if (!seasonsEhAdminDaLiga($pdo, $user ?? null)) {
                    http_response_code(403);
                    echo json_encode(['success' => false, 'error' => 'Apenas administradores']);
                    exit;
                }

                $input = json_decode(file_get_contents('php://input'), true);
                $seasonId = isset($input['season_id']) ? (int)$input['season_id'] : null;
                $items = isset($input['items']) && is_array($input['items']) ? $input['items'] : [];

                if (!$seasonId) throw new Exception('season_id é obrigatório');

                $pdo->beginTransaction();

                // Limpar pontos desta temporada antes de gravar
                $pdo->prepare("DELETE FROM team_ranking_points WHERE season_id = ?")->execute([$seasonId]);

                $stmtInsert = $pdo->prepare("INSERT INTO team_ranking_points (team_id, season_id, points, reason) VALUES (?, ?, ?, ?)");

                foreach ($items as $row) {
                    $teamId = isset($row['team_id']) ? (int)$row['team_id'] : null;
                    $pts = isset($row['points']) ? (int)$row['points'] : 0;
                    $reason = isset($row['reason']) ? trim($row['reason']) : null;
                    if (!$teamId) continue;
                    $stmtInsert->execute([$teamId, $seasonId, $pts, $reason]);
                }

                $pdo->commit();
                echo json_encode(['success' => true, 'message' => 'Pontos da temporada salvos e enviados ao ranking']);
                break;

        // ========== RESETAR SPRINT (NOVO CICLO) ==========
        // ========== RESETAR TIMES (MANTER PONTOS DO RANKING) ==========
        case 'reset_teams':
            if ($method !== 'POST') throw new Exception('Método inválido');
            
            $input = json_decode(file_get_contents('php://input'), true);
            $league = $input['league'] ?? null;
            
            if (!$league) {
                throw new Exception('Liga não especificada');
            }
            
            $pdo->beginTransaction();
            
            // ATENÇÃO: Isso limpa jogadores, picks, trades e histórico, mas MANTÉM os pontos do ranking!
            
            // 1. Deletar picks relacionadas aos times da liga
            $pdo->exec("
                DELETE p FROM picks p
                INNER JOIN teams t ON p.team_id = t.id
                WHERE t.league = '$league'
            ");
            
            // 2. Deletar trades relacionados aos times da liga
            $pdo->exec("
                DELETE tr FROM trades tr
                INNER JOIN teams t ON tr.from_team_id = t.id
                WHERE t.league = '$league'
            ");
            
            // 3. Deletar jogadores dos times da liga (tabela players)
            $pdo->exec("
                DELETE pl FROM players pl
                INNER JOIN teams t ON pl.team_id = t.id
                WHERE t.league = '$league'
            ");
            
            // 4. Deletar prêmios das temporadas
            $pdo->exec("
                DELETE sa FROM season_awards sa
                INNER JOIN seasons s ON sa.season_id = s.id
                WHERE s.league = '$league'
            ");
            
            // 5. Deletar resultados de playoffs
            $pdo->exec("
                DELETE pr FROM playoff_results pr
                INNER JOIN seasons s ON pr.season_id = s.id
                WHERE s.league = '$league'
            ");
            
            // 6. Deletar standings
            $pdo->exec("
                DELETE ss FROM season_standings ss
                INNER JOIN seasons s ON ss.season_id = s.id
                WHERE s.league = '$league'
            ");
            
            // 7. Deletar draft pool
            $pdo->exec("
                DELETE dp FROM draft_pool dp
                INNER JOIN seasons s ON dp.season_id = s.id
                WHERE s.league = '$league'
            ");
            
            // 8. Deletar temporadas
            $pdo->exec("DELETE FROM seasons WHERE league = '$league'");
            
            // 9. Deletar sprints
            $pdo->exec("DELETE FROM sprints WHERE league = '$league'");
            
            // 10. Deletar propostas de Free Agency da liga
            $pdo->exec("
                DELETE fao FROM free_agent_offers fao
                INNER JOIN free_agents fa ON fao.free_agent_id = fa.id
                WHERE fa.league = '$league'
            ");
            
            // 11. Deletar Free Agents da liga
            $pdo->exec("DELETE FROM free_agents WHERE league = '$league'");
            
            // 12. Resetar contadores de waivers/signings dos times
            $pdo->exec("UPDATE teams SET waivers_used = 0, waivers_extra = 0, fa_signings_used = 0 WHERE league = '$league'");

            // Os contratos de leilão (waiver/FA) valem uma temporada só.
            try {
                $pdo->exec("UPDATE players p JOIN teams t ON t.id = p.team_id
                               SET p.contract_salary = NULL
                             WHERE t.league = '$league' AND p.contract_salary IS NOT NULL");
            } catch (Throwable $e) { error_log('[reset/contratos] ' . $e->getMessage()); }
            
            // IMPORTANTE: NÃO deletar team_ranking_points - os pontos são mantidos!
            
            $pdo->commit();
            
            echo json_encode(['success' => true, 'message' => 'Times resetados com sucesso! Pontos do ranking mantidos.']);
            break;

        // ========== RESETAR SPRINT COMPLETO (DELETA TUDO) ==========
        case 'reset_sprint':
            if ($method !== 'POST') throw new Exception('Método inválido');
            
            $input = json_decode(file_get_contents('php://input'), true);
            $league = $input['league'] ?? null;
            
            if (!$league) {
                throw new Exception('Liga não especificada');
            }
            
            $pdo->beginTransaction();
            
            // ATENÇÃO: Isso limpa dados operacionais da liga e também zera pontos/títulos de ranking.
            
            // 1. Deletar picks relacionadas aos times da liga
            $pdo->exec("
                DELETE p FROM picks p
                INNER JOIN teams t ON p.team_id = t.id
                WHERE t.league = '$league'
            ");
            
            // 2. Deletar trades relacionados aos times da liga
            $pdo->exec("
                DELETE tr FROM trades tr
                INNER JOIN teams t ON tr.from_team_id = t.id
                WHERE t.league = '$league'
            ");
            
            // 3. Deletar jogadores dos times da liga
            $pdo->exec("
                DELETE tp FROM team_players tp
                INNER JOIN teams t ON tp.team_id = t.id
                WHERE t.league = '$league'
            ");
            
            // 4. Deletar standings
            $pdo->exec("
                DELETE ss FROM season_standings ss
                INNER JOIN seasons s ON ss.season_id = s.id
                WHERE s.league = '$league'
            ");

            // 5. Deletar draft pool
            $pdo->exec("
                DELETE dp FROM draft_pool dp
                INNER JOIN seasons s ON dp.season_id = s.id
                WHERE s.league = '$league'
            ");

            // 6. Deletar propostas de Free Agency da liga
            $pdo->exec("
                DELETE fao FROM free_agent_offers fao
                INNER JOIN free_agents fa ON fao.free_agent_id = fa.id
                WHERE fa.league = '$league'
            ");

            // 7. Deletar Free Agents da liga
            $pdo->exec("DELETE FROM free_agents WHERE league = '$league'");

            // 8. Resetar tapas dos times
            $pdo->exec("UPDATE teams SET tapas = 0 WHERE league = '$league'");

            // 8.5 Congelar a classificacao ANTES de zerar. Sem isto, o ciclo
            // inteiro se perdia: os pontos eram apagados e nao havia como
            // saber quem tinha ganho a edição.
            congelarRankingDaSprint($pdo, $league, 'Fim da edição');

            // 9. Zerar ranking (pontos e tÃ­tulos) e limpar histÃ³rico detalhado da liga
            if (columnExists($pdo, 'teams', 'ranking_points')) {
                $stmtResetPoints = $pdo->prepare("UPDATE teams SET ranking_points = 0 WHERE league = ?");
                $stmtResetPoints->execute([$league]);
            }
            if (columnExists($pdo, 'teams', 'ranking_titles')) {
                $stmtResetTitles = $pdo->prepare("UPDATE teams SET ranking_titles = 0 WHERE league = ?");
                $stmtResetTitles->execute([$league]);
            }
            $stmtTable = $pdo->query("SHOW TABLES LIKE 'team_ranking_points'");
            if ($stmtTable && $stmtTable->rowCount() > 0) {
                $stmtDel = $pdo->prepare("DELETE FROM team_ranking_points WHERE league = ?");
                $stmtDel->execute([$league]);
            }
            
            $pdo->commit();
            
            echo json_encode(['success' => true, 'message' => 'Edição resetada com sucesso']);
            break;

        // ========== AVANÇAR CICLO DE TRADES (ADMIN) ==========
        case 'advance_cycle':
            if ($method !== 'POST') throw new Exception('Método inválido');
            
            $data = json_decode(file_get_contents('php://input'), true);
            $league = $data['league'] ?? null;
            
            if (!$league) throw new Exception('Liga não especificada');
            
            // Incrementar ciclo de todos os times da liga
            $stmt = $pdo->prepare('UPDATE teams SET current_cycle = current_cycle + 1 WHERE league = ?');
            $stmt->execute([$league]);
            
            echo json_encode(['success' => true, 'message' => 'Ciclo de trades avançado para todos os times da liga']);
            break;

        default:
            throw new Exception('Ação inválida');
    }
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    // Falha de banco: mensagem genérica (não expõe SQL), detalhe só no log.
    error_log('[seasons.php:' . $action . '] PDO: ' . $e->getMessage());
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Erro interno do servidor.']);
} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    // Aqui caem as regras de negócio — todas lançadas com uma mensagem escrita
    // pro admin ler ("informe o ano", "registre a pontuação antes"...). Trocar
    // tudo por "Erro interno do servidor" deixava o admin sem saber o que
    // corrigir e o bug indiagnosticável sem acesso ao log do servidor.
    error_log('[seasons.php:' . $action . '] ' . $e->getMessage());
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
