<?php
header('Content-Type: application/json');

require_once __DIR__ . '/../backend/db.php';
require_once __DIR__ . '/../backend/helpers.php';
require_once __DIR__ . '/../backend/auth.php';
require_once __DIR__ . '/../backend/loja.php';   // waiverLimiteDoTime()
require_once __DIR__ . '/../backend/altura.php'; // alturaNormalizar()
require_once __DIR__ . '/../backend/historico_jogador.php'; // o passado volta com o jogador

$pdo = db();
$config = loadConfig();
$method = $_SERVER['REQUEST_METHOD'];


ensureTeamFreeAgencyColumns($pdo);
ensurePlayerRestrictionColumns($pdo);
require_once __DIR__ . '/../backend/tatica_posicoes.php';
ensurePlayerLineupSlotColumn($pdo);
alturaGarantirColuna($pdo);

/**
 * Já existe titular nesse lugar da quadra?
 *
 * O quinteto é um lugar de cada — dois armadores titulares ao mesmo
 * tempo não é uma escalação, é um erro de digitação que só aparece na hora
 * de reproduzir a tática dentro do jogo.
 *
 * O lugar é a posição principal, ou a secundária quando o GM escalou o
 * jogador ali pela quadra (players.lineup_slot, ver taticaLugarEmQuadra): um
 * SF/PF pode fechar o PF ao lado de um SF de verdade.
 *
 * @param int $ignorarId jogador que está sendo editado (ele não conta
 *                       contra si mesmo ao ser salvo de novo)
 * @return string nome do titular que já ocupa o lugar, ou '' se está livre
 */
function titularNaPosicao(PDO $pdo, int $teamId, string $posicao, int $ignorarId = 0): string
{
    $posicao = strtoupper(trim($posicao));
    if ($posicao === '') return '';

    $cols = 'name, position, secondary_position' . (ensurePlayerLineupSlotColumn($pdo) ? ', lineup_slot' : '');
    $st = $pdo->prepare("SELECT {$cols} FROM players WHERE team_id = ? AND role = 'Titular' AND id <> ?");
    $st->execute([$teamId, $ignorarId]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
        if (taticaLugarEmQuadra($p) === $posicao) return (string)$p['name'];
    }
    return '';
}

if (!function_exists('playersTableExists')) {
    function playersTableExists(PDO $pdo, string $table): bool
    {
        static $cache = [];
        if (array_key_exists($table, $cache)) {
            return $cache[$table];
        }
        $stmt = $pdo->prepare('SHOW TABLES LIKE ?');
        $stmt->execute([$table]);
        $cache[$table] = $stmt->rowCount() > 0;
        return $cache[$table];
    }
}

if (!function_exists('playersColumnExists')) {
    function playersColumnExists(PDO $pdo, string $table, string $column): bool
    {
        static $cache = [];
        $key = $table . ':' . $column;
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }
        $stmt = $pdo->prepare('SHOW COLUMNS FROM ' . $table . ' LIKE ?');
        $stmt->execute([$column]);
        $cache[$key] = $stmt->rowCount() > 0;
        return $cache[$key];
    }
}

if (!function_exists('ensurePlayerSkillGradesColumn')) {
    function ensurePlayerSkillGradesColumn(PDO $pdo): void
    {
        try {
            if (!playersColumnExists($pdo, 'players', 'player_skill_grades')) {
                $pdo->exec("ALTER TABLE players ADD COLUMN player_skill_grades TEXT NULL");
            }
        } catch (Exception $e) {
            // ignore migration errors
        }
    }
}

if (!function_exists('ensureSkillGradeColumns')) {
    function ensureSkillGradeColumns(PDO $pdo): array
    {
        $columns = [
            'skill_in',
            'skill_mid',
            'skill_3pt',
            'skill_post_d',
            'skill_per_d',
            'skill_play',
            'skill_reb',
            'skill_athl',
            'skill_iq',
            'skill_pot',
        ];
        foreach ($columns as $col) {
            try {
                $stmt = $pdo->prepare("SHOW COLUMNS FROM players LIKE ?");
                $stmt->execute([$col]);
                if ($stmt->rowCount() === 0) {
                    $pdo->exec("ALTER TABLE players ADD COLUMN {$col} VARCHAR(3) NULL");
                }
            } catch (Exception $e) {
                // ignore migration errors
            }
        }
        return $columns;
    }
}

if (!function_exists('resolveSeasonYear')) {
    function resolveSeasonYear(PDO $pdo, string $league): ?int
    {
        try {
            $stmt = $pdo->prepare("SELECT year FROM seasons WHERE league = ? AND status <> 'completed' ORDER BY year DESC, id DESC LIMIT 1");
            $stmt->execute([$league]);
            $year = $stmt->fetchColumn();
            if ($year) {
                return (int)$year;
            }
            $stmt = $pdo->prepare('SELECT year FROM seasons WHERE league = ? ORDER BY year DESC, id DESC LIMIT 1');
            $stmt->execute([$league]);
            $year = $stmt->fetchColumn();
            return $year ? (int)$year : null;
        } catch (Exception $e) {
            return null;
        }
    }
}

if (!function_exists('resolveSeasonInfo')) {
    function resolveSeasonInfo(PDO $pdo, string $league): array
    {
        if (!playersTableExists($pdo, 'seasons')) {
            return ['id' => null, 'year' => null];
        }
        try {
            $stmt = $pdo->prepare("SELECT id, year FROM seasons WHERE league = ? AND status <> 'completed' ORDER BY year DESC, id DESC LIMIT 1");
            $stmt->execute([$league]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                return ['id' => (int)$row['id'], 'year' => (int)$row['year']];
            }
            $stmt = $pdo->prepare('SELECT id, year FROM seasons WHERE league = ? ORDER BY year DESC, id DESC LIMIT 1');
            $stmt->execute([$league]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row ? ['id' => (int)$row['id'], 'year' => (int)$row['year']] : ['id' => null, 'year' => null];
        } catch (Exception $e) {
            return ['id' => null, 'year' => null];
        }
    }
}

if (!function_exists('syncWaiversSeasonCounter')) {
    function syncWaiversSeasonCounter(PDO $pdo, int $teamId, string $league): int
    {
        $seasonYear = resolveSeasonYear($pdo, $league);
        if (!$seasonYear) {
            return 0;
        }
        try {
            $stmt = $pdo->prepare('SELECT waivers_used, waivers_reset_year FROM teams WHERE id = ?');
            $stmt->execute([$teamId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return 0;
            }
            if ((int)($row['waivers_reset_year'] ?? 0) !== (int)$seasonYear) {
                /* Zera o comprado JUNTO com o usado, igual ao syncFaSeasonCounters
                   do free-agency.php. Os dois viram a temporada, os dois gravam
                   waivers_reset_year, e só um zerava waivers_extra — então quem
                   expirava o slot era quem chegasse primeiro. Se a dispensa
                   acontecesse antes de a tela de limites abrir, este aqui
                   marcava o ano novo e o outro nunca mais entrava: o slot de
                   uma temporada virava permanente. */
                $stmtUpdate = $pdo->prepare('UPDATE teams SET waivers_used = 0, waivers_extra = 0, waivers_reset_year = ? WHERE id = ?');
                $stmtUpdate->execute([$seasonYear, $teamId]);
                return 0;
            }
            return (int)($row['waivers_used'] ?? 0);
        } catch (Exception $e) {
            return 0;
        }
    }
}

if (!function_exists('ensureTradeItemSnapshotColumns')) {
    function ensureTradeItemSnapshotColumns(PDO $pdo): void
    {
        if (!playersTableExists($pdo, 'trade_items')) {
            return;
        }
        try {
            if (!playersColumnExists($pdo, 'trade_items', 'player_name')) {
                $pdo->exec("ALTER TABLE trade_items ADD COLUMN player_name VARCHAR(255) NULL AFTER player_id");
            }
            if (!playersColumnExists($pdo, 'trade_items', 'player_position')) {
                $pdo->exec("ALTER TABLE trade_items ADD COLUMN player_position VARCHAR(10) NULL AFTER player_name");
            }
            if (!playersColumnExists($pdo, 'trade_items', 'player_age')) {
                $pdo->exec("ALTER TABLE trade_items ADD COLUMN player_age INT NULL AFTER player_position");
            }
            if (!playersColumnExists($pdo, 'trade_items', 'player_ovr')) {
                $pdo->exec("ALTER TABLE trade_items ADD COLUMN player_ovr INT NULL AFTER player_age");
            }
        } catch (Exception $e) {
            // ignore migration errors
        }
    }
}

if (!function_exists('snapshotTradeItemsForPlayer')) {
    function snapshotTradeItemsForPlayer(PDO $pdo, array $playerRow): void
    {
        if (!playersTableExists($pdo, 'trade_items')) {
            return;
        }
        ensureTradeItemSnapshotColumns($pdo);

        if (!playersColumnExists($pdo, 'trade_items', 'player_id')) {
            return;
        }

        $name = $playerRow['name'] ?? null;
        $position = $playerRow['position'] ?? null;
        $age = isset($playerRow['age']) ? (int)$playerRow['age'] : null;
        $ovr = $playerRow['ovr'] ?? ($playerRow['overall'] ?? null);
        $ovr = isset($ovr) ? (int)$ovr : null;

        if (!playersColumnExists($pdo, 'trade_items', 'player_name')) {
            return;
        }

        $stmt = $pdo->prepare(
            'UPDATE trade_items
             SET player_name = COALESCE(player_name, ?),
                 player_position = COALESCE(player_position, ?),
                 player_age = COALESCE(player_age, ?),
                 player_ovr = COALESCE(player_ovr, ?),
                 player_id = NULL
             WHERE player_id = ?'
        );
        $stmt->execute([
            $name,
            $position,
            $age,
            $ovr,
            (int)($playerRow['id'] ?? 0)
        ]);

        // Also snapshot multi_trade_items so multi-trade history survives waivers/retirements
        if (playersTableExists($pdo, 'multi_trade_items') && playersColumnExists($pdo, 'multi_trade_items', 'player_name')) {
            try {
                $stmt2 = $pdo->prepare(
                    'UPDATE multi_trade_items
                     SET player_name = COALESCE(player_name, ?),
                         player_position = COALESCE(player_position, ?),
                         player_age = COALESCE(player_age, ?),
                         player_ovr = COALESCE(player_ovr, ?),
                         player_id = NULL
                     WHERE player_id = ?'
                );
                $stmt2->execute([$name, $position, $age, $ovr, (int)($playerRow['id'] ?? 0)]);
            } catch (Exception $e) {
                error_log('[snapshotTradeItems] multi_trade_items failed: ' . $e->getMessage());
            }
        }

        // Snapshot leilao_jogadores so auction history preserves the player name
        if (playersTableExists($pdo, 'leilao_jogadores')) {
            try {
                $pdo->prepare(
                    'UPDATE leilao_jogadores SET temp_name = COALESCE(temp_name, ?) WHERE player_id = ?'
                )->execute([$name, (int)($playerRow['id'] ?? 0)]);
            } catch (Exception $e) {
                error_log('[snapshotTradeItems] leilao_jogadores failed: ' . $e->getMessage());
            }
        }
    }
}

if (!function_exists('cancelarTradesPendentesDoJogador')) {
    /**
     * DISPENSOU, AS TROCAS PENDENTES COM ELE CAEM.
     *
     * O caso que obrigou isto (ELITE, 11/10/2026): o St. Louis Archers tinha
     * uma troca aberta oferecendo o Ousmane Dieng ao Las Vegas Coyotes,
     * dispensou o jogador às 23:59:20, e o Coyotes aceitou a troca TREZE
     * SEGUNDOS depois, às 23:59:33. A troca executou: as picks mudaram de
     * dono, o Blake Wesley foi pro Archers — e o Dieng não foi pra lugar
     * nenhum, porque a dispensa já tinha apagado a linha dele em `players` e
     * o item da troca tinha ficado com `player_id` nulo (é o snapshot logo
     * acima que zera). O Coyotes pagou e não recebeu.
     *
     * A troca continuava na tela do outro GM, com o nome do jogador, como se
     * nada tivesse acontecido. Quem aceitava não tinha como saber.
     *
     * Então a dispensa passa a derrubar o que está pendente: uma proposta que
     * oferece quem não é mais do time não é proposta, é armadilha. Vale pros
     * dois lados da troca — o jogador pode estar tanto na oferta quanto no
     * pedido —, e vale também pras múltiplas.
     *
     * Só mexe em `pending`: troca já aceita é história, e cancelar depois não
     * desfaria nada (quem desfaz é o Reverter, no admin).
     *
     * @return array{simples:int, multiplas:int} quantas caíram de cada tipo
     */
    function cancelarTradesPendentesDoJogador(PDO $pdo, int $playerId, string $nome): array
    {
        $out = ['simples' => 0, 'multiplas' => 0];
        if ($playerId <= 0) return $out;
        $motivo = 'Cancelada automaticamente: ' . $nome . ' foi dispensado por quem o ofereceu.';

        try {
            if (playersTableExists($pdo, 'trades') && playersTableExists($pdo, 'trade_items')) {
                $st = $pdo->prepare("SELECT DISTINCT t.id FROM trades t
                                       JOIN trade_items ti ON ti.trade_id = t.id
                                      WHERE ti.player_id = ? AND t.status = 'pending'");
                $st->execute([$playerId]);
                $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
                /* A nota do motivo só entra se a coluna existir — num banco
                   sem ela, montar o SQL com o campo derrubaria a dispensa
                   inteira por causa de um texto explicativo. */
                $temNota = playersColumnExists($pdo, 'trades', 'response_notes');
                $sql = $temNota
                    ? "UPDATE trades SET status = 'cancelled',
                              response_notes = TRIM(CONCAT(COALESCE(response_notes, ''), ' ', ?))
                        WHERE id = ? AND status = 'pending'"
                    : "UPDATE trades SET status = 'cancelled' WHERE id = ? AND status = 'pending'";
                $up = $pdo->prepare($sql);
                foreach ($ids as $tid) {
                    $up->execute($temNota ? [$motivo, $tid] : [$tid]);
                    $out['simples']++;
                }
            }
        } catch (Exception $e) {
            error_log('[dispensa] cancelar trades simples de ' . $playerId . ': ' . $e->getMessage());
        }

        try {
            if (playersTableExists($pdo, 'multi_trades') && playersTableExists($pdo, 'multi_trade_items')) {
                $st = $pdo->prepare("SELECT DISTINCT mt.id FROM multi_trades mt
                                       JOIN multi_trade_items mi ON mi.trade_id = mt.id
                                      WHERE mi.player_id = ? AND mt.status = 'pending'");
                $st->execute([$playerId]);
                foreach (array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)) as $tid) {
                    $pdo->prepare("UPDATE multi_trades SET status = 'cancelled',
                                          notes = CONCAT(COALESCE(notes, ''), '\n', ?)
                                    WHERE id = ? AND status = 'pending'")
                        ->execute([$motivo, $tid]);
                    $out['multiplas']++;
                }
            }
        } catch (Exception $e) {
            error_log('[dispensa] cancelar múltiplas de ' . $playerId . ': ' . $e->getMessage());
        }

        return $out;
    }
}

/**
 * A FICHA DE UM JOGADOR EM TEXTO, igualzinha à do bot.
 *
 * O botão de copiar da tela de Jogadores levava só "Nome - 90 | 31y", que
 * não serve pra colar em lugar nenhum. Agora leva a ficha inteira — e é a
 * MESMA função que responde o /jogador no WhatsApp (@see wcFichaDoJogador),
 * pra as duas não divergirem com o tempo.
 */
if ($method === 'GET' && ($_GET['action'] ?? '') === 'ficha') {
    $pid = (int)($_GET['id'] ?? 0);
    if ($pid <= 0) { http_response_code(400); echo json_encode(['error' => 'id obrigatório']); exit; }

    require_once __DIR__ . '/whatsapp-comandos.php';
    $ovrCol = wcColunaOvr($pdo);
    $st = $pdo->prepare("
        SELECT p.id, p.name, p.age, p.height, p.position, p.secondary_position, p.{$ovrCol} AS ovr,
               p.badges_count, p.badge_name,
               p.seasons_in_league, p.team_id, COALESCE(p.is_lenda, 0) AS is_lenda,
               p.drafted_season_number,
               " . wcColunasSkill('p') . ",
               t.city, t.mascot, t.name AS team_name, t.league
        FROM players p JOIN teams t ON t.id = p.team_id
        WHERE p.id = ?
    ");
    $st->execute([$pid]);
    $jog = $st->fetch(PDO::FETCH_ASSOC);
    if (!$jog) { http_response_code(404); echo json_encode(['error' => 'Jogador não encontrado']); exit; }

    echo json_encode(['ficha' => wcFichaDoJogador($pdo, $jog)], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method === 'GET') {
    $teamId = isset($_GET['team_id']) ? (int) $_GET['team_id'] : null;
    
    // Query simples e direta
    $sql = "SELECT * FROM players";
    $params = [];

    if ($teamId) {
        $sql .= ' WHERE team_id = ?';
        $params[] = $teamId;
    }
    $sql .= ' ORDER BY ovr DESC, id DESC';

    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $players = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Pedigree de draft (usado pela avaliação de trade): em que pick o
        // jogador foi escolhido. Uma consulta só para todos os jogadores.
        if ($players) {
            try {
                $ids = array_map(static fn($p) => (int)$p['id'], $players);
                $in = implode(',', array_fill(0, count($ids), '?'));
                // O pick pode estar no draft de temporada (draft_order) ou no
                // draft inicial da liga (initdraft_order) — os dois contam.
                $stmtD = $pdo->prepare("
                    SELECT picked_player_id, MIN(pick_position) AS pick_position, MIN(round) AS round
                    FROM (
                        SELECT picked_player_id, pick_position, round FROM draft_order
                        WHERE picked_player_id IN ($in)
                        UNION ALL
                        SELECT picked_player_id, pick_position, round FROM initdraft_order
                        WHERE picked_player_id IN ($in)
                    ) d
                    GROUP BY picked_player_id
                ");
                $stmtD->execute(array_merge($ids, $ids));
                $draftMap = [];
                foreach ($stmtD->fetchAll(PDO::FETCH_ASSOC) as $d) {
                    $draftMap[(int)$d['picked_player_id']] = [
                        'pick' => (int)$d['pick_position'],
                        'round' => (int)$d['round'],
                    ];
                }
                foreach ($players as &$p) {
                    $d = $draftMap[(int)$p['id']] ?? null;
                    $p['draft_pick']  = $d['pick']  ?? null;
                    $p['draft_round'] = $d['round'] ?? null;
                }
                unset($p);
            } catch (Exception $e) {
                foreach ($players as &$p) { $p['draft_pick'] = null; $p['draft_round'] = null; }
                unset($p);
            }
        }

        // Marca is_loyal (tag "Leal", qualquer liga) e cap_bonus_eligible (leal +
        // OVR>=90 + draftado pelo draft da própria temporada) — vale pra qualquer
        // liga, com ou sem filtro de time (a função escopa por team_id presente).
        markLoyaltyEligibility($pdo, $players);

        // Salário por jogador (ELITE / modo salary) — aditivo, não altera os demais usos.
        $salaryMode = false;
        try {
            require_once __DIR__ . '/../backend/salary_cap.php';
            require_once __DIR__ . '/../backend/preview_gate.php';
            $lgStmt = $pdo->prepare("SELECT t.league, ls.cap_mode FROM teams t JOIN league_settings ls ON ls.league = t.league WHERE t.id = ?");
            $lgStmt->execute([$teamId]);
            $lgRow = $lgStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            // A ELITE esta com o cap desligado enquanto o sistema e avaliado;
            // quem abriu o preview enxerga o modo salario sem que a liga veja.
            $ligado = (($lgRow['cap_mode'] ?? 'ovr_sum') === 'salary')
                   || (previewActive('cap') && strtoupper((string)($lgRow['league'] ?? '')) === 'ELITE');
            if ($ligado) {
                $summary = getTeamCapSummary($pdo, (int)$teamId);
                $salById = [];
                foreach ($summary['roster'] as $rp) { $salById[(int)$rp['id']] = (int)$rp['total_salary']; }
                foreach ($players as &$p) { $p['salary'] = $salById[(int)$p['id']] ?? 0; }
                unset($p);
                $salaryMode = true;
            }
        } catch (Exception $e) { $salaryMode = false; }

        // pick_trade_values: o front das trocas (js/trades.js) precisa do peso da
        // pick no casamento salarial, e ele é regra da liga — vem daqui em vez de
        // ficar escrito de novo no JavaScript.
        echo json_encode(['success' => true, 'players' => $players, 'count' => count($players), 'team_id' => $teamId, 'salary_mode' => $salaryMode,
                          'pick_trade_values' => defined('CAP_PICK_TRADE_VALUE') ? CAP_PICK_TRADE_VALUE : null]);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Erro ao buscar jogadores']);
        exit;
    }
}

if ($method === 'POST') {
    $body = readJsonBody();
    $action = $body['action'] ?? null;

    /* ESCALAÇÃO DA QUADRA (js/quadra.js) — várias funções de uma vez.
     *
     * Existe porque trocar dois titulares da mesma posição pelo PUT, um de cada
     * vez, é impossível: o primeiro save já tromba em "já tem um PG titular" e o
     * segundo nunca chega. Aqui vem o conjunto de mudanças, a regra é conferida
     * no elenco FINAL (depois de todas elas) e grava tudo ou nada.
     *
     * As travas são as mesmas do PUT: 5 titulares, uma posição principal de cada,
     * G-League só abaixo de 25 anos. A vaga de G-League conta a base + as
     * compradas na loja (gleague_extra), igual à tática. */
    if ($action === 'set_lineup') {
        $sessionUser = getUserSession();
        if (!isset($sessionUser['id'])) {
            jsonResponse(401, ['error' => 'Sessão expirada ou usuário não autenticado.']);
        }
        $teamId = (int)($body['team_id'] ?? 0);
        $stT = $pdo->prepare('SELECT id, league, user_id FROM teams WHERE id = ? LIMIT 1');
        $stT->execute([$teamId]);
        $timeLineup = $stT->fetch(PDO::FETCH_ASSOC);
        if (!$timeLineup || (int)$timeLineup['user_id'] !== (int)$sessionUser['id']) {
            jsonResponse(403, ['error' => 'Sem permissão para escalar este time.']);
        }

        $pedidas = [];
        foreach ((array)($body['roles'] ?? []) as $pid => $role) $pedidas[(int)$pid] = (string)$role;
        // Lugar na quadra de quem vai (ou continua) titular: 'PF' pra um SF/PF fechar o PF.
        // Vazio é a posição principal.
        $lugaresPedidos = [];
        foreach ((array)($body['slots'] ?? []) as $pid => $lugar) $lugaresPedidos[(int)$pid] = strtoupper(trim((string)$lugar));
        if (!$pedidas && !$lugaresPedidos) jsonResponse(422, ['error' => 'Nada pra salvar.']);

        $temLugar = ensurePlayerLineupSlotColumn($pdo);
        $stE = $pdo->prepare('SELECT id, name, position, secondary_position, age, role' . ($temLugar ? ', lineup_slot' : '') . ' FROM players WHERE team_id = ?');
        $stE->execute([$teamId]);
        $elenco = [];
        foreach ($stE->fetchAll(PDO::FETCH_ASSOC) as $p) $elenco[(int)$p['id']] = $p;

        $rolesValidos = ['Titular', 'Banco', 'Outro', 'G-League'];
        foreach ($pedidas as $pid => $role) {
            if (!isset($elenco[$pid])) jsonResponse(422, ['error' => 'Um dos jogadores não é mais do seu elenco. Recarregue a página.']);
            if (!in_array($role, $rolesValidos, true)) jsonResponse(422, ['error' => 'Função inválida.']);
        }
        foreach ($lugaresPedidos as $pid => $lugar) {
            if (!isset($elenco[$pid])) jsonResponse(422, ['error' => 'Um dos jogadores não é mais do seu elenco. Recarregue a página.']);
        }

        // O elenco como fica depois das mudanças — é ele que tem que ser válido.
        // $lugarFinal: lugar de cada titular na quadra (NULL fora do quinteto ou na principal).
        $final = [];
        $lugarFinal = [];
        foreach ($elenco as $pid => $p) {
            $final[$pid] = $pedidas[$pid] ?? $p['role'];
            $lugarFinal[$pid] = null;
            if ($final[$pid] !== 'Titular') continue;
            $pri = strtoupper(trim((string)$p['position']));
            $sec = strtoupper(trim((string)($p['secondary_position'] ?? '')));
            $lugar = array_key_exists($pid, $lugaresPedidos) ? $lugaresPedidos[$pid] : strtoupper(trim((string)($p['lineup_slot'] ?? '')));
            if (array_key_exists($pid, $lugaresPedidos) && $lugar !== '' && $lugar !== $pri && $lugar !== $sec) {
                jsonResponse(409, ['error' => "{$p['name']} não joga de {$lugar}: é " . taticaPosicaoTexto($pri, $sec) . '.']);
            }
            $efetivo = taticaLugarEmQuadra(['position' => $pri, 'secondary_position' => $sec, 'lineup_slot' => $lugar]);
            $lugarFinal[$pid] = $efetivo === $pri ? null : $efetivo;
        }

        $titulares = array_keys(array_filter($final, fn($r) => $r === 'Titular'));
        if (count($titulares) > 5) {
            jsonResponse(409, ['error' => 'Limite de Titulares atingido (máximo 5).']);
        }
        $donoDaPosicao = [];
        foreach ($titulares as $pid) {
            $pos = $lugarFinal[$pid] ?? strtoupper(trim((string)$elenco[$pid]['position']));
            if (isset($donoDaPosicao[$pos])) {
                jsonResponse(409, ['error' => "Dois {$pos} titulares: {$donoDaPosicao[$pos]} e {$elenco[$pid]['name']}. "
                    . 'O quinteto é um lugar de cada.']);
            }
            $donoDaPosicao[$pos] = $elenco[$pid]['name'];
        }

        $gleagueExtra = 0;
        try {
            $stGl = $pdo->prepare('SELECT COALESCE(gleague_extra, 0) FROM teams WHERE id = ?');
            $stGl->execute([$teamId]);
            $gleagueExtra = (int)$stGl->fetchColumn();
        } catch (Throwable $e) { /* coluna nasce na primeira compra na loja */ }
        // Fora da ELITE não há vaga nenhuma, por mais que a loja tenha vendido.
        $vagasGL = ligaUsaGLeague(restrictedLigaDoTime($pdo, $teamId))
            ? (defined('GLEAGUE_VAGAS') ? GLEAGUE_VAGAS : 2) + $gleagueExtra
            : 0;
        $naGL = array_keys(array_filter($final, fn($r) => $r === 'G-League'));
        foreach ($pedidas as $pid => $role) {
            if ($role !== 'G-League' || $elenco[$pid]['role'] === 'G-League') continue;
            if ($vagasGL <= 0) {
                jsonResponse(409, ['error' => 'A G-League é exclusiva da ELITE. Use Banco ou Outro.']);
            }
            if (count($naGL) > $vagasGL) {
                jsonResponse(409, ['error' => "Limite de G-League atingido (máximo {$vagasGL})."]);
            }
            if ((int)$elenco[$pid]['age'] >= 25) {
                jsonResponse(409, ['error' => "{$elenco[$pid]['name']} não é elegível para G-League: precisa ter menos de 25 anos."]);
            }
        }

        $trocadas = [];
        try {
            $pdo->beginTransaction();
            $up = $pdo->prepare('UPDATE players SET role = ? WHERE id = ? AND team_id = ?');
            $n = 0;
            foreach ($pedidas as $pid => $role) {
                if ($elenco[$pid]['role'] === $role) continue;
                $up->execute([$role, $pid, $teamId]);
                $n++;
            }
            /* ESCALOU NA SECUNDÁRIA, ELA VIRA A PRIMÁRIA.
               Pedido do Marcos em 23/12/2026: o Alex English, SF/SG, foi posto
               de SG e continuou SF/SG — e a liga lê a posição pela primária.
               Colocar o jogador numa posição é dizer que ele É daquela
               posição; então SF/SG escalado de SG passa a ser SG/SF, e o
               lugar avulso (lineup_slot) some, porque agora ele joga na
               principal. A mudança vai pro retrato da tática, pro card do
               admin acender igual quando a posição muda pelo Meu Elenco. */
            $upPos = $pdo->prepare('UPDATE players SET position = ?, secondary_position = ? WHERE id = ? AND team_id = ?');
            foreach ($lugarFinal as $pid => $lugar) {
                if ($lugar === null) continue;
                $pri = strtoupper(trim((string)$elenco[$pid]['position']));
                $sec = strtoupper(trim((string)($elenco[$pid]['secondary_position'] ?? '')));
                if ($lugar !== $sec) continue;
                taticaGuardarPosicaoAnterior($pdo, $teamId, $pid, taticaPosicaoTexto($pri, $sec));
                $upPos->execute([$sec, $pri, $pid, $teamId]);
                $trocadas[$pid] = ['position' => $sec, 'secondary_position' => $pri];
                $lugarFinal[$pid] = null;
                $n++;
            }

            if ($temLugar) {
                // grava o lugar de quem mudou e limpa o de quem saiu do quinteto
                $upLugar = $pdo->prepare('UPDATE players SET lineup_slot = ? WHERE id = ? AND team_id = ?');
                foreach ($lugarFinal as $pid => $lugar) {
                    $antes = strtoupper(trim((string)($elenco[$pid]['lineup_slot'] ?? ''))) ?: null;
                    if ($antes === $lugar) continue;
                    $upLugar->execute([$lugar, $pid, $teamId]);
                    if (!isset($pedidas[$pid]) && !isset($trocadas[$pid])) $n++;
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('[players/set_lineup] ' . $e->getMessage());
            jsonResponse(500, ['error' => 'Não deu pra salvar a escalação. Nada foi alterado.']);
        }
        jsonResponse(200, ['success' => true, 'alterados' => $n, 'posicoes' => (object)$trocadas]);
    }

    if ($action === 'bulk_update_skill_grades') {
        $sessionUser = getUserSession();
        if (!isset($sessionUser['id'])) {
            jsonResponse(401, ['error' => 'Sessão expirada ou usuário não autenticado.']);
        }
        $teamId = (int)($body['team_id'] ?? 0);
        if (!$teamId) {
            $stmtTeam = $pdo->prepare('SELECT id FROM teams WHERE user_id = ? LIMIT 1');
            $stmtTeam->execute([(int)$sessionUser['id']]);
            $teamId = (int)($stmtTeam->fetchColumn() ?? 0);
        }
        if (!$teamId) {
            jsonResponse(404, ['error' => 'Time não encontrado.']);
        }
        $teamOwner = $pdo->prepare('SELECT user_id FROM teams WHERE id = ?');
        $teamOwner->execute([$teamId]);
        $ownerId = (int)($teamOwner->fetchColumn() ?? 0);
        if ($ownerId !== (int)$sessionUser['id']) {
            jsonResponse(403, ['error' => 'Sem permissão para alterar este time.']);
        }

        $updates = $body['updates'] ?? [];
        if (!is_array($updates)) {
            jsonResponse(422, ['error' => 'Formato inválido para updates.']);
        }
        ensurePlayerSkillGradesColumn($pdo);
        ensureSkillGradeColumns($pdo);
        $stmtUpd = $pdo->prepare('UPDATE players SET player_skill_grades = ?, skill_in = ?, skill_mid = ?, skill_3pt = ?, skill_post_d = ?, skill_per_d = ?, skill_play = ?, skill_reb = ?, skill_athl = ?, skill_iq = ?, skill_pot = ?, age = COALESCE(?, age), ovr = COALESCE(?, ovr) WHERE id = ? AND team_id = ?');
        $updated = 0;
        $updatedIds = [];
        $itemResults = [];
        foreach ($updates as $item) {
            $playerId = (int)($item['player_id'] ?? 0);
            $grades = $item['skill_grades'] ?? null;
            if (!$playerId || (!is_array($grades) && $grades !== null)) {
                $itemResults[] = ['player_id' => $playerId, 'status' => 'skipped'];
                continue;
            }
            $json = $grades === null ? null : json_encode($grades);
            $gradeVal = function ($key) use ($grades) {
                if (!is_array($grades)) return null;
                $val = $grades[$key] ?? null;
                return $val !== '' ? $val : null;
            };
            $age = isset($item['age']) && is_numeric($item['age']) ? (int)$item['age'] : null;
            $ovr = isset($item['ovr']) && is_numeric($item['ovr']) ? (int)$item['ovr'] : null;
            $stmtUpd->execute([
                $json,
                $gradeVal('in'),
                $gradeVal('mid'),
                $gradeVal('pt3'),
                $gradeVal('post_d'),
                $gradeVal('per_d'),
                $gradeVal('play'),
                $gradeVal('reb'),
                $gradeVal('athl'),
                $gradeVal('iq'),
                $gradeVal('pot'),
                $age,
                $ovr,
                $playerId,
                $teamId
            ]);
            $affected = $stmtUpd->rowCount();
            $matched = null;
            if ($affected === 0) {
                $chk = $pdo->prepare('SELECT COUNT(*) FROM players WHERE id = ? AND team_id = ?');
                $chk->execute([$playerId, $teamId]);
                $matched = (int)$chk->fetchColumn();
            }
            if ($affected > 0) {
                $updated += 1;
                $updatedIds[] = $playerId;
            }
            $itemResults[] = [
                'player_id' => $playerId,
                'age' => $age,
                'ovr' => $ovr,
                'affected' => $affected,
                'matched' => $matched,
            ];
        }
        marcarElencoAtualizado($pdo, $teamId);
        jsonResponse(200, [
            'updated' => $updated,
            'total' => count($updates),
            'updated_ids' => $updatedIds,
            'items' => $itemResults,
        ]);
    }
    $teamId = (int) ($body['team_id'] ?? 0);
    $name = trim($body['name'] ?? '');
    $age = (int) ($body['age'] ?? 0);
    $position = trim($body['position'] ?? '');
    $role = $body['role'] ?? 'Titular';
    $ovr = (int) ($body['ovr'] ?? 0);
    $availableForTrade = isset($body['available_for_trade']) ? (int) ((bool) $body['available_for_trade']) : 0;
    // Cadastro direto não passa por draft, então a lealdade não tem como ser
    // calculada automaticamente — depende do check "Leal" do formulário, padrão não.
    $loyalOverrideOnAdd = !empty($body['loyal_override']) ? 1 : 0;

    if (!$teamId || $name === '' || !$age || $position === '' || !$ovr) {
        jsonResponse(422, ['error' => 'Campos obrigatórios: team_id, nome, idade, posição, ovr.']);
    }

    // Verificar propriedade do time pelo usuário logado
    $sessionUser = getUserSession();
    if (!isset($sessionUser['id'])) {
        jsonResponse(401, ['error' => 'Sessão expirada ou usuário não autenticado.']);
    }
    $teamExists = $pdo->prepare('SELECT id, user_id FROM teams WHERE id = ?');
    $teamExists->execute([$teamId]);
    $teamRow = $teamExists->fetch();
    if (!$teamRow) {
        jsonResponse(404, ['error' => 'Time não encontrado.']);
    }
    if ((int)$teamRow['user_id'] !== (int)$sessionUser['id']) {
        jsonResponse(403, ['error' => 'Sem permissão para alterar este time.']);
    }

    // Validar limitadores de função
    $roleCountStmt = $pdo->prepare('SELECT role, COUNT(*) as count FROM players WHERE team_id = ? GROUP BY role');
    $roleCountStmt->execute([$teamId]);
    $roleCounts = [];
    while ($row = $roleCountStmt->fetch()) {
        $roleCounts[$row['role']] = (int)$row['count'];
    }
    
    $titularCount = $roleCounts['Titular'] ?? 0;
    $bancoCount = $roleCounts['Banco'] ?? 0;
    $gleagueCount = $roleCounts['G-League'] ?? 0;
    
    // Validar limites
    if ($role === 'Titular' && $titularCount >= 5) {
        jsonResponse(409, ['error' => 'Limite de Titulares atingido (máximo 5).']);
    }
    if ($role === 'Titular' && ($ocupante = titularNaPosicao($pdo, $teamId, $position))) {
        jsonResponse(409, ['error' => "Já tem um {$position} titular: {$ocupante}. "
            . 'O quinteto é uma posição de cada — mande ele pro banco antes.']);
    }
    /* G-LEAGUE SÓ NA ELITE. A trava tem que estar aqui e não só no select:
       a página esconde a opção, mas um POST direto passava. @see ligaUsaGLeague */
    if ($role === 'G-League' && !ligaUsaGLeague(restrictedLigaDoTime($pdo, $teamId))) {
        jsonResponse(409, ['error' => 'A G-League é exclusiva da ELITE. Use Banco ou Outro.']);
    }
    if ($role === 'G-League' && $gleagueCount >= 2) {
        jsonResponse(409, ['error' => 'Limite de G-League atingido (máximo 2).']);
    }

    // Validar elegibilidade para G-League
    if ($role === 'G-League' && $age >= 25) {
        jsonResponse(409, ['error' => 'Jogador não elegível para G-League: deve ter menos de 25 anos.']);
    }

    $prospectiveCap = capWithCandidate($pdo, $teamId, $ovr);
    $warnings = [];
    /* A faixa vem da LIGA DO TIME, não do config: o par do config.php é único
       (618–648) e comparava a NEXT com a régua de outra liga — mudar a faixa na
       Administração não mexia neste aviso. @see capFaixaDoTime */
    $faixa = capFaixaDoTime($pdo, $teamId);
    $capMaxAdjusted = capMaxWithRestrictedBonus($pdo, $teamId, $faixa['max']);
    if ($faixa['soma_ovr'] && $prospectiveCap > $capMaxAdjusted) {
        $warnings[] = 'CAP acima do limite recomendado (' . $prospectiveCap . ' / ' . $capMaxAdjusted . ').';
    }

    $stmt = $pdo->prepare('INSERT INTO players (team_id, name, age, position, role, ovr, available_for_trade, loyal_override) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $stmt->execute([$teamId, $name, $age, $position, $role, $ovr, $availableForTrade, $loyalOverrideOnAdd]);

    // O passado dele volta junto. @see historicoReligarDoJogador
    historicoReligarDoJogador($pdo, (int)$pdo->lastInsertId(), $name,
                              historicoLigaDoTime($pdo, $teamId));

    $newCap = topOvrCap($pdo, $teamId);
    $capMaxAdjusted = capMaxWithRestrictedBonus($pdo, $teamId, $faixa['max']);
    if ($faixa['soma_ovr'] && $newCap < $faixa['min']) {
        $warnings[] = 'CAP abaixo do mínimo recomendado (' . $newCap . ' / ' . $faixa['min'] . ').';
    }
    if ($faixa['soma_ovr'] && $newCap > $capMaxAdjusted) {
        $warnings[] = 'CAP acima do limite recomendado (' . $newCap . ' / ' . $capMaxAdjusted . ').';
    }

    marcarElencoAtualizado($pdo, $teamId);
    jsonResponse(201, [
        'message' => 'Jogador adicionado.',
        'player_id' => $pdo->lastInsertId(),
        'cap_top8' => $newCap,
        'warning' => !empty($warnings) ? implode(' ', array_unique($warnings)) : null,
    ]);
}

if ($method === 'PUT') {
    $body = readJsonBody();
    $playerId = (int) ($body['id'] ?? 0);
    if (!$playerId) jsonResponse(422, ['error' => 'ID do jogador é obrigatório.']);

    $sessionUser = getUserSession();
    if (!isset($sessionUser['id'])) {
        jsonResponse(401, ['error' => 'Sessão expirada ou usuário não autenticado.']);
    }

    $stmt = $pdo->prepare('SELECT p.*, t.user_id FROM players p INNER JOIN teams t ON t.id = p.team_id WHERE p.id = ?');
    $stmt->execute([$playerId]);
    $player = $stmt->fetch();
    if (!$player) jsonResponse(404, ['error' => 'Jogador não encontrado.']);
    if ((int)$player['user_id'] !== (int)$sessionUser['id']) {
        jsonResponse(403, ['error' => 'Sem permissão para alterar este jogador.']);
    }

    $name = isset($body['name']) ? trim($body['name']) : $player['name'];
    $age = isset($body['age']) ? (int)$body['age'] : (int)$player['age'];
    $position = array_key_exists('position', $body) ? trim((string)$body['position']) : $player['position'];
    $secondaryPosition = array_key_exists('secondary_position', $body)
        ? trim((string)$body['secondary_position'])
        : ($player['secondary_position'] ?? '');
    $badgesCount = array_key_exists('badges_count', $body)
        ? (is_numeric($body['badges_count']) ? (int)$body['badges_count'] : null)
        : ($player['badges_count'] ?? null);
    $seasonsInLeague = isset($body['seasons_in_league']) ? (int)$body['seasons_in_league'] : (int)($player['seasons_in_league'] ?? 0);
    /* Altura no padrão americano (6'5"). Quem digita é o GM no lápis do Meu
       Elenco, então aceita as várias formas de escrever (6´5, 6-5, 65) e
       recusa o que não é altura de jogador em vez de gravar lixo. */
    $height = $player['height'] ?? null;
    if (array_key_exists('height', $body)) {
        [$okAltura, $height] = alturaNormalizar($body['height']);
        if (!$okAltura) {
            jsonResponse(400, ['error' => 'Altura inválida. Use o padrão americano, tipo 6\'5".']);
        }
    }
    $role = isset($body['role']) ? $body['role'] : $player['role'];
    $ovr = isset($body['ovr']) ? (int)$body['ovr'] : (int)$player['ovr'];
    $availableForTrade = isset($body['available_for_trade']) ? (int)((bool)$body['available_for_trade']) : (int)$player['available_for_trade'];
    $hasFotoAdicionalField = array_key_exists('foto_adicional', $body);
    $fotoAdicional = $hasFotoAdicionalField ? trim((string)$body['foto_adicional']) : ($player['foto_adicional'] ?? null);
    if ($hasFotoAdicionalField && $fotoAdicional === '') {
        $fotoAdicional = null;
    }
    $playerTag = array_key_exists('player_tag', $body)
        ? (substr(trim((string)$body['player_tag']), 0, 25) ?: null)
        : ($player['player_tag'] ?? null);
    $playerTagColor = array_key_exists('player_tag_color', $body)
        ? (trim((string)$body['player_tag_color']) ?: null)
        : ($player['player_tag_color'] ?? null);
    $playerTagCopy = isset($body['player_tag_copy'])
        ? (int)((bool)$body['player_tag_copy'])
        : (int)($player['player_tag_copy'] ?? 0);
    $skillGrades = null;
    $skillGradesArray = null;
    if (array_key_exists('skill_grades', $body)) {
        $rawGrades = $body['skill_grades'];
        if (is_array($rawGrades) || is_object($rawGrades)) {
            $skillGradesArray = (array)$rawGrades;
            $skillGrades = json_encode($rawGrades);
        } elseif ($rawGrades === null) {
            $skillGrades = null;
            $skillGradesArray = [];
        } elseif (is_string($rawGrades)) {
            $skillGrades = $rawGrades;
            $decoded = json_decode($rawGrades, true);
            if (is_array($decoded)) {
                $skillGradesArray = $decoded;
            }
        }
    }

    if ($hasFotoAdicionalField && $fotoAdicional && str_starts_with($fotoAdicional, 'data:image/')) {
        try {
            $commaPos = strpos($fotoAdicional, ',');
            if ($commaPos === false) {
                throw new Exception('Imagem invalida.');
            }
            $meta = substr($fotoAdicional, 0, $commaPos);
            $base64 = substr($fotoAdicional, $commaPos + 1);
            $mime = null;
            if (preg_match('/data:(image\/(png|jpeg|jpg|webp));base64/i', $meta, $m)) {
                $mime = strtolower($m[1]);
            }
            $ext = 'png';
            if ($mime === 'image/jpeg' || $mime === 'image/jpg') { $ext = 'jpg'; }
            if ($mime === 'image/webp') { $ext = 'webp'; }
            $binary = base64_decode($base64);
            if ($binary === false) { throw new Exception('Falha ao decodificar imagem.'); }
            // Reduz antes de gravar: print de celular chegava com 10 MB. @see imagemOtimizar
            require_once __DIR__ . '/../backend/imagem_otimizar.php';
            $binary = imagemOtimizar($binary, $ext);

            $dirFs = __DIR__ . '/../uploads/players';
            if (!is_dir($dirFs)) { @mkdir($dirFs, 0775, true); }
            $filename = 'player-' . $playerId . '-' . time() . '.' . $ext;
            $fullPath = $dirFs . '/' . $filename;
            if (file_put_contents($fullPath, $binary) === false) {
                throw new Exception('Falha ao salvar imagem.');
            }
            $fotoAdicional = '/uploads/players/' . $filename;
        } catch (Exception $e) {
            jsonResponse(422, ['error' => 'Falha ao salvar foto do jogador.']);
        }
    }

    if ($name === '' || !$age || $position === '' || !$ovr) {
        jsonResponse(422, ['error' => 'Campos obrigatórios: nome, idade, posição, ovr.']);
    }

    // Validar limitadores de função se mudou o role
    if ($role !== $player['role']) {
        $roleCountStmt = $pdo->prepare('SELECT role, COUNT(*) as count FROM players WHERE team_id = ? AND id <> ? GROUP BY role');
        $roleCountStmt->execute([(int)$player['team_id'], $playerId]);
        $roleCounts = [];
        while ($row = $roleCountStmt->fetch()) {
            $roleCounts[$row['role']] = (int)$row['count'];
        }
        
        $titularCount = $roleCounts['Titular'] ?? 0;
        $bancoCount = $roleCounts['Banco'] ?? 0;
        $gleagueCount = $roleCounts['G-League'] ?? 0;
        
        if ($role === 'Titular' && $titularCount >= 5) {
            jsonResponse(409, ['error' => 'Limite de Titulares atingido (máximo 5).']);
        }
        /* Mesma trava do cadastro: G-League é exclusiva da ELITE.
           O time vem de $player['team_id'] e NÃO de $teamId: naquele nome não
           há nada nesta rota, e com 0 a liga voltava vazia — aí a trava
           recusava todo mundo, ELITE inclusive. Era por isso que o jogador
           escolhido pra G-League simplesmente não ia. */
        if ($role === 'G-League' && !ligaUsaGLeague(restrictedLigaDoTime($pdo, (int)$player['team_id']))) {
            jsonResponse(409, ['error' => 'A G-League é exclusiva da ELITE. Use Banco ou Outro.']);
        }
        if ($role === 'G-League' && $gleagueCount >= 2) {
            jsonResponse(409, ['error' => 'Limite de G-League atingido (máximo 2).']);
        }

        // Validar elegibilidade para G-League
        if ($role === 'G-League' && $age >= 25) {
            jsonResponse(409, ['error' => 'Jogador não elegível para G-League: deve ter menos de 25 anos.']);
        }
    }

    // FORA do if acima de propósito. Aquele só roda quando o role muda, e
    // não é só promover que cria posição repetida: trocar a POSIÇÃO de quem
    // já é titular faz o mesmo estrago sem o role mudar em nada.
    // Lugar em quadra com as posições novas: a secundária escolhida na quadra só
    // vale enquanto ele ainda joga ali.
    $lugarNaQuadra = taticaLugarEmQuadra(['position' => $position, 'secondary_position' => $secondaryPosition,
                                          'lineup_slot' => $player['lineup_slot'] ?? null]);
    if ($role === 'Titular') {
        $ocupante = titularNaPosicao($pdo, (int)$player['team_id'], $lugarNaQuadra, $playerId);
        if ($ocupante !== '') {
            jsonResponse(409, ['error' => "Já tem um {$lugarNaQuadra} titular: {$ocupante}. "
                . 'O quinteto é um lugar de cada — mande ele pro banco antes.']);
        }
    }

    $warnings = [];

    // Verificar se as colunas extras existem
    try {
        $checkCol = $pdo->query("SHOW COLUMNS FROM players LIKE 'secondary_position'");
        $hasSecondaryPosition = $checkCol->rowCount() > 0;

        $checkCol2 = $pdo->query("SHOW COLUMNS FROM players LIKE 'seasons_in_league'");
        $hasSeasonsInLeague = $checkCol2->rowCount() > 0;

        $checkCol3 = $pdo->query("SHOW COLUMNS FROM players LIKE 'foto_adicional'");
        $hasFotoAdicional = $checkCol3->rowCount() > 0;

        $checkCol4 = $pdo->query("SHOW COLUMNS FROM players LIKE 'player_tag'");
        $hasPlayerTag = $checkCol4->rowCount() > 0;
        if (!$hasPlayerTag) {
            $pdo->exec("ALTER TABLE players ADD COLUMN player_tag VARCHAR(25) NULL DEFAULT NULL");
            $pdo->exec("ALTER TABLE players ADD COLUMN player_tag_color VARCHAR(7) NULL DEFAULT NULL");
            $pdo->exec("ALTER TABLE players ADD COLUMN player_tag_copy TINYINT(1) NOT NULL DEFAULT 0");
            $hasPlayerTag = true;
        }
        $checkCol5 = $pdo->query("SHOW COLUMNS FROM players LIKE 'player_skill_grades'");
        $hasSkillGrades = $checkCol5->rowCount() > 0;
        if (!$hasSkillGrades) {
            $pdo->exec("ALTER TABLE players ADD COLUMN player_skill_grades TEXT NULL");
            $hasSkillGrades = true;
        }
        $checkCol6 = $pdo->query("SHOW COLUMNS FROM players LIKE 'badges_count'");
        $hasBadgesCount = $checkCol6->rowCount() > 0;
        if (!$hasBadgesCount) {
            $pdo->exec("ALTER TABLE players ADD COLUMN badges_count INT NULL");
            $hasBadgesCount = true;
        }
        $skillCols = ensureSkillGradeColumns($pdo);
        $hasSkillGradeColumns = !empty($skillCols);
        alturaGarantirColuna($pdo);
        $hasHeight = true;
    } catch (Exception $e) {
        $hasSecondaryPosition = false;
        $hasSeasonsInLeague = false;
        $hasFotoAdicional = false;
        $hasPlayerTag = false;
        $hasSkillGrades = false;
        $hasBadgesCount = false;
        $hasSkillGradeColumns = false;
        $hasHeight = false;
    }

    // Construir UPDATE dinamicamente
    $fields = [
        'name' => $name,
        'age' => $age,
        'position' => $position,
        'role' => $role,
        'ovr' => $ovr,
        'available_for_trade' => $availableForTrade,
    ];
    if ($hasSecondaryPosition) {
        $fields['secondary_position'] = $secondaryPosition ?: null;
    }
    if (array_key_exists('lineup_slot', $player)) {
        // fora do quinteto não tem lugar; jogando na principal fica NULL
        $fields['lineup_slot'] = ($role === 'Titular' && $lugarNaQuadra !== strtoupper(trim($position))) ? $lugarNaQuadra : null;
    }
    if ($hasBadgesCount) {
        $fields['badges_count'] = $badgesCount !== null ? max(0, (int)$badgesCount) : null;
    }
    if ($hasSeasonsInLeague) {
        $fields['seasons_in_league'] = $seasonsInLeague;
    }
    if ($hasHeight) {
        $fields['height'] = $height;
    }
    if ($hasFotoAdicional && $hasFotoAdicionalField) {
        $fields['foto_adicional'] = $fotoAdicional;
    }
    if ($hasPlayerTag) {
        $fields['player_tag']       = $playerTag;
        $fields['player_tag_color'] = $playerTagColor;
        $fields['player_tag_copy']  = $playerTagCopy;
    }
    if ($hasSkillGrades && array_key_exists('skill_grades', $body)) {
        $fields['player_skill_grades'] = $skillGrades;
    }
    if ($hasSkillGradeColumns && $skillGradesArray !== null) {
        $fields['skill_in'] = $skillGradesArray['in'] ?? null;
        $fields['skill_mid'] = $skillGradesArray['mid'] ?? null;
        $fields['skill_3pt'] = $skillGradesArray['pt3'] ?? null;
        $fields['skill_post_d'] = $skillGradesArray['post_d'] ?? null;
        $fields['skill_per_d'] = $skillGradesArray['per_d'] ?? null;
        $fields['skill_play'] = $skillGradesArray['play'] ?? null;
        $fields['skill_reb'] = $skillGradesArray['reb'] ?? null;
        $fields['skill_athl'] = $skillGradesArray['athl'] ?? null;
        $fields['skill_iq'] = $skillGradesArray['iq'] ?? null;
        $fields['skill_pot'] = $skillGradesArray['pot'] ?? null;
    }

    $setClause = implode(', ', array_map(fn($col) => $col . ' = ?', array_keys($fields)));
    // Posição mudou pelo Meu Elenco: a de antes vai pro retrato da tática, pro
    // card do admin acender vermelho igual quando muda pela tela de Tática.
    require_once __DIR__ . '/../backend/tatica_posicoes.php';
    $posAntesTexto = taticaPosicaoTexto($player['position'] ?? '', $player['secondary_position'] ?? '');
    $posDepoisTexto = taticaPosicaoTexto($position, $hasSecondaryPosition ? ($secondaryPosition ?: '') : ($player['secondary_position'] ?? ''));
    if ($posAntesTexto !== $posDepoisTexto) {
        taticaGuardarPosicaoAnterior($pdo, (int)$player['team_id'], $playerId, $posAntesTexto);
    }

    $upd = $pdo->prepare('UPDATE players SET ' . $setClause . ' WHERE id = ?');
    $values = array_values($fields);
    $values[] = $playerId;
    $upd->execute($values);

    // A foto foi trocada: a anterior vira lixo no disco, a menos que alguém
    // ainda a use (o quiz reaproveita). @see imagemApagarSeOrfa
    if ($hasFotoAdicional && $hasFotoAdicionalField
        && (string)($player['foto_adicional'] ?? '') !== (string)$fotoAdicional) {
        require_once __DIR__ . '/../backend/imagem_otimizar.php';
        imagemApagarSeOrfa($pdo, $player['foto_adicional'] ?? null);
    }

    // Registrar que o time mexeu no elenco nesta temporada. Isto é o que faz o
    // painel do admin contar o time como atualizado.
    marcarElencoAtualizado($pdo, (int)$player['team_id']);

    $newCap = topOvrCap($pdo, (int)$player['team_id']);
    // Mesma régua do POST: a faixa é a da liga do time. @see capFaixaDoTime
    $faixa = capFaixaDoTime($pdo, (int)$player['team_id']);
    $capMaxAdjusted = capMaxWithRestrictedBonus($pdo, (int)$player['team_id'], $faixa['max']);
    if ($faixa['soma_ovr'] && $newCap < $faixa['min']) {
        $warnings[] = 'CAP abaixo do mínimo recomendado (' . $newCap . ' / ' . $faixa['min'] . ').';
    }
    if ($faixa['soma_ovr'] && $newCap > $capMaxAdjusted) {
        $warnings[] = 'CAP acima do limite recomendado (' . $newCap . ' / ' . $capMaxAdjusted . ').';
    }
    jsonResponse(200, [
        'message' => 'Jogador atualizado.',
        'cap_top8' => $newCap,
        'warning' => !empty($warnings) ? implode(' ', array_unique($warnings)) : null,
    ]);
}

if ($method === 'DELETE') {
    $body = readJsonBody();
    $playerId = (int) ($body['id'] ?? 0);
    $isRetirement = (bool) ($body['retirement'] ?? false);
    
    if (!$playerId) jsonResponse(422, ['error' => 'ID do jogador é obrigatório.']);

    $sessionUser = getUserSession();
    if (!isset($sessionUser['id'])) {
        jsonResponse(401, ['error' => 'Sessão expirada ou usuário não autenticado.']);
    }

    $stmt = $pdo->prepare('
        SELECT 
            p.*, 
            t.user_id, t.city, t.name AS team_name, t.league,
            COALESCE(t.waivers_used, 0) AS waivers_used
        FROM players p 
        INNER JOIN teams t ON t.id = p.team_id 
        WHERE p.id = ?
    ');
    $stmt->execute([$playerId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) jsonResponse(404, ['error' => 'Jogador não encontrado.']);
    if ((int)$row['user_id'] !== (int)$sessionUser['id']) {
        jsonResponse(403, ['error' => 'Sem permissão para remover este jogador.']);
    }

    /* DISPENSA FECHADA NA LIGA.
       Vale só pra dispensa: aposentadoria continua liberada porque é obrigação
       do edital dar baixa em quem pendurou as chuteiras, e travar isso deixaria
       o elenco fora do save — punição pra quem quis fazer certo.

       A checagem é aqui, e não só no botão: esconder o botão não impede um
       POST direto, e fechar janela é justamente o momento em que alguém tenta. */
    if (!$isRetirement) {
        try {
            $stW = $pdo->prepare('SELECT waivers_enabled FROM league_settings WHERE league = ?');
            $stW->execute([$row['league']]);
            $lin = $stW->fetch(PDO::FETCH_ASSOC);
            // Coluna ausente ou liga sem linha = aberto, como sempre foi.
            if ($lin !== false && array_key_exists('waivers_enabled', $lin) && (int)$lin['waivers_enabled'] === 0) {
                jsonResponse(403, ['error' => 'As dispensas estão fechadas nesta liga no momento.']);
            }
        } catch (Throwable $e) {
            error_log('[players] checar waivers_enabled: ' . $e->getMessage());
        }
    }

    // Se for aposentadoria, verificar idade mínima (maior que 35)
    if ($isRetirement) {
        if ((int)$row['age'] <= 35) {
            jsonResponse(400, ['error' => 'Apenas jogadores com mais de 35 anos podem se aposentar.']);
        }

        try {
            $pdo->beginTransaction();

            // Aposentadoria: remove o jogador e limpa possíveis registros em free_agents
            /* Aposentar tem o mesmo efeito da dispensa numa troca pendente —
               o jogador some e a proposta fica oferecendo quem não existe
               mais. Mesma cura. @see cancelarTradesPendentesDoJogador */
            cancelarTradesPendentesDoJogador($pdo, (int)$playerId, (string)$row['name']);

            snapshotTradeItemsForPlayer($pdo, $row);
            $del = $pdo->prepare('DELETE FROM players WHERE id = ?');
            $del->execute([$playerId]);

            if (playersTableExists($pdo, 'free_agents')) {
                try {
                    if (playersColumnExists($pdo, 'free_agents', 'original_team_id')) {
                        $cleanup = $pdo->prepare('DELETE FROM free_agents WHERE original_team_id = ? AND name = ?');
                        $cleanup->execute([$row['team_id'], $row['name']]);
                    } else {
                        $cleanup = $pdo->prepare('DELETE FROM free_agents WHERE name = ?');
                        $cleanup->execute([$row['name']]);
                    }
                } catch (Exception $cleanupErr) {
                    error_log('[players-retirement] cleanup free_agents failed: ' . $cleanupErr->getMessage());
                }
            }

            $pdo->commit();

            $newCap = topOvrCap($pdo, (int)$row['team_id']);

            marcarElencoAtualizado($pdo, (int)$row['team_id']);
            jsonResponse(200, [
                'message' => $row['name'] . ' se aposentou após uma grande carreira!',
                'cap_top8' => $newCap,
                'retirement' => true
            ]);
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            jsonResponse(500, ['error' => 'Erro ao aposentar jogador']);
        }
    }

    // Dispensa normal - verifica limite de waivers
    $leagueForReset = strtoupper($row['league'] ?? 'ELITE');
    $row['waivers_used'] = syncWaiversSeasonCounter($pdo, (int)$row['team_id'], $leagueForReset);
    // O teto sai de waiverLimiteDoTime(): base + slots comprados na loja. Era
    // um 3 fixo aqui, e por isso o slot comprado nunca virava dispensa de
    // verdade — o contador da tela já somava a compra, mas esta autorização
    // não. Ver o comentário da função em backend/loja.php.
    $maxWaivers = waiverLimiteDoTime($pdo, (int)$row['team_id']);
    if ($row['waivers_used'] >= $maxWaivers) {
        jsonResponse(400, ['error' => 'Limite de dispensas por temporada atingido.']);
    }

    // As tabelas de waiver são criadas sob demanda (DDL). Se isso rodar dentro
    // da transação, o MySQL faz COMMIT implícito e o rollBack() do catch morre
    // com "There is no active transaction" — fatal, e escondendo o erro real.
    if (strtoupper($row['league'] ?? 'ELITE') === 'ELITE') {
        require_once __DIR__ . '/../backend/waivers.php';
        ensureWaiverTables($pdo);
    }

    try {
        $pdo->beginTransaction();

        $league = strtoupper($row['league'] ?? 'ELITE');
        $validLeagues = ['ELITE','NEXT','RISE','ROOKIE'];
        if (!in_array($league, $validLeagues, true)) {
            $league = 'ELITE';
        }

        // Waiver 12h é exclusivo da ELITE. Nas demais ligas, a dispensa cai
        // direto no free agency (fluxo antigo).
        $toWaiver = ($league === 'ELITE');

        if ($toWaiver) {
            require_once __DIR__ . '/../backend/waivers.php';
            $stmtFull = $pdo->prepare('SELECT * FROM players WHERE id = ?');
            $stmtFull->execute([$playerId]);
            $fullPlayer = $stmtFull->fetch(PDO::FETCH_ASSOC) ?: $row;
            enterWaiver($pdo, $fullPlayer, $league);
        } else {
            $seasonInfo = resolveSeasonInfo($pdo, $league);
            $hasSeasonIdCol = playersColumnExists($pdo, 'free_agents', 'season_id');
            $hasSeasonYearCol = playersColumnExists($pdo, 'free_agents', 'season_year');

            $columns = ['name', 'age', 'position', 'secondary_position', 'overall', 'league', 'original_team_id', 'original_team_name'];
            $values = [
                $row['name'],
                $row['age'],
                $row['position'],
                $row['secondary_position'] ?? null,
                $row['ovr'],
                $league,
                $row['team_id'],
                trim(($row['city'] ?? '') . ' ' . ($row['team_name'] ?? '')) ?: null
            ];

            if ($hasSeasonIdCol) {
                $columns[] = 'season_id';
                $values[] = $seasonInfo['id'];
            }
            if ($hasSeasonYearCol) {
                $columns[] = 'season_year';
                $values[] = $seasonInfo['year'];
            }

            $placeholders = implode(', ', array_fill(0, count($columns), '?'));
            $stmtFA = $pdo->prepare('INSERT INTO free_agents (' . implode(', ', $columns) . ') VALUES (' . $placeholders . ')');
            $stmtFA->execute($values);
        }

        /* ANTES do snapshot, que é quem zera o `player_id` dos itens: sem o
           id não há como achar as trocas pendentes deste jogador.
           @see cancelarTradesPendentesDoJogador */
        $tradesCaidas = cancelarTradesPendentesDoJogador($pdo, (int)$playerId, (string)$row['name']);

        snapshotTradeItemsForPlayer($pdo, $row);
        $del = $pdo->prepare('DELETE FROM players WHERE id = ?');
        $del->execute([$playerId]);

        $stmtUpd = $pdo->prepare('UPDATE teams SET waivers_used = COALESCE(waivers_used, 0) + 1 WHERE id = ?');
        $stmtUpd->execute([$row['team_id']]);

        $pdo->commit();
    } catch (Exception $e) {
        // rollBack sem transação ativa vira fatal e mascara o erro de verdade.
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[players.php:dispensar] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        jsonResponse(500, ['error' => 'Erro ao dispensar jogador']);
    }

    marcarElencoAtualizado($pdo, (int)$row['team_id']);
    $newCap = topOvrCap($pdo, (int)$row['team_id']);
    $waiversRemaining = max(0, $maxWaivers - ($row['waivers_used'] + 1));

    /* Quem dispensa precisa saber que derrubou troca junto. Calar isso é o
       que deixaria o GM descobrir pelo outro lado, quando o adversário
       perguntasse por que a proposta sumiu.
       @see cancelarTradesPendentesDoJogador */
    $tradesCaidas = $tradesCaidas ?? ['simples' => 0, 'multiplas' => 0];
    $caiu = (int)($tradesCaidas['simples'] ?? 0) + (int)($tradesCaidas['multiplas'] ?? 0);
    $avisoTrades = $caiu > 0
        ? ' ' . ($caiu === 1 ? 'Uma troca pendente que o oferecia foi cancelada.'
                             : $caiu . ' trocas pendentes que o ofereciam foram canceladas.')
        : '';

    jsonResponse(200, [
        'message' => (($league === 'ELITE')
            ? ($row['name'] . ' foi para as Dispensas (waiver) — 12h para os times darem lance antes de virar free agent.')
            : 'Jogador dispensado e enviado para a Free Agency.') . $avisoTrades,
        'cap_top8' => $newCap,
        'waivers_remaining' => $waiversRemaining,
        'trades_canceladas' => $caiu
    ]);
}

jsonResponse(405, ['error' => 'Method not allowed']);
