<?php
/**
 * API Free Agency - Propostas com moedas
 */

require_once __DIR__ . '/../backend/config.php';
require_once __DIR__ . '/../backend/db.php';
require_once __DIR__ . '/../backend/auth.php';
require_once __DIR__ . '/../backend/helpers.php';
require_once __DIR__ . '/../backend/loja.php';   // waiverGarantirColunaExtra()
require_once __DIR__ . '/../backend/push.php';
require_once __DIR__ . '/../backend/salary_cap.php';
require_once __DIR__ . '/../backend/historico_jogador.php';   // o passado volta com o jogador // capCabeNoTime()

/**
 * O CAP SÓ VALE NA ELITE — na Free Agency.
 *
 * O salary cap nasceu pra ELITE e é dela: lá o contrato tem valor em dinheiro
 * e o teto é a regra central da liga. As outras três (RISE, ROOKIE e NEXT)
 * têm o modo "soma de OVR", que existe pra segurar TROCA — não pra dizer quem
 * pode receber proposta na janela. Aplicado aqui, ele virava um segundo
 * limite em cima do que a Free Agency já cobra: moeda e prioridade.
 *
 * O resultado prático era um time de RISE olhando um dispensado de 78 OVR com
 * o botão travado escrito "não cabe no seu cap", numa liga que não usa cap
 * nenhum. A régua das três voltou a ser a de antes: você tem moeda? tem
 * prioridade? então proponha.
 *
 * Só a Free Agency muda. Troca, leilão e o resto continuam com a soma de OVR
 * onde ela sempre valeu.
 */
function faCapAplica(PDO $pdo, ?int $teamId): bool
{
    static $cache = [];
    $teamId = (int)$teamId;
    if ($teamId <= 0) return false;
    if (array_key_exists($teamId, $cache)) return $cache[$teamId];

    try {
        $st = $pdo->prepare('SELECT league FROM teams WHERE id = ?');
        $st->execute([$teamId]);
        $liga = strtoupper(trim((string)($st->fetchColumn() ?: '')));
    } catch (Throwable $e) {
        // Falha de banco não pode LIBERAR uma regra da ELITE por acidente —
        // mas também não pode travar as outras três. Sem saber a liga, o
        // caminho seguro é o de antes: sem cap.
        error_log('[fa] faCapAplica: ' . $e->getMessage());
        return $cache[$teamId] = false;
    }

    return $cache[$teamId] = ($liga === 'ELITE');
}

/** A liga do time, pra quem só tem o id em mãos. '' se não achar. */
function faLigaDoTime(PDO $pdo, ?int $teamId): string
{
    static $cache = [];
    if (!$teamId) return '';
    if (array_key_exists($teamId, $cache)) return $cache[$teamId];
    try {
        $st = $pdo->prepare('SELECT league FROM teams WHERE id = ?');
        $st->execute([$teamId]);
        return $cache[$teamId] = strtoupper(trim((string)($st->fetchColumn() ?: '')));
    } catch (Throwable $e) {
        error_log('[fa] faLigaDoTime: ' . $e->getMessage());
        return $cache[$teamId] = '';
    }
}

/**
 * capCabeNoTime() com o portão da liga na frente.
 *
 * Fora da ELITE devolve a forma que o resto do código já sabe ler como "não
 * há cap aqui": custo e espaço nulos, cabe sempre. O front-end já trata
 * espaço nulo escondendo o aviso inteiro — foi escrito assim desde o começo.
 */
/**
 * O PISO DO LANCE NA ELITE, em milhões.
 *
 * Regra da liga, 05/10/2026: o lance da Free Agency deixou de ser amarrado à
 * tabela de OVR e passou a ser livre, com este mínimo. Um craque pode aceitar
 * pouco e um reserva pode custar caro — o que vale é o que o time ofereceu, e
 * vale por um ano (o contrato zera na virada, e o jogador volta pra tabela).
 */
const FA_LANCE_MINIMO_ELITE = 2;

/**
 * O lance cabe na folha do time?
 *
 * A pergunta ERA pelo OVR: "um jogador de 93 custa 35M, você tem 35M?". Só
 * que na ELITE quem paga é o LANCE, não a tabela — e era essa troca que
 * faltava. Um time com 5M de espaço não conseguia oferecer 4M por um craque
 * que aceitaria, porque a conta olhava os 35M da tabela.
 *
 * O caminho do jogador dispensado já fazia certo desde 30/08/2026; o do
 * pedido ("jogador não está na lista") continuou no OVR. Agora os dois dizem
 * a mesma coisa.
 */
function faLanceCabe(PDO $pdo, ?int $teamId, int $lance): array
{
    if (!faCapAplica($pdo, $teamId)) {
        return ['espaco' => null, 'cabe' => true, 'unidade' => 'M'];
    }
    $espaco = faEspacoNoCap($pdo, (int)$teamId);
    if ($espaco === null) return ['espaco' => null, 'cabe' => true, 'unidade' => 'M'];
    return ['espaco' => (int)$espaco, 'cabe' => $lance <= max(0, (int)$espaco), 'unidade' => 'M'];
}

function faCap(PDO $pdo, ?int $teamId, int $ovr): array
{
    if (!faCapAplica($pdo, $teamId)) {
        return ['custo' => null, 'espaco' => null, 'cabe' => true,
                'unidade' => 'M', 'modo' => 'livre'];
    }
    return capCabeNoTime($pdo, (int)$teamId, $ovr);
}

/**
 * Quanto sobra no teto do time, em milhões. NULL fora da ELITE.
 *
 * O lance da Free Agency é comparado com isto, e não com o salário por OVR
 * do jogador: na ELITE quem paga é o lance.
 */
/**
 * A ORDEM DE DESEMPATE DA FREE AGENCY — regra da liga, 30/08/2026.
 *
 * Empatou no valor? Leva quem tem MAIOR ESPAÇO na folha. Empatou nisso
 * também? Leva o time de PIOR CAMPANHA — em igualdade, a prioridade é de
 * quem está pior posicionado.
 *
 * Vale só na ELITE: nas outras não há folha pra comparar, e lá o desempate
 * segue sendo a prioridade declarada e a hora do lance.
 *
 * Devolve [espaço, ruindade] pra quem for ordenar: os dois já vêm no sentido
 * "maior primeiro", então basta comparar em ordem.
 */
function faCriterioDesempate(PDO $pdo, int $teamId, string $league): array
{
    static $cache = [];
    if (isset($cache[$teamId])) return $cache[$teamId];

    $espaco = (int)(faEspacoNoCap($pdo, $teamId) ?? 0);

    /* "Pior campanha": quanto MAIOR o número, pior o time — é a mesma
       convenção do registro de pontuação, onde o 17º em diante é quem ficou
       de fora. Sem classificação lançada todos empatam em 0, e o critério
       simplesmente não desempata nada. */
    $ruindade = 0;
    try {
        $st = $pdo->prepare("SELECT COALESCE(ss.overall_position, ss.position, 0)
                               FROM season_standings ss
                               JOIN seasons s ON s.id = ss.season_id
                              WHERE ss.team_id = ? AND s.league = ?
                           ORDER BY s.season_number DESC, s.id DESC LIMIT 1");
        $st->execute([$teamId, $league]);
        $ruindade = (int)($st->fetchColumn() ?: 0);
    } catch (Throwable $e) {
        error_log('[faCriterioDesempate] ' . $e->getMessage());
    }

    return $cache[$teamId] = ['espaco' => $espaco, 'ruindade' => $ruindade];
}

/**
 * Ordena as propostas de um jogador pelo critério da liga.
 *
 * Cada item precisa de `amount` e `team_id`; o resto passa intacto.
 */
function faOrdenarPropostas(PDO $pdo, array $propostas, string $league): array
{
    if (count($propostas) < 2) return $propostas;

    $naElite = strtoupper(trim($league)) === 'ELITE';
    usort($propostas, function ($a, $b) use ($pdo, $league, $naElite) {
        // 1) o maior valor sempre manda
        $va = (int)($a['amount'] ?? 0); $vb = (int)($b['amount'] ?? 0);
        if ($va !== $vb) return $vb <=> $va;

        if ($naElite) {
            $ca = faCriterioDesempate($pdo, (int)$a['team_id'], $league);
            $cb = faCriterioDesempate($pdo, (int)$b['team_id'], $league);
            // 2) maior espaço na folha
            if ($ca['espaco'] !== $cb['espaco']) return $cb['espaco'] <=> $ca['espaco'];
            // 3) pior campanha
            if ($ca['ruindade'] !== $cb['ruindade']) return $cb['ruindade'] <=> $ca['ruindade'];
        }

        // Fora da ELITE (e como último recurso): prioridade e hora do lance.
        $pa = (int)($a['priority'] ?? 9); $pb = (int)($b['priority'] ?? 9);
        if ($pa !== $pb) return $pa <=> $pb;
        return strcmp((string)($a['created_at'] ?? ''), (string)($b['created_at'] ?? ''));
    });
    return $propostas;
}

function faEspacoNoCap(PDO $pdo, ?int $teamId): ?int
{
    if (!faCapAplica($pdo, $teamId)) return null;
    try {
        $s = getTeamCapSummary($pdo, (int)$teamId);
        return max(0, (int)$s['cap_max'] - (int)$s['payroll']);
    } catch (Throwable $e) {
        error_log('[faEspacoNoCap] ' . $e->getMessage());
        return null;
    }
}

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Nao autorizado']);
    exit;
}

function ensureNewFaTables(PDO $pdo): void
{
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS fa_requests (
            id INT AUTO_INCREMENT PRIMARY KEY,
            league ENUM('ELITE','NEXT','RISE','ROOKIE') NOT NULL,
            normalized_name VARCHAR(140) NOT NULL,
            player_name VARCHAR(140) NOT NULL,
            position VARCHAR(20) NOT NULL,
            secondary_position VARCHAR(20) NULL,
            age INT NOT NULL,
            ovr INT NOT NULL,
            season_id INT NULL,
            season_year INT NULL,
            status ENUM('open','assigned','rejected') DEFAULT 'open',
            created_by_team_id INT NULL,
            winner_team_id INT NULL,
            resolved_at DATETIME NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_fa_requests_league (league),
            INDEX idx_fa_requests_name (normalized_name),
            INDEX idx_fa_requests_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS fa_request_offers (
            id INT AUTO_INCREMENT PRIMARY KEY,
            request_id INT NOT NULL,
            team_id INT NOT NULL,
            amount INT NOT NULL DEFAULT 0,
            priority TINYINT NOT NULL DEFAULT 2,
            status ENUM('pending','accepted','rejected') DEFAULT 'pending',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_request_team (request_id, team_id),
            INDEX idx_fa_request_offers_status (status),
            INDEX idx_fa_request_offers_team (team_id),
            CONSTRAINT fk_fa_request_offers_request FOREIGN KEY (request_id) REFERENCES fa_requests(id) ON DELETE CASCADE,
            CONSTRAINT fk_fa_request_offers_team FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // Adiciona coluna priority se ainda não existe (migration automática)
        $hasPriority = $pdo->query("SHOW COLUMNS FROM fa_request_offers LIKE 'priority'")->fetch();
        if (!$hasPriority) {
            $pdo->exec("ALTER TABLE fa_request_offers ADD COLUMN priority TINYINT NOT NULL DEFAULT 2 AFTER amount");
        }
    } catch (Exception $e) {
        error_log('[free-agency] ensureNewFaTables: ' . $e->getMessage());
    }
}

$pdo = db();
waiverGarantirColunaExtra($pdo);   // waivers_extra nasce aqui em bases antigas
ensureTeamFreeAgencyColumns($pdo);
ensureNewFaTables($pdo);
ensureOfferCanceledStatus($pdo);

$user_id = $_SESSION['user_id'];
// Admin global (user_type='admin') OU admin da liga via league_admins — mesmo critério
// usado na página leilao.php, em api/market.php e api/draft.php.
$is_admin = hasAdminAccess($pdo, (int)$user_id);

/* SER ADMIN NÃO BASTA — TEM QUE SER ADMIN DAQUELA LIGA.
 *
 * `$is_admin` responde "é admin de alguma liga", e por muito tempo foi só isso
 * que as ações de admin daqui perguntaram. Quem administra a ELITE e a ROOKIE e
 * JOGA na RISE passava por todas elas na RISE: aprovava proposta, atribuía
 * pedido, revertia contratação — e, pior que mexer, LIA. As quatro consultas de
 * admin (`admin_offers`, `admin_new_fa_requests`, `admin_free_agents`,
 * `admin_contracts`) recebem a liga pelo próprio pedido, então bastava trocar o
 * parâmetro pra ver os lances fechados dos rivais antes da resolução. Numa FA
 * de lance fechado, isso não é um furo de permissão: é o resultado.
 *
 * Em 19/11/2026 foi exatamente o que aconteceu na RISE.
 *
 * Três ações já tinham a trava (`set_fa_status`, `resolver_fa`, `add_player`),
 * porque essas recebem a liga no payload e alguém reparou. As que trabalham por
 * id — proposta, pedido, jogador — não tinham: a liga nem era perguntada.
 * Agora tem uma porta só, e ela vale pras duas formas.
 *
 * @see faPortaDaLiga, faLigaDoRegistro
 */
$admin_leagues = $is_admin ? getAdminLeagues($pdo, (int)$user_id) : [];
$team_id = $_SESSION['team_id'] ?? null;

$team = null;
if ($team_id) {
    $stmt = $pdo->prepare('SELECT id, league, COALESCE(moedas, 0) as moedas, waivers_used, COALESCE(waivers_extra, 0) AS waivers_extra, fa_signings_used FROM teams WHERE id = ?');
    $stmt->execute([$team_id]);
    $team = $stmt->fetch(PDO::FETCH_ASSOC);
}

$team_league = $team['league'] ?? ($_SESSION['user_league'] ?? null);
$team_coins = (int)($team['moedas'] ?? 0);
$valid_leagues = ['ELITE', 'NEXT', 'RISE', 'ROOKIE'];

if (!$team && $user_id) {
    $stmt = $pdo->prepare('SELECT id, league, COALESCE(moedas, 0) as moedas, waivers_used, COALESCE(waivers_extra, 0) AS waivers_extra, fa_signings_used FROM teams WHERE user_id = ? LIMIT 1');
    $stmt->execute([$user_id]);
    $team = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($team) {
        $team_id = (int)$team['id'];
        $team_league = $team['league'] ?? $team_league;
        $team_coins = (int)$team['moedas'];
    }
}

/* MODO OBSERVADOR: quem manda é a liga da barra, não a do time do admin.
   O observador reescreve `user_league`, e é assim que as páginas obedecem sem
   saber que ele existe. Só que aqui a liga saía do TIME — e o admin da ELITE
   pedindo pra ver a RISE continuava recebendo a fila da ELITE.

   O time também troca: com um time escolhido na barra, o cap e as propostas
   são calculados por ele; sem escolha, o admin fica só olhando. Calcular o
   cap do time da ELITE contra um free agent da RISE responderia "cabe" ou
   "não cabe" sobre uma contratação que não pode existir. */
require_once __DIR__ . '/../backend/observador.php';
if (($__obsLiga = observadorLiga()) !== null) {
    $team_league = $__obsLiga;
    $__obsTime = observadorTimeId();
    if ($__obsTime) {
        $st = $pdo->prepare('SELECT id, league, COALESCE(moedas, 0) as moedas, waivers_used,
                                    COALESCE(waivers_extra, 0) AS waivers_extra, fa_signings_used
                               FROM teams WHERE id = ? AND league = ?');
        $st->execute([$__obsTime, $__obsLiga]);
        if ($t = $st->fetch(PDO::FETCH_ASSOC)) {
            $team = $t;
            $team_id = (int)$t['id'];
            $team_coins = (int)$t['moedas'];
        }
    } elseif (($team['league'] ?? null) !== $__obsLiga) {
        $team = null;
        $team_id = null;
        $team_coins = 0;
    }
}

if ($team_id && $team_league) {
    syncFaSeasonCounters($pdo, $team_id, $team_league);
}

function jsonError(string $message, int $status = 400): void
{
    http_response_code($status);
    echo json_encode(['success' => false, 'error' => $message]);
    exit;
}

function jsonSuccess(array $payload = []): void
{
    echo json_encode(array_merge(['success' => true], $payload));
    exit;
}

/**
 * A PORTA DE TODA AÇÃO DE ADMIN DAQUI.
 *
 * Recusa quando a liga não é uma das que a pessoa administra. Liga vazia também
 * é recusa: sem saber sobre qual liga a ação cai, não há como dizer que ela é
 * permitida, e "não sei" nunca pode virar "pode".
 */
function faPortaDaLiga(array $adminLeagues, ?string $league): string
{
    $league = strtoupper(trim((string)$league));
    if ($league === '') {
        jsonError('Liga invalida');
    }
    if (!in_array($league, $adminLeagues, true)) {
        jsonError('Você não administra essa liga', 403);
    }
    return $league;
}

/**
 * DE QUE LIGA É ESTE REGISTRO?
 *
 * As ações que trabalham por id (aprovar a proposta 2945, reverter o pedido
 * 1827) não dizem a liga em lugar nenhum — ela está no registro. Sem resolver
 * isso, a porta acima não tem o que perguntar.
 *
 * Devolve null quando o id não existe. Quem chama trata isso como recusa e não
 * como "qualquer liga serve": um id inventado não pode ser a chave que abre.
 *
 * @param string $tipo  jogador | proposta | pedido | proposta_pedido
 */
function faLigaDoRegistro(PDO $pdo, string $tipo, int $id): ?string
{
    if ($id <= 0) return null;
    $sql = [
        'jogador'         => 'SELECT league FROM free_agents WHERE id = ?',
        'proposta'        => 'SELECT f.league FROM free_agent_offers o
                                JOIN free_agents f ON f.id = o.free_agent_id
                               WHERE o.id = ?',
        'pedido'          => 'SELECT league FROM fa_requests WHERE id = ?',
        'proposta_pedido' => 'SELECT r.league FROM fa_request_offers o
                                JOIN fa_requests r ON r.id = o.request_id
                               WHERE o.id = ?',
    ][$tipo] ?? null;
    if ($sql === null) return null;

    try {
        $st = $pdo->prepare($sql);
        $st->execute([$id]);
        $liga = $st->fetchColumn();
        return $liga === false ? null : strtoupper(trim((string)$liga));
    } catch (Throwable $e) {
        error_log('[fa/porta] liga do registro ' . $tipo . ' ' . $id . ': ' . $e->getMessage());
        return null;
    }
}

/** A porta pra ação que chega por id: descobre a liga do registro e pergunta. */
function faPortaDoRegistro(PDO $pdo, array $adminLeagues, string $tipo, int $id): string
{
    $liga = faLigaDoRegistro($pdo, $tipo, $id);
    if ($liga === null) {
        jsonError('Esse registro saiu da lista — alguém mexeu nele agora há pouco.', 404);
    }
    return faPortaDaLiga($adminLeagues, $liga);
}

function tableExists(PDO $pdo, string $table): bool
{
    static $cache = [];
    if (array_key_exists($table, $cache)) {
        return $cache[$table];
    }
    $stmt = $pdo->prepare("SHOW TABLES LIKE ?");
    $stmt->execute([$table]);
    $cache[$table] = $stmt->rowCount() > 0;
    return $cache[$table];
}

function freeAgentsUseLeagueId(PDO $pdo): bool
{
    return columnExists($pdo, 'free_agents', 'league_id') && !columnExists($pdo, 'free_agents', 'league');
}

function freeAgentsUseLeagueEnum(PDO $pdo): bool
{
    return columnExists($pdo, 'free_agents', 'league');
}

function freeAgentOvrColumn(PDO $pdo): string
{
    return columnExists($pdo, 'free_agents', 'ovr') ? 'ovr' : 'overall';
}

function freeAgentSecondaryColumn(PDO $pdo): ?string
{
    return columnExists($pdo, 'free_agents', 'secondary_position') ? 'secondary_position' : null;
}

function resolveLeagueId(PDO $pdo, string $leagueName): ?int
{
    if (!tableExists($pdo, 'leagues')) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT id FROM leagues WHERE UPPER(name) = ? LIMIT 1');
    $stmt->execute([strtoupper($leagueName)]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? (int)$row['id'] : null;
}

function resolveLeagueName(PDO $pdo, int $leagueId): ?string
{
    if (!tableExists($pdo, 'leagues')) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT name FROM leagues WHERE id = ? LIMIT 1');
    $stmt->execute([$leagueId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? $row['name'] : null;
}

function normalizeFaPlayerName(string $name): string
{
    $normalized = trim(preg_replace('/\s+/', ' ', $name));
    $normalized = mb_strtolower($normalized, 'UTF-8');
    $translit = @iconv('UTF-8', 'ASCII//TRANSLIT', $normalized);
    if ($translit !== false) {
        $normalized = $translit;
    }
    $normalized = preg_replace('/[^a-z0-9 ]/i', '', $normalized);
    return trim($normalized);
}

function resolveCurrentSeason(PDO $pdo, string $league): array
{
    if (!tableExists($pdo, 'seasons')) {
        return ['id' => null, 'year' => null];
    }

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
}

function syncFaSeasonCounters(PDO $pdo, int $teamId, string $league): void
{
    if ($teamId <= 0 || !$league) {
        return;
    }

    $season = resolveCurrentSeason($pdo, $league);
    if (empty($season['year'])) {
        return;
    }

    try {
        $stmt = $pdo->prepare('SELECT waivers_used, fa_signings_used, waivers_reset_year, fa_reset_year FROM teams WHERE id = ?');
        $stmt->execute([$teamId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return;
        }

        $updates = [];
        $params = [];
        if ((int)($row['waivers_reset_year'] ?? 0) !== (int)$season['year']) {
            $updates[] = 'waivers_used = 0';
            // O slot comprado vale por UMA temporada, como diz a loja.
            $updates[] = 'waivers_extra = 0';
            $updates[] = 'waivers_reset_year = ?';
            $params[] = (int)$season['year'];
        }
        if ((int)($row['fa_reset_year'] ?? 0) !== (int)$season['year']) {
            $updates[] = 'fa_signings_used = 0';
            $updates[] = 'fa_reset_year = ?';
            $params[] = (int)$season['year'];
        }

        if ($updates) {
            $params[] = $teamId;
            $stmtUpdate = $pdo->prepare('UPDATE teams SET ' . implode(', ', $updates) . ' WHERE id = ?');
            $stmtUpdate->execute($params);
        }
    } catch (Exception $e) {
        error_log('[free-agency] syncFaSeasonCounters: ' . $e->getMessage());
    }
}

function columnExists(PDO $pdo, string $table, string $column): bool
{
    static $cache = [];
    $key = $table . ':' . $column;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    $stmt = $pdo->prepare("SHOW COLUMNS FROM {$table} LIKE ?");
    $stmt->execute([$column]);
    $cache[$key] = $stmt->rowCount() > 0;
    return $cache[$key];
}

function ensureFaEnabledColumn(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    try {
        if (tableExists($pdo, 'league_settings')) {
            $stmt = $pdo->query("SHOW COLUMNS FROM league_settings LIKE 'fa_enabled'");
            if ($stmt->rowCount() === 0) {
                $pdo->exec("ALTER TABLE league_settings ADD COLUMN fa_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER max_trades");
            }
        }
    } catch (Exception $e) {
        error_log('[free-agency] ensureFaEnabledColumn: ' . $e->getMessage());
    }
    $checked = true;
}

function getFaEnabled(PDO $pdo, ?string $league): bool
{
    if (!$league || !tableExists($pdo, 'league_settings')) {
        return true; // padrão: aberto
    }
    ensureFaEnabledColumn($pdo);
    try {
        $stmt = $pdo->prepare('SELECT fa_enabled FROM league_settings WHERE league = ?');
        $stmt->execute([$league]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return true;
        $val = $row['fa_enabled'];
        return $val === null ? true : ((int)$val === 1);
    } catch (Exception $e) {
        error_log('[free-agency] getFaEnabled: ' . $e->getMessage());
        return true;
    }
}

function ensureOfferAmountColumn(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }

    try {
        if (!columnExists($pdo, 'free_agent_offers', 'amount')) {
            $pdo->exec('ALTER TABLE free_agent_offers ADD COLUMN amount INT NOT NULL DEFAULT 0 AFTER team_id');
        }
    } catch (Exception $e) {
        error_log('[free-agency] amount column: ' . $e->getMessage());
    }

    $checked = true;
}

function ensureOfferPriorityColumn(PDO $pdo): void
{
    static $checked = false;
    if ($checked) return;
    try {
        if (!columnExists($pdo, 'free_agent_offers', 'priority')) {
            $pdo->exec('ALTER TABLE free_agent_offers ADD COLUMN priority TINYINT NOT NULL DEFAULT 1 AFTER amount');
        }
    } catch (Exception $e) {
        error_log('[free-agency] priority column: ' . $e->getMessage());
    }
    $checked = true;
}

/**
 * Garante que "canceled" existe no ENUM de status das duas tabelas de oferta.
 *
 * O código já mandava status="canceled" quando o time ficava sem moedas ou
 * com o elenco cheio, mas o ENUM só conhecia pending/accepted/rejected — em
 * banco estrito o UPDATE explodia e derrubava a aprovação inteira. O valor
 * importa: "rejected" é o admin dizendo não, "canceled" é o sistema dizendo
 * que a conta não fecha mais.
 *
 * Roda no boot do arquivo, nunca dentro de transação: ALTER TABLE dá commit
 * implícito e partiria a transação da aprovação no meio.
 */
function ensureOfferCanceledStatus(PDO $pdo): void
{
    static $checked = false;
    if ($checked) return;
    foreach (['free_agent_offers', 'fa_request_offers'] as $tabela) {
        try {
            if (!tableExists($pdo, $tabela)) continue;
            $st = $pdo->query("SHOW COLUMNS FROM {$tabela} LIKE 'status'");
            $col = $st ? $st->fetch(PDO::FETCH_ASSOC) : null;
            if (!$col || str_contains((string)$col['Type'], "'canceled'")) continue;
            $pdo->exec("ALTER TABLE {$tabela} MODIFY status
                        ENUM('pending','accepted','rejected','canceled') DEFAULT 'pending'");
        } catch (Exception $e) {
            error_log('[free-agency] status canceled em ' . $tabela . ': ' . $e->getMessage());
        }
    }
    $checked = true;
}

function ensureTeamPunishmentColumns(PDO $pdo): void
{
    try {
        if (!columnExists($pdo, 'teams', 'ban_fa_until_cycle')) {
            $pdo->exec("ALTER TABLE teams ADD COLUMN ban_fa_until_cycle INT NULL AFTER ban_trades_picks_until_cycle");
        }
    } catch (Exception $e) {
        // ignore
    }
}

function getTeamCurrentCycle(PDO $pdo, int $teamId): int
{
    if (!columnExists($pdo, 'teams', 'current_cycle')) {
        return 0;
    }
    $stmt = $pdo->prepare('SELECT current_cycle FROM teams WHERE id = ?');
    $stmt->execute([$teamId]);
    return (int)($stmt->fetchColumn() ?: 0);
}

/*
 * Mesma troca de régua que api/trades.php: o ban vem do motor de punições, e
 * não mais de uma coluna em `teams` medida em ciclo. "Sem FA na temporada"
 * prendia o time por duas — ciclo são duas temporadas.
 * @see backend/punicoes_regras.php
 */
function isTeamFaBanned(PDO $pdo, int $teamId): bool
{
    require_once __DIR__ . '/../backend/punicoes_regras.php';
    return punicaoEfeitoAtivo($pdo, $teamId, 'BAN_FREE_AGENCY') !== null;
}

function getLeagueFromRequest(array $validLeagues, ?string $fallback = null): ?string
{
    $league = strtoupper(trim((string)($_GET['league'] ?? $fallback ?? '')));
    if (!$league) {
        return null;
    }
    if (!in_array($league, $validLeagues, true)) {
        return null;
    }
    return $league;
}

// GET requests
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $action = $_GET['action'] ?? '';

    switch ($action) {
        case 'list':
            $league = getLeagueFromRequest($valid_leagues, $team_league);
            listFreeAgents($pdo, $league, $team_id);
            break;
        case 'fa_status':
            $league = getLeagueFromRequest($valid_leagues, $team_league);
            if (!$league) {
                jsonSuccess(['league' => null, 'enabled' => true]);
            }
            $enabled = getFaEnabled($pdo, $league);
            jsonSuccess(['league' => $league, 'enabled' => $enabled]);
            break;
        case 'my_offers':
            listMyOffers($pdo, $team_id);
            break;
        case 'my_fa_requests':
            listMyFaRequests($pdo, $team_id);
            break;
        case 'admin_free_agents':
            if (!$is_admin) {
                jsonError('Acesso negado', 403);
            }
            $league = faPortaDaLiga($admin_leagues, getLeagueFromRequest($valid_leagues, null));
            listAdminFreeAgents($pdo, $league);
            break;
        case 'admin_offers':
            if (!$is_admin) {
                jsonError('Acesso negado', 403);
            }
            $league = faPortaDaLiga($admin_leagues, getLeagueFromRequest($valid_leagues, null));
            listAdminOffers($pdo, $league);
            break;
        case 'admin_new_fa_requests':
            if (!$is_admin) {
                jsonError('Acesso negado', 403);
            }
            $league = faPortaDaLiga($admin_leagues, getLeagueFromRequest($valid_leagues, null));
            listAdminFaRequests($pdo, $league);
            break;
        case 'admin_contracts':
            if (!$is_admin) {
                jsonError('Acesso negado', 403);
            }
            $league = faPortaDaLiga($admin_leagues, getLeagueFromRequest($valid_leagues, null));
            listAdminContracts($pdo, $league);
            break;
        case 'new_fa_limits':
            newFaLimits($pdo, $team_id);
            break;
        case 'contracts':
            $league = getLeagueFromRequest($valid_leagues, $team_league);
            if (!$league) {
                jsonSuccess(['league' => $league, 'contracts' => []]);
            }
            listContracts($pdo, $league);
            break;
        case 'admin_fa_history':
            if (!$is_admin) { jsonError('Acesso negado', 403); }
            adminFaHistory($pdo, $admin_leagues);
            break;
        case 'teams_by_league':
            if (!$is_admin) { jsonError('Acesso negado', 403); }
            $lg = faPortaDaLiga($admin_leagues, $_GET['league'] ?? '');
            $stmtTL = $pdo->prepare('SELECT id, TRIM(CONCAT(COALESCE(city,""), " ", COALESCE(name,""))) AS full_name FROM teams WHERE league = ? ORDER BY name ASC');
            $stmtTL->execute([$lg]);
            jsonSuccess(['teams' => $stmtTL->fetchAll(PDO::FETCH_ASSOC)]);
            break;
        case 'new_fa_history':
            $league = getLeagueFromRequest($valid_leagues, $team_league);
            if (!$league) {
                jsonSuccess(['league' => $league, 'history' => []]);
            }
            listNewFaHistory($pdo, $league);
            break;
        case 'waivers':
            $league = getLeagueFromRequest($valid_leagues, $team_league);
            if (!$league) {
                jsonSuccess(['league' => $league, 'waivers' => []]);
            }
            listWaivers($pdo, $league);
            break;
        case 'limits':
            freeAgencyLimits($pdo, $team);
            break;
        case 'cap_espaco':
            capEspacoDoTime($pdo, $team_id);
            break;
        /* `dispensados` é o nome velho: a lista mostrava os dispensados da
           temporada e os pedidos juntos. Hoje ela é só dos pedidos, e o nome
           certo é `pedidos` — o antigo segue atendendo porque uma aba aberta
           com o JS em cache chamaria ele. */
        case 'pedidos':
        case 'dispensados':
            listPedidosDaFreeAgency($pdo, getLeagueFromRequest($valid_leagues, $team_league), $team_id);
            break;
        case 'pedidos_versao':
        case 'dispensados_versao':
            versaoDaListaDePedidos($pdo, getLeagueFromRequest($valid_leagues, $team_league));
            break;
        case 'fa_signings_count':
            if (!$is_admin) {
                echo json_encode(['success' => false, 'error' => 'Acesso negado']);
                exit;
            }
            $team_ids = isset($_GET['team_ids']) ? explode(',', $_GET['team_ids']) : [];
            faSigningsCount($pdo, $team_ids);
            break;
        // Conta quantos jogadores cada time já contratou na FA
        function faSigningsCount($pdo, $team_ids) {
            $counts = [];
            if (empty($team_ids)) {
                echo json_encode(['success' => true, 'counts' => $counts]);
                return;
            }
            $in = str_repeat('?,', count($team_ids) - 1) . '?';
            $sql = "SELECT winner_team_id, COUNT(*) as total FROM free_agents WHERE winner_team_id IN ($in) AND status = 'signed' GROUP BY winner_team_id";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($team_ids);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $counts[$row['winner_team_id']] = (int)$row['total'];
            }
            echo json_encode(['success' => true, 'counts' => $counts]);
        }
        default:
            jsonError('Acao nao reconhecida');
    }
}

// POST requests
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = $body['action'] ?? '';

    switch ($action) {
        case 'add_player':
            if (!$is_admin) {
                jsonError('Acesso negado', 403);
            }
            // Ação cria free agent em uma liga arbitrária vinda do payload; admin de
            // liga (não-global) só pode cadastrar nas ligas que ele administra.
            faPortaDaLiga($admin_leagues, $body['league'] ?? '');
            addPlayer($pdo, $body);
            break;
        case 'remove_player':
            if (!$is_admin) {
                jsonError('Acesso negado', 403);
            }
            faPortaDoRegistro($pdo, $admin_leagues, 'jogador', (int)($body['player_id'] ?? 0));
            removePlayer($pdo, $body);
            break;
        case 'place_offer':
            placeOffer($pdo, $body, $team_id, $team_league, $team_coins);
            break;
        case 'request_player':
            requestNewFaPlayer($pdo, $body, $team_id, $team_league, $team_coins);
            break;
        case 'corrigir_ficha':
            corrigirFichaFreeAgent($pdo, $body, (int)$user_id, $team_league);
            break;
        case 'apagar_da_fa':
            apagarDaFreeAgency($pdo, $body, (int)$user_id, $team_league);
            break;
        case 'set_fa_status':
            if (!$is_admin) {
                jsonError('Acesso negado', 403);
            }
            // Liga arbitrária vinda do payload; admin de liga (não-global) só pode
            // ligar/desligar a FA das ligas que ele administra.
            $league = faPortaDaLiga($admin_leagues, $body['league'] ?? '');
            $enabled = (int)!!($body['enabled'] ?? 0);
            ensureFaEnabledColumn($pdo);
            try {
                if (!tableExists($pdo, 'league_settings')) {
                    jsonError('Tabela league_settings ausente', 500);
                }
                // Inserir ou atualizar com base na UNIQUE(league)
                $estavaLigada = getFaEnabled($pdo, $league);
                $stmt = $pdo->prepare("INSERT INTO league_settings (league, fa_enabled) VALUES (?, ?) ON DUPLICATE KEY UPDATE fa_enabled = VALUES(fa_enabled)");
                $stmt->execute([$league, $enabled]);

                // Só avisa quando o estado muda de fato.
                if ($estavaLigada !== ($enabled === 1)) {
                    sendPushToLeague($pdo, $league, $enabled === 1
                        ? ['title' => '💰 Free Agency aberta na ' . $league,
                           'body'  => 'A janela de propostas está no ar. Corra pros free agents!',
                           'url'   => '/free-agency.php']
                        : ['title' => '🔒 Free Agency fechada na ' . $league,
                           'body'  => 'A janela de propostas foi encerrada. Aguarde as decisões do admin.',
                           'url'   => '/free-agency.php'],
                        'free_agency');
                }

                jsonSuccess(['league' => $league, 'enabled' => $enabled === 1]);
            } catch (Exception $e) {
                jsonError('Falha ao atualizar status da FA.', 500);
            }
            break;
        case 'approve_offer':
            if (!$is_admin) {
                jsonError('Acesso negado', 403);
            }
            faPortaDoRegistro($pdo, $admin_leagues, 'proposta', (int)($body['offer_id'] ?? 0));
            approveOffer($pdo, $body, $user_id);
            break;
        case 'admin_assign_request':
            if (!$is_admin) {
                jsonError('Acesso negado', 403);
            }
            faPortaDoRegistro($pdo, $admin_leagues, 'proposta_pedido', (int)($body['offer_id'] ?? 0));
            assignNewFaRequest($pdo, $body, $user_id);
            break;
        case 'update_request_offer':
            updateNewFaOffer($pdo, $body, $team_id, $team_coins);
            break;
        case 'cancel_request_offer':
            cancelNewFaOffer($pdo, $body, $team_id);
            break;
        case 'reject_all_offers':
            if (!$is_admin) {
                jsonError('Acesso negado', 403);
            }
            faPortaDoRegistro($pdo, $admin_leagues, 'jogador', (int)($body['free_agent_id'] ?? 0));
            rejectAllOffers($pdo, $body);
            break;
        case 'admin_reject_request':
            if (!$is_admin) {
                jsonError('Acesso negado', 403);
            }
            faPortaDoRegistro($pdo, $admin_leagues, 'pedido', (int)($body['request_id'] ?? 0));
            rejectNewFaRequest($pdo, $body);
            break;
        case 'close_without_winner':
            if (!$is_admin) {
                jsonError('Acesso negado', 403);
            }
            faPortaDoRegistro($pdo, $admin_leagues, 'jogador', (int)($body['free_agent_id'] ?? 0));
            closeWithoutWinner($pdo, $body);
            break;
        case 'resolver_fa':
            // Resolve a FA inteira da liga: botão "Resolver FA" e fechamento.
            if (!$is_admin) { jsonError('Acesso negado', 403); }
            $ligaResolver = faPortaDaLiga($admin_leagues, $body['league'] ?? '');
            try {
                $resolucao = faResolverLiga($pdo, $ligaResolver, (int)$user_id);
                $resolucao['anunciado'] = faAnunciarResolucao($pdo, $ligaResolver, $resolucao);
                jsonSuccess(['league' => $ligaResolver] + $resolucao);
            } catch (Throwable $e) {
                error_log('[fa/resolver] ' . $e->getMessage());
                jsonError('Erro ao resolver a Free Agency.', 500);
            }
            break;
        case 'admin_fa_revert':
            if (!$is_admin) { jsonError('Acesso negado', 403); }
            faPortaDoRegistro($pdo, $admin_leagues, 'pedido', (int)($body['request_id'] ?? 0));
            adminFaRevert($pdo, $body, $user_id);
            break;
        case 'admin_fa_change_team':
            if (!$is_admin) { jsonError('Acesso negado', 403); }
            $ligaPedido = faPortaDoRegistro($pdo, $admin_leagues, 'pedido', (int)($body['request_id'] ?? 0));
            /* O time novo tem que ser da MESMA liga do pedido. Sem isto, mandar
               o contratado pra um time de outra liga é um clique. */
            $stNovo = $pdo->prepare('SELECT league FROM teams WHERE id = ?');
            $stNovo->execute([(int)($body['new_team_id'] ?? 0)]);
            if (strtoupper((string)$stNovo->fetchColumn()) !== $ligaPedido) {
                jsonError('Esse time não é da ' . $ligaPedido . '.', 403);
            }
            adminFaChangeTeam($pdo, $body, $user_id);
            break;
        default:
            jsonError('Acao nao reconhecida');
    }
}

jsonError('Metodo nao permitido', 405);

// ========== GET ==========

function listFreeAgents(PDO $pdo, ?string $league, ?int $teamId): void
{
    if (!$league) {
        jsonSuccess(['players' => []]);
    }

    $ovrColumn = freeAgentOvrColumn($pdo);
    $secondaryColumn = freeAgentSecondaryColumn($pdo);
    $fields = "fa.id, fa.name, fa.age, fa.position, fa.{$ovrColumn} AS ovr";
    if ($secondaryColumn) {
        $fields .= ", fa.{$secondaryColumn} AS secondary_position";
    } else {
        $fields .= ", NULL AS secondary_position";
    }
    $fields .= ", fa.original_team_name";
    $params = [];
    $where = '(fa.status = "available" OR fa.status IS NULL)';

    if (freeAgentsUseLeagueEnum($pdo) && columnExists($pdo, 'free_agents', 'league_id')) {
        $leagueId = resolveLeagueId($pdo, $league);
        $where .= ' AND (fa.league = ?' . ($leagueId ? ' OR fa.league_id = ?' : '') . ')';
        $params[] = $league;
        if ($leagueId) {
            $params[] = $leagueId;
        }
    } elseif (freeAgentsUseLeagueEnum($pdo)) {
        $where .= ' AND fa.league = ?';
        $params[] = $league;
    } elseif (freeAgentsUseLeagueId($pdo)) {
        $leagueId = resolveLeagueId($pdo, $league);
        if (!$leagueId) {
            jsonSuccess(['players' => []]);
        }
        $where .= ' AND fa.league_id = ?';
        $params[] = $leagueId;
    }

    if ($teamId) {
        $fields .= ', (SELECT amount FROM free_agent_offers WHERE free_agent_id = fa.id AND team_id = ? AND status = "pending" LIMIT 1) AS my_offer_amount';
        array_unshift($params, $teamId);
    }

    $stmt = $pdo->prepare("
        SELECT {$fields}
        FROM free_agents fa
        WHERE {$where}
        ORDER BY fa.{$ovrColumn} DESC, fa.name ASC
    ");
    $stmt->execute($params);
    $players = $stmt->fetchAll(PDO::FETCH_ASSOC);

    jsonSuccess(['league' => $league, 'players' => $players]);
}

function listMyOffers(PDO $pdo, ?int $teamId): void
{
    if (!$teamId) {
        jsonSuccess(['offers' => []]);
    }

    ensureOfferAmountColumn($pdo);
    $ovrColumn = freeAgentOvrColumn($pdo);

    $stmt = $pdo->prepare('
        SELECT fao.id, fao.amount, fao.status, fao.created_at,
               fa.name AS player_name, fa.position, fa.' . $ovrColumn . ' AS ovr
        FROM free_agent_offers fao
        JOIN free_agents fa ON fao.free_agent_id = fa.id
        WHERE fao.team_id = ?
        ORDER BY fao.created_at DESC
    ');
    $stmt->execute([$teamId]);
    $offers = $stmt->fetchAll(PDO::FETCH_ASSOC);

    jsonSuccess(['offers' => $offers]);
}

function listAdminFreeAgents(PDO $pdo, string $league): void
{
    error_log("🏀 listAdminFreeAgents chamada com league: " . $league);
    $ovrColumn = freeAgentOvrColumn($pdo);
    $secondaryColumn = freeAgentSecondaryColumn($pdo);
    $hasSeasonId = columnExists($pdo, 'free_agents', 'season_id');
    $hasSeasonsTable = tableExists($pdo, 'seasons');
    $where = '(fa.status = "available" OR fa.status IS NULL)';
    $params = [];

    if (freeAgentsUseLeagueEnum($pdo) && columnExists($pdo, 'free_agents', 'league_id')) {
        $leagueId = resolveLeagueId($pdo, $league);
        error_log("🔑 Usando league enum + league_id. League: $league, LeagueId: " . ($leagueId ?? 'null'));
        $where .= ' AND (fa.league = ?' . ($leagueId ? ' OR fa.league_id = ?' : '') . ')';
        $params[] = $league;
        if ($leagueId) {
            $params[] = $leagueId;
        }
    } elseif (freeAgentsUseLeagueEnum($pdo)) {
        error_log("🔑 Usando apenas league enum. League: $league");
        $where .= ' AND fa.league = ?';
        $params[] = $league;
    } elseif (freeAgentsUseLeagueId($pdo)) {
        $leagueId = resolveLeagueId($pdo, $league);
        error_log("🔑 Usando apenas league_id. League: $league, LeagueId: " . ($leagueId ?? 'null'));
        if (!$leagueId) {
            jsonSuccess(['league' => $league, 'players' => []]);
        }
        $where .= ' AND fa.league_id = ?';
        $params[] = $leagueId;
    }

    error_log("📝 Query WHERE: $where");
    error_log("📝 Query PARAMS: " . json_encode($params));

    $select = "fa.id, fa.name, fa.age, fa.position, fa.{$ovrColumn} AS ovr";
    if ($secondaryColumn) {
        $select .= ", fa.{$secondaryColumn} AS secondary_position";
    } else {
        $select .= ", NULL AS secondary_position";
    }
    $select .= ", fa.original_team_name";
    if ($hasSeasonId && $hasSeasonsTable) {
        $select .= ", s.year AS season_year, s.season_number";
    } else {
        $select .= ", NULL AS season_year, NULL AS season_number";
    }
    $stmt = $pdo->prepare("
        SELECT {$select}, (
            SELECT COUNT(*) FROM free_agent_offers
            WHERE free_agent_id = fa.id AND status = 'pending'
        ) AS pending_offers
        FROM free_agents fa
        " . (($hasSeasonId && $hasSeasonsTable) ? "LEFT JOIN seasons s ON s.id = fa.season_id" : "") . "
        WHERE {$where}
        ORDER BY fa.{$ovrColumn} DESC, fa.name ASC
    ");
    $stmt->execute($params);
    $players = $stmt->fetchAll(PDO::FETCH_ASSOC);

    jsonSuccess(['league' => $league, 'players' => $players]);
}

function listAdminOffers(PDO $pdo, string $league): void
{
    ensureOfferAmountColumn($pdo);

    $ovrColumn = freeAgentOvrColumn($pdo);
    $secondaryColumn = freeAgentSecondaryColumn($pdo);
    $where = '';
    $params = [];
    if (freeAgentsUseLeagueEnum($pdo) && columnExists($pdo, 'free_agents', 'league_id')) {
        $leagueId = resolveLeagueId($pdo, $league);
        $where = '(fa.league = ?' . ($leagueId ? ' OR fa.league_id = ?' : '') . ')';
        $params[] = $league;
        if ($leagueId) {
            $params[] = $leagueId;
        }
    } elseif (freeAgentsUseLeagueEnum($pdo)) {
        $where = 'fa.league = ?';
        $params[] = $league;
    } elseif (freeAgentsUseLeagueId($pdo)) {
        $leagueId = resolveLeagueId($pdo, $league);
        if (!$leagueId) {
            jsonSuccess(['league' => $league, 'players' => []]);
        }
        $where = 'fa.league_id = ?';
        $params[] = $leagueId;
    }

    $secondarySelect = $secondaryColumn ? "fa.{$secondaryColumn}" : "NULL";
    $hasPriority = columnExists($pdo, 'free_agent_offers', 'priority');
    $prioritySelect = $hasPriority ? 'fao.priority' : '1';
    $stmt = $pdo->prepare("
        SELECT fao.id, fao.free_agent_id, fao.team_id, fao.amount, ({$prioritySelect}) AS priority, fao.status, fao.created_at,
               fa.name AS player_name, fa.position, {$secondarySelect} AS secondary_position, fa.{$ovrColumn} AS ovr, fa.age, fa.original_team_name,
               t.city AS team_city, t.name AS team_name, COALESCE(t.moedas, 0) AS team_coins,
               (SELECT COUNT(*) FROM players WHERE team_id = fao.team_id) AS roster_count
        FROM free_agent_offers fao
        JOIN free_agents fa ON fao.free_agent_id = fa.id
        JOIN teams t ON fao.team_id = t.id
        WHERE {$where} AND fao.status = 'pending'
        ORDER BY fa.name ASC, fao.amount DESC, ({$prioritySelect}) ASC, fao.created_at ASC
    ");
    $stmt->execute($params);
    $offers = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $grouped = [];
    foreach ($offers as $offer) {
        $faId = $offer['free_agent_id'];
        if (!isset($grouped[$faId])) {
            $grouped[$faId] = [
                'player' => [
                    'id' => $faId,
                    'name' => $offer['player_name'],
                    'position' => $offer['position'],
                    'secondary_position' => $offer['secondary_position'],
                    'ovr' => $offer['ovr'],
                    'age' => $offer['age'],
                    'original_team' => $offer['original_team_name']
                ],
                'offers' => []
            ];
        }
        $grouped[$faId]['offers'][] = [
            'id'           => $offer['id'],
            'team_id'      => $offer['team_id'],
            'team_name'    => trim(($offer['team_city'] ?? '') . ' ' . ($offer['team_name'] ?? '')),
            'amount'       => (int)$offer['amount'],
            'priority'     => (int)($offer['priority'] ?? 1),
            'team_coins'   => (int)$offer['team_coins'],
            'roster_count' => (int)$offer['roster_count'],
            'created_at'   => $offer['created_at']
        ];
    }

    jsonSuccess(['league' => $league, 'players' => array_values($grouped)]);
}

function listAdminContracts(PDO $pdo, string $league): void
{
    $ovrColumn = freeAgentOvrColumn($pdo);
    $secondaryColumn = freeAgentSecondaryColumn($pdo);
    $whereParts = [];
    if (columnExists($pdo, 'free_agents', 'status')) {
        $whereParts[] = 'fa.status = "signed"';
    }
    if (columnExists($pdo, 'free_agents', 'winner_team_id')) {
        $whereParts[] = 'fa.winner_team_id IS NOT NULL';
    }
    $where = $whereParts ? '(' . implode(' OR ', $whereParts) . ')' : '1 = 0';
    $params = [];
    $seasonSelect = 'NULL AS season_year';
    $seasonJoin = '';

    if (columnExists($pdo, 'free_agents', 'season_id') && tableExists($pdo, 'seasons')) {
        $seasonSelect = 's.year AS season_year';
        $seasonJoin = 'LEFT JOIN seasons s ON fa.season_id = s.id';
    }

    if (freeAgentsUseLeagueEnum($pdo) && columnExists($pdo, 'free_agents', 'league_id')) {
        $leagueId = resolveLeagueId($pdo, $league);
        $where .= ' AND (fa.league = ?' . ($leagueId ? ' OR fa.league_id = ?' : '') . ')';
        $params[] = $league;
        if ($leagueId) {
            $params[] = $leagueId;
        }
    } elseif (freeAgentsUseLeagueEnum($pdo)) {
        $where .= ' AND fa.league = ?';
        $params[] = $league;
    } elseif (freeAgentsUseLeagueId($pdo)) {
        $leagueId = resolveLeagueId($pdo, $league);
        if (!$leagueId) {
            jsonSuccess(['league' => $league, 'contracts' => []]);
        }
        $where .= ' AND fa.league_id = ?';
        $params[] = $leagueId;
    }

    $secondarySelect = $secondaryColumn ? "fa.{$secondaryColumn}" : "NULL";
    $stmt = $pdo->prepare("
        SELECT fa.id, fa.name, fa.position, {$secondarySelect} AS secondary_position, fa.{$ovrColumn} AS ovr,
               fa.original_team_name, fa.waived_at, {$seasonSelect},
               t.city AS team_city, t.name AS team_name
        FROM free_agents fa
        LEFT JOIN teams t ON fa.winner_team_id = t.id
        {$seasonJoin}
        WHERE {$where}
        ORDER BY fa.waived_at DESC
        LIMIT 50
    ");
    $stmt->execute($params);
    $contracts = $stmt->fetchAll(PDO::FETCH_ASSOC);

    jsonSuccess(['league' => $league, 'contracts' => $contracts]);
}

function listContracts(PDO $pdo, string $league): void
{
    listAdminContracts($pdo, $league);
}

/**
 * Em que temporada da liga uma data caiu.
 *
 * `waiver_retention` não tem season_id: quando ele foi escrito, waiver era
 * coisa de uma temporada só. A data é o que sobra — e ela basta, porque cada
 * temporada nasce num instante e vale até a próxima nascer.
 *
 * O ano do calendário NÃO serve como substituto: a liga roda mais de uma
 * temporada por ano (T2 e T3 da ELITE nasceram com uma semana de diferença, em
 * 2026), e agrupar por ano juntaria as duas num "2026" só — que foi o que o
 * filtro do card mostrava.
 *
 * A lista de temporadas é lida uma vez por liga e fica em memória: são 400
 * dispensas no card e uma consulta por linha seria 400 idas ao banco.
 */
function temporadaDaData(PDO $pdo, string $league, string $quando): array
{
    static $cache = [];
    $vazio = ['id' => null, 'year' => null, 'season_number' => null];

    if (!isset($cache[$league])) {
        $cache[$league] = [];
        try {
            // Mais nova primeiro: a primeira que começou ANTES da data é a dela.
            $st = $pdo->prepare('SELECT id, year, season_number, created_at
                                   FROM seasons WHERE league = ?
                               ORDER BY created_at DESC, id DESC');
            $st->execute([$league]);
            $cache[$league] = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            error_log('[free-agency] temporadaDaData: ' . $e->getMessage());
        }
    }
    if (!$cache[$league] || trim($quando) === '') return $vazio;

    $t = strtotime($quando);
    if ($t === false) return $vazio;

    foreach ($cache[$league] as $s) {
        $ini = strtotime((string)$s['created_at']);
        if ($ini !== false && $ini <= $t) {
            return ['id' => (int)$s['id'], 'year' => (int)$s['year'],
                    'season_number' => (int)$s['season_number']];
        }
    }
    /* Dispensa anterior à primeira temporada registrada: acontece com dado
       migrado, e a mais antiga é o melhor palpite — melhor que sumir do
       filtro por não ter temporada nenhuma. */
    $ultima = end($cache[$league]);
    return ['id' => (int)$ultima['id'], 'year' => (int)$ultima['year'],
            'season_number' => (int)$ultima['season_number']];
}

/**
 * TODAS as dispensas da liga, e não só as que ainda estão na prateleira.
 *
 * Isto lia só `free_agents` disponíveis, e por isso o card mostrava um
 * histórico com buracos: na ELITE a dispensa entra primeiro em
 * `waiver_retention`, e de lá ela pode (a) estar aberta esperando lance, (b)
 * ter sido levada no lance — e aí NUNCA chega em free_agents — ou (c) vencer
 * sem lance e cair na free agency. Some ainda quem foi assinado depois, que o
 * filtro de "disponível" tirava. Na ELITE eram 33 de 58 aparecendo; um time
 * que teve as cinco dispensas levadas no lance mostrava zero.
 *
 * As duas fontes vêm juntas, com a SITUAÇÃO de cada uma. Deduplicar é por
 * nome + time: quando o waiver vence sem lance, a mesma dispensa existe nas
 * duas tabelas e não há chave ligando uma à outra — a linha do waiver manda,
 * porque é ela que tem a data em que o jogador foi cortado de verdade.
 */
function listWaivers(PDO $pdo, string $league): void
{
    $seasonFilter = isset($_GET['season_year']) ? (int)$_GET['season_year'] : null;
    $teamFilter   = isset($_GET['team_name']) ? trim((string)$_GET['team_name']) : '';

    $temSeason = columnExists($pdo, 'free_agents', 'season_id') && tableExists($pdo, 'seasons');
    $seasonJoin = $temSeason ? 'LEFT JOIN seasons s ON fa.season_id = s.id' : '';
    $anoExpr    = $temSeason ? 's.year' : 'NULL';
    $numExpr    = $temSeason ? 's.season_number' : 'NULL';
    $sidExpr    = $temSeason ? 's.id' : 'NULL';

    // ── Lado free_agents ──────────────────────────────────────────────
    $where = 'fa.original_team_name IS NOT NULL';
    $params = [];
    if (freeAgentsUseLeagueEnum($pdo) && columnExists($pdo, 'free_agents', 'league')) {
        $where .= ' AND fa.league = ?';
        $params[] = $league;
    } elseif (freeAgentsUseLeagueId($pdo) && columnExists($pdo, 'free_agents', 'league_id')) {
        $leagueId = resolveLeagueId($pdo, $league);
        if ($leagueId) { $where .= ' AND fa.league_id = ?'; $params[] = $leagueId; }
    }
    // Aposentadoria não é dispensa: o jogador saiu por idade, não por corte.
    if (columnExists($pdo, 'free_agents', 'is_retirement')) {
        $where .= ' AND (fa.is_retirement = 0 OR fa.is_retirement IS NULL)';
    }

    // O status entra como INFORMAÇÃO, não como filtro: quem já assinou
    // continua tendo sido dispensado, e some do histórico não faz sentido.
    $temStatus = columnExists($pdo, 'free_agents', 'status');
    $temWinner = columnExists($pdo, 'free_agents', 'winner_team_id');
    $situacaoFa = $temWinner
        ? "CASE WHEN fa.winner_team_id IS NOT NULL THEN 'contratado' ELSE 'na free agency' END"
        : ($temStatus ? "CASE WHEN fa.status = 'signed' THEN 'contratado' ELSE 'na free agency' END" : "'na free agency'");
    $origemTeamFa = columnExists($pdo, 'free_agents', 'original_team_id') ? 'fa.original_team_id' : 'NULL';

    /* A ALCUNHA DO TIME, separada da cidade. A tela do admin agrupa as
       dispensas por franquia e ordena por ela — e ordenar pelo nome completo
       ordena pela CIDADE: "Las Vegas Coyotes" cai no L e "Houston Parfums" no
       H, que não é como ninguém procura um time na liga.

       Vem do banco e não de um corte do nome completo: "Bed-Stuy Alley Dogs"
       não tem como ser partido por contagem de palavras.

       LEFT JOIN porque free_agents guarda o nome como TEXTO, de um time que
       pode nem existir mais; sem o id ou sem a linha, a tela cai no nome
       inteiro, que é o que ela sempre mostrou. */
    $alcunhaJoin = $origemTeamFa !== 'NULL' ? 'LEFT JOIN teams ot ON ot.id = fa.original_team_id' : '';
    $alcunhaFa   = $origemTeamFa !== 'NULL' ? 'ot.name' : 'NULL';

    /* PRA ONDE ELE FOI. "Contratado" sem dizer por quem obriga o admin a
       procurar o jogador no elenco de trinta times pra descobrir o que a linha
       já sabe. */
    $destinoJoin = $temWinner ? 'LEFT JOIN teams dt ON dt.id = fa.winner_team_id' : '';
    $destinoFa   = $temWinner
        ? "TRIM(CONCAT(COALESCE(dt.city,''),' ',COALESCE(dt.name,'')))"
        : 'NULL';

    $stmt = $pdo->prepare("SELECT fa.id, fa.name, fa.original_team_name, {$origemTeamFa} AS original_team_id,
                                  {$alcunhaFa} AS original_team_nick,
                                  fa.waived_at, {$anoExpr} AS season_year, {$numExpr} AS season_number,
                                  {$sidExpr} AS season_id,
                                  'free_agent' AS origem, {$situacaoFa} AS situacao,
                                  {$destinoFa} AS destino
                             FROM free_agents fa {$seasonJoin} {$destinoJoin} {$alcunhaJoin}
                            WHERE {$where}
                            ORDER BY fa.waived_at DESC
                            LIMIT 400");
    $stmt->execute($params);
    $doFa = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // ── Lado waiver_retention ─────────────────────────────────────────
    $doWaiver = [];
    try {
        // team_id > 0: com 0 é calouro que sobrou do draft, que não foi
        // dispensado por ninguém e não conta pra nenhum time.
        $st = $pdo->prepare("SELECT w.id, w.name, w.team_id AS original_team_id,
                                    TRIM(CONCAT(COALESCE(t.city,''),' ',COALESCE(t.name,''))) AS original_team_name,
                                    t.name AS original_team_nick,
                                    w.waived_at, w.status,
                                    'waiver' AS origem,
                                    TRIM(CONCAT(COALESCE(c.city,''),' ',COALESCE(c.name,''))) AS destino
                               FROM waiver_retention w
                               LEFT JOIN teams t ON t.id = w.team_id
                               LEFT JOIN teams c ON c.id = w.claimed_by_team_id
                              WHERE w.league = ? AND w.team_id > 0
                              ORDER BY w.waived_at DESC
                              LIMIT 400");
        $st->execute([$league]);
        $rotulo = ['open' => 'no waiver', 'claimed' => 'levado no lance', 'cleared' => 'foi pra free agency'];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $w) {
            $w['situacao'] = $rotulo[$w['status']] ?? (string)$w['status'];
            /* waiver_retention não guarda season_id, então a temporada sai da
               DATA: é a última temporada aberta antes do corte. O ano do
               calendário não serve — a liga roda várias temporadas no mesmo ano
               (T2 e T3 nasceram com uma semana de diferença), e usá-lo juntava
               num "2026" só coisas de temporadas diferentes. */
            $t = temporadaDaData($pdo, $league, (string)$w['waived_at']);
            $w['season_id']     = $t['id'];
            $w['season_year']   = $t['year'];
            $w['season_number'] = $t['season_number'];
            unset($w['status']);
            $doWaiver[] = $w;
        }
    } catch (Throwable $e) {
        // Sem a tabela (liga que nunca teve waiver), o lado free_agents basta.
        error_log('[free-agency] listWaivers waiver_retention: ' . $e->getMessage());
    }

    // ── Junta, com o waiver mandando no empate ────────────────────────
    $chave = fn(array $r) => mb_strtolower(trim((string)$r['name'])) . '#' . (int)($r['original_team_id'] ?? 0);
    $vistos = [];
    $waivers = [];
    foreach (array_merge($doWaiver, $doFa) as $r) {
        $k = $chave($r);
        if (isset($vistos[$k])) {
            /* A duplicata é descartada, mas o DESTINO dela não.
               O waiver que vence sem lance vira linha na free agency, e é lá
               que fica registrado quem contratou depois. Ficar só com a linha
               do waiver — que diz "foi pra free agency" e mais nada — perderia
               justamente o time pra onde o jogador foi. */
            $i = $vistos[$k];
            if (empty($waivers[$i]['destino']) && !empty($r['destino'])) {
                $waivers[$i]['destino']  = $r['destino'];
                $waivers[$i]['situacao'] = $r['situacao'];
            }
            continue;
        }
        $vistos[$k] = count($waivers);
        $waivers[] = $r;
    }

    if ($seasonFilter) {
        $waivers = array_values(array_filter($waivers, fn($r) => (int)$r['season_year'] === $seasonFilter));
    }
    if ($teamFilter !== '') {
        $waivers = array_values(array_filter($waivers, fn($r) => $r['original_team_name'] === $teamFilter));
    }
    usort($waivers, fn($a, $b) => strcmp((string)$b['waived_at'], (string)$a['waived_at']));

    /* As temporadas que o filtro oferece saem das PRÓPRIAS dispensas, e não da
       tabela de seasons: temporada sem nenhuma dispensa vira opção que abre uma
       lista vazia. Vêm prontas com o rótulo, pra tela não ter que remontá-lo. */
    $temporadas = [];
    foreach ($waivers as $r) {
        $sid = (int)($r['season_id'] ?? 0);
        if (!$sid || isset($temporadas[$sid])) continue;
        $temporadas[$sid] = [
            'id'      => $sid,
            'year'    => (int)$r['season_year'],
            'numero'  => $r['season_number'] !== null ? (int)$r['season_number'] : null,
            'rotulo'  => ($r['season_number'] !== null ? 'Temporada ' . (int)$r['season_number'] . ' · ' : '')
                       . (int)$r['season_year'],
        ];
    }
    $temporadas = array_values($temporadas);
    usort($temporadas, fn($a, $b) => $b['id'] <=> $a['id']);

    // Qual delas a tela abre marcada. É a corrente da liga, e não "todas": o
    // que o admin faz aqui é olhar a temporada que está rodando.
    $corrente = resolveCurrentSeason($pdo, $league);

    jsonSuccess([
        'league'            => $league,
        'waivers'           => array_slice($waivers, 0, 400),
        'temporadas'        => $temporadas,
        'season_corrente'   => $corrente['id'] ?? null,
    ]);
}

function freeAgencyLimits(PDO $pdo, ?array $team): void
{
    $waiversUsed = isset($team['waivers_used']) ? (int)$team['waivers_used'] : 0;
    $signingsUsed = isset($team['fa_signings_used']) ? (int)$team['fa_signings_used'] : 0;
    // O slot comprado na loja entra aqui: o teto do time é a base mais o que
    // ele comprou nesta temporada. Somar no teto, e não descontar do usado,
    // mantém o "usei 3 de 4" legível — descontando, o número de usadas viraria
    // mentira e o admin que mexesse nele apagaria a compra sem perceber.
    $extra = isset($team['waivers_extra']) ? (int)$team['waivers_extra'] : 0;
    /* O teto vem de waiverLimiteDoTime(), a MESMA função que autoriza a
       dispensa em api/players.php. Refazer a soma aqui — ainda que idêntica
       hoje — é o arranjo que deixou a tela dizer "3 de 4" enquanto a ação
       recusava a quarta; uma conta só é o que impede isso de voltar.
       Sem time (admin sem elenco na liga observada) sobra a base. */
    $teamId = isset($team['id']) ? (int)$team['id'] : 0;
    $maxWaivers = $teamId > 0 ? waiverLimiteDoTime($pdo, $teamId) : WAIVERS_BASE;
    jsonSuccess([
        'waivers_used' => $waiversUsed,
        'waivers_max' => $maxWaivers,
        'waivers_extra' => $extra,
        'signings_used' => $signingsUsed,
        'signings_max' => 3
    ]);
}

function newFaLimits(PDO $pdo, ?int $teamId): void
{
    if (!$teamId) {
        jsonSuccess(['remaining' => 0, 'used' => 0, 'limit' => 3]);
    }
    $used = getTeamFaWins($pdo, $teamId);
    $limit = 3;
    $remaining = max(0, $limit - $used);
    jsonSuccess(['remaining' => $remaining, 'used' => $used, 'limit' => $limit]);
}

function listMyFaRequests(PDO $pdo, ?int $teamId): void
{
    if (!$teamId) {
        jsonSuccess(['requests' => []]);
    }

    $stmt = $pdo->prepare('
     SELECT r.id, r.player_name, r.position, r.secondary_position, r.ovr, r.season_year, r.status AS request_status,
         o.id AS offer_id, o.amount, o.priority, o.status AS offer_status,
         wt.city AS winner_city, wt.name AS winner_name
        FROM fa_requests r
        JOIN fa_request_offers o ON o.request_id = r.id
        LEFT JOIN teams wt ON r.winner_team_id = wt.id
        WHERE o.team_id = ?
          AND r.season_id IN (
              SELECT id FROM seasons WHERE sprint_id = (
                  SELECT id FROM sprints
                  WHERE league = (SELECT league FROM teams WHERE id = ?) AND status = "active"
                  ORDER BY id DESC LIMIT 1
              )
          )
        ORDER BY o.created_at DESC
    ');
    $stmt->execute([$teamId, $teamId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $requests = [];
    foreach ($rows as $row) {
        $status = $row['request_status'] === 'assigned'
            ? ($row['offer_status'] === 'accepted' ? 'assigned' : 'rejected')
            : ($row['request_status'] === 'rejected' ? 'rejected' : 'pending');
        $requests[] = [
            'id' => (int)$row['id'],
            'offer_id' => (int)$row['offer_id'],
            'player_name' => $row['player_name'],
            'position' => $row['position'],
            'secondary_position' => $row['secondary_position'],
            'ovr' => $row['ovr'],
            'season_year' => $row['season_year'],
            'amount' => (int)$row['amount'],
            'priority' => (int)($row['priority'] ?? 2),
            'status' => $status,
            'winner_team' => trim(($row['winner_city'] ?? '') . ' ' . ($row['winner_name'] ?? ''))
        ];
    }

    jsonSuccess(['requests' => $requests]);
}

function listAdminFaRequests(PDO $pdo, string $league): void
{
    $allLeagues = strtoupper(trim($league)) === 'ALL';
    $sql = '
        SELECT r.id AS request_id, r.player_name, r.position, r.secondary_position, r.ovr, r.age, r.season_year,
               o.id AS offer_id, o.amount, o.priority, o.created_at, o.team_id,
               t.city AS team_city, t.name AS team_name, COALESCE(t.moedas, 0) AS team_coins,
               (SELECT COUNT(*) FROM players WHERE team_id = o.team_id) AS roster_count
        FROM fa_requests r
        JOIN fa_request_offers o ON o.request_id = r.id AND o.status = "pending"
        JOIN teams t ON o.team_id = t.id
        WHERE r.status = "open"';

    if (!$allLeagues) {
        $sql .= ' AND r.league = ?';
    }
    $sql .= ' ORDER BY o.amount DESC, o.priority ASC, o.created_at ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($allLeagues ? [] : [$league]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $grouped = [];
    foreach ($rows as $row) {
        $requestId = (int)$row['request_id'];
        if (!isset($grouped[$requestId])) {
            $grouped[$requestId] = [
                'request' => [
                    'id' => $requestId,
                    'player_name' => $row['player_name'],
                    'position' => $row['position'],
                    'secondary_position' => $row['secondary_position'],
                    'ovr' => $row['ovr'],
                    'age' => $row['age'],
                    'season_year' => $row['season_year']
                ],
                'offers' => []
            ];
        }
        $grouped[$requestId]['offers'][] = [
            'id' => (int)$row['offer_id'],
            'team_id' => (int)$row['team_id'],
            'team_name' => trim(($row['team_city'] ?? '') . ' ' . ($row['team_name'] ?? '')),
            'amount' => (int)$row['amount'],
            'priority' => (int)($row['priority'] ?? 2),
            'team_coins' => (int)$row['team_coins'],
            'roster_count' => (int)$row['roster_count'],
            'created_at' => $row['created_at']
        ];
    }

    /* A ordem vem do SQL só até o valor; o desempate da liga (espaço na
       folha, depois pior campanha) precisa de conta que o banco não faz
       sozinho. Reordenado aqui, o primeiro da lista é o vencedor. */
    foreach ($grouped as $rid => $g) {
        $grouped[$rid]['offers'] = faOrdenarPropostas($pdo, $g['offers'], $league);
    }

    jsonSuccess(['requests' => array_values($grouped)]);
}

function listNewFaHistory(PDO $pdo, string $league): void
{
    $seasonFilter = isset($_GET['season_year']) ? (int)$_GET['season_year'] : null;
    // Só a edição em andamento — o histórico das sprints anteriores fica fora.
    $where = 'r.league = ? AND r.status = "assigned"'
           . ' AND r.season_id IN (SELECT id FROM seasons WHERE sprint_id ='
           . ' (SELECT id FROM sprints WHERE league = ? AND status = "active" ORDER BY id DESC LIMIT 1))';
    $params = [$league, $league];
    if ($seasonFilter) {
        $where .= ' AND r.season_year = ?';
        $params[] = $seasonFilter;
    }

    $stmt = $pdo->prepare('
        SELECT r.player_name, r.ovr, r.season_year,
               t.city AS team_city, t.name AS team_name
        FROM fa_requests r
        LEFT JOIN teams t ON r.winner_team_id = t.id
        WHERE ' . $where . '
        ORDER BY r.resolved_at DESC, r.id DESC
        LIMIT 100
    ');
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $rows = array_map(function ($row) {
        $row['season_year'] = $row['season_year'] ?: null;
        return $row;
    }, $rows);
    jsonSuccess(['history' => $rows]);
}

/**
 * @param string[] $adminLeagues ligas que quem pediu administra — o histórico
 *                 nunca sai delas, nem quando o filtro vem em branco ("todas").
 */
function adminFaHistory(PDO $pdo, array $adminLeagues = []): void
{
    $seasonFilter = isset($_GET['season_year']) ? (int)$_GET['season_year'] : null;
    $leagueFilter = isset($_GET['league']) ? trim($_GET['league']) : null;
    /* "Todas as ligas" é todas as DELE. Sem isto, o filtro em branco devolvia a
       liga inteira de quem este admin nem administra. */
    if ($leagueFilter !== null && $leagueFilter !== ''
        && !in_array(strtoupper($leagueFilter), $adminLeagues, true)) {
        jsonError('Você não administra essa liga', 403);
    }

    /*
     * SÓ A SPRINT EM ANDAMENTO.
     *
     * Sem este recorte o card somava as 746 contratações de todas as sprints
     * já jogadas. Não dá pra separar por season_year: o ano se repete a cada
     * sprint, então 2026 da edição 1 e 2026 da edição 2 caem no mesmo balde.
     * O vínculo confiável é season_id -> seasons.sprint_id, e a subconsulta
     * se amarra em r.league pra funcionar com o filtro em "todas as ligas".
     */
    $where = 'r.status = "assigned"'
           . ' AND r.season_id IN (SELECT id FROM seasons WHERE sprint_id ='
           . ' (SELECT id FROM sprints WHERE league = r.league AND status = "active"'
           . '  ORDER BY id DESC LIMIT 1))';
    $params = [];
    if ($seasonFilter) {
        $where .= ' AND r.season_year = ?';
        $params[] = $seasonFilter;
    }
    if ($leagueFilter) {
        $where .= ' AND r.league = ?';
        $params[] = $leagueFilter;
    } elseif ($adminLeagues) {
        $where .= ' AND r.league IN (' . implode(',', array_fill(0, count($adminLeagues), '?')) . ')';
        $params = array_merge($params, $adminLeagues);
    }

    $stmt = $pdo->prepare('
        SELECT r.id AS request_id, r.player_name, r.position, r.secondary_position, r.ovr, r.age,
               r.season_year, r.league, r.resolved_at,
               t.id AS team_id,
               TRIM(CONCAT(COALESCE(t.city,""), " ", COALESCE(t.name,""))) AS team_full_name
        FROM fa_requests r
        LEFT JOIN teams t ON r.winner_team_id = t.id
        WHERE ' . $where . '
        ORDER BY t.name ASC, r.resolved_at DESC
    ');
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // O seletor de temporada só oferece as que existem na edição atual —
    // senão ele lista anos que o filtro acima nunca vai devolver.
    $stmtS = $pdo->query('
        SELECT DISTINCT r.season_year FROM fa_requests r
        WHERE r.status = "assigned" AND r.season_year IS NOT NULL
          AND r.season_id IN (SELECT id FROM seasons WHERE sprint_id =
              (SELECT id FROM sprints WHERE league = r.league AND status = "active"
               ORDER BY id DESC LIMIT 1))
        ORDER BY r.season_year DESC');
    $seasons = $stmtS->fetchAll(PDO::FETCH_COLUMN);

    jsonSuccess(['rows' => $rows, 'seasons' => $seasons]);
}

function adminFaRevert(PDO $pdo, array $body, int $adminId): void
{
    $requestId = (int)($body['request_id'] ?? 0);
    if (!$requestId) jsonError('request_id inválido');

    $stmt = $pdo->prepare('
        SELECT r.player_name, r.winner_team_id
        FROM fa_requests r
        WHERE r.id = ? AND r.status = "assigned"
    ');
    $stmt->execute([$requestId]);
    $req = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$req) jsonError('Solicitação não encontrada ou já revertida');

    $stmtOffer = $pdo->prepare('SELECT amount FROM fa_request_offers WHERE request_id = ? AND status = "accepted" LIMIT 1');
    $stmtOffer->execute([$requestId]);
    $offer = $stmtOffer->fetch(PDO::FETCH_ASSOC);
    $amount = $offer ? (int)$offer['amount'] : 0;

    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM players WHERE team_id = ? AND name = ? LIMIT 1')
            ->execute([(int)$req['winner_team_id'], $req['player_name']]);

        /* Na ELITE não houve desconto — o lance ali é folha salarial, não
           moeda. Devolver aqui criaria moeda do nada, e o valor é em milhões:
           reverter um lance de 7M creditava 7 moedas que ninguém pagou. */
        $eliteRev = faCapAplica($pdo, (int)$req['winner_team_id']);
        if ($amount > 0 && !$eliteRev) {
            $pdo->prepare('UPDATE teams SET moedas = moedas + ? WHERE id = ?')
                ->execute([$amount, (int)$req['winner_team_id']]);
        }

        if (columnExists($pdo, 'teams', 'fa_signings_used')) {
            $pdo->prepare('UPDATE teams SET fa_signings_used = GREATEST(0, COALESCE(fa_signings_used,0) - 1) WHERE id = ?')
                ->execute([(int)$req['winner_team_id']]);
        }

        if ($amount > 0 && !$eliteRev && tableExists($pdo, 'team_coins_log')) {
            $pdo->prepare('INSERT INTO team_coins_log (team_id, amount, reason, admin_id, created_at) VALUES (?,?,?,?,NOW())')
                ->execute([(int)$req['winner_team_id'], $amount, 'Reversão FA: ' . $req['player_name'], $adminId]);
        }

        $pdo->prepare('UPDATE fa_requests SET status = "open", winner_team_id = NULL, resolved_at = NULL WHERE id = ?')
            ->execute([$requestId]);
        $pdo->prepare('UPDATE fa_request_offers SET status = "pending" WHERE request_id = ?')
            ->execute([$requestId]);

        $pdo->commit();
        jsonSuccess(['message' => 'Reversão realizada. Jogador removido do time e moedas devolvidas.']);
    } catch (Exception $e) {
        $pdo->rollBack();
        jsonError('Erro ao reverter.', 500);
    }
}

function adminFaChangeTeam(PDO $pdo, array $body, int $adminId): void
{
    $requestId = (int)($body['request_id'] ?? 0);
    $newTeamId = (int)($body['new_team_id'] ?? 0);
    if (!$requestId || !$newTeamId) jsonError('Parâmetros inválidos');

    $stmt = $pdo->prepare('
        SELECT r.player_name, r.position, r.secondary_position, r.age, r.ovr,
               r.winner_team_id AS old_team_id
        FROM fa_requests r
        WHERE r.id = ? AND r.status = "assigned"
    ');
    $stmt->execute([$requestId]);
    $req = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$req) jsonError('Solicitação não encontrada');
    if ((int)$req['old_team_id'] === $newTeamId) jsonError('Time já é o atual');

    // Trocar o vencedor na mão também não pode fazer um 16º jogador.
    $stRoster = $pdo->prepare('SELECT COUNT(*) FROM players WHERE team_id = ?');
    $stRoster->execute([$newTeamId]);
    if ((int)$stRoster->fetchColumn() >= ELENCO_MAX) {
        jsonError('O time escolhido está com o elenco cheio (' . ELENCO_MAX . ' jogadores).');
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM players WHERE team_id = ? AND name = ? LIMIT 1')
            ->execute([(int)$req['old_team_id'], $req['player_name']]);

        $cols = ['team_id','name','age','position','ovr'];
        $vals = [$newTeamId, $req['player_name'], (int)$req['age'], $req['position'], (int)$req['ovr']];
        if (columnExists($pdo,'players','secondary_position')) { $cols[]='secondary_position'; $vals[]=$req['secondary_position']?:null; }
        if (columnExists($pdo,'players','seasons_in_league'))  { $cols[]='seasons_in_league';  $vals[]=0; }
        if (columnExists($pdo,'players','role'))                { $cols[]='role';                $vals[]='Banco'; }
        if (columnExists($pdo,'players','available_for_trade')) { $cols[]='available_for_trade'; $vals[]=0; }
        $ph = implode(',', array_fill(0, count($cols), '?'));
        $pdo->prepare('INSERT INTO players ('.implode(',',$cols).") VALUES ({$ph})")->execute($vals);
        historicoReligarDoJogador($pdo, (int)$pdo->lastInsertId(), (string)$req['player_name'],
                                  historicoLigaDoTime($pdo, (int)$newTeamId));

        $pdo->prepare('UPDATE fa_requests SET winner_team_id = ? WHERE id = ?')
            ->execute([$newTeamId, $requestId]);

        $pdo->commit();
        jsonSuccess(['message' => 'Jogador transferido para o novo time com sucesso.']);
    } catch (Exception $e) {
        $pdo->rollBack();
        jsonError('Erro ao mudar time.', 500);
    }
}

function requestNewFaPlayer(PDO $pdo, array $body, ?int $teamId, ?string $teamLeague, int $teamCoins): void
{
    if (!$teamId) {
        jsonError('Voce precisa ter um time');
    }

    if (isTeamFaBanned($pdo, (int)$teamId)) {
        jsonError('Seu time está bloqueado de usar a Free Agency nesta temporada');
    }

    $league = strtoupper(trim((string)($body['league'] ?? $teamLeague ?? '')));
    $name = trim((string)($body['name'] ?? ''));
    $position = trim((string)($body['position'] ?? 'PG')) ?: 'PG';
    $secondary = trim((string)($body['secondary_position'] ?? ''));
    $age = (int)($body['age'] ?? 24);
    $ovr = (int)($body['ovr'] ?? 70);
    $amount = (int)($body['amount'] ?? 0);

    if (!$league || !$name) {
        jsonError('Dados incompletos');
    }
    if ($teamLeague && $league !== $teamLeague) {
        jsonError('Liga invalida para o seu time');
    }
    if ($amount < 0) {
        jsonError('Valor da proposta invalido');
    }
    /* Mesma regra do lance na FA normal: na ELITE o valor é salário, e quem
       limita é o teto da média salarial e o espaço no cap — não a moedinha,
       que lá não existe mais. */
    if (faCapAplica($pdo, (int)$teamId)) {
        if ($amount < FA_LANCE_MINIMO_ELITE) {
            jsonError('O lance mínimo da Free Agency é ' . FA_LANCE_MINIMO_ELITE . 'M.');
        }
        $teto = capMediaSalarialDaLiga($pdo, (string)$teamLeague);
        if ($teto > 0 && $amount > $teto) {
            jsonError('O lance máximo da Free Agency é ' . $teto . 'M — a média salarial da liga.');
        }
        $espaco = faEspacoNoCap($pdo, (int)$teamId);
        if ($espaco !== null && $amount > $espaco) {
            jsonError('Você tem ' . $espaco . 'M de espaço no cap, e o lance é de ' . $amount . 'M.');
        }
    } elseif ($teamCoins < $amount) {
        jsonError('Moedas insuficientes');
    }

    /* FORA DA ELITE o cap é soma de OVR, e aí quem pesa É o jogador: lá a
       pergunta continua sendo se ele cabe. Na ELITE quem pesa é o lance, e
       ele já foi conferido contra o espaço logo acima. */
    $fit = faCapAplica($pdo, (int)$teamId)
        ? ['cabe' => true, 'custo' => null, 'espaco' => null, 'unidade' => 'M']
        : faCap($pdo, (int)$teamId, $ovr);
    if (!$fit['cabe']) {
        jsonError('Um jogador de ' . $ovr . ' OVR custa ' . capValorEscrito($fit['custo'], $fit['unidade'])
                . ' no cap, e ' . capEspacoEscrito($fit['espaco'], $fit['unidade']) . '.');
    }

    if ($teamLeague && !getFaEnabled($pdo, $teamLeague)) {
        jsonError('O periodo de propostas esta fechado para esta liga');
    }

    $normalizedName = normalizeFaPlayerName($name);
    if (!$normalizedName) {
        jsonError('Nome do jogador invalido');
    }
    // Mesmas faixas da correção de ficha: sem isso um "2212" no lugar de "21"
    // virava a idade do pedido pra liga inteira.
    if ($age < 18 || $age > 45) jsonError('Idade precisa ficar entre 18 e 45');
    if ($ovr < 40 || $ovr > 99) jsonError('OVR precisa ficar entre 40 e 99');

    $stmt = $pdo->prepare('SELECT id FROM fa_requests WHERE league = ? AND normalized_name = ? AND status = "open" LIMIT 1');
    $stmt->execute([$league, $normalizedName]);
    $requestId = $stmt->fetchColumn();

    if (!$requestId) {
        $season = resolveCurrentSeason($pdo, $league);
        $stmtInsert = $pdo->prepare('
            INSERT INTO fa_requests (league, normalized_name, player_name, position, secondary_position, age, ovr, season_id, season_year, status, created_by_team_id)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, "open", ?)
        ');
        $stmtInsert->execute([
            $league,
            $normalizedName,
            $name,
            $position,
            $secondary ?: null,
            $age,
            $ovr,
            $season['id'],
            $season['year'],
            $teamId
        ]);
        $requestId = (int)$pdo->lastInsertId();
    }

    $priority = max(1, min(3, (int)($body['priority'] ?? 2)));

    $stmtUpsert = $pdo->prepare('
        INSERT INTO fa_request_offers (request_id, team_id, amount, priority, status, created_at)
        VALUES (?, ?, ?, ?, "pending", NOW())
        ON DUPLICATE KEY UPDATE amount = VALUES(amount), priority = VALUES(priority), status = "pending"
    ');
    $stmtUpsert->execute([$requestId, $teamId, $amount, $priority]);

    jsonSuccess(['request_id' => (int)$requestId]);
}

function assignNewFaRequest(PDO $pdo, array $body, int $adminId): void
{
    $r = faAtribuirOferta($pdo, (int)($body['offer_id'] ?? 0), $adminId);
    if (!$r['ok']) jsonError($r['erro'], $r['status'] ?? 400);

    /* AVISA NA HORA, uma mensagem por aprovação.
     *
     * O aviso mora AQUI e não dentro do faAtribuirOferta porque a resolução
     * em lote chama a mesma função em série — ali sairiam sete mensagens
     * seguidas e mais o resumo, dizendo a mesma coisa duas vezes. Este é o
     * caminho de quem aprova um de cada vez, e é dele que o grupo quer saber
     * na hora. */
    $r['anunciado'] = faAnunciarContratacao($pdo, $r);
    jsonSuccess(['message' => $r['message'], 'anunciado' => $r['anunciado']]);
}

/**
 * Manda a contratação avulsa pro Gameplay e marca o pedido como anunciado.
 *
 * O CARIMBO É O QUE IMPEDE A REPETIÇÃO: sem ele, o "Resolver FA" do fim
 * juntaria este jogador de novo no resumo — o grupo leria a mesma
 * contratação duas vezes. Carimba só se a mensagem entrou na fila; falhando,
 * ela ainda sai no resumo, que é melhor que sumir.
 *
 * Nunca derruba a aprovação: o jogador já mudou de time quando chega aqui, e
 * um erro de WhatsApp não pode desfazer isso nem virar erro na tela do admin.
 */
function faAnunciarContratacao(PDO $pdo, array $r): bool
{
    $league = strtoupper(trim((string)($r['league'] ?? '')));
    if ($league === '') return false;
    try {
        require_once __DIR__ . '/../backend/leilao_bot.php';   // botGrupoDaCerimonia + whatsapp
        require_once __DIR__ . '/../backend/fa_anuncio.php';

        $grupo = botGrupoDaCerimonia($pdo, $league);
        if (!$grupo) return false;

        $foi = whatsappEnfileirar($pdo, (string)$grupo,
                                  faTextoDaContratacao($league, $r), true, 'manual');
        if ($foi && !empty($r['request_id'])) faMarcarAnunciados($pdo, [(int)$r['request_id']]);
        return $foi;
    } catch (Throwable $e) {
        error_log('[fa/anunciar-um] ' . $e->getMessage());
        return false;
    }
}

/**
 * Dá o jogador pro time da proposta — o "Aprovar" do admin.
 *
 * Saiu de assignNewFaRequest pra DEVOLVER o resultado em vez de encerrar a
 * requisição: a resolução da FA inteira (faResolverLiga) chama isto em série,
 * e um jsonError no meio pararia tudo no primeiro lance recusado. As regras
 * são as mesmas nos dois caminhos, então o automático decide igual ao manual.
 *
 * @return array{ok:bool, erro?:string, status?:int, message?:string}
 */
function faAtribuirOferta(PDO $pdo, int $offerId, int $adminId): array
{
    if (!$offerId) {
        return ['ok' => false, 'erro' => 'Proposta invalida'];
    }

    $stmt = $pdo->prepare('
        SELECT o.id, o.request_id, o.team_id, o.amount, o.status,
               r.player_name, r.position, r.secondary_position, r.age, r.ovr, r.league, r.status AS request_status,
               t.city AS team_city, t.name AS team_name, COALESCE(t.moedas, 0) AS moedas
        FROM fa_request_offers o
        JOIN fa_requests r ON o.request_id = r.id
        JOIN teams t ON o.team_id = t.id
        WHERE o.id = ?
    ');
    $stmt->execute([$offerId]);
    $offer = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$offer || $offer['status'] !== 'pending' || $offer['request_status'] !== 'open') {
        return ['ok' => false, 'erro' => 'Proposta nao encontrada'];
    }
    /* Na ELITE o lance é salário em milhões, não moeda: comparar os dois
       recusava proposta legítima — um lance de 7M num time com 3 moedas era
       barrado como "sem saldo". Quem manda lá é o cap, conferido logo abaixo. */
    $nomeTime = trim($offer['team_city'] . ' ' . $offer['team_name']);
    if (!faCapAplica($pdo, (int)$offer['team_id'])
        && (int)$offer['moedas'] < (int)$offer['amount']) {
        return ['ok' => false, 'erro' => "{$nomeTime} nao tem moedas suficientes"];
    }

    if (getTeamFaWins($pdo, (int)$offer['team_id']) >= 3) {
        return ['ok' => false, 'erro' => "{$nomeTime} ja atingiu o limite de 3 contratacoes na Free Agency"];
    }

    /* ELENCO CHEIO NÃO RECEBE MAIS NINGUÉM.
       O envio da proposta já barra quem está com 15, mas entre propor e
       resolver o time pode ter enchido o elenco por trade, waiver ou por uma
       contratação anterior desta mesma resolução — e aí o jogador entrava
       como 16º. O lance é recusado e o jogador segue pro próximo maior, que é
       o mesmo caminho de quem fica sem moeda ou sem cap. */
    $stRoster = $pdo->prepare('SELECT COUNT(*) FROM players WHERE team_id = ?');
    $stRoster->execute([(int)$offer['team_id']]);
    if ((int)$stRoster->fetchColumn() >= ELENCO_MAX) {
        return ['ok' => false, 'erro' => "{$nomeTime} está com o elenco cheio (" . ELENCO_MAX . ' jogadores)'];
    }

    /* O espaço pode ter sumido entre a proposta e a aprovação — o time pode
       ter assinado outro no meio do caminho. Na ELITE o que se confere é o
       LANCE contra o espaço; fora dela, o peso do jogador na soma de OVR. */
    if (faCapAplica($pdo, (int)$offer['team_id'])) {
        $fit = faLanceCabe($pdo, (int)$offer['team_id'], (int)$offer['amount']);
        if (!$fit['cabe']) {
            return ['ok' => false, 'erro' => 'O lance de ' . (int)$offer['amount'] . 'M por '
                    . $offer['player_name'] . ' não cabe mais na folha de ' . $nomeTime . ': '
                    . capEspacoEscrito($fit['espaco'], $fit['unidade']) . '.'];
        }
    } else {
        $fit = faCap($pdo, (int)$offer['team_id'], (int)$offer['ovr']);
        if (!$fit['cabe']) {
            return ['ok' => false, 'erro' => $offer['player_name'] . ' custa ' . capValorEscrito($fit['custo'], $fit['unidade'])
                    . ' e o cap de ' . $nomeTime . ' não cobre: '
                    . capEspacoEscrito($fit['espaco'], $fit['unidade']) . '.'];
        }
    }

    $pdo->beginTransaction();
    try {
        $columns = ['team_id', 'name', 'age', 'position', 'ovr'];
        $values = [
            (int)$offer['team_id'],
            $offer['player_name'],
            (int)$offer['age'],
            $offer['position'],
            (int)$offer['ovr']
        ];

        if (columnExists($pdo, 'players', 'secondary_position')) {
            $columns[] = 'secondary_position';
            $values[] = $offer['secondary_position'] ?: null;
        }
        if (columnExists($pdo, 'players', 'seasons_in_league')) {
            $columns[] = 'seasons_in_league';
            $values[] = 0;
        }
        if (columnExists($pdo, 'players', 'role')) {
            $columns[] = 'role';
            $values[] = 'Banco';
        }
        if (columnExists($pdo, 'players', 'available_for_trade')) {
            $columns[] = 'available_for_trade';
            $values[] = 0;
        }

        /* NA ELITE O LANCE VIRA O SALÁRIO DO PRIMEIRO ANO.
           Depois dele o jogador passa a receber pela tabela de OVR, como
           todo mundo — a coluna é zerada na virada da temporada. */
        $ehElite = faCapAplica($pdo, (int)$offer['team_id']);
        if ($ehElite && (int)$offer['amount'] > 0) {
            capGarantirColunaContrato($pdo);
            $columns[] = 'contract_salary';
            $values[]  = (int)$offer['amount'];
        }

        $placeholders = implode(',', array_fill(0, count($columns), '?'));
        $stmtInsert = $pdo->prepare('INSERT INTO players (' . implode(',', $columns) . ") VALUES ({$placeholders})");
        $stmtInsert->execute($values);

        /* O PASSADO DELE VOLTA JUNTO. Dispensar apaga a linha em `players`, e
           contratar cria outra — sem isto o jogador reaparece na liga com
           "0 temporadas", como aconteceu com o Zach Randolph. */
        historicoReligarDoJogador($pdo, (int)$pdo->lastInsertId(), (string)$offer['player_name'],
                                  historicoLigaDoTime($pdo, (int)$offer['team_id']));

        /* "Acabaram as moedinhas na ELITE": lá o lance é folha salarial, e
           descontar moeda cobraria duas vezes pela mesma contratação. Nas
           outras três a moeda continua sendo o preço. */
        if (!$ehElite) {
            $stmtCoins = $pdo->prepare('UPDATE teams SET moedas = moedas - ? WHERE id = ?');
            $stmtCoins->execute([(int)$offer['amount'], (int)$offer['team_id']]);
        }

        if (columnExists($pdo, 'teams', 'fa_signings_used')) {
            $stmtSign = $pdo->prepare('UPDATE teams SET fa_signings_used = COALESCE(fa_signings_used, 0) + 1 WHERE id = ?');
            $stmtSign->execute([(int)$offer['team_id']]);
        }

        // Só onde moeda foi cobrada: na ELITE não houve débito pra registrar.
        if (!$ehElite && tableExists($pdo, 'team_coins_log')) {
            $stmtLog = $pdo->prepare('
                INSERT INTO team_coins_log (team_id, amount, reason, admin_id, created_at)
                VALUES (?, ?, ?, ?, NOW())
            ');
            $reason = 'Nova FA: ' . $offer['player_name'];
            $stmtLog->execute([(int)$offer['team_id'], -(int)$offer['amount'], $reason, $adminId]);
        }

        $stmtRequest = $pdo->prepare('UPDATE fa_requests SET status = "assigned", winner_team_id = ?, resolved_at = NOW() WHERE id = ?');
        $stmtRequest->execute([(int)$offer['team_id'], (int)$offer['request_id']]);

        $stmtOffers = $pdo->prepare('
            UPDATE fa_request_offers
            SET status = CASE WHEN id = ? THEN "accepted" ELSE "rejected" END
            WHERE request_id = ? AND status = "pending"
        ');
        $stmtOffers->execute([(int)$offer['id'], (int)$offer['request_id']]);

        // O espaço acabou de encolher: o que o time não paga mais sai da mesa.
        cancelarPropostasSemEspacoNoCap($pdo, (int)$offer['team_id']);

        $pdo->commit();
        return ['ok' => true,
                'message' => sprintf('%s agora faz parte de %s %s', $offer['player_name'], $offer['team_city'], $offer['team_name']),
                // Pro anúncio no Gameplay (faAnunciarResolucao).
                'jogador' => $offer['player_name'], 'posicao' => $offer['position'], 'ovr' => (int)$offer['ovr'],
                'time' => $nomeTime, 'valor' => (int)$offer['amount'], 'elite' => $ehElite,
                // Pro aviso avulso de quem aprova uma proposta de cada vez.
                'league' => $offer['league'], 'request_id' => (int)$offer['request_id']];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[fa/atribuir] ' . $e->getMessage());
        return ['ok' => false, 'erro' => 'Erro ao aprovar solicitacao.', 'status' => 500];
    }
}

/**
 * RESOLVE A FREE AGENCY DA LIGA INTEIRA — o "Resolver FA" e o fechamento.
 *
 * Cada jogador vai pro melhor lance que passar nas regras do "Aprovar"
 * (moedas, limite de 3 contratações, elenco cheio, cap na ELITE), na ordem
 * oficial de faOrdenarPropostas. Lance barrado é recusado e o próximo é
 * tentado. Jogador sem lance válido — ou sem lance nenhum — fica recusado,
 * com os lances dele. Nada é apagado, tudo fica no histórico.
 *
 * ── A ORDEM, E POR QUE ELA MUDOU (01/12/2026) ────────────────────────
 *
 * Antes isto era uma fila só: os jogadores eram resolvidos do MAIOR LANCE
 * pro menor, e cada time ia gastando o que tinha conforme a fila chegava
 * nele. O efeito era o time perder o alvo que mais queria por causa do
 * lance DE OUTRO time.
 *
 * Aconteceu na ELITE em 30/11/2026. O Louisville Shuffle tinha 11M e três
 * alvos: Kiki (9M, P1), Leavell (2M, P1) e Gerald (2M, P3). O Gerald subiu
 * na fila porque o Colorado Goats ofereceu 4M nele — então o Shuffle levou
 * Kiki + Gerald, zerou a folha, e o Leavell, que ele marcou como P1 e onde
 * era o ÚNICO interessado, ficou sem ninguém. Mesma coisa no Atlanta
 * Slimmers: gastou os 4M de espaço em dois P2 e perdeu Detlef e Catledge,
 * os dois P1, os dois sem concorrência. Sete jogadores da rodada ficaram
 * sem time tendo lance na mesa.
 *
 * Agora são RODADAS, e a prioridade do time decide o que ele faz com o
 * dinheiro dele:
 *
 *   1. cada jogador em aberto fica com o melhor lance de quem ainda tem
 *      como assinar (a disputa entre times não mudou: manda o lance, e
 *      faOrdenarPropostas desempata);
 *   2. cada time olha o que está segurando, põe na SUA ordem de prioridade
 *      e gasta até onde dá — o que não couber ele solta;
 *   3. o que foi confirmado assina de verdade; o que foi solto volta pro
 *      próximo da fila daquele jogador, e roda de novo.
 *
 * No exemplo acima o Shuffle passa a segurar Kiki e Leavell (os dois P1,
 * 11M exatos) e solta o Gerald, que vai pro Goats ou pro Archers — que é o
 * que os dois GMs esperavam.
 *
 * Quem decide se a assinatura vale continua sendo faAtribuirOferta, contra
 * o banco. Aqui só se decide a ORDEM; se a conta não fechar na hora de
 * assinar, o lance cai e a rodada seguinte reaproveita o jogador.
 *
 * @return array{contratados:string[], sem_vencedor:string[], recusados:string[],
 *               recusados_det:array[], detalhes:array[]}
 */
function faResolverLiga(PDO $pdo, string $league, int $adminId): array
{
    $league = strtoupper(trim($league));
    $st = $pdo->prepare("SELECT r.id AS request_id, r.player_name,
                                o.id, o.team_id, o.amount, o.priority, o.created_at,
                                TRIM(CONCAT(COALESCE(t.city,''),' ',COALESCE(t.name,''))) AS team_name
                           FROM fa_requests r
                      LEFT JOIN fa_request_offers o ON o.request_id = r.id AND o.status = 'pending'
                      LEFT JOIN teams t ON t.id = o.team_id
                          WHERE r.league = ? AND r.status = 'open'");
    $st->execute([$league]);

    $pedidos = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $rid = (int)$l['request_id'];
        $pedidos[$rid] ??= ['nome' => $l['player_name'], 'ofertas' => []];
        if ($l['id']) {
            $pedidos[$rid]['ofertas'][] = [
                'id' => (int)$l['id'], 'team_id' => (int)$l['team_id'], 'team_name' => $l['team_name'],
                'amount' => (int)$l['amount'], 'priority' => (int)$l['priority'], 'created_at' => $l['created_at'],
            ];
        }
    }

    // A ordem da disputa de cada jogador é calculada uma vez: ela não muda
    // durante a resolução, só quem ainda está de pé é que muda.
    $disputa = [];
    foreach ($pedidos as $rid => $p) $disputa[$rid] = faOrdenarPropostas($pdo, $p['ofertas'], $league);

    $aindaPendente = $pdo->prepare("SELECT status FROM fa_request_offers WHERE id = ?");
    $recusarOferta = $pdo->prepare("UPDATE fa_request_offers SET status = 'rejected' WHERE id = ? AND status = 'pending'");
    $recusarResto  = $pdo->prepare("UPDATE fa_request_offers SET status = 'rejected' WHERE request_id = ? AND status = 'pending'");
    $fecharPedido  = $pdo->prepare("UPDATE fa_requests SET status = 'rejected', resolved_at = NOW() WHERE id = ? AND status = 'open'");

    $contratados = []; $semVencedor = []; $recusados = []; $recusadosDet = []; $detalhes = [];
    $solto  = [];                       // "rid:time" => o time não persegue mais este jogador
    $abertos = array_keys($pedidos);

    /* NINGUÉM ASSINA ATÉ A DISTRIBUIÇÃO PARAR DE MUDAR.

       Até 15/12 o passo 3 assinava a cada rodada, e uma vaga gasta numa
       rodada não voltava mais. Foi o que tirou o Victor Alexander do Houston
       Parfums na ELITE (14/12): o Parfums tinha espaço pra um pivô e marcou
       Victor como P1 e Fernando Martin como P2. Na 1ª rodada o Victor estava
       com o Calgary (lance maior), então o Parfums assinou o Fernando — o
       melhor que segurava naquela hora. Na rodada seguinte o Calgary soltou
       o Victor, ele caiu pro Parfums, e o Parfums não tinha mais vaga. O P1
       ficou sem time e o P2 foi contratado.

       Agora as rodadas são só de PROPOSTA: cada time segura o que cabe na
       ordem dele e solta o resto, e um P1 que chega depois desaloja o P2 que
       já estava seguro. Quando ninguém solta mais nada, aí sim todo mundo
       assina de uma vez. Se uma assinatura falhar contra o banco, aquele
       lance cai e a proposta recomeça com o que sobrou. */
    $guarda = 0;
    while ($abertos && $guarda++ < 500) {
        // A capacidade só muda quando alguém assina; numa fase de proposta
        // ela é a mesma do começo ao fim.
        $capacidade = [];
        $aConfirmar = [];
        $passos = 0;
        while ($abertos && $passos++ < 5000) {
            /* 1) QUEM ESTÁ SEGURANDO CADA JOGADOR: o melhor lance entre os
                  que ainda têm como assinar. */
            $segurando = [];
            $semNinguem = [];
            foreach ($abertos as $rid) {
                $escolhido = null;
                foreach ($disputa[$rid] as $o) {
                    $tid = (int)$o['team_id'];
                    if (isset($solto[$rid . ':' . $tid])) continue;
                    $aindaPendente->execute([$o['id']]);
                    if ($aindaPendente->fetchColumn() !== 'pending') continue;
                    $capacidade[$tid] ??= faCapacidadeDoTime($pdo, $tid);
                    if (!faCapacidadeCobre($capacidade[$tid], $o)) continue;
                    $escolhido = $o;
                    break;
                }
                if ($escolhido === null) $semNinguem[] = $rid;
                else $segurando[$rid] = $escolhido;
            }

            /* Sem nenhum lance de pé, o jogador fecha sem vencedor. Não é o
               mesmo que "ninguém quis": pode ser que todo mundo que quis já
               tenha enchido o elenco ou a folha. E é definitivo: lance solto
               não volta, e a capacidade só diminui. */
            foreach ($semNinguem as $rid) {
                $recusarResto->execute([$rid]);
                $fecharPedido->execute([$rid]);
                $semVencedor[] = $pedidos[$rid]['nome'];
            }
            $abertos = array_values(array_diff($abertos, $semNinguem));
            if (!$segurando) { $aConfirmar = []; break; }

            /* 2) CADA TIME GASTA O QUE TEM NA ORDEM DELE: P1 primeiro, e entre
                  iguais o lance maior, depois o mais antigo. O que não couber
                  é solto — de vez, senão o laço devolveria o mesmo jogador pro
                  mesmo time pra sempre. */
            $porTime = [];
            foreach ($segurando as $rid => $o) $porTime[(int)$o['team_id']][] = $rid;

            $aConfirmar = []; $soltouAlgo = false;
            foreach ($porTime as $tid => $rids) {
                usort($rids, function ($a, $b) use ($segurando) {
                    $oa = $segurando[$a]; $ob = $segurando[$b];
                    if ($oa['priority'] !== $ob['priority']) return $oa['priority'] <=> $ob['priority'];
                    if ($oa['amount']   !== $ob['amount'])   return $ob['amount']   <=> $oa['amount'];
                    return strcmp((string)$oa['created_at'], (string)$ob['created_at']);
                });
                $cap = $capacidade[$tid];
                foreach ($rids as $rid) {
                    $o = $segurando[$rid];
                    if (faCapacidadeCobre($cap, $o)) {
                        $aConfirmar[$rid] = $o;
                        $cap = faCapacidadeGasta($cap, $o);
                    } else {
                        $solto[$rid . ':' . $tid] = true;
                        $soltouAlgo = true;
                    }
                }
            }
            if (!$soltouAlgo) break;   // estável: ninguém solta mais nada
        }
        if (!$aConfirmar) break;

        // 3) Parou de mudar: agora assina de verdade, contra o banco.
        $falhou = false;
        foreach ($aConfirmar as $rid => $o) {
            $r = faAtribuirOferta($pdo, (int)$o['id'], $adminId);
            if ($r['ok']) {
                $contratados[] = $r['message'];
                $detalhes[] = $r;
                $abertos = array_values(array_diff($abertos, [$rid]));
                continue;
            }
            /* Não coube na hora H. O lance cai, o jogador continua aberto e
               a proposta recomeça sem ele.

               O motivo vai ESTRUTURADO além da frase pronta: o anúncio no
               Gameplay monta a linha do jeito dele, e a mensagem de erro já
               começa com o nome do time — concatenar as duas repetia o nome
               duas vezes na mesma linha. */
            $recusarOferta->execute([$o['id']]);
            $solto[$rid . ':' . (int)$o['team_id']] = true;
            $falhou = true;
            $recusados[] = "{$pedidos[$rid]['nome']} — {$o['team_name']}: {$r['erro']}";
            $recusadosDet[] = ['jogador' => $pedidos[$rid]['nome'], 'time' => $o['team_name'],
                               'valor' => (int)$o['amount'], 'motivo' => $r['erro']];
        }
        if (!$falhou) break;   // todo mundo que segurava assinou
    }

    /* Sobrou aberto com o laço travado (não deve acontecer, mas se
       acontecer o jogador não pode ficar 'open' pra sempre). */
    foreach ($abertos as $rid) {
        $recusarResto->execute([$rid]);
        $fecharPedido->execute([$rid]);
        $semVencedor[] = $pedidos[$rid]['nome'];
    }

    return ['contratados' => $contratados, 'sem_vencedor' => $semVencedor, 'recusados' => $recusados,
            'recusados_det' => $recusadosDet, 'detalhes' => $detalhes];
}

/**
 * O QUE UM TIME AINDA PODE ASSINAR NESTA FREE AGENCY.
 *
 * Lido do banco, não acumulado em memória: entre uma rodada e outra o time
 * pode ter assinado alguém, e é o banco que sabe.
 *
 * São três tetos ao mesmo tempo — as 3 contratações da FA, o tamanho do
 * elenco e o dinheiro (espaço na folha na ELITE, moedas fora dela). O
 * terceiro é só uma ESTIMATIVA pra decidir ordem: quem decide de verdade é
 * faAtribuirOferta, contra o banco, na hora de assinar.
 *
 * @return array{vagas:int, dinheiro:int, cap:bool}
 */
function faCapacidadeDoTime(PDO $pdo, int $teamId): array
{
    $assinaturas = max(0, 3 - getTeamFaWins($pdo, $teamId));

    $st = $pdo->prepare('SELECT COUNT(*) FROM players WHERE team_id = ?');
    $st->execute([$teamId]);
    $noElenco = max(0, ELENCO_MAX - (int)$st->fetchColumn());

    $ehCap = faCapAplica($pdo, $teamId);
    if ($ehCap) {
        $dinheiro = faEspacoNoCap($pdo, $teamId);
        // Sem conseguir ler o espaço, não inventa limite: deixa passar e
        // quem barra é a conferência real do faAtribuirOferta.
        if ($dinheiro === null) $dinheiro = PHP_INT_MAX;
    } else {
        $st = $pdo->prepare('SELECT COALESCE(moedas,0) FROM teams WHERE id = ?');
        $st->execute([$teamId]);
        $dinheiro = (int)$st->fetchColumn();
    }

    return ['vagas' => min($assinaturas, $noElenco), 'dinheiro' => (int)$dinheiro, 'cap' => $ehCap];
}

/** Esse lance cabe no que sobrou? */
function faCapacidadeCobre(array $cap, array $oferta): bool
{
    return $cap['vagas'] > 0 && $cap['dinheiro'] >= (int)$oferta['amount'];
}

/** O que sobra depois de gastar com esse lance. */
function faCapacidadeGasta(array $cap, array $oferta): array
{
    $cap['vagas']--;
    $cap['dinheiro'] -= (int)$oferta['amount'];
    return $cap;
}

/**
 * Anuncia no Gameplay da liga que a Free Agency foi resolvida.
 *
 * Vale pros dois caminhos — fechar a FA e o botão "Resolver FA" —, porque os
 * dois passam pela mesma ação. Sem nada resolvido, fica quieto: "a FA foi
 * resolvida, ninguém levou ninguém e não havia lance" não é notícia.
 *
 * Tipo 'manual': sai mesmo fora da janela de horário do bot, como os avisos
 * que o admin dispara na mão. Nunca derruba a resolução.
 */
function faAnunciarResolucao(PDO $pdo, string $league, array $res): bool
{
    require_once __DIR__ . '/../backend/fa_anuncio.php';

    /* O QUE VAI NO AVISO NÃO É O QUE ESTE CLIQUE FEZ.
     *
     * É tudo que já foi resolvido e ainda não foi anunciado — porque aprovar
     * proposta um a um é o caminho normal do admin e não dispara mensagem
     * nenhuma (seriam sete no grupo). Só os motivos das recusas vêm da
     * rodada: eles existem na memória de quem tentou atribuir, e não no
     * banco. */
    $pendente = faPendenteDeAnuncio($pdo, $league);
    $res['detalhes']     = $pendente['contratados'];
    $res['sem_vencedor'] = $pendente['sem_vencedor'];

    if (!$pendente['contratados'] && !$pendente['sem_vencedor'] && empty($res['recusados_det'])) {
        return false;
    }
    try {
        require_once __DIR__ . '/../backend/leilao_bot.php';   // botGrupoDaCerimonia + whatsapp
        $grupo = botGrupoDaCerimonia($pdo, $league);
        if (!$grupo) return false;

        $txt = faTextoDaResolucao($league, $res);
        $foi = whatsappEnfileirar($pdo, (string)$grupo, $txt, true, 'manual');
        /* Carimba SÓ se entrou na fila: falhando, o próximo "Resolver FA"
           tenta de novo com os mesmos jogadores, em vez de engolir o aviso. */
        if ($foi) faMarcarAnunciados($pdo, $pendente['ids']);
        return $foi;
    } catch (Throwable $e) {
        error_log('[fa/anunciar] ' . $e->getMessage());
        return false;
    }
}

function rejectNewFaRequest(PDO $pdo, array $body): void
{
    $requestId = (int)($body['request_id'] ?? 0);
    if (!$requestId) {
        jsonError('Solicitacao invalida');
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('DELETE FROM fa_request_offers WHERE request_id = ?');
        $stmt->execute([$requestId]);
        $stmt = $pdo->prepare('DELETE FROM fa_requests WHERE id = ?');
        $stmt->execute([$requestId]);
        $pdo->commit();
        jsonSuccess();
    } catch (Exception $e) {
        $pdo->rollBack();
        jsonError('Erro ao recusar solicitacao.', 500);
    }
}

/**
 * Derruba as propostas pendentes que o time não tem mais espaço pra pagar.
 *
 * Cada proposta é isolada na hora de enviar: com 60M dá pra pedir dois de
 * 40M, e é de propósito — o time sonda mais de um alvo. Mas assinar um deles
 * gasta o espaço, e a outra proposta vira promessa que o cap não cobre. Roda
 * depois de toda assinatura, nos dois fluxos de proposta.
 *
 * Cancela, não rejeita: rejeitada é decisão do admin; cancelada é o sistema
 * dizendo que a conta não fecha mais. Devolve quantas caíram.
 */
function cancelarPropostasSemEspacoNoCap(PDO $pdo, int $teamId): int
{
    if ($teamId <= 0) return 0;
    // Fora da ELITE não existe espaço pra faltar: a proposta se sustenta em
    // moeda e prioridade, e nenhuma das duas some porque o time assinou outro.
    if (!faCapAplica($pdo, $teamId)) return 0;
    $caidas = 0;

    // Fluxo novo: fa_request_offers -> fa_requests.ovr
    try {
        $st = $pdo->prepare('SELECT o.id, o.request_id, r.ovr
                             FROM fa_request_offers o
                             JOIN fa_requests r ON r.id = o.request_id
                             WHERE o.team_id = ? AND o.status = "pending" AND r.status = "open"');
        $st->execute([$teamId]);
        $mexidos = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $o) {
            // Pelo LANCE: é ele que vira salário. @see faLanceCabe
            if (faLanceCabe($pdo, $teamId, (int)$o['amount'])['cabe']) continue;
            $pdo->prepare('UPDATE fa_request_offers SET status = "canceled" WHERE id = ?')->execute([(int)$o['id']]);
            $mexidos[(int)$o['request_id']] = true;
            $caidas++;
        }
        /* Se este era o único lance, o pedido fica sem ninguém disputando —
           e aí ele some junto, em vez de esperar o Resolver FA. */
        foreach (array_keys($mexidos) as $rid) faApagarPedidoSemLance($pdo, $rid);
    } catch (Throwable $e) { error_log('cancelarPropostasSemEspacoNoCap (novo): ' . $e->getMessage()); }

    // Fluxo antigo: free_agent_offers -> free_agents.<coluna de ovr>
    try {
        $col = freeAgentOvrColumn($pdo);
        $st = $pdo->prepare("SELECT o.id, fa.{$col} AS ovr
                             FROM free_agent_offers o
                             JOIN free_agents fa ON fa.id = o.free_agent_id
                             WHERE o.team_id = ? AND o.status = 'pending'");
        $st->execute([$teamId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $o) {
            // Dispensado pesa pela TABELA: é o salário que ele vai assinar.
            if (faCap($pdo, $teamId, (int)$o['ovr'])['cabe']) continue;
            $pdo->prepare('UPDATE free_agent_offers SET status = "canceled" WHERE id = ?')->execute([(int)$o['id']]);
            $caidas++;
        }
    } catch (Throwable $e) { error_log('cancelarPropostasSemEspacoNoCap (antigo): ' . $e->getMessage()); }

    return $caidas;
}

/**
 * O espaço no cap do time e quanto cada OVR custaria nele.
 *
 * Manda a tabela inteira (40 a 99) de uma vez em vez de responder a cada
 * tecla digitada no campo de OVR: são sessenta números, e assim o formulário
 * atualiza o "custa 16M" na hora, sem ida ao servidor.
 *
 * No modo soma de OVR o custo depende do elenco atual — o reserva que não
 * entra no top custa zero — por isso a tabela é calculada por time, não
 * fixada em código.
 */
/**
 * Quem foi dispensado nesta temporada e ainda está sem time.
 *
 * Só a temporada corrente, de propósito: no jogo, dispensado de temporada
 * passada pode já ter se aposentado, e propor por um fantasma é perder a
 * vaga e as moedas. A ELITE chega aqui depois do waiver de 12h — quem foi
 * reivindicado nunca virou free agent; as outras ligas caem direto.
 *
 * Vem com o custo no cap de quem está olhando, pra lista já dizer o que
 * cabe, e com a proposta que o time já tenha feito pelo mesmo nome.
 */
/**
 * OS JOGADORES SOLICITADOS — e só eles.
 *
 * Esta lista já foi "os dispensados da temporada + os pedidos". Deixou de ser
 * em 30/09/2026, a pedido dele: dispensado tem fila própria (a tela de
 * Dispensas, onde se reivindica dentro do prazo), e mostrá-lo aqui também
 * dava duas filas pro mesmo jogador — quem desse lance no lugar errado
 * perdia a vez sem entender por quê.
 *
 * Aqui fica só o que alguém pediu pelo botão "Solicitar Jogador": jogador que
 * não está em lista nenhuma e que a liga vai disputar do zero.
 *
 * Eles continuam vindo marcados com `pedido = 1`. Hoje isso é sempre verdade,
 * mas a tela usa o campo pra escolher o caminho do lance (fa_request_offers,
 * e não free_agent_offers) — tirar o campo seria mexer nessa escolha de graça.
 */
function listPedidosDaFreeAgency(PDO $pdo, ?string $league, ?int $teamId): void
{
    if (!$league) {
        jsonSuccess(['temporada' => null, 'jogadores' => []]);
    }

    /* A temporada não filtra nada aqui — pedido aberto é pedido aberto. Ela
       vem junto só porque o subtítulo da tela mostra o ano. */
    $temporada = resolveCurrentSeason($pdo, $league);

    $jogadores = [];
    try {
        $stR = $pdo->prepare("
            SELECT r.id, r.player_name AS name, r.age, r.position, r.secondary_position, r.ovr,
                   /* QUEM PEDIU NÃO VEM. O card não mostra mais dono nenhum:
                      pedir já obriga a dar lance, e o nome ficava cobrando de
                      um GM uma intenção que ele podia ter cancelado minutos
                      depois. Sem leitor, a coluna só gastava um EXISTS por
                      linha — e o JOIN com teams some junto. */
                   r.created_at AS waived_at,
                   (SELECT COUNT(*) FROM fa_request_offers o
                     WHERE o.request_id = r.id AND o.status = 'pending') AS propostas
            FROM fa_requests r
            WHERE r.league = ? AND r.status = 'open'
            ORDER BY r.ovr DESC, r.player_name ASC");
        $stR->execute([$league]);
        foreach ($stR->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $r['pedido'] = 1;
            $r['propostas'] = (int)$r['propostas'];
            $jogadores[] = $r;
        }
    } catch (Throwable $e) {
        error_log('[fa/pedidos] ' . $e->getMessage());
    }
    // Proposta que o time já fez, casada pelo nome normalizado — é assim que
    // o fluxo de pedido agrupa, então é assim que ele reconhece o que é seu.
    $jaPedi = [];
    if ($teamId) {
        try {
            /* A PRIORIDADE VEM JUNTO DO VALOR. Sem ela, o formulário reabria
               com "Média" marcada por ser o `selected` do HTML, e quem tinha
               posto Alta perdia a prioridade sem ver — do mesmo jeito que
               perdia o valor. @see abrirPedido em js/free-agency.js */
            $stP = $pdo->prepare('SELECT r.normalized_name, o.amount, o.priority
                                  FROM fa_request_offers o
                                  JOIN fa_requests r ON r.id = o.request_id
                                  WHERE o.team_id = ? AND o.status = "pending" AND r.status = "open"');
            $stP->execute([$teamId]);
            foreach ($stP->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $jaPedi[$r['normalized_name']] = ['amount' => (int)$r['amount'],
                                                 'priority' => (int)$r['priority']];
            }
        } catch (Throwable $e) {}
    }

    foreach ($jogadores as &$j) {
        $j['ovr'] = (int)$j['ovr'];
        $j['age'] = (int)$j['age'];
        $j['pedido'] = !empty($j['pedido']) ? 1 : 0;
        $j['propostas'] = (int)($j['propostas'] ?? 0);
        /* NA ELITE O CARD NAO DIZ MAIS QUANTO O JOGADOR CUSTA — porque nao
           ha mais custo fixo: desde 05/10/2026 o lance e livre a partir de
           2M, e quem ocupa a folha e o que o time ofereceu. Dizer "custa 35M"
           pela tabela de OVR seria anunciar um preco que ninguem paga, e o
           "nao cabe" barraria um lance que cabe. O espaco continua a vista no
           formulario do lance. Fora da ELITE nada muda: la o peso E o jogador. */
        $fit = ($teamId && !faCapAplica($pdo, $teamId)) ? faCap($pdo, $teamId, $j['ovr']) : null;
        $j['cap_custo']   = $fit['custo'] ?? null;
        $j['cap_cabe']    = $fit['cabe'] ?? true;
        $j['cap_unidade'] = $fit['unidade'] ?? 'M';
        $meu = $jaPedi[normalizeFaPlayerName($j['name'])] ?? null;
        $j['minha_proposta']   = $meu['amount'] ?? null;
        $j['minha_prioridade'] = $meu['priority'] ?? null;
    }
    unset($j);

    jsonSuccess(['temporada' => $temporada, 'league' => $league, 'jogadores' => $jogadores]);
}

/**
 * O QUE O TIME JÁ COMPROMETEU COM AS PROPOSTAS QUE ESTÃO EM PÉ.
 *
 * Pedido vindo do grupo pelo Kleber (15/10/2026): na hora de propor, o
 * GM quer ver como o cap dele fica — e ele mesmo levantou o problema de
 * simular um jogador de cada vez. Até aqui cada lance era conferido
 * contra o espaço de HOJE, ignorando os outros lances do próprio time:
 * com 25M de espaço dava pra ter três propostas de 20M em pé, todas
 * aprovadas pela validação, e o estouro só aparecia quando o admin
 * fechasse a segunda.
 *
 * É o PIOR CASO, não uma previsão: ninguém leva todas as propostas que
 * faz. A tela diz isso com todas as letras — o número serve pra saber
 * quanto ainda dá pra prometer sem risco, não quanto se vai gastar.
 *
 * ── O CUSTO DE CADA PROPOSTA NÃO É SEMPRE O LANCE ────────────────────
 *
 * Na ELITE, pedido de Free Agency: o lance É o salário do primeiro ano,
 * então o custo é o próprio valor. Mas no DISPENSADO o lance só decide
 * quem leva — ele assina pela tabela de OVR (regra de 05/10/2026), e um
 * 95 arrematado por 3M entra custando 44M. Somar lances ali esconderia
 * exatamente o estouro que esta conta existe pra mostrar.
 *
 * Fora da ELITE o cap é soma dos CAP_TOP_N melhores, e aí comprometido
 * NÃO É SOMA: dois reservas de 70 podem custar zero juntos, porque
 * nenhum entra no top. A conta certa é refazer o top com todos os
 * candidatos dentro de uma vez e ver quanto subiu.
 *
 * @return array{total:int, itens:array<array{chave:string,nome:string,custo:int}>}
 */
function faComprometido(PDO $pdo, int $teamId, string $modo): array
{
    $vazio = ['total' => 0, 'itens' => []];
    if ($teamId <= 0) return $vazio;

    $ovrCol = freeAgentOvrColumn($pdo);
    $alvos = [];   // chave => [nome, ovr, lance]

    try {
        $st = $pdo->prepare('SELECT r.id, r.player_name, r.ovr, o.amount
                                FROM fa_request_offers o
                                JOIN fa_requests r ON r.id = o.request_id
                               WHERE o.team_id = ? AND o.status = "pending"
                                 AND r.status = "open" AND o.amount > 0');
        $st->execute([$teamId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $alvos['fa:' . (int)$r['id']] = [$r['player_name'], (int)$r['ovr'], (int)$r['amount']];
        }
    } catch (Throwable $e) { error_log('[fa/comprometido] pedidos: ' . $e->getMessage()); }

    try {
        $st = $pdo->prepare("SELECT fa.id, fa.name, fa.{$ovrCol} AS ovr, o.amount
                                FROM free_agent_offers o
                                JOIN free_agents fa ON fa.id = o.free_agent_id
                               WHERE o.team_id = ? AND o.status = 'pending'
                                 AND fa.status = 'open' AND o.amount > 0");
        $st->execute([$teamId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $alvos['disp:' . (int)$r['id']] = [$r['name'], (int)$r['ovr'], (int)$r['amount']];
        }
    } catch (Throwable $e) { error_log('[fa/comprometido] dispensados: ' . $e->getMessage()); }

    if (!$alvos) return $vazio;

    /* O elenco de hoje, que é a base das duas contas. */
    $ovrs = [];
    if ($modo !== 'salary') {
        try {
            $st = $pdo->prepare('SELECT ovr FROM players WHERE team_id = ? ORDER BY ovr DESC');
            $st->execute([$teamId]);
            $ovrs = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        } catch (Throwable $e) { return $vazio; }
    }

    /* QUANTO CUSTA LEVAR ESTE CONJUNTO, seja ele qual for.
       Fechada como função porque roda mais de uma vez: uma com todas e
       uma por proposta, tirando ela da lista. É disso que a tela precisa
       pra responder certo quando o GM EDITA um lance que já existe — sem
       o "sem este", ela contaria a proposta velha e a nova ao mesmo
       tempo e diria que não cabe. */
    $custoDoConjunto = function (array $conj) use ($modo, $ovrs): int {
        if ($modo === 'salary') {
            $t = 0;
            foreach ($conj as $chave => [$nome, $ovr, $lance]) {
                /* Pedido de FA: o lance é o salário. Dispensado: tabela de OVR. */
                $t += str_starts_with($chave, 'fa:') ? $lance : capOvrSalary($ovr);
            }
            return $t;
        }
        $antes = array_sum(array_slice($ovrs, 0, CAP_TOP_N));
        $com = $ovrs;
        foreach ($conj as [$nome, $ovr, $lance]) $com[] = $ovr;
        rsort($com);
        return array_sum(array_slice($com, 0, CAP_TOP_N)) - $antes;
    };

    $total = $custoDoConjunto($alvos);
    $itens = [];
    foreach ($alvos as $chave => [$nome, $ovr, $lance]) {
        $semEle = $alvos;
        unset($semEle[$chave]);
        $itens[] = [
            'chave' => $chave,
            'nome'  => $nome,
            /* O que ELE sozinho acrescenta ao que já estava prometido. Em
               soma de OVR isso não é o custo dele isolado: dois reservas de
               70 custam zero cada um sozinho e zero juntos, mas o segundo
               craque de 90 custa menos que o primeiro. */
            'custo' => $total - $custoDoConjunto($semEle),
            'sem'   => $custoDoConjunto($semEle),
        ];
    }

    return ['total' => $total, 'itens' => $itens];
}

function capEspacoDoTime(PDO $pdo, ?int $teamId): void
{
    if (!$teamId) {
        jsonSuccess(['espaco' => null, 'unidade' => 'M', 'custo_por_ovr' => []]);
    }
    /* O AVISO DE CAP VALE NAS QUATRO LIGAS.
       Ele saía daqui com espaço nulo fora da ELITE e a tela escondia tudo
       — mas `capCabeNoTime` sempre soube responder no modo soma de OVR, e
       o próprio JS já tinha a ramificação pronta e morta. O GM da NEXT
       mandava proposta sem nenhum aviso de cap até o admin recusar. */
    $base = capCabeNoTime($pdo, $teamId, 80);
    $tabela = [];
    for ($ovr = 40; $ovr <= 99; $ovr++) {
        $tabela[$ovr] = capCabeNoTime($pdo, $teamId, $ovr)['custo'];
    }

    $modo = (string)($base['modo'] ?? 'salary');
    $comp = faComprometido($pdo, (int)$teamId, $modo);

    /* A FOLHA DE HOJE, pra tela poder escrever "de X vai pra Y" em vez de
       só o espaço que sobra — era o que o Kleber pediu com "como vai
       ficar". Na ELITE é a folha; nas outras, a soma do top. */
    $folha = null; $teto = null;
    try {
        if ($modo === 'salary') {
            $r = getTeamCapSummary($pdo, (int)$teamId);
            $folha = (int)$r['payroll']; $teto = (int)$r['cap_max'];
        } else {
            $folha = topOvrCap($pdo, (int)$teamId);
            $teto  = $folha + (int)$base['espaco'];
        }
    } catch (Throwable $e) { error_log('[fa/cap] folha: ' . $e->getMessage()); }

    $elenco = 0;
    try {
        $st = $pdo->prepare('SELECT COUNT(*) FROM players WHERE team_id = ?');
        $st->execute([(int)$teamId]);
        $elenco = (int)$st->fetchColumn();
    } catch (Throwable $e) { error_log('[fa/cap] elenco: ' . $e->getMessage()); }

    jsonSuccess([
        'espaco'        => $base['espaco'],
        'unidade'       => $base['unidade'],
        'modo'          => $modo,
        // O piso do lance vai junto pra tela avisar antes de o GM enviar.
        'lance_minimo'  => FA_LANCE_MINIMO_ELITE,
        'custo_por_ovr' => $tabela,
        'folha'         => $folha,
        'teto'          => $teto,
        'elenco'        => $elenco,
        'elenco_max'    => ELENCO_MAX,
        'comprometido'  => $comp['total'],
        'propostas'     => $comp['itens'],
    ]);
}

function getTeamFaWins(PDO $pdo, int $teamId): int
{
    if ($teamId <= 0) {
        return 0;
    }

    try {
        if (columnExists($pdo, 'teams', 'fa_signings_used')) {
            $stmt = $pdo->prepare('SELECT COALESCE(fa_signings_used, 0) FROM teams WHERE id = ?');
            $stmt->execute([$teamId]);
            return (int)($stmt->fetchColumn() ?? 0);
        }
    } catch (Exception $e) {
        // fallback below
    }

    try {
        /* Só as desta edição. Sem o recorte, este plano B contava a vida
           inteira do time — 37 contratações num caso — e o limite de 3 da
           FA barraria todo mundo pra sempre. */
        $stmt = $pdo->prepare('
            SELECT COUNT(*) FROM fa_requests r
            WHERE r.winner_team_id = ? AND r.status = "assigned"
              AND r.season_id IN (SELECT id FROM seasons WHERE sprint_id =
                  (SELECT id FROM sprints WHERE league = r.league AND status = "active"
                   ORDER BY id DESC LIMIT 1))');
        $stmt->execute([$teamId]);
        return (int)$stmt->fetchColumn();
    } catch (Exception $e) {
        return 0;
    }
}

function updateNewFaOffer(PDO $pdo, array $body, ?int $teamId, int $teamCoins): void
{
    if (!$teamId) {
        jsonError('Voce precisa ter um time');
    }

    $offerId  = (int)($body['offer_id'] ?? 0);
    $amount   = (int)($body['amount'] ?? 0);
    $priority = max(1, min(3, (int)($body['priority'] ?? 2)));
    if (!$offerId) {
        jsonError('Proposta invalida');
    }
    if ($amount <= 0) {
        jsonError('Valor invalido');
    }
    // Editar a proposta passa pela mesma régua de criá-la: na ELITE, teto da
    // média salarial e espaço no cap; nas outras, moeda.
    if (faCapAplica($pdo, (int)$teamId)) {
        if ($amount < FA_LANCE_MINIMO_ELITE) {
            jsonError('O lance mínimo da Free Agency é ' . FA_LANCE_MINIMO_ELITE . 'M.');
        }
        $ligaDoTime = faLigaDoTime($pdo, (int)$teamId);
        $teto = capMediaSalarialDaLiga($pdo, $ligaDoTime);
        if ($teto > 0 && $amount > $teto) {
            jsonError('O lance máximo da Free Agency é ' . $teto . 'M — a média salarial da liga.');
        }
        $espaco = faEspacoNoCap($pdo, (int)$teamId);
        if ($espaco !== null && $amount > $espaco) {
            jsonError('Você tem ' . $espaco . 'M de espaço no cap, e o lance é de ' . $amount . 'M.');
        }
    } elseif ($teamCoins < $amount) {
        jsonError('Moedas insuficientes');
    }

    $stmt = $pdo->prepare('SELECT id FROM fa_request_offers WHERE id = ? AND team_id = ? AND status = "pending"');
    $stmt->execute([$offerId, $teamId]);
    if (!$stmt->fetchColumn()) {
        jsonError('Proposta nao encontrada');
    }

    $stmtUpdate = $pdo->prepare('UPDATE fa_request_offers SET amount = ?, priority = ? WHERE id = ?');
    $stmtUpdate->execute([$amount, $priority, $offerId]);
    jsonSuccess();
}

/**
 * PEDIDO SEM NENHUM LANCE NÃO FICA NA LISTA.
 *
 * O card de pedido existe pra abrigar uma disputa — tanto que quem pede é
 * obrigado a dar o primeiro lance. Quando o último lance sai, cancelado pelo
 * GM ou derrubado pelo cap, não sobrou ninguém querendo o jogador, e o card
 * vira enfeite: ocupa a lista pedindo alguém que a liga já esqueceu, até o
 * próximo "Resolver FA" passar por ele.
 *
 * Conta só o que está PENDENTE, porque lance cancelado é lance que não existe
 * mais. Era justamente aí que estava o furo: cinco pedidos da ELITE ficaram
 * parados desde 28/09 porque o cap derrubou as propostas, as linhas ficaram
 * como 'canceled', e o COUNT(*) sem filtro continuava achando que havia
 * disputa viva.
 *
 * Pedido com lance aceito ou já resolvido não passa por aqui: virou história.
 *
 * @return bool Se o pedido foi apagado.
 */
function faApagarPedidoSemLance(PDO $pdo, int $requestId): bool
{
    if ($requestId <= 0) return false;

    $st = $pdo->prepare('SELECT COUNT(*) FROM fa_request_offers
                          WHERE request_id = ? AND status IN ("pending", "accepted")');
    $st->execute([$requestId]);
    if ((int)$st->fetchColumn() > 0) return false;

    // Só pedido aberto. Assinado ou recusado é histórico, e a FK tem CASCADE —
    // apagar aqui levaria junto o registro de quem levou o jogador.
    $st = $pdo->prepare('DELETE FROM fa_requests WHERE id = ? AND status = "open"');
    $st->execute([$requestId]);
    if (!$st->rowCount()) return false;

    // Redundante onde a FK existe (ON DELETE CASCADE), necessário onde ela não
    // foi criada — a tabela nasceu sem restrição em instalação antiga.
    $pdo->prepare('DELETE FROM fa_request_offers WHERE request_id = ?')->execute([$requestId]);
    return true;
}

function cancelNewFaOffer(PDO $pdo, array $body, ?int $teamId): void
{
    if (!$teamId) {
        jsonError('Voce precisa ter um time');
    }

    $offerId = (int)($body['offer_id'] ?? 0);
    if (!$offerId) {
        jsonError('Proposta invalida');
    }

    $stmt = $pdo->prepare('SELECT request_id FROM fa_request_offers WHERE id = ? AND team_id = ? AND status = "pending"');
    $stmt->execute([$offerId, $teamId]);
    $requestId = $stmt->fetchColumn();
    if (!$requestId) {
        jsonError('Proposta nao encontrada');
    }

    $pdo->beginTransaction();
    try {
        $stmtDel = $pdo->prepare('DELETE FROM fa_request_offers WHERE id = ?');
        $stmtDel->execute([$offerId]);

        faApagarPedidoSemLance($pdo, (int)$requestId);
        $pdo->commit();
        jsonSuccess();
    } catch (Exception $e) {
        $pdo->rollBack();
        jsonError('Erro ao excluir proposta.', 500);
    }
}

// ========== POST ==========

function addPlayer(PDO $pdo, array $body): void
{
    $league = strtoupper(trim((string)($body['league'] ?? '')));
    $name = trim((string)($body['name'] ?? ''));
    $position = trim((string)($body['position'] ?? 'PG'));
    $secondary = trim((string)($body['secondary_position'] ?? ''));
    $age = (int)($body['age'] ?? 25);
    $ovr = (int)($body['ovr'] ?? 70);

    if (!$league || !$name) {
        jsonError('Dados incompletos');
    }

    $columns = ['name', 'age', 'position'];
    $values = [$name, $age, $position];

    $ovrColumn = freeAgentOvrColumn($pdo);
    $columns[] = $ovrColumn;
    $values[] = $ovr;

    $secondaryColumn = freeAgentSecondaryColumn($pdo);
    if ($secondaryColumn) {
        $columns[] = $secondaryColumn;
        $values[] = $secondary ?: null;
    }

    if (freeAgentsUseLeagueEnum($pdo)) {
        $columns[] = 'league';
        $values[] = $league;
    }

    if (columnExists($pdo, 'free_agents', 'league_id')) {
        $leagueId = resolveLeagueId($pdo, $league);
        if ($leagueId) {
            $columns[] = 'league_id';
            $values[] = $leagueId;
        }
    }

    if (columnExists($pdo, 'free_agents', 'original_team_id')) {
        $columns[] = 'original_team_id';
        $values[] = null;
    }
    if (columnExists($pdo, 'free_agents', 'original_team_name')) {
        $columns[] = 'original_team_name';
        $values[] = null;
    }

    $placeholders = implode(',', array_fill(0, count($columns), '?'));
    $stmt = $pdo->prepare('INSERT INTO free_agents (' . implode(',', $columns) . ") VALUES ({$placeholders})");
    $stmt->execute($values);

    jsonSuccess(['id' => $pdo->lastInsertId()]);
}

function removePlayer(PDO $pdo, array $body): void
{
    $player_id = (int)($body['player_id'] ?? 0);
    if (!$player_id) {
        jsonError('ID nao informado');
    }

    $stmt = $pdo->prepare('DELETE FROM free_agent_offers WHERE free_agent_id = ?');
    $stmt->execute([$player_id]);
    $stmt = $pdo->prepare('DELETE FROM free_agents WHERE id = ?');
    $stmt->execute([$player_id]);

    jsonSuccess();
}

function placeOffer(PDO $pdo, array $body, ?int $teamId, ?string $teamLeague, int $teamCoins): void
{
    ensureOfferAmountColumn($pdo);
    ensureOfferPriorityColumn($pdo);

    if (!$teamId) {
        jsonError('Voce precisa ter um time');
    }

    if (isTeamFaBanned($pdo, (int)$teamId)) {
        jsonError('Seu time est? bloqueado de usar a Free Agency nesta temporada');
    }

    $player_id = (int)($body['free_agent_id'] ?? 0);
    $amount = (int)($body['amount'] ?? 0);
    $priority = (int)($body['priority'] ?? 1);
    if ($priority < 1 || $priority > 3) {
        $priority = 1;
    }

    if (!$player_id) {
        jsonError('Dados invalidos');
    }

    // Bloqueio por per?odo fechado na liga do time
    if ($teamLeague && !getFaEnabled($pdo, $teamLeague)) {
        jsonError('O per?odo de propostas est? fechado para esta liga');
    }

    // Cancelar proposta quando amount = 0
    if ($amount === 0) {
        $stmt = $pdo->prepare('SELECT id FROM free_agent_offers WHERE free_agent_id = ? AND team_id = ? AND status = "pending"');
        $stmt->execute([$player_id, $teamId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            $del = $pdo->prepare('DELETE FROM free_agent_offers WHERE id = ?');
            $del->execute([$existing['id']]);
        }
        jsonSuccess(['canceled' => true]);
    }

    $stmt = $pdo->prepare('SELECT * FROM free_agents WHERE id = ?');
    $stmt->execute([$player_id]);
    $player = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$player) {
        jsonError('Jogador nao encontrado');
    }

    if ($teamLeague) {
        $playerLeague = $player['league'] ?? null;
        if (!$playerLeague && isset($player['league_id'])) {
            $playerLeague = resolveLeagueName($pdo, (int)$player['league_id']);
        }
        if ($playerLeague && strtoupper($playerLeague) !== strtoupper($teamLeague)) {
            jsonError('Jogador e time precisam ser da mesma liga');
        }
    }

    /*
     * NA ELITE O LANCE É EM MILHÕES, NÃO EM MOEDA — regra da liga, 30/08/2026.
     * "Acabaram as moedinhas na ELITE": o time oferece milhões e o teto é a
     * média salarial da liga. Nas outras três o lance continua em moedas.
     *
     * MAS AQUI ELE NÃO VIRA SALÁRIO (regra de 05/10/2026). O dispensado assina
     * pela TABELA de OVR, como qualquer outro; o lance serve pra decidir quem
     * leva. É o contrário da Free Agency, onde o lance É o salário do ano
     * (@see requestPlayer e FA_LANCE_MINIMO_ELITE).
     *
     * Por isso o que precisa caber na folha é o salário de tabela, e não o
     * lance: conferir o lance deixaria passar um 95 arrematado por 3M que
     * entra custando 44M e estoura o cap no dia seguinte.
     */
    if (faCapAplica($pdo, (int)$teamId)) {
        $teto = capMediaSalarialDaLiga($pdo, (string)$teamLeague);
        if ($teto > 0 && $amount > $teto) {
            jsonError('O lance máximo da Free Agency é ' . $teto . 'M — a média salarial da liga.');
        }

        $ovrDoAlvo = (int)($player[freeAgentOvrColumn($pdo)] ?? $player['ovr'] ?? 0);
        $fit = faCap($pdo, (int)$teamId, $ovrDoAlvo);
        if (!$fit['cabe']) {
            jsonError('Um jogador de ' . $ovrDoAlvo . ' OVR custa '
                . capValorEscrito($fit['custo'], $fit['unidade']) . ' na folha, e '
                . capEspacoEscrito($fit['espaco'], $fit['unidade']) . '.');
        }
    } elseif ($teamCoins < $amount) {
        jsonError('Moedas insuficientes');
    }

    $stmt = $pdo->prepare('SELECT id FROM free_agent_offers WHERE free_agent_id = ? AND team_id = ?');
    $stmt->execute([$player_id, $teamId]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($amount > 0 && !$existing) {
        // Bloqueia só se o elenco já está literalmente cheio (sem vagas).
        // O time pode enviar várias propostas simultâneas; a validação de quantos
        // pode GANHAR é feita no momento da aprovação (approveOffer).
        $stmtRoster = $pdo->prepare('SELECT COUNT(*) FROM players WHERE team_id = ?');
        $stmtRoster->execute([$teamId]);
        $rosterCount = (int)$stmtRoster->fetchColumn();

        if ($rosterCount >= ELENCO_MAX) {
            jsonError('Elenco cheio (' . ELENCO_MAX . ' jogadores). Dispense um jogador antes de enviar propostas.');
        }
    }

    if (!$existing) {
        // Limite de propostas pendentes adicionais (seguran?a existente)
        $stmtLimit = $pdo->prepare('SELECT COUNT(*) FROM free_agent_offers WHERE team_id = ? AND status = "pending"');
        $stmtLimit->execute([$teamId]);
        $pendingCount = (int)$stmtLimit->fetchColumn();
        if ($pendingCount >= 10) {
            jsonError('Limite de 10 propostas pendentes por time');
        }

        $stmt = $pdo->prepare('INSERT INTO free_agent_offers (free_agent_id, team_id, amount, priority, status, created_at) VALUES (?, ?, ?, ?, "pending", NOW())');
        $stmt->execute([$player_id, $teamId, $amount, $priority]);
    } else {
        $stmt = $pdo->prepare('UPDATE free_agent_offers SET amount = ?, priority = ?, status = "pending", updated_at = NOW() WHERE id = ?');
        $stmt->execute([$amount, $priority, $existing['id']]);
    }

    jsonSuccess(['success' => true]);
}

function approveOffer(PDO $pdo, array $body, int $adminId): void
{
    ensureOfferAmountColumn($pdo);

    $offer_id = (int)($body['offer_id'] ?? 0);
    if (!$offer_id) {
        jsonError('Proposta invalida');
    }

    $ovrColumn = freeAgentOvrColumn($pdo);
    $secondaryColumn = freeAgentSecondaryColumn($pdo);
    $secondarySelect = $secondaryColumn ? "fa.{$secondaryColumn}" : "NULL";
    $selectLeague = columnExists($pdo, 'free_agents', 'league') ? ', fa.league' : '';
    $stmt = $pdo->prepare("
        SELECT fao.id, fao.free_agent_id, fao.team_id, fao.amount, fao.status,
               fa.name AS player_name, fa.age, fa.position, {$secondarySelect} AS secondary_position, fa.{$ovrColumn} AS ovr{$selectLeague},
               t.city AS team_city, t.name AS team_name, COALESCE(t.moedas, 0) AS moedas
        FROM free_agent_offers fao
        JOIN free_agents fa ON fao.free_agent_id = fa.id
        JOIN teams t ON fao.team_id = t.id
        WHERE fao.id = ?
    ");
    $stmt->execute([$offer_id]);
    $offer = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$offer || $offer['status'] !== 'pending') {
        jsonError('Proposta nao encontrada');
    }

    /* Na ELITE o lance é salário em milhões, não moeda: comparar os dois
       recusava proposta legítima — um lance de 7M num time com 3 moedas era
       barrado como "sem saldo". Quem manda lá é o cap, conferido logo abaixo. */
    if (!faCapAplica($pdo, (int)$offer['team_id'])
        && (int)$offer['moedas'] < (int)$offer['amount']) {
        jsonError('Time nao tem moedas suficientes');
    }

    /* Elenco cheio não recebe mais ninguém: o time pode ter enchido entre a
       proposta e a aprovação (trade, waiver, outra assinatura). O aviso abaixo
       já existia DEPOIS de assinar, cancelando as outras propostas — faltava
       barrar a que estava sendo aprovada. */
    $stRoster = $pdo->prepare('SELECT COUNT(*) FROM players WHERE team_id = ?');
    $stRoster->execute([(int)$offer['team_id']]);
    if ((int)$stRoster->fetchColumn() >= ELENCO_MAX) {
        jsonError(trim($offer['team_city'] . ' ' . $offer['team_name'])
            . ' está com o elenco cheio (' . ELENCO_MAX . ' jogadores). Dispense alguém antes de aprovar.');
    }

    // Quem mais estava na disputa — precisa ser lido ANTES, porque o UPDATE
    // abaixo já muda todas essas propostas pra "rejected".
    $perdedores = [];
    try {
        $stPerd = $pdo->prepare('SELECT DISTINCT team_id FROM free_agent_offers WHERE free_agent_id = ? AND status = "pending" AND team_id <> ?');
        $stPerd->execute([(int)$offer['free_agent_id'], (int)$offer['team_id']]);
        $perdedores = array_map('intval', $stPerd->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) {
        error_log('approveOffer perdedores: ' . $e->getMessage());
    }

    $pdo->beginTransaction();
    try {
        $columns = ['team_id', 'name', 'age', 'position', 'ovr'];
        $values = [
            (int)$offer['team_id'],
            $offer['player_name'],
            (int)$offer['age'],
            $offer['position'],
            (int)$offer['ovr']
        ];

        if (columnExists($pdo, 'players', 'secondary_position')) {
            $columns[] = 'secondary_position';
            $values[] = $offer['secondary_position'];
        }
        if (columnExists($pdo, 'players', 'seasons_in_league')) {
            $columns[] = 'seasons_in_league';
            $values[] = 0;
        }
        if (columnExists($pdo, 'players', 'role')) {
            $columns[] = 'role';
            $values[] = 'Banco';
        }
        if (columnExists($pdo, 'players', 'available_for_trade')) {
            $columns[] = 'available_for_trade';
            $values[] = 0;
        }

        /* O DISPENSADO ENTRA PELA TABELA, NÃO PELO LANCE — regra da liga,
           05/10/2026. O lance decidiu quem levou; o salário é o do OVR dele,
           como o de qualquer outro. Sem contract_salary gravado,
           getPlayerBaseSalary cai na tabela sozinho.

           Na Free Agency é o contrário: lá o lance vira o salário do ano e só
           na virada volta pra tabela (@see faAtribuirOferta). */
        $ehElite = faCapAplica($pdo, (int)$offer['team_id']);

        $placeholders = implode(',', array_fill(0, count($columns), '?'));
        $stmtInsert = $pdo->prepare('INSERT INTO players (' . implode(',', $columns) . ") VALUES ({$placeholders})");
        $stmtInsert->execute($values);

        // O passado dele volta junto. @see historicoReligarDoJogador
        historicoReligarDoJogador($pdo, (int)$pdo->lastInsertId(), (string)$offer['player_name'],
                                  historicoLigaDoTime($pdo, (int)$offer['team_id']));

        /* "Acabaram as moedinhas na ELITE": lá o lance é folha salarial, e
           descontar moeda cobraria duas vezes pela mesma contratação. Nas
           outras três a moeda continua sendo o preço. */
        if (!$ehElite) {
            $stmtCoins = $pdo->prepare('UPDATE teams SET moedas = moedas - ? WHERE id = ?');
            $stmtCoins->execute([(int)$offer['amount'], (int)$offer['team_id']]);
        }

        if (columnExists($pdo, 'teams', 'fa_signings_used')) {
            $stmtSign = $pdo->prepare('UPDATE teams SET fa_signings_used = COALESCE(fa_signings_used, 0) + 1 WHERE id = ?');
            $stmtSign->execute([(int)$offer['team_id']]);
        }

        /* Só registra moeda onde moeda foi cobrada. Na ELITE não houve desconto,
           e um "-7" no extrato de moedas descreveria um débito que nunca
           aconteceu. */
        if (!$ehElite && tableExists($pdo, 'team_coins_log')) {
            $stmtLog = $pdo->prepare('
                INSERT INTO team_coins_log (team_id, amount, reason, admin_id, created_at)
                VALUES (?, ?, ?, ?, NOW())
            ');
            $reason = 'Contratacao FA: ' . $offer['player_name'];
            $stmtLog->execute([(int)$offer['team_id'], -(int)$offer['amount'], $reason, $adminId]);
        }

        $updatedFreeAgent = false;
        if (columnExists($pdo, 'free_agents', 'winner_team_id') || columnExists($pdo, 'free_agents', 'status')) {
            $updates = [];
            $valuesUpdate = [];
            if (columnExists($pdo, 'free_agents', 'winner_team_id')) {
                $updates[] = 'winner_team_id = ?';
                $valuesUpdate[] = (int)$offer['team_id'];
            }
            if (columnExists($pdo, 'free_agents', 'status')) {
                $updates[] = 'status = "signed"';
            }
            if ($updates) {
                $valuesUpdate[] = (int)$offer['free_agent_id'];
                $sqlUpdate = 'UPDATE free_agents SET ' . implode(', ', $updates) . ' WHERE id = ?';
                $stmtUpdate = $pdo->prepare($sqlUpdate);
                $stmtUpdate->execute($valuesUpdate);
                $updatedFreeAgent = true;
            }
        }

        if (!$updatedFreeAgent) {
            $stmtDelete = $pdo->prepare('DELETE FROM free_agents WHERE id = ?');
            $stmtDelete->execute([(int)$offer['free_agent_id']]);
        }

        // Rejeitar outras propostas para este mesmo free agent
        $stmtOffers = $pdo->prepare('
            UPDATE free_agent_offers
            SET status = CASE WHEN id = ? THEN "accepted" ELSE "rejected" END
            WHERE free_agent_id = ? AND status = "pending"
        ');
        $stmtOffers->execute([(int)$offer['id'], (int)$offer['free_agent_id']]);

        // Calcular novo estado do time vencedor
        $newCoins = (int)$offer['moedas'] - (int)$offer['amount'];
        $stmtNewRoster = $pdo->prepare('SELECT COUNT(*) FROM players WHERE team_id = ?');
        $stmtNewRoster->execute([(int)$offer['team_id']]);
        $newRosterCount = (int)$stmtNewRoster->fetchColumn();

        // Cancelar outras propostas deste time que ele não consegue mais ganhar:
        // — elenco cheio (bateu o teto) OU moedas insuficientes
        if ($newRosterCount >= ELENCO_MAX) {
            // Elenco cheio: cancela todas as demais propostas pendentes do time
            $pdo->prepare('UPDATE free_agent_offers SET status = "canceled" WHERE team_id = ? AND status = "pending"')
                ->execute([(int)$offer['team_id']]);
        } elseif ($ehElite) {
            /* NA ELITE O SALDO DE MOEDAS NÃO DECIDE NADA (pedido do Marcos,
               03/11/2026: "na elite não tem mais moedas pela FA, é sempre o
               cap que quer oferecer e a prioridade"). Este ramo comparava o
               lance — em MILHÕES de folha — com o saldo de moedas do time e
               cancelava as outras propostas dele quando "não sobrava": um
               time de ELITE com poucas moedas perdia lances legítimos só por
               isso. O que sustenta as propostas que restam é o espaço no cap,
               e quem confere é cancelarPropostasSemEspacoNoCap, logo abaixo. */
        } elseif ($newCoins < 0) {
            // Moedas insuficientes: cancela propostas que custam mais do que sobrou
            $pdo->prepare('UPDATE free_agent_offers SET status = "canceled" WHERE team_id = ? AND status = "pending" AND amount > 0')
                ->execute([(int)$offer['team_id']]);
        } else {
            $pdo->prepare('UPDATE free_agent_offers SET status = "canceled" WHERE team_id = ? AND status = "pending" AND amount > ?')
                ->execute([(int)$offer['team_id'], $newCoins]);
        }

        // E as que o cap não cobre mais — o jogador que acabou de entrar
        // comeu o espaço que sustentava as outras propostas.
        cancelarPropostasSemEspacoNoCap($pdo, (int)$offer['team_id']);

        $pdo->commit();

        // Só depois do commit — o resultado da disputa vai pra quem participou.
        try {
            $nomeJogador = (string)$offer['player_name'];
            sendPushToTeam($pdo, (int)$offer['team_id'], [
                'title' => '✍️ Free Agent assinado!',
                'body'  => $ehElite
                    ? "{$nomeJogador} é seu — lance de " . (int)$offer['amount'] . 'M.'
                    : "{$nomeJogador} é seu por " . (int)$offer['amount'] . ' moedas.',
                'url'   => '/my-roster.php',
            ], 'free_agency');
            foreach ($perdedores as $tid) {
                sendPushToTeam($pdo, $tid, [
                    'title' => '❌ Free Agent perdido',
                    'body'  => "{$nomeJogador} assinou com {$offer['team_city']} {$offer['team_name']}.",
                    'url'   => '/free-agency.php',
                ], 'free_agency');
            }
        } catch (Throwable $e) {
            error_log('push approveOffer #' . $offer_id . ': ' . $e->getMessage());
        }

        jsonSuccess([
            'message' => sprintf('%s agora faz parte de %s %s', $offer['player_name'], $offer['team_city'], $offer['team_name'])
        ]);
    } catch (Exception $e) {
        $pdo->rollBack();
        jsonError('Erro ao aprovar proposta.', 500);
    }
}

function rejectAllOffers(PDO $pdo, array $body): void
{
    $playerId = (int)($body['free_agent_id'] ?? 0);
    if (!$playerId) {
        jsonError('Jogador nao informado');
    }

    $stmt = $pdo->prepare('UPDATE free_agent_offers SET status = "rejected" WHERE free_agent_id = ? AND status = "pending"');
    $stmt->execute([$playerId]);

    jsonSuccess(['updated' => $stmt->rowCount()]);
}

function closeWithoutWinner(PDO $pdo, array $body): void
{
    $playerId = (int)($body['free_agent_id'] ?? 0);
    if (!$playerId) {
        jsonError('Jogador nao informado');
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('UPDATE free_agent_offers SET status = "rejected" WHERE free_agent_id = ? AND status = "pending"');
        $stmt->execute([$playerId]);

        if (columnExists($pdo, 'free_agents', 'status')) {
            $updates = ['status = "closed"'];
            if (columnExists($pdo, 'free_agents', 'winner_team_id')) {
                $updates[] = 'winner_team_id = NULL';
            }
            $sql = 'UPDATE free_agents SET ' . implode(', ', $updates) . ' WHERE id = ?';
            $stmtUpdate = $pdo->prepare($sql);
            $stmtUpdate->execute([$playerId]);
        } else {
            $stmtDelete = $pdo->prepare('DELETE FROM free_agents WHERE id = ?');
            $stmtDelete->execute([$playerId]);
        }

        $pdo->commit();
        jsonSuccess();
    } catch (Exception $e) {
        $pdo->rollBack();
        jsonError('Erro ao encerrar sem vencedor.', 500);
    }
}

/**
 * CORRIGIR O OVR E A IDADE DE UM FREE AGENT.
 *
 * O app e o jogo saem do lugar: o atleta é cadastrado uma vez e continua
 * evoluindo dentro do 2K, então o card mostra 46 OVR / 19 anos enquanto o
 * vídeo do GM mostra 71 / 21. Antes, o jeito de resolver era o GM cadastrar um
 * SEGUNDO jogador com o mesmo nome — e aí a liga ficava com dois Xue Yuyang,
 * um deles fantasma, e ninguém sabia em qual dar lance.
 *
 * Por isso a correção é aberta a qualquer GM, e não só ao admin: quem está
 * assistindo ao vídeo é quem vê a diferença, e esperar o admin é o que fazia
 * todo mundo duplicar.
 *
 * O que protege de mão pesada:
 * - só enquanto o jogador está DISPONÍVEL — assinado ou fechado, o número já
 *   valeu pra decisão de alguém e mexer nele reescreveria a disputa;
 * - só na liga do próprio GM;
 * - toda mudança fica registrada com quem fez e o valor anterior.
 */
function corrigirFichaFreeAgent(PDO $pdo, array $body, int $userId, ?string $minhaLiga): void
{
    $id   = (int)($body['free_agent_id'] ?? 0);
    $ovr  = isset($body['ovr']) ? (int)$body['ovr'] : null;
    $age  = isset($body['age']) ? (int)$body['age'] : null;
    $nome = isset($body['nome']) ? trim((string)$body['nome']) : null;

    if (!$id) jsonError('Jogador não informado');
    if ($ovr === null && $age === null && $nome === null) jsonError('Informe o que mudou');
    /* O nome e o que identifica o atleta na lista: apagar deixaria um card sem
       dono, e um nome de uma letra e erro de digitacao, nao correcao. */
    if ($nome !== null && mb_strlen($nome) < 2) jsonError('O nome não pode ficar vazio');
    if ($nome !== null && mb_strlen($nome) > 120) jsonError('Nome longo demais');
    if ($ovr !== null && ($ovr < 40 || $ovr > 99)) jsonError('OVR precisa ficar entre 40 e 99');
    if ($age !== null && ($age < 18 || $age > 45)) jsonError('Idade precisa ficar entre 18 e 45');

    // Card de PEDIDO ("jogador não está") mora em fa_requests, não em free_agents:
    // procurar o id dele aqui dava "saiu da lista" pra qualquer pedido.
    if (!empty($body['pedido'])) corrigirFichaPedido($pdo, $id, $ovr, $age, $nome, $userId, $minhaLiga);

    $st = $pdo->prepare('SELECT id, name, overall, age, league, status FROM free_agents WHERE id = ?');
    $st->execute([$id]);
    $fa = $st->fetch(PDO::FETCH_ASSOC);
    /* Sumir da lista quase sempre significa que OUTRO GM acabou de resolver o
       caso — removeu a duplicata, ou o jogador foi assinado. Dizer so "nao
       encontrado" faz a pessoa achar que o proprio clique falhou. */
    if (!$fa) jsonError('Esse jogador saiu da lista — alguém mexeu nele agora há pouco. A lista foi atualizada.');

    if ($minhaLiga && strtoupper((string)$fa['league']) !== strtoupper($minhaLiga)) {
        jsonError('Esse jogador é de outra liga', 403);
    }
    $status = strtolower((string)($fa['status'] ?? 'available'));
    if ($status !== '' && $status !== 'available') {
        jsonError('Esse jogador já saiu da fila — a ficha dele não muda mais');
    }

    $novoOvr  = $ovr  ?? (int)$fa['overall'];
    $novaAge  = $age  ?? (int)$fa['age'];
    $novoNome = $nome ?? (string)$fa['name'];
    if ($novoOvr === (int)$fa['overall'] && $novaAge === (int)$fa['age']
        && $novoNome === (string)$fa['name']) {
        jsonSuccess(['mudou' => false, 'ovr' => $novoOvr, 'age' => $novaAge, 'nome' => $novoNome]);
    }

    faGarantirTabelaCorrecoes($pdo);

    $pdo->prepare('UPDATE free_agents SET overall = ?, age = ?, name = ? WHERE id = ?')
        ->execute([$novoOvr, $novaAge, $novoNome, $id]);

    try {
        $pdo->prepare('INSERT INTO free_agent_correcoes
                       (free_agent_id, user_id, ovr_antes, ovr_depois, age_antes, age_depois, nome_antes, nome_depois)
                       VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$id, $userId, (int)$fa['overall'], $novoOvr, (int)$fa['age'], $novaAge,
                       (string)$fa['name'], $novoNome]);
    } catch (Throwable $e) {
        error_log('[fa] registrar correcao: ' . $e->getMessage());
    }

    jsonSuccess([
        'mudou' => true,
        'ovr'   => $novoOvr,
        'age'   => $novaAge,
        'nome'  => $novoNome,
    ]);
}

/**
 * O registro de correções nasce junto com a primeira: a tabela é pequena e
 * criar aqui evita mais uma migração pra uma coisa que só este caminho usa.
 * `tipo` diz de onde é o id: 'fa' (free_agents) ou 'pedido' (fa_requests).
 */
function faGarantirTabelaCorrecoes(PDO $pdo): void
{
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS free_agent_correcoes (
            id INT AUTO_INCREMENT PRIMARY KEY,
            free_agent_id INT NOT NULL,
            user_id INT NOT NULL,
            ovr_antes INT NULL, ovr_depois INT NULL,
            age_antes INT NULL, age_depois INT NULL,
            nome_antes VARCHAR(120) NULL, nome_depois VARCHAR(120) NULL,
            tipo VARCHAR(10) NOT NULL DEFAULT 'fa',
            criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_fa (free_agent_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
        // A tabela pode ter nascido antes de o nome ser editável (ou antes do
        // tipo), e o CREATE acima não mexe em tabela que já existe.
        if (!$pdo->query("SHOW COLUMNS FROM free_agent_correcoes LIKE 'nome_antes'")->fetch()) {
            $pdo->exec("ALTER TABLE free_agent_correcoes
                        ADD COLUMN nome_antes VARCHAR(120) NULL,
                        ADD COLUMN nome_depois VARCHAR(120) NULL");
        }
        if (!$pdo->query("SHOW COLUMNS FROM free_agent_correcoes LIKE 'tipo'")->fetch()) {
            $pdo->exec("ALTER TABLE free_agent_correcoes ADD COLUMN tipo VARCHAR(10) NOT NULL DEFAULT 'fa'");
        }
    } catch (Throwable $e) {
        error_log('[fa] tabela de correcoes: ' . $e->getMessage());
    }
}

/**
 * Corrigir a ficha de um PEDIDO ("jogador não está"), com as mesmas regras do
 * free agent: só na liga do GM, só enquanto o pedido está aberto, e registrado.
 *
 * O nome é a chave do pedido — as ofertas se agrupam por normalized_name —,
 * então ele muda junto. Se já existe outro pedido aberto com o nome novo, a
 * correção para: juntar dois pedidos em silêncio misturaria as disputas.
 * Não volta: termina sempre em jsonSuccess/jsonError.
 */
function corrigirFichaPedido(PDO $pdo, int $id, ?int $ovr, ?int $age, ?string $nome, int $userId, ?string $minhaLiga): void
{
    $st = $pdo->prepare('SELECT id, league, player_name, normalized_name, ovr, age, status FROM fa_requests WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) jsonError('Esse pedido saiu da lista — alguém mexeu nele agora há pouco. A lista foi atualizada.');

    if ($minhaLiga && strtoupper((string)$r['league']) !== strtoupper($minhaLiga)) {
        jsonError('Esse jogador é de outra liga', 403);
    }
    if (strtolower((string)$r['status']) !== 'open') {
        jsonError('Esse pedido já foi resolvido — a ficha dele não muda mais');
    }

    $novoOvr  = $ovr  ?? (int)$r['ovr'];
    $novaAge  = $age  ?? (int)$r['age'];
    $novoNome = $nome ?? (string)$r['player_name'];
    if ($novoOvr === (int)$r['ovr'] && $novaAge === (int)$r['age'] && $novoNome === (string)$r['player_name']) {
        jsonSuccess(['mudou' => false, 'ovr' => $novoOvr, 'age' => $novaAge, 'nome' => $novoNome]);
    }

    $novoNorm = normalizeFaPlayerName($novoNome);
    if ($novoNorm !== (string)$r['normalized_name']) {
        $st = $pdo->prepare('SELECT id FROM fa_requests WHERE league = ? AND normalized_name = ? AND status = "open" AND id <> ? LIMIT 1');
        $st->execute([$r['league'], $novoNorm, $id]);
        if ($st->fetchColumn()) jsonError('Já tem um pedido aberto com esse nome — dê o lance nele em vez de renomear este.');
    }

    faGarantirTabelaCorrecoes($pdo);
    $pdo->prepare('UPDATE fa_requests SET player_name = ?, normalized_name = ?, ovr = ?, age = ?, updated_at = NOW() WHERE id = ?')
        ->execute([$novoNome, $novoNorm, $novoOvr, $novaAge, $id]);

    try {
        $pdo->prepare('INSERT INTO free_agent_correcoes
                       (free_agent_id, user_id, ovr_antes, ovr_depois, age_antes, age_depois, nome_antes, nome_depois, tipo)
                       VALUES (?,?,?,?,?,?,?,?,\'pedido\')')
            ->execute([$id, $userId, (int)$r['ovr'], $novoOvr, (int)$r['age'], $novaAge, (string)$r['player_name'], $novoNome]);
    } catch (Throwable $e) {
        error_log('[fa] registrar correcao de pedido: ' . $e->getMessage());
    }

    jsonSuccess(['mudou' => true, 'ovr' => $novoOvr, 'age' => $novaAge, 'nome' => $novoNome]);
}

/**
 * O CARIMBO DA LISTA DE DISPENSADOS.
 *
 * Só um hash do que está na tela: id, nome, OVR, idade e status de cada um.
 * Mudou qualquer coisa, o hash muda; não mudou nada, ele é o mesmo.
 *
 * Existe pra que a tela possa perguntar "mudou?" de poucos em poucos segundos
 * sem baixar a lista inteira toda vez. Sem isso, atualizar de verdade em
 * segundos custaria dezenas de linhas com cap calculado por GM, o tempo todo,
 * pra quase sempre devolver exatamente o que a tela já tinha.
 */
/**
 * A IMPRESSÃO DIGITAL DA LISTA, pra tela saber quando recarregar sozinha.
 *
 * Olhava pra `free_agents` porque a lista era de dispensados. Agora é de
 * pedidos, e ficar de olho na tabela errada dava o pior dos dois: recarregava
 * à toa quando alguém era dispensado, e NÃO recarregava quando entrava um
 * pedido novo — que é justamente o que a tela precisa mostrar na hora.
 */
function versaoDaListaDePedidos(PDO $pdo, ?string $league): void
{
    if (!$league) jsonSuccess(['v' => '']);

    try {
        /* GROUP_CONCAT ordenado: a mesma lista tem que dar sempre o mesmo hash,
           e sem o ORDER BY interno a ordem das linhas pode variar. */
        $st = $pdo->prepare("
            SELECT MD5(GROUP_CONCAT(CONCAT_WS('|', r.id, r.player_name, r.ovr, r.age, r.status,
                                              (SELECT COUNT(*) FROM fa_request_offers o
                                                WHERE o.request_id = r.id AND o.status = 'pending'))
                        ORDER BY r.id SEPARATOR ';')) AS v
            FROM fa_requests r
            WHERE r.league = ? AND r.status = 'open'");
        $st->execute([$league]);
        jsonSuccess(['v' => (string)($st->fetchColumn() ?: '')]);
    } catch (Throwable $e) {
        // Falhando, a tela cai no recarregamento por tempo — que é o que ela
        // fazia antes disto existir.
        error_log('[fa] versao da lista: ' . $e->getMessage());
        jsonSuccess(['v' => '']);
    }
}
/**
 * TIRAR UM JOGADOR DA FILA DA FREE AGENCY.
 *
 * Serve pro cadastro errado: nome duplicado, jogador que nem devia estar ali.
 * Sem isso, o jeito de "resolver" era deixar o card fantasma na lista pra
 * sempre, e alguém acabava dando lance nele.
 *
 * SÓ ENQUANTO NINGUÉM DEU LANCE. Proposta na mesa é decisão de outro GM, e
 * apagar o jogador apagaria a disputa dele junto — sem aviso, do lado de fora
 * da tela dele. Havendo qualquer proposta, o caminho é o admin resolver.
 *
 * Quem apagou fica registrado: é a única ação aqui que não dá pra desfazer
 * olhando a tela.
 */
function apagarDaFreeAgency(PDO $pdo, array $body, int $userId, ?string $minhaLiga): void
{
    $id     = (int)($body['free_agent_id'] ?? 0);
    $ehPedido = !empty($body['pedido']);
    if (!$id) jsonError('Jogador não informado');

    if ($ehPedido) {
        $st = $pdo->prepare('SELECT id, player_name AS name, league, status FROM fa_requests WHERE id = ?');
        $st->execute([$id]);
        $reg = $st->fetch(PDO::FETCH_ASSOC);
        if (!$reg) jsonError('Esse pedido já saiu da lista.');
        if (strtolower((string)$reg['status']) !== 'open') jsonError('Esse pedido já foi resolvido.');

        $st = $pdo->prepare("SELECT COUNT(*) FROM fa_request_offers WHERE request_id = ? AND status = 'pending'");
        $st->execute([$id]);
        $propostas = (int)$st->fetchColumn();
    } else {
        $st = $pdo->prepare('SELECT id, name, league, status FROM free_agents WHERE id = ?');
        $st->execute([$id]);
        $reg = $st->fetch(PDO::FETCH_ASSOC);
        if (!$reg) jsonError('Esse jogador já saiu da lista.');
        $status = strtolower((string)($reg['status'] ?? 'available'));
        if ($status !== '' && $status !== 'available') jsonError('Esse jogador já saiu da fila.');

        $st = $pdo->prepare("SELECT COUNT(*) FROM free_agent_offers WHERE free_agent_id = ? AND status = 'pending'");
        $st->execute([$id]);
        $propostas = (int)$st->fetchColumn();
    }

    if ($minhaLiga && strtoupper((string)$reg['league']) !== strtoupper($minhaLiga)) {
        jsonError('Esse jogador é de outra liga', 403);
    }
    if ($propostas > 0) {
        jsonError($propostas === 1
            ? 'Já tem 1 proposta nele — só o admin pode tirar agora.'
            : "Já tem {$propostas} propostas nele — só o admin pode tirar agora.");
    }

    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS free_agent_remocoes (
            id INT AUTO_INCREMENT PRIMARY KEY,
            origem ENUM('dispensado','pedido') NOT NULL,
            registro_id INT NOT NULL,
            nome VARCHAR(120) NULL,
            league VARCHAR(20) NULL,
            user_id INT NOT NULL,
            criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
        $pdo->prepare('INSERT INTO free_agent_remocoes (origem, registro_id, nome, league, user_id)
                       VALUES (?,?,?,?,?)')
            ->execute([$ehPedido ? 'pedido' : 'dispensado', $id, $reg['name'], $reg['league'], $userId]);
    } catch (Throwable $e) {
        error_log('[fa] registrar remocao: ' . $e->getMessage());
    }

    if ($ehPedido) $pdo->prepare('DELETE FROM fa_requests WHERE id = ?')->execute([$id]);
    else           $pdo->prepare('DELETE FROM free_agents WHERE id = ?')->execute([$id]);

    jsonSuccess(['removido' => true, 'nome' => $reg['name']]);
}
