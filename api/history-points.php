<?php
/**
 * API para Histórico e Pontos de Temporada
 * 
 * Endpoints:
 * - get_history: Busca histórico de todas as temporadas
 * - save_history: Salva histórico (Campeão, Vice, MVP, DPOY, MIP, 6º Homem, ROY)
 * - get_teams_for_points: Lista times por liga para registro de pontos
 * - save_season_points: Salva pontos dos times na temporada
 * - get_ranking: Busca ranking (soma de pontos)
 */

// Garantir que erros sejam retornados como JSON
set_error_handler(function($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

set_exception_handler(function($e) {
    error_log('[api/history-points.php] ' . $e->getMessage() . ' em ' . $e->getFile() . ':' . $e->getLine());
    header('Content-Type: application/json');
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Erro interno do servidor.']);
    exit;
});

require_once __DIR__ . '/../backend/config.php';
require_once __DIR__ . '/../backend/db.php';
require_once __DIR__ . '/../backend/auth.php';
require_once __DIR__ . '/../backend/helpers.php';

header('Content-Type: application/json');

$action = $_REQUEST['action'] ?? '';
$rawInput = file_get_contents('php://input');
$jsonPayload = null;
if ($rawInput !== '') {
    $jsonPayload = json_decode($rawInput, true);
}
if (!$action && is_array($jsonPayload) && isset($jsonPayload['action'])) {
    $action = $jsonPayload['action'];
}

// Obter usuário atual
$pdo = db();
$user = getUserSession();

// Toda a API exige usuário autenticado (nenhuma action aqui é destinada a acesso anônimo)
if (!$user) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Não autorizado. Faça login para continuar.']);
    exit;
}

// Verificar se é admin para ações protegidas
$adminActions = ['save_history', 'delete_history', 'save_season_points', 'save_ranking_totals', 'edit_season_points', 'delete_season_points', 'save_sprint_total'];
if (in_array($action, $adminActions)) {
    if (!hasAdminAccess($pdo, (int)$user['id'])) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Acesso negado. Apenas administradores podem realizar esta ação.']);
        exit;
    }
}

// Verificar se as tabelas existem
// Garantir colunas ROY na tabela season_history (para compatibilidade)
function ensureSeasonHistoryRoyColumns(PDO $pdo): void {
    // roy_player
    $stmt = $pdo->prepare("SHOW COLUMNS FROM season_history LIKE 'roy_player'");
    $stmt->execute();
    if (!$stmt->fetch()) {
        $pdo->exec("ALTER TABLE season_history ADD COLUMN roy_player VARCHAR(100) NULL AFTER sixth_man_team_id");
    }
    // roy_team_id
    $stmt2 = $pdo->prepare("SHOW COLUMNS FROM season_history LIKE 'roy_team_id'");
    $stmt2->execute();
    if (!$stmt2->fetch()) {
        $pdo->exec("ALTER TABLE season_history ADD COLUMN roy_team_id INT NULL AFTER roy_player");
    }
}
function teamColumnExists(PDO $pdo, string $column): bool {
    $stmt = $pdo->prepare("SHOW COLUMNS FROM teams LIKE ?");
    $stmt->execute([$column]);
    return (bool) $stmt->fetch();
}
function checkTablesExist($pdo) {
    $stmt = $pdo->query("SHOW TABLES LIKE 'season_history'");
    if ($stmt->rowCount() == 0) {
        return false;
    }
    $stmt = $pdo->query("SHOW TABLES LIKE 'team_season_points'");
    if ($stmt->rowCount() == 0) {
        return false;
    }
    return true;
}

// Recalcula os títulos em hall_of_fame com base em season_history para uma liga
function syncHallOfFame(PDO $pdo, string $league): void {
    $stmtTbl = $pdo->query("SHOW TABLES LIKE 'hall_of_fame'");
    if (!$stmtTbl || $stmtTbl->rowCount() === 0) return;

    $stmtCounts = $pdo->prepare("
        SELECT sh.champion_team_id,
               COUNT(*) AS total,
               CONCAT(t.city, ' ', t.name) AS team_name,
               u.name AS gm_name
        FROM season_history sh
        LEFT JOIN teams t ON sh.champion_team_id = t.id
        LEFT JOIN users u ON t.user_id = u.id
        WHERE sh.league = ? AND sh.champion_team_id IS NOT NULL
        GROUP BY sh.champion_team_id
    ");
    $stmtCounts->execute([$league]);
    $counts = $stmtCounts->fetchAll(PDO::FETCH_ASSOC);

    $championIds = array_column($counts, 'champion_team_id');

    if (!empty($championIds)) {
        $placeholders = implode(',', array_fill(0, count($championIds), '?'));
        $pdo->prepare("UPDATE hall_of_fame SET titles = 0 WHERE league = ? AND (team_id NOT IN ({$placeholders}) OR team_id IS NULL)")
            ->execute(array_merge([$league], $championIds));
    } else {
        $pdo->prepare("UPDATE hall_of_fame SET titles = 0 WHERE league = ?")
            ->execute([$league]);
    }

    $stmtCheck  = $pdo->prepare("SELECT id FROM hall_of_fame WHERE team_id = ? AND league = ? LIMIT 1");
    $stmtUpdate = $pdo->prepare("UPDATE hall_of_fame SET titles = ?, team_name = ?, gm_name = ? WHERE team_id = ? AND league = ?");
    $stmtInsert = $pdo->prepare("INSERT INTO hall_of_fame (team_id, league, titles, team_name, gm_name, is_active) VALUES (?, ?, ?, ?, ?, 1)");

    foreach ($counts as $row) {
        $teamId = $row['champion_team_id'];
        $total  = (int)$row['total'];
        $stmtCheck->execute([$teamId, $league]);
        if ($stmtCheck->fetch()) {
            $stmtUpdate->execute([$total, $row['team_name'], $row['gm_name'], $teamId, $league]);
        } else {
            $stmtInsert->execute([$teamId, $league, $total, $row['team_name'], $row['gm_name']]);
        }
    }
}

// Garante que a coluna teams.ranking_points exista para sobrescrita manual do ranking
function ensureRankingPointsColumn(PDO $pdo): void {
    $stmt = $pdo->prepare("SHOW COLUMNS FROM teams LIKE 'ranking_points'");
    $stmt->execute();
    if (!$stmt->fetch()) {
        $pdo->exec("ALTER TABLE teams ADD COLUMN ranking_points INT NOT NULL DEFAULT 0 AFTER name");
    }
}
// Garante que a coluna teams.ranking_titles exista para sobrescrita manual de títulos
function ensureRankingTitlesColumn(PDO $pdo): void {
    $stmt = $pdo->prepare("SHOW COLUMNS FROM teams LIKE 'ranking_titles'");
    $stmt->execute();
    if (!$stmt->fetch()) {
        $pdo->exec("ALTER TABLE teams ADD COLUMN ranking_titles INT NOT NULL DEFAULT 0 AFTER ranking_points");
    }
}

// Garante que a tabela de log de pontos de temporada existe
function ensureSeasonPointsLogTable(PDO $pdo): void {
    $stmt = $pdo->query("SHOW TABLES LIKE 'season_points_log'");
    if ($stmt && $stmt->rowCount() > 0) return;
    $pdo->exec("CREATE TABLE season_points_log (
        id           INT AUTO_INCREMENT PRIMARY KEY,
        season_id    INT NOT NULL,
        league       VARCHAR(20) NOT NULL,
        sprint_number INT NOT NULL DEFAULT 1,
        season_number INT NOT NULL DEFAULT 1,
        team_id      INT NOT NULL,
        team_name    VARCHAR(255) NOT NULL DEFAULT '',
        points_old   INT NOT NULL DEFAULT 0,
        points_new   INT NOT NULL DEFAULT 0,
        delta        INT NOT NULL DEFAULT 0,
        created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_spl_team    (team_id),
        INDEX idx_spl_league  (league),
        INDEX idx_spl_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function ensureSeasonPointsBreakdownColumns(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    foreach (['points_regular', 'points_playoffs', 'points_prizes'] as $col) {
        try {
            $stmt = $pdo->prepare("SHOW COLUMNS FROM team_season_points LIKE ?");
            $stmt->execute([$col]);
            if (!$stmt->fetch()) {
                $pdo->exec("ALTER TABLE team_season_points ADD COLUMN {$col} INT NOT NULL DEFAULT 0");
            }
        } catch (PDOException $e) {}
    }
}

try {
    // Verificar tabelas para ações que precisam delas
    $tableActions = ['get_history', 'save_history', 'delete_history', 'get_ranking', 'save_season_points', 'get_season_points', 'get_teams_for_points', 'edit_season_points', 'delete_season_points'];
    if (in_array($action, $tableActions) && !checkTablesExist($pdo)) {
        echo json_encode([
            'success' => false, 
            'error' => 'Tabelas não encontradas. Execute a migração acessando: /migrate-history-points.php'
        ]);
        exit;
    }

    switch ($action) {
        
        // =====================================================
        // HISTÓRICO
        // =====================================================
        
        case 'get_history':
            $league = $_REQUEST['league'] ?? null;
            
            // Verificar se coluna roy_player existe
            $stmtRoy = $pdo->query("SHOW COLUMNS FROM season_history LIKE 'roy_player'");
            $hasRoy = $stmtRoy->rowCount() > 0;
            
            $royFields = $hasRoy ? ",
                        sh.roy_player,
                        sh.roy_team_id,
                        CONCAT(troy.city, ' ', troy.name) as roy_team_name" : ",
                        NULL as roy_player,
                        NULL as roy_team_id,
                        NULL as roy_team_name";
            
            $royJoin = $hasRoy ? "LEFT JOIN teams troy ON sh.roy_team_id = troy.id" : "";

            // Verificar coluna nba_cup_team_id
            $stmtNbaCup = $pdo->query("SHOW COLUMNS FROM season_history LIKE 'nba_cup_team_id'");
            $hasNbaCup  = $stmtNbaCup->rowCount() > 0;
            $nbaCupFields = $hasNbaCup ? ",
                        sh.nba_cup_team_id,
                        CONCAT(tnc.city, ' ', tnc.name) as nba_cup_team_name" : ",
                        NULL as nba_cup_team_id,
                        NULL as nba_cup_team_name";
            $nbaCupJoin = $hasNbaCup ? "LEFT JOIN teams tnc ON sh.nba_cup_team_id = tnc.id" : "";

            $sql = "SELECT
                        sh.id,
                        sh.season_id,
                        sh.league,
                        sh.sprint_number,
                        sh.season_number,
                        COALESCE(sh.year, s.year) as year,
                        sh.champion_team_id,
                        CONCAT(tc.city, ' ', tc.name) as champion_name,
                        sh.runner_up_team_id,
                        CONCAT(tr.city, ' ', tr.name) as runner_up_name,
                        sh.mvp_player,
                        sh.mvp_team_id,
                        CONCAT(tm.city, ' ', tm.name) as mvp_team_name,
                        sh.dpoy_player,
                        sh.dpoy_team_id,
                        CONCAT(td.city, ' ', td.name) as dpoy_team_name,
                        sh.mip_player,
                        sh.mip_team_id,
                        CONCAT(ti.city, ' ', ti.name) as mip_team_name,
                        sh.sixth_man_player,
                        sh.sixth_man_team_id,
                        CONCAT(ts.city, ' ', ts.name) as sixth_man_team_name
                        {$royFields}
                        {$nbaCupFields},
                        sh.created_at,
                        CASE WHEN s.draft_order_snapshot IS NOT NULL THEN 1 ELSE 0 END as has_draft_history
                    FROM season_history sh
                    LEFT JOIN seasons s ON sh.season_id = s.id
                    LEFT JOIN teams tc ON sh.champion_team_id = tc.id
                    LEFT JOIN teams tr ON sh.runner_up_team_id = tr.id
                    LEFT JOIN teams tm ON sh.mvp_team_id = tm.id
                    LEFT JOIN teams td ON sh.dpoy_team_id = td.id
                    LEFT JOIN teams ti ON sh.mip_team_id = ti.id
                    LEFT JOIN teams ts ON sh.sixth_man_team_id = ts.id
                    {$royJoin}
                    {$nbaCupJoin}";
            
            $params = [];
            if ($league) {
                // Só a edição atual: season_history guarda todas as sprints, e
                // sem o filtro a página listava campeões de ciclos encerrados
                // misturados com o atual.
                $idsSprint = seasonIdsDaSprintAtual($pdo, $league);
                $ph = implode(',', array_fill(0, count($idsSprint), '?'));
                $sql .= " WHERE sh.league = ? AND sh.season_id IN ({$ph})";
                $params[] = $league;
                $params = array_merge($params, $idsSprint);
            }

            $sql .= " ORDER BY sh.league, sh.year DESC, sh.sprint_number DESC, sh.season_number DESC";
            
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $history = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Prêmios estendidos (Finals MVP, All-NBA 1º/2º/3º, All-Defensive
            // 1º/2º) vivem em season_awards, cadastrados em Admin > Prêmios
            // Estendidos. Vêm junto para a página mostrar os times completos.
            $seasonIds = array_values(array_filter(array_map(
                fn($r) => (int)($r['season_id'] ?? 0),
                $history
            )));
            $extPorTemporada = [];
            if ($seasonIds) {
                try {
                    $tipos = ['finals_mvp', 'all_nba_1', 'all_nba_2', 'all_nba_3', 'all_def_1', 'all_def_2'];
                    $phS = implode(',', array_fill(0, count($seasonIds), '?'));
                    $phT = implode(',', array_fill(0, count($tipos), '?'));
                    $stmtExt = $pdo->prepare("
                        SELECT sa.season_id, sa.award_type, sa.player_name,
                               CONCAT(t.city, ' ', t.name) AS team_name
                        FROM season_awards sa
                        LEFT JOIN teams t ON t.id = sa.team_id
                        WHERE sa.season_id IN ({$phS}) AND sa.award_type IN ({$phT})
                        ORDER BY sa.id
                    ");
                    $stmtExt->execute(array_merge($seasonIds, $tipos));
                    foreach ($stmtExt->fetchAll(PDO::FETCH_ASSOC) as $a) {
                        $extPorTemporada[(int)$a['season_id']][$a['award_type']][] = [
                            'player_name' => $a['player_name'],
                            'team_name'   => $a['team_name'],
                        ];
                    }
                } catch (Throwable $e) {
                    error_log('[get_history] premios estendidos: ' . $e->getMessage());
                }
            }

            // Agrupar por liga
            $grouped = [];
            foreach ($history as $row) {
                $row['extended_awards'] = $extPorTemporada[(int)($row['season_id'] ?? 0)] ?? [];
                $grouped[$row['league']][] = $row;
            }

            echo json_encode(['success' => true, 'history' => $grouped]);
            break;
            
        case 'save_history':
            // Admin já verificado no início
            
            $data = is_array($jsonPayload) ? $jsonPayload : null;
            
            $seasonId = $data['season_id'] ?? null;
            
            if (!$seasonId) {
                throw new Exception('ID da temporada é obrigatório');
            }
            
            // Buscar dados da temporada com sprint
            $stmt = $pdo->prepare("
                SELECT s.*, sp.sprint_number 
                FROM seasons s 
                LEFT JOIN sprints sp ON s.sprint_id = sp.id 
                WHERE s.id = ?
            ");
            $stmt->execute([$seasonId]);
            $season = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$season) {
                throw new Exception('Temporada não encontrada');
            }
            
            // Verificar se já existe histórico para esta temporada
            $stmt = $pdo->prepare("SELECT id FROM season_history WHERE season_id = ?");
            $stmt->execute([$seasonId]);
            $existing = $stmt->fetch();
            
            // Garantir colunas ROY (para projetos que ainda não possuem)
            ensureSeasonHistoryRoyColumns($pdo);

            $historyData = [
                'season_id' => $seasonId,
                'league' => $data['league'],
                'sprint_number' => $season['sprint_number'] ?? 1,
                'season_number' => $season['season_number'] ?? 1,
                'year' => $season['year'] ?? date('Y'),
                'champion_team_id' => $data['champion_team_id'] ?: null,
                'runner_up_team_id' => $data['runner_up_team_id'] ?: null,
                'mvp_player' => $data['mvp_player'] ?: null,
                'mvp_team_id' => $data['mvp_team_id'] ?: null,
                'dpoy_player' => $data['dpoy_player'] ?: null,
                'dpoy_team_id' => $data['dpoy_team_id'] ?: null,
                'mip_player' => $data['mip_player'] ?: null,
                'mip_team_id' => $data['mip_team_id'] ?: null,
                'sixth_man_player' => $data['sixth_man_player'] ?: null,
                'sixth_man_team_id' => $data['sixth_man_team_id'] ?: null,
                'roy_player' => $data['roy_player'] ?: null,
                'roy_team_id' => $data['roy_team_id'] ?: null
            ];
            
            if ($existing) {
                // Atualizar
                $sql = "UPDATE season_history SET 
                            league = :league,
                            sprint_number = :sprint_number,
                            season_number = :season_number,
                            year = :year,
                            champion_team_id = :champion_team_id,
                            runner_up_team_id = :runner_up_team_id,
                            mvp_player = :mvp_player,
                            mvp_team_id = :mvp_team_id,
                            dpoy_player = :dpoy_player,
                            dpoy_team_id = :dpoy_team_id,
                            mip_player = :mip_player,
                            mip_team_id = :mip_team_id,
                            sixth_man_player = :sixth_man_player,
                            sixth_man_team_id = :sixth_man_team_id,
                            roy_player = :roy_player,
                            roy_team_id = :roy_team_id
                        WHERE season_id = :season_id";
            } else {
                // Inserir
                $sql = "INSERT INTO season_history 
                            (season_id, league, sprint_number, season_number, year, 
                             champion_team_id, runner_up_team_id, 
                             mvp_player, mvp_team_id, 
                             dpoy_player, dpoy_team_id, 
                             mip_player, mip_team_id, 
                             sixth_man_player, sixth_man_team_id,
                             roy_player, roy_team_id)
                        VALUES 
                            (:season_id, :league, :sprint_number, :season_number, :year,
                             :champion_team_id, :runner_up_team_id,
                             :mvp_player, :mvp_team_id,
                             :dpoy_player, :dpoy_team_id,
                             :mip_player, :mip_team_id,
                             :sixth_man_player, :sixth_man_team_id,
                             :roy_player, :roy_team_id)";
            }
            
            $stmt = $pdo->prepare($sql);
            $stmt->execute($historyData);

            if (!empty($historyData['league'])) {
                syncHallOfFame($pdo, $historyData['league']);
            }

            echo json_encode(['success' => true, 'message' => 'Histórico salvo com sucesso']);
            break;
            
        case 'delete_history':
            // Admin já verificado no início

            $seasonId = $_REQUEST['season_id'] ?? null;

            if (!$seasonId) {
                throw new Exception('ID da temporada é obrigatório');
            }

            // Captura a liga antes de deletar para poder sincronizar depois
            $stmtLeague = $pdo->prepare("SELECT league FROM season_history WHERE season_id = ? LIMIT 1");
            $stmtLeague->execute([$seasonId]);
            $deletedLeague = $stmtLeague->fetchColumn();

            $stmt = $pdo->prepare("DELETE FROM season_history WHERE season_id = ?");
            $stmt->execute([$seasonId]);

            if ($deletedLeague) {
                syncHallOfFame($pdo, $deletedLeague);
            }

            echo json_encode(['success' => true, 'message' => 'Histórico excluído com sucesso']);
            break;
            
        // =====================================================
        // PONTOS
        // =====================================================
        
        case 'get_teams_for_points':
            $seasonId = $_REQUEST['season_id'] ?? null;
            $league = $_REQUEST['league'] ?? null;
            
            if (!$league) {
                throw new Exception('Liga é obrigatória');
            }
            
            // Buscar times da liga
            $stmt = $pdo->prepare("
                SELECT 
                    t.id,
                    CONCAT(t.city, ' ', t.name) as team_name,
                    t.league,
                    COALESCE(tsp.points, 0) as current_points
                FROM teams t
                LEFT JOIN team_season_points tsp ON t.id = tsp.team_id AND tsp.season_id = ?
                WHERE t.league = ?
                ORDER BY t.name, t.city
            ");
            $stmt->execute([$seasonId, $league]);
            $teams = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Verificar lock via season_points_lock (novo) com fallback para team_season_points (legado)
            $lockedAt = null;
            $pointsLocked = false;
            $stmtLockTbl = $pdo->query("SHOW TABLES LIKE 'season_points_lock'");
            if ($stmtLockTbl && $stmtLockTbl->rowCount() > 0) {
                $stmtLockCheck = $pdo->prepare("SELECT locked_at FROM season_points_lock WHERE season_id = ? AND league = ? LIMIT 1");
                $stmtLockCheck->execute([$seasonId, $league]);
                $lockRow = $stmtLockCheck->fetch(PDO::FETCH_ASSOC);
                if ($lockRow) { $lockedAt = $lockRow['locked_at']; $pointsLocked = true; }
            }
            if (!$pointsLocked) {
                $stmtLockFallback = $pdo->prepare("SELECT MIN(created_at) AS locked_at FROM team_season_points WHERE season_id = ? AND league = ?");
                $stmtLockFallback->execute([$seasonId, $league]);
                $lockRow = $stmtLockFallback->fetch(PDO::FETCH_ASSOC);
                if (!empty($lockRow['locked_at'])) { $lockedAt = $lockRow['locked_at']; $pointsLocked = true; }
            }

            echo json_encode([
                'success' => true,
                'teams' => $teams,
                'points_locked' => $pointsLocked,
                'points_locked_at' => $lockedAt
            ]);
            break;
            
        case 'save_season_points':
            // Admin já verificado no início

            $data = is_array($jsonPayload) ? $jsonPayload : null;

            $seasonId = $data['season_id'] ?? null;
            $league = $data['league'] ?? null;
            $teamPoints = $data['team_points'] ?? [];

            if (!$seasonId || !$league) {
                throw new Exception('ID da temporada e liga são obrigatórios');
            }

            // ── Lock atômico anti-duplo-clique / race-condition ───────────────────
            // Garante coluna de lock na tabela seasons (migração segura)
            try { $pdo->exec("ALTER TABLE seasons ADD COLUMN IF NOT EXISTS points_locked_at TIMESTAMP NULL DEFAULT NULL"); } catch (Exception $e) {}
            // Coluna de lock por liga (chave composta season_id + liga)
            try { $pdo->exec("ALTER TABLE seasons ADD COLUMN IF NOT EXISTS points_locked_league VARCHAR(20) NULL DEFAULT NULL"); } catch (Exception $e) {}

            // Verificar se já há lock para esta liga nesta temporada via tabela dedicada
            $stmtTbl = $pdo->query("SHOW TABLES LIKE 'season_points_lock'");
            if (!$stmtTbl || $stmtTbl->rowCount() === 0) {
                $pdo->exec("CREATE TABLE season_points_lock (
                    id         INT AUTO_INCREMENT PRIMARY KEY,
                    season_id  INT NOT NULL,
                    league     VARCHAR(20) NOT NULL,
                    locked_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    locked_by  INT NULL,
                    UNIQUE KEY uq_season_league (season_id, league)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            }

            // Tentativa de inserção atômica — falha silenciosamente se já existe (UNIQUE)
            $lockInsert = $pdo->prepare("INSERT IGNORE INTO season_points_lock (season_id, league, locked_by) VALUES (?, ?, ?)");
            $lockInsert->execute([$seasonId, $league, $user['id'] ?? null]);
            if ($lockInsert->rowCount() === 0) {
                // Outro processo/admin já registrou — busca data para mensagem
                $stmtLockedRow = $pdo->prepare("SELECT locked_at FROM season_points_lock WHERE season_id = ? AND league = ? LIMIT 1");
                $stmtLockedRow->execute([$seasonId, $league]);
                $lockedRow = $stmtLockedRow->fetch(PDO::FETCH_ASSOC);
                $lockedAtStr = $lockedRow ? date('d/m/Y H:i', strtotime($lockedRow['locked_at'])) : '';
                echo json_encode([
                    'success'        => false,
                    'already_locked' => true,
                    'error'          => 'Pontos desta temporada já foram definidos' . ($lockedAtStr ? " em {$lockedAtStr}" : '') . '. Não é permitido registrar novamente.',
                ]);
                exit;
            }
            // ── Fim do lock atômico ───────────────────────────────────────────────

            // Buscar dados da temporada com sprint
            $stmt = $pdo->prepare("
                SELECT s.*, sp.sprint_number
                FROM seasons s
                LEFT JOIN sprints sp ON s.sprint_id = sp.id
                WHERE s.id = ?
            ");
            $stmt->execute([$seasonId]);
            $season = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$season) {
                throw new Exception('Temporada não encontrada');
            }

            $sprintNumber = $season['sprint_number'] ?? 1;
            $seasonNumber = $season['season_number'] ?? 1;

            ensureSeasonPointsLogTable($pdo);
            ensureSeasonPointsBreakdownColumns($pdo);
            // Séries de playoff. O schema — e a migração da tabela antiga —
            // mora em backend/playoff_series.php. Aqui havia uma SEGUNDA
            // criação, com colunas diferentes, e duas criações concorrentes
            // foi o que fez uma das versões nunca encher.
            // DDL fora da transação (CREATE TABLE causa commit implícito no MySQL).
            require_once dirname(__DIR__) . '/backend/playoff_series.php';
            ensurePlayoffSeriesTable($pdo);

            $pdo->beginTransaction();

            try {

                foreach ($teamPoints as $tp) {
                    $teamId = $tp['team_id'];
                    $points = intval($tp['points']);

                    // Evita corrida em cliques/requisições duplicadas para o mesmo time
                    // dentro da mesma liga/temporada, serializando a atualização por team_id.
                    $stmtTeamLock = $pdo->prepare("SELECT id FROM teams WHERE id = ? FOR UPDATE");
                    $stmtTeamLock->execute([$teamId]);

                    $prevPoints = 0;
                    $stmtPrev = $pdo->prepare("SELECT points FROM team_season_points WHERE team_id = ? AND season_id = ? LIMIT 1 FOR UPDATE");
                    $stmtPrev->execute([$teamId, $seasonId]);
                    $prevRow = $stmtPrev->fetch(PDO::FETCH_ASSOC);
                    if ($prevRow) {
                        $prevPoints = (int) $prevRow['points'];
                    }
                    
                    // Buscar nome do time
                    $stmt = $pdo->prepare("SELECT CONCAT(city, ' ', name) as team_name FROM teams WHERE id = ?");
                    $stmt->execute([$teamId]);
                    $team = $stmt->fetch();
                    $teamName = $team ? $team['team_name'] : 'Time Desconhecido';
                    
                    // Inserir ou atualizar pontos
                    $ptsRegular  = (int)($tp['points_regular']  ?? 0);
                    $ptsPlayoffs = (int)($tp['points_playoffs'] ?? 0);
                    $ptsPrizes   = (int)($tp['points_prizes']   ?? 0);
                    $stmt = $pdo->prepare("
                        INSERT INTO team_season_points
                            (team_id, team_name, league, season_id, sprint_number, season_number, points, points_regular, points_playoffs, points_prizes)
                        VALUES
                            (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                        ON DUPLICATE KEY UPDATE
                            points = VALUES(points),
                            points_regular = VALUES(points_regular),
                            points_playoffs = VALUES(points_playoffs),
                            points_prizes = VALUES(points_prizes),
                            team_name = VALUES(team_name),
                            updated_at = NOW()
                    ");
                    $stmt->execute([
                        $teamId,
                        $teamName,
                        $league,
                        $seasonId,
                        $sprintNumber,
                        $seasonNumber,
                        $points,
                        $ptsRegular,
                        $ptsPlayoffs,
                        $ptsPrizes
                    ]);

                    $delta = $points - $prevPoints;
                    if ($delta !== 0 && teamColumnExists($pdo, 'ranking_points')) {
                        $stmtUpdate = $pdo->prepare("
                            UPDATE teams
                            SET ranking_points = COALESCE(ranking_points, 0) + ?
                            WHERE id = ?
                        ");
                        $stmtUpdate->execute([$delta, $teamId]);
                    }

                    // Registra no log de pontos para rastreabilidade
                    $stmtLog = $pdo->prepare("
                        INSERT INTO season_points_log
                            (season_id, league, sprint_number, season_number, team_id, team_name, points_old, points_new, delta)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ");
                    $stmtLog->execute([
                        $seasonId, $league, $sprintNumber, $seasonNumber,
                        $teamId, $teamName, $prevPoints, $points, $delta
                    ]);
                }

                // Séries de playoff (opcional): quantos jogos foi cada série de cada time.
                $series = $data['series'] ?? [];
                if (is_array($series)) {
                    // A tela marca o VENCEDOR e em quantos jogos. O perdedor é o
                    // time que ficou sem marca — e quem sabe quem é ele já está
                    // no banco: playoff_matches guarda os dois lados de cada
                    // confronto. Um time joga UMA série por fase, então
                    // (temporada, time, fase) identifica o confronto sem
                    // ambiguidade: 556 combinações nos dados, zero repetidas.
                    //
                    // Antes isto gravava (season_id, team_id, round, games) — um
                    // registro por time, sem adversário e sem vencedor. Com ele
                    // não dava pra dizer 4-0 de quem, nem quem enfrentou quem, e
                    // era o que deixava as estatísticas de série sem dado.
                    $faseSql = ['r1' => 'first_round', 'r2' => 'semifinals',
                                'cf' => 'conference_finals', 'fin' => 'finals'];
                    $stConfronto = $pdo->prepare("
                        SELECT team1_id, team2_id, conference
                        FROM playoff_matches
                        WHERE season_id = ? AND round = ? AND ? IN (team1_id, team2_id)
                        LIMIT 1");

                    $paraSalvar = [];
                    foreach ($series as $sr) {
                        $tid   = (int)($sr['team_id'] ?? 0);
                        $round = (string)($sr['round'] ?? '');
                        $games = (int)($sr['games'] ?? 0);
                        if ($tid <= 0 || !isset($faseSql[$round])) continue;
                        // Sem o número de jogos a série entra com placar NULL
                        // (só o vencedor); número errado continua fora.
                        if ($games !== 0 && ($games < 4 || $games > 7)) continue;

                        $stConfronto->execute([$seasonId, $faseSql[$round], $tid]);
                        $m = $stConfronto->fetch(PDO::FETCH_ASSOC);
                        if (!$m) {
                            // Playoff ainda não montado nessa fase. Ignoro com
                            // rastro: inventar adversário é pior que faltar.
                            error_log("[series] sem confronto pra time {$tid} na fase {$round} da temporada {$seasonId}");
                            continue;
                        }
                        $adversario = (int)$m['team1_id'] === $tid ? (int)$m['team2_id'] : (int)$m['team1_id'];

                        // As chaves são as que salvarPlayoffSeries() lê; 'fin' na
                        // tela é 'final' na tabela.
                        $paraSalvar[] = [
                            'fase'           => $round === 'fin' ? 'final' : $round,
                            'conferencia'    => $m['conference'] ?? null,
                            'team_a_id'      => $tid,
                            'team_b_id'      => $adversario,
                            'winner_team_id' => $tid,
                            'jogos'          => $games,
                        ];
                    }

                    if ($paraSalvar) salvarPlayoffSeries($pdo, (int)$seasonId, (string)$league, $paraSalvar);
                }

                $pdo->commit();
                echo json_encode(['success' => true, 'message' => 'Pontos salvos com sucesso']);
                
            } catch (Exception $e) {
                $pdo->rollBack();
                // Remove o lock para que possa tentar novamente em caso de erro inesperado
                try {
                    $pdo->prepare("DELETE FROM season_points_lock WHERE season_id = ? AND league = ?")->execute([$seasonId, $league]);
                } catch (Exception $ignored) {}
                throw $e;
            }
            break;

        case 'get_season_points':
            $seasonId = $_REQUEST['season_id'] ?? null;
            $league = $_REQUEST['league'] ?? null;
            
            $sql = "SELECT 
                        tsp.*,
                        CONCAT(t.city, ' ', t.name) as team_name_current
                    FROM team_season_points tsp
                    JOIN teams t ON tsp.team_id = t.id";
            
            $params = [];
            $where = [];
            
            if ($seasonId) {
                $where[] = "tsp.season_id = ?";
                $params[] = $seasonId;
            }
            if ($league) {
                $where[] = "tsp.league = ?";
                $params[] = $league;
            }
            
            if ($where) {
                $sql .= " WHERE " . implode(" AND ", $where);
            }
            
            $sql .= " ORDER BY tsp.league, tsp.points DESC";
            
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $points = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            echo json_encode(['success' => true, 'points' => $points]);
            break;

        case 'get_points_history':
            $league = $_REQUEST['league'] ?? null;
            if (!$league) throw new Exception('Liga é obrigatória');

            ensureSeasonPointsBreakdownColumns($pdo);
            $stmt = $pdo->prepare("
                SELECT
                    tsp.season_id,
                    tsp.sprint_number,
                    tsp.season_number,
                    tsp.league,
                    tsp.team_id,
                    COALESCE(NULLIF(CONCAT(t.city, ' ', t.name), ' '), tsp.team_name) AS team_name,
                    tsp.points,
                    COALESCE(tsp.points_regular,  0) AS points_regular,
                    COALESCE(tsp.points_playoffs, 0) AS points_playoffs,
                    COALESCE(tsp.points_prizes,   0) AS points_prizes,
                    s.year
                FROM team_season_points tsp
                LEFT JOIN teams t ON tsp.team_id = t.id
                LEFT JOIN seasons s ON tsp.season_id = s.id
                WHERE tsp.league = ? AND tsp.season_id IN (SELECT id FROM seasons WHERE sprint_id = (
                        SELECT id FROM sprints WHERE league = ? AND status = 'active' ORDER BY id DESC LIMIT 1))
                ORDER BY tsp.sprint_number DESC, tsp.season_number DESC, tsp.points DESC
            ");
            $stmt->execute([$league, $league]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $seasons = [];
            foreach ($rows as $row) {
                $key = $row['season_id'] ?? ($row['sprint_number'] . '_' . $row['season_number']);
                if (!isset($seasons[$key])) {
                    $seasons[$key] = [
                        'season_id'     => $row['season_id'],
                        'sprint_number' => (int)$row['sprint_number'],
                        'season_number' => (int)$row['season_number'],
                        'year'          => $row['year'] ?? null,
                        'teams'         => [],
                    ];
                }
                $seasons[$key]['teams'][] = [
                    'team_name'       => $row['team_name'],
                    'points'          => (int)$row['points'],
                    'points_regular'  => (int)$row['points_regular'],
                    'points_playoffs' => (int)$row['points_playoffs'],
                    'points_prizes'   => (int)$row['points_prizes'],
                ];
            }

            echo json_encode(['success' => true, 'seasons' => array_values($seasons)]);
            break;

        case 'get_league_seasons_overview':
            $league = $_REQUEST['league'] ?? null;
            if (!$league) { echo json_encode(['success'=>false,'error'=>'league required']); break; }

            /* SÓ A SPRINT EM ANDAMENTO.
               A liga recomeça a cada edição e as temporadas anteriores ficam
               no banco com a numeração que tinham. Sem este corte, o card
               listava a Temporada 1 de duas sprints diferentes lado a lado —
               e quem fosse corrigir a pontuação de uma podia mexer na outra.

               Com mais de uma edição marcada como ativa vale a de número
               maior, que é a que começou depois. */
            $stmtSprint = $pdo->prepare("SELECT id FROM sprints
                                          WHERE league = ? AND status = 'active'
                                       ORDER BY sprint_number DESC, id DESC LIMIT 1");
            $stmtSprint->execute([$league]);
            $sprintAtiva = $stmtSprint->fetchColumn();

            $stmtS = $pdo->prepare("
                SELECT s.id AS season_id, s.season_number, s.year, s.status,
                       sp.sprint_number, sp.start_year
                FROM seasons s
                LEFT JOIN sprints sp ON s.sprint_id = sp.id
                WHERE s.league = ? AND s.sprint_id = ?
                ORDER BY s.id ASC
            ");
            $stmtS->execute([$league, $sprintAtiva === false ? 0 : (int)$sprintAtiva]);
            $allSeasons = $stmtS->fetchAll(PDO::FETCH_ASSOC);

            $stmtReg = $pdo->prepare("SELECT DISTINCT season_id FROM team_season_points WHERE league = ?");
            $stmtReg->execute([$league]);
            $registeredIds = array_flip(array_column($stmtReg->fetchAll(PDO::FETCH_ASSOC), 'season_id'));

            /* ORDENA PELO NOME QUE APARECE NA TELA, não pela cidade.
               Era `ORDER BY t.city, t.name`, que dá quase no mesmo — até o time
               com a cidade em branco, que virava " Villanova Valleys", com o
               espaço na frente, e ia pro topo da lista. Quem procura o time no
               dropdown procura pelo texto que está vendo. */
            $stmtLT = $pdo->prepare("
                SELECT t.id AS team_id,
                       TRIM(CONCAT(COALESCE(t.city,''),' ',COALESCE(t.name,''))) AS team_name
                  FROM teams t WHERE t.league = ?
              ORDER BY team_name
            ");
            $stmtLT->execute([$league]);
            $leagueTeams = $stmtLT->fetchAll(PDO::FETCH_ASSOC);

            require_once dirname(__DIR__) . '/backend/pontos_parciais.php';
            $overview = [];
            foreach ($allSeasons as $row) {
                $sid  = (int)$row['season_id'];
                $isReg = isset($registeredIds[$sid]) || isset($registeredIds[(string)$sid]);
                $teams = [];
                if ($isReg) {
                    ensureSeasonPointsBreakdownColumns($pdo);
                    $stmtPts = $pdo->prepare("
                        SELECT tsp.team_id,
                               COALESCE(NULLIF(CONCAT(t.city,' ',t.name),' '), tsp.team_name) AS team_name,
                               tsp.points,
                               COALESCE(tsp.points_regular,  0) AS points_regular,
                               COALESCE(tsp.points_playoffs, 0) AS points_playoffs,
                               COALESCE(tsp.points_prizes,   0) AS points_prizes
                        FROM team_season_points tsp
                        LEFT JOIN teams t ON tsp.team_id = t.id
                        WHERE tsp.season_id = ? AND tsp.league = ?
                        ORDER BY tsp.points DESC
                    ");
                    $stmtPts->execute([$sid, $league]);
                    $teams = $stmtPts->fetchAll(PDO::FETCH_ASSOC);
                }
                $overview[] = [
                    'season_id'         => $sid,
                    'season_number'     => (int)($row['season_number'] ?? 0),
                    'sprint_number'     => (int)($row['sprint_number'] ?? 0),
                    'year'              => $row['year'] ?? $row['start_year'] ?? null,
                    'status'            => $row['status'] ?? null,
                    'points_registered' => $isReg,
                    // tem pontos, mas os playoffs ainda estão rolando
                    'parcial'           => $isReg && pontosParciaisEmAndamento($pdo, $sid),
                    'teams'             => $teams,
                ];
            }
            echo json_encode(['success' => true, 'seasons' => $overview, 'league_teams' => $leagueTeams]);
            break;

        case 'get_team_season_log':
            $teamId = (int)($_REQUEST['team_id'] ?? 0);
            if (!$teamId) { echo json_encode(['success'=>false,'error'=>'team_id required']); break; }

            $stmtTm = $pdo->prepare("SELECT league FROM teams WHERE id = ? LIMIT 1");
            $stmtTm->execute([$teamId]);
            $tmRow = $stmtTm->fetch(PDO::FETCH_ASSOC);
            $teamLeague = $tmRow['league'] ?? null;
            if (!$teamLeague) { echo json_encode(['success'=>false,'error'=>'time não encontrado']); break; }

            $stmtAS = $pdo->prepare("
                SELECT s.id AS season_id, s.season_number, s.year,
                       sp.sprint_number, sp.start_year
                FROM seasons s
                LEFT JOIN sprints sp ON s.sprint_id = sp.id
                WHERE s.league = ? AND s.sprint_id = (
                        SELECT id FROM sprints WHERE league = ? AND status = 'active' ORDER BY id DESC LIMIT 1)
                ORDER BY s.id ASC
            ");
            $stmtAS->execute([$teamLeague, $teamLeague]);
            $allSeasonsForTeam = $stmtAS->fetchAll(PDO::FETCH_ASSOC);

            ensureSeasonPointsBreakdownColumns($pdo);
            $stmtTP = $pdo->prepare("SELECT season_id, points, COALESCE(points_regular,0) AS points_regular, COALESCE(points_playoffs,0) AS points_playoffs, COALESCE(points_prizes,0) AS points_prizes FROM team_season_points WHERE team_id = ? AND league = ?");
            $stmtTP->execute([$teamId, $teamLeague]);
            $pointsMap = [];
            foreach ($stmtTP->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $pointsMap[(int)$r['season_id']] = [
                    'points'          => (int)$r['points'],
                    'points_regular'  => (int)$r['points_regular'],
                    'points_playoffs' => (int)$r['points_playoffs'],
                    'points_prizes'   => (int)$r['points_prizes'],
                ];
            }

            $log = [];
            foreach ($allSeasonsForTeam as $row) {
                $sid = (int)$row['season_id'];
                $log[] = [
                    'season_id'     => $sid,
                    'season_number' => (int)($row['season_number'] ?? 0),
                    'sprint_number' => (int)($row['sprint_number'] ?? 0),
                    'year'          => $row['year'] ?? $row['start_year'] ?? null,
                    'points'          => $pointsMap[$sid]['points'] ?? 0,
                    'points_regular'  => $pointsMap[$sid]['points_regular'] ?? 0,
                    'points_playoffs' => $pointsMap[$sid]['points_playoffs'] ?? 0,
                    'points_prizes'   => $pointsMap[$sid]['points_prizes'] ?? 0,
                ];
            }
            echo json_encode(['success' => true, 'seasons' => $log]);
            break;

        /* O TOTAL DA SPRINT, EDITADO DIRETO.
           A classificação das ligas de bloco é a soma das temporadas, e era só
           isso que dava pra editar — uma a uma. Mas quem abre o editor quer
           acertar o número que está vendo, não procurar em qual temporada ele
           nasceu. Aqui o admin digita o total e o servidor acomoda a diferença
           nas temporadas, da mais recente pra trás.

           DA MAIS RECENTE PRA TRÁS porque é onde o acerto incomoda menos: as
           sprints antigas já estão fechadas e premiadas, e mexer nelas mudaria
           um campeão decidido. Descendo, nada fica negativo — o que não cabe
           numa temporada desce pra anterior, e zerar o total zera todas. */
        case 'save_sprint_total': {
            $data   = is_array($jsonPayload) ? $jsonPayload : null;
            $league = strtoupper(trim((string)($data['league'] ?? '')));
            $alvos  = $data['team_points'] ?? [];
            if (!in_array($league, ['ELITE','NEXT','RISE','ROOKIE'], true)) throw new Exception('Liga inválida');

            require_once __DIR__ . '/../backend/ranking_ciclos.php';
            $pacote = cicloPontosPorTemporada($pdo, $league);
            $temporadas = $pacote['temporadas'] ?? [];
            if (!$temporadas) throw new Exception('Esta liga não tem temporadas na edição atual.');

            // Da mais recente pra mais antiga.
            $ordem = array_reverse(array_column($temporadas, 'season_id'));
            $porId = [];
            foreach ($temporadas as $t) $porId[$t['season_id']] = $t;

            $hasRankCol = teamColumnExists($pdo, 'ranking_points');
            $pdo->beginTransaction();
            try {
                $stNome  = $pdo->prepare("SELECT CONCAT(city,' ',name) AS n FROM teams WHERE id = ?");
                $stUp    = $pdo->prepare("
                    INSERT INTO team_season_points (team_id, team_name, league, season_id, sprint_number, season_number, points)
                    VALUES (?,?,?,?,?,?,?)
                    ON DUPLICATE KEY UPDATE points = VALUES(points), team_name = VALUES(team_name), updated_at = NOW()");
                $stRank  = $hasRankCol
                    ? $pdo->prepare("UPDATE teams SET ranking_points = GREATEST(0, ?) WHERE id = ?")
                    : null;

                $sprintNumero = 0;
                try {
                    $stSp = $pdo->prepare("SELECT sprint_number FROM sprints WHERE league = ? AND status = 'active' ORDER BY id DESC LIMIT 1");
                    $stSp->execute([$league]);
                    $sprintNumero = (int)($stSp->fetchColumn() ?: 0);
                } catch (Throwable $e) { /* fica 0 */ }

                foreach ($alvos as $tp) {
                    $teamId = (int)($tp['team_id'] ?? 0);
                    $novo   = max(0, (int)($tp['points'] ?? 0));
                    if ($teamId <= 0) continue;

                    $atualPorTemporada = [];
                    foreach ($ordem as $sid) $atualPorTemporada[$sid] = (int)($pacote['pontos'][$sid][$teamId] ?? 0);
                    $atual = array_sum($atualPorTemporada);
                    if ($atual === $novo) continue;

                    $falta = $novo - $atual;
                    if ($falta > 0) {
                        // Sobra vai inteira na temporada mais recente.
                        $atualPorTemporada[$ordem[0]] += $falta;
                    } else {
                        // Desconta descendo, sem deixar nenhuma negativa.
                        $tirar = -$falta;
                        foreach ($ordem as $sid) {
                            if ($tirar <= 0) break;
                            $corte = min($tirar, $atualPorTemporada[$sid]);
                            $atualPorTemporada[$sid] -= $corte;
                            $tirar -= $corte;
                        }
                    }

                    $stNome->execute([$teamId]);
                    $nome = (string)($stNome->fetchColumn() ?: '');
                    foreach ($atualPorTemporada as $sid => $pts) {
                        $stUp->execute([$teamId, $nome, $league, $sid, $sprintNumero,
                                        (int)($porId[$sid]['numero'] ?? 0), $pts]);
                    }
                    if ($stRank) $stRank->execute([$novo, $teamId]);
                }
                $pdo->commit();
                echo json_encode(['success' => true]);
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('[history-points] save_sprint_total: ' . $e->getMessage());
                echo json_encode(['success' => false, 'error' => 'Não foi possível salvar o total.']);
            }
            break;
        }

        case 'edit_season_points':
            // Admin bypasses season_points_lock to correct existing points
            $data = is_array($jsonPayload) ? $jsonPayload : null;
            $seasonId = (int)($data['season_id'] ?? 0);
            $league = $data['league'] ?? null;
            $teamPoints = $data['team_points'] ?? [];

            if (!$seasonId || !$league) {
                throw new Exception('ID da temporada e liga são obrigatórios');
            }

            $stmtSzn = $pdo->prepare("
                SELECT s.season_number, s.year,
                       COALESCE(sp.sprint_number, 1) AS sprint_number
                FROM seasons s
                LEFT JOIN sprints sp ON s.sprint_id = sp.id
                WHERE s.id = ?
            ");
            $stmtSzn->execute([$seasonId]);
            $season = $stmtSzn->fetch(PDO::FETCH_ASSOC);
            if (!$season) throw new Exception('Temporada não encontrada');

            $sprintNumber = (int)($season['sprint_number'] ?? 1);
            $seasonNumber = (int)($season['season_number'] ?? 1);

            ensureSeasonPointsBreakdownColumns($pdo);
            $pdo->beginTransaction();
            try {
                $stmtPrev   = $pdo->prepare("SELECT points FROM team_season_points WHERE team_id = ? AND season_id = ? LIMIT 1");
                $stmtName   = $pdo->prepare("SELECT CONCAT(city, ' ', name) AS team_name FROM teams WHERE id = ?");
                $stmtUpsert = $pdo->prepare("
                    INSERT INTO team_season_points (team_id, team_name, league, season_id, sprint_number, season_number, points, points_regular, points_playoffs, points_prizes)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE points = VALUES(points), points_regular = VALUES(points_regular), points_playoffs = VALUES(points_playoffs), points_prizes = VALUES(points_prizes), team_name = VALUES(team_name), updated_at = NOW()
                ");
                $hasRankCol = teamColumnExists($pdo, 'ranking_points');
                $stmtDelta  = $hasRankCol
                    ? $pdo->prepare("UPDATE teams SET ranking_points = GREATEST(0, COALESCE(ranking_points, 0) + ?) WHERE id = ?")
                    : null;

                foreach ($teamPoints as $tp) {
                    $teamId    = (int)($tp['team_id'] ?? 0);
                    $newPoints = (int)($tp['points'] ?? 0);
                    if ($teamId <= 0) continue;

                    $stmtPrev->execute([$teamId, $seasonId]);
                    $prevRow   = $stmtPrev->fetch(PDO::FETCH_ASSOC);
                    $prevPoints = (int)($prevRow['points'] ?? 0);

                    $stmtName->execute([$teamId]);
                    $nameRow  = $stmtName->fetch(PDO::FETCH_ASSOC);
                    $teamName = $nameRow['team_name'] ?? 'Time Desconhecido';

                    $ptsRegular  = (int)($tp['points_regular']  ?? 0);
                    $ptsPlayoffs = (int)($tp['points_playoffs'] ?? 0);
                    $ptsPrizes   = (int)($tp['points_prizes']   ?? 0);
                    $stmtUpsert->execute([$teamId, $teamName, $league, $seasonId, $sprintNumber, $seasonNumber, $newPoints, $ptsRegular, $ptsPlayoffs, $ptsPrizes]);

                    $delta = $newPoints - $prevPoints;
                    if ($delta !== 0 && $stmtDelta) {
                        $stmtDelta->execute([$delta, $teamId]);
                    }
                }
                $pdo->commit();
            } catch (Exception $e) {
                $pdo->rollBack();
                throw $e;
            }

            echo json_encode(['success' => true, 'message' => 'Pontos da temporada atualizados com sucesso']);
            break;

        case 'delete_season_points':
            // Admin zeroes a season's points, removes locks and adjusts ranking totals
            $data = is_array($jsonPayload) ? $jsonPayload : null;
            $seasonId = (int)($data['season_id'] ?? 0);
            $league = $data['league'] ?? null;

            if (!$seasonId || !$league) {
                throw new Exception('ID da temporada e liga são obrigatórios');
            }

            $pdo->beginTransaction();
            try {
                if (teamColumnExists($pdo, 'ranking_points')) {
                    $stmtCur = $pdo->prepare("SELECT team_id, points FROM team_season_points WHERE season_id = ? AND league = ?");
                    $stmtCur->execute([$seasonId, $league]);
                    $currentPoints = $stmtCur->fetchAll(PDO::FETCH_ASSOC);

                    $stmtSub = $pdo->prepare("UPDATE teams SET ranking_points = GREATEST(0, COALESCE(ranking_points, 0) - ?) WHERE id = ?");
                    foreach ($currentPoints as $cp) {
                        if ((int)$cp['points'] > 0) {
                            $stmtSub->execute([(int)$cp['points'], (int)$cp['team_id']]);
                        }
                    }
                }

                $pdo->prepare("DELETE FROM team_season_points WHERE season_id = ? AND league = ?")->execute([$seasonId, $league]);
                $pdo->commit();
            } catch (Exception $e) {
                $pdo->rollBack();
                throw $e;
            }

            // Remove locks outside transaction (DDL-safe)
            try {
                $stmtTbl = $pdo->query("SHOW TABLES LIKE 'season_points_lock'");
                if ($stmtTbl && $stmtTbl->rowCount() > 0) {
                    $pdo->prepare("DELETE FROM season_points_lock WHERE season_id = ? AND league = ?")->execute([$seasonId, $league]);
                }
            } catch (Exception $ignored) {}
            try {
                $stmtTbl = $pdo->query("SHOW TABLES LIKE 'playoff_finalize_lock'");
                if ($stmtTbl && $stmtTbl->rowCount() > 0) {
                    $pdo->prepare("DELETE FROM playoff_finalize_lock WHERE season_id = ? AND league = ?")->execute([$seasonId, $league]);
                }
            } catch (Exception $ignored) {}

            echo json_encode(['success' => true, 'message' => 'Pontos da temporada removidos e locks liberados com sucesso']);
            break;

        // =====================================================
        // RANKING
        // =====================================================

        // Congela a classificação atual da liga como o fim de uma edição.
        // Sem isto, ao zerar os pontos o ciclo inteiro se perdia.
        case 'save_ranking_snapshot': {
            if (!hasAdminAccess($pdo, (int)($user['id'] ?? 0))) {
                echo json_encode(['success' => false, 'error' => 'Apenas administradores']);
                break;
            }
            $lg = strtoupper(trim((string)($_REQUEST['league'] ?? '')));
            if (!in_array($lg, ['ELITE','NEXT','RISE','ROOKIE'], true)) {
                echo json_encode(['success' => false, 'error' => 'Liga inválida']);
                break;
            }
            $rotulo = trim((string)($_REQUEST['label'] ?? ''));
            // Mesma funcao usada no fim da edição, para o resultado ser igual.
            $n = congelarRankingDaSprint($pdo, $lg, $rotulo ?: 'Congelado manualmente');
            echo json_encode($n > 0
                ? ['success' => true, 'saved' => $n]
                : ['success' => false, 'error' => 'Nenhum time nesta liga ou falha ao congelar']);
            break;
        }

        // Sprints congeladas, para a tela poder mostrar o historico.
        case 'list_ranking_snapshots': {
            $lg = strtoupper(trim((string)($_REQUEST['league'] ?? '')));
            $st = $pdo->prepare("SELECT sprint_id, sprint_number, label, MAX(created_at) AS created_at,
                                        COUNT(*) AS times
                                 FROM ranking_snapshots WHERE league = ?
                                 GROUP BY sprint_id, sprint_number, label
                                 ORDER BY sprint_number DESC, created_at DESC");
            $st->execute([$lg]);
            echo json_encode(['success' => true, 'snapshots' => $st->fetchAll(PDO::FETCH_ASSOC)]);
            break;
        }

        case 'get_ranking':
            $league = $_REQUEST['league'] ?? null;
            $hasRankingPointsCol = teamColumnExists($pdo, 'ranking_points');
            $hasRankingTitlesCol = teamColumnExists($pdo, 'ranking_titles');
            $titlesSelect = $hasRankingTitlesCol
                ? "COALESCE(t.ranking_titles, titles.total_titles) as total_titles"
                : "COALESCE(titles.total_titles, 0) as total_titles";

            // Verificar disponibilidade de team_ranking_points como fallback melhor que team_season_points
            $stmtTbl = $pdo->query("SHOW TABLES LIKE 'team_ranking_points'");
            $hasTeamRankingPoints = $stmtTbl && $stmtTbl->rowCount() > 0;

            if ($hasRankingPointsCol) {
                // 1) Preferir coluna teams.ranking_points (usada pelo editor manual)
                $sql = "SELECT 
                            t.id as team_id,
                            CONCAT(t.city, ' ', t.name) as team_name,
                            t.league,
                            COALESCE(t.ranking_points, 0) as total_points,
                            {$titlesSelect},
                            u.name as owner_name,
                            /* O escudo, pra tabela da liga ficar igual à das
                               ligas de bloco — lá ele já vinha e aqui não. */
                            t.photo_url
                        FROM teams t
                        LEFT JOIN users u ON u.id = t.user_id
                        LEFT JOIN (
                            SELECT champion_team_id as team_id, COUNT(*) as total_titles
                            FROM season_history
                            WHERE champion_team_id IS NOT NULL
                            GROUP BY champion_team_id
                        ) titles ON titles.team_id = t.id";
                $params = [];
                if ($league) { $sql .= " WHERE t.league = ?"; $params[] = $league; }
                $sql .= " GROUP BY t.id, t.city, t.name, t.league, total_points, total_titles, owner_name, t.photo_url
                          ORDER BY t.league, total_points DESC, total_titles DESC, t.name, t.city";
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
            } elseif ($hasTeamRankingPoints) {
                // 2) Caso não exista coluna, usar soma do total_points da tabela team_ranking_points (automático)
                $sql = "SELECT 
                            t.id as team_id,
                            CONCAT(t.city, ' ', t.name) as team_name,
                            t.league,
                            COALESCE(SUM(trp.total_points), 0) as total_points,
                            {$titlesSelect},
                            u.name as owner_name
                        FROM teams t
                        LEFT JOIN users u ON u.id = t.user_id
                        LEFT JOIN team_ranking_points trp ON trp.team_id = t.id
                        LEFT JOIN (
                            SELECT champion_team_id as team_id, COUNT(*) as total_titles
                            FROM season_history
                            WHERE champion_team_id IS NOT NULL
                            GROUP BY champion_team_id
                        ) titles ON titles.team_id = t.id";
                $params = [];
                if ($league) { $sql .= " WHERE t.league = ?"; $params[] = $league; }
                $sql .= " GROUP BY t.id, t.city, t.name, t.league, total_titles, owner_name
                          ORDER BY t.league, total_points DESC, total_titles DESC, t.name, t.city";
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
            } else {
                // 3) Fallback legado: somar team_season_points
                $sql = "SELECT 
                            t.id as team_id,
                            CONCAT(t.city, ' ', t.name) as team_name,
                            t.league,
                            COALESCE(points.total_points, 0) as total_points,
                            {$titlesSelect},
                            u.name as owner_name
                        FROM teams t
                        LEFT JOIN users u ON u.id = t.user_id
                        LEFT JOIN (
                            SELECT team_id, SUM(points) as total_points
                            FROM team_season_points
                            GROUP BY team_id
                        ) points ON points.team_id = t.id
                        LEFT JOIN (
                            SELECT champion_team_id as team_id, COUNT(*) as total_titles
                            FROM season_history
                            WHERE champion_team_id IS NOT NULL
                            GROUP BY champion_team_id
                        ) titles ON titles.team_id = t.id";
                $params = [];
                if ($league) { $sql .= " WHERE t.league = ?"; $params[] = $league; }
                $sql .= " GROUP BY t.id, t.city, t.name, t.league, total_points, total_titles, owner_name
                          ORDER BY t.league, total_points DESC, total_titles DESC, t.name, t.city";
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
            }

            $ranking = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Busca o último delta registrado por time (da tabela de log)
            $lastDeltas = [];
            $stmtLogTbl = $pdo->query("SHOW TABLES LIKE 'season_points_log'");
            if ($stmtLogTbl && $stmtLogTbl->rowCount() > 0) {
                $deltaParams = $league ? [$league] : [];
                $deltaWhere  = $league ? "WHERE league = ?" : "";
                $stmtDelta = $pdo->prepare("
                    SELECT team_id, delta
                    FROM season_points_log
                    WHERE id IN (
                        SELECT MAX(id) FROM season_points_log {$deltaWhere} GROUP BY team_id
                    )
                ");
                $stmtDelta->execute($deltaParams);
                foreach ($stmtDelta->fetchAll(PDO::FETCH_ASSOC) as $dr) {
                    $lastDeltas[(int)$dr['team_id']] = (int)$dr['delta'];
                }
            }

            // Agrupar por liga e injetar last_delta
            $grouped = [];
            foreach ($ranking as $row) {
                $row['last_delta'] = $lastDeltas[(int)$row['team_id']] ?? 0;
                $grouped[$row['league']][] = $row;
            }

            // Calcula movimento de posição comparando a pontuação atual (total_points,
            // já exibida no ranking) com o valor reconstituído de antes do último
            // ajuste de "Pontuação por Temporada" (season_points_log.delta). Isso
            // garante que a variação reflita a última temporada lançada — e não o
            // fim de uma edição (ciclo bem mais longo, congelado raramente), que era
            // a referência antiga e ficava desatualizada/errada entre sprints.
            foreach ($grouped as $lg => $rows) {
                $prevCumulative = [];
                foreach ($rows as $row) {
                    $tid = (int)$row['team_id'];
                    $prevCumulative[$tid] = (int)$row['total_points'] - ($lastDeltas[$tid] ?? 0);
                }
                $order = $rows;
                usort($order, function ($a, $b) use ($prevCumulative) {
                    return $prevCumulative[(int)$b['team_id']] <=> $prevCumulative[(int)$a['team_id']];
                });
                $prevPosByTeam = [];
                foreach ($order as $idx => $r) {
                    $prevPosByTeam[(int)$r['team_id']] = $idx + 1;
                }

                foreach ($rows as $idx => $row) {
                    $tid = (int)$row['team_id'];
                    $currentPos = $idx + 1;
                    // Só mostra variação para times que de fato têm um delta registrado —
                    // sem isso, não há como saber se ficaram parados ou não há referência.
                    $prevPos = isset($lastDeltas[$tid]) ? $prevPosByTeam[$tid] : null;
                    $row['rank_delta'] = $prevPos ? ($prevPos - $currentPos) : 0;
                    $row['prev_position'] = $prevPos;
                    $grouped[$lg][$idx] = $row;
                }
            }

            echo json_encode(['success' => true, 'ranking' => $grouped,
                              'compared_to' => []]);
            break;

        case 'save_ranking_totals':
            // Admin já verificado no início
            // Edita diretamente o total de pontos de ranking por time (teams.ranking_points)
            $payload = is_array($jsonPayload) ? $jsonPayload : null;
            $league = $payload['league'] ?? null;
            $teamPoints = $payload['team_points'] ?? [];

            if (!$league || !is_array($teamPoints)) {
                throw new Exception('Liga e lista de pontos são obrigatórias');
            }

            // Garante coluna
            ensureRankingPointsColumn($pdo);
            ensureRankingTitlesColumn($pdo);

            /* QUEM É DA LIGA SE PERGUNTA ANTES, e não pelo rowCount do UPDATE.
               rowCount() conta linhas ALTERADAS, não encontradas: um time que
               já estava com aquela pontuação devolve 0 igualzinho a um time
               que não existe. Como o admin abre a tela com todos os times e
               mexe em dois ou três, quase a liga inteira caía na lista de
               "não encontrado", a exceção subia e o rollback desfazia até o
               que tinha mudado — nada era salvo. */
            $stmtDaLiga = $pdo->prepare("SELECT id FROM teams WHERE league = ?");
            $stmtDaLiga->execute([$league]);
            $daLiga = array_flip(array_map('intval', $stmtDaLiga->fetchAll(PDO::FETCH_COLUMN)));

            $notFound = [];
            foreach ($teamPoints as $tp) {
                $teamId = (int)($tp['team_id'] ?? 0);
                if ($teamId > 0 && !isset($daLiga[$teamId])) $notFound[] = $teamId;
            }
            if (!empty($notFound)) {
                throw new Exception('Time(s) não encontrado(s) na liga informada (id: ' . implode(', ', $notFound) . ')');
            }

            $pdo->beginTransaction();
            try {
                $stmtPoints = $pdo->prepare("UPDATE teams SET ranking_points = ? WHERE id = ? AND league = ?");
                $stmtPointsTitles = $pdo->prepare("UPDATE teams SET ranking_points = ?, ranking_titles = ? WHERE id = ? AND league = ?");
                foreach ($teamPoints as $tp) {
                    $teamId = (int)($tp['team_id'] ?? 0);
                    $points = (int)($tp['points'] ?? 0);
                    if ($teamId <= 0) continue;
                    if (array_key_exists('titles', $tp)) {
                        $stmtPointsTitles->execute([$points, (int)($tp['titles'] ?? 0), $teamId, $league]);
                    } else {
                        $stmtPoints->execute([$points, $teamId, $league]);
                    }
                }
                $pdo->commit();
            } catch (Exception $e) {
                $pdo->rollBack();
                throw $e;
            }

            echo json_encode(['success' => true, 'message' => 'Ranking atualizado com sucesso']);
            break;
            
        // =====================================================
        // UTILIDADES
        // =====================================================
        
        case 'get_seasons':
            // Lista temporadas para selects.
            // sprint_number vive em `sprints`, não em `seasons` — sem o JOIN a
            // query morria com "Unknown column 'sprint_number'" e o select do
            // Histórico de Pontos ficava vazio.
            $stmt = $pdo->query("
                SELECT s.id, COALESCE(sp.sprint_number, 1) AS sprint_number,
                       s.season_number, s.year, s.status
                FROM seasons s
                LEFT JOIN sprints sp ON sp.id = s.sprint_id
                ORDER BY s.year DESC, sprint_number DESC, s.season_number DESC
            ");
            $seasons = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            echo json_encode(['success' => true, 'seasons' => $seasons]);
            break;
            
        case 'get_teams_by_league':
            $league = $_REQUEST['league'] ?? null;
            
            $sql = "SELECT id, CONCAT(city, ' ', name) as team_name, league FROM teams";
            $params = [];
            
            if ($league) {
                $sql .= " WHERE league = ?";
                $params[] = $league;
            }
            
            $sql .= " ORDER BY league, city, name";
            
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $teams = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            echo json_encode(['success' => true, 'teams' => $teams]);
            break;

        // =====================================================
        // MAIORES TROCAS DA TEMPORADA
        // =====================================================
        case 'season_trades':
            $seasonId = (int)($_REQUEST['season_id'] ?? 0);
            if ($seasonId <= 0) {
                throw new Exception('season_id é obrigatório');
            }

            $stmtS = $pdo->prepare('SELECT id, league, start_date FROM seasons WHERE id = ?');
            $stmtS->execute([$seasonId]);
            $season = $stmtS->fetch(PDO::FETCH_ASSOC);
            if (!$season) {
                throw new Exception('Temporada não encontrada');
            }

            $windowStart = $season['start_date'];
            if (!$windowStart) {
                // Sem data de início não dá pra delimitar a janela da temporada com segurança —
                // melhor não mostrar nada do que misturar trocas de todas as temporadas da liga.
                echo json_encode(['success' => true, 'trades' => []]);
                break;
            }

            $stmtNext = $pdo->prepare('SELECT MIN(start_date) FROM seasons WHERE league = ? AND start_date > ?');
            $stmtNext->execute([$season['league'], $windowStart]);
            $windowEnd = $stmtNext->fetchColumn() ?: null;

            $conditions = ["t.status = 'accepted'", 't.league = ?', 't.created_at >= ?'];
            $params = [$season['league'], $windowStart . ' 00:00:00'];
            if ($windowEnd) {
                $conditions[] = 't.created_at < ?';
                $params[] = $windowEnd . ' 00:00:00';
            }

            $stmtTrades = $pdo->prepare("
                SELECT t.id, t.created_at,
                       tf.city AS from_city, tf.name AS from_name,
                       tt.city AS to_city, tt.name AS to_name
                FROM trades t
                JOIN teams tf ON tf.id = t.from_team_id
                JOIN teams tt ON tt.id = t.to_team_id
                WHERE " . implode(' AND ', $conditions) . "
                ORDER BY t.created_at ASC
            ");
            $stmtTrades->execute($params);
            $trades = $stmtTrades->fetchAll(PDO::FETCH_ASSOC);

            if ($trades) {
                $tradeIds = array_column($trades, 'id');
                $in = implode(',', array_fill(0, count($tradeIds), '?'));
                $stmtItems = $pdo->prepare("
                    SELECT ti.trade_id, ti.from_team,
                           ti.player_name, ti.player_position, ti.player_ovr,
                           pk.season_year AS pick_year, pk.round AS pick_round
                    FROM trade_items ti
                    LEFT JOIN picks pk ON pk.id = ti.pick_id
                    WHERE ti.trade_id IN ($in)
                ");
                $stmtItems->execute($tradeIds);
                $itemsByTrade = [];
                foreach ($stmtItems->fetchAll(PDO::FETCH_ASSOC) as $item) {
                    $itemsByTrade[(int)$item['trade_id']][] = $item;
                }
                foreach ($trades as &$trade) {
                    $items = $itemsByTrade[(int)$trade['id']] ?? [];
                    $trade['from_items'] = array_values(array_filter($items, fn($i) => (bool)$i['from_team']));
                    $trade['to_items'] = array_values(array_filter($items, fn($i) => !$i['from_team']));
                    $trade['item_count'] = count($items);
                }
                unset($trade);
                usort($trades, fn($a, $b) => $b['item_count'] <=> $a['item_count']);
                $trades = array_slice($trades, 0, 8);
            }

            echo json_encode(['success' => true, 'trades' => $trades]);
            break;

        // =====================================================
        // CLASSIFICAÇÃO FINAL DA TEMPORADA (todos os times)
        // =====================================================
        case 'season_standings':
            $seasonId = (int)($_REQUEST['season_id'] ?? 0);
            if ($seasonId <= 0) {
                throw new Exception('season_id é obrigatório');
            }

            $hasStandings = $pdo->query("SHOW TABLES LIKE 'season_standings'")->fetch();
            if (!$hasStandings) {
                echo json_encode(['success' => true, 'standings' => [], 'has_conference' => false]);
                break;
            }
            $hasConf = (bool)$pdo->query("SHOW COLUMNS FROM season_standings LIKE 'conference'")->fetch();

            $confSelect = $hasConf ? 'ss.conference' : 'NULL AS conference';
            $stmtStand = $pdo->prepare("
                SELECT ss.team_id, ss.position, {$confSelect},
                       t.city, t.name, t.photo_url
                FROM season_standings ss
                JOIN teams t ON t.id = ss.team_id
                WHERE ss.season_id = ?
                ORDER BY " . ($hasConf ? 'ss.conference,' : '') . " ss.position ASC
            ");
            $stmtStand->execute([$seasonId]);
            $rows = $stmtStand->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode(['success' => true, 'standings' => $rows, 'has_conference' => $hasConf]);
            break;

        default:
            throw new Exception('Ação não reconhecida: ' . $action);
    }
    
} catch (Exception $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
